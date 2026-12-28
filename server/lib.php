<?php

declare(strict_types=1);

require_once __DIR__ . '/config.php';
foreach (['support', 'db', 'cache', 'auth', 'clients', 'prayer', 'weather', 'theme', 'images', 'devices', 'display'] as $module) {
    require_once __DIR__ . "/src/$module.php";
}
