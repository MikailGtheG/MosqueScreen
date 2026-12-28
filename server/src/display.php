<?php

declare(strict_types=1);

function display_payload_for_client(array $client): array {
    $schedule = prayer_schedule_for_client($client);
    $today = ($schedule[0]['date'] ?? '') === today() ? $schedule[0] : null;
    return [
        'app'=>['name'=>$client['name'], 'timezone'=>date_default_timezone_get(), 'version'=>(string)$client['content_version'], 'client_id'=>$client['slug']],
        'client'=>public_client_array($client),
        'date'=>['iso'=>today(), 'hijri_tr'=>$today['hijri_tr'] ?? ''],
        'prayer_times'=>$today,
        'schedule'=>$schedule,
        'next_prayer'=>next_prayer($schedule),
        'weather'=>get_weather_for_client($client),
        'ticker_text'=>$client['ticker_text'] ?: $client['name'],
        'display_title_top'=>$client['display_title_top'] ?: $client['name'],
        'display_title_bottom'=>$client['display_title_bottom'],
        'announcement_text'=>$client['announcement_text'],
        'announcement_active'=>(int)$client['announcement_active'],
        'images'=>display_images((int)$client['id']),
        'images_mix'=>(int)$client['images_mix'] === 1,
        'updated_at'=>now_iso(),
        'time'=>server_time_ms(),
    ];
}

function server_time_ms(): int { return (int)(microtime(true) * 1000); }
