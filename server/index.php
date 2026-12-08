<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = '/' . trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');

if (str_starts_with($path, '/api/') || $path === '/api') {
    require APP_DIR . '/api.php';
    try {
        api($method, $path);
    } catch (HttpError $e) {
        json_out(['error' => $e->getMessage(), 'code' => $e->codeName], $e->status);
    } catch (Throwable $e) {
        error_log('[facubooth] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
        json_out(['error' => 'Algo salió mal en el servidor. Inténtalo de nuevo.', 'code' => 'SERVER_ERROR'], 500);
    }
}

// Everything else is the React app. Download pages get real preview tags for chats and social networks.
$html = @file_get_contents(__DIR__ . '/spa/index.html');
if ($html === false) {
    http_response_code(503);
    echo 'Facubooth todavía no está compilado.';
    exit;
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
if (preg_match('#^/download/([A-Za-z0-9]{16})$#', $path, $m)) {
    try {
        $s = q('SELECT s.file, e.name FROM fb_sessions s JOIN fb_events e ON e.id = s.event_id WHERE s.public_id = ?', [$m[1]])->fetch();
        if ($s) {
            $title = htmlspecialchars('Tu foto de ' . $s['name'] . ' · Facubooth', ENT_QUOTES, 'UTF-8');
            $img = htmlspecialchars(app_url('/media/' . $s['file']), ENT_QUOTES, 'UTF-8');
            $tags = "<meta property=\"og:title\" content=\"{$title}\"><meta property=\"og:image\" content=\"{$img}\"><meta name=\"twitter:card\" content=\"summary_large_image\">";
            $html = str_replace('</head>', $tags . '</head>', $html);
        }
    } catch (Throwable) {
    }
}
echo $html;
