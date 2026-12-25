<?php

declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

function assert_true(bool $cond, string $msg): void {
    if (!$cond) { fwrite(STDERR, "[FAIL] $msg\n"); exit(1); }
    echo "[OK] $msg\n";
}

$loc = 999999999;
$client = ['location_id'=>$loc];
$key = 'prayer_batch:' . $loc;
$rows = [];
foreach ([-1, 0, 1] as $i) {
    $d = (new DateTimeImmutable("today $i day"))->format('Y-m-d');
    $rows[$d] = ['date'=>$d, 'fajr'=>'06:33', 'sun'=>'08:30', 'dhuhr'=>'12:38', 'asr'=>'14:16', 'maghrib'=>'16:35', 'isha'=>'18:19'];
}
try {
    cache_set($key, $rows, (new DateTimeImmutable('+1 hour'))->format(DateTimeInterface::ATOM));
    $schedule = prayer_schedule_for_client($client);
    assert_true(array_column($schedule, 'date') === [today(), (new DateTimeImmutable('tomorrow'))->format('Y-m-d')], 'Zeitplan beginnt heute und enthält morgen');
    assert_true(date('Y-m-d H:i', $schedule[0]['at']['isha']) === today() . ' 18:19', 'Zeitstempel passt zur Uhrzeit');

    $calls = 0;
    $fail = function () use (&$calls) { $calls++; return null; };
    cache_set($key, ['alt'=>1], (new DateTimeImmutable('-1 day'))->format(DateTimeInterface::ATOM));
    assert_true(cached_source($key, $fail) === ['alt'=>1] && $calls === 1, 'Bei einem Fehler bleiben alte Daten erhalten');
    assert_true(cache_get('fail:' . $key) !== null, 'Fehler wird gemerkt');
    assert_true(cached_source($key, fn() => [['neu'=>1], null]) === ['neu'=>1] && cache_get('fail:' . $key) === null, 'Erfolg ersetzt alte Daten');
} finally {
    db()->prepare('DELETE FROM cache WHERE cache_key IN (:a,:b)')->execute([':a'=>$key, ':b'=>'fail:' . $key]);
}
