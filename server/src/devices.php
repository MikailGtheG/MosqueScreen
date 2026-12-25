<?php

declare(strict_types=1);

const DEVICE_MAX_PENDING = 50;

/** Neueste veröffentlichte Version auf GitHub, sofern sie signiert ist. */
function latest_release(): ?string {
    $data = cached_source('release:latest', function (): ?array {
        $release = http_json(RELEASES_API_URL . '/' . env_string('UPDATE_REPO', 'MikailGtheG/MosqueScreen') . '/releases/latest');
        $version = ltrim((string)($release['tag_name'] ?? ''), 'v');
        if (!is_version($version) || !in_array('manifest.json.sig', array_column($release['assets'] ?? [], 'name'), true)) return null;
        return [['version'=>$version], (new DateTimeImmutable('+15 minutes'))->format(DateTimeInterface::ATOM)];
    });
    return $data['version'] ?? null;
}

function is_version(string $value): bool { return (bool)preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D', $value); }

/** Kurzer Code zum Vergleich zwischen Verwaltung und Raspberry Pi. */
function device_code(string $tokenHash): string { return strtoupper(substr($tokenHash, 0, 4) . '-' . substr($tokenHash, 4, 4)); }

function limited_text(mixed $value, int $max): string {
    $text = is_scalar($value) ? trim((string)$value) : '';
    return preg_match('/^.{0,' . $max . '}/us', $text, $m) ? $m[0] : '';
}

function device_array(array $d): array {
    return [
        'id'=>(int)$d['id'], 'name'=>$d['name'], 'code'=>device_code($d['token_hash']), 'client_slug'=>$d['client_slug'], 'client_name'=>$d['client_name'] ?? null,
        'approved'=>(bool)$d['approved'], 'version'=>$d['version'], 'status'=>$d['status'], 'message'=>$d['message'],
        'target_version'=>$d['target_version'], 'install_now'=>(bool)$d['install_now'], 'last_seen'=>$d['last_seen'],
    ];
}

function all_devices(): array {
    $sql = 'SELECT d.*, c.name AS client_name FROM devices d LEFT JOIN clients c ON c.slug=d.client_slug ORDER BY d.approved, c.name, d.name';
    return array_map('device_array', db()->query($sql)->fetchAll());
}

function find_device_or_fail(int $id): array {
    $stmt = db()->prepare('SELECT * FROM devices WHERE id=:id');
    $stmt->execute([':id'=>$id]);
    return $stmt->fetch() ?: fail(404, 'device_not_found');
}

/**
 * Regelmäßige Meldung eines Raspberry Pi. Das Token erzeugt der Pi selbst.
 * Unbekannte Geräte landen unbestätigt in der Liste und bekommen nie ein Update zugewiesen.
 */
function device_checkin(string $token, array $input): array {
    if (!preg_match('/^[0-9a-f]{64}$/D', $token)) fail(401, 'unauthorized');
    $client = active_client_or_fail(limited_text($input['client'] ?? '', 200));
    $hash = hash('sha256', $token);
    $version = is_version((string)($input['version'] ?? '')) ? (string)$input['version'] : '0.0.0';
    $status = ($input['status'] ?? '') === 'failed' ? 'failed' : 'ok';
    $params = [':hash'=>$hash, ':slug'=>$client['slug'], ':version'=>$version, ':status'=>$status, ':message'=>limited_text($input['message'] ?? '', 300), ':now'=>now_iso()];

    $update = db()->prepare('UPDATE devices SET client_slug=:slug, version=:version, status=:status, message=:message, last_seen=:now WHERE token_hash=:hash');
    $update->execute($params);
    if ($update->rowCount() === 0) {
        db()->prepare('DELETE FROM devices WHERE approved=0 AND last_seen < :old')->execute([':old'=>(new DateTimeImmutable('-7 days'))->format(DateTimeInterface::ATOM)]);
        if ((int)db()->query('SELECT COUNT(*) FROM devices WHERE approved=0')->fetchColumn() >= DEVICE_MAX_PENDING) fail(429, 'too_many_devices');
        db()->prepare('INSERT INTO devices (token_hash,name,client_slug,version,status,message,last_seen) VALUES (:hash,:name,:slug,:version,:status,:message,:now)')
            ->execute($params + [':name'=>limited_text($input['hostname'] ?? '', 80) ?: 'Raspberry Pi']);
    }
    // Erledigte Freigaben löschen, auch wenn der Pi inzwischen von Hand aktualisiert wurde.
    db()->prepare('UPDATE devices SET target_version=NULL, install_now=0 WHERE token_hash=:hash AND (target_version=:version OR (:status=\'failed\' AND approval=:approval))')
        ->execute([':hash'=>$hash, ':version'=>$version, ':status'=>$status, ':approval'=>(int)($input['approval'] ?? -1)]);

    $stmt = db()->prepare('SELECT * FROM devices WHERE token_hash=:hash');
    $stmt->execute([':hash'=>$hash]);
    $device = $stmt->fetch();
    $target = (int)$device['approved'] ? $device['target_version'] : null;
    return ['approved'=>(bool)$device['approved'], 'code'=>device_code($hash), 'target_version'=>$target, 'install_now'=>$target !== null && (bool)$device['install_now'], 'approval'=>(int)$device['approval']];
}

function update_device(array $device, array $input): void {
    $name = array_key_exists('name', $input) ? limited_text($input['name'], 80) : $device['name'];
    if ($name === '') fail(422, 'validation_error', 'Name ist erforderlich.');
    $approved = array_key_exists('approved', $input) ? (int)!empty($input['approved']) : (int)$device['approved'];
    $target = $device['target_version'];
    $now = (int)$device['install_now'];
    $approval = (int)$device['approval'];
    if (array_key_exists('target_version', $input)) {
        $target = $input['target_version'];
        if ($target !== null) {
            if (!is_string($target) || !is_version($target)) fail(422, 'validation_error', 'Ungültige Version.');
            if (!$approved) fail(422, 'validation_error', 'Bestätige zuerst das Gerät.');
            if (version_compare($target, $device['version'], '<=')) fail(422, 'validation_error', 'Das Gerät hat bereits diese oder eine neuere Version.');
        }
        $now = $target !== null ? (int)!empty($input['install_now']) : 0;
        $approval++;
    }
    db()->prepare('UPDATE devices SET name=:name, approved=:approved, target_version=:target, install_now=:now, approval=:approval WHERE id=:id')
        ->execute([':name'=>$name, ':approved'=>$approved, ':target'=>$target, ':now'=>$now, ':approval'=>$approval, ':id'=>(int)$device['id']]);
}
