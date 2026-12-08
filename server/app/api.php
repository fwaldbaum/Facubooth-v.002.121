<?php
declare(strict_types=1);

require_once APP_DIR . '/stream.php';

const STATE_COMMANDS = ['start' => 'ready', 'resume' => 'ready', 'pause' => 'paused', 'close' => 'closed', 'maintenance' => 'maintenance'];
const COMMANDS = ['start', 'pause', 'resume', 'restart', 'close', 'maintenance'];

function api(string $method, string $path): never
{
    if ($path === '/api/stream' && $method === 'GET') {
        run_stream('sse');
    }
    if ($path === '/api/poll' && $method === 'GET') {
        run_stream('poll');
    }

    $route = "{$method} {$path}";
    switch ($route) {
        case 'GET /api/health':
            q('SELECT 1');
            json_out(['ok' => true, 'time' => gmdate('c')]);
        case 'GET /api/me':
            me();
        case 'POST /api/stream/ticket':
            $a = require_role(['admin', 'kiosk', 'worker']);
            json_out(['ticket' => stream_ticket($a), 'last' => latest_stream_id()]);
        case 'POST /api/logout':
            logout();

        case 'POST /api/admin/login':
            admin_login();
        case 'POST /api/admin/setup':
            admin_setup();
        case 'POST /api/kiosk/register':
            kiosk_register();
        case 'GET /api/pair/info':
            pair_info();
        case 'POST /api/pair/claim':
            pair_claim();

        case 'GET /api/kiosk/boot':
            kiosk_boot();
        case 'POST /api/kiosk/status':
            kiosk_status();
        case 'POST /api/kiosk/pairing':
            kiosk_pairing();
        case 'POST /api/kiosk/verify':
            kiosk_verify();
        case 'POST /api/kiosk/local-command':
            kiosk_local_command();
        case 'POST /api/kiosk/sessions':
            session_upload();

        case 'GET /api/control/overview':
            control_overview();
        case 'POST /api/control/command':
            $a = require_role(['admin', 'worker']);
            $b = body();
            $kiosk = target_kiosk($a, $b['kiosk_id'] ?? null);
            json_out(['command' => issue_command($kiosk, (string) ($b['command'] ?? ''), actor_label($a))]);
        case 'POST /api/control/preview':
            control_preview();
        case 'POST /api/control/music':
            control_music();
        case 'GET /api/events':
            events_list();
        case 'POST /api/events':
            event_create();
        case 'GET /api/devices':
            devices_list();

        case 'GET /api/admin/dashboard':
            admin_dashboard();
        case 'GET /api/admin/audit':
            require_role(['admin']);
            $limit = clean_int($_GET['limit'] ?? 100, 1, 500, 100);
            $rows = q("SELECT a.*, e.name AS event_name, k.name AS kiosk_name FROM fb_audit a LEFT JOIN fb_events e ON e.id = a.event_id
                LEFT JOIN fb_kiosks k ON k.id = a.kiosk_id ORDER BY a.id DESC LIMIT {$limit}")->fetchAll();
            json_out(['items' => array_map(fn ($r) => ['id' => (int) $r['id'], 'actor' => $r['actor'], 'action' => $r['action'], 'detail' => $r['detail'],
                'event' => $r['event_name'], 'kiosk' => $r['kiosk_name'], 'ip' => $r['ip'], 'at' => iso($r['created_at'])], $rows)]);
        case 'POST /api/admin/system-state':
            admin_system_state();
        case 'POST /api/admin/password':
            admin_password();
        case 'GET /api/admin/sessions':
            require_role(['admin']);
            $rows = q('SELECT id, label, created_at, last_seen, expires_at FROM fb_admin_sessions WHERE revoked_at IS NULL AND expires_at > ? ORDER BY last_seen DESC', [now()])->fetchAll();
            json_out(['items' => array_map(fn ($r) => ['id' => (int) $r['id'], 'label' => $r['label'], 'created_at' => iso($r['created_at']), 'last_seen' => iso($r['last_seen']), 'current' => (int) $r['id'] === actor()['id']], $rows)]);
    }

    if (preg_match('#^/api/kiosk/commands/(\d+)/ack$#', $path, $m) && $method === 'POST') {
        command_ack((int) $m[1]);
    }
    if (preg_match('#^/api/kiosk/sessions/([A-Za-z0-9]{16})/(qr|email)$#', $path, $m) && $method === 'POST') {
        $m[2] === 'qr' ? session_qr($m[1]) : session_email($m[1]);
    }
    if (preg_match('#^/api/public/sessions/([A-Za-z0-9]{16})(/download)?$#', $path, $m) && $method === 'GET') {
        public_session($m[1], !empty($m[2]));
    }
    if (preg_match('#^/api/events/(\d+)(?:/([a-z]+))?$#', $path, $m)) {
        event_route($method, (int) $m[1], $m[2] ?? '');
    }
    if (preg_match('#^/api/devices/(\d+)$#', $path, $m) && $method === 'DELETE') {
        device_revoke((int) $m[1]);
    }
    if (preg_match('#^/api/admin/kiosks/(\d+)$#', $path, $m)) {
        admin_kiosk($method, (int) $m[1]);
    }
    if (preg_match('#^/api/admin/sessions/(\d+)$#', $path, $m) && $method === 'DELETE') {
        require_role(['admin']);
        q('UPDATE fb_admin_sessions SET revoked_at = ? WHERE id = ?', [now(), $m[1]]);
        audit('Administrador', 'admin_session_revoked', "Sesión #{$m[1]}");
        json_out(['ok' => true]);
    }
    if (preg_match('#^/api/sessions/([A-Za-z0-9]{16})$#', $path, $m) && $method === 'DELETE') {
        session_delete($m[1]);
    }
    fail(404, 'Ruta no encontrada.');
}

// ---- Identity ------------------------------------------------------------------------------------------

function me(): never
{
    $a = actor();
    if (!$a) {
        json_out(['actor' => null, 'admin_configured' => admin_hash() !== '']);
    }
    $out = ['actor' => ['role' => $a['role'], 'id' => $a['id'], 'name' => $a['name'], 'kiosk_id' => $a['kiosk_id']], 'admin_configured' => true];
    if ($a['kiosk_id']) {
        $kiosk = find_kiosk((int) $a['kiosk_id']);
        $out['kiosk'] = $kiosk ? public_kiosk($kiosk) : null;
    }
    json_out($out);
}

function logout(): never
{
    $a = require_role(['admin', 'worker']);
    if ($a['role'] === 'admin') {
        q('UPDATE fb_admin_sessions SET revoked_at = ? WHERE id = ?', [now(), $a['id']]);
    } else {
        q('UPDATE fb_devices SET revoked_at = ? WHERE id = ?', [now(), $a['id']]);
        audit(actor_label($a), 'device_unlinked', 'Se desvinculó desde el celular', null, $a['kiosk_id']);
        emit("kiosk:{$a['kiosk_id']}", 'devices', ['reason' => 'unlinked']);
    }
    json_out(['ok' => true]);
}

function admin_login(): never
{
    $b = body();
    rate_limit('login:' . client_ip(), 8, 900);
    if (admin_hash() === '') {
        fail(409, 'Todavía no se creó la contraseña de administrador. Usa el enlace de configuración.', 'SETUP_REQUIRED');
    }
    if (!check_admin_password((string) ($b['password'] ?? ''))) {
        audit('Desconocido', 'admin_login_failed', 'Contraseña incorrecta');
        fail(401, 'Contraseña incorrecta.');
    }
    $secret = random_token();
    q('INSERT INTO fb_admin_sessions (token_hash, label, created_at, last_seen, expires_at) VALUES (?, ?, ?, ?, ?)',
        [sha($secret), mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120), now(), now(), gmdate('Y-m-d H:i:s', time() + 30 * 86400)]);
    $id = (int) db()->lastInsertId();
    audit('Administrador', 'admin_login', 'Inicio de sesión');
    json_out(['token' => make_token('a', $id, $secret)]);
}

/**
 * First run: whoever holds the one-time setup link (config 'setup_token') creates the admin password.
 * Once a password exists this endpoint is closed for good.
 */
function admin_setup(): never
{
    $b = body();
    rate_limit('setup:' . client_ip(), 10, 900);
    if (admin_hash() !== '') {
        fail(409, 'La contraseña de administrador ya fue creada. Ingresa con ella.', 'ALREADY_CONFIGURED');
    }
    $expected = (string) config('setup_token', '');
    if ($expected === '' || !hash_equals($expected, (string) ($b['setup'] ?? ''))) {
        fail(403, 'Este enlace de configuración no es válido. Usa el enlace que te entregaron.', 'SETUP_INVALID');
    }
    $password = (string) ($b['password'] ?? '');
    if (mb_strlen($password) < 8 || mb_strlen($password) > 72) {
        fail(422, 'La contraseña debe tener entre 8 y 72 caracteres.');
    }
    if ($password !== (string) ($b['confirm'] ?? '')) {
        fail(422, 'Las contraseñas no coinciden.');
    }
    meta_set('admin_hash', password_hash($password, PASSWORD_DEFAULT));
    $secret = random_token();
    q('INSERT INTO fb_admin_sessions (token_hash, label, created_at, last_seen, expires_at) VALUES (?, ?, ?, ?, ?)',
        [sha($secret), mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120), now(), now(), gmdate('Y-m-d H:i:s', time() + 30 * 86400)]);
    $id = (int) db()->lastInsertId();
    audit('Administrador', 'admin_password_created', 'Se creó la contraseña de administrador');
    json_out(['token' => make_token('a', $id, $secret)]);
}

function admin_password(): never
{
    require_role(['admin']);
    $b = body();
    if (!check_admin_password((string) ($b['current'] ?? ''))) {
        fail(422, 'La contraseña actual no es correcta.');
    }
    $new = (string) ($b['password'] ?? '');
    validate_new_password($new);
    if (mb_strlen($new) < 8) {
        fail(422, 'La contraseña de administrador debe tener al menos 8 caracteres.');
    }
    meta_set('admin_hash', password_hash($new, PASSWORD_DEFAULT));
    // Every other admin session ends; this one stays.
    q('UPDATE fb_admin_sessions SET revoked_at = ? WHERE id <> ? AND revoked_at IS NULL', [now(), actor()['id']]);
    audit('Administrador', 'admin_password_changed', 'Se cambió la contraseña de administrador');
    json_out(['ok' => true]);
}

// ---- Kiosk ------------------------------------------------------------------------------------------------

function kiosk_register(): never
{
    $b = body();
    rate_limit('register:' . client_ip(), 8, 900);
    if (admin_hash() === '') {
        fail(409, 'Primero crea la contraseña de administrador.', 'SETUP_REQUIRED');
    }
    if (!check_admin_password((string) ($b['password'] ?? ''))) {
        fail(401, 'Contraseña de administrador incorrecta.');
    }
    $name = clean_text($b['name'] ?? '', 60, 'Cabina');
    $secret = random_token();
    q('INSERT INTO fb_kiosks (name, token_hash, state, user_agent, created_at, last_seen) VALUES (?, ?, ?, ?, ?, ?)',
        [$name, sha($secret), 'ready', mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), now(), now()]);
    $id = (int) db()->lastInsertId();
    audit('Administrador', 'kiosk_registered', "Cabina «{$name}» registrada", null, $id);
    emit('admin', 'kiosks', ['reason' => 'registered']);
    json_out(['token' => make_token('k', $id, $secret), 'kiosk' => public_kiosk(find_kiosk($id))]);
}

function kiosk_boot(): never
{
    $a = require_role(['kiosk']);
    q('UPDATE fb_kiosks SET last_seen = ? WHERE id = ?', [now(), $a['id']]);
    $kiosk = find_kiosk($a['id']);
    $pending = q("SELECT id, command FROM fb_commands WHERE kiosk_id = ? AND status IN ('sent','deferred') AND created_at > ? ORDER BY id",
        [$a['id'], gmdate('Y-m-d H:i:s', time() - 600)])->fetchAll();
    json_out(['kiosk' => public_kiosk($kiosk), 'pending' => $pending, 'last' => latest_stream_id()]);
}

function kiosk_status(): never
{
    $a = require_role(['kiosk']);
    $b = body();
    $screen = in_array($b['screen'] ?? '', ['idle', 'welcome', 'template', 'camera', 'processing', 'share', 'final', 'paused', 'maintenance', 'closed', 'setup'], true) ? $b['screen'] : '';
    $applied = in_array($b['applied_state'] ?? '', array_merge(KIOSK_STATES, ['idle']), true) ? $b['applied_state'] : '';
    $music = in_array($b['music_state'] ?? '', ['playing', 'stopped', 'blocked', 'missing', 'error'], true) ? $b['music_state'] : '';
    q('UPDATE fb_kiosks SET screen = ?, applied_state = ?, music_state = ?, last_seen = ? WHERE id = ?', [$screen, $applied, $music, now(), $a['id']]);
    emit("kiosk:{$a['id']}", 'screen', ['kiosk_id' => $a['id'], 'screen' => $screen, 'applied_state' => $applied, 'music_state' => $music]);
    json_out(['ok' => true]);
}

function kiosk_pairing(): never
{
    $a = require_role(['kiosk']);
    rate_limit("pairing:{$a['id']}", 30, 600);
    q('UPDATE fb_pairings SET expires_at = ? WHERE kiosk_id = ? AND used_at IS NULL AND expires_at > ?', [now(), $a['id'], now()]);
    $secret = random_token(18);
    do {
        $code = short_code();
    } while (q('SELECT 1 FROM fb_pairings WHERE code = ? AND expires_at > ?', [$code, now()])->fetchColumn());
    $expires = time() + 300;
    q('INSERT INTO fb_pairings (kiosk_id, token_hash, code, expires_at, created_at) VALUES (?, ?, ?, ?, ?)',
        [$a['id'], sha($secret), $code, gmdate('Y-m-d H:i:s', $expires), now()]);
    json_out(['url' => app_url('/control?pair=' . $secret), 'code' => $code, 'expires_at' => gmdate('c', $expires)]);
}

/** Staff access at the tablet: the event password (or the admin password) unlocks the hidden menu. */
function kiosk_verify(): never
{
    $a = require_role(['kiosk']);
    rate_limit("verify:{$a['id']}", 8, 300);
    $kiosk = find_kiosk($a['id']);
    $event = $kiosk['active_event_id'] ? find_event((int) $kiosk['active_event_id']) : null;
    $password = (string) (body()['password'] ?? '');
    $level = check_admin_password($password) ? 'admin' : (check_event_password($event, $password) ? 'event' : null);
    if (!$level) {
        audit('Cabina ' . $kiosk['name'], 'staff_unlock_failed', 'Contraseña incorrecta en la cabina', $event['id'] ?? null, $a['id']);
        fail(401, 'Contraseña incorrecta.');
    }
    $exp = time() + 600;
    $data = "staff:{$a['id']}:{$exp}";
    audit('Cabina ' . $kiosk['name'], 'staff_unlock', 'Menú de trabajador abierto en la cabina', $event['id'] ?? null, $a['id']);
    json_out(['staff' => base64_encode($data) . '.' . sign($data), 'level' => $level]);
}

function require_staff(int $kioskId): void
{
    [$b64, $sig] = array_pad(explode('.', (string) ($_SERVER['HTTP_X_FB_STAFF'] ?? ''), 2), 2, '');
    $data = (string) base64_decode($b64, true);
    [, $id, $exp] = array_pad(explode(':', $data), 3, '0');
    if (!$data || !hash_equals(sign($data), $sig) || (int) $id !== $kioskId || (int) $exp < time()) {
        fail(403, 'El acceso de trabajador venció. Ingresa la contraseña de nuevo.', 'STAFF_REQUIRED');
    }
}

function kiosk_local_command(): never
{
    $a = require_role(['kiosk']);
    require_staff($a['id']);
    $kiosk = find_kiosk($a['id']);
    $command = (string) (body()['command'] ?? '');
    if ($command === 'unlink_all') {
        $n = q('UPDATE fb_devices SET revoked_at = ? WHERE kiosk_id = ? AND revoked_at IS NULL', [now(), $a['id']])->rowCount();
        audit('Cabina ' . $kiosk['name'], 'devices_unlinked', "Se desvincularon {$n} celulares desde la cabina", null, $a['id']);
        emit("kiosk:{$a['id']}", 'devices', ['reason' => 'unlinked_all']);
        json_out(['ok' => true, 'count' => $n]);
    }
    json_out(['command' => issue_command($kiosk, $command, 'Cabina ' . $kiosk['name'] . ' (trabajador)')]);
}

// ---- Commands -----------------------------------------------------------------------------------------

function issue_command(array $kiosk, string $command, string $by): array
{
    if (!in_array($command, COMMANDS, true)) {
        fail(422, 'Comando desconocido.');
    }
    $kid = (int) $kiosk['id'];
    $eventId = $kiosk['active_event_id'] ? (int) $kiosk['active_event_id'] : null;
    if (in_array($command, ['start', 'resume', 'restart', 'pause'], true) && !$eventId) {
        fail(409, 'Primero inicia un evento en esta cabina.', 'NO_EVENT');
    }
    if (isset(STATE_COMMANDS[$command])) {
        $state = STATE_COMMANDS[$command];
        q('UPDATE fb_kiosks SET state = ? WHERE id = ?', [$state, $kid]);
        if ($eventId) {
            event_clock($eventId, $state !== 'closed');
        }
    } else {
        q('UPDATE fb_kiosks SET restart_seq = restart_seq + 1 WHERE id = ?', [$kid]);
    }
    q('INSERT INTO fb_commands (kiosk_id, command, issued_by, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?)', [$kid, $command, $by, 'sent', now(), now()]);
    $id = (int) db()->lastInsertId();
    $fresh = find_kiosk($kid);
    $labels = ['start' => 'Iniciar cabina', 'pause' => 'Pausar cabina', 'resume' => 'Reanudar cabina', 'restart' => 'Reiniciar cabina', 'close' => 'Cerrar cabina', 'maintenance' => 'Modo mantenimiento'];
    audit($by, 'command', $labels[$command], $eventId, $kid);
    emit("kiosk:{$kid}", 'command', ['id' => $id, 'command' => $command, 'state' => $fresh['state'], 'restart_seq' => (int) $fresh['restart_seq'], 'by' => $by]);
    broadcast_kiosk($kid, 'command');
    return ['id' => $id, 'command' => $command, 'status' => 'sent', 'kiosk' => public_kiosk($fresh)];
}

function command_ack(int $id): never
{
    $a = require_role(['kiosk']);
    $cmd = q('SELECT * FROM fb_commands WHERE id = ? AND kiosk_id = ?', [$id, $a['id']])->fetch();
    if (!$cmd) {
        fail(404, 'Comando no encontrado.');
    }
    $b = body();
    $status = in_array($b['status'] ?? '', ['applied', 'deferred', 'failed'], true) ? $b['status'] : 'applied';
    $result = clean_text($b['result'] ?? '', 200);
    q('UPDATE fb_commands SET status = ?, result = ?, updated_at = ? WHERE id = ?', [$status, $result, now(), $id]);
    if (isset($b['applied_state']) && in_array($b['applied_state'], array_merge(KIOSK_STATES, ['idle']), true)) {
        q('UPDATE fb_kiosks SET applied_state = ? WHERE id = ?', [$b['applied_state'], $a['id']]);
    }
    emit("kiosk:{$a['id']}", 'command_result', ['id' => $id, 'command' => $cmd['command'], 'status' => $status, 'result' => $result]);
    broadcast_kiosk($a['id'], 'ack');
    json_out(['ok' => true]);
}

// ---- Pairing ------------------------------------------------------------------------------------------------

function find_pairing(array $src): ?array
{
    $token = (string) ($src['token'] ?? '');
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($src['code'] ?? '')) ?? '');
    if ($token !== '') {
        $row = q('SELECT * FROM fb_pairings WHERE token_hash = ?', [sha($token)])->fetch();
    } elseif (strlen($code) === 6) {
        $row = q('SELECT * FROM fb_pairings WHERE code = ? ORDER BY id DESC LIMIT 1', [$code])->fetch();
    } else {
        return null;
    }
    if (!$row || $row['used_at'] !== null || strtotime($row['expires_at'] . ' UTC') < time() || (int) $row['failures'] >= 5) {
        return null;
    }
    return $row;
}

function pair_info(): never
{
    rate_limit('pairinfo:' . client_ip(), 40, 300);
    $p = find_pairing($_GET);
    if (!$p) {
        fail(404, 'Este código ya no es válido. Pide uno nuevo en la cabina.', 'PAIRING_INVALID');
    }
    $kiosk = find_kiosk((int) $p['kiosk_id']);
    $event = $kiosk && $kiosk['active_event_id'] ? find_event((int) $kiosk['active_event_id']) : null;
    json_out([
        'kiosk' => ['id' => (int) $kiosk['id'], 'name' => $kiosk['name'], 'online' => kiosk_online($kiosk)],
        'event' => $event ? ['name' => $event['name']] : null,
        'needs' => $event ? 'event' : 'admin',
        'expires_at' => iso($p['expires_at']),
    ]);
}

function pair_claim(): never
{
    $b = body();
    rate_limit('pairclaim:' . client_ip(), 12, 600);
    $p = find_pairing($b);
    if (!$p) {
        fail(404, 'Este código ya no es válido. Pide uno nuevo en la cabina.', 'PAIRING_INVALID');
    }
    $kiosk = find_kiosk((int) $p['kiosk_id']);
    $event = $kiosk['active_event_id'] ? find_event((int) $kiosk['active_event_id']) : null;
    $password = (string) ($b['password'] ?? '');
    if (!check_event_password($event, $password) && !check_admin_password($password)) {
        q('UPDATE fb_pairings SET failures = failures + 1 WHERE id = ?', [$p['id']]);
        audit('Celular', 'pairing_failed', 'Contraseña incorrecta al vincular', $event['id'] ?? null, (int) $kiosk['id']);
        fail(401, $event ? 'Contraseña incorrecta. Usa la contraseña del evento.' : 'Contraseña incorrecta. Usa la contraseña de administrador.');
    }
    $name = clean_text($b['device_name'] ?? '', 60, 'Celular');
    $secret = random_token();
    db()->beginTransaction();
    $claimed = q('UPDATE fb_pairings SET used_at = ? WHERE id = ? AND used_at IS NULL', [now(), $p['id']])->rowCount();
    if (!$claimed) {
        db()->rollBack();
        fail(409, 'Este código ya se usó. Pide uno nuevo en la cabina.', 'PAIRING_INVALID');
    }
    q('INSERT INTO fb_devices (kiosk_id, name, token_hash, user_agent, created_at, last_seen) VALUES (?, ?, ?, ?, ?, ?)',
        [$kiosk['id'], $name, sha($secret), mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), now(), now()]);
    $deviceId = (int) db()->lastInsertId();
    q('UPDATE fb_pairings SET device_id = ? WHERE id = ?', [$deviceId, $p['id']]);
    db()->commit();
    audit("Celular {$name}", 'device_linked', "Vinculado con la cabina «{$kiosk['name']}»", $event['id'] ?? null, (int) $kiosk['id']);
    emit("kiosk:{$kiosk['id']}", 'paired', ['device' => ['id' => $deviceId, 'name' => $name]]);
    emit("kiosk:{$kiosk['id']}", 'devices', ['reason' => 'linked']);
    json_out(['token' => make_token('w', $deviceId, $secret), 'device' => ['id' => $deviceId, 'name' => $name], 'kiosk' => public_kiosk(find_kiosk((int) $kiosk['id']))]);
}

function devices_list(): never
{
    $a = require_role(['admin', 'worker']);
    if ($a['role'] === 'admin' && empty($_GET['kiosk_id'])) {
        $rows = q('SELECT d.*, k.name AS kiosk_name FROM fb_devices d JOIN fb_kiosks k ON k.id = d.kiosk_id WHERE d.revoked_at IS NULL ORDER BY d.id DESC')->fetchAll();
    } else {
        $kiosk = target_kiosk($a, $_GET['kiosk_id'] ?? null);
        $rows = q('SELECT d.*, k.name AS kiosk_name FROM fb_devices d JOIN fb_kiosks k ON k.id = d.kiosk_id WHERE d.kiosk_id = ? AND d.revoked_at IS NULL ORDER BY d.id DESC', [$kiosk['id']])->fetchAll();
    }
    json_out(['items' => array_map(fn ($d) => [
        'id' => (int) $d['id'], 'name' => $d['name'], 'kiosk_id' => (int) $d['kiosk_id'], 'kiosk_name' => $d['kiosk_name'],
        'online' => $d['last_seen'] !== null && strtotime($d['last_seen'] . ' UTC') > time() - 25,
        'last_seen' => iso($d['last_seen']), 'created_at' => iso($d['created_at']), 'current' => $a['role'] === 'worker' && (int) $d['id'] === $a['id'],
    ], $rows)]);
}

function device_revoke(int $id): never
{
    $a = require_role(['admin', 'worker']);
    $d = q('SELECT * FROM fb_devices WHERE id = ? AND revoked_at IS NULL', [$id])->fetch();
    if (!$d || ($a['role'] === 'worker' && (int) $d['kiosk_id'] !== $a['kiosk_id'])) {
        fail(404, 'No encontramos ese dispositivo.');
    }
    q('UPDATE fb_devices SET revoked_at = ? WHERE id = ?', [now(), $id]);
    audit(actor_label($a), 'device_revoked', "Se desconectó el celular «{$d['name']}»", null, (int) $d['kiosk_id']);
    emit("device:{$id}", 'revoked', []);
    emit("kiosk:{$d['kiosk_id']}", 'devices', ['reason' => 'revoked']);
    json_out(['ok' => true]);
}

// ---- Control center --------------------------------------------------------------------------------------

function control_overview(): never
{
    $a = require_role(['admin', 'worker']);
    $kiosk = target_kiosk($a, $_GET['kiosk_id'] ?? null);
    $pk = public_kiosk($kiosk);
    $last = q('SELECT id, command, status, result, issued_by, created_at FROM fb_commands WHERE kiosk_id = ? ORDER BY id DESC LIMIT 8', [$kiosk['id']])->fetchAll();
    json_out([
        'kiosk' => $pk,
        'stats' => $pk['active_event'] ? event_stats($pk['active_event']['id']) : null,
        'commands' => array_map(fn ($c) => ['id' => (int) $c['id'], 'command' => $c['command'], 'status' => $c['status'], 'result' => $c['result'], 'by' => $c['issued_by'], 'at' => iso($c['created_at'])], $last),
        'device' => $a['role'] === 'worker' ? ['id' => $a['id'], 'name' => $a['name']] : null,
    ]);
}

/** Background music on/off and volume for a booth, from a linked phone or the admin. */
function control_music(): never
{
    $a = require_role(['admin', 'worker']);
    $b = body();
    $kiosk = target_kiosk($a, $b['kiosk_id'] ?? null);
    $on = array_key_exists('on', $b) ? (bool) $b['on'] : (bool) $kiosk['music_on'];
    $volume = array_key_exists('volume', $b) ? clean_int($b['volume'], 0, 100, (int) $kiosk['music_volume']) : (int) $kiosk['music_volume'];
    if ($on && !music_src()) {
        fail(409, 'Todavía no hay música cargada en el servidor.');
    }
    q('UPDATE fb_kiosks SET music_on = ?, music_volume = ? WHERE id = ?', [$on ? 1 : 0, $volume, $kiosk['id']]);
    if ($on !== (bool) $kiosk['music_on']) {
        audit(actor_label($a), 'music', $on ? 'Música encendida' : 'Música apagada', $kiosk['active_event_id'] ? (int) $kiosk['active_event_id'] : null, (int) $kiosk['id']);
    }
    broadcast_kiosk((int) $kiosk['id'], 'music');
    json_out(['kiosk' => public_kiosk(find_kiosk((int) $kiosk['id']))]);
}

function control_preview(): never
{
    $a = require_role(['admin', 'worker']);
    $b = body();
    $kiosk = target_kiosk($a, $b['kiosk_id'] ?? null);
    $event = $kiosk['active_event_id'] ? find_event((int) $kiosk['active_event_id']) : null;
    $base = $event ? event_config($event) : default_config();
    $config = clean_config(is_array($b['config'] ?? null) ? $b['config'] : [], $base);
    emit("kiosk:{$kiosk['id']}", 'preview', ['config' => $config, 'seconds' => 12, 'by' => actor_label($a)]);
    json_out(['ok' => true, 'config' => $config]);
}

// ---- Events -------------------------------------------------------------------------------------------------

function events_list(): never
{
    $a = require_role(['admin', 'worker']);
    if ($a['role'] === 'worker') {
        $rows = q('SELECT * FROM fb_events WHERE kiosk_id = ? OR kiosk_id IS NULL ORDER BY (status = \'active\') DESC, updated_at DESC', [$a['kiosk_id']])->fetchAll();
    } else {
        $rows = q('SELECT * FROM fb_events ORDER BY (status = \'active\') DESC, updated_at DESC')->fetchAll();
    }
    json_out(['items' => array_map(fn ($e) => public_event($e) + ['stats' => event_stats((int) $e['id'])], $rows)]);
}

function event_input(array $b, ?array $existing): array
{
    $fields = [];
    if (!$existing || array_key_exists('name', $b)) $fields['name'] = str_in($b, 'name', 120, true, 'El nombre del evento');
    if (!$existing || array_key_exists('type', $b)) $fields['type'] = in_array($b['type'] ?? '', EVENT_TYPES, true) ? $b['type'] : 'other';
    if (array_key_exists('host', $b)) $fields['host'] = str_in($b, 'host', 120, false, 'El anfitrión');
    if (array_key_exists('description', $b)) $fields['description'] = str_in($b, 'description', 600, false, 'La descripción');
    if (array_key_exists('date', $b)) {
        $date = (string) $b['date'];
        $fields['event_date'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && strtotime($date) ? $date : null;
    }
    if (array_key_exists('config', $b) && is_array($b['config'])) {
        $fields['config'] = json_encode(clean_config($b['config'], $existing ? event_config($existing) : default_config()), JSON_UNESCAPED_UNICODE);
    } elseif (!$existing) {
        $fields['config'] = json_encode(default_config(), JSON_UNESCAPED_UNICODE);
    }
    return $fields;
}

function can_touch_event(array $a, array $event): void
{
    if ($a['role'] === 'worker' && $event['kiosk_id'] !== null && (int) $event['kiosk_id'] !== $a['kiosk_id']) {
        fail(404, 'No encontramos ese evento.');
    }
}

function event_create(): never
{
    $a = require_role(['admin', 'worker']);
    $b = body();
    $fields = event_input($b, null);
    $password = (string) ($b['password'] ?? '');
    if ($password !== '') {
        validate_new_password($password, 'La contraseña del evento');
    }
    $kioskId = $a['role'] === 'worker' ? $a['kiosk_id'] : (!empty($b['kiosk_id']) && find_kiosk((int) $b['kiosk_id']) ? (int) $b['kiosk_id'] : null);
    q('INSERT INTO fb_events (kiosk_id, name, type, host, event_date, description, config, password_hash, status, created_by, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
        $kioskId, $fields['name'], $fields['type'], $fields['host'] ?? '', $fields['event_date'] ?? null, $fields['description'] ?? '',
        $fields['config'], $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : '', 'draft', actor_label($a), now(), now(),
    ]);
    $id = (int) db()->lastInsertId();
    audit(actor_label($a), 'event_created', "Evento «{$fields['name']}» creado", $id, $kioskId);
    emit('admin', 'events', ['reason' => 'created']);
    if ($kioskId) {
        emit("kiosk:{$kioskId}", 'events', ['reason' => 'created']);
    }
    json_out(['event' => public_event(find_event($id))], 201);
}

function event_route(string $method, int $id, string $action): never
{
    $a = require_role(['admin', 'worker']);
    $event = find_event($id);
    if (!$event) {
        fail(404, 'No encontramos ese evento.');
    }
    can_touch_event($a, $event);
    $by = actor_label($a);

    if ($method === 'GET' && $action === '') {
        json_out(['event' => public_event($event), 'stats' => event_stats($id)]);
    }
    if ($method === 'GET' && $action === 'sessions') {
        $rows = q('SELECT * FROM fb_sessions WHERE event_id = ? ORDER BY id DESC LIMIT 300', [$id])->fetchAll();
        json_out(['items' => array_map('public_session_row', $rows)]);
    }
    if ($method === 'PATCH' && $action === '') {
        if ($event['status'] === 'ended') {
            fail(409, 'Este evento ya terminó. Duplícalo para usar su configuración otra vez.');
        }
        $fields = event_input(body(), $event);
        if ($fields) {
            $sets = implode(', ', array_map(fn ($k) => "{$k} = ?", array_keys($fields)));
            q("UPDATE fb_events SET {$sets}, updated_at = ? WHERE id = ?", array_merge(array_values($fields), [now(), $id]));
        }
        $fresh = find_event($id);
        audit($by, 'event_updated', "Configuración de «{$fresh['name']}» actualizada", $id, $fresh['kiosk_id'] ? (int) $fresh['kiosk_id'] : null);
        event_changed($fresh, 'updated');
        json_out(['event' => public_event($fresh)]);
    }
    if ($method === 'POST' && $action === 'password') {
        $b = body();
        $new = (string) ($b['password'] ?? '');
        validate_new_password($new, 'La contraseña del evento');
        if ($a['role'] === 'worker' && $event['password_hash'] !== '' && !check_event_password($event, (string) ($b['current'] ?? ''))) {
            fail(422, 'La contraseña actual del evento no es correcta.');
        }
        q('UPDATE fb_events SET password_hash = ?, updated_at = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), now(), $id]);
        audit($by, 'event_password_changed', "Contraseña de «{$event['name']}» cambiada", $id, $event['kiosk_id'] ? (int) $event['kiosk_id'] : null);
        json_out(['ok' => true, 'event' => public_event(find_event($id))]);
    }
    if ($method === 'POST' && $action === 'duplicate') {
        $name = mb_substr($event['name'] . ' (copia)', 0, 120);
        q('INSERT INTO fb_events (kiosk_id, name, type, host, event_date, description, config, password_hash, status, created_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?)', [$event['kiosk_id'], $name, $event['type'], $event['host'], $event['description'], $event['config'], '', 'draft', $by, now(), now()]);
        $newId = (int) db()->lastInsertId();
        audit($by, 'event_duplicated', "«{$event['name']}» duplicado como «{$name}»", $newId, $event['kiosk_id'] ? (int) $event['kiosk_id'] : null);
        emit('admin', 'events', ['reason' => 'created']);
        if ($event['kiosk_id']) {
            emit("kiosk:{$event['kiosk_id']}", 'events', ['reason' => 'created']);
        }
        json_out(['event' => public_event(find_event($newId))], 201);
    }
    if ($method === 'POST' && $action === 'activate') {
        event_activate($a, $event);
    }
    if ($method === 'POST' && $action === 'end') {
        event_end($a, $event);
    }
    if ($method === 'DELETE' && $action === '') {
        require_role(['admin']);
        if ($event['status'] === 'active') {
            fail(409, 'Finaliza el evento antes de eliminarlo.');
        }
        $sessions = q('SELECT file FROM fb_sessions WHERE event_id = ?', [$id])->fetchAll();
        foreach ($sessions as $s) {
            @unlink(MEDIA_DIR . '/' . $s['file']);
        }
        q('DELETE FROM fb_sessions WHERE event_id = ?', [$id]);
        q('DELETE FROM fb_events WHERE id = ?', [$id]);
        audit($by, 'event_deleted', "Evento «{$event['name']}» eliminado con sus fotos", null, null);
        emit('admin', 'events', ['reason' => 'deleted']);
        json_out(['ok' => true]);
    }
    fail(404, 'Ruta no encontrada.');
}

function event_changed(array $event, string $reason): void
{
    emit('admin', 'events', ['reason' => $reason, 'id' => (int) $event['id']]);
    if ($event['kiosk_id']) {
        emit("kiosk:{$event['kiosk_id']}", 'events', ['reason' => $reason, 'id' => (int) $event['id']]);
    }
    $kiosk = q('SELECT id FROM fb_kiosks WHERE active_event_id = ?', [$event['id']])->fetchColumn();
    if ($kiosk) {
        emit("kiosk:{$kiosk}", 'event', ['reason' => $reason, 'event' => public_event($event)]);
    }
}

function event_activate(array $a, array $event): never
{
    $b = body();
    if ($event['status'] === 'ended') {
        fail(409, 'Este evento ya terminó. Duplícalo para volver a usar su configuración.');
    }
    if ($event['password_hash'] === '') {
        fail(422, 'Configura la contraseña del evento antes de iniciarlo.', 'PASSWORD_REQUIRED');
    }
    $kiosk = target_kiosk($a, $b['kiosk_id'] ?? $event['kiosk_id']);
    $current = $kiosk['active_event_id'] ? find_event((int) $kiosk['active_event_id']) : null;
    if ($current && (int) $current['id'] !== (int) $event['id'] && empty($b['confirm'])) {
        json_out(['needs_confirm' => true, 'current' => ['id' => (int) $current['id'], 'name' => $current['name']]], 409);
    }
    $other = q('SELECT id, name FROM fb_kiosks WHERE active_event_id = ? AND id <> ? AND revoked_at IS NULL', [$event['id'], $kiosk['id']])->fetch();
    if ($other) {
        fail(409, "Este evento ya está activo en la cabina «{$other['name']}».");
    }
    $by = actor_label($a);
    if ($current && (int) $current['id'] !== (int) $event['id']) {
        event_clock((int) $current['id'], false);
        q("UPDATE fb_events SET status = 'inactive', updated_at = ? WHERE id = ?", [now(), $current['id']]);
        audit($by, 'event_switched', "«{$current['name']}» quedó en pausa al cambiar de evento", (int) $current['id'], (int) $kiosk['id']);
    }
    q("UPDATE fb_events SET status = 'active', kiosk_id = ?, started_at = COALESCE(started_at, ?), updated_at = ? WHERE id = ?", [$kiosk['id'], now(), now(), $event['id']]);
    q("UPDATE fb_kiosks SET active_event_id = ?, state = 'ready', restart_seq = restart_seq + 1 WHERE id = ?", [$event['id'], $kiosk['id']]);
    event_clock((int) $event['id'], true);
    audit($by, 'event_activated', "Evento «{$event['name']}» iniciado en «{$kiosk['name']}»", (int) $event['id'], (int) $kiosk['id']);
    $fresh = find_event((int) $event['id']);
    emit("kiosk:{$kiosk['id']}", 'event', ['reason' => 'activated', 'event' => public_event($fresh)]);
    broadcast_kiosk((int) $kiosk['id'], 'event');
    emit('admin', 'events', ['reason' => 'activated']);
    json_out(['event' => public_event($fresh), 'kiosk' => public_kiosk(find_kiosk((int) $kiosk['id']))]);
}

function event_end(array $a, array $event): never
{
    if ($event['status'] === 'ended') {
        json_out(['event' => public_event($event)]);
    }
    event_clock((int) $event['id'], false);
    q("UPDATE fb_events SET status = 'ended', ended_at = ?, updated_at = ? WHERE id = ?", [now(), now(), $event['id']]);
    $kiosk = q('SELECT id FROM fb_kiosks WHERE active_event_id = ?', [$event['id']])->fetchColumn();
    if ($kiosk) {
        q('UPDATE fb_kiosks SET active_event_id = NULL, restart_seq = restart_seq + 1 WHERE id = ?', [$kiosk]);
        emit("kiosk:{$kiosk}", 'event', ['reason' => 'ended', 'event' => null]);
        broadcast_kiosk((int) $kiosk, 'event');
    }
    audit(actor_label($a), 'event_ended', "Evento «{$event['name']}» finalizado", (int) $event['id'], $kiosk ? (int) $kiosk : null);
    emit('admin', 'events', ['reason' => 'ended']);
    json_out(['event' => public_event(find_event((int) $event['id']))]);
}

// ---- Photo sessions ----------------------------------------------------------------------------------------

function public_session_row(array $s): array
{
    return [
        'id' => $s['public_id'], 'layout' => $s['layout'], 'shots' => (int) $s['shots'],
        'image' => app_url('/media/' . $s['file']), 'download_url' => app_url('/download/' . $s['public_id']),
        'width' => (int) $s['width'], 'height' => (int) $s['height'],
        'qr' => (int) $s['qr_count'], 'emails' => (int) $s['email_count'], 'downloads' => (int) $s['download_count'], 'views' => (int) $s['view_count'],
        'created_at' => iso($s['created_at']),
    ];
}

function session_upload(): never
{
    $a = require_role(['kiosk']);
    $kiosk = find_kiosk($a['id']);
    $event = $kiosk['active_event_id'] ? find_event((int) $kiosk['active_event_id']) : null;
    if (!$event) {
        fail(409, 'No hay un evento activo en esta cabina.', 'NO_EVENT');
    }
    $layout = in_array($_POST['layout'] ?? '', LAYOUTS, true) ? $_POST['layout'] : null;
    $file = $_FILES['photo'] ?? null;
    if (!$layout || !$file || $file['error'] !== UPLOAD_ERR_OK) {
        fail(422, 'No recibimos la foto.');
    }
    if ($file['size'] > 12 * 1024 * 1024) {
        fail(413, 'La foto es demasiado grande.');
    }
    $info = @getimagesize($file['tmp_name']);
    if (!$info || $info[2] !== IMAGETYPE_JPEG) {
        fail(422, 'La foto debe ser JPG.');
    }
    $publicId = substr(str_replace(['-', '_'], ['a', 'b'], random_token(16)), 0, 16);
    $dir = MEDIA_DIR . '/e' . (int) $event['id'];
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        fail(500, 'No pudimos guardar la foto.');
    }
    $name = 'e' . (int) $event['id'] . "/{$publicId}.jpg";
    if (!move_uploaded_file($file['tmp_name'], MEDIA_DIR . '/' . $name)) {
        fail(500, 'No pudimos guardar la foto.');
    }
    @chmod(MEDIA_DIR . '/' . $name, 0644);
    $shots = $layout[0] === '4' ? 4 : 2;
    q('INSERT INTO fb_sessions (public_id, event_id, kiosk_id, layout, shots, file, width, height, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$publicId, $event['id'], $kiosk['id'], $layout, $shots, $name, $info[0], $info[1], now()]);
    q('UPDATE fb_events SET last_activity = ? WHERE id = ?', [now(), $event['id']]);
    $session = q('SELECT * FROM fb_sessions WHERE public_id = ?', [$publicId])->fetch();
    emit("kiosk:{$kiosk['id']}", 'stats', ['event_id' => (int) $event['id'], 'stats' => event_stats((int) $event['id'])]);
    emit('admin', 'session', ['event_id' => (int) $event['id']]);
    json_out(['session' => public_session_row($session)], 201);
}

function kiosk_session(string $publicId): array
{
    $a = require_role(['kiosk']);
    $s = q('SELECT * FROM fb_sessions WHERE public_id = ? AND kiosk_id = ?', [$publicId, $a['id']])->fetch();
    if (!$s) {
        fail(404, 'No encontramos esa foto.');
    }
    return $s;
}

function session_qr(string $publicId): never
{
    $s = kiosk_session($publicId);
    q('UPDATE fb_sessions SET qr_count = qr_count + 1 WHERE id = ?', [$s['id']]);
    emit("kiosk:{$s['kiosk_id']}", 'stats', ['event_id' => (int) $s['event_id'], 'stats' => event_stats((int) $s['event_id'])]);
    json_out(['ok' => true]);
}

function session_email(string $publicId): never
{
    $s = kiosk_session($publicId);
    $email = strtolower(trim((string) (body()['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
        fail(422, 'Revisa el correo: parece que falta algo.');
    }
    rate_limit("email:{$s['kiosk_id']}", 60, 3600);
    rate_limit("email-to:{$email}", 5, 3600);
    $event = find_event((int) $s['event_id']);
    [$html, $text] = photo_email($event, $s, app_url('/download/' . $s['public_id']), app_url('/media/' . $s['file']));
    if (!send_mail($email, '¡Tu Foto Está Lista Para Descargar!', $html, $text)) {
        fail(502, 'No pudimos enviar el correo. Usa el código QR.');
    }
    q('UPDATE fb_sessions SET email_count = email_count + 1 WHERE id = ?', [$s['id']]);
    emit("kiosk:{$s['kiosk_id']}", 'stats', ['event_id' => (int) $s['event_id'], 'stats' => event_stats((int) $s['event_id'])]);
    json_out(['ok' => true]);
}

function public_session(string $publicId, bool $download): never
{
    $s = q('SELECT s.*, e.name AS event_name, e.config AS event_config, e.type AS event_type FROM fb_sessions s JOIN fb_events e ON e.id = s.event_id WHERE s.public_id = ?', [$publicId])->fetch();
    if (!$s || !is_file(MEDIA_DIR . '/' . $s['file'])) {
        fail(404, 'Esta foto no existe o fue eliminada.');
    }
    if ($download) {
        q('UPDATE fb_sessions SET download_count = download_count + 1 WHERE id = ?', [$s['id']]);
        emit("kiosk:{$s['kiosk_id']}", 'stats', ['event_id' => (int) $s['event_id'], 'stats' => event_stats((int) $s['event_id'])]);
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $s['event_name']) ?: 'foto')) ?? 'foto', '-') ?: 'foto';
        header('Content-Type: image/jpeg');
        header('Content-Length: ' . filesize(MEDIA_DIR . '/' . $s['file']));
        header('Content-Disposition: attachment; filename="facubooth-' . $slug . '-' . $s['public_id'] . '.jpg"');
        header('Cache-Control: private, no-store');
        readfile(MEDIA_DIR . '/' . $s['file']);
        exit;
    }
    q('UPDATE fb_sessions SET view_count = view_count + 1 WHERE id = ?', [$s['id']]);
    $cfg = clean_config(json_decode((string) $s['event_config'], true) ?: [], default_config());
    json_out(['session' => public_session_row($s), 'event' => [
        'name' => $s['event_name'], 'display_name' => $cfg['display_name'], 'theme' => $cfg['theme'],
        'primary' => $cfg['primary'], 'secondary' => $cfg['secondary'],
    ]]);
}

function session_delete(string $publicId): never
{
    require_role(['admin']);
    $s = q('SELECT * FROM fb_sessions WHERE public_id = ?', [$publicId])->fetch();
    if (!$s) {
        fail(404, 'No encontramos esa foto.');
    }
    @unlink(MEDIA_DIR . '/' . $s['file']);
    q('DELETE FROM fb_sessions WHERE id = ?', [$s['id']]);
    audit('Administrador', 'session_deleted', "Foto {$publicId} eliminada", (int) $s['event_id'], (int) $s['kiosk_id']);
    json_out(['ok' => true]);
}

// ---- Admin -----------------------------------------------------------------------------------------------------

function admin_dashboard(): never
{
    require_role(['admin']);
    $kiosks = array_map('public_kiosk', q('SELECT * FROM fb_kiosks WHERE revoked_at IS NULL ORDER BY id')->fetchAll());
    $events = q('SELECT COUNT(*) total, SUM(status = \'active\') active, SUM(status = \'ended\') ended, COALESCE(SUM(active_seconds), 0) secs FROM fb_events')->fetch();
    $devices = (int) q('SELECT COUNT(*) FROM fb_devices WHERE revoked_at IS NULL')->fetchColumn();
    $online = (int) q('SELECT COUNT(*) FROM fb_devices WHERE revoked_at IS NULL AND last_seen > ?', [gmdate('Y-m-d H:i:s', time() - 25)])->fetchColumn();
    $per = q('SELECT e.*, COUNT(s.id) sessions, COALESCE(SUM(s.shots),0) photos, COALESCE(SUM(s.download_count),0) downloads, COALESCE(SUM(s.qr_count),0) qrs,
        COALESCE(SUM(s.email_count),0) emails FROM fb_events e LEFT JOIN fb_sessions s ON s.event_id = e.id GROUP BY e.id ORDER BY e.updated_at DESC LIMIT 50')->fetchAll();
    $lastActivity = q('SELECT MAX(created_at) FROM fb_audit')->fetchColumn();
    json_out([
        'stats' => event_stats() + [
            'events' => (int) $events['total'], 'events_active' => (int) $events['active'], 'events_ended' => (int) $events['ended'],
            'devices' => $devices, 'devices_online' => $online, 'last_activity' => iso($lastActivity ?: null),
        ],
        'kiosks' => $kiosks,
        'per_event' => array_map(fn ($e) => [
            'id' => (int) $e['id'], 'name' => $e['name'], 'status' => $e['status'], 'type' => $e['type'],
            'sessions' => (int) $e['sessions'], 'photos' => (int) $e['photos'], 'downloads' => (int) $e['downloads'], 'qr' => (int) $e['qrs'], 'emails' => (int) $e['emails'],
            'active_seconds' => public_event($e)['active_seconds'], 'last_activity' => iso($e['last_activity']),
        ], $per),
    ]);
}

function admin_kiosk(string $method, int $id): never
{
    require_role(['admin']);
    $kiosk = find_kiosk($id);
    if (!$kiosk) {
        fail(404, 'No encontramos esa cabina.');
    }
    if ($method === 'PATCH') {
        $name = clean_text(body()['name'] ?? '', 60, $kiosk['name']);
        q('UPDATE fb_kiosks SET name = ? WHERE id = ?', [$name, $id]);
        audit('Administrador', 'kiosk_renamed', "Cabina «{$kiosk['name']}» ahora se llama «{$name}»", null, $id);
        broadcast_kiosk($id, 'renamed');
        json_out(['kiosk' => public_kiosk(find_kiosk($id))]);
    }
    if ($method === 'DELETE') {
        if ($kiosk['active_event_id']) {
            fail(409, 'Finaliza el evento activo de esta cabina antes de quitarla.');
        }
        q('UPDATE fb_kiosks SET revoked_at = ? WHERE id = ?', [now(), $id]);
        q('UPDATE fb_devices SET revoked_at = ? WHERE kiosk_id = ? AND revoked_at IS NULL', [now(), $id]);
        audit('Administrador', 'kiosk_revoked', "Cabina «{$kiosk['name']}» quitada y sus celulares desconectados", null, $id);
        emit("kiosk:{$id}", 'revoked', []);
        json_out(['ok' => true]);
    }
    fail(405, 'Método no permitido.');
}

/** NORMAL / MANTENIMIENTO / CERRADO for every booth at once. */
function admin_system_state(): never
{
    require_role(['admin']);
    $map = ['normal' => 'resume', 'maintenance' => 'maintenance', 'closed' => 'close'];
    $state = (string) (body()['state'] ?? '');
    if (!isset($map[$state])) {
        fail(422, 'Estado desconocido.');
    }
    $done = [];
    foreach (q('SELECT * FROM fb_kiosks WHERE revoked_at IS NULL')->fetchAll() as $kiosk) {
        if ($state === 'normal' && !$kiosk['active_event_id']) {
            q("UPDATE fb_kiosks SET state = 'ready' WHERE id = ?", [$kiosk['id']]);
            broadcast_kiosk((int) $kiosk['id'], 'state');
            continue;
        }
        $done[] = issue_command($kiosk, $map[$state], 'Administrador');
    }
    meta_set('system_state', $state);
    json_out(['ok' => true, 'commands' => $done]);
}
