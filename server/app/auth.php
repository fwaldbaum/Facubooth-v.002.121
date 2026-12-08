<?php
declare(strict_types=1);

// Three kinds of bearer tokens, all "<kind>.<row id>.<secret>" with only sha256(secret) stored:
//   a.* admin session (password login), k.* kiosk (a registered tablet), w.* worker (a paired phone).

function bearer(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($h === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $h = $v;
            }
        }
    }
    if ($h === '' && isset($_SERVER['HTTP_X_FB_TOKEN'])) {
        return (string) $_SERVER['HTTP_X_FB_TOKEN'];
    }
    return preg_match('/^Bearer\s+(\S+)$/i', (string) $h, $m) ? $m[1] : '';
}

function make_token(string $kind, int $id, string $secret): string
{
    return "{$kind}.{$id}.{$secret}";
}

/** Resolves a token to an actor, or null. Also touches last_seen so presence stays fresh. */
function resolve_token(string $token): ?array
{
    if (!preg_match('/^([akw])\.(\d+)\.([A-Za-z0-9_-]{20,})$/', $token, $m)) {
        return null;
    }
    [, $kind, $id, $secret] = $m;
    $id = (int) $id;
    $hash = sha($secret);
    if ($kind === 'a') {
        $row = q('SELECT * FROM fb_admin_sessions WHERE id = ? AND revoked_at IS NULL AND expires_at > ?', [$id, now()])->fetch();
        if (!$row || !hash_equals($row['token_hash'], $hash)) {
            return null;
        }
        if (strtotime($row['last_seen'] . ' UTC') < time() - 60) {
            q('UPDATE fb_admin_sessions SET last_seen = ? WHERE id = ?', [now(), $id]);
        }
        return ['role' => 'admin', 'id' => $id, 'kiosk_id' => null, 'name' => 'Administrador'];
    }
    if ($kind === 'k') {
        $row = q('SELECT * FROM fb_kiosks WHERE id = ? AND revoked_at IS NULL', [$id])->fetch();
        if (!$row || !hash_equals($row['token_hash'], $hash)) {
            return null;
        }
        return ['role' => 'kiosk', 'id' => $id, 'kiosk_id' => $id, 'name' => $row['name']];
    }
    $row = q('SELECT d.*, k.revoked_at AS kiosk_revoked FROM fb_devices d JOIN fb_kiosks k ON k.id = d.kiosk_id WHERE d.id = ? AND d.revoked_at IS NULL', [$id])->fetch();
    if (!$row || $row['kiosk_revoked'] !== null || !hash_equals($row['token_hash'], $hash)) {
        return null;
    }
    return ['role' => 'worker', 'id' => $id, 'kiosk_id' => (int) $row['kiosk_id'], 'name' => $row['name']];
}

function actor(): ?array
{
    static $actor = false;
    if ($actor === false) {
        $token = bearer();
        $actor = $token !== '' ? resolve_token($token) : null;
    }
    return $actor;
}

/** @param string[] $roles */
function require_role(array $roles): array
{
    $a = actor();
    if (!$a) {
        fail(401, 'Tu sesión no es válida o fue revocada.', 'UNAUTHORIZED');
    }
    if (!in_array($a['role'], $roles, true)) {
        fail(403, 'No tienes permiso para hacer esto.', 'FORBIDDEN');
    }
    return $a;
}

function actor_label(array $a): string
{
    return match ($a['role']) {
        'admin' => 'Administrador',
        'kiosk' => 'Cabina ' . $a['name'],
        default => 'Celular ' . $a['name'],
    };
}

/** Kiosk a worker or kiosk acts on; admins name it explicitly. */
function target_kiosk(array $a, mixed $requested = null): array
{
    $id = $a['role'] === 'admin' ? (int) $requested : (int) $a['kiosk_id'];
    $kiosk = $id ? find_kiosk($id) : null;
    if (!$kiosk) {
        fail(404, 'No encontramos esa cabina.');
    }
    return $kiosk;
}

function admin_hash(): string
{
    return meta_get('admin_hash') ?? (string) config('admin_password_hash', '');
}

function check_admin_password(string $password): bool
{
    $hash = admin_hash();
    return $hash !== '' && $password !== '' && password_verify($password, $hash);
}

function check_event_password(?array $event, string $password): bool
{
    return $event && $event['password_hash'] !== '' && $password !== '' && password_verify($password, $event['password_hash']);
}

function validate_new_password(string $password, string $label = 'La contraseña'): void
{
    if (mb_strlen($password) < 4) {
        fail(422, "{$label} debe tener al menos 4 caracteres.");
    }
    if (mb_strlen($password) > 72) {
        fail(422, "{$label} es demasiado larga.");
    }
}
