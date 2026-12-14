<?php
declare(strict_types=1);

namespace Portal;

/** Writes PDF 1.4 files with the standard font Helvetica (F1) and its bold type (F2). Sizes are in points. */
final class Pdf
{
    public const WIDTH = 595;
    public const HEIGHT = 842;
    /** Widths of the PDF fonts Helvetica and Helvetica-Bold, from space to ~, in thousandths. */
    private const REGULAR_WIDTHS = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556,
        556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667,
        611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667,
        667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500,
        222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584,
    ];
    private const BOLD_WIDTHS = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556,
        556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667,
        611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667,
        667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556,
        278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584,
    ];

    /** Draws an image that is given to write() under this name. */
    public static function image(string $name, float $x, float $y, float $width, float $height): string
    {
        return sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q\n", $width, $height, $x, $y, $name);
    }

    /** Draws one line of text. With $align "right" it ends at $x, with "center" $x is its middle. */
    public static function line(float $x, float $y, string $text, int $size = 9, bool $bold = false,
                                string $align = 'left', string $rgb = '0.12 0.14 0.18'): string
    {
        $text = self::text($text);
        $width = $align === 'left' ? 0 : self::textWidth($text, $size, $bold);
        return sprintf("q %s rg BT /%s %d Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET Q\n", $rgb, $bold ? 'F2' : 'F1', $size,
            $x - ($align === 'center' ? $width / 2 : $width), $y, self::escape($text));
    }

    /** Draws a rectangle with a fill colour, a border colour or both. */
    public static function box(float $x, float $y, float $width, float $height, string $fill = '',
                               string $border = ''): string
    {
        return 'q ' . ($fill === '' ? '' : "$fill rg ") . ($border === '' ? '' : "$border RG 0.6 w ")
            . sprintf("%.2F %.2F %.2F %.2F re %s Q\n", $x, $y, $width, $height,
                $fill === '' ? 'S' : ($border === '' ? 'f' : 'B'));
    }

    /**
     * @param list<string> $pageStreams
     * @param array<string, string> $images name => .jpg file
     */
    public static function write(array $pageStreams, array $images, string $file, int $width = self::WIDTH,
                                 int $height = self::HEIGHT): void
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $kids = [];
        $nextId = 5;
        $imageList = '';
        foreach ($images as $name => $imageFile) {
            $data = (string) file_get_contents($imageFile);
            [$imageWidth, $imageHeight] = getimagesizefromstring($data);
            $imageList .= "/$name $nextId 0 R ";
            $objects[$nextId++] = "<< /Type /XObject /Subtype /Image /Width $imageWidth /Height $imageHeight "
                . '/ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen($data)
                . " >>\nstream\n$data\nendstream";
        }
        foreach ($pageStreams as $stream) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $kids[] = "$pageId 0 R";
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . $width . ' ' . $height
                . '] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /XObject << ' . $imageList . '>> >> /Contents '
                . $contentId . ' 0 R >>';
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream";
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

    /** Text in the character set of the PDF fonts. */
    public static function text(string $text): string
    {
        $text = strtr($text, ['₹' => 'Rs. ', '–' => '-', '—' => '-', '·' => '-', '’' => "'", '‘' => "'", '“' => '"', '”' => '"']);
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        $text = $converted !== false ? $converted : preg_replace('/[^\x20-\x7E]/', ' ', $text);
        return (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', (string) $text);
    }

    public static function escape(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    public static function textWidth(string $text, int $size, bool $bold): float
    {
        $widths = $bold ? self::BOLD_WIDTHS : self::REGULAR_WIDTHS;
        $units = 0;
        foreach (str_split($text) as $character) {
            $units += $widths[ord($character) - 32] ?? 600;
        }
        return $units * $size / 1000;
    }

    /** @return list<string> */
    public static function wrap(string $text, float $maxWidth, int $size): array
    {
        $clean = trim(self::text($text));
        if ($clean === '') {
            return [''];
        }
        $lines = [];
        $current = '';
        foreach (preg_split('/\s+/', $clean) ?: [] as $word) {
            $candidate = $current === '' ? $word : "$current $word";
            if ($current !== '' && self::textWidth($candidate, $size, false) > $maxWidth) {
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
}
