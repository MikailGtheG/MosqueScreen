<?php

declare(strict_types=1);
require_once __DIR__ . '/../lib.php';

function ok(string $msg): void { echo "[OK] $msg\n"; }
function fail_msg(string $msg): never { fwrite(STDERR, "[FAIL] $msg\n"); exit(1); }
function assert_true(bool $cond, string $msg): void { if (!$cond) fail_msg($msg); ok($msg); }

$db = db();
$now = now_iso();
$prefix = 'validation-' . bin2hex(random_bytes(3));
$email = $prefix . '@example.test';

try {
    $db->beginTransaction();
    $stmt = $db->prepare('INSERT INTO clients (name,slug,location_id,weather_city,weather_api_key,ticker_text,is_active,content_version,created_at,updated_at) VALUES (:name,:slug,11007,\'Duisburg,DE\',NULL,\'\',1,1,:now,:now)');
    $stmt->execute([':name'=>'Validation Client A', ':slug'=>$prefix.'-a', ':now'=>$now]);
    $clientA = (int)$db->lastInsertId();
    $stmt->execute([':name'=>'Validation Client B', ':slug'=>$prefix.'-b', ':now'=>$now]);
    $clientB = (int)$db->lastInsertId();

    $db->prepare('INSERT INTO users (email,username,password_hash,role,is_active,created_at,updated_at) VALUES (:email,:email,:hash,\'client_admin\',1,:now,:now)')
        ->execute([':email'=>$email, ':hash'=>password_hash('validation123', PASSWORD_DEFAULT), ':now'=>$now]);
    $userId = (int)$db->lastInsertId();
    $db->commit();

    ok("Testdaten erstellt: user=$userId, clientA=$clientA, clientB=$clientB");

    $ids = replace_user_clients($userId, [$clientA]);
    assert_true($ids === [$clientA], 'Client A wird gespeichert');
    assert_true(user_can_access_client(find_user_by_id($userId), $clientA), 'Benutzer hat Zugriff auf Client A');
    assert_true(!user_can_access_client(find_user_by_id($userId), $clientB), 'Benutzer hat keinen Zugriff auf Client B');

    $ids = replace_user_clients($userId, []);
    assert_true($ids === [], 'Zuweisungen können entfernt werden');
    assert_true(!user_can_access_client(find_user_by_id($userId), $clientA), 'Nach Entfernen kein Zugriff auf Client A');

    $ids = replace_user_clients($userId, [$clientA, $clientB, $clientA]);
    sort($ids);
    assert_true($ids === [$clientA, $clientB], 'Mehrfachauswahl speichert beide Clients eindeutig');

    $stmt = $db->prepare('SELECT COUNT(*) FROM user_clients WHERE user_id=:u');
    $stmt->execute([':u'=>$userId]);
    assert_true((int)$stmt->fetchColumn() === 2, 'SQLite enthält exakt zwei user_clients-Zeilen');

    $ids = remove_user_client($userId, $clientA);
    assert_true($ids === [$clientB], 'Ein einzelner Client kann entfernt werden');

    add_user_client($userId, $clientA);
    $ids = client_ids_for_user($userId);
    sort($ids);
    assert_true($ids === [$clientA, $clientB], 'POST assign-client/add_user_client funktioniert');

    $db->beginTransaction();
    $db->prepare('DELETE FROM users WHERE id=:id')->execute([':id'=>$userId]);
    $stmt = $db->prepare('SELECT COUNT(*) FROM user_clients WHERE user_id=:u');
    $stmt->execute([':u'=>$userId]);
    assert_true((int)$stmt->fetchColumn() === 0, 'ON DELETE CASCADE entfernt user_clients nach User-Löschung');
    $db->prepare('DELETE FROM clients WHERE id IN (:a,:b)')->execute([':a'=>$clientA, ':b'=>$clientB]);
    $db->commit();

    ok('Validierung erfolgreich abgeschlossen.');
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    fail_msg($e->getMessage());
}
