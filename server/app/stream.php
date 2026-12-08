<?php
declare(strict_types=1);

// Realtime transport. Clients get a signed ticket, then hold a Server-Sent Events connection for ~25 s
// (shared hosting ends long requests); EventSource-style reconnects resume from the last event id.
// The same loop also answers long-poll requests for browsers or proxies that buffer SSE.

const STREAM_SECONDS = 25;

function stream_ticket(array $a): string
{
    $exp = time() + 600;
    $data = "{$a['role']}:{$a['id']}:" . ($a['kiosk_id'] ?? 0) . ":{$exp}";
    return base64_encode($data) . '.' . sign($data);
}

function read_ticket(string $ticket): ?array
{
    [$b64, $sig] = array_pad(explode('.', $ticket, 2), 2, '');
    $data = base64_decode($b64, true);
    if (!$data || !hash_equals(sign($data), $sig)) {
        return null;
    }
    [$role, $id, $kiosk, $exp] = array_pad(explode(':', $data), 4, '');
    if ((int) $exp < time() || !in_array($role, ['admin', 'kiosk', 'worker'], true)) {
        return null;
    }
    return ['role' => $role, 'id' => (int) $id, 'kiosk_id' => (int) $kiosk ?: null];
}

/** Still allowed? Revoked phones and kiosks lose their stream on the next check. */
function ticket_valid(array $t): bool
{
    return match ($t['role']) {
        'admin' => (bool) q('SELECT 1 FROM fb_admin_sessions WHERE id = ? AND revoked_at IS NULL AND expires_at > ?', [$t['id'], now()])->fetchColumn(),
        'kiosk' => (bool) q('SELECT 1 FROM fb_kiosks WHERE id = ? AND revoked_at IS NULL', [$t['id']])->fetchColumn(),
        default => (bool) q('SELECT 1 FROM fb_devices WHERE id = ? AND revoked_at IS NULL', [$t['id']])->fetchColumn(),
    };
}

function stream_channels(array $t): ?array
{
    return match ($t['role']) {
        'admin' => null,
        'kiosk' => ["kiosk:{$t['kiosk_id']}", 'global'],
        default => ["kiosk:{$t['kiosk_id']}", "device:{$t['id']}", 'global'],
    };
}

function stream_fetch(array $t, int $after): array
{
    $channels = stream_channels($t);
    if ($channels === null) {
        $rows = q('SELECT id, channel, type, payload FROM fb_stream WHERE id > ? ORDER BY id LIMIT 100', [$after])->fetchAll();
    } else {
        $in = implode(',', array_fill(0, count($channels), '?'));
        $rows = q("SELECT id, channel, type, payload FROM fb_stream WHERE id > ? AND channel IN ({$in}) ORDER BY id LIMIT 100", array_merge([$after], $channels))->fetchAll();
    }
    return array_map(fn ($r) => ['id' => (int) $r['id'], 'channel' => $r['channel'], 'type' => $r['type'], 'data' => json_decode($r['payload'], true)], $rows);
}

function touch_presence(array $t): void
{
    if ($t['role'] === 'kiosk') {
        $was = q('SELECT last_seen FROM fb_kiosks WHERE id = ?', [$t['id']])->fetchColumn();
        q('UPDATE fb_kiosks SET last_seen = ? WHERE id = ?', [now(), $t['id']]);
        if (!$was || strtotime($was . ' UTC') < time() - 25) {
            broadcast_kiosk($t['id'], 'online');
        }
    } elseif ($t['role'] === 'worker') {
        q('UPDATE fb_devices SET last_seen = ? WHERE id = ?', [now(), $t['id']]);
    }
}

function latest_stream_id(): int
{
    return (int) q('SELECT COALESCE(MAX(id), 0) FROM fb_stream')->fetchColumn();
}

/** Small periodic snapshot so controllers can show whether the tablet is connected. */
function presence_snapshot(array $t): array
{
    if ($t['role'] === 'admin') {
        $rows = q('SELECT id, last_seen FROM fb_kiosks WHERE revoked_at IS NULL')->fetchAll();
    } else {
        $rows = q('SELECT id, last_seen FROM fb_kiosks WHERE id = ?', [$t['kiosk_id']])->fetchAll();
    }
    $out = [];
    foreach ($rows as $r) {
        $out[(int) $r['id']] = $r['last_seen'] !== null && strtotime($r['last_seen'] . ' UTC') > time() - 25;
    }
    return ['kiosks' => $out, 'server_time' => gmdate('c')];
}

function run_stream(string $mode): never
{
    $t = read_ticket((string) ($_GET['ticket'] ?? ''));
    if (!$t || !ticket_valid($t)) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Ticket inválido o vencido.', 'code' => 'UNAUTHORIZED']);
        exit;
    }
    $after = (int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? $_GET['after'] ?? 0);
    @set_time_limit(STREAM_SECONDS + 15);
    ignore_user_abort(false);

    if ($mode === 'poll') {
        $deadline = microtime(true) + 20;
        do {
            touch_presence($t);
            $events = stream_fetch($t, $after);
            if ($events || connection_aborted()) {
                break;
            }
            usleep(600000);
        } while (microtime(true) < $deadline);
        json_out(['events' => $events, 'presence' => presence_snapshot($t), 'last' => $events ? end($events)['id'] : $after]);
    }

    @ini_set('output_buffering', 'off');
    @ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache, no-store, no-transform');
    header('X-Accel-Buffering: no');
    header('Content-Encoding: none');
    // Padding defeats proxies that wait for a few KB before passing anything through.
    echo ':' . str_repeat(' ', 2048) . "\n";
    echo "retry: 1500\n\n";
    echo 'event: hello' . "\ndata: " . json_encode(['presence' => presence_snapshot($t), 'last' => $after]) . "\n\n";
    flush();

    $started = microtime(true);
    $lastBeat = 0.0;
    $lastCheck = microtime(true);
    while (microtime(true) - $started < STREAM_SECONDS) {
        if (connection_aborted()) {
            break;
        }
        $now = microtime(true);
        if ($now - $lastCheck > 8) {
            if (!ticket_valid($t)) {
                echo "event: revoked\ndata: {}\n\n";
                flush();
                break;
            }
            $lastCheck = $now;
        }
        if ($now - $lastBeat >= 5) {
            touch_presence($t);
            echo 'event: presence' . "\ndata: " . json_encode(presence_snapshot($t)) . "\n\n";
            $lastBeat = $now;
            flush();
        }
        foreach (stream_fetch($t, $after) as $e) {
            $after = $e['id'];
            echo "id: {$e['id']}\nevent: message\ndata: " . json_encode($e, JSON_UNESCAPED_UNICODE) . "\n\n";
        }
        flush();
        usleep(400000);
    }
    exit;
}
