<?php

declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

function ok(string $msg): void { echo "[OK] $msg\n"; }
function fail_msg(string $msg): never { fwrite(STDERR, "[FAIL] $msg\n"); exit(1); }
function assert_true(bool $cond, string $msg): void { if (!$cond) fail_msg($msg); ok($msg); }

$db = db();
$now = now_iso();
$prefix = 'content-' . bin2hex(random_bytes(3));
$email = $prefix . '@example.test';

try {
    $db->beginTransaction();
    $stmt = $db->prepare('INSERT INTO clients (name,slug,location_id,weather_city,weather_api_key,ticker_text,announcement_text,announcement_active,is_active,content_version,created_at,updated_at) VALUES (:name,:slug,11007,\'Duisburg,DE\',NULL,\'\',\'\',0,1,1,:now,:now)');
    $stmt->execute([':name'=>'Content Client A', ':slug'=>$prefix.'-a', ':now'=>$now]);
    $clientA = (int)$db->lastInsertId();
    $stmt->execute([':name'=>'Content Client B', ':slug'=>$prefix.'-b', ':now'=>$now]);
    $clientB = (int)$db->lastInsertId();
    $db->prepare('INSERT INTO users (email,username,password_hash,role,is_active,created_at,updated_at) VALUES (:email,:email,:hash,\'client_admin\',1,:now,:now)')
        ->execute([':email'=>$email, ':hash'=>password_hash('validation123', PASSWORD_DEFAULT), ':now'=>$now]);
    $userId = (int)$db->lastInsertId();
    $db->commit();

    replace_user_clients($userId, [$clientA]);
    $user = find_user_by_id($userId);
    assert_true(user_can_access_client($user, $clientA), 'Client-Admin hat Zugriff auf Client A');
    assert_true(!user_can_access_client($user, $clientB), 'Client-Admin hat keinen Zugriff auf Client B');

    $content = update_client_content($clientA, [
        'ticker_text'=>'Validierter Lauftext',
        'announcement_text'=>'Validierte Ankündigung',
        'announcement_active'=>true,
    ]);
    assert_true($content['ticker_text'] === 'Validierter Lauftext', 'Lauftext wird gespeichert');
    assert_true($content['announcement_text'] === 'Validierte Ankündigung', 'Ankündigung wird gespeichert');
    assert_true($content['announcement_active'] === true, 'Ankündigung aktiv wird gespeichert');

    $payload = display_payload_for_client(find_client_by_id($clientA));
    assert_true($payload['ticker_text'] === 'Validierter Lauftext', 'Display-Payload enthält Lauftext');
    assert_true($payload['announcement_text'] === 'Validierte Ankündigung', 'Display-Payload enthält einfache Ankündigung');
    assert_true((int)$payload['announcement_active'] === 1, 'Display-Payload enthält aktiven Status');

    update_client_content($clientA, ['announcement_active'=>false]);
    $payload = display_payload_for_client(find_client_by_id($clientA));
    assert_true((int)$payload['announcement_active'] === 0, 'Inaktive Ankündigung wird in Display-Payload markiert');

    $db->beginTransaction();
    $db->prepare('DELETE FROM users WHERE id=:id')->execute([':id'=>$userId]);
    $db->prepare('DELETE FROM clients WHERE id IN (:a,:b)')->execute([':a'=>$clientA, ':b'=>$clientB]);
    $db->commit();

    ok('Content-Validierung erfolgreich abgeschlossen.');
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fail_msg($e->getMessage());
}
