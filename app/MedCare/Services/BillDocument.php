<?php
declare(strict_types=1);

namespace MedCare\Services;

use MedCare\Branches;
use MedCare\Clock;
use MedCare\Db;
use MedCare\Units;
use ZipArchive;

/** Writes a saved bill as a PDF or Word (.docx) document. */
final class BillDocument
{
    private const PAGE_WIDTH = 595;
    private const PAGE_HEIGHT = 842;
    private const MARGIN = 36;
    private const CONTENT_WIDTH = 523; // 595 - 2 * 36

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
        ];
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

        $pages = [];
        $stream = '';
        $y = self::PAGE_HEIGHT - self::MARGIN;

        $newPage = static function () use (&$pages, &$stream, &$y): void {
            if ($stream !== '') {
                $pages[] = $stream;
            }
            $stream = '';
            $y = self::PAGE_HEIGHT - self::MARGIN;
        };

        $drawText = static function (float $x, float $topY, string $text, int $size = 9, bool $bold = false,
                                    string $align = 'left', string $rgb = '0.12 0.14 0.18') use (&$stream): void {
            $clean = self::pdfText($text);
            $font = $bold ? 'F2' : 'F1';
            $drawX = $x;
            if ($align === 'right') {
                $drawX = $x - self::estimateWidth($clean, $size, $bold);
            }
            $stream .= sprintf("q %s rg BT /%s %d Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET Q\n",
                $rgb, $font, $size, $drawX, $topY, self::pdfEscape($clean));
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

        // Header block
        $leftY = $y - 12;
        $drawText(self::MARGIN, $leftY, (string) $store['store_name'], 13, true, 'left', '0.12 0.10 0.42');
        $leftY -= 14;
        $drawText(self::MARGIN, $leftY, 'Branch: ' . $doc['branch'], 9, true, 'left', '0.00 0.44 0.51');
        $leftY -= 12;
        if ($store['store_address']) {
            foreach (self::wrapText((string) $store['store_address'], 260, 9) as $line) {
                $drawText(self::MARGIN, $leftY, $line, 9);
                $leftY -= 12;
            }
        }
        if ($store['store_phone']) {
            $drawText(self::MARGIN, $leftY, 'Phone: ' . $store['store_phone'], 9);
            $leftY -= 12;
        }
        $drawText(self::MARGIN, $leftY, 'GSTIN: ' . ($store['gst_number'] ?: '____________________'), 9);
        $leftY -= 12;

        $rightX = self::PAGE_WIDTH - self::MARGIN;
        $rightY = $y - 12;
        $drawText($rightX, $rightY, 'TAX INVOICE', 13, true, 'right', '0.00 0.44 0.51');
        $rightY -= 15;
        $meta = [
            'Bill no.: ' . $bill['bill_no'],
            'Date: ' . Clock::displayDatetime($bill['bill_date']),
            'Billed by: ' . $bill['username'] . ($bill['role'] === 'ADMIN' ? ' (Admin)' : ''),
            'Customer: ' . ($bill['customer_name'] ?: 'Walk-in'),
        ];
        if ($bill['customer_phone']) {
            $meta[] = 'Phone: ' . $bill['customer_phone'];
        }
        if ($bill['bill_type']) {
            $meta[] = $bill['bill_type'] . ($bill['patient_no'] ? ': ' . $bill['patient_no'] : '');
        }
        if ($bill['doctor_name']) {
            $meta[] = 'Doctor: ' . $bill['doctor_name'];
        }
        if ($bill['prescription_ref']) {
            $meta[] = 'Prescription: ' . $bill['prescription_ref'];
        }
        foreach ($meta as $line) {
            $drawText($rightX, $rightY, $line, 9, str_starts_with($line, 'Bill no.:'), 'right');
            $rightY -= 12;
        }

        $y = min($leftY, $rightY) - 6;
        $drawLine(self::MARGIN, $y, self::PAGE_WIDTH - self::MARGIN, $y, '0.78 0.82 0.87', 0.9);
        $y -= 14;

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

        $drawTableHeader = static function () use (&$y, $cols, $drawRect, $drawText): void {
            $drawRect(self::MARGIN, $y - 16, self::CONTENT_WIDTH, 18, '0.92 0.96 0.96', '0.82 0.86 0.90');
            $x = self::MARGIN;
            foreach ($cols as [$label, $width, $align]) {
                $tx = $align === 'right' ? $x + $width - 4 : $x + 4;
                $drawText($tx, $y - 10, $label, 8, true, $align, '0.12 0.10 0.42');
                $x += $width;
            }
            $y -= 18;
        };

        $drawTableHeader();

        foreach ($items as $item) {
            $nameLines = self::wrapText((string) $item['product_name'], $cols[0][1] - 8, 8);
            $rowHeight = max(16, count($nameLines) * 10 + 6);
            if ($y - $rowHeight < self::MARGIN + 20) {
                $newPage();
                $drawText(self::MARGIN, $y - 10, 'Bill ' . $bill['bill_no'] . ' (continued)', 10, true, 'left', '0.12 0.10 0.42');
                $y -= 20;
                $drawTableHeader();
            }

            $drawRect(self::MARGIN, $y - $rowHeight, self::CONTENT_WIDTH, $rowHeight, '', '0.88 0.90 0.93');
            $values = $hasDiscount
                ? [
                    $nameLines,
                    (string) $item['hsn_code'],
                    (string) $item['batch_no'],
                    Clock::displayDate($item['expiry_date']),
                    (string) $item['quantity'],
                    Units::rupees($item['mrp']),
                    Units::rupees($item['rate']),
                    Units::formatRate($item['gst_rate']) . '%',
                    Units::rupees($item['quantity'] * $item['rate']),
                    '-' . Units::rupees($item['discount']),
                    Units::rupees($item['amount']),
                ]
                : [
                    $nameLines,
                    (string) $item['hsn_code'],
                    (string) $item['batch_no'],
                    Clock::displayDate($item['expiry_date']),
                    (string) $item['quantity'],
                    Units::rupees($item['mrp']),
                    Units::rupees($item['rate']),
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
        $neededHeight = max(count($gst) * 15 + 45, 130);
        if ($y - $neededHeight < self::MARGIN) {
            $newPage();
        }
        $y -= 14;

        // Left: GST breakup
        $gstCols = [['GST rate', 58, 'left'], ['Taxable', 68, 'right'], ['CGST', 62, 'right'], ['SGST', 62, 'right']];
        $gstY = $y;
        $drawRect(self::MARGIN, $gstY - 16, 250, 16, '0.94 0.96 0.98', '0.82 0.86 0.90');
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
        $totRight = self::PAGE_WIDTH - self::MARGIN;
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

        $pages[] = $stream;
        self::writePdfFile($pages, $file);
    }

    private static function writePdfFile(array $pageStreams, string $file): void
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $kids = [];
        $nextId = 5;
        foreach ($pageStreams as $stream) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $kids[] = "$pageId 0 R";
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_WIDTH . ' ' . self::PAGE_HEIGHT
                . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
            $objects[$contentId] = "<< /Length " . strlen($stream) . " >>\nstream\n$stream\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0 => 0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $xrefPos = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n$xrefPos\n%%EOF\n";

        if (file_put_contents($file, $pdf) === false) {
            throw new \RuntimeException('The PDF file cannot be written.');
        }
    }

    private static function pdfMoney(int $paise): string
    {
        return str_replace('₹', 'Rs. ', Units::formatMoney($paise));
    }

    private static function pdfText(string $text): string
    {
        $text = strtr($text, ['₹' => 'Rs. ', '–' => '-', '—' => '-', '·' => '-', '’' => "'", '‘' => "'", '“' => '"', '”' => '"']);
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $text = $converted !== false ? $converted : preg_replace('/[^\x20-\x7E]/', ' ', $text);
        return (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', (string) $text);
    }

    private static function pdfEscape(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    private static function estimateWidth(string $text, int $size, bool $bold): float
    {
        $factor = $bold ? 0.56 : 0.52;
        $units = 0.0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            $units += match (true) {
                str_contains('ilI1.,:;|! ', $ch) => 0.30,
                str_contains('MWmw@%', $ch) => 0.85,
                ctype_upper($ch) => 0.68,
                default => $factor,
            };
        }
        return $units * $size;
    }

    /** @return list<string> */
    private static function wrapText(string $text, float $maxWidth, int $size): array
    {
        $clean = trim(self::pdfText($text));
        if ($clean === '') {
            return [''];
        }
        $lines = [];
        $current = '';
        foreach (preg_split('/\s+/', $clean) ?: [] as $word) {
            $candidate = $current === '' ? $word : "$current $word";
            if ($current !== '' && self::estimateWidth($candidate, $size, false) > $maxWidth) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        return $lines;
    }

    // --- Word (.docx) writer ---------------------------------------------------

    public static function writeWord(array $doc, string $file): void
    {
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The Word document cannot be written.');
        }

        $logoFile = PORTAL_ROOT . '/assets/img/logo.png';
        $hasLogo = is_file($logoFile);

        $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
        $package = 'http://schemas.openxmlformats.org/package/2006';
        $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $wml = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

        $zip->addFromString('[Content_Types].xml', $head . "<Types xmlns=\"$package/content-types\">"
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . ($hasLogo ? '<Default Extension="png" ContentType="image/png"/>' : '')
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', $head . "<Relationships xmlns=\"$package/relationships\">"
            . "<Relationship Id=\"rId1\" Type=\"$office/officeDocument\" Target=\"word/document.xml\"/></Relationships>");

        $docRels = $hasLogo
            ? "<Relationship Id=\"rId1\" Type=\"$office/image\" Target=\"media/logo.png\"/>"
            : '';
        $zip->addFromString('word/_rels/document.xml.rels', $head
            . "<Relationships xmlns=\"$package/relationships\">$docRels</Relationships>");
        if ($hasLogo) {
            $zip->addFile($logoFile, 'word/media/logo.png');
        }

        $zip->addFromString('word/document.xml', $head . self::wordDocumentXml($doc, $wml, $hasLogo));
        if (!$zip->close()) {
            throw new \RuntimeException('The Word document cannot be written.');
        }
    }

    private static function wordDocumentXml(array $doc, string $wml, bool $hasLogo): string
    {
        $bill = $doc['bill'];
        $store = $doc['store'];
        $items = $doc['items'];
        $gst = $doc['gst'];
        $balance = $doc['balance'];
        $hasDiscount = (bool) $bill['discount'];
        $isCredit = $bill['payment_mode'] === Billing::CREDIT;

        $leftLines = [
            self::wordParagraph($store['store_name'], bold: true, size: 24, color: '1E196A'),
            self::wordParagraph('Branch: ' . $doc['branch'], bold: true, size: 18, color: '007181'),
        ];
        if ($store['store_address']) {
            $leftLines[] = self::wordParagraph($store['store_address'], size: 18);
        }
        if ($store['store_phone']) {
            $leftLines[] = self::wordParagraph('Phone: ' . $store['store_phone'], size: 18);
        }
        $leftLines[] = self::wordParagraph('GSTIN: ' . ($store['gst_number'] ?: '____________________'), size: 18);
        if ($hasLogo) {
            array_unshift($leftLines, self::wordLogoParagraph());
        }

        $rightLines = [
            self::wordParagraph('Tax invoice', bold: true, size: 24, color: '007181', align: 'right'),
            self::wordParagraph('Bill no.: ' . $bill['bill_no'], bold: true, size: 18, align: 'right'),
            self::wordParagraph('Date: ' . Clock::displayDatetime($bill['bill_date']), size: 18, align: 'right'),
            self::wordParagraph('Billed by: ' . $bill['username'] . ($bill['role'] === 'ADMIN' ? ' (Admin)' : ''), size: 18, align: 'right'),
            self::wordParagraph('Customer: ' . ($bill['customer_name'] ?: 'Walk-in'), size: 18, align: 'right'),
        ];
        if ($bill['customer_phone']) {
            $rightLines[] = self::wordParagraph('Phone: ' . $bill['customer_phone'], size: 18, align: 'right');
        }
        if ($bill['bill_type']) {
            $rightLines[] = self::wordParagraph($bill['bill_type'] . ($bill['patient_no'] ? ': ' . $bill['patient_no'] : ''), size: 18, align: 'right');
        }
        if ($bill['doctor_name']) {
            $rightLines[] = self::wordParagraph('Doctor: ' . $bill['doctor_name'], size: 18, align: 'right');
        }
        if ($bill['prescription_ref']) {
            $rightLines[] = self::wordParagraph('Prescription: ' . $bill['prescription_ref'], size: 18, align: 'right');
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
                    $item['product_name'], $item['hsn_code'], $item['batch_no'], Clock::displayDate($item['expiry_date']),
                    (string) $item['quantity'], Units::rupees($item['mrp']), Units::rupees($item['rate']),
                    Units::formatRate($item['gst_rate']) . '%', Units::rupees($item['quantity'] * $item['rate']),
                    '-' . Units::rupees($item['discount']), Units::rupees($item['amount']),
                ]
                : [
                    $item['product_name'], $item['hsn_code'], $item['batch_no'], Clock::displayDate($item['expiry_date']),
                    (string) $item['quantity'], Units::rupees($item['mrp']), Units::rupees($item['rate']),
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

        return "<w:document xmlns:w=\"$wml\" "
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" '
            . 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<w:body>'
            . $headerTable
            . self::wordParagraph('', size: 12)
            . $itemsTable
            . self::wordParagraph('', size: 12)
            . $bottomTable
            . self::wordParagraph('Prices include GST.', size: 16, color: '5A637A')
            . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720"/></w:sectPr>'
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
                . '<w:shd w:val="clear" w:color="auto" w:fill="EAF4F5"/></w:tcPr>'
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
                                          string $color = '1F242D', string $align = 'left'): string
    {
        $jc = $align === 'right' ? '<w:jc w:val="right"/>' : '';
        $pPr = "<w:pPr>{$jc}<w:spacing w:before=\"20\" w:after=\"20\"/></w:pPr>";
        if ($text === '') {
            return "<w:p>$pPr</w:p>";
        }
        $rPr = '<w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/>'
            . ($bold ? '<w:b/>' : '')
            . "<w:color w:val=\"$color\"/><w:sz w:val=\"$size\"/></w:rPr>";
        return "<w:p>$pPr<w:r>$rPr<w:t xml:space=\"preserve\">" . self::xmlEscape($text) . '</w:t></w:r></w:p>';
    }

    private static function wordLogoParagraph(): string
    {
        // 160x48 px approx in EMUs (1 px ~ 9525 EMU)
        $cx = 1524000;
        $cy = 457200;
        return '<w:p><w:pPr><w:spacing w:before="0" w:after="60"/></w:pPr><w:r><w:drawing>'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0">'
            . "<wp:extent cx=\"$cx\" cy=\"$cy\"/><wp:docPr id=\"1\" name=\"Logo\"/>"
            . '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic><pic:nvPicPr><pic:cNvPr id="0" name="logo.png"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . "<pic:spPr><a:xfrm><a:off x=\"0\" y=\"0\"/><a:ext cx=\"$cx\" cy=\"$cy\"/></a:xfrm>"
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
    }

    private static function xmlEscape(string $text): string
    {
        return htmlspecialchars((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text),
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
