<?php

declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

// Eingebauter PHP-Server (php -S): vorhandene statische Dateien (CSS/JS des Panels) direkt ausliefern.
if (PHP_SAPI === 'cli-server' && preg_match('/\.(css|js|png|svg|ico)$/', $path) && is_file(__DIR__ . $path)) return false;

// Serve the two server-side UIs from the same origin as the API.
if ($method === 'GET' && ($path === '/admin' || $path === '/admin/')) { header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/admin/index.html'); exit; }
if ($method === 'GET' && ($path === '/panel' || $path === '/panel/')) { header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/panel/index.html'); exit; }
if ($method === 'GET' && ($path === '/panel/theme' || $path === '/panel/theme/')) { header('Content-Type: text/html; charset=utf-8'); readfile(__DIR__ . '/panel/theme.html'); exit; }

$path = preg_replace('#^/api#', '', $path);
$segments = route_segments($path);

header('Access-Control-Allow-Origin: ' . cors_origin());
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($method === 'OPTIONS') exit;

function role_name(array $u): string { return ($u['role'] ?? '') === 'admin' ? 'client_admin' : (string)($u['role'] ?? ''); }
function require_client_admin_or_super(): array { $u = require_user(); if (!in_array(role_name($u), ['super_admin','client_admin'], true)) json_response(['error'=>'forbidden'], 403); return $u; }
function first_accessible_client(array $u): ?array {
    if (role_name($u) === 'super_admin') return db()->query('SELECT * FROM clients ORDER BY name LIMIT 1')->fetch() ?: null;
    $stmt = db()->prepare('SELECT c.* FROM clients c JOIN user_clients uc ON uc.client_id=c.id WHERE uc.user_id=:uid ORDER BY c.name LIMIT 1');
    $stmt->execute([':uid'=>(int)$u['id']]);
    return $stmt->fetch() ?: null;
}
function client_id_from_my_context(array $u, ?int $requested = null): int {
    if ($requested !== null) { require_client_access($u, $requested); return $requested; }
    $client = first_accessible_client($u);
    if (!$client) json_response(['error'=>'no_client_assigned'], 404);
    return (int)$client['id'];
}

try {
    db();

    if ($method === 'GET' && ($path === '/' || $path === '/health')) json_response(['ok'=>true, 'app'=>APP_NAME]);

    // Auth
    if ($method === 'POST' && $path === '/auth/login') {
        $b = request_json();
        $login = trim((string)($b['email'] ?? $b['username'] ?? ''));
        $password = (string)($b['password'] ?? '');
        $u = authenticate($login, $password);
        if (!$u) json_response(['error'=>'invalid_credentials'], 401);
        $token = create_session((int)$u['id']);
        json_response(['token'=>$token, 'user'=>user_payload($u)]);
    }
    if ($method === 'POST' && $path === '/auth/logout') { require_user(); logout_current(); json_response(['ok'=>true]); }
    if ($method === 'GET' && $path === '/me') json_response(['user'=>user_payload(require_user())]);

    // Public display API
    if ($method === 'GET' && ($segments[0] ?? '') === 'display' && isset($segments[1]) && ($segments[2] ?? '') === 'theme') {
        $client = find_client_by_slug($segments[1]);
        if (!$client || (int)$client['is_active'] !== 1) json_response(['error'=>'client_not_found'], 404);
        $theme = theme_for_client_id((int)$client['id']);
        json_response(['client_id'=>$client['slug'], 'theme'=>$theme['theme'], 'updated_at'=>$theme['updated_at'], 'version'=>$theme['version']]);
    }
    if ($method === 'GET' && ($segments[0] ?? '') === 'display' && isset($segments[1]) && count($segments) === 2) {
        $client = find_client_by_slug($segments[1]);
        if (!$client || (int)$client['is_active'] !== 1) json_response(['error'=>'client_not_found'], 404);
        json_response(display_payload_for_client($client));
    }
    if ($method === 'GET' && ($segments[0] ?? '') === 'version' && isset($segments[1])) {
        $client = find_client_by_slug($segments[1]);
        if (!$client || (int)$client['is_active'] !== 1) json_response(['error'=>'client_not_found'], 404);
        json_response(['version'=>(string)$client['content_version'], 'client_id'=>$client['slug']]);
    }
    if ($method === 'GET' && $path === '/display') {
        $client = find_client_by_slug(DEFAULT_CLIENT_SLUG) ?: db()->query('SELECT * FROM clients ORDER BY id LIMIT 1')->fetch();
        if (!$client) json_response(['error'=>'client_not_found'], 404);
        json_response(display_payload_for_client($client));
    }
    if ($method === 'GET' && $path === '/version') {
        $client = find_client_by_slug(DEFAULT_CLIENT_SLUG) ?: db()->query('SELECT * FROM clients ORDER BY id LIMIT 1')->fetch();
        json_response(['version'=>(string)($client['content_version'] ?? '0')]);
    }

    // Client-admin convenience API: only own assigned client(s), announcements only.
    if ($path === '/my-client' && $method === 'GET') {
        $u = require_client_admin_or_super();
        $clients = [];
        if (role_name($u) === 'super_admin') $clients = db()->query('SELECT * FROM clients ORDER BY name')->fetchAll();
        else { $stmt = db()->prepare('SELECT c.* FROM clients c JOIN user_clients uc ON uc.client_id=c.id WHERE uc.user_id=:uid ORDER BY c.name'); $stmt->execute([':uid'=>(int)$u['id']]); $clients = $stmt->fetchAll(); }
        json_response(['clients'=>array_map('public_client_array', $clients), 'client'=>isset($clients[0]) ? public_client_array($clients[0]) : null]);
    }
    if ($path === '/my-client-content' && ($method === 'GET' || $method === 'PUT' || $method === 'PATCH')) {
        $u = require_client_admin_or_super();
        $body = $method === 'GET' ? [] : request_json();
        $requested = null;
        if (isset($_GET['client_id'])) $requested = (int)$_GET['client_id'];
        elseif (isset($body['client_id'])) $requested = (int)$body['client_id'];
        $clientId = client_id_from_my_context($u, $requested);
        $client = find_client_by_id($clientId);
        if (!$client) json_response(['error'=>'client_not_found'], 404);
        if ($method === 'GET') json_response(['content'=>client_content_array($client)]);
        $content = update_client_content($clientId, $body);
        json_response(['ok'=>true, 'content'=>$content]);
    }

    if (($segments[0] ?? '') === 'my-announcements') {
        $u = require_client_admin_or_super();
        $requested = isset($_GET['client_id']) ? (int)$_GET['client_id'] : null;
        $clientId = client_id_from_my_context($u, $requested);
        if ($method === 'GET' && count($segments) === 1) json_response(['announcements'=>all_announcements_for_client($clientId)]);
        if ($method === 'POST' && count($segments) === 1) {
            $d = sanitize_announcement_payload(request_json()); $now = now_iso();
            db()->prepare('INSERT INTO announcements (client_id,title,body,is_active,starts_at,ends_at,sort_order,created_at,updated_at) VALUES (:cid,:title,:body,:active,:starts,:ends,:sort,:now,:now)')->execute([':cid'=>$clientId, ':title'=>$d['title'], ':body'=>$d['body'], ':active'=>$d['active'], ':starts'=>$d['starts'], ':ends'=>$d['ends'], ':sort'=>$d['sort'], ':now'=>$now]);
            bump_client_version($clientId); json_response(['ok'=>true, 'id'=>(int)db()->lastInsertId()], 201);
        }
        if (isset($segments[1]) && ctype_digit($segments[1])) {
            $annId=(int)$segments[1]; $ann=find_announcement_for_client($clientId,$annId); if(!$ann) json_response(['error'=>'not_found'],404);
            if ($method === 'PUT' || $method === 'PATCH') { $d=sanitize_announcement_payload(request_json(),$ann); db()->prepare('UPDATE announcements SET title=:title,body=:body,is_active=:active,starts_at=:starts,ends_at=:ends,sort_order=:sort,updated_at=:now WHERE id=:id AND client_id=:cid')->execute([':title'=>$d['title'], ':body'=>$d['body'], ':active'=>$d['active'], ':starts'=>$d['starts'], ':ends'=>$d['ends'], ':sort'=>$d['sort'], ':now'=>now_iso(), ':id'=>$annId, ':cid'=>$clientId]); bump_client_version($clientId); json_response(['ok'=>true]); }
            if ($method === 'DELETE') { db()->prepare('DELETE FROM announcements WHERE id=:id AND client_id=:cid')->execute([':id'=>$annId, ':cid'=>$clientId]); bump_client_version($clientId); json_response(['ok'=>true]); }
        }
    }

    // Super-admin/client API.
    if (($segments[0] ?? '') === 'clients') {
        $u = require_user();
        if ($method === 'GET' && count($segments) === 1) {
            if (role_name($u) === 'super_admin') $rows = db()->query('SELECT * FROM clients ORDER BY name')->fetchAll();
            else { $stmt = db()->prepare('SELECT c.* FROM clients c JOIN user_clients uc ON uc.client_id=c.id WHERE uc.user_id=:uid ORDER BY c.name'); $stmt->execute([':uid'=>(int)$u['id']]); $rows = $stmt->fetchAll(); }
            json_response(['clients'=>array_map('public_client_array', $rows)]);
        }
        if ($method === 'POST' && count($segments) === 1) {
            require_super_admin(); $d = validate_client_payload(request_json()); $now = now_iso();
            try { db()->prepare('INSERT INTO clients (name,slug,location_id,weather_city,weather_api_key,ticker_text,announcement_text,announcement_active,display_title_top,display_title_bottom,is_active,content_version,created_at,updated_at) VALUES (:name,:slug,:loc,:city,:key,:ticker,:ann,:ann_active,:title_top,:title_bottom,:active,1,:now,:now)')->execute([':name'=>$d['name'], ':slug'=>$d['slug'], ':loc'=>$d['locationId'], ':city'=>$d['weatherCity'], ':key'=>$d['weatherKey'] ?: null, ':ticker'=>$d['ticker'], ':ann'=>$d['announcementText'], ':ann_active'=>$d['announcementActive'], ':title_top'=>$d['displayTitleTop'], ':title_bottom'=>$d['displayTitleBottom'], ':active'=>$d['active'], ':now'=>$now]); }
            catch (Throwable $e) { json_response(['error'=>'validation_error', 'message'=>'slug already exists'], 422); }
            json_response(['ok'=>true, 'client'=>public_client_array(find_client_by_id((int)db()->lastInsertId()))], 201);
        }
        if (isset($segments[1]) && ctype_digit($segments[1])) {
            $clientId=(int)$segments[1]; $client=find_client_by_id($clientId); if(!$client) json_response(['error'=>'not_found'],404);
            require_client_access($u,$clientId);
            if ($method === 'GET' && count($segments) === 2) json_response(['client'=>public_client_array($client)]);
            if (($method === 'PUT' || $method === 'PATCH') && count($segments) === 2) {
                require_super_admin();
                $d=validate_client_payload(request_json(),$client);
                try { db()->prepare('UPDATE clients SET name=:name,slug=:slug,location_id=:loc,weather_city=:city,weather_api_key=:key,ticker_text=:ticker,announcement_text=:ann,announcement_active=:ann_active,display_title_top=:title_top,display_title_bottom=:title_bottom,is_active=:active,content_version=content_version+1,updated_at=:now WHERE id=:id')->execute([':name'=>$d['name'], ':slug'=>$d['slug'], ':loc'=>$d['locationId'], ':city'=>$d['weatherCity'], ':key'=>$d['weatherKey'] ?: null, ':ticker'=>$d['ticker'], ':ann'=>$d['announcementText'], ':ann_active'=>$d['announcementActive'], ':title_top'=>$d['displayTitleTop'], ':title_bottom'=>$d['displayTitleBottom'], ':active'=>$d['active'], ':now'=>now_iso(), ':id'=>$clientId]); }
                catch (Throwable $e) { json_response(['error'=>'validation_error','message'=>'slug already exists'],422); }
                json_response(['ok'=>true, 'client'=>public_client_array(find_client_by_id($clientId))]);
            }
            if ($method === 'DELETE' && count($segments) === 2) { require_super_admin(); db()->prepare('DELETE FROM clients WHERE id=:id')->execute([':id'=>$clientId]); json_response(['ok'=>true]); }

            if (($segments[2] ?? '') === 'theme' && count($segments) === 3) {
                if ($method === 'GET') {
                    $theme = theme_for_client_id($clientId);
                    json_response(['client'=>public_client_array($client), 'theme'=>$theme['theme'], 'updated_at'=>$theme['updated_at'], 'version'=>$theme['version']]);
                }
                if ($method === 'PUT' || $method === 'PATCH') {
                    $theme = save_theme_for_client_id($clientId, request_json());
                    json_response(['ok'=>true, 'theme'=>$theme['theme'], 'updated_at'=>$theme['updated_at'], 'version'=>$theme['version']]);
                }
                if ($method === 'DELETE') {
                    delete_theme_for_client_id($clientId);
                    json_response(['ok'=>true, 'theme'=>new stdClass(), 'updated_at'=>null, 'version'=>null]);
                }
            }

            if (($segments[2] ?? '') === 'announcements') {
                if ($method === 'GET' && count($segments) === 3) json_response(['announcements'=>all_announcements_for_client($clientId)]);
                if ($method === 'POST' && count($segments) === 3) { $d=sanitize_announcement_payload(request_json()); $now=now_iso(); db()->prepare('INSERT INTO announcements (client_id,title,body,is_active,starts_at,ends_at,sort_order,created_at,updated_at) VALUES (:cid,:title,:body,:active,:starts,:ends,:sort,:now,:now)')->execute([':cid'=>$clientId, ':title'=>$d['title'], ':body'=>$d['body'], ':active'=>$d['active'], ':starts'=>$d['starts'], ':ends'=>$d['ends'], ':sort'=>$d['sort'], ':now'=>$now]); bump_client_version($clientId); json_response(['ok'=>true,'id'=>(int)db()->lastInsertId()],201); }
                if (isset($segments[3]) && ctype_digit($segments[3])) { $annId=(int)$segments[3]; $ann=find_announcement_for_client($clientId,$annId); if(!$ann) json_response(['error'=>'not_found'],404); if($method==='PUT'||$method==='PATCH'){ $d=sanitize_announcement_payload(request_json(),$ann); db()->prepare('UPDATE announcements SET title=:title,body=:body,is_active=:active,starts_at=:starts,ends_at=:ends,sort_order=:sort,updated_at=:now WHERE id=:id AND client_id=:cid')->execute([':title'=>$d['title'], ':body'=>$d['body'], ':active'=>$d['active'], ':starts'=>$d['starts'], ':ends'=>$d['ends'], ':sort'=>$d['sort'], ':now'=>now_iso(), ':id'=>$annId, ':cid'=>$clientId]); bump_client_version($clientId); json_response(['ok'=>true]); } if($method==='DELETE'){ db()->prepare('DELETE FROM announcements WHERE id=:id AND client_id=:cid')->execute([':id'=>$annId, ':cid'=>$clientId]); bump_client_version($clientId); json_response(['ok'=>true]); } }
            }
        }
    }

    // User management: super_admin only.
    if (($segments[0] ?? '') === 'users') {
        require_super_admin();

        if ($method === 'GET' && count($segments) === 1) {
            $users = db()->query('SELECT id,email,username,role,is_active,created_at,updated_at FROM users ORDER BY email')->fetchAll();
            foreach ($users as &$usr) {
                if (($usr['role'] ?? '') === 'admin') $usr['role'] = 'client_admin';
                $usr['client_ids'] = client_ids_for_user((int)$usr['id']);
                $usr['clients'] = array_map('public_client_array', clients_for_user((int)$usr['id']));
            }
            json_response(['users'=>$users]);
        }

        if ($method === 'POST' && count($segments) === 1) {
            $b = request_json();
            $email = trim((string)($b['email'] ?? ''));
            $password = (string)($b['password'] ?? '');
            $role = ($b['role'] ?? 'client_admin') === 'super_admin' ? 'super_admin' : 'client_admin';
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
                json_response(['error'=>'validation_error','message'=>'Gültige E-Mail und Passwort mit mindestens 8 Zeichen erforderlich.'], 422);
            }
            $now = now_iso();
            try {
                db()->prepare('INSERT INTO users (email,username,password_hash,role,is_active,created_at,updated_at) VALUES (:email,:username,:hash,:role,1,:now,:now)')
                    ->execute([':email'=>$email, ':username'=>$email, ':hash'=>password_hash($password, PASSWORD_DEFAULT), ':role'=>$role, ':now'=>$now]);
            } catch (Throwable $e) {
                json_response(['error'=>'validation_error','message'=>'E-Mail existiert bereits.'], 422);
            }
            $uid = (int)db()->lastInsertId();
            $clientIds = replace_user_clients($uid, is_array($b['client_ids'] ?? null) ? $b['client_ids'] : []);
            json_response(['ok'=>true,'id'=>$uid,'client_ids'=>$clientIds], 201);
        }

        if (isset($segments[1]) && ctype_digit($segments[1])) {
            $uid = (int)$segments[1];
            $user = find_user_by_id($uid);
            if (!$user) json_response(['error'=>'user_not_found'], 404);

            if ($method === 'GET' && count($segments) === 2) {
                $user['role'] = ($user['role'] ?? '') === 'admin' ? 'client_admin' : $user['role'];
                $user['client_ids'] = client_ids_for_user($uid);
                $user['clients'] = array_map('public_client_array', clients_for_user($uid));
                json_response(['user'=>$user]);
            }

            if (($segments[2] ?? '') === 'clients') {
                if ($method === 'GET' && count($segments) === 3) {
                    json_response(['client_ids'=>client_ids_for_user($uid), 'clients'=>array_map('public_client_array', clients_for_user($uid))]);
                }
                if ($method === 'PUT' && count($segments) === 3) {
                    $b = request_json();
                    $clientIds = replace_user_clients($uid, is_array($b['client_ids'] ?? null) ? $b['client_ids'] : []);
                    json_response(['ok'=>true, 'client_ids'=>$clientIds, 'clients'=>array_map('public_client_array', clients_for_user($uid))]);
                }
                if ($method === 'DELETE' && isset($segments[3]) && ctype_digit($segments[3])) {
                    $clientIds = remove_user_client($uid, (int)$segments[3]);
                    json_response(['ok'=>true, 'client_ids'=>$clientIds]);
                }
            }

            if (($segments[2] ?? '') === 'assign-client' && $method === 'POST') {
                $b = request_json();
                $cid = (int)($b['client_id'] ?? 0);
                $clientIds = add_user_client($uid, $cid);
                json_response(['ok'=>true, 'client_ids'=>$clientIds]);
            }

            if (($method === 'PUT' || $method === 'PATCH') && count($segments) === 2) {
                $b = request_json();
                $fields = [];
                $params = [':id'=>$uid, ':now'=>now_iso()];
                if (isset($b['email'])) {
                    $email = trim((string)$b['email']);
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) json_response(['error'=>'validation_error','message'=>'Gültige E-Mail erforderlich.'], 422);
                    $fields[] = 'email=:email';
                    $fields[] = 'username=:email';
                    $params[':email'] = $email;
                }
                if (!empty($b['password'])) {
                    if (strlen((string)$b['password']) < 8) json_response(['error'=>'validation_error','message'=>'Passwort mindestens 8 Zeichen.'], 422);
                    $fields[] = 'password_hash=:hash';
                    $params[':hash'] = password_hash((string)$b['password'], PASSWORD_DEFAULT);
                }
                if (isset($b['role'])) {
                    $fields[] = 'role=:role';
                    $params[':role'] = $b['role'] === 'super_admin' ? 'super_admin' : 'client_admin';
                }
                if (array_key_exists('is_active', $b)) {
                    $fields[] = 'is_active=:active';
                    $params[':active'] = !empty($b['is_active']) ? 1 : 0;
                }
                if ($fields) {
                    $fields[] = 'updated_at=:now';
                    db()->prepare('UPDATE users SET '.implode(',', $fields).' WHERE id=:id')->execute($params);
                }
                $clientIds = client_ids_for_user($uid);
                if (array_key_exists('client_ids', $b)) {
                    $clientIds = replace_user_clients($uid, is_array($b['client_ids']) ? $b['client_ids'] : []);
                }
                json_response(['ok'=>true, 'client_ids'=>$clientIds]);
            }

            if ($method === 'DELETE' && count($segments) === 2) {
                db()->prepare('DELETE FROM user_clients WHERE user_id=:id')->execute([':id'=>$uid]);
                db()->prepare('DELETE FROM sessions WHERE user_id=:id')->execute([':id'=>$uid]);
                db()->prepare('DELETE FROM users WHERE id=:id')->execute([':id'=>$uid]);
                json_response(['ok'=>true]);
            }
        }
    }

    json_response(['error'=>'not_found'], 404);
} catch (Throwable $e) {
    json_response(['error'=>'server_error', 'message'=>$e->getMessage()], 500);
}
