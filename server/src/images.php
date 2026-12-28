<?php

declare(strict_types=1);

const MAX_IMAGE_BYTES = 5_000_000;
const MAX_IMAGES_PER_CLIENT = 20;

/** Bilder eines Clients ohne die Bilddaten. */
function images_for_client(int $clientId): array {
    $stmt = db()->prepare('SELECT id,hash,active,until FROM client_images WHERE client_id=:id ORDER BY id DESC');
    $stmt->execute([':id'=>$clientId]);
    return array_map(fn($row) => [
        'id'=>(int)$row['id'], 'hash'=>$row['hash'], 'active'=>(bool)$row['active'],
        'until'=>$row['until'] === null ? null : (int)$row['until'] * 1000,
        'until_local'=>$row['until'] === null ? '' : date('Y-m-d\TH:i', (int)$row['until']),
        'expired'=>$row['until'] !== null && (int)$row['until'] <= time(),
    ], $stmt->fetchAll());
}

/** Bilder für das Display. Die Endzeit prüft es selbst, damit sie auch ohne Verbindung gilt. */
function display_images(int $clientId): array {
    $active = array_filter(images_for_client($clientId), fn($image) => $image['active'] && !$image['expired']);
    return array_map(fn($image) => ['hash'=>$image['hash'], 'until'=>$image['until']], array_values($active));
}

function find_image_or_fail(int $id): array {
    $stmt = db()->prepare('SELECT id,client_id FROM client_images WHERE id=:id');
    $stmt->execute([':id'=>$id]);
    return $stmt->fetch() ?: fail(404, 'image_not_found');
}

function add_image(int $clientId, string $data): void {
    if (strlen($data) > MAX_IMAGE_BYTES) fail(413, 'image_too_large', 'Das Bild ist zu groß.');
    $mime = @getimagesizefromstring($data)['mime'] ?? '';
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) fail(422, 'validation_error', 'Bitte ein Bild als JPG, PNG oder WebP hochladen.');
    if (count(images_for_client($clientId)) >= MAX_IMAGES_PER_CLIENT) fail(422, 'validation_error', 'Mehr als ' . MAX_IMAGES_PER_CLIENT . ' Bilder gehen nicht. Bitte zuerst ein altes löschen.');
    $stmt = db()->prepare('INSERT INTO client_images (client_id,hash,mime,data) VALUES (:client,:hash,:mime,:data)');
    $stmt->bindValue(':client', $clientId, PDO::PARAM_INT);
    $stmt->bindValue(':hash', hash('sha256', $data));
    $stmt->bindValue(':mime', $mime);
    $stmt->bindValue(':data', $data, PDO::PARAM_LOB);
    unique_or_fail(fn() => $stmt->execute(), 'Dieses Bild ist schon hochgeladen.');
}

/** Ändert Haken und Endzeit. Eine leere Endzeit zeigt das Bild, bis der Haken entfernt wird. */
function update_image(array $image, array $input): void {
    if (array_key_exists('until_local', $input)) {
        $until = null;
        if ((string)$input['until_local'] !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', (string)$input['until_local']) ?: fail(422, 'validation_error', 'Die Endzeit ist ungültig.');
            $until = $date->getTimestamp();
            if ($until <= time()) fail(422, 'validation_error', 'Die Endzeit liegt in der Vergangenheit.');
        }
        db()->prepare('UPDATE client_images SET until=:until WHERE id=:id')->execute([':until'=>$until, ':id'=>$image['id']]);
    }
    if (array_key_exists('active', $input)) {
        // Wieder angehakt: Eine abgelaufene Endzeit würde das Bild sofort wieder ausblenden.
        db()->prepare('UPDATE client_images SET active=:active, until=CASE WHEN until<=:now THEN NULL ELSE until END WHERE id=:id')
            ->execute([':active'=>(int)!empty($input['active']), ':now'=>time(), ':id'=>$image['id']]);
    }
    bump_client_version((int)$image['client_id']);
}

function delete_image(array $image): void {
    db()->prepare('DELETE FROM client_images WHERE id=:id')->execute([':id'=>$image['id']]);
    bump_client_version((int)$image['client_id']);
}

function send_image(int $clientId, string $hash): never {
    $stmt = db()->prepare('SELECT mime,data FROM client_images WHERE client_id=:id AND hash=:hash');
    $stmt->execute([':id'=>$clientId, ':hash'=>$hash]);
    $image = $stmt->fetch() ?: fail(404, 'image_not_found');
    header('Content-Type: ' . $image['mime']);
    header('X-Content-Type-Options: nosniff');
    // Die Adresse enthält die Prüfsumme, der Inhalt ändert sich also nie.
    header('Cache-Control: public, max-age=31536000, immutable');
    echo $image['data'];
    exit;
}
