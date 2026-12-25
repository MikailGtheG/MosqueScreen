<?php

declare(strict_types=1);
require_once __DIR__ . '/config.php';

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dir = dirname(db_path());
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $pdo = new PDO('sqlite:' . db_path());
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA foreign_keys = ON');
    // Atomar, damit mehrere PHP-Prozesse beim ersten Start nicht gleichzeitig migrieren.
    $pdo->exec('BEGIN IMMEDIATE');
    try { init_schema($pdo); $pdo->exec('COMMIT'); }
    catch (Throwable $e) { $pdo->exec('ROLLBACK'); $pdo = null; throw $e; }
    return $pdo;
}

function column_exists(PDO $db, string $table, string $column): bool {
    $rows = $db->query("PRAGMA table_info($table)")->fetchAll();
    foreach ($rows as $r) if (($r['name'] ?? '') === $column) return true;
    return false;
}

function table_exists(PDO $db, string $table): bool {
    $stmt = $db->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=:name");
    $stmt->execute([':name' => $table]);
    return (bool)$stmt->fetchColumn();
}

function init_schema(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)');

    $db->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT UNIQUE,
        username TEXT UNIQUE,
        password_hash TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT \'client_admin\',
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )');
    foreach ([
        'email TEXT', 'role TEXT NOT NULL DEFAULT \'client_admin\'', 'is_active INTEGER NOT NULL DEFAULT 1',
        'created_at TEXT', 'updated_at TEXT'
    ] as $def) {
        [$col] = explode(' ', $def, 2);
        if (!column_exists($db, 'users', $col)) $db->exec("ALTER TABLE users ADD COLUMN $def");
    }

    $db->exec('CREATE TABLE IF NOT EXISTS clients (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        slug TEXT UNIQUE NOT NULL,
        location_id INTEGER NOT NULL,
        weather_city TEXT NOT NULL,
        weather_api_key TEXT NULL,
        ticker_text TEXT NOT NULL DEFAULT \'\',
        is_active INTEGER NOT NULL DEFAULT 1,
        content_version INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )');

    foreach ([
        "announcement_text TEXT NOT NULL DEFAULT ''",
        'announcement_active INTEGER NOT NULL DEFAULT 0',
        "display_title_top TEXT NOT NULL DEFAULT ''",
        "display_title_bottom TEXT NOT NULL DEFAULT ''"
    ] as $def) {
        [$col] = explode(' ', $def, 2);
        if (!column_exists($db, 'clients', $col)) $db->exec("ALTER TABLE clients ADD COLUMN $def");
    }

    $db->exec('CREATE TABLE IF NOT EXISTS user_clients (
        user_id INTEGER NOT NULL,
        client_id INTEGER NOT NULL,
        PRIMARY KEY (user_id, client_id),
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE CASCADE
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS announcements (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id INTEGER NULL,
        title TEXT NOT NULL DEFAULT \'\',
        body TEXT NOT NULL,
        is_active INTEGER NOT NULL DEFAULT 1,
        starts_at TEXT NULL,
        ends_at TEXT NULL,
        sort_order INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE CASCADE
    )');
    if (!column_exists($db, 'announcements', 'client_id')) $db->exec('ALTER TABLE announcements ADD COLUMN client_id INTEGER NULL');

    migrate_simple_announcements($db);

    $db->exec('CREATE TABLE IF NOT EXISTS cache (
        cache_key TEXT PRIMARY KEY,
        value TEXT NOT NULL,
        expires_at TEXT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS sessions (
        token TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL,
        expires_at TEXT NOT NULL,
        created_at TEXT NOT NULL,
        FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )');

    $db->exec('CREATE TABLE IF NOT EXISTS client_themes (
        client_id INTEGER PRIMARY KEY,
        theme_json TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        FOREIGN KEY(client_id) REFERENCES clients(id) ON DELETE CASCADE
    )');

    seed_initial_data($db);
}

function seed_initial_data(PDO $db): void {
    $now = now_iso();
    $client = $db->query('SELECT * FROM clients ORDER BY id LIMIT 1')->fetch();
    if (!$client) {
        $ticker = setting_get_direct($db, 'ticker_text') ?: APP_NAME;
        $stmt = $db->prepare('INSERT INTO clients (name, slug, location_id, weather_city, weather_api_key, ticker_text, announcement_text, announcement_active, display_title_top, display_title_bottom, is_active, content_version, created_at, updated_at) VALUES (:name,:slug,:loc,:city,NULL,:ticker,:ann,0,:title_top,:title_bottom,1,1,:now,:now)');
        $stmt->execute([':name' => APP_NAME, ':slug' => DEFAULT_CLIENT_SLUG, ':loc' => default_location_id(), ':city' => default_weather_city(), ':ticker' => $ticker, ':ann' => '', ':title_top' => APP_NAME, ':title_bottom' => '', ':now' => $now]);
        $clientId = (int)$db->lastInsertId();
        if (table_exists($db, 'announcements') && column_exists($db, 'announcements', 'client_id')) {
            $db->prepare('UPDATE announcements SET client_id=:cid WHERE client_id IS NULL')->execute([':cid' => $clientId]);
        }
        $oldAnnouncement = setting_get_direct($db, 'announcements_text');
        if ($oldAnnouncement) {
            $db->prepare('UPDATE clients SET announcement_text=:body, announcement_active=1 WHERE id=:cid')->execute([':body'=>$oldAnnouncement, ':cid'=>$clientId]);
            $stmt = $db->prepare('INSERT INTO announcements (client_id,title,body,is_active,sort_order,created_at,updated_at) VALUES (:cid,:title,:body,1,0,:now,:now)');
            $stmt->execute([':cid'=>$clientId, ':title'=>'Duyuru', ':body'=>$oldAnnouncement, ':now'=>$now]);
        }
    }

    $db->exec("UPDATE users SET email=username WHERE (email IS NULL OR email='') AND username IS NOT NULL");
    $db->exec("UPDATE users SET role='client_admin' WHERE role='admin'");
    $db->exec("UPDATE users SET role='super_admin' WHERE id = (SELECT id FROM users ORDER BY id LIMIT 1) AND (role IS NULL OR role='')");

    // Erst-Admin nur anlegen, solange es keinen Super-Admin gibt, und nie mit Standardpasswort.
    if ($db->query("SELECT 1 FROM users WHERE role='super_admin' LIMIT 1")->fetchColumn()) return;
    $email = admin_email();
    if ($email === '' || strlen(admin_password()) < 8) {
        error_log('Kein Super-Admin vorhanden: ADMIN_EMAIL und ADMIN_PASSWORD (min. 8 Zeichen) setzen.');
        return;
    }
    $stmt = $db->prepare('SELECT id FROM users WHERE email=:email OR username=:email');
    $stmt->execute([':email' => $email]);
    if (!$stmt->fetchColumn()) {
        $stmt = $db->prepare('INSERT INTO users (email, username, password_hash, role, is_active, created_at, updated_at) VALUES (:email,:username,:hash,\'super_admin\',1,:now,:now)');
        $stmt->execute([':email'=>$email, ':username'=>$email, ':hash'=>password_hash(admin_password(), PASSWORD_DEFAULT), ':now'=>$now]);
    }
}

function setting_get_direct(PDO $db, string $key): ?string {
    if (!table_exists($db, 'settings')) return null;
    $stmt = $db->prepare('SELECT value FROM settings WHERE key = :key');
    $stmt->execute([':key' => $key]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string)$value;
}

function setting_get(string $key): ?string { return setting_get_direct(db(), $key); }
function setting_set(string $key, string $value): void {
    $stmt = db()->prepare('INSERT INTO settings (key, value) VALUES (:key, :value) ON CONFLICT(key) DO UPDATE SET value=excluded.value');
    $stmt->execute([':key'=>$key, ':value'=>$value]);
}

function now_iso(): string { return (new DateTimeImmutable())->format(DateTimeInterface::ATOM); }
function today(): string { return (new DateTimeImmutable('today'))->format('Y-m-d'); }
function json_response($data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}
function request_json(): array {
    $raw = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}
function route_segments(string $path): array { return array_values(array_filter(explode('/', trim($path, '/')), fn($v) => $v !== '')); }
function slugify(string $s): string {
    $s = function_exists('mb_strtolower') ? mb_strtolower(trim($s), 'UTF-8') : strtolower(trim($s));
    $s = preg_replace('/[^a-z0-9äöüß]+/iu', '-', $s);
    $map = ['ä'=>'ae','ö'=>'oe','ü'=>'ue','ß'=>'ss'];
    $s = strtr($s, $map);
    $s = preg_replace('/[^a-z0-9-]/', '', $s);
    $s = trim((string)$s, '-');
    return $s ?: 'client-' . time();
}
function is_web_request(): bool { return PHP_SAPI !== 'cli'; }
function http_json(string $url): ?array {
    // Web-Anfragen dürfen nie lange auf Fremd-APIs warten, der Cronjob schon.
    $timeout = is_web_request() ? 4 : 20;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>$timeout, CURLOPT_CONNECTTIMEOUT=>min($timeout, 5), CURLOPT_FOLLOWLOCATION=>true, CURLOPT_HTTPHEADER=>['Accept: application/json']]);
        $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        if ($raw === false || $code >= 400) return null;
    } else {
        $ctx = stream_context_create(['http'=>['timeout'=>$timeout, 'header'=>'Accept: application/json']]);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) return null;
    }
    $data = json_decode((string)$raw, true);
    return is_array($data) ? $data : null;
}

function cache_get(string $key): ?array {
    $stmt = db()->prepare('SELECT value, expires_at FROM cache WHERE cache_key=:key');
    $stmt->execute([':key'=>$key]);
    $row = $stmt->fetch();
    if (!$row) return null;
    if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) return null;
    $data = json_decode($row['value'], true);
    return is_array($data) ? $data : null;
}
function cache_get_stale(string $key): ?array {
    $stmt = db()->prepare('SELECT value FROM cache WHERE cache_key=:key');
    $stmt->execute([':key'=>$key]);
    $value = $stmt->fetchColumn();
    if ($value === false) return null;
    $data = json_decode((string)$value, true);
    return is_array($data) ? $data : null;
}
function cache_set(string $key, $value, ?string $expiresAt): void {
    $now = now_iso();
    $stmt = db()->prepare('INSERT INTO cache (cache_key,value,expires_at,created_at,updated_at) VALUES (:k,:v,:e,:n,:n) ON CONFLICT(cache_key) DO UPDATE SET value=excluded.value, expires_at=excluded.expires_at, updated_at=excluded.updated_at');
    $stmt->execute([':k'=>$key, ':v'=>json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':e'=>$expiresAt, ':n'=>$now]);
}

/**
 * Liefert Daten einer Fremd-API aus dem Cache und erneuert sie bei Bedarf.
 * $fetch gibt [Daten, Ablaufzeit] oder null bei einem Fehler zurück.
 *
 * Normalerweise erneuert scripts/refresh_cache.php den Cache. Web-Anfragen fragen nur selbst nach,
 * wenn Daten fehlen oder seit über 15 Minuten abgelaufen sind, und nach einem Fehler erst wieder nach 2 Minuten.
 */
function cached_source(string $key, callable $fetch): ?array {
    $stmt = db()->prepare('SELECT value, expires_at FROM cache WHERE cache_key=:key');
    $stmt->execute([':key'=>$key]);
    $row = $stmt->fetch();
    $stale = $row ? json_decode((string)$row['value'], true) : null;
    if (!is_array($stale)) $stale = null;
    if ($stale !== null) {
        $expires = empty($row['expires_at']) ? PHP_INT_MAX : (int)strtotime($row['expires_at']);
        if (is_web_request() && $expires !== PHP_INT_MAX) $expires += 900;
        if ($expires >= time()) return $stale;
    }
    if (is_web_request() && cache_get('fail:' . $key)) return $stale;
    $result = $fetch();
    if ($result === null) {
        cache_set('fail:' . $key, ['failed_at'=>now_iso()], (new DateTimeImmutable('+2 minutes'))->format(DateTimeInterface::ATOM));
        return $stale;
    }
    cache_set($key, $result[0], $result[1]);
    db()->prepare('DELETE FROM cache WHERE cache_key=:key')->execute([':key'=>'fail:' . $key]);
    return $result[0];
}

function public_client_array(array $c): array {
    return [
        'id'=>(int)$c['id'], 'name'=>$c['name'], 'slug'=>$c['slug'], 'location_id'=>(int)$c['location_id'],
        'weather_city'=>$c['weather_city'], 'has_weather_api_key'=>!empty($c['weather_api_key']), 'ticker_text'=>$c['ticker_text'],
        'display_title_top'=>$c['display_title_top'] ?? '', 'display_title_bottom'=>$c['display_title_bottom'] ?? '',
        'announcement_text'=>$c['announcement_text'] ?? '', 'announcement_active'=>(int)($c['announcement_active'] ?? 0),
        'is_active'=>(int)$c['is_active'], 'content_version'=>(int)$c['content_version'], 'created_at'=>$c['created_at'], 'updated_at'=>$c['updated_at']
    ];
}
function find_client_by_slug(string $slug): ?array {
    $stmt = db()->prepare('SELECT * FROM clients WHERE slug=:slug'); $stmt->execute([':slug'=>$slug]); $r = $stmt->fetch(); return $r ?: null;
}
function find_client_by_id(int $id): ?array {
    $stmt = db()->prepare('SELECT * FROM clients WHERE id=:id'); $stmt->execute([':id'=>$id]); $r = $stmt->fetch(); return $r ?: null;
}
function bump_client_version(int $clientId): void {
    db()->prepare('UPDATE clients SET content_version=content_version+1, updated_at=:now WHERE id=:id')->execute([':now'=>now_iso(), ':id'=>$clientId]);
}


function find_user_by_id(int $id): ?array {
    $stmt = db()->prepare('SELECT id,email,username,role,is_active,created_at,updated_at FROM users WHERE id=:id');
    $stmt->execute([':id'=>$id]);
    $row = $stmt->fetch();
    return $row ?: null;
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
function normalize_client_ids(array $raw): array {
    $ids = [];
    foreach ($raw as $id) {
        $id = (int)$id;
        if ($id > 0) $ids[$id] = $id;
    }
    return array_values($ids);
}
function replace_user_clients(int $userId, array $clientIds): array {
    if (!find_user_by_id($userId)) json_response(['error'=>'user_not_found'], 404);
    $clientIds = normalize_client_ids($clientIds);
    foreach ($clientIds as $cid) {
        if (!find_client_by_id($cid)) json_response(['error'=>'client_not_found', 'message'=>'Client '.$cid.' existiert nicht.'], 404);
    }
    $db = db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM user_clients WHERE user_id=:id')->execute([':id'=>$userId]);
        $stmt = $db->prepare('INSERT OR IGNORE INTO user_clients (user_id,client_id) VALUES (:u,:c)');
        foreach ($clientIds as $cid) $stmt->execute([':u'=>$userId, ':c'=>$cid]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return client_ids_for_user($userId);
}
function add_user_client(int $userId, int $clientId): array {
    if (!find_user_by_id($userId)) json_response(['error'=>'user_not_found'], 404);
    if (!find_client_by_id($clientId)) json_response(['error'=>'client_not_found'], 404);
    db()->prepare('INSERT OR IGNORE INTO user_clients (user_id,client_id) VALUES (:u,:c)')->execute([':u'=>$userId, ':c'=>$clientId]);
    return client_ids_for_user($userId);
}
function remove_user_client(int $userId, int $clientId): array {
    if (!find_user_by_id($userId)) json_response(['error'=>'user_not_found'], 404);
    db()->prepare('DELETE FROM user_clients WHERE user_id=:u AND client_id=:c')->execute([':u'=>$userId, ':c'=>$clientId]);
    return client_ids_for_user($userId);
}

function current_user(): ?array {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $token = preg_match('/Bearer\s+(.+)/', $header, $m) ? trim($m[1]) : '';
    if ($token === '') return null;
    $stmt = db()->prepare('SELECT u.* FROM sessions s JOIN users u ON u.id=s.user_id WHERE s.token=:t AND s.expires_at > :now AND u.is_active=1');
    $stmt->execute([':t'=>$token, ':now'=>now_iso()]);
    $u = $stmt->fetch();
    return $u ?: null;
}
function require_user(): array { $u = current_user(); if (!$u) json_response(['error'=>'unauthorized'], 401); return $u; }
function require_super_admin(): array { $u = require_user(); if (($u['role'] ?? '') !== 'super_admin') json_response(['error'=>'forbidden'], 403); return $u; }
function user_can_access_client(array $u, int $clientId): bool {
    if (($u['role'] ?? '') === 'super_admin') return true;
    $stmt = db()->prepare('SELECT 1 FROM user_clients WHERE user_id=:u AND client_id=:c');
    $stmt->execute([':u'=>(int)$u['id'], ':c'=>$clientId]);
    return (bool)$stmt->fetchColumn();
}
function require_client_access(array $u, int $clientId): void { if (!user_can_access_client($u, $clientId)) json_response(['error'=>'forbidden'], 403); }
function user_payload(array $u): array {
    $clients = [];
    if (($u['role'] ?? '') !== 'super_admin') {
        $stmt = db()->prepare('SELECT c.* FROM clients c JOIN user_clients uc ON uc.client_id=c.id WHERE uc.user_id=:id ORDER BY c.name');
        $stmt->execute([':id'=>(int)$u['id']]);
        $clients = array_map('public_client_array', $stmt->fetchAll());
    }
    return ['id'=>(int)$u['id'], 'email'=>$u['email'] ?: $u['username'], 'username'=>$u['username'], 'role'=>(($u['role'] ?? '') === 'admin' ? 'client_admin' : $u['role']), 'clients'=>$clients];
}

function authenticate(string $login, string $password): ?array {
    $stmt = db()->prepare('SELECT * FROM users WHERE (email=:l OR username=:l) AND is_active=1');
    $stmt->execute([':l'=>$login]);
    $u = $stmt->fetch();
    return ($u && password_verify($password, $u['password_hash'])) ? $u : null;
}
function create_session(int $userId): string {
    $token = bin2hex(random_bytes(32));
    $expires = (new DateTimeImmutable('+14 days'))->format(DateTimeInterface::ATOM);
    db()->prepare('INSERT INTO sessions (token,user_id,expires_at,created_at) VALUES (:t,:u,:e,:n)')->execute([':t'=>$token, ':u'=>$userId, ':e'=>$expires, ':n'=>now_iso()]);
    return $token;
}
function logout_current(): void {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/Bearer\s+(.+)/', $header, $m)) db()->prepare('DELETE FROM sessions WHERE token=:t')->execute([':t'=>trim($m[1])]);
}

function validate_client_payload(array $b, ?array $old = null): array {
    $name = trim((string)($b['name'] ?? ($old['name'] ?? '')));
    $slug = trim((string)($b['slug'] ?? ($old['slug'] ?? '')));
    $slug = slugify($slug ?: $name);
    $locationId = (int)($b['location_id'] ?? ($old['location_id'] ?? default_location_id()));
    $weatherCity = trim((string)($b['weather_city'] ?? ($old['weather_city'] ?? default_weather_city())));
    $ticker = (string)($b['ticker_text'] ?? ($old['ticker_text'] ?? APP_NAME));
    $announcementText = (string)($b['announcement_text'] ?? ($old['announcement_text'] ?? ''));
    $displayTitleTop = trim((string)($b['display_title_top'] ?? ($old['display_title_top'] ?? $name)));
    $displayTitleBottom = trim((string)($b['display_title_bottom'] ?? ($old['display_title_bottom'] ?? '')));
    $announcementActive = array_key_exists('announcement_active', $b) ? (!empty($b['announcement_active']) ? 1 : 0) : (int)($old['announcement_active'] ?? 0);
    $weatherKey = array_key_exists('weather_api_key', $b) ? trim((string)$b['weather_api_key']) : ($old['weather_api_key'] ?? null);
    $active = array_key_exists('is_active', $b) ? (!empty($b['is_active']) ? 1 : 0) : (int)($old['is_active'] ?? 1);
    if ($name === '') json_response(['error'=>'validation_error', 'message'=>'name is required'], 422);
    if ($locationId <= 0) json_response(['error'=>'validation_error', 'message'=>'location_id must be positive'], 422);
    if ($weatherCity === '') json_response(['error'=>'validation_error', 'message'=>'weather_city is required'], 422);
    return compact('name','slug','locationId','weatherCity','ticker','announcementText','announcementActive','displayTitleTop','displayTitleBottom','weatherKey','active');
}

function prayer_batch_for_client(array $client): array {
    $loc = (int)$client['location_id'];
    return cached_source('prayer_batch:' . $loc, function () use ($loc): ?array {
        $data = http_json(rtrim(PRAYERTIMES_API_URL, '/') . '/' . urlencode((string)$loc));
        $rows = [];
        foreach ($data ?? [] as $item) {
            if (!is_array($item)) continue;
            $dt = DateTimeImmutable::createFromFormat('d.m.Y', (string)($item['MiladiTarihKisa'] ?? ''));
            if (!$dt) continue;
            $rows[$dt->format('Y-m-d')] = ['date'=>$dt->format('Y-m-d'), 'fajr'=>$item['Imsak']??'', 'sun'=>$item['Gunes']??'', 'dhuhr'=>$item['Ogle']??'', 'asr'=>$item['Ikindi']??'', 'maghrib'=>$item['Aksam']??'', 'isha'=>$item['Yatsi']??''];
        }
        if (count($rows) < 5) return null;
        return [$rows, (new DateTimeImmutable('+6 hours'))->format(DateTimeInterface::ATOM)];
    }) ?? [];
}
/** Alle Tage ab heute mit Unix-Zeitstempeln, damit das Display ohne Server weiterrechnen kann. */
function prayer_schedule_for_client(array $client): array {
    $out = [];
    foreach (prayer_batch_for_client($client) as $date => $row) {
        if ($date < today()) continue;
        $at = [];
        foreach (['fajr','sun','dhuhr','asr','maghrib','isha'] as $key) {
            $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' ' . ($row[$key] ?? ''));
            if ($dt) $at[$key] = $dt->getTimestamp();
        }
        $hijri = cache_get_stale('hijri:' . $date);
        $out[] = $row + ['at'=>$at, 'hijri_tr'=>(string)($hijri['display'] ?? '')];
    }
    usort($out, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $out;
}
function prayer_for_date_client(array $client, string $date): ?array { $batch = prayer_batch_for_client($client); return $batch[$date] ?? null; }

function get_hijri(?string $date = null): string {
    $day = new DateTimeImmutable($date ?? 'today');
    $data = cached_source('hijri:' . $day->format('Y-m-d'), function () use ($day): ?array {
        $months = [1=>'Muharrem',2=>'Safer',3=>'Rebiülevvel',4=>'Rebiülahir',5=>'Cemaziyelevvel',6=>'Cemaziyelahir',7=>'Recep',8=>'Şaban',9=>'Ramazan',10=>'Şevval',11=>'Zilkade',12=>'Zilhicce'];
        $h = http_json(HIJRI_API_URL . '?date=' . urlencode($day->format('d-m-Y')))['data']['hijri'] ?? null;
        if (!is_array($h)) return null;
        $d = (int)($h['day'] ?? 0); $month = (int)($h['month']['number'] ?? 0); $year = (string)($h['year'] ?? '');
        if ($month === 9) { $d--; if ($d <= 0) { $d = 30; $month = 8; } }
        return [['display'=>sprintf('%d %s %s Hicrî', $d, $months[$month] ?? '', $year)], $day->modify('+1 day')->format(DateTimeInterface::ATOM)];
    });
    return (string)($data['display'] ?? '');
}

if (!function_exists('mb_strtolower')) {
    function mb_strtolower(string $string, ?string $encoding = null): string {
        return strtolower($string);
    }
}

/**
 * Vollständige Übersetzung der OpenWeather "description" Strings (EN) nach TR/DE.
 * Deckt die in der OpenWeather-Doku gelisteten description-Strings ab.
 */


function theme_allowed_keys(): array {
    return [
        '--color-bg-deep','--color-bg-soft','--theme-bg-glow-start','--theme-bg-glow-end',
        '--color-bg-panel','--color-border-main','--color-border-glow','--color-text-main','--color-text-muted',
        '--color-accent-gold','--color-accent-gold-soft','--color-accent-emerald','--color-accent-emerald-dark',
        '--color-accent-sky','--color-accent-indigo','--color-accent-orange','--accent-turquoise',
        '--prayer-card-start','--prayer-card-end','--ticker-bg-start','--ticker-bg-mid','--ticker-bg-end','--weather-desc-color'
    ];
}

function sanitize_theme_payload(array $input): array {
    $theme = $input['theme'] ?? $input;
    if (!is_array($theme)) return [];
    $allowed = array_flip(theme_allowed_keys());
    $clean = [];
    foreach ($theme as $key => $value) {
        $k = trim((string)$key);
        $v = trim((string)$value);
        if (!isset($allowed[$k])) continue;
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $v)) continue;
        $clean[$k] = strtoupper($v);
    }
    return $clean;
}

function theme_for_client_id(int $clientId): array {
    $stmt = db()->prepare('SELECT theme_json, updated_at FROM client_themes WHERE client_id=:id');
    $stmt->execute([':id'=>$clientId]);
    $row = $stmt->fetch();
    if (!$row) return ['theme'=>new stdClass(), 'updated_at'=>null, 'version'=>null];
    $data = json_decode((string)$row['theme_json'], true);
    $clean = sanitize_theme_payload(is_array($data) ? $data : []);
    return ['theme'=>$clean ?: new stdClass(), 'updated_at'=>$row['updated_at'], 'version'=>sha1(json_encode($clean, JSON_UNESCAPED_SLASHES))];
}

function save_theme_for_client_id(int $clientId, array $theme): array {
    $clean = sanitize_theme_payload($theme);
    $now = now_iso();
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    db()->prepare('INSERT INTO client_themes (client_id, theme_json, updated_at) VALUES (:id,:json,:now) ON CONFLICT(client_id) DO UPDATE SET theme_json=excluded.theme_json, updated_at=excluded.updated_at')
        ->execute([':id'=>$clientId, ':json'=>$json, ':now'=>$now]);
    bump_client_version($clientId);
    return theme_for_client_id($clientId);
}

function delete_theme_for_client_id(int $clientId): void {
    db()->prepare('DELETE FROM client_themes WHERE client_id=:id')->execute([':id'=>$clientId]);
    bump_client_version($clientId);
}

function weather_desc_translate(string $descEn, string $lang): string {
    $key = mb_strtolower(trim($descEn), 'UTF-8');

    $map = [
        // --- Group 2xx: Thunderstorm ---
        'thunderstorm with light rain'    => ['tr' => 'Hafif yağmurlu gök gürültülü fırtına', 'de' => 'Gewitter mit leichtem Regen'],
        'thunderstorm with rain'          => ['tr' => 'Yağmurlu gök gürültülü fırtına',        'de' => 'Gewitter mit Regen'],
        'thunderstorm with heavy rain'    => ['tr' => 'Şiddetli yağmurlu gök gürültülü fırtına','de' => 'Gewitter mit starkem Regen'],
        'light thunderstorm'              => ['tr' => 'Hafif gök gürültülü fırtına',           'de' => 'Leichtes Gewitter'],
        'thunderstorm'                    => ['tr' => 'Gök gürültülü fırtına',                 'de' => 'Gewitter'],
        'heavy thunderstorm'              => ['tr' => 'Şiddetli gök gürültülü fırtına',        'de' => 'Starkes Gewitter'],
        'ragged thunderstorm'             => ['tr' => 'Düzensiz gök gürültülü fırtına',        'de' => 'Unregelmäßiges Gewitter'],
        'thunderstorm with light drizzle' => ['tr' => 'Hafif çiselemeli gök gürültülü fırtına','de' => 'Gewitter mit leichtem Niesel'],
        'thunderstorm with drizzle'       => ['tr' => 'Çiselemeli gök gürültülü fırtına',      'de' => 'Gewitter mit Niesel'],
        'thunderstorm with heavy drizzle' => ['tr' => 'Yoğun çiselemeli gök gürültülü fırtına','de' => 'Gewitter mit starkem Niesel'],

        // --- Group 3xx: Drizzle ---
        'light intensity drizzle'         => ['tr' => 'Hafif çiseleme',                        'de' => 'Leichter Nieselregen'],
        'drizzle'                         => ['tr' => 'Çiseleme',                               'de' => 'Nieselregen'],
        'heavy intensity drizzle'         => ['tr' => 'Yoğun çiseleme',                         'de' => 'Starker Nieselregen'],
        'light intensity drizzle rain'    => ['tr' => 'Hafif çiseli yağmur',                    'de' => 'Leichter Nieselregen mit Regen'],
        'drizzle rain'                    => ['tr' => 'Çiseli yağmur',                          'de' => 'Nieselregen mit Regen'],
        'heavy intensity drizzle rain'    => ['tr' => 'Yoğun çiseli yağmur',                    'de' => 'Starker Nieselregen mit Regen'],
        'shower rain and drizzle'         => ['tr' => 'Sağanak yağmur ve çiseleme',             'de' => 'Regenschauer und Nieselregen'],
        'heavy shower rain and drizzle'   => ['tr' => 'Şiddetli sağanak ve çiseleme',           'de' => 'Starke Schauer und Nieselregen'],
        'shower drizzle'                  => ['tr' => 'Çiseli sağanak',                         'de' => 'Nieselschauer'],

        // --- Group 5xx: Rain ---
        'light rain'                      => ['tr' => 'Hafif yağmur',                           'de' => 'Leichter Regen'],
        'moderate rain'                   => ['tr' => 'Orta şiddette yağmur',                   'de' => 'Mäßiger Regen'],
        'heavy intensity rain'            => ['tr' => 'Şiddetli yağmur',                         'de' => 'Starker Regen'],
        'very heavy rain'                 => ['tr' => 'Çok şiddetli yağmur',                     'de' => 'Sehr starker Regen'],
        'extreme rain'                    => ['tr' => 'Aşırı yağmur',                            'de' => 'Extremer Regen'],
        'freezing rain'                   => ['tr' => 'Dondurucu yağmur',                        'de' => 'Eisregen'],
        'light intensity shower rain'     => ['tr' => 'Hafif sağanak yağmur',                    'de' => 'Leichter Regenschauer'],
        'shower rain'                     => ['tr' => 'Sağanak yağmur',                          'de' => 'Regenschauer'],
        'heavy intensity shower rain'     => ['tr' => 'Şiddetli sağanak yağmur',                 'de' => 'Starker Regenschauer'],
        'ragged shower rain'              => ['tr' => 'Düzensiz sağanak yağmur',                 'de' => 'Unregelmäßiger Regenschauer'],

        // --- Group 6xx: Snow ---
        'light snow'                      => ['tr' => 'Hafif kar',                               'de' => 'Leichter Schneefall'],
        'snow'                            => ['tr' => 'Kar',                                     'de' => 'Schnee'],
        'heavy snow'                      => ['tr' => 'Yoğun kar',                               'de' => 'Starker Schneefall'],
        'sleet'                           => ['tr' => 'Karla karışık yağmur',                     'de' => 'Schneeregen'],
        'light shower sleet'              => ['tr' => 'Hafif sulu kar sağanağı',                  'de' => 'Leichter Schneeregen-Schauer'],
        'shower sleet'                    => ['tr' => 'Sulu kar sağanağı',                        'de' => 'Schneeregen-Schauer'],
        'light rain and snow'             => ['tr' => 'Hafif karla karışık yağmur',               'de' => 'Leichter Schneeregen'],
        'rain and snow'                   => ['tr' => 'Karla karışık yağmur',                     'de' => 'Schneeregen'],
        'light shower snow'               => ['tr' => 'Hafif kar sağanağı',                       'de' => 'Leichte Schneeschauer'],
        'shower snow'                     => ['tr' => 'Kar sağanağı',                             'de' => 'Schneeschauer'],
        'heavy shower snow'               => ['tr' => 'Yoğun kar sağanağı',                       'de' => 'Starke Schneeschauer'],

        // --- Group 7xx: Atmosphere ---
        'mist'                            => ['tr' => 'Sis',                                     'de' => 'Dunst'],
        'smoke'                           => ['tr' => 'Duman',                                   'de' => 'Rauch'],
        'haze'                            => ['tr' => 'Pus',                                     'de' => 'Dunstschleier'],
        'sand/dust whirls'                => ['tr' => 'Toz/kum girdapları',                       'de' => 'Sand-/Staubwirbel'],
        'fog'                             => ['tr' => 'Sis',                                     'de' => 'Nebel'],
        'sand'                            => ['tr' => 'Kum',                                     'de' => 'Sand'],
        'dust'                            => ['tr' => 'Toz',                                     'de' => 'Staub'],
        'volcanic ash'                    => ['tr' => 'Volkanik kül',                             'de' => 'Vulkanasche'],
        'squalls'                         => ['tr' => 'Kuvvetli rüzgar hamleleri',                'de' => 'Böen'],
        'tornado'                         => ['tr' => 'Hortum',                                   'de' => 'Tornado'],

        // --- Group 800: Clear ---
        'clear sky'                       => ['tr' => 'Açık',                                    'de' => 'Klarer Himmel'],

        // --- Group 80x: Clouds ---
        'few clouds'                      => ['tr' => 'Az bulutlu',                               'de' => 'Wenige Wolken'],
        'few clouds: 11-25%'              => ['tr' => 'Az bulutlu',                               'de' => 'Wenige Wolken'],
        'scattered clouds'                => ['tr' => 'Parçalı bulutlu',                           'de' => 'Aufgelockert bewölkt'],
        'scattered clouds: 25-50%'        => ['tr' => 'Parçalı bulutlu',                           'de' => 'Aufgelockert bewölkt'],
        'broken clouds'                   => ['tr' => 'Çok bulutlu',                               'de' => 'Stark bewölkt'],
        'broken clouds: 51-84%'           => ['tr' => 'Çok bulutlu',                               'de' => 'Stark bewölkt'],
        'overcast clouds'                 => ['tr' => 'Kapalı',                                   'de' => 'Bedeckt'],
        'overcast clouds: 85-100%'        => ['tr' => 'Kapalı',                                   'de' => 'Bedeckt'],
    ];

    return $map[$key][$lang] ?? $descEn;
}

function enrich_weather_descriptions(?array $weather): ?array {
    if (!$weather) return null;
    if (isset($weather['weather'][0]) && is_array($weather['weather'][0])) {
        $descEn = (string)($weather['weather'][0]['description_en'] ?? $weather['weather'][0]['description'] ?? '');
        $weather['weather'][0]['description_en'] = $descEn;
        $weather['weather'][0]['description_de'] = weather_desc_translate($descEn, 'de');
        $weather['weather'][0]['description_tr'] = weather_desc_translate($descEn, 'tr');
        // Kompatibel halten: description bleibt der originale englische OpenWeather-Wert.
        $weather['weather'][0]['description'] = $descEn;
    }
    return $weather;
}

function get_weather_for_client(array $client): ?array {
    $city = trim((string)$client['weather_city']);
    $apiKey = trim((string)($client['weather_api_key'] ?: global_weather_api_key()));
    $key = 'weather:' . md5($city . '|' . $apiKey);
    if ($apiKey === '') return enrich_weather_descriptions(cache_get_stale($key));
    return enrich_weather_descriptions(cached_source($key, function () use ($city, $apiKey): ?array {
        $data = http_json(WEATHER_API_URL . '?q=' . urlencode($city) . '&units=metric&lang=en&appid=' . urlencode($apiKey));
        if (!isset($data['main']['temp'])) return null;
        return [$data, (new DateTimeImmutable('+30 minutes'))->format(DateTimeInterface::ATOM)];
    }));
}

function active_announcements_for_client(int $clientId): array {
    $now = now_iso();
    $stmt = db()->prepare('SELECT id,title,body,starts_at,ends_at,sort_order,updated_at FROM announcements WHERE client_id=:cid AND is_active=1 AND (starts_at IS NULL OR starts_at <= :now) AND (ends_at IS NULL OR ends_at >= :now) ORDER BY sort_order ASC, id DESC');
    $stmt->execute([':cid'=>$clientId, ':now'=>$now]);
    return $stmt->fetchAll();
}
function all_announcements_for_client(int $clientId): array {
    $stmt = db()->prepare('SELECT * FROM announcements WHERE client_id=:cid ORDER BY sort_order ASC, id DESC');
    $stmt->execute([':cid'=>$clientId]); return $stmt->fetchAll();
}

function next_prayer_client(array $client, ?array $todayTimes): ?array {
    if (!$todayTimes) return null;
    $defs = [['key'=>'fajr','label_tr'=>'İmsak','label_de'=>'Imsak'],['key'=>'sun','label_tr'=>'Güneş','label_de'=>'Schuruk'],['key'=>'dhuhr','label_tr'=>'Öğle','label_de'=>'Dhuhr'],['key'=>'asr','label_tr'=>'İkindi','label_de'=>'Asr'],['key'=>'maghrib','label_tr'=>'Akşam','label_de'=>'Maghrib'],['key'=>'isha','label_tr'=>'Yatsı','label_de'=>'Ischa']];
    $now = new DateTimeImmutable();
    foreach ($defs as $p) {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', today() . ' ' . ($todayTimes[$p['key']] ?? ''));
        if ($dt && $dt > $now) return $p + ['time'=>$dt->format('H:i'), 'target'=>$dt->format(DateTimeInterface::ATOM), 'suffix_tr'=>'', 'suffix_de'=>''];
    }
    $tom = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
    $tomorrow = prayer_for_date_client($client, $tom);
    if ($tomorrow && !empty($tomorrow['fajr'])) {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $tom . ' ' . $tomorrow['fajr']);
        return ['key'=>'fajr','label_tr'=>'İmsak','label_de'=>'Imsak','time'=>$dt->format('H:i'),'target'=>$dt->format(DateTimeInterface::ATOM),'suffix_tr'=>' (yarın)','suffix_de'=>' (morgen)'];
    }
    return null;
}
function display_payload_for_client(array $client): array {
    $times = prayer_for_date_client($client, today());
    return [
        'app'=>['name'=>$client['name'], 'timezone'=>date_default_timezone_get(), 'version'=>(string)$client['content_version'], 'client_id'=>$client['slug']],
        'client'=>public_client_array($client),
        'date'=>['iso'=>today(), 'hijri_tr'=>get_hijri()],
        'prayer_times'=>$times,
        'schedule'=>prayer_schedule_for_client($client),
        'next_prayer'=>next_prayer_client($client, $times),
        'weather'=>get_weather_for_client($client),
        'ticker_text'=>$client['ticker_text'] ?: $client['name'],
        'display_title_top'=>($client['display_title_top'] ?? '') ?: $client['name'],
        'display_title_bottom'=>$client['display_title_bottom'] ?? '',
        'announcement_text'=>$client['announcement_text'] ?? '',
        'announcement_active'=>(int)($client['announcement_active'] ?? 0),
        'updated_at'=>now_iso(),
    ];
}


function migrate_simple_announcements(PDO $db): void {
    if (!column_exists($db, 'clients', 'announcement_text') || !table_exists($db, 'announcements')) return;
    $clients = $db->query("SELECT id, announcement_text FROM clients")->fetchAll();
    foreach ($clients as $client) {
        if (trim((string)($client['announcement_text'] ?? '')) !== '') continue;
        $stmt = $db->prepare("SELECT body, is_active FROM announcements WHERE client_id=:cid ORDER BY is_active DESC, sort_order ASC, id DESC LIMIT 1");
        $stmt->execute([':cid'=>(int)$client['id']]);
        $ann = $stmt->fetch();
        if ($ann && trim((string)$ann['body']) !== '') {
            $db->prepare('UPDATE clients SET announcement_text=:body, announcement_active=:active WHERE id=:id')
                ->execute([':body'=>(string)$ann['body'], ':active'=>(int)$ann['is_active'], ':id'=>(int)$client['id']]);
        }
    }
}

function client_content_array(array $client): array {
    return [
        'client_id'=>(int)$client['id'],
        'slug'=>(string)$client['slug'],
        'name'=>(string)$client['name'],
        'ticker_text'=>(string)($client['ticker_text'] ?? ''),
        'display_title_top'=>(string)($client['display_title_top'] ?? ''),
        'display_title_bottom'=>(string)($client['display_title_bottom'] ?? ''),
        'announcement_text'=>(string)($client['announcement_text'] ?? ''),
        'announcement_active'=>(int)($client['announcement_active'] ?? 0) === 1,
    ];
}

function update_client_content(int $clientId, array $body): array {
    $client = find_client_by_id($clientId);
    if (!$client) json_response(['error'=>'client_not_found'], 404);
    $ticker = (string)($body['ticker_text'] ?? ($client['ticker_text'] ?? ''));
    $displayTitleTop = trim((string)($body['display_title_top'] ?? ($client['display_title_top'] ?? '')));
    $displayTitleBottom = trim((string)($body['display_title_bottom'] ?? ($client['display_title_bottom'] ?? '')));
    $announcement = (string)($body['announcement_text'] ?? ($client['announcement_text'] ?? ''));
    $active = array_key_exists('announcement_active', $body) ? (!empty($body['announcement_active']) ? 1 : 0) : (int)($client['announcement_active'] ?? 0);
    db()->prepare('UPDATE clients SET ticker_text=:ticker, display_title_top=:title_top, display_title_bottom=:title_bottom, announcement_text=:ann, announcement_active=:active, content_version=content_version+1, updated_at=:now WHERE id=:id')
        ->execute([':ticker'=>$ticker, ':title_top'=>$displayTitleTop, ':title_bottom'=>$displayTitleBottom, ':ann'=>$announcement, ':active'=>$active, ':now'=>now_iso(), ':id'=>$clientId]);
    return client_content_array(find_client_by_id($clientId));
}

function find_announcement_for_client(int $clientId, int $annId): ?array {
    $stmt = db()->prepare('SELECT * FROM announcements WHERE id=:id AND client_id=:cid');
    $stmt->execute([':id'=>$annId, ':cid'=>$clientId]); $r = $stmt->fetch(); return $r ?: null;
}
function sanitize_announcement_payload(array $b, ?array $old = null): array {
    $title = trim((string)($b['title'] ?? ($old['title'] ?? '')));
    $body = trim((string)($b['body'] ?? ($old['body'] ?? '')));
    $active = array_key_exists('is_active', $b) ? (!empty($b['is_active']) ? 1 : 0) : (int)($old['is_active'] ?? 1);
    $starts = array_key_exists('starts_at', $b) ? ($b['starts_at'] ?: null) : ($old['starts_at'] ?? null);
    $ends = array_key_exists('ends_at', $b) ? ($b['ends_at'] ?: null) : ($old['ends_at'] ?? null);
    $sort = array_key_exists('sort_order', $b) ? (int)$b['sort_order'] : (int)($old['sort_order'] ?? 0);
    if ($body === '') json_response(['error'=>'validation_error', 'message'=>'body is required'], 422);
    return compact('title','body','active','starts','ends','sort');
}
