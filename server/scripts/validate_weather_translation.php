<?php
require_once __DIR__ . '/../lib.php';

$tests = [
    ['clear sky', 'de', 'Klarer Himmel'],
    ['clear sky', 'tr', 'Açık'],
    ['light rain', 'de', 'Leichter Regen'],
    ['light rain', 'tr', 'Hafif yağmur'],
    ['unknown weather value', 'de', 'unknown weather value'],
];

foreach ($tests as [$desc, $lang, $expected]) {
    $actual = weather_desc_translate($desc, $lang);
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: {$desc}/{$lang}: expected {$expected}, got {$actual}\n");
        exit(1);
    }
}

$weather = enrich_weather_descriptions([
    'main' => ['temp' => 22],
    'weather' => [['description' => 'clear sky']],
]);
if (($weather['weather'][0]['description_en'] ?? '') !== 'clear sky' ||
    ($weather['weather'][0]['description_de'] ?? '') !== 'Klarer Himmel' ||
    ($weather['weather'][0]['description_tr'] ?? '') !== 'Açık') {
    fwrite(STDERR, "FAIL: enrich_weather_descriptions returned unexpected data\n");
    exit(1);
}

echo "OK: weather translations validated\n";
