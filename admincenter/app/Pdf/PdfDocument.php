<?php
declare(strict_types=1);

namespace Admincenter\Pdf;

/**
 * Sehr kleiner PDF-Schreiber (PDF 1.4) ohne Fremdbibliothek: A4-Seiten, Text in Helvetica
 * (normal/fett, deutsche Umlaute und € über WinAnsi), Linien, Flächen und ein JPEG-Bild.
 * Koordinaten in Punkt, Ursprung oben links (wird intern umgerechnet).
 */
final class PdfDocument
{
    public const WIDTH = 595.28;
    public const HEIGHT = 841.89;

    /** Zeichenbreiten Helvetica / Helvetica-Bold (1/1000 em) für ASCII 32–126 */
    private const W_REG = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584];
    private const W_BOLD = [278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611, 975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556, 333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611, 611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584];
    /** Breiten für WinAnsi-Zeichen über 127, die in Angeboten vorkommen */
    private const W_EXTRA = [
        0x80 => [556, 556], 0x84 => [333, 500], 0x93 => [333, 500], 0x94 => [333, 500], 0x96 => [556, 556], 0x97 => [1000, 1000],
        0x95 => [350, 350], 0xA7 => [556, 556], 0xB0 => [400, 400], 0xB7 => [278, 278], 0xD7 => [584, 584],
        0xC4 => [667, 722], 0xD6 => [778, 778], 0xDC => [722, 722], 0xE4 => [556, 556], 0xF6 => [556, 611], 0xFC => [556, 611], 0xDF => [611, 611],
        0xE9 => [556, 556], 0xE8 => [556, 556], 0xE0 => [556, 556], 0xE1 => [556, 556], 0xE7 => [500, 556],
    ];

    /** @var list<string> Inhalt je Seite */
    private array $pages = [];
    private ?string $jpeg = null;
    private int $jpegW = 0;
    private int $jpegH = 0;
    private string $title;

    public function __construct(string $title = '')
    {
        $this->title = $title;
    }

    public function addPage(): void
    {
        $this->pages[] = '';
    }

    public function pageCount(): int
    {
        return count($this->pages);
    }

    /** Text an einer Stelle; $align: L, R oder C bezogen auf x. */
    public function text(float $x, float $y, string $text, float $size = 10, bool $bold = false, string $align = 'L', string $color = '#1c2733', int $page = -1): void
    {
        $enc = self::encode($text);
        if ($align !== 'L') {
            $w = $this->widthEncoded($enc, $size, $bold);
            $x -= $align === 'R' ? $w : $w / 2;
        }
        [$r, $g, $b] = self::rgb($color);
        $this->out(sprintf("BT %.3F %.3F %.3F rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET\n", $r, $g, $b, $bold ? 'F2' : 'F1', $size, $x, self::HEIGHT - $y, self::escape($enc)), $page);
    }

    public function line(float $x1, float $y1, float $x2, float $y2, float $width = 0.5, string $color = '#dde2e7'): void
    {
        [$r, $g, $b] = self::rgb($color);
        $this->out(sprintf("%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S\n", $r, $g, $b, $width, $x1, self::HEIGHT - $y1, $x2, self::HEIGHT - $y2));
    }

    public function rect(float $x, float $y, float $w, float $h, string $fill): void
    {
        [$r, $g, $b] = self::rgb($fill);
        $this->out(sprintf("%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f\n", $r, $g, $b, $x, self::HEIGHT - $y - $h, $w, $h));
    }

    /** JPEG-Daten setzen (ein Bild je Dokument genügt für das Logo). */
    public function setJpeg(string $data): bool
    {
        $info = @getimagesizefromstring($data);
        if ($info === false || $info[2] !== IMAGETYPE_JPEG) {
            return false;
        }
        $this->jpeg = $data;
        $this->jpegW = (int) $info[0];
        $this->jpegH = (int) $info[1];
        return true;
    }

    /** Bild in eine Box einpassen; gibt die tatsächliche Breite zurück. */
    public function image(float $x, float $y, float $maxW, float $maxH, int $page = -1): float
    {
        if ($this->jpeg === null) {
            return 0;
        }
        $scale = min($maxW / $this->jpegW, $maxH / $this->jpegH);
        $w = $this->jpegW * $scale;
        $h = $this->jpegH * $scale;
        $this->out(sprintf("q %.2F 0 0 %.2F %.2F %.2F cm /Im1 Do Q\n", $w, $h, $x, self::HEIGHT - $y - $h), $page);
        return $w;
    }

    public function width(string $text, float $size, bool $bold = false): float
    {
        return $this->widthEncoded(self::encode($text), $size, $bold);
    }

    /**
     * Text in Zeilen umbrechen, die höchstens $maxWidth breit sind (Absätze bleiben erhalten).
     * @return list<string>
     */
    public function wrap(string $text, float $maxWidth, float $size, bool $bold = false): array
    {
        $lines = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $para) {
            $line = '';
            foreach (preg_split('/ +/', $para) ?: [] as $word) {
                $try = $line === '' ? $word : "$line $word";
                if ($this->width($try, $size, $bold) <= $maxWidth) {
                    $line = $try;
                    continue;
                }
                if ($line !== '') {
                    $lines[] = $line;
                }
                // sehr lange Wörter hart trennen
                while ($this->width($word, $size, $bold) > $maxWidth && mb_strlen($word) > 1) {
                    $cut = mb_strlen($word);
                    while ($cut > 1 && $this->width(mb_substr($word, 0, $cut), $size, $bold) > $maxWidth) {
                        $cut--;
                    }
                    $lines[] = mb_substr($word, 0, $cut);
                    $word = mb_substr($word, $cut);
                }
                $line = $word;
            }
            $lines[] = $line;
        }
        return $lines;
    }

    public function output(): string
    {
        if (!$this->pages) {
            $this->addPage();
        }
        $objects = [];
        $n = count($this->pages);
        // 1 Katalog, 2 Seitenbaum, 3/4 Schriften, 5 Bild, 6 Info, danach je Seite: Seite + Inhalt
        $kids = [];
        for ($i = 0; $i < $n; $i++) {
            $kids[] = (7 + $i * 2) . ' 0 R';
        }
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . "] /Count $n >>";
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objects[5] = $this->jpeg !== null
            ? "<< /Type /XObject /Subtype /Image /Width {$this->jpegW} /Height {$this->jpegH} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($this->jpeg) . " >>\nstream\n" . $this->jpeg . "\nendstream"
            : '<< >>';
        $objects[6] = '<< /Title (' . self::escape(self::encode($this->title)) . ') /Producer (WEITBLICK Admincenter) /CreationDate (D:' . gmdate('YmdHis') . "Z) >>";
        $resources = '<< /Font << /F1 3 0 R /F2 4 0 R >>' . ($this->jpeg !== null ? ' /XObject << /Im1 5 0 R >>' : '') . ' >>';
        foreach ($this->pages as $i => $content) {
            $pageObj = 7 + $i * 2;
            $stream = (string) gzcompress($content);
            $objects[$pageObj] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources %s /Contents %d 0 R >>', self::WIDTH, self::HEIGHT, $resources, $pageObj + 1);
            $objects[$pageObj + 1] = '<< /Length ' . strlen($stream) . " /Filter /FlateDecode >>\nstream\n" . $stream . "\nendstream";
        }
        ksort($objects);
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "$num 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 $count\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size $count /Root 1 0 R /Info 6 0 R >>\nstartxref\n$xref\n%%EOF\n";
        return $pdf;
    }

    private function out(string $s, int $page = -1): void
    {
        if (!$this->pages) {
            $this->addPage();
        }
        $idx = $page < 0 ? count($this->pages) - 1 : $page;
        $this->pages[$idx] .= $s;
    }

    private function widthEncoded(string $enc, float $size, bool $bold): float
    {
        $w = 0;
        $len = strlen($enc);
        for ($i = 0; $i < $len; $i++) {
            $c = ord($enc[$i]);
            if ($c >= 32 && $c <= 126) {
                $w += ($bold ? self::W_BOLD : self::W_REG)[$c - 32];
            } else {
                $w += self::W_EXTRA[$c][$bold ? 1 : 0] ?? 556;
            }
        }
        return $w * $size / 1000;
    }

    /** UTF-8 → WinAnsi (Windows-1252); nicht darstellbare Zeichen werden zu "?". */
    public static function encode(string $s): string
    {
        $s = strtr($s, ["\u{2009}" => ' ', "\u{202F}" => ' ', "\u{00A0}" => ' ', "\t" => '    ']);
        $s = preg_replace('/[\x00-\x08\x0A-\x1F\x7F]/u', '', $s) ?? '';
        $out = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $s);
        return $out === false ? (string) mb_convert_encoding($s, 'Windows-1252', 'UTF-8') : $out;
    }

    private static function escape(string $s): string
    {
        return strtr($s, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '']);
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function rgb(string $hex): array
    {
        if (!preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m)) {
            return [0, 0, 0];
        }
        return [hexdec($m[1]) / 255, hexdec($m[2]) / 255, hexdec($m[3]) / 255];
    }
}
