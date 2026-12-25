<?php

declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

// Eingebauter PHP-Server (php -S): vorhandene statische Dateien (CSS/JS des Panels) direkt ausliefern.
if (PHP_SAPI === 'cli-server' && preg_match('/\.(css|js|png|svg|ico)$/', $path) && is_file(__DIR__ . $path)) return false;

$path = rtrim($path, '/') ?: '/';
$pages = ['/admin'=>'admin/index.html', '/panel'=>'panel/index.html', '/panel/theme'=>'panel/theme.html'];
if ($method === 'GET' && isset($pages[$path])) {
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/' . $pages[$path]);
    exit;
}

header('Access-Control-Allow-Origin: ' . cors_origin());
header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
if ($method === 'OPTIONS') exit;

try {
    $routes = require __DIR__ . '/../src/routes.php';
    dispatch($routes, $method, preg_replace('#^/api(?=/|$)#', '', $path) ?: '/');
} catch (Throwable $e) {
    error_log((string)$e);
    fail(500, 'server_error', 'Interner Fehler, Details im Server-Log.');
}
