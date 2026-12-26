<?php
declare(strict_types=1);

namespace From;

/** Pengiriman email via mail() bawaan cPanel (tanpa daemon / SMTP worker). */
final class Mailer
{
    public static function send(string $to, string $subject, string $html, ?string $text = null): bool
    {
        $cfg = from_config();
        $from = $cfg['mail_from'];
        $name = $cfg['mail_from_name'];
        $text = $text ?? strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $html));
        $boundary = 'FROM-' . bin2hex(random_bytes(8));

        $headers = [
            'From: ' . self::encodeHeader($name) . ' <' . $from . '>',
            'Reply-To: ' . $from,
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
            'X-Mailer: From-Analytics',
        ];
        $body = "--{$boundary}\r\n"
              . "Content-Type: text/plain; charset=UTF-8\r\n"
              . "Content-Transfer-Encoding: 8bit\r\n\r\n" . $text . "\r\n"
              . "--{$boundary}\r\n"
              . "Content-Type: text/html; charset=UTF-8\r\n"
              . "Content-Transfer-Encoding: 8bit\r\n\r\n" . $html . "\r\n"
              . "--{$boundary}--";

        $ok = @mail($to, self::encodeHeader($subject), $body, implode("\r\n", $headers));
        if (!$ok) {
            from_log('Gagal mengirim email ke ' . $to . ': ' . $subject, 'error');
        }
        return $ok;
    }

    private static function encodeHeader(string $s): string
    {
        return function_exists('mb_encode_mimeheader')
            ? mb_encode_mimeheader($s, 'UTF-8', 'B')
            : '=?UTF-8?B?' . base64_encode($s) . '?=';
    }

    public static function layout(string $title, string $content): string
    {
        return '<!doctype html><html><body style="font-family:system-ui,-apple-system,Segoe UI,sans-serif;'
             . 'background:#f8fafc;color:#0f172a;margin:0;padding:24px;">'
             . '<div style="max-width:560px;margin:auto;background:#fff;border:1px solid #e2e8f0;'
             . 'border-radius:14px;padding:28px;">'
             . '<div style="font-weight:800;font-size:20px;letter-spacing:-.02em;margin-bottom:16px;">'
             . '<span style="color:#4f46e5;">●</span> From</div>'
             . '<h2 style="margin:0 0 12px;font-size:18px;">' . e($title) . '</h2>'
             . '<div style="font-size:14px;line-height:1.6;">' . $content . '</div>'
             . '<p style="font-size:12px;color:#64748b;margin-top:24px;border-top:1px solid #e2e8f0;padding-top:12px;">'
             . 'Dikirim oleh From — privacy-first web analytics.</p></div></body></html>';
    }
}
