<?php

namespace App\Support;

/**
 * A plain one-page bill as a PDF, written by hand so it needs no PDF library:
 * a receipt-width page whose height grows with the items. The body is in
 * Courier (fixed width) so amounts line up on the right. PDF's built-in fonts
 * only know Latin letters, so other scripts come out as "?" — the bill link in
 * the message shows everything in full.
 *
 * Lines are [text, style] with style 'title' | 'bold' | 'normal' | 'small' |
 * 'rule'; a [left, right] pair puts the right part against the right edge.
 */
class BillPdf
{
    private const WIDTH = 300.0;

    private const MARGIN = 20.0;

    /** Characters per line in Courier 9pt across the page. */
    private const COLS = 47;

    /** @var list<array{0: string, 1: string}> */
    private array $lines = [];

    public function title(string $text): self
    {
        foreach ($this->wrap($text, 30) as $part) {
            $this->lines[] = [$part, 'title'];
        }

        return $this;
    }

    public function text(string $text, string $style = 'normal'): self
    {
        foreach ($this->wrap($text, $style === 'small' ? 54 : self::COLS) as $part) {
            $this->lines[] = [$part, $style];
        }

        return $this;
    }

    /** Text on the left, an amount against the right edge. */
    public function row(string $left, string $right, bool $bold = false): self
    {
        $room = self::COLS - mb_strlen($right) - 1;
        $parts = $this->wrap($left, max(10, $room));
        foreach ($parts as $i => $part) {
            $line = $i === count($parts) - 1
                ? $part.str_repeat(' ', max(1, self::COLS - mb_strlen($part) - mb_strlen($right))).$right
                : $part;
            $this->lines[] = [$line, $bold ? 'bold' : 'normal'];
        }

        return $this;
    }

    public function rule(): self
    {
        $this->lines[] = ['', 'rule'];

        return $this;
    }

    public function gap(): self
    {
        $this->lines[] = ['', 'gap'];

        return $this;
    }

    public function render(): string
    {
        $heights = ['title' => 20.0, 'bold' => 13.0, 'normal' => 13.0, 'small' => 11.0, 'rule' => 10.0, 'gap' => 8.0];
        $height = self::MARGIN * 2;
        foreach ($this->lines as [, $style]) {
            $height += $heights[$style];
        }
        $height = max(200.0, $height);

        $ops = [];
        $y = $height - self::MARGIN;
        foreach ($this->lines as [$text, $style]) {
            $y -= $heights[$style];
            if ($style === 'rule') {
                $ly = $y + 4;
                $ops[] = sprintf('0.6 G 0.5 w %.2f %.2f m %.2f %.2f l S', self::MARGIN, $ly, self::WIDTH - self::MARGIN, $ly);

                continue;
            }
            if ($style === 'gap' || $text === '') {
                continue;
            }
            [$font, $size] = match ($style) {
                'title' => ['F2', 15],
                'bold' => ['F3', 9],
                'small' => ['F1', 7.5],
                default => ['F1', 9],
            };
            $ops[] = sprintf('BT /%s %s Tf 0 g %.2f %.2f Td (%s) Tj ET', $font, $size, self::MARGIN, $y, $this->escape($text));
        }
        $stream = implode("\n", $ops);

        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 4 0 R /F2 5 0 R /F3 6 0 R >> >> /Contents 7 0 R >>', self::WIDTH, $height),
            '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Courier-Bold /Encoding /WinAnsiEncoding >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream",
        ];

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer'."\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
    }

    /** @return list<string> */
    private function wrap(string $text, int $width): array
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if ($text === '') {
            return [''];
        }
        $out = [];
        $line = '';
        foreach (explode(' ', $text) as $word) {
            while (mb_strlen($word) > $width) {
                if ($line !== '') {
                    $out[] = $line;
                    $line = '';
                }
                $out[] = mb_substr($word, 0, $width);
                $word = mb_substr($word, $width);
            }
            $try = $line === '' ? $word : $line.' '.$word;
            if (mb_strlen($try) > $width) {
                $out[] = $line;
                $line = $word;
            } else {
                $line = $try;
            }
        }
        $out[] = $line;

        return $out;
    }

    /** UTF-8 to the fonts' Windows-1252, with PDF string escapes. */
    private function escape(string $text): string
    {
        $text = str_replace(['₹', '×', '–', '—', '…'], ['Rs.', 'x', '-', '-', '...'], $text);
        $latin = '';
        foreach (mb_str_split($text) as $char) {
            $converted = @iconv('UTF-8', 'Windows-1252//IGNORE', $char);
            $latin .= ($converted === false || $converted === '') ? '?' : $converted;
        }

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $latin);
    }
}
