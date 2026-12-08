<?php
declare(strict_types=1);

define('APP_DIR', __DIR__);
define('PUBLIC_DIR', dirname(__DIR__));
define('MEDIA_DIR', PUBLIC_DIR . '/media');

date_default_timezone_set('UTC');

function config(string $key, mixed $default = null): mixed
{
    static $config = null;
    if ($config === null) {
        $file = APP_DIR . '/config.php';
        $config = is_file($file) ? require $file : [];
    }
    return $config[$key] ?? $default;
}

function app_url(string $path = ''): string
{
    $base = rtrim((string) config('app_url', ''), '/');
    if ($base === '') {
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        $base = ($https ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    return $base . $path;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = config('db', []);
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $c['host'] ?? 'localhost', $c['name'] ?? '');
        $pdo = new PDO($dsn, $c['user'] ?? '', $c['pass'] ?? '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
        migrate($pdo);
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function now(): string
{
    return gmdate('Y-m-d H:i:s');
}

function iso(?string $ts): ?string
{
    return $ts ? str_replace(' ', 'T', $ts) . 'Z' : null;
}

function random_token(int $bytes = 24): string
{
    return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
}

function sha(string $value): string
{
    return hash('sha256', $value);
}

/** Short pairing codes skip look-alike characters (0/O, 1/I/L). */
function short_code(int $length = 6): string
{
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $out;
}

function sign(string $data): string
{
    return hash_hmac('sha256', $data, (string) config('app_secret', ''));
}

// ---- HTTP helpers ----------------------------------------------------------------------------------------

final class HttpError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly ?string $codeName = null)
    {
        parent::__construct($message);
    }
}

function fail(int $status, string $message, ?string $code = null): never
{
    throw new HttpError($status, $message, $code);
}

function json_out(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function body(): array
{
    static $data = null;
    if ($data === null) {
        $raw = file_get_contents('php://input') ?: '';
        $data = str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') ? (json_decode($raw, true) ?: []) : $_POST;
    }
    return $data;
}

function str_in(array $src, string $key, int $max = 200, bool $required = false, string $label = 'Este campo'): string
{
    $value = trim((string) ($src[$key] ?? ''));
    if ($required && $value === '') {
        fail(422, "{$label} es obligatorio.");
    }
    if (mb_strlen($value) > $max) {
        fail(422, "{$label} es demasiado largo (máximo {$max} caracteres).");
    }
    return $value;
}

function client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/** Fixed-window limiter stored in MySQL, so it holds across PHP workers. */
function rate_limit(string $key, int $max, int $windowSeconds): void
{
    q('DELETE FROM fb_attempts WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    $count = (int) q('SELECT COUNT(*) FROM fb_attempts WHERE k = ? AND created_at >= ?', [$key, gmdate('Y-m-d H:i:s', time() - $windowSeconds)])->fetchColumn();
    if ($count >= $max) {
        fail(429, 'Demasiados intentos. Espera un momento e inténtalo de nuevo.', 'RATE_LIMITED');
    }
    q('INSERT INTO fb_attempts (k, created_at) VALUES (?, ?)', [$key, now()]);
}

// ---- Realtime stream ---------------------------------------------------------------------------------

/**
 * Queues an event for live clients. Channels: "kiosk:<id>" (the booth, its linked phones and admins),
 * "device:<id>" (one phone), "admin" (admins only) and "global" (everyone).
 */
function emit(string $channel, string $type, array $payload = []): void
{
    q('INSERT INTO fb_stream (channel, type, payload, created_at) VALUES (?, ?, ?, ?)',
        [$channel, $type, json_encode($payload, JSON_UNESCAPED_UNICODE), now()]);
}

function audit(string $actor, string $action, string $detail = '', ?int $eventId = null, ?int $kioskId = null): void
{
    q('INSERT INTO fb_audit (actor, action, detail, event_id, kiosk_id, ip, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
        [mb_substr($actor, 0, 120), $action, mb_substr($detail, 0, 500), $eventId, $kioskId, client_ip(), now()]);
    emit('admin', 'audit', ['actor' => $actor, 'action' => $action, 'detail' => $detail]);
}

// ---- Schema ----------------------------------------------------------------------------------------------

function migrate(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS fb_meta (k VARCHAR(64) PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $version = (int) ($pdo->query("SELECT v FROM fb_meta WHERE k = 'schema'")->fetchColumn() ?: 0);
    $target = 2;
    if ($version >= $target) {
        return;
    }
    $pdo->query("SELECT GET_LOCK('fb_migrate', 20)")->fetchAll();
    try {
        $version = (int) ($pdo->query("SELECT v FROM fb_meta WHERE k = 'schema'")->fetchColumn() ?: 0);
        if ($version < 1) {
            $ddl = <<<SQL
CREATE TABLE IF NOT EXISTS fb_admin_sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  token_hash CHAR(64) NOT NULL,
  label VARCHAR(120) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  last_seen DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_kiosks (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  state VARCHAR(16) NOT NULL DEFAULT 'ready',
  active_event_id INT NULL,
  screen VARCHAR(24) NOT NULL DEFAULT '',
  applied_state VARCHAR(16) NOT NULL DEFAULT '',
  restart_seq INT NOT NULL DEFAULT 0,
  user_agent VARCHAR(255) NOT NULL DEFAULT '',
  last_seen DATETIME NULL,
  created_at DATETIME NOT NULL,
  revoked_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_devices (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kiosk_id INT NOT NULL,
  name VARCHAR(80) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  user_agent VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  last_seen DATETIME NULL,
  revoked_at DATETIME NULL,
  KEY kiosk (kiosk_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_pairings (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kiosk_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  code CHAR(6) NOT NULL,
  failures INT NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  device_id INT NULL,
  created_at DATETIME NOT NULL,
  KEY code (code),
  KEY token (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kiosk_id INT NULL,
  name VARCHAR(120) NOT NULL,
  type VARCHAR(24) NOT NULL DEFAULT 'other',
  host VARCHAR(120) NOT NULL DEFAULT '',
  event_date DATE NULL,
  description TEXT NULL,
  config MEDIUMTEXT NOT NULL,
  password_hash VARCHAR(255) NOT NULL DEFAULT '',
  status VARCHAR(12) NOT NULL DEFAULT 'draft',
  started_at DATETIME NULL,
  ended_at DATETIME NULL,
  active_seconds INT NOT NULL DEFAULT 0,
  running_since DATETIME NULL,
  last_activity DATETIME NULL,
  created_by VARCHAR(120) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY kiosk (kiosk_id),
  KEY status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_sessions (
  id INT AUTO_INCREMENT PRIMARY KEY,
  public_id CHAR(16) NOT NULL UNIQUE,
  event_id INT NOT NULL,
  kiosk_id INT NOT NULL,
  layout VARCHAR(4) NOT NULL,
  shots INT NOT NULL,
  file VARCHAR(190) NOT NULL,
  width INT NOT NULL DEFAULT 0,
  height INT NOT NULL DEFAULT 0,
  qr_count INT NOT NULL DEFAULT 0,
  email_count INT NOT NULL DEFAULT 0,
  download_count INT NOT NULL DEFAULT 0,
  view_count INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  KEY event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_commands (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kiosk_id INT NOT NULL,
  command VARCHAR(24) NOT NULL,
  payload TEXT NULL,
  issued_by VARCHAR(120) NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'sent',
  result VARCHAR(255) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  KEY kiosk (kiosk_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_stream (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  channel VARCHAR(32) NOT NULL,
  type VARCHAR(32) NOT NULL,
  payload MEDIUMTEXT NOT NULL,
  created_at DATETIME NOT NULL,
  KEY created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_audit (
  id INT AUTO_INCREMENT PRIMARY KEY,
  actor VARCHAR(120) NOT NULL,
  action VARCHAR(48) NOT NULL,
  detail VARCHAR(500) NOT NULL DEFAULT '',
  event_id INT NULL,
  kiosk_id INT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  KEY created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fb_attempts (
  id INT AUTO_INCREMENT PRIMARY KEY,
  k VARCHAR(120) NOT NULL,
  created_at DATETIME NOT NULL,
  KEY k (k, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
SQL;
            foreach (array_filter(array_map('trim', explode(';', $ddl))) as $statement) {
                $pdo->exec($statement);
            }
            $pdo->prepare("INSERT INTO fb_meta (k, v) VALUES ('schema', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute(['1']);
        }
        if ($version < 2) {
            // v2: background music per booth (wanted by phones/admins, and what the tablet really plays).
            add_column($pdo, 'fb_kiosks', 'music_on', 'TINYINT(1) NOT NULL DEFAULT 0');
            add_column($pdo, 'fb_kiosks', 'music_volume', 'INT NOT NULL DEFAULT 70');
            add_column($pdo, 'fb_kiosks', 'music_state', "VARCHAR(12) NOT NULL DEFAULT ''");
            $pdo->prepare("INSERT INTO fb_meta (k, v) VALUES ('schema', ?) ON DUPLICATE KEY UPDATE v = VALUES(v)")->execute(['2']);
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('fb_migrate')")->fetchAll();
    }
}

/** Adds a column only when missing (works on MySQL and MariaDB). */
function add_column(PDO $pdo, string $table, string $column, string $definition): void
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $st->execute([$table, $column]);
    if (!(int) $st->fetchColumn()) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

function meta_get(string $key): ?string
{
    $v = q('SELECT v FROM fb_meta WHERE k = ?', [$key])->fetchColumn();
    return $v === false ? null : (string) $v;
}

function meta_set(string $key, string $value): void
{
    q('INSERT INTO fb_meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$key, $value]);
}

require APP_DIR . '/events.php';
require APP_DIR . '/auth.php';
require APP_DIR . '/mail.php';
