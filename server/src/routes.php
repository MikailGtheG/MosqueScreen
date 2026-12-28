<?php

declare(strict_types=1);

/** Sucht die passende Route. {id} steht für eine Zahl, {slug} für ein beliebiges Pfadstück. */
function dispatch(array $routes, string $method, string $path): never {
    if ($method === 'PATCH') $method = 'PUT';
    foreach ($routes as [$routeMethod, $pattern, $handler]) {
        $regex = '#^' . strtr($pattern, ['{id}'=>'(\d+)', '{slug}'=>'([^/]+)']) . '$#';
        if ($method === $routeMethod && preg_match($regex, $path, $m)) {
            json_response(...(array)$handler(...array_map('rawurldecode', array_slice($m, 1))));
        }
    }
    fail(404, 'not_found');
}

/** Antworten mit eigenem Statuscode. */
function created(array $data): array { return ['data'=>$data, 'status'=>201]; }
function ok(array $data = []): array { return ['data'=>['ok'=>true] + $data]; }
function data(array $data): array { return ['data'=>$data]; }

function client_for_user_or_fail(array $user, int $id): array {
    $client = find_client_by_id($id) ?? fail(404, 'client_not_found');
    require_client_access($user, $id);
    return $client;
}

/** Client aus client_id oder der erste sichtbare. */
function my_client_or_fail(array $user, mixed $requested): array {
    if ($requested !== null) return client_for_user_or_fail($user, (int)$requested);
    return visible_clients($user)[0] ?? fail(404, 'no_client_assigned');
}

function image_for_user_or_fail(int $id): array {
    $user = require_user();
    $image = find_image_or_fail($id);
    require_client_access($user, (int)$image['client_id']);
    return $image;
}

function managed_user_or_fail(string $id): array {
    require_super_admin();
    return find_user_by_id((int)$id) ?? fail(404, 'user_not_found');
}

function user_clients_payload(int $id): array {
    return ['client_ids'=>client_ids_for_user($id), 'clients'=>array_map('public_client_array', clients_for_user($id))];
}

function id_list(mixed $ids): array { return is_array($ids) ? $ids : []; }

return [
    ['GET', '/', fn() => data(['ok'=>true, 'app'=>APP_NAME])],
    ['GET', '/health', fn() => data(['ok'=>true, 'app'=>APP_NAME])],

    // Anmeldung
    ['POST', '/auth/login', function () {
        $input = request_json();
        $user = login_or_fail(trim((string)($input['email'] ?? $input['username'] ?? '')), (string)($input['password'] ?? ''));
        return data(['token'=>create_session((int)$user['id']), 'user'=>user_payload($user)]);
    }],
    ['POST', '/auth/logout', function () { require_user(); logout_current(); return ok(); }],
    ['GET', '/me', fn() => data(['user'=>user_payload(require_user())])],
    ['PUT', '/me/password', function () { change_own_password(require_user(), request_json()); return ok(); }],

    // Öffentlich, für die Displays
    ['GET', '/display/{slug}', fn($slug) => data(display_payload_for_client(active_client_or_fail($slug)))],
    ['GET', '/display/{slug}/theme', function ($slug) {
        $client = active_client_or_fail($slug);
        return data(['client_id'=>$client['slug']] + theme_for_client_id((int)$client['id']));
    }],
    ['GET', '/display/{slug}/image/{slug}', fn($slug, $hash) => send_image((int)active_client_or_fail($slug)['id'], $hash)],
    ['GET', '/version/{slug}', function ($slug) {
        $client = active_client_or_fail($slug);
        return data(['version'=>(string)$client['content_version'], 'client_id'=>$client['slug'], 'time'=>server_time_ms()]);
    }],

    // Client-Panel
    ['GET', '/my-client', function () {
        $clients = array_map('public_client_array', visible_clients(require_user()));
        return data(['clients'=>$clients, 'client'=>$clients[0] ?? null]);
    }],
    ['GET', '/my-client-content', fn() => data(['content'=>client_content_array(my_client_or_fail(require_user(), $_GET['client_id'] ?? null))])],
    ['PUT', '/my-client-content', function () {
        $user = require_user();
        $input = request_json();
        $client = my_client_or_fail($user, $_GET['client_id'] ?? $input['client_id'] ?? null);
        return ok(['content'=>update_client_content((int)$client['id'], $input)]);
    }],

    // Clients
    ['GET', '/clients', fn() => data(['clients'=>array_map('public_client_array', visible_clients(require_user()))])],
    ['POST', '/clients', function () {
        require_super_admin();
        return created(['ok'=>true, 'client'=>public_client_array(save_client(request_json()))]);
    }],
    ['GET', '/clients/{id}', fn($id) => data(['client'=>public_client_array(client_for_user_or_fail(require_user(), (int)$id))])],
    ['PUT', '/clients/{id}', function ($id) {
        $client = client_for_user_or_fail(require_super_admin(), (int)$id);
        return ok(['client'=>public_client_array(save_client(request_json(), $client))]);
    }],
    ['DELETE', '/clients/{id}', function ($id) {
        $client = client_for_user_or_fail(require_super_admin(), (int)$id);
        db()->prepare('DELETE FROM clients WHERE id=:id')->execute([':id'=>$client['id']]);
        return ok();
    }],
    ['GET', '/clients/{id}/theme', function ($id) {
        $client = client_for_user_or_fail(require_user(), (int)$id);
        return data(['client'=>public_client_array($client)] + theme_for_client_id((int)$id));
    }],
    ['PUT', '/clients/{id}/theme', function ($id) {
        client_for_user_or_fail(require_user(), (int)$id);
        return ok(save_theme_for_client_id((int)$id, request_json()));
    }],
    ['DELETE', '/clients/{id}/theme', function ($id) {
        client_for_user_or_fail(require_user(), (int)$id);
        delete_theme_for_client_id((int)$id);
        return ok(theme_for_client_id((int)$id));
    }],

    // Bilder im Vollbild
    ['POST', '/clients/{id}/images', function ($id) {
        client_for_user_or_fail(require_user(), (int)$id);
        add_image((int)$id, file_get_contents('php://input') ?: '');
        return created(['ok'=>true, 'images'=>images_for_client((int)$id)]);
    }],
    ['PUT', '/images/{id}', function ($id) {
        $image = image_for_user_or_fail((int)$id);
        update_image($image, request_json());
        return ok(['images'=>images_for_client((int)$image['client_id'])]);
    }],
    ['DELETE', '/images/{id}', function ($id) {
        $image = image_for_user_or_fail((int)$id);
        delete_image($image);
        return ok(['images'=>images_for_client((int)$image['client_id'])]);
    }],

    // Geräte und Fernupdate
    ['POST', '/device/checkin', fn() => data(device_checkin(bearer_token(), request_json()))],
    ['GET', '/devices', function () {
        require_super_admin();
        return data(['devices'=>all_devices(), 'latest_version'=>latest_release()]);
    }],
    ['PUT', '/devices/{id}', function ($id) {
        require_super_admin();
        update_device(find_device_or_fail((int)$id), request_json());
        return ok();
    }],
    ['DELETE', '/devices/{id}', function ($id) {
        require_super_admin();
        db()->prepare('DELETE FROM devices WHERE id=:id')->execute([':id'=>find_device_or_fail((int)$id)['id']]);
        return ok();
    }],

    // Benutzer, nur Super-Admin
    ['GET', '/users', function () {
        require_super_admin();
        $users = db()->query('SELECT id,email,username,role,is_active,created_at,updated_at FROM users ORDER BY email')->fetchAll();
        return data(['users'=>array_map('user_details', $users)]);
    }],
    ['POST', '/users', function () {
        require_super_admin();
        $input = request_json();
        $id = create_user($input);
        return created(['ok'=>true, 'id'=>$id, 'client_ids'=>replace_user_clients($id, id_list($input['client_ids'] ?? null))]);
    }],
    ['GET', '/users/{id}', fn($id) => data(['user'=>user_details(managed_user_or_fail($id))])],
    ['PUT', '/users/{id}', function ($id) {
        $user = managed_user_or_fail($id);
        $input = request_json();
        update_user($user, $input);
        if (array_key_exists('client_ids', $input)) replace_user_clients((int)$id, id_list($input['client_ids']));
        return ok(['client_ids'=>client_ids_for_user((int)$id)]);
    }],
    ['DELETE', '/users/{id}', function ($id) { delete_user(managed_user_or_fail($id)); return ok(); }],
    ['GET', '/users/{id}/clients', fn($id) => data(user_clients_payload((int)managed_user_or_fail($id)['id']))],
    ['PUT', '/users/{id}/clients', function ($id) {
        managed_user_or_fail($id);
        replace_user_clients((int)$id, id_list(request_json()['client_ids'] ?? null));
        return ok(user_clients_payload((int)$id));
    }],
    ['DELETE', '/users/{id}/clients/{id}', function ($id, $clientId) {
        managed_user_or_fail($id);
        return ok(['client_ids'=>remove_user_client((int)$id, (int)$clientId)]);
    }],
];
