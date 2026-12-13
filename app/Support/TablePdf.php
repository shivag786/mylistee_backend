<?php

namespace App\Support;

/**
 * A plain A4 landscape report as a PDF, written by hand so it needs no PDF
 * library: a title, a few summary lines, then tables that run on to as many
 * pages as they need, with the header row repeated and page numbers.
 *
 * Text is Helvetica; PDF's built-in fonts only know Latin letters, so other
 * scripts come out as "?" (₹ becomes "Rs.").
 */
class TablePdf
{
    private const W = 842.0;

    private const H = 595.0;

    private const M = 32.0;

    /** @var list<list<string>> content streams, one per page */
    private array $pages = [];

    /** @var list<string> */
    private array $ops = [];

    private float $y = 0.0;

    public function __construct(private readonly string $title, private readonly string $subtitle = '')
    {
        $this->newPage();
    }

    /** Label: value pairs, in up to four columns. @param array<string, string> $pairs */
    public function summary(array $pairs): self
    {
        $cols = 4;
        $colW = (self::W - 2 * self::M) / $cols;
        $i = 0;
        foreach ($pairs as $label => $value) {
            if ($i % $cols === 0) {
                $this->need(30);
                $this->y -= 28;
            }
            $x = self::M + ($i % $cols) * $colW;
            $this->text($x, $this->y + 13, $label, 'F1', 7.5, '0.4 g');
            $this->text($x, $this->y, $value, 'F2', 11);
            $i++;
        }
        $this->y -= 10;

        return $this;
    }

    public function heading(string $text): self
    {
        $this->need(40);
        $this->y -= 22;
        $this->text(self::M, $this->y, $text, 'F2', 11);
        $this->y -= 4;

        return $this;
    }

    public function note(string $text): self
    {
        $this->need(16);
        $this->y -= 13;
        $this->text(self::M, $this->y, $text, 'F1', 8, '0.35 g');

        return $this;
    }

    /**
     * A table. Each column: [header, width share, 'l'|'r']. Rows are lists of
     * strings; a row whose first cell starts with "=" is drawn bold (totals).
     *
     * @param  list<array{0: string, 1: float, 2: string}>  $columns
     * @param  list<list<string>>  $rows
     */
    public function table(array $columns, array $rows): self
    {
        $total = array_sum(array_column($columns, 1));
        $width = self::W - 2 * self::M;
        $widths = array_map(fn ($c) => $c[1] / $total * $width, $columns);

        $this->need(40);
        $this->header($columns, $widths);
        if ($rows === []) {
            $this->y -= 14;
            $this->text(self::M + 4, $this->y, 'Nothing in this period.', 'F1', 8, '0.4 g');
        }
        foreach ($rows as $n => $row) {
            if ($this->y - 14 < self::M + 14) {
                $this->newPage();
                $this->header($columns, $widths);
            }
            $bold = str_starts_with((string) ($row[0] ?? ''), '=');
            if ($bold) {
                $row[0] = ltrim((string) $row[0], '=');
            }
            $this->y -= 14;
            if ($bold) {
                $this->ops[] = sprintf('0.93 g %.2f %.2f %.2f 14 re f', self::M, $this->y - 4, $width);
            } elseif ($n % 2 === 1) {
                $this->ops[] = sprintf('0.97 g %.2f %.2f %.2f 14 re f', self::M, $this->y - 4, $width);
            }
            $x = self::M;
            foreach ($columns as $i => [, , $align]) {
                $cell = $this->fit((string) ($row[$i] ?? ''), $widths[$i] - 8, 8);
                $tx = $align === 'r' ? $x + $widths[$i] - 4 - $this->measure($cell, 8) : $x + 4;
                $this->text($tx, $this->y, $cell, $bold ? 'F2' : 'F1', 8);
                $x += $widths[$i];
            }
        }
        $this->y -= 8;

        return $this;
    }

    public function render(): string
    {
        $this->pages[] = $this->ops;
        $count = count($this->pages);
        $kids = [];
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
        ];
        $next = 5;
        foreach ($this->pages as $i => $ops) {
            $ops[] = $this->textOp(self::W - self::M - 60, 18, 'Page '.($i + 1).' of '.$count, 'F1', 7.5, '0.45 g');
            $ops[] = $this->textOp(self::M, 18, 'Listee · '.now()->timezone(config('app.business_timezone', 'Asia/Kolkata'))->format('d M Y, h:i A'), 'F1', 7.5, '0.45 g');
            $stream = implode("\n", $ops);
            $pageId = $next++;
            $contentId = $next++;
            $kids[] = "{$pageId} 0 R";
            $objects[$pageId] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.0f %.0f] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>', self::W, self::H, $contentId);
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.$count.' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$body."\nendobj\n";
        }
        $xref = strlen($pdf);
        $size = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($id = 1; $id < $size; $id++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        return $pdf."trailer\n<< /Size {$size} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    private function newPage(): void
    {
        if ($this->ops !== []) {
            $this->pages[] = $this->ops;
        }
        $this->ops = [];
        $this->y = self::H - self::M;
        $this->y -= 16;
        $this->text(self::M, $this->y, $this->title, 'F2', 15);
        if ($this->subtitle !== '') {
            $this->y -= 14;
            $this->text(self::M, $this->y, $this->subtitle, 'F1', 9, '0.35 g');
        }
        $this->y -= 6;
        $this->ops[] = sprintf('0.75 G 0.6 w %.2f %.2f m %.2f %.2f l S', self::M, $this->y, self::W - self::M, $this->y);
    }

    private function need(float $room): void
    {
        if ($this->y - $room < self::M + 14) {
            $this->newPage();
        }
    }

    /** @param  list<array{0: string, 1: float, 2: string}>  $columns @param list<float> $widths */
    private function header(array $columns, array $widths): void
    {
        $this->y -= 18;
        $this->ops[] = sprintf('0.16 0.2 0.25 rg %.2f %.2f %.2f 16 re f', self::M, $this->y - 5, array_sum($widths));
        $x = self::M;
        foreach ($columns as $i => [$label, , $align]) {
            $cell = $this->fit($label, $widths[$i] - 8, 8);
            $tx = $align === 'r' ? $x + $widths[$i] - 4 - $this->measure($cell, 8, true) : $x + 4;
            $this->text($tx, $this->y, $cell, 'F2', 8, '1 g');
            $x += $widths[$i];
        }
    }

    private function text(float $x, float $y, string $text, string $font, float $size, string $color = '0 g'): void
    {
        $this->ops[] = $this->textOp($x, $y, $text, $font, $size, $color);
    }

    private function textOp(float $x, float $y, string $text, string $font, float $size, string $color = '0 g'): string
    {
        return sprintf('BT /%s %s Tf %s %.2f %.2f Td (%s) Tj ET', $font, $size, $color, $x, $y, $this->escape($text));
    }

    /** Cut text to fit a width, with "..." when cut. */
    private function fit(string $text, float $width, float $size): string
    {
        if ($this->measure($text, $size) <= $width) {
            return $text;
        }
        while ($text !== '' && $this->measure($text.'...', $size) > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return $text.'...';
    }

    /** Rough Helvetica width: digits and most letters ~0.55em, narrow ones less. */
    private function measure(string $text, float $size, bool $bold = false): float
    {
        $w = 0.0;
        foreach (mb_str_split($this->plain($text)) as $c) {
            $w += match (true) {
                str_contains('il.,:;|!\'', $c) => 0.25,
                str_contains('ftrjI ', $c) => 0.32,
                str_contains('mwMW', $c) => 0.85,
                ctype_upper($c) => 0.68,
                default => 0.56,
            };
        }

        return $w * $size * ($bold ? 1.06 : 1.0);
    }

    private function plain(string $text): string
    {
        return str_replace(['₹', '×', '–', '—', '…', '·'], ['Rs.', 'x', '-', '-', '...', '-'], $text);
    }

    private function escape(string $text): string
    {
        $latin = '';
        foreach (mb_str_split($this->plain($text)) as $char) {
            $converted = @iconv('UTF-8', 'Windows-1252//IGNORE', $char);
            $latin .= ($converted === false || $converted === '') ? '?' : $converted;
        }

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $latin);
    }
}
