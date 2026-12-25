<?php

declare(strict_types=1);

/** OpenWeather-Beschreibungen (EN) nach TR/DE. */
function weather_desc_translate(string $descEn, string $lang): string {
    $key = strtolower(trim($descEn));

    $map = [
        // --- Group 2xx: Thunderstorm ---
        'thunderstorm with light rain'    => ['tr' => 'Hafif yağmurlu gök gürültülü fırtına', 'de' => 'Gewitter mit leichtem Regen'],
        'thunderstorm with rain'          => ['tr' => 'Yağmurlu gök gürültülü fırtına',        'de' => 'Gewitter mit Regen'],
        'thunderstorm with heavy rain'    => ['tr' => 'Şiddetli yağmurlu gök gürültülü fırtına','de' => 'Gewitter mit starkem Regen'],
        'light thunderstorm'              => ['tr' => 'Hafif gök gürültülü fırtına',           'de' => 'Leichtes Gewitter'],
        'thunderstorm'                    => ['tr' => 'Gök gürültülü fırtına',                 'de' => 'Gewitter'],
        'heavy thunderstorm'              => ['tr' => 'Şiddetli gök gürültülü fırtına',        'de' => 'Starkes Gewitter'],
        'ragged thunderstorm'             => ['tr' => 'Düzensiz gök gürültülü fırtına',        'de' => 'Unregelmäßiges Gewitter'],
        'thunderstorm with light drizzle' => ['tr' => 'Hafif çiselemeli gök gürültülü fırtına','de' => 'Gewitter mit leichtem Niesel'],
        'thunderstorm with drizzle'       => ['tr' => 'Çiselemeli gök gürültülü fırtına',      'de' => 'Gewitter mit Niesel'],
        'thunderstorm with heavy drizzle' => ['tr' => 'Yoğun çiselemeli gök gürültülü fırtına','de' => 'Gewitter mit starkem Niesel'],

        // --- Group 3xx: Drizzle ---
        'light intensity drizzle'         => ['tr' => 'Hafif çiseleme',                        'de' => 'Leichter Nieselregen'],
        'drizzle'                         => ['tr' => 'Çiseleme',                               'de' => 'Nieselregen'],
        'heavy intensity drizzle'         => ['tr' => 'Yoğun çiseleme',                         'de' => 'Starker Nieselregen'],
        'light intensity drizzle rain'    => ['tr' => 'Hafif çiseli yağmur',                    'de' => 'Leichter Nieselregen mit Regen'],
        'drizzle rain'                    => ['tr' => 'Çiseli yağmur',                          'de' => 'Nieselregen mit Regen'],
        'heavy intensity drizzle rain'    => ['tr' => 'Yoğun çiseli yağmur',                    'de' => 'Starker Nieselregen mit Regen'],
        'shower rain and drizzle'         => ['tr' => 'Sağanak yağmur ve çiseleme',             'de' => 'Regenschauer und Nieselregen'],
        'heavy shower rain and drizzle'   => ['tr' => 'Şiddetli sağanak ve çiseleme',           'de' => 'Starke Schauer und Nieselregen'],
        'shower drizzle'                  => ['tr' => 'Çiseli sağanak',                         'de' => 'Nieselschauer'],

        // --- Group 5xx: Rain ---
        'light rain'                      => ['tr' => 'Hafif yağmur',                           'de' => 'Leichter Regen'],
        'moderate rain'                   => ['tr' => 'Orta şiddette yağmur',                   'de' => 'Mäßiger Regen'],
        'heavy intensity rain'            => ['tr' => 'Şiddetli yağmur',                         'de' => 'Starker Regen'],
        'very heavy rain'                 => ['tr' => 'Çok şiddetli yağmur',                     'de' => 'Sehr starker Regen'],
        'extreme rain'                    => ['tr' => 'Aşırı yağmur',                            'de' => 'Extremer Regen'],
        'freezing rain'                   => ['tr' => 'Dondurucu yağmur',                        'de' => 'Eisregen'],
        'light intensity shower rain'     => ['tr' => 'Hafif sağanak yağmur',                    'de' => 'Leichter Regenschauer'],
        'shower rain'                     => ['tr' => 'Sağanak yağmur',                          'de' => 'Regenschauer'],
        'heavy intensity shower rain'     => ['tr' => 'Şiddetli sağanak yağmur',                 'de' => 'Starker Regenschauer'],
        'ragged shower rain'              => ['tr' => 'Düzensiz sağanak yağmur',                 'de' => 'Unregelmäßiger Regenschauer'],

        // --- Group 6xx: Snow ---
        'light snow'                      => ['tr' => 'Hafif kar',                               'de' => 'Leichter Schneefall'],
        'snow'                            => ['tr' => 'Kar',                                     'de' => 'Schnee'],
        'heavy snow'                      => ['tr' => 'Yoğun kar',                               'de' => 'Starker Schneefall'],
        'sleet'                           => ['tr' => 'Karla karışık yağmur',                     'de' => 'Schneeregen'],
        'light shower sleet'              => ['tr' => 'Hafif sulu kar sağanağı',                  'de' => 'Leichter Schneeregen-Schauer'],
        'shower sleet'                    => ['tr' => 'Sulu kar sağanağı',                        'de' => 'Schneeregen-Schauer'],
        'light rain and snow'             => ['tr' => 'Hafif karla karışık yağmur',               'de' => 'Leichter Schneeregen'],
        'rain and snow'                   => ['tr' => 'Karla karışık yağmur',                     'de' => 'Schneeregen'],
        'light shower snow'               => ['tr' => 'Hafif kar sağanağı',                       'de' => 'Leichte Schneeschauer'],
        'shower snow'                     => ['tr' => 'Kar sağanağı',                             'de' => 'Schneeschauer'],
        'heavy shower snow'               => ['tr' => 'Yoğun kar sağanağı',                       'de' => 'Starke Schneeschauer'],

        // --- Group 7xx: Atmosphere ---
        'mist'                            => ['tr' => 'Sis',                                     'de' => 'Dunst'],
        'smoke'                           => ['tr' => 'Duman',                                   'de' => 'Rauch'],
        'haze'                            => ['tr' => 'Pus',                                     'de' => 'Dunstschleier'],
        'sand/dust whirls'                => ['tr' => 'Toz/kum girdapları',                       'de' => 'Sand-/Staubwirbel'],
        'fog'                             => ['tr' => 'Sis',                                     'de' => 'Nebel'],
        'sand'                            => ['tr' => 'Kum',                                     'de' => 'Sand'],
        'dust'                            => ['tr' => 'Toz',                                     'de' => 'Staub'],
        'volcanic ash'                    => ['tr' => 'Volkanik kül',                             'de' => 'Vulkanasche'],
        'squalls'                         => ['tr' => 'Kuvvetli rüzgar hamleleri',                'de' => 'Böen'],
        'tornado'                         => ['tr' => 'Hortum',                                   'de' => 'Tornado'],

        // --- Group 800: Clear ---
        'clear sky'                       => ['tr' => 'Açık',                                    'de' => 'Klarer Himmel'],

        // --- Group 80x: Clouds ---
        'few clouds'                      => ['tr' => 'Az bulutlu',                               'de' => 'Wenige Wolken'],
        'few clouds: 11-25%'              => ['tr' => 'Az bulutlu',                               'de' => 'Wenige Wolken'],
        'scattered clouds'                => ['tr' => 'Parçalı bulutlu',                           'de' => 'Aufgelockert bewölkt'],
        'scattered clouds: 25-50%'        => ['tr' => 'Parçalı bulutlu',                           'de' => 'Aufgelockert bewölkt'],
        'broken clouds'                   => ['tr' => 'Çok bulutlu',                               'de' => 'Stark bewölkt'],
        'broken clouds: 51-84%'           => ['tr' => 'Çok bulutlu',                               'de' => 'Stark bewölkt'],
        'overcast clouds'                 => ['tr' => 'Kapalı',                                   'de' => 'Bedeckt'],
        'overcast clouds: 85-100%'        => ['tr' => 'Kapalı',                                   'de' => 'Bedeckt'],
    ];

    return $map[$key][$lang] ?? $descEn;
}

function enrich_weather_descriptions(?array $weather): ?array {
    if (!$weather) return null;
    if (isset($weather['weather'][0]) && is_array($weather['weather'][0])) {
        $descEn = (string)($weather['weather'][0]['description_en'] ?? $weather['weather'][0]['description'] ?? '');
        $weather['weather'][0]['description_en'] = $descEn;
        $weather['weather'][0]['description_de'] = weather_desc_translate($descEn, 'de');
        $weather['weather'][0]['description_tr'] = weather_desc_translate($descEn, 'tr');
        // Kompatibel halten: description bleibt der originale englische OpenWeather-Wert.
        $weather['weather'][0]['description'] = $descEn;
    }
    return $weather;
}

function get_weather_for_client(array $client): ?array {
    $city = trim((string)$client['weather_city']);
    $apiKey = trim((string)($client['weather_api_key'] ?: global_weather_api_key()));
    $key = 'weather:' . md5($city . '|' . $apiKey);
    if ($apiKey === '') return enrich_weather_descriptions(cache_get_stale($key));
    return enrich_weather_descriptions(cached_source($key, function () use ($city, $apiKey): ?array {
        $data = http_json(WEATHER_API_URL . '?q=' . urlencode($city) . '&units=metric&lang=en&appid=' . urlencode($apiKey));
        if (!isset($data['main']['temp'])) return null;
        return [$data, (new DateTimeImmutable('+30 minutes'))->format(DateTimeInterface::ATOM)];
    }));
}
