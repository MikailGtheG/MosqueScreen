<?php

declare(strict_types=1);

function find_client_by_slug(string $slug): ?array {
    $stmt = db()->prepare('SELECT * FROM clients WHERE slug=:slug');
    $stmt->execute([':slug'=>$slug]);
    return $stmt->fetch() ?: null;
}

function find_client_by_id(int $id): ?array {
    $stmt = db()->prepare('SELECT * FROM clients WHERE id=:id');
    $stmt->execute([':id'=>$id]);
    return $stmt->fetch() ?: null;
}

function active_client_or_fail(string $slug): array {
    $client = find_client_by_slug($slug);
    if (!$client || !(int)$client['is_active']) fail(404, 'client_not_found');
    return $client;
}

/** Jede sichtbare Änderung erhöht die Version, daran erkennen Displays neue Inhalte. */
function bump_client_version(int $clientId): void {
    db()->prepare('UPDATE clients SET content_version=content_version+1, updated_at=:now WHERE id=:id')->execute([':now'=>now_iso(), ':id'=>$clientId]);
}

/** Client ohne den OpenWeather-Key. */
function public_client_array(array $c): array {
    return [
        'id'=>(int)$c['id'], 'name'=>$c['name'], 'slug'=>$c['slug'], 'location_id'=>(int)$c['location_id'],
        'weather_city'=>$c['weather_city'], 'has_weather_api_key'=>!empty($c['weather_api_key']), 'ticker_text'=>$c['ticker_text'],
        'display_title_top'=>$c['display_title_top'], 'display_title_bottom'=>$c['display_title_bottom'],
        'announcement_text'=>$c['announcement_text'], 'announcement_active'=>(int)$c['announcement_active'],
        'is_active'=>(int)$c['is_active'], 'content_version'=>(int)$c['content_version'], 'created_at'=>$c['created_at'], 'updated_at'=>$c['updated_at'],
    ];
}

/** Legt einen Client an ($old = null) oder ändert ihn. Fehlende Felder behalten ihren Wert. */
function save_client(array $input, ?array $old = null): array {
    $text = fn(string $key, string $default) => trim((string)($input[$key] ?? $old[$key] ?? $default));
    $flag = fn(string $key, int $default) => (int)(array_key_exists($key, $input) ? !empty($input[$key]) : ($old[$key] ?? $default));

    $name = $text('name', '');
    if ($name === '') fail(422, 'validation_error', 'Name ist erforderlich.');
    $locationId = (int)($input['location_id'] ?? $old['location_id'] ?? default_location_id());
    if ($locationId <= 0) fail(422, 'validation_error', 'Location-ID muss positiv sein.');
    $city = $text('weather_city', default_weather_city());
    if ($city === '') fail(422, 'validation_error', 'Wetter-Stadt ist erforderlich.');

    // Ein leeres Feld behält den Key. Gelöscht wird er nur ausdrücklich.
    $weatherKey = trim((string)($input['weather_api_key'] ?? '')) ?: ($old['weather_api_key'] ?? null);
    if (!empty($input['clear_weather_api_key'])) $weatherKey = null;

    $fields = [
        'name'=>$name, 'slug'=>slugify($text('slug', '') ?: $name), 'location_id'=>$locationId, 'weather_city'=>$city, 'weather_api_key'=>$weatherKey,
        'ticker_text'=>(string)($input['ticker_text'] ?? $old['ticker_text'] ?? $name),
        'announcement_text'=>(string)($input['announcement_text'] ?? $old['announcement_text'] ?? ''),
        'announcement_active'=>$flag('announcement_active', 0), 'images_mix'=>$flag('images_mix', 0),
        'display_title_top'=>$text('display_title_top', $name), 'display_title_bottom'=>$text('display_title_bottom', ''),
        'is_active'=>$flag('is_active', 1), 'updated_at'=>now_iso(),
    ];
    $names = array_keys($fields);
    if ($old) {
        $sql = 'UPDATE clients SET ' . implode(',', array_map(fn($n) => "$n=:$n", $names)) . ',content_version=content_version+1 WHERE id=:id';
        $fields['id'] = (int)$old['id'];
    } else {
        $sql = 'INSERT INTO clients (' . implode(',', $names) . ',created_at) VALUES (:' . implode(',:', $names) . ',:updated_at)';
    }
    unique_or_fail(fn() => db()->prepare($sql)->execute($fields), 'Slug existiert bereits.');
    return find_client_by_id($old ? (int)$old['id'] : (int)db()->lastInsertId());
}

function client_content_array(array $client): array {
    return [
        'client_id'=>(int)$client['id'], 'slug'=>$client['slug'], 'name'=>$client['name'], 'ticker_text'=>$client['ticker_text'],
        'display_title_top'=>$client['display_title_top'], 'display_title_bottom'=>$client['display_title_bottom'],
        'announcement_text'=>$client['announcement_text'], 'announcement_active'=>(int)$client['announcement_active'] === 1,
        'images'=>images_for_client((int)$client['id']), 'images_mix'=>(int)$client['images_mix'] === 1,
    ];
}

/** Ändert nur die Felder, die ein client_admin bearbeiten darf. */
function update_client_content(int $clientId, array $input): array {
    $allowed = ['ticker_text', 'display_title_top', 'display_title_bottom', 'announcement_text', 'announcement_active', 'images_mix'];
    $client = find_client_by_id($clientId) ?? fail(404, 'client_not_found');
    return client_content_array(save_client(array_intersect_key($input, array_flip($allowed)), $client));
}
