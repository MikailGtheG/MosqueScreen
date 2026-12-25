<?php

declare(strict_types=1);

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Europe/Berlin');

const APP_NAME = 'Hacı Bayram Camii Duisburg-Meiderich';
const DEFAULT_LOCATION_ID = 11007;
const DEFAULT_CLIENT_SLUG = 'moschee-duisburg';

function env_string(string $key, string $default = ''): string {
    $value = getenv($key);
    return $value === false ? $default : trim((string)$value);
}

function env_int(string $key, int $default): int {
    $value = getenv($key);
    return $value === false || $value === '' ? $default : (int)$value;
}

// Für Tests auf einen lokalen Ersatzserver umlenkbar
define('PRAYERTIMES_API_URL', rtrim(env_string('PRAYERTIMES_API_URL', 'https://ezanvakti.emushaf.net/vakitler'), '/'));
define('WEATHER_API_URL', env_string('WEATHER_API_URL', 'https://api.openweathermap.org/data/2.5/weather'));
define('RELEASES_API_URL', rtrim(env_string('RELEASES_API_URL', 'https://api.github.com/repos'), '/'));

function db_path(): string { return env_string('DB_PATH', __DIR__ . '/data/app.db'); }
function global_weather_api_key(): string { return env_string('WEATHER_API_KEY', ''); }
function default_weather_city(): string { return env_string('WEATHER_CITY', 'Duisburg,DE'); }
function default_location_id(): int { return env_int('LOCATION_ID', DEFAULT_LOCATION_ID); }
function admin_email(): string { return env_string('ADMIN_EMAIL', ''); }
function admin_password(): string { return env_string('ADMIN_PASSWORD', ''); }
function cors_origin(): string { return env_string('CORS_ORIGIN', '*'); }
