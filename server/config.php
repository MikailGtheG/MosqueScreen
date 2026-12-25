<?php

declare(strict_types=1);

date_default_timezone_set(getenv('APP_TIMEZONE') ?: 'Europe/Berlin');

const APP_NAME = 'Hacı Bayram Camii Duisburg-Meiderich';
const DEFAULT_LOCATION_ID = 11007;
const DEFAULT_CLIENT_SLUG = 'moschee-duisburg';
const PRAYERTIMES_API_URL = 'https://ezanvakti.emushaf.net/vakitler';
const HIJRI_API_URL = 'https://api.aladhan.com/v1/gToH';
const WEATHER_API_URL = 'https://api.openweathermap.org/data/2.5/weather';

function env_string(string $key, string $default = ''): string {
    $value = getenv($key);
    return $value === false ? $default : trim((string)$value);
}

function env_int(string $key, int $default): int {
    $value = getenv($key);
    return $value === false || $value === '' ? $default : (int)$value;
}

function db_path(): string { return env_string('DB_PATH', __DIR__ . '/data/app.db'); }
function global_weather_api_key(): string { return env_string('WEATHER_API_KEY', ''); }
function default_weather_city(): string { return env_string('WEATHER_CITY', 'Duisburg,DE'); }
function default_location_id(): int { return env_int('LOCATION_ID', DEFAULT_LOCATION_ID); }
function admin_email(): string { return env_string('ADMIN_EMAIL', ''); }
function admin_password(): string { return env_string('ADMIN_PASSWORD', ''); }
function cors_origin(): string { return env_string('CORS_ORIGIN', '*'); }
