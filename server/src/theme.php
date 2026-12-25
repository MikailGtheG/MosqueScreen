<?php

declare(strict_types=1);

function theme_allowed_keys(): array {
    return [
        '--color-bg-deep','--color-bg-soft','--theme-bg-glow-start','--theme-bg-glow-end',
        '--color-bg-panel','--color-border-main','--color-border-glow','--color-text-main','--color-text-muted',
        '--color-accent-gold','--color-accent-gold-soft','--color-accent-emerald','--color-accent-emerald-dark',
        '--color-accent-sky','--color-accent-indigo','--color-accent-orange','--accent-turquoise',
        '--prayer-card-start','--prayer-card-end','--ticker-bg-start','--ticker-bg-mid','--ticker-bg-end','--weather-desc-color'
    ];
}

function sanitize_theme_payload(array $input): array {
    $theme = $input['theme'] ?? $input;
    if (!is_array($theme)) return [];
    $allowed = array_flip(theme_allowed_keys());
    $clean = [];
    foreach ($theme as $key => $value) {
        $k = trim((string)$key);
        $v = trim((string)$value);
        if (!isset($allowed[$k])) continue;
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $v)) continue;
        $clean[$k] = strtoupper($v);
    }
    return $clean;
}

function theme_for_client_id(int $clientId): array {
    $stmt = db()->prepare('SELECT theme_json, updated_at FROM client_themes WHERE client_id=:id');
    $stmt->execute([':id'=>$clientId]);
    $row = $stmt->fetch();
    if (!$row) return ['theme'=>new stdClass(), 'updated_at'=>null, 'version'=>null];
    $data = json_decode((string)$row['theme_json'], true);
    $clean = sanitize_theme_payload(is_array($data) ? $data : []);
    return ['theme'=>$clean ?: new stdClass(), 'updated_at'=>$row['updated_at'], 'version'=>sha1(json_encode($clean, JSON_UNESCAPED_SLASHES))];
}

function save_theme_for_client_id(int $clientId, array $theme): array {
    $clean = sanitize_theme_payload($theme);
    $now = now_iso();
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    db()->prepare('INSERT INTO client_themes (client_id, theme_json, updated_at) VALUES (:id,:json,:now) ON CONFLICT(client_id) DO UPDATE SET theme_json=excluded.theme_json, updated_at=excluded.updated_at')
        ->execute([':id'=>$clientId, ':json'=>$json, ':now'=>$now]);
    bump_client_version($clientId);
    return theme_for_client_id($clientId);
}

function delete_theme_for_client_id(int $clientId): void {
    db()->prepare('DELETE FROM client_themes WHERE client_id=:id')->execute([':id'=>$clientId]);
    bump_client_version($clientId);
}
