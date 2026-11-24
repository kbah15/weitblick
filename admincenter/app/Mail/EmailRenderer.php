<?php
declare(strict_types=1);

namespace Admincenter\Mail;

/**
 * Macht aus dem Vorlagentext eine HTML-Mail (Tabellenlayout, Inline-Styles – so sieht sie
 * in Outlook, Gmail und am Handy gleich aus) und eine reine Textfassung.
 */
final class EmailRenderer
{
    public static function html(string $subject, string $body): string
    {
        $d = MailDesign::all();
        $primary = MailDesign::isColor($d['mail.color_primary']) ? $d['mail.color_primary'] : '#0f4c75';
        $bg = MailDesign::isColor($d['mail.color_background']) ? $d['mail.color_background'] : '#f4f6f8';
        $brand = self::esc($d['mail.brand_name']);
        $logo = trim($d['mail.logo_url']);
        $header = $logo !== '' && preg_match('#^https?://#i', $logo)
            ? '<img src="' . self::esc($logo) . '" alt="' . $brand . '" style="max-height:56px;max-width:240px;border:0;display:block;">'
            : '<span style="font-size:22px;font-weight:700;letter-spacing:1px;color:#ffffff;">' . $brand . '</span>';
        $headerBg = $logo !== '' ? '#ffffff' : $primary;
        $content = self::blocks($body, $primary);
        $footer = nl2br(self::esc($d['mail.footer']), false);

        return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::esc($subject) . '</title></head>'
            . '<body style="margin:0;padding:0;background:' . $bg . ';">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . $bg . ';"><tr><td align="center" style="padding:24px 12px;">'
            . '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:8px;overflow:hidden;font-family:Segoe UI,Arial,Helvetica,sans-serif;color:#1c2733;">'
            . '<tr><td style="background:' . $headerBg . ';padding:20px 28px;border-bottom:4px solid ' . $primary . ';">' . $header . '</td></tr>'
            . '<tr><td style="padding:28px;font-size:15px;line-height:1.55;">' . $content . '</td></tr>'
            . '<tr><td style="padding:16px 28px;background:#fafbfc;border-top:1px solid #e3e7eb;font-size:12px;line-height:1.5;color:#66717d;">' . $footer . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    public static function text(string $body): string
    {
        $t = preg_replace_callback('/\[\[button\s+([^|\]]+)\|\s*([^\]]+)\]\]/i', static fn (array $m): string => trim($m[1]) . ': ' . trim($m[2]), $body) ?? $body;
        // Kästen: Zeilen ohne Wert ("Telefon:") weglassen, Markierungen entfernen
        $t = preg_replace_callback('/\[\[box\]\](.*?)\[\[\/box\]\]\n?/is', static fn (array $m): string => implode("\n", array_filter(
            explode("\n", trim($m[1])),
            static fn (string $l): bool => !preg_match('/^[^:]{1,40}:\s*$/u', trim($l))
        )) . "\n", $t) ?? $t;
        $t = preg_replace('/\[\[\/?box\]\]\n?/i', '', $t) ?? $t;
        $t = str_replace('**', '', $t);
        $footer = MailDesign::get('mail.footer');
        return rtrim($t) . "\n\n-- \n" . $footer . "\n";
    }

    private static function blocks(string $body, string $primary): string
    {
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        // Kästen und Schaltflächen herauslösen, Rest in Absätze teilen
        $parts = preg_split('/(\[\[box\]\].*?\[\[\/box\]\]|\[\[button[^\]]*\]\])/is', $body, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $html = '';
        foreach ($parts as $part) {
            if (preg_match('/^\[\[box\]\](.*)\[\[\/box\]\]$/is', $part, $m)) {
                $html .= self::box(trim($m[1]), $primary);
            } elseif (preg_match('/^\[\[button\s+([^|\]]+)\|\s*([^\]]+)\]\]$/i', $part, $m)) {
                $url = trim($m[2]);
                if (preg_match('#^(https?://|mailto:)#i', $url)) {
                    $html .= '<p style="margin:20px 0;"><a href="' . self::esc($url) . '" style="display:inline-block;background:' . $primary
                        . ';color:#ffffff;text-decoration:none;font-weight:600;padding:12px 22px;border-radius:6px;">' . self::esc(trim($m[1])) . '</a></p>';
                }
            } else {
                foreach (preg_split('/\n\s*\n/', trim($part)) ?: [] as $para) {
                    if (trim($para) === '') {
                        continue;
                    }
                    $html .= '<p style="margin:0 0 14px;">' . self::inline(trim($para)) . '</p>';
                }
            }
        }
        return $html;
    }

    private static function box(string $content, string $primary): string
    {
        $rows = '';
        $plain = [];
        foreach (explode("\n", $content) as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^[^:]{1,40}:$/u', $line)) {
                continue; // leere Zeile oder Bezeichnung ohne Wert
            }
            if (preg_match('/^([^:]{1,40}):\s*(.+)$/u', $line, $m)) {
                $rows .= '<tr><td style="padding:4px 16px 4px 0;color:#66717d;white-space:nowrap;vertical-align:top;">' . self::esc($m[1])
                    . '</td><td style="padding:4px 0;font-weight:600;word-break:break-all;">' . self::inline($m[2]) . '</td></tr>';
            } else {
                $plain[] = self::inline($line);
            }
        }
        $inner = $rows !== '' ? '<table role="presentation" cellpadding="0" cellspacing="0" style="font-size:14px;">' . $rows . '</table>' : '';
        if ($plain) {
            $inner .= '<div>' . implode('<br>', $plain) . '</div>';
        }
        return '<div style="margin:18px 0;padding:16px 18px;background:#f6f8fa;border-left:4px solid ' . $primary . ';border-radius:4px;">' . $inner . '</div>';
    }

    private static function inline(string $text): string
    {
        $t = self::esc($text);
        $t = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $t) ?? $t;
        return nl2br($t, false);
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
