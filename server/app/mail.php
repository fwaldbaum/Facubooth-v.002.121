<?php
declare(strict_types=1);

/** Multipart email through the hosting's mail() (same mailbox ZERO uses), or a log file when transport is 'log'. */
function send_mail(string $to, string $subject, string $html, string $text): bool
{
    $mail = config('mail', []);
    $from = $mail['from'] ?? 'Facubooth <noreply@zerosolutions.cl>';
    if (($mail['transport'] ?? 'mail') === 'log') {
        $entry = sprintf("[%s] to=%s subject=\"%s\"\n%s\n\n", gmdate('c'), $to, $subject, $text);
        file_put_contents(APP_DIR . '/storage/mail.log', $entry, FILE_APPEND | LOCK_EX);
        return true;
    }
    $boundary = 'fb_' . bin2hex(random_bytes(12));
    $headers = [
        'From: ' . $from,
        'Reply-To: ' . ($mail['reply_to'] ?? 'hola@zerosolutions.cl'),
        'MIME-Version: 1.0',
        'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
    ];
    $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($text))
        . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($html))
        . "--{$boundary}--";
    preg_match('/<([^>]+)>/', $from, $m);
    $ok = mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, implode("\r\n", $headers), '-f' . ($m[1] ?? $from));
    if (!$ok) {
        error_log("[facubooth] mail() failed for {$to}");
    }
    return $ok;
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

/** Photo email: dark card in the event's colours, the photo itself and a real download link. */
function photo_email(array $event, array $session, string $link, string $imageUrl): array
{
    $cfg = event_config($event);
    $name = h($cfg['display_name'] ?: $event['name']);
    $eventName = h($event['name']);
    $primary = h($cfg['primary']);
    $secondary = h($cfg['secondary']);
    $l = h($link);
    $img = h($imageUrl);
    $font = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
    $html = <<<HTML
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Tu foto está lista</title></head>
<body style="margin:0;padding:0;background:#07060D">
<div style="display:none;max-height:0;overflow:hidden;opacity:0">Gracias por pasar por la cabina de {$eventName}. Aquí está tu foto.</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#07060D">
<tr><td align="center" style="padding:36px 16px">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:520px">
    <tr><td style="padding:0 0 18px;font-family:{$font};font-size:13px;letter-spacing:4px;font-weight:700;color:#C4B5FD">FACUBOOTH</td></tr>
    <tr><td style="background:#12101C;border:1px solid #2A2540;border-radius:20px;padding:30px 28px;font-family:{$font}">
      <div style="height:4px;border-radius:4px;background:{$primary};background-image:linear-gradient(90deg,{$primary},{$secondary});margin:0 0 24px"></div>
      <h1 style="margin:0;font-size:24px;line-height:32px;font-weight:700;color:#FFFFFF">¡Tu foto está lista para descargar!</h1>
      <p style="margin:10px 0 0;font-size:15px;line-height:24px;color:#B8B3CC">Gracias por pasar por la cabina de <strong style="color:#FFFFFF">{$name}</strong>. Aquí tienes tu recuerdo.</p>
      <a href="{$l}" target="_blank" style="display:block;margin:24px 0 0"><img src="{$img}" width="464" alt="Tu foto de {$eventName}" style="display:block;width:100%;max-width:464px;height:auto;border:0;border-radius:14px"></a>
      <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0 0"><tr>
        <td bgcolor="{$primary}" style="border-radius:999px"><a href="{$l}" target="_blank" style="display:inline-block;padding:14px 26px;font-size:15px;font-weight:700;color:#FFFFFF;text-decoration:none">Descargar mi foto</a></td>
      </tr></table>
      <p style="margin:22px 0 0;font-size:13px;line-height:20px;color:#7D7894">Si el botón no funciona, copia este enlace en tu navegador:<br><a href="{$l}" style="color:#C4B5FD;word-break:break-all">{$l}</a></p>
    </td></tr>
    <tr><td style="padding:18px 4px 0;font-family:{$font};font-size:12px;line-height:18px;color:#5E5975">Recibiste este correo porque escribiste tu dirección en la cabina Facubooth de {$eventName}.</td></tr>
  </table>
</td></tr></table>
</body></html>
HTML;
    $text = "¡Tu foto está lista para descargar!\n\nGracias por pasar por la cabina de " . ($cfg['display_name'] ?: $event['name']) . ".\n\nDescárgala aquí: {$link}\n\nFacubooth";
    return [$html, $text];
}
