<?php

declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

// CSS und JS liefert normalerweise der Webserver aus. Leitet er alles hierher, übernimmt das PHP.
if (preg_match('#^(?:/[\w-]+)+\.(css|js)$#D', $path, $m) && is_file(__DIR__ . $path)) {
    header('Content-Type: ' . ['css'=>'text/css', 'js'=>'text/javascript'][$m[1]] . '; charset=utf-8');
    header('Cache-Control: no-cache');
    readfile(__DIR__ . $path);
    exit;
}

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
