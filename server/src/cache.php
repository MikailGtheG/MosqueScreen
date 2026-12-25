<?php

declare(strict_types=1);

function cache_get(string $key): ?array {
    $stmt = db()->prepare('SELECT value, expires_at FROM cache WHERE cache_key=:key');
    $stmt->execute([':key'=>$key]);
    $row = $stmt->fetch();
    if (!$row) return null;
    if (!empty($row['expires_at']) && strtotime($row['expires_at']) < time()) return null;
    $data = json_decode($row['value'], true);
    return is_array($data) ? $data : null;
}

function cache_get_stale(string $key): ?array {
    $stmt = db()->prepare('SELECT value FROM cache WHERE cache_key=:key');
    $stmt->execute([':key'=>$key]);
    $value = $stmt->fetchColumn();
    if ($value === false) return null;
    $data = json_decode((string)$value, true);
    return is_array($data) ? $data : null;
}

function cache_set(string $key, $value, ?string $expiresAt): void {
    $now = now_iso();
    $stmt = db()->prepare('INSERT INTO cache (cache_key,value,expires_at,created_at,updated_at) VALUES (:k,:v,:e,:n,:n) ON CONFLICT(cache_key) DO UPDATE SET value=excluded.value, expires_at=excluded.expires_at, updated_at=excluded.updated_at');
    $stmt->execute([':k'=>$key, ':v'=>json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':e'=>$expiresAt, ':n'=>$now]);
}

/**
 * Liefert Daten einer Fremd-API aus dem Cache und erneuert sie bei Bedarf.
 * $fetch gibt [Daten, Ablaufzeit] oder null bei einem Fehler zurück.
 *
 * Normalerweise erneuert scripts/refresh_cache.php den Cache. Web-Anfragen fragen nur selbst nach,
 * wenn Daten fehlen oder seit über 15 Minuten abgelaufen sind, und nach einem Fehler erst wieder nach 2 Minuten.
 */
function cached_source(string $key, callable $fetch): ?array {
    $stmt = db()->prepare('SELECT value, expires_at FROM cache WHERE cache_key=:key');
    $stmt->execute([':key'=>$key]);
    $row = $stmt->fetch();
    $stale = $row ? json_decode((string)$row['value'], true) : null;
    if (!is_array($stale)) $stale = null;
    if ($stale !== null) {
        $expires = empty($row['expires_at']) ? PHP_INT_MAX : (int)strtotime($row['expires_at']);
        if (is_web_request() && $expires !== PHP_INT_MAX) $expires += 900;
        if ($expires >= time()) return $stale;
    }
    if (is_web_request() && cache_get('fail:' . $key)) return $stale;
    $result = $fetch();
    if ($result === null) {
        cache_set('fail:' . $key, ['failed_at'=>now_iso()], (new DateTimeImmutable('+2 minutes'))->format(DateTimeInterface::ATOM));
        return $stale;
    }
    cache_set($key, $result[0], $result[1]);
    db()->prepare('DELETE FROM cache WHERE cache_key=:key')->execute([':key'=>'fail:' . $key]);
    return $result[0];
}
