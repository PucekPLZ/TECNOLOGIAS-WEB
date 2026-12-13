<?php

/*
|--------------------------------------------------------------------------
| Zero-dependency PDF 1.4 generator (A4, Helvetica / Helvetica-Bold, WinAnsi)
|--------------------------------------------------------------------------
| Builds valid multi-page PDF documents in pure PHP (no Composer required)
| so invoice downloads and email attachments work out of the box on XAMPP.
|--------------------------------------------------------------------------
*/

class SimplePdf
{
    private const PAGE_WIDTH = 595.28;
    private const PAGE_HEIGHT = 841.89;

    /** @var string[] */
    private array $pages = [];
    private int $currentPage = -1;
    private float $y = 50.0;

    public function __construct()
    {
        $this->addPage();
    }

    public function addPage(): void
    {
        $this->pages[] = '';
        $this->currentPage = count($this->pages) - 1;
        $this->y = 48.0;
    }

    public function getY(): float
    {
        return $this->y;
    }

    public function setY(float $y): void
    {
        $this->y = $y;
    }

    public function ensureSpace(float $heightNeeded, float $bottomMargin = 54.0): void
    {
        if ($this->y + $heightNeeded > self::PAGE_HEIGHT - $bottomMargin) {
            $this->addPage();
        }
    }

    private function pdfY(float $topY): float
    {
        return self::PAGE_HEIGHT - $topY;
    }

    private function encodeText(string $text): string
    {
        $converted = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text);
        if ($converted === false) {
            $converted = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
        }

        return strtr($converted, [
            '\\' => '\\\\',
            '(' => '\\(',
            ')' => '\\)',
            "\r" => ' ',
            "\n" => ' ',
        ]);
    }

    /* Approximate string width in points for Helvetica/Helvetica-Bold. */
    private function estimateWidth(string $text, float $fontSize, bool $bold): float
    {
        $len = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        $factor = $bold ? 0.54 : 0.50;
        return $len * $fontSize * $factor;
    }

    public function rect(float $x, float $topY, float $width, float $height, array $fillRgb = [255, 255, 255], ?array $strokeRgb = null): void
    {
        $py = self::PAGE_HEIGHT - $topY - $height;
        $cmd = sprintf(
            "q %.3f %.3f %.3f rg %.2f %.2f %.2f %.2f re ",
            $fillRgb[0] / 255, $fillRgb[1] / 255, $fillRgb[2] / 255,
            $x, $py, $width, $height
        );
        if ($strokeRgb !== null) {
            $cmd .= sprintf(
                "%.3f %.3f %.3f RG 0.6 w B Q\n",
                $strokeRgb[0] / 255, $strokeRgb[1] / 255, $strokeRgb[2] / 255
            );
        } else {
            $cmd .= "f Q\n";
        }
        $this->pages[$this->currentPage] .= $cmd;
    }

    public function line(float $x1, float $topY1, float $x2, float $topY2, array $rgb = [220, 224, 218], float $width = 0.7): void
    {
        $this->pages[$this->currentPage] .= sprintf(
            "q %.3f %.3f %.3f RG %.2f w %.2f %.2f m %.2f %.2f l S Q\n",
            $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255,
            $width,
            $x1, $this->pdfY($topY1),
            $x2, $this->pdfY($topY2)
        );
    }

    public function text(float $x, float $topY, string $text, float $size = 10.0, bool $bold = false, array $rgb = [16, 47, 58], string $align = 'left'): void
    {
        $font = $bold ? 'F2' : 'F1';
        $drawX = $x;
        if ($align === 'right') {
            $drawX -= $this->estimateWidth($text, $size, $bold);
        } elseif ($align === 'center') {
            $drawX -= $this->estimateWidth($text, $size, $bold) / 2;
        }

        $encoded = $this->encodeText($text);
        $this->pages[$this->currentPage] .= sprintf(
            "BT /%s %.2f Tf %.3f %.3f %.3f rg 1 0 0 1 %.2f %.2f Tm (%s) Tj ET\n",
            $font, $size,
            $rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255,
            $drawX, $this->pdfY($topY),
            $encoded
        );
    }

    /** @return string[] */
    public function wrapText(string $text, float $maxWidth, float $size = 10.0, bool $bold = false): array
    {
        $words = preg_split('/\s+/', trim($text)) ?: [];
        if (!$words) {
            return [''];
        }

        $lines = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : "$current $word";
            if ($this->estimateWidth($candidate, $size, $bold) <= $maxWidth || $current === '') {
                $current = $candidate;
            } else {
                $lines[] = $current;
                $current = $word;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines;
    }

    public function output(): string
    {
        $objects = [];

        // 1: Catalog, 2: Pages, 3: Helvetica, 4: Helvetica-Bold
        $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
        $objects[3] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
        $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";

        $pageIds = [];
        $nextId = 5;

        foreach ($this->pages as $stream) {
            $contentId = $nextId++;
            $pageId = $nextId++;

            $objects[$contentId] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 "
                . sprintf('%.2f %.2f', self::PAGE_WIDTH, self::PAGE_HEIGHT)
                . "] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents $contentId 0 R >>";

            $pageIds[] = "$pageId 0 R";
        }

        $objects[2] = "<< /Type /Pages /Kids [" . implode(' ', $pageIds) . "] /Count " . count($pageIds) . " >>";
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";

        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n";
        $pdf .= "startxref\n$xrefOffset\n%%EOF\n";

        return $pdf;
    }
}
