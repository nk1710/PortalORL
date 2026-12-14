<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Units;
use Portal\Pdf;
use ZipArchive;

/** Writes a saved bill as a PDF or Word (.docx) document. */
final class BillDocument
{
    private const MARGIN = 36;
    private const CONTENT_WIDTH = 523; // 595 - 2 * 36
    /** Letterhead images of the brand in assets/img/<brand>, drawn over the whole page width. Heights in points. */
    private const HEADER_HEIGHT = 128;
    private const BAR_HEIGHT = 26;
    /** Fill and border of table headings */
    private const TABLE_COLOURS = [
        'pharmacy' => ['0.97 0.93 0.93', '0.88 0.82 0.83'],
        'clinic' => ['0.91 0.97 0.96', '0.78 0.88 0.88'],
    ];
    private const WORD_FILLS = ['pharmacy' => 'F9EEEE', 'clinic' => 'E8F7F5'];
    private const IMAGES = ['header', 'footer', 'pin', 'phone'];

    public static function load(Db $db, int $id): array
    {
        $bill = Billing::get($db, $id);
        $items = Billing::items($db, $id);
        return [
            'store' => Settings::all($db),
            'branch' => Branches::label(),
            'bill' => $bill,
            'items' => $items,
            'gst' => Billing::gstBreakup($items),
            'discount_rate' => Units::divideHalfUp($bill['discount'] * Units::RATE_SCALE, $bill['subtotal'] ?: 1),
            'balance' => Payments::balance($db, $id),
            'returns' => Returns::summary($bill, $items, Returns::forBill($db, $id)),
        ];
    }

    private static function title(array $doc): string
    {
        return 'TAX INVOICE' . ($doc['returns']['status'] ? " - {$doc['returns']['status']}" : '');
    }

    /** The rows of the table with returned medicines. */
    private static function returnRows(array $doc): array
    {
        return array_map(static fn (array $line): array => [Clock::displayDate($line['created_at']), $line['label'],
            $line['batch_no'], (string) $line['quantity'], Units::rupees($line['amount'])], $doc['returns']['lines']);
    }

    /** "7428122152" as it is written on the letterhead. */
    public static function phone(string $digits): string
    {
        return preg_replace('/^([0-9]{4})([0-9]{3})([0-9]{3})$/D', '+91 - $1 $2 $3', $digits);
    }

    private static function image(string $name): string
    {
        return PORTAL_ROOT . '/assets/img/' . Branches::brand() . "/$name.jpg";
    }

    /** The lines above the table: the customer on the left and the bill on the right. */
    private static function details(array $doc): array
    {
        $bill = $doc['bill'];
        $left = [
            'Customer: ' . ($bill['customer_name'] ?: 'Walk-in'),
            $bill['customer_phone'] ? 'Phone: ' . $bill['customer_phone'] : '',
            $bill['bill_type'] . ($bill['bill_type'] && $bill['patient_no'] ? ': ' . $bill['patient_no'] : ''),
            $bill['doctor_name'] ? 'Doctor: ' . $bill['doctor_name'] : '',
            $bill['prescription_ref'] ? 'Prescription: ' . $bill['prescription_ref'] : '',
        ];
        return [array_values(array_filter($left, static fn (string $line): bool => $line !== '')), [
            'Bill no.: ' . $bill['bill_no'],
            'Branch: ' . $doc['branch'],
            'Billed by: ' . $bill['username'] . ($bill['role'] === 'ADMIN' ? ' (Admin)' : ''),
            'GSTIN: ' . ($doc['store']['gst_number'] ?: '____________________'),
        ]];
    }

    public static function filename(array $bill, string $format): string
    {
        $safeNo = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $bill['bill_no']);
        $safeNo = trim((string) $safeNo, '-');
        return 'bill-' . ($safeNo ?: (string) $bill['id']) . '.' . ($format === 'word' ? 'docx' : 'pdf');
    }

    // --- PDF 1.4 writer --------------------------------------------------------

    public static function writePdf(array $doc, string $file): void
    {
        $bill = $doc['bill'];
        $store = $doc['store'];
        $items = $doc['items'];
        $gst = $doc['gst'];
        $balance = $doc['balance'];
        $hasDiscount = (bool) $bill['discount'];
        $isCredit = $bill['payment_mode'] === Billing::CREDIT;

        $address = $store['store_address'] ? Pdf::wrap($store['store_address'], 350, 9) : [];
        // Nothing of the bill may be lower than this.
        $bottom = self::BAR_HEIGHT + max(24, 11 * count($address)) + 24;

        $pages = [];
        $stream = '';
        $y = Pdf::HEIGHT - self::MARGIN;

        $newPage = static function () use (&$pages, &$stream, &$y): void {
            if ($stream !== '') {
                $pages[] = $stream;
            }
            $stream = '';
            $y = Pdf::HEIGHT - self::MARGIN;
        };

        $drawText = static function (float $x, float $topY, string $text, int $size = 9, bool $bold = false,
                                    string $align = 'left', string $rgb = '0.12 0.14 0.18') use (&$stream): void {
            $clean = Pdf::text($text);
            $font = $bold ? 'F2' : 'F1';
            $drawX = $x;
            if ($align === 'right') {
                $drawX = $x - Pdf::textWidth($clean, $size, $bold);
            }
            $stream .= sprintf("q %s rg BT /%s %d Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET Q\n",
                $rgb, $font, $size, $drawX, $topY, Pdf::escape($clean));
        };

        $drawRect = static function (float $x, float $bottomY, float $w, float $h,
                                    string $fillRgb = '', string $strokeRgb = '') use (&$stream): void {
            if ($fillRgb === '' && $strokeRgb === '') {
                return;
            }
            $op = ($fillRgb !== '' && $strokeRgb !== '') ? 'B' : ($fillRgb !== '' ? 'f' : 'S');
            $stream .= 'q ';
            if ($fillRgb !== '') {
                $stream .= "$fillRgb rg ";
            }
            if ($strokeRgb !== '') {
                $stream .= "$strokeRgb RG 0.6 w ";
            }
            $stream .= sprintf("%.2F %.2F %.2F %.2F re %s Q\n", $x, $bottomY, $w, $h, $op);
        };

        $drawLine = static function (float $x1, float $y1, float $x2, float $y2,
                                    string $rgb = '0.85 0.88 0.91', float $width = 0.7) use (&$stream): void {
            $stream .= sprintf("q %s RG %.2F w %.2F %.2F m %.2F %.2F l S Q\n", $rgb, $width, $x1, $y1, $x2, $y2);
        };

        // Letterhead
        $stream .= Pdf::image('header', 0, Pdf::HEIGHT - self::HEADER_HEIGHT, Pdf::WIDTH, self::HEADER_HEIGHT);
        $rightX = Pdf::WIDTH - self::MARGIN;
        $y = Pdf::HEIGHT - self::HEADER_HEIGHT - 12;
        $drawText($rightX, $y, Clock::displayDatetime($bill['bill_date']), 9, true, 'right');
        $y -= 22;
        $title = self::title($doc);
        $half = Pdf::textWidth($title, 12, true) / 2;
        $drawText(Pdf::WIDTH / 2 - $half, $y, $title, 12, true);
        $drawLine(Pdf::WIDTH / 2 - $half, $y - 3, Pdf::WIDTH / 2 + $half, $y - 3, '0.12 0.14 0.18', 0.9);
        $y -= 24;

        [$left, $right] = self::details($doc);
        foreach ($left as $index => $line) {
            $drawText(self::MARGIN, $y - 12 * $index, $line, 9, $index === 0);
        }
        foreach ($right as $index => $line) {
            $drawText($rightX, $y - 12 * $index, $line, 9, $index === 0, 'right');
        }
        $y -= 12 * max(count($left), count($right)) + 4;

        // Medicine table definition
        $cols = $hasDiscount
            ? [
                ['Medicine', 132, 'left'],
                ['HSN', 40, 'left'],
                ['Batch', 52, 'left'],
                ['Expiry', 48, 'left'],
                ['Qty', 26, 'right'],
                ['MRP', 42, 'right'],
                ['Rate', 42, 'right'],
                ['GST', 27, 'right'],
                ['Price', 38, 'right'],
                ['Disc', 36, 'right'],
                ['Net', 40, 'right'],
            ]
            : [
                ['Medicine', 168, 'left'],
                ['HSN', 44, 'left'],
                ['Batch', 58, 'left'],
                ['Expiry', 52, 'left'],
                ['Qty', 28, 'right'],
                ['MRP', 48, 'right'],
                ['Rate', 48, 'right'],
                ['GST', 29, 'right'],
                ['Amount', 48, 'right'],
            ];

        $drawTableHeader = static function (array $cols) use (&$y, $drawRect, $drawText): void {
            $drawRect(self::MARGIN, $y - 16, self::CONTENT_WIDTH, 18, ...self::TABLE_COLOURS[Branches::brand()]);
            $x = self::MARGIN;
            foreach ($cols as [$label, $width, $align]) {
                $tx = $align === 'right' ? $x + $width - 4 : $x + 4;
                $drawText($tx, $y - 10, $label, 8, true, $align, '0.12 0.10 0.42');
                $x += $width;
            }
            $y -= 18;
        };

        $startNextPage = static function (array $cols) use (&$y, $bill, $newPage, $drawText, $drawTableHeader): void {
            $newPage();
            $drawText(self::MARGIN, $y - 10, 'Bill ' . $bill['bill_no'] . ' (continued)', 10, true, 'left', '0.12 0.10 0.42');
            $y -= 20;
            $drawTableHeader($cols);
        };

        $drawTableHeader($cols);

        foreach ($items as $item) {
            $nameLines = Pdf::wrap((string) $item['label'], $cols[0][1] - 8, 8);
            $rowHeight = max(16, count($nameLines) * 10 + 6);
            if ($y - $rowHeight < $bottom) {
                $startNextPage($cols);
            }

            $drawRect(self::MARGIN, $y - $rowHeight, self::CONTENT_WIDTH, $rowHeight, '', '0.88 0.90 0.93');
            $values = $hasDiscount
                ? [
                    $nameLines,
                    (string) $item['hsn_code'],
                    (string) $item['batch_no'],
                    Clock::displayDate($item['expiry_date']),
                    (string) $item['quantity'],
                    Units::rupees($item['shown_mrp']),
                    Units::rupees($item['shown_rate']),
                    Units::formatRate($item['gst_rate']) . '%',
                    Units::rupees($item['gross']),
                    '-' . Units::rupees($item['discount']),
                    Units::rupees($item['amount']),
                ]
                : [
                    $nameLines,
                    (string) $item['hsn_code'],
                    (string) $item['batch_no'],
                    Clock::displayDate($item['expiry_date']),
                    (string) $item['quantity'],
                    Units::rupees($item['shown_mrp']),
                    Units::rupees($item['shown_rate']),
                    Units::formatRate($item['gst_rate']) . '%',
                    Units::rupees($item['amount']),
                ];

            $x = self::MARGIN;
            foreach ($cols as $index => [, $width, $align]) {
                if ($index === 0) {
                    $lineY = $y - 10;
                    foreach ($values[0] as $line) {
                        $drawText($x + 4, $lineY, $line, 8);
                        $lineY -= 10;
                    }
                } else {
                    $tx = $align === 'right' ? $x + $width - 4 : $x + 4;
                    $drawText($tx, $y - 10, (string) $values[$index], 8, false, $align);
                }
                $x += $width;
            }
            $y -= $rowHeight;
        }

        // Totals + GST breakup section
        $neededHeight = max(count($gst) * 15 + 45, 175);
        if ($y - $neededHeight < $bottom) {
            $newPage();
        }
        $y -= 14;

        // Left: GST breakup
        $gstCols = [['GST rate', 58, 'left'], ['Taxable', 68, 'right'], ['CGST', 62, 'right'], ['SGST', 62, 'right']];
        $gstY = $y;
        $drawRect(self::MARGIN, $gstY - 16, 250, 16, ...self::TABLE_COLOURS[Branches::brand()]);
        $gx = self::MARGIN;
        foreach ($gstCols as [$label, $width, $align]) {
            $drawText($align === 'right' ? $gx + $width - 4 : $gx + 4, $gstY - 11, $label, 8, true, $align, '0.12 0.10 0.42');
            $gx += $width;
        }
        $gstY -= 16;
        foreach ($gst as $row) {
            $drawRect(self::MARGIN, $gstY - 15, 250, 15, '', '0.88 0.90 0.93');
            $vals = [
                Units::formatRate($row['rate']) . '%',
                Units::rupees($row['taxable']),
                Units::rupees($row['cgst']),
                Units::rupees($row['sgst']),
            ];
            $gx = self::MARGIN;
            foreach ($gstCols as $idx => [, $width, $align]) {
                $drawText($align === 'right' ? $gx + $width - 4 : $gx + 4, $gstY - 10, $vals[$idx], 8, false, $align);
                $gx += $width;
            }
            $gstY -= 15;
        }

        // Right: Totals
        $totX = self::MARGIN + 275;
        $totRight = Pdf::WIDTH - self::MARGIN;
        $totY = $y - 10;
        $summary = [
            [$hasDiscount ? 'Price before discount' : 'Subtotal', self::pdfMoney($bill['subtotal']), false],
        ];
        if ($hasDiscount) {
            $summary[] = ['Discount (' . Units::formatRate($doc['discount_rate']) . '%)', '-' . self::pdfMoney($bill['discount']), false];
            $summary[] = ['Price after discount', self::pdfMoney($bill['subtotal'] - $bill['discount']), true];
        }
        $summary[] = ['GST included', self::pdfMoney($bill['gst_total']), false];
        if ($bill['round_off']) {
            $summary[] = ['Round off', self::pdfMoney($bill['round_off']), false];
        }
        $summary[] = ['Total', self::pdfMoney($bill['total']), true];
        $summary[] = ['Payment mode', (string) $bill['payment_mode'], false];
        if ($isCredit) {
            $summary[] = ['Paid', self::pdfMoney($balance['paid']), false];
            $summary[] = ['Due', self::pdfMoney($balance['due']), true];
        }

        foreach ($summary as [$label, $val, $bold]) {
            if ($label === 'Total') {
                $drawLine($totX, $totY + 8, $totRight, $totY + 8, '0.70 0.74 0.80', 0.8);
                $totY -= 3;
            }
            $size = $label === 'Total' ? 11 : 9;
            $color = $label === 'Total' ? '0.12 0.10 0.42' : '0.12 0.14 0.18';
            $drawText($totX, $totY, $label, $size, $bold, 'left', $color);
            $drawText($totRight, $totY, $val, $size, $bold, 'right', $color);
            $totY -= ($label === 'Total' ? 16 : 13);
        }

        $footerY = min($gstY, $totY) - 10;
        $drawText(self::MARGIN, $footerY, 'Prices include GST.', 8, false, 'left', '0.35 0.39 0.48');

        if ($doc['returns']['lines']) {
            $returnCols = [['Date', 70, 'left'], ['Medicine', 238, 'left'], ['Batch', 85, 'left'],
                ['Qty returned', 60, 'right'], ['Amount', 70, 'right']];
            $y = $footerY - 26;
            // The heading stays with the first row.
            if ($y - 50 < $bottom) {
                $newPage();
            }
            $drawText(self::MARGIN, $y, 'Returned medicines', 10, true, 'left', '0.12 0.10 0.42');
            $y -= 8;
            $drawTableHeader($returnCols);
            foreach (self::returnRows($doc) as $row) {
                $nameLines = Pdf::wrap($row[1], $returnCols[1][1] - 8, 8);
                $rowHeight = max(16, count($nameLines) * 10 + 6);
                if ($y - $rowHeight < $bottom) {
                    $startNextPage($returnCols);
                }
                $drawRect(self::MARGIN, $y - $rowHeight, self::CONTENT_WIDTH, $rowHeight, '', '0.88 0.90 0.93');
                $x = self::MARGIN;
                foreach ($returnCols as $index => [, $width, $align]) {
                    foreach ($index === 1 ? $nameLines : [$row[$index]] as $number => $line) {
                        $drawText($align === 'right' ? $x + $width - 4 : $x + 4, $y - 10 - 10 * $number, $line, 8, false, $align);
                    }
                    $x += $width;
                }
                $y -= $rowHeight;
            }
            if ($y - 14 * count($doc['returns']['totals']) - 8 < $bottom) {
                $newPage();
            }
            foreach ($doc['returns']['totals'] as $index => [$label, $amount]) {
                $y -= 14;
                $drawText($totX, $y, $label, 9, $index === 1);
                $drawText($totRight, $y, self::pdfMoney($amount), 9, $index === 1, 'right');
            }
        }

        $pages[] = $stream;

        // Address, phone and colour bar at the bottom of every page
        $stream = Pdf::image('footer', 0, 0, Pdf::WIDTH, self::BAR_HEIGHT);
        $middle = ($bottom - 10 + self::BAR_HEIGHT) / 2;
        if ($address) {
            $stream .= Pdf::image('pin', self::MARGIN, $middle - 10, 20, 20);
            foreach ($address as $index => $line) {
                $drawText(self::MARGIN + 26, $middle - 3 + 11 * ((count($address) - 1) / 2 - $index), $line, 9, true);
            }
        }
        if ($store['store_phone']) {
            $stream .= Pdf::image('phone', 445, $middle - 10, 20, 20);
            $drawText(471, $middle - 3, self::phone($store['store_phone']), 9, true);
        }
        $pages = array_map(static fn (string $page): string => $page . $stream, $pages);
        Pdf::write($pages, array_combine(self::IMAGES, array_map(self::image(...), self::IMAGES)), $file);
    }

    private static function pdfMoney(int $paise): string
    {
        return str_replace('₹', 'Rs. ', Units::formatMoney($paise));
    }

    // --- Word (.docx) writer ---------------------------------------------------

    public static function writeWord(array $doc, string $file): void
    {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The Word document cannot be written.');
        }

        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $wml = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

        $zip->addFromString('[Content_Types].xml', $head . "<Types xmlns=\"$package/content-types\">"
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="jpg" ContentType="image/jpeg"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>'
            . '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', $head . "<Relationships xmlns=\"$package/relationships\">"
            . "<Relationship Id=\"rId1\" Type=\"$office/officeDocument\" Target=\"word/document.xml\"/></Relationships>");

        $zip->addFromString('word/_rels/document.xml.rels', $head . "<Relationships xmlns=\"$package/relationships\">"
            . "<Relationship Id=\"rIdHeader\" Type=\"$office/header\" Target=\"header1.xml\"/>"
            . "<Relationship Id=\"rIdFooter\" Type=\"$office/footer\" Target=\"footer1.xml\"/></Relationships>");
        $imageRels = '';
        foreach (self::IMAGES as $name) {
            $zip->addFile(self::image($name), "word/media/$name.jpg");
            $imageRels .= "<Relationship Id=\"$name\" Type=\"$office/image\" Target=\"media/$name.jpg\"/>";
        }
        foreach (['header1', 'footer1'] as $part) {
            $zip->addFromString("word/_rels/$part.xml.rels", $head
                . "<Relationships xmlns=\"$package/relationships\">$imageRels</Relationships>");
        }
        $namespaces = "xmlns:w=\"$wml\" xmlns:r=\"$office\" "
            . 'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" '
            . 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"';
        $zip->addFromString('word/header1.xml', "$head<w:hdr $namespaces>"
            . self::wordBanner('header', self::HEADER_HEIGHT) . '</w:hdr>');
        $zip->addFromString('word/footer1.xml', "$head<w:ftr $namespaces>" . self::wordContact($doc['store'])
            . self::wordBanner('footer', self::BAR_HEIGHT) . '</w:ftr>');
        $zip->addFromString('word/document.xml', $head . self::wordDocumentXml($doc, $namespaces));
        if (!$zip->close()) {
            throw new \RuntimeException('The Word document cannot be written.');
        }
    }

    private static function wordDocumentXml(array $doc, string $namespaces): string
    {
        $bill = $doc['bill'];
        $store = $doc['store'];
        $items = $doc['items'];
        $gst = $doc['gst'];
        $balance = $doc['balance'];
        $hasDiscount = (bool) $bill['discount'];
        $isCredit = $bill['payment_mode'] === Billing::CREDIT;

        [$left, $right] = self::details($doc);
        $leftLines = $rightLines = [];
        foreach ($left as $index => $line) {
            $leftLines[] = self::wordParagraph($line, bold: $index === 0);
        }
        foreach ($right as $index => $line) {
            $rightLines[] = self::wordParagraph($line, bold: $index === 0, align: 'right');
        }

        $headerTable = '<w:tbl><w:tblPr><w:tblW w:w="10466" w:type="dxa"/><w:tblBorders>'
            . '<w:top w:val="none"/><w:left w:val="none"/><w:right w:val="none"/>'
            . '<w:bottom w:val="single" w:sz="6" w:space="0" w:color="DDE2EA"/>'
            . '<w:insideH w:val="none"/><w:insideV w:val="none"/></w:tblBorders></w:tblPr>'
            . '<w:tblGrid><w:gridCol w:w="5400"/><w:gridCol w:w="5066"/></w:tblGrid>'
            . '<w:tr><w:tc><w:tcPr><w:tcW w:w="5400" w:type="dxa"/></w:tcPr>' . implode('', $leftLines) . '</w:tc>'
            . '<w:tc><w:tcPr><w:tcW w:w="5066" w:type="dxa"/></w:tcPr>' . implode('', $rightLines) . '</w:tc></w:tr></w:tbl>';

        // Items table
        $itemCols = $hasDiscount
            ? [['Medicine', 2366, 'left'], ['HSN', 750, 'left'], ['Batch', 1000, 'left'], ['Expiry', 900, 'left'],
                ['Qty', 550, 'right'], ['MRP', 800, 'right'], ['Rate', 800, 'right'], ['GST', 650, 'right'],
                ['Price', 850, 'right'], ['Disc', 850, 'right'], ['After disc.', 950, 'right']]
            : [['Medicine', 3066, 'left'], ['HSN', 850, 'left'], ['Batch', 1150, 'left'], ['Expiry', 1050, 'left'],
                ['Qty', 600, 'right'], ['MRP', 950, 'right'], ['Rate', 950, 'right'], ['GST', 750, 'right'],
                ['Amount', 1100, 'right']];

        $itemRows = [];
        foreach ($items as $item) {
            $row = $hasDiscount
                ? [
                    $item['label'], $item['hsn_code'], $item['batch_no'], Clock::displayDate($item['expiry_date']),
                    (string) $item['quantity'], Units::rupees($item['shown_mrp']), Units::rupees($item['shown_rate']),
                    Units::formatRate($item['gst_rate']) . '%', Units::rupees($item['gross']),
                    '-' . Units::rupees($item['discount']), Units::rupees($item['amount']),
                ]
                : [
                    $item['label'], $item['hsn_code'], $item['batch_no'], Clock::displayDate($item['expiry_date']),
                    (string) $item['quantity'], Units::rupees($item['shown_mrp']), Units::rupees($item['shown_rate']),
                    Units::formatRate($item['gst_rate']) . '%', Units::rupees($item['amount']),
                ];
            $itemRows[] = $row;
        }
        $itemsTable = self::wordTable($itemCols, $itemRows);

        // GST breakup table
        $gstCols = [['GST rate', 1100, 'left'], ['Taxable', 1400, 'right'], ['CGST', 1200, 'right'], ['SGST', 1200, 'right']];
        $gstRows = array_map(static fn (array $row): array => [
            Units::formatRate($row['rate']) . '%',
            Units::rupees($row['taxable']),
            Units::rupees($row['cgst']),
            Units::rupees($row['sgst']),
        ], $gst);
        $gstTable = self::wordTable($gstCols, $gstRows);

        // Totals mini-table
        $summaryRows = [
            [$hasDiscount ? 'Price before discount' : 'Subtotal', Units::formatMoney($bill['subtotal']), false],
        ];
        if ($hasDiscount) {
            $summaryRows[] = ['Discount (' . Units::formatRate($doc['discount_rate']) . '%)', '-' . Units::formatMoney($bill['discount']), false];
            $summaryRows[] = ['Price after discount', Units::formatMoney($bill['subtotal'] - $bill['discount']), true];
        }
        $summaryRows[] = ['GST included', Units::formatMoney($bill['gst_total']), false];
        if ($bill['round_off']) {
            $summaryRows[] = ['Round off', Units::formatMoney($bill['round_off']), false];
        }
        $summaryRows[] = ['Total', Units::formatMoney($bill['total']), true];
        $summaryRows[] = ['Payment mode', (string) $bill['payment_mode'], false];
        if ($isCredit) {
            $summaryRows[] = ['Paid', Units::formatMoney($balance['paid']), false];
            $summaryRows[] = ['Due', Units::formatMoney($balance['due']), true];
        }

        $totalsXml = '<w:tbl><w:tblPr><w:tblW w:w="5100" w:type="dxa"/><w:tblBorders>'
            . '<w:top w:val="none"/><w:left w:val="none"/><w:right w:val="none"/><w:bottom w:val="none"/>'
            . '<w:insideH w:val="none"/><w:insideV w:val="none"/></w:tblBorders></w:tblPr>'
            . '<w:tblGrid><w:gridCol w:w="3000"/><w:gridCol w:w="2100"/></w:tblGrid>';
        foreach ($summaryRows as [$label, $val, $bold]) {
            $size = $label === 'Total' ? 22 : 18;
            $color = $label === 'Total' ? '1E196A' : '1F242D';
            $totalsXml .= '<w:tr><w:tc><w:tcPr><w:tcW w:w="3000" w:type="dxa"/></w:tcPr>'
                . self::wordParagraph($label, bold: $bold, size: $size, color: $color) . '</w:tc>'
                . '<w:tc><w:tcPr><w:tcW w:w="2100" w:type="dxa"/></w:tcPr>'
                . self::wordParagraph($val, bold: $bold, size: $size, color: $color, align: 'right') . '</w:tc></w:tr>';
        }
        $totalsXml .= '</w:tbl>';

        $bottomTable = '<w:tbl><w:tblPr><w:tblW w:w="10466" w:type="dxa"/><w:tblBorders>'
            . '<w:top w:val="none"/><w:left w:val="none"/><w:right w:val="none"/><w:bottom w:val="none"/>'
            . '<w:insideH w:val="none"/><w:insideV w:val="none"/></w:tblBorders></w:tblPr>'
            . '<w:tblGrid><w:gridCol w:w="5100"/><w:gridCol w:w="266"/><w:gridCol w:w="5100"/></w:tblGrid>'
            . '<w:tr><w:tc><w:tcPr><w:tcW w:w="5100" w:type="dxa"/></w:tcPr>' . $gstTable . '</w:tc>'
            . '<w:tc><w:tcPr><w:tcW w:w="266" w:type="dxa"/></w:tcPr><w:p/></w:tc>'
            . '<w:tc><w:tcPr><w:tcW w:w="5100" w:type="dxa"/></w:tcPr>' . $totalsXml . '</w:tc></w:tr></w:tbl>';

        $returnsXml = '';
        if ($doc['returns']['lines']) {
            $returnsXml = self::wordParagraph('', size: 12)
                . self::wordParagraph('Returned medicines', bold: true, size: 20, color: '1E196A')
                . self::wordTable([['Date', 1400, 'left'], ['Medicine', 4766, 'left'], ['Batch', 1700, 'left'],
                    ['Qty returned', 1200, 'right'], ['Amount', 1400, 'right']], self::returnRows($doc));
            foreach ($doc['returns']['totals'] as $index => [$label, $amount]) {
                $returnsXml .= self::wordParagraph("$label: " . Units::formatMoney($amount), bold: $index === 1,
                    align: 'right');
            }
        }

        return "<w:document $namespaces><w:body>"
            . self::wordParagraph(Clock::displayDatetime($bill['bill_date']), bold: true, align: 'right')
            . self::wordParagraph(self::title($doc), bold: true, size: 24, align: 'center', underline: true)
            . self::wordParagraph('', size: 12)
            . $headerTable
            . self::wordParagraph('', size: 12)
            . $itemsTable
            . self::wordParagraph('', size: 12)
            . $bottomTable
            . self::wordParagraph('Prices include GST.', size: 16, color: '5A637A')
            . $returnsXml
            . '<w:sectPr><w:headerReference w:type="first" r:id="rIdHeader"/>'
            . '<w:footerReference w:type="default" r:id="rIdFooter"/><w:footerReference w:type="first" r:id="rIdFooter"/>'
            . '<w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720" '
            . 'w:header="0" w:footer="0" w:gutter="0"/><w:titlePg/></w:sectPr>'
            . '</w:body></w:document>';
    }

    private static function wordTable(array $cols, array $rows): string
    {
        $totalWidth = array_sum(array_column($cols, 1));
        $grid = implode('', array_map(static fn (array $c): string => "<w:gridCol w:w=\"{$c[1]}\"/>", $cols));
        $xml = "<w:tbl><w:tblPr><w:tblW w:w=\"$totalWidth\" w:type=\"dxa\"/>"
            . '<w:tblBorders><w:top w:val="single" w:sz="4" w:space="0" w:color="DDE2EA"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="DDE2EA"/>'
            . '<w:left w:val="single" w:sz="4" w:space="0" w:color="DDE2EA"/>'
            . '<w:right w:val="single" w:sz="4" w:space="0" w:color="DDE2EA"/>'
            . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="DDE2EA"/>'
            . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="DDE2EA"/></w:tblBorders>'
            . '<w:tblCellMar><w:top w:w="60" w:type="dxa"/><w:bottom w:w="60" w:type="dxa"/>'
            . '<w:left w:w="80" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar>'
            . "</w:tblPr><w:tblGrid>$grid</w:tblGrid><w:tr>";

        foreach ($cols as [$label, $width, $align]) {
            $xml .= "<w:tc><w:tcPr><w:tcW w:w=\"$width\" w:type=\"dxa\"/>"
                . '<w:shd w:val="clear" w:color="auto" w:fill="' . self::WORD_FILLS[Branches::brand()] . '"/></w:tcPr>'
                . self::wordParagraph($label, bold: true, size: 16, color: '1E196A', align: $align) . '</w:tc>';
        }
        $xml .= '</w:tr>';

        foreach ($rows as $row) {
            $xml .= '<w:tr>';
            foreach ($cols as $idx => [, $width, $align]) {
                $xml .= "<w:tc><w:tcPr><w:tcW w:w=\"$width\" w:type=\"dxa\"/></w:tcPr>"
                    . self::wordParagraph((string) $row[$idx], size: 16, align: $align) . '</w:tc>';
            }
            $xml .= '</w:tr>';
        }
        return $xml . '</w:tbl>';
    }

    private static function wordParagraph(string $text, bool $bold = false, int $size = 18,
                                          string $color = '1F242D', string $align = 'left',
                                          bool $underline = false): string
    {
        $jc = $align === 'left' ? '' : "<w:jc w:val=\"$align\"/>";
        $pPr = "<w:pPr><w:spacing w:before=\"20\" w:after=\"20\"/>$jc</w:pPr>";
        if ($text === '') {
            return "<w:p>$pPr</w:p>";
        }
        $rPr = '<w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/>'
            . ($bold ? '<w:b/>' : '')
            . "<w:color w:val=\"$color\"/><w:sz w:val=\"$size\"/>"
            . ($underline ? '<w:u w:val="single"/>' : '') . '</w:rPr>';
        return "<w:p>$pPr<w:r>$rPr<w:t xml:space=\"preserve\">" . self::xmlEscape($text) . '</w:t></w:r></w:p>';
    }

    /** An image over the whole page width, beyond the page margins. */
    private static function wordBanner(string $name, int $height): string
    {
        return '<w:p><w:pPr><w:spacing w:before="0" w:after="0"/><w:ind w:left="-720" w:right="-720"/></w:pPr>'
            . self::wordImage($name, Pdf::WIDTH, $height) . '</w:p>';
    }

    /** Address and phone above the colour bar. */
    private static function wordContact(array $store): string
    {
        $cells = [
            [500, $store['store_address'] ? 'pin' : '', ''], [6766, '', (string) $store['store_address']],
            [500, $store['store_phone'] ? 'phone' : '', ''], [2700, '', self::phone((string) $store['store_phone'])],
        ];
        $grid = $row = '';
        foreach ($cells as [$width, $image, $text]) {
            $grid .= "<w:gridCol w:w=\"$width\"/>";
            $row .= "<w:tc><w:tcPr><w:tcW w:w=\"$width\" w:type=\"dxa\"/><w:vAlign w:val=\"center\"/></w:tcPr>"
                . ($image ? '<w:p>' . self::wordImage($image, 20, 20) . '</w:p>' : self::wordParagraph($text, bold: true))
                . '</w:tc>';
        }
        return '<w:tbl><w:tblPr><w:tblW w:w="10466" w:type="dxa"/><w:tblLayout w:type="fixed"/>'
            . '<w:tblCellMar><w:left w:w="20" w:type="dxa"/><w:right w:w="20" w:type="dxa"/></w:tblCellMar></w:tblPr>'
            . "<w:tblGrid>$grid</w:tblGrid><w:tr>$row</w:tr></w:tbl>";
    }

    /** Width and height are in points. */
    private static function wordImage(string $name, int $width, int $height): string
    {
        $id = array_search($name, self::IMAGES, true) + 1;
        [$cx, $cy] = [$width * 12700, $height * 12700];
        return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0">'
            . "<wp:extent cx=\"$cx\" cy=\"$cy\"/><wp:docPr id=\"$id\" name=\"$name\"/>"
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . "<pic:pic><pic:nvPicPr><pic:cNvPr id=\"$id\" name=\"$name.jpg\"/><pic:cNvPicPr/></pic:nvPicPr>"
            . "<pic:blipFill><a:blip r:embed=\"$name\"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>"
            . "<pic:spPr><a:xfrm><a:off x=\"0\" y=\"0\"/><a:ext cx=\"$cx\" cy=\"$cy\"/></a:xfrm>"
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
    }

    private static function xmlEscape(string $text): string
    {
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text),
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
