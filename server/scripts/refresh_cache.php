<?php

declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

// Alle 5 Minuten ausführen. Fragt Fremd-APIs nur ab, wenn Daten abgelaufen sind.

$clients = db()->query('SELECT * FROM clients WHERE is_active=1')->fetchAll();
foreach ($clients as $client) {
    if (!isset(prayer_batch_for_client($client)[today()])) fwrite(STDERR, "Keine Gebetszeiten für heute: {$client['slug']}\n");
    get_weather_for_client($client);
}

latest_release();
