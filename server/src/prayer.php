<?php

declare(strict_types=1);

const HIJRI_MONTHS = [1=>'Muharrem', 'Safer', 'Rebiülevvel', 'Rebiülahir', 'Cemaziyelevvel', 'Cemaziyelahir', 'Recep', 'Şaban', 'Ramazan', 'Şevval', 'Zilkade', 'Zilhicce'];

/** "16.7.1448" (Diyanet) wird zu "16 Recep 1448 Hicrî". */
function format_hijri(string $short): string {
    if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', trim($short), $m) || !isset(HIJRI_MONTHS[(int)$m[2]])) return '';
    return sprintf('%d %s %s Hicrî', $m[1], HIJRI_MONTHS[(int)$m[2]], $m[3]);
}

/** Rund 30 Tage Gebetszeiten samt Hidschri-Datum nach Diyanet, nach Datum indiziert. */
function prayer_batch_for_client(array $client): array {
    $loc = (int)$client['location_id'];
    return cached_source('prayer_batch:' . $loc, function () use ($loc): ?array {
        $rows = [];
        foreach (http_json(PRAYERTIMES_API_URL . '/' . $loc) ?? [] as $item) {
            if (!is_array($item)) continue;
            $day = DateTimeImmutable::createFromFormat('d.m.Y', (string)($item['MiladiTarihKisa'] ?? ''));
            if (!$day) continue;
            $date = $day->format('Y-m-d');
            $rows[$date] = [
                'date'=>$date, 'fajr'=>$item['Imsak'] ?? '', 'sun'=>$item['Gunes'] ?? '', 'dhuhr'=>$item['Ogle'] ?? '',
                'asr'=>$item['Ikindi'] ?? '', 'maghrib'=>$item['Aksam'] ?? '', 'isha'=>$item['Yatsi'] ?? '',
                'hijri_tr'=>format_hijri((string)($item['HicriTarihKisa'] ?? '')),
            ];
        }
        if (count($rows) < 5) return null;
        return [$rows, (new DateTimeImmutable('+6 hours'))->format(DateTimeInterface::ATOM)];
    }) ?? [];
}

/** Alle Tage ab heute mit Unix-Zeitstempeln, damit das Display ohne Server weiterrechnen kann. */
function prayer_schedule_for_client(array $client): array {
    $out = [];
    foreach (prayer_batch_for_client($client) as $date => $row) {
        if ($date < today()) continue;
        $at = [];
        foreach (['fajr', 'sun', 'dhuhr', 'asr', 'maghrib', 'isha'] as $key) {
            $time = DateTimeImmutable::createFromFormat('Y-m-d H:i', $date . ' ' . ($row[$key] ?? ''));
            if ($time) $at[$key] = $time->getTimestamp();
        }
        $out[] = $row + ['hijri_tr'=>'', 'at'=>$at];
    }
    usort($out, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $out;
}

/** Nur für Displays, die den Zeitplan noch nicht selbst auswerten. */
function next_prayer(array $schedule): ?array {
    $labels = ['fajr'=>['İmsak', 'Imsak'], 'sun'=>['Güneş', 'Schuruk'], 'dhuhr'=>['Öğle', 'Dhuhr'], 'asr'=>['İkindi', 'Asr'], 'maghrib'=>['Akşam', 'Maghrib'], 'isha'=>['Yatsı', 'Ischa']];
    foreach ($schedule as $day) {
        foreach ($day['at'] as $key => $timestamp) {
            if ($timestamp <= time()) continue;
            $later = $day['date'] !== today();
            return [
                'key'=>$key, 'label_tr'=>$labels[$key][0], 'label_de'=>$labels[$key][1], 'time'=>$day[$key],
                'target'=>date(DateTimeInterface::ATOM, $timestamp), 'suffix_tr'=>$later ? ' (yarın)' : '', 'suffix_de'=>$later ? ' (morgen)' : '',
            ];
        }
    }
    return null;
}
