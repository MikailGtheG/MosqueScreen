<?php

declare(strict_types=1);

const LOGIN_WINDOW_SECONDS = 900;
const LOGIN_MAX_PER_ACCOUNT = 10;
const LOGIN_MAX_PER_IP = 50;

function bearer_token(): string {
    return preg_match('/^Bearer\s+(\S+)$/i', trim($_SERVER['HTTP_AUTHORIZATION'] ?? ''), $m) ? $m[1] : '';
}

function current_user(): ?array {
    $token = bearer_token();
    if ($token === '') return null;
    $stmt = db()->prepare('SELECT u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token=:t AND s.expires_at > :now AND u.is_active=1');
    $stmt->execute([':t'=>hash('sha256', $token), ':now'=>now_iso()]);
    return $stmt->fetch() ?: null;
}

function require_user(): array { return current_user() ?? fail(401, 'unauthorized'); }

function require_super_admin(): array {
    $user = require_user();
    if ($user['role'] !== 'super_admin') fail(403, 'forbidden');
    return $user;
}

function user_can_access_client(array $user, int $clientId): bool {
    if (($user['role'] ?? '') === 'super_admin') return true;
    return in_array($clientId, client_ids_for_user((int)$user['id']), true);
}

function require_client_access(array $user, int $clientId): void {
    if (!user_can_access_client($user, $clientId)) fail(403, 'forbidden');
}

/** Hinter einem Reverse Proxy zählt nur mit TRUST_PROXY=1 die weitergereichte Adresse. */
function client_ip(): string {
    if (env_string('TRUST_PROXY') === '1') {
        $forwarded = array_filter(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')));
        if ($forwarded) return (string)end($forwarded);
    }
    return $_SERVER['REMOTE_ADDR'] ?? 'unbekannt';
}

/** Zähler für Fehlversuche mit ihren Grenzwerten. */
function login_buckets(string $login): array {
    $ip = client_ip();
    return [
        hash('sha256', 'account|' . $ip . '|' . strtolower($login)) => LOGIN_MAX_PER_ACCOUNT,
        hash('sha256', 'ip|' . $ip) => LOGIN_MAX_PER_IP,
    ];
}

function login_or_fail(string $login, string $password, string $message = 'E-Mail oder Passwort ist falsch.', int $status = 401): array {
    $buckets = login_buckets($login);
    $since = time() - LOGIN_WINDOW_SECONDS;
    $count = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE bucket=:b AND attempted_at > :since');
    foreach ($buckets as $bucket => $max) {
        $count->execute([':b'=>$bucket, ':since'=>$since]);
        if ((int)$count->fetchColumn() >= $max) {
            header('Retry-After: ' . LOGIN_WINDOW_SECONDS);
            fail(429, 'too_many_attempts', 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.');
        }
    }

    $stmt = db()->prepare('SELECT * FROM users WHERE (email=:l OR username=:l) AND is_active=1');
    $stmt->execute([':l'=>$login]);
    $user = $stmt->fetch() ?: null;
    // Auch ohne Treffer rechnen, damit die Antwortzeit nicht verrät, ob es die E-Mail gibt.
    $hash = $user['password_hash'] ?? '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    if (!password_verify($password, $hash) || !$user) {
        foreach (array_keys($buckets) as $bucket) {
            db()->prepare('INSERT INTO login_attempts (bucket, attempted_at) VALUES (:b,:now)')->execute([':b'=>$bucket, ':now'=>time()]);
        }
        fail($status, 'invalid_credentials', $message);
    }

    db()->prepare('DELETE FROM login_attempts WHERE bucket=:b OR attempted_at <= :since')->execute([':b'=>array_key_first($buckets), ':since'=>$since]);
    return $user;
}

function create_session(int $userId): string {
    db()->prepare('DELETE FROM sessions WHERE expires_at <= :now')->execute([':now'=>now_iso()]);
    $token = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO sessions (token,user_id,expires_at,created_at) VALUES (:t,:u,:e,:n)')
        ->execute([':t'=>hash('sha256', $token), ':u'=>$userId, ':e'=>(new DateTimeImmutable('+14 days'))->format(DateTimeInterface::ATOM), ':n'=>now_iso()]);
    return $token;
}

function logout_current(): void {
    db()->prepare('DELETE FROM sessions WHERE token=:t')->execute([':t'=>hash('sha256', bearer_token())]);
}

/** Beendet alle Sitzungen eines Benutzers außer der gerade verwendeten. */
function revoke_other_sessions(int $userId): void {
    db()->prepare('DELETE FROM sessions WHERE user_id=:u AND token<>:t')->execute([':u'=>$userId, ':t'=>hash('sha256', bearer_token())]);
}

function find_user_by_id(int $id): ?array {
    $stmt = db()->prepare('SELECT id,email,username,role,is_active,created_at,updated_at FROM users WHERE id=:id');
    $stmt->execute([':id'=>$id]);
    return $stmt->fetch() ?: null;
}

function client_ids_for_user(int $userId): array {
    $stmt = db()->prepare('SELECT client_id FROM user_clients WHERE user_id=:id ORDER BY client_id');
    $stmt->execute([':id'=>$userId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function clients_for_user(int $userId): array {
    $stmt = db()->prepare('SELECT c.* FROM clients c JOIN user_clients uc ON uc.client_id=c.id WHERE uc.user_id=:id ORDER BY c.name');
    $stmt->execute([':id'=>$userId]);
    return $stmt->fetchAll();
}

/** Alle Clients, die ein Benutzer sehen darf. */
function visible_clients(array $user): array {
    if ($user['role'] === 'super_admin') return db()->query('SELECT * FROM clients ORDER BY name')->fetchAll();
    return clients_for_user((int)$user['id']);
}

function user_payload(array $user): array {
    return [
        'id'=>(int)$user['id'], 'email'=>$user['email'], 'username'=>$user['username'], 'role'=>$user['role'],
        'clients'=>$user['role'] === 'super_admin' ? [] : array_map('public_client_array', clients_for_user((int)$user['id'])),
    ];
}

function user_details(array $user): array {
    $id = (int)$user['id'];
    return $user + ['client_ids'=>client_ids_for_user($id), 'clients'=>array_map('public_client_array', clients_for_user($id))];
}

function replace_user_clients(int $userId, array $clientIds): array {
    $clientIds = array_unique(array_filter(array_map('intval', $clientIds), fn($id) => $id > 0));
    foreach ($clientIds as $id) {
        if (!find_client_by_id($id)) fail(404, 'client_not_found', "Client $id existiert nicht.");
    }
    in_write_transaction(db(), function () use ($userId, $clientIds) {
        db()->prepare('DELETE FROM user_clients WHERE user_id=:u')->execute([':u'=>$userId]);
        $insert = db()->prepare('INSERT INTO user_clients (user_id,client_id) VALUES (:u,:c)');
        foreach ($clientIds as $id) $insert->execute([':u'=>$userId, ':c'=>$id]);
    });
    return client_ids_for_user($userId);
}

function remove_user_client(int $userId, int $clientId): array {
    db()->prepare('DELETE FROM user_clients WHERE user_id=:u AND client_id=:c')->execute([':u'=>$userId, ':c'=>$clientId]);
    return client_ids_for_user($userId);
}

function valid_email_or_fail(mixed $email): string {
    $email = trim((string)$email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail(422, 'validation_error', 'Gültige E-Mail erforderlich.');
    return $email;
}

function password_hash_or_fail(mixed $password): string {
    if (strlen((string)$password) < 8) fail(422, 'validation_error', 'Passwort mindestens 8 Zeichen.');
    return password_hash((string)$password, PASSWORD_DEFAULT);
}

function role_from_input(mixed $role): string { return $role === 'super_admin' ? 'super_admin' : 'client_admin'; }

function create_user(array $input): int {
    $email = valid_email_or_fail($input['email'] ?? '');
    $params = [':email'=>$email, ':hash'=>password_hash_or_fail($input['password'] ?? ''), ':role'=>role_from_input($input['role'] ?? ''), ':now'=>now_iso()];
    unique_or_fail(fn() => db()->prepare('INSERT INTO users (email,username,password_hash,role,is_active,created_at,updated_at) VALUES (:email,:email,:hash,:role,1,:now,:now)')->execute($params), 'E-Mail existiert bereits.');
    return (int)db()->lastInsertId();
}

function update_user(array $user, array $input): void {
    $id = (int)$user['id'];
    $email = isset($input['email']) ? valid_email_or_fail($input['email']) : $user['email'];
    $role = isset($input['role']) ? role_from_input($input['role']) : $user['role'];
    $active = array_key_exists('is_active', $input) ? (int)!empty($input['is_active']) : (int)$user['is_active'];
    $hash = !empty($input['password']) ? password_hash_or_fail($input['password']) : null;
    if ($role !== 'super_admin' || !$active) keep_one_super_admin_or_fail($user);

    unique_or_fail(fn() => db()->prepare('UPDATE users SET email=:email, username=:email, role=:role, is_active=:active, password_hash=COALESCE(:hash, password_hash), updated_at=:now WHERE id=:id')
        ->execute([':email'=>$email, ':role'=>$role, ':active'=>$active, ':hash'=>$hash, ':now'=>now_iso(), ':id'=>$id]), 'E-Mail existiert bereits.');
    if ($hash !== null || !$active) revoke_other_sessions($id);
}

/** Eigenes Passwort ändern. Das bisherige zählt wie eine Anmeldung, samt Limit für Fehlversuche. */
function change_own_password(array $user, array $input): void {
    login_or_fail((string)$user['email'], (string)($input['current_password'] ?? ''), 'Das bisherige Passwort ist falsch.', 403);
    db()->prepare('UPDATE users SET password_hash=:hash, updated_at=:now WHERE id=:id')
        ->execute([':hash'=>password_hash_or_fail($input['new_password'] ?? ''), ':now'=>now_iso(), ':id'=>(int)$user['id']]);
    revoke_other_sessions((int)$user['id']);
}

function delete_user(array $user): void {
    keep_one_super_admin_or_fail($user);
    db()->prepare('DELETE FROM users WHERE id=:id')->execute([':id'=>(int)$user['id']]);
}

function keep_one_super_admin_or_fail(array $user): void {
    if ($user['role'] !== 'super_admin' || !(int)$user['is_active']) return;
    $stmt = db()->prepare("SELECT COUNT(*) FROM users WHERE role='super_admin' AND is_active=1 AND id<>:id");
    $stmt->execute([':id'=>(int)$user['id']]);
    if ((int)$stmt->fetchColumn() === 0) fail(422, 'last_super_admin', 'Der letzte aktive Super-Admin kann nicht entfernt oder herabgestuft werden.');
}
