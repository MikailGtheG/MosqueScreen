<?php

declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

// Alle 5 Minuten ausführen. Fragt Fremd-APIs nur ab, wenn Daten abgelaufen sind.

$clients = db()->query('SELECT * FROM clients WHERE is_active=1')->fetchAll();
foreach ($clients as $client) {
    if (!prayer_for_date_client($client, today())) fwrite(STDERR, "Keine Gebetszeiten für heute: {$client['slug']}\n");
    get_weather_for_client($client);
}

// Hidschri-Datum für eine Woche im Voraus, bei einem Ausfall sofort abbrechen.
for ($i = 0; $i < 7; $i++) {
    if (get_hijri((new DateTimeImmutable("today +$i day"))->format('Y-m-d')) === '') {
        fwrite(STDERR, "Hidschri-Datum nicht verfügbar\n");
        break;
    }
}
