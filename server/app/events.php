<?php
declare(strict_types=1);

const EVENT_TYPES = ['birthday', 'wedding', 'graduation', 'halloween', 'christmas', 'corporate', 'themed', 'other'];
const THEMES = ['none', 'halloween', 'christmas', 'party', 'romantic'];
const FRAMES = ['none', 'neon', 'polaroid', 'film', 'minimal'];
const LAYOUTS = ['2v', '2h', '4v', '4h'];
const STICKERS = ['pumpkin', 'ghost', 'bat', 'web', 'snowflake', 'tree', 'gift', 'star', 'heart', 'rings', 'balloon',
    'confetti', 'partyhat', 'gradcap', 'sparkle', 'glasses'];
const WM_POSITIONS = ['tl', 'tc', 'tr', 'bl', 'bc', 'br'];
const KIOSK_STATES = ['ready', 'paused', 'maintenance', 'closed'];

function default_config(): array
{
    return [
        'display_name' => 'FACUBOOTH',
        'welcome_text' => 'Tócame para empezar',
        'primary' => '#7C3AED',
        'secondary' => '#06B6D4',
        'theme' => 'none',
        'decorations' => true,
        'animations' => true,
        'stickers' => [],
        'frame' => 'neon',
        'watermark' => ['enabled' => true, 'text' => '#FotosConFacubooth', 'position' => 'br', 'size' => 'm', 'opacity' => 0.8, 'color' => '#FFFFFF'],
        'layouts' => ['2v', '2h', '4v', '4h'],
        'default_layout' => '4v',
        'countdown' => 3,
        'interval' => 2,
        'sound' => true,
        'flash' => true,
        'reset_seconds' => 45,
    ];
}

function clean_hex(mixed $value, string $fallback): string
{
    $v = strtoupper(trim((string) $value));
    return preg_match('/^#[0-9A-F]{6}$/', $v) ? $v : $fallback;
}

function clean_int(mixed $value, int $min, int $max, int $fallback): int
{
    if (!is_numeric($value)) {
        return $fallback;
    }
    return max($min, min($max, (int) $value));
}

function clean_text(mixed $value, int $max, string $fallback = ''): string
{
    $v = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    return $v === '' ? $fallback : mb_substr($v, 0, $max);
}

/** The only way config enters the database: unknown keys are dropped and every value is bounded. */
function clean_config(array $in, ?array $base = null): array
{
    $d = $base ?? default_config();
    $c = $d;
    if (array_key_exists('display_name', $in)) $c['display_name'] = clean_text($in['display_name'], 40, $d['display_name']);
    if (array_key_exists('welcome_text', $in)) $c['welcome_text'] = clean_text($in['welcome_text'], 120, '');
    if (array_key_exists('primary', $in)) $c['primary'] = clean_hex($in['primary'], $d['primary']);
    if (array_key_exists('secondary', $in)) $c['secondary'] = clean_hex($in['secondary'], $d['secondary']);
    if (array_key_exists('theme', $in)) $c['theme'] = in_array($in['theme'], THEMES, true) ? $in['theme'] : $d['theme'];
    if (array_key_exists('frame', $in)) $c['frame'] = in_array($in['frame'], FRAMES, true) ? $in['frame'] : $d['frame'];
    foreach (['decorations', 'animations', 'sound', 'flash'] as $k) {
        if (array_key_exists($k, $in)) $c[$k] = (bool) $in[$k];
    }
    if (array_key_exists('stickers', $in) && is_array($in['stickers'])) {
        $c['stickers'] = array_values(array_slice(array_unique(array_filter($in['stickers'], fn ($s) => in_array($s, STICKERS, true))), 0, 8));
    }
    if (array_key_exists('watermark', $in) && is_array($in['watermark'])) {
        $w = $in['watermark'];
        $dw = $d['watermark'];
        $c['watermark'] = [
            'enabled' => array_key_exists('enabled', $w) ? (bool) $w['enabled'] : $dw['enabled'],
            'text' => array_key_exists('text', $w) ? clean_text($w['text'], 40, '#FotosConFacubooth') : $dw['text'],
            'position' => in_array($w['position'] ?? null, WM_POSITIONS, true) ? $w['position'] : $dw['position'],
            'size' => in_array($w['size'] ?? null, ['s', 'm', 'l'], true) ? $w['size'] : $dw['size'],
            'opacity' => isset($w['opacity']) && is_numeric($w['opacity']) ? max(0.1, min(1, round((float) $w['opacity'], 2))) : $dw['opacity'],
            'color' => array_key_exists('color', $w) ? clean_hex($w['color'], $dw['color']) : $dw['color'],
        ];
    }
    if (array_key_exists('layouts', $in) && is_array($in['layouts'])) {
        $layouts = array_values(array_filter(LAYOUTS, fn ($l) => in_array($l, $in['layouts'], true)));
        $c['layouts'] = $layouts ?: $d['layouts'];
    }
    if (array_key_exists('default_layout', $in)) $c['default_layout'] = in_array($in['default_layout'], LAYOUTS, true) ? $in['default_layout'] : $d['default_layout'];
    if (!in_array($c['default_layout'], $c['layouts'], true)) $c['default_layout'] = $c['layouts'][0];
    if (array_key_exists('countdown', $in)) $c['countdown'] = clean_int($in['countdown'], 1, 10, $d['countdown']);
    if (array_key_exists('interval', $in)) $c['interval'] = clean_int($in['interval'], 1, 10, $d['interval']);
    if (array_key_exists('reset_seconds', $in)) $c['reset_seconds'] = clean_int($in['reset_seconds'], 10, 300, $d['reset_seconds']);
    return $c;
}

function event_config(array $event): array
{
    $stored = json_decode((string) $event['config'], true) ?: [];
    return clean_config($stored, default_config());
}

/** What any client may see about an event (never the password hash). */
function public_event(?array $event): ?array
{
    if (!$event) {
        return null;
    }
    return [
        'id' => (int) $event['id'],
        'kiosk_id' => $event['kiosk_id'] !== null ? (int) $event['kiosk_id'] : null,
        'name' => $event['name'],
        'type' => $event['type'],
        'host' => $event['host'],
        'date' => $event['event_date'],
        'description' => (string) ($event['description'] ?? ''),
        'status' => $event['status'],
        'has_password' => $event['password_hash'] !== '',
        'started_at' => iso($event['started_at']),
        'ended_at' => iso($event['ended_at']),
        'active_seconds' => (int) $event['active_seconds'] + ($event['running_since'] ? max(0, time() - strtotime($event['running_since'] . ' UTC')) : 0),
        'last_activity' => iso($event['last_activity']),
        'created_at' => iso($event['created_at']),
        'updated_at' => iso($event['updated_at']),
        'config' => event_config($event),
    ];
}

function find_event(int $id): ?array
{
    return q('SELECT * FROM fb_events WHERE id = ?', [$id])->fetch() ?: null;
}

function find_kiosk(int $id): ?array
{
    return q('SELECT * FROM fb_kiosks WHERE id = ? AND revoked_at IS NULL', [$id])->fetch() ?: null;
}

function kiosk_online(array $kiosk): bool
{
    return $kiosk['last_seen'] !== null && strtotime($kiosk['last_seen'] . ' UTC') > time() - 25;
}

function public_kiosk(array $kiosk): array
{
    $event = $kiosk['active_event_id'] ? find_event((int) $kiosk['active_event_id']) : null;
    return [
        'id' => (int) $kiosk['id'],
        'name' => $kiosk['name'],
        'state' => $event ? $kiosk['state'] : 'idle',
        'requested_state' => $kiosk['state'],
        'applied_state' => $kiosk['applied_state'],
        'screen' => $kiosk['screen'],
        'online' => kiosk_online($kiosk),
        'last_seen' => iso($kiosk['last_seen']),
        'restart_seq' => (int) $kiosk['restart_seq'],
        'music' => [
            'on' => (bool) $kiosk['music_on'],
            'volume' => (int) $kiosk['music_volume'],
            'state' => $kiosk['music_state'],
            'src' => music_src(),
        ],
        'active_event' => public_event($event),
    ];
}

/** The booth's background track (uploaded to media/music/), or null when there is none. */
function music_src(): ?string
{
    $file = MEDIA_DIR . '/music/facubooth-playlist.mp3';
    return is_file($file) ? app_url('/media/music/facubooth-playlist.mp3?v=' . filemtime($file)) : null;
}

function event_stats(?int $eventId = null): array
{
    $where = $eventId ? 'WHERE event_id = ?' : '';
    $params = $eventId ? [$eventId] : [];
    $row = q("SELECT COUNT(*) sessions, COALESCE(SUM(shots),0) photos, COALESCE(SUM(download_count),0) downloads,
        COALESCE(SUM(qr_count),0) qrs, COALESCE(SUM(email_count),0) emails, COALESCE(SUM(view_count),0) views, MAX(created_at) last_session
        FROM fb_sessions {$where}", $params)->fetch();
    return [
        'sessions' => (int) $row['sessions'],
        'photos' => (int) $row['photos'],
        'downloads' => (int) $row['downloads'],
        'qr' => (int) $row['qrs'],
        'emails' => (int) $row['emails'],
        'views' => (int) $row['views'],
        'last_session' => iso($row['last_session']),
    ];
}

/** Pushes the kiosk's full state to everyone watching it. */
function broadcast_kiosk(int $kioskId, string $reason = 'state'): void
{
    $kiosk = q('SELECT * FROM fb_kiosks WHERE id = ?', [$kioskId])->fetch();
    if ($kiosk) {
        emit("kiosk:{$kioskId}", 'kiosk', ['reason' => $reason, 'kiosk' => public_kiosk($kiosk)]);
    }
}

/** Starts or stops an event's running clock, banking the elapsed time so switches and pauses don't lose it. */
function event_clock(int $eventId, bool $running): void
{
    $event = find_event($eventId);
    if (!$event) {
        return;
    }
    $elapsed = $event['running_since'] ? max(0, time() - strtotime($event['running_since'] . ' UTC')) : 0;
    q('UPDATE fb_events SET active_seconds = active_seconds + ?, running_since = ? WHERE id = ?', [$elapsed, $running ? now() : null, $eventId]);
}
