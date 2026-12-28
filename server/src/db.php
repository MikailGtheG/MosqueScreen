<?php

declare(strict_types=1);

const SCHEMA_VERSION = 3;

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dir = dirname(db_path());
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $db = new PDO('sqlite:' . db_path());
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA foreign_keys = ON');

    // Im Normalbetrieb zwei Lesezugriffe, geschrieben wird nur bei Bedarf.
    if (schema_version($db) < SCHEMA_VERSION) {
        in_write_transaction($db, function () use ($db) {
            if (schema_version($db) < 1) migrate_to_1($db);
            if (schema_version($db) < 2) migrate_to_2($db);
            if (schema_version($db) < 3) migrate_to_3($db);
        });
    }
    if (!has_active_super_admin($db)) {
        in_write_transaction($db, function () use ($db) { ensure_super_admin($db); });
    }
    return $pdo = $db;
}

function schema_version(PDO $db): int { return (int)$db->query('PRAGMA user_version')->fetchColumn(); }

function in_write_transaction(PDO $db, callable $work): void {
    $db->exec('BEGIN IMMEDIATE');
    try { $work(); $db->exec('COMMIT'); }
    catch (Throwable $e) { $db->exec('ROLLBACK'); throw $e; }
}

function column_exists(PDO $db, string $table, string $column): bool {
    return in_array($column, array_column($db->query("PRAGMA table_info($table)")->fetchAll(), 'name'), true);
}

function table_exists(PDO $db, string $table): bool {
    $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=:name");
    $stmt->execute([':name'=>$table]);
    return (bool)$stmt->fetchColumn();
}

function add_missing_columns(PDO $db, string $table, array $columns): void {
    foreach ($columns as $name => $definition) {
        if (!column_exists($db, $table, $name)) $db->exec("ALTER TABLE $table ADD COLUMN $name $definition");
    }
}

/** Legt eine neue Datenbank an oder hebt eine Datenbank ohne Versionsnummer auf Version 1. */
function migrate_to_1(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT UNIQUE,
        username TEXT UNIQUE,
        password_hash TEXT NOT NULL,
        role TEXT NOT NULL DEFAULT 'client_admin',
        is_active INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
    $db->exec("CREATE TABLE IF NOT EXISTS clients (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        name TEXT NOT NULL,
        slug TEXT UNIQUE NOT NULL,
        location_id INTEGER NOT NULL,
        weather_city TEXT NOT NULL,
        weather_api_key TEXT NULL,
        ticker_text TEXT NOT NULL DEFAULT '',
        announcement_text TEXT NOT NULL DEFAULT '',
        announcement_active INTEGER NOT NULL DEFAULT 0,
        display_title_top TEXT NOT NULL DEFAULT '',
        display_title_bottom TEXT NOT NULL DEFAULT '',
        is_active INTEGER NOT NULL DEFAULT 1,
        content_version INTEGER NOT NULL DEFAULT 1,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");
    $db->exec('CREATE TABLE IF NOT EXISTS user_clients (
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        client_id INTEGER NOT NULL REFERENCES clients(id) ON DELETE CASCADE,
        PRIMARY KEY (user_id, client_id)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS cache (
        cache_key TEXT PRIMARY KEY,
        value TEXT NOT NULL,
        expires_at TEXT NULL,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS sessions (
        token TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        expires_at TEXT NOT NULL,
        created_at TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS client_themes (
        client_id INTEGER PRIMARY KEY REFERENCES clients(id) ON DELETE CASCADE,
        theme_json TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS login_attempts (bucket TEXT NOT NULL, attempted_at INTEGER NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS login_attempts_bucket ON login_attempts (bucket, attempted_at)');

    // Bestehende Datenbanken aus früheren Versionen
    add_missing_columns($db, 'users', ['email'=>'TEXT', 'role'=>"TEXT NOT NULL DEFAULT 'client_admin'", 'is_active'=>'INTEGER NOT NULL DEFAULT 1', 'created_at'=>'TEXT', 'updated_at'=>'TEXT']);
    add_missing_columns($db, 'clients', ['announcement_text'=>"TEXT NOT NULL DEFAULT ''", 'announcement_active'=>'INTEGER NOT NULL DEFAULT 0', 'display_title_top'=>"TEXT NOT NULL DEFAULT ''", 'display_title_bottom'=>"TEXT NOT NULL DEFAULT ''"]);
    $db->exec("UPDATE users SET email=username WHERE (email IS NULL OR email='') AND username IS NOT NULL");
    $db->exec("UPDATE users SET role='client_admin' WHERE role='admin'");
    import_old_announcements($db);
    // Sitzungen liegen ab jetzt nur noch als Hash in der Datenbank, bestehende Anmeldungen bleiben gültig.
    foreach ($db->query('SELECT token FROM sessions')->fetchAll(PDO::FETCH_COLUMN) as $token) {
        $db->prepare('UPDATE sessions SET token=:hash WHERE token=:token')->execute([':hash'=>hash('sha256', $token), ':token'=>$token]);
    }
    // Gebetszeiten neu holen, weil sie jetzt das Hidschri-Datum enthalten. Alte Daten bleiben als Reserve.
    $db->exec("UPDATE cache SET expires_at='2000-01-01T00:00:00+00:00' WHERE cache_key LIKE 'prayer_batch:%'");
    $db->exec("DELETE FROM cache WHERE cache_key LIKE 'hijri:%' OR cache_key LIKE 'fail:%'");

    if (!$db->query('SELECT 1 FROM clients LIMIT 1')->fetchColumn()) {
        $db->prepare('INSERT INTO clients (name,slug,location_id,weather_city,ticker_text,display_title_top,created_at,updated_at) VALUES (:name,:slug,:loc,:city,:name,:name,:now,:now)')
            ->execute([':name'=>APP_NAME, ':slug'=>DEFAULT_CLIENT_SLUG, ':loc'=>default_location_id(), ':city'=>default_weather_city(), ':now'=>now_iso()]);
    }
    $db->exec('PRAGMA user_version = 1');
}

/** Geräte für das Fernupdate. */
function migrate_to_2(PDO $db): void {
    $db->exec("CREATE TABLE devices (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_hash TEXT UNIQUE NOT NULL,
        name TEXT NOT NULL,
        client_slug TEXT NOT NULL,
        approved INTEGER NOT NULL DEFAULT 0,
        version TEXT NOT NULL,
        status TEXT NOT NULL,
        message TEXT NOT NULL DEFAULT '',
        target_version TEXT NULL,
        install_now INTEGER NOT NULL DEFAULT 0,
        approval INTEGER NOT NULL DEFAULT 0,
        last_seen TEXT NOT NULL
    )");
    $db->exec('PRAGMA user_version = 2');
}

/** Bilder im Vollbild. */
function migrate_to_3(PDO $db): void {
    $db->exec('CREATE TABLE client_images (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        client_id INTEGER NOT NULL REFERENCES clients(id) ON DELETE CASCADE,
        hash TEXT NOT NULL,
        mime TEXT NOT NULL,
        active INTEGER NOT NULL DEFAULT 0,
        until INTEGER NULL,
        data BLOB NOT NULL,
        UNIQUE (client_id, hash)
    )');
    add_missing_columns($db, 'clients', ['images_mix'=>'INTEGER NOT NULL DEFAULT 0']);
    $db->exec('PRAGMA user_version = 3');
}

/** Übernimmt den Text aus der früheren Tabelle announcements. Die Tabelle selbst bleibt unangetastet. */
function import_old_announcements(PDO $db): void {
    if (!table_exists($db, 'announcements') || !column_exists($db, 'announcements', 'client_id')) return;
    foreach ($db->query("SELECT id FROM clients WHERE trim(announcement_text)=''")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $stmt = $db->prepare('SELECT body, is_active FROM announcements WHERE client_id=:id ORDER BY is_active DESC, sort_order ASC, id DESC LIMIT 1');
        $stmt->execute([':id'=>$id]);
        $old = $stmt->fetch();
        if ($old && trim((string)$old['body']) !== '') {
            $db->prepare('UPDATE clients SET announcement_text=:body, announcement_active=:active WHERE id=:id')
                ->execute([':body'=>$old['body'], ':active'=>(int)$old['is_active'], ':id'=>$id]);
        }
    }
}

function has_active_super_admin(PDO $db): bool {
    return (bool)$db->query("SELECT 1 FROM users WHERE role='super_admin' AND is_active=1 LIMIT 1")->fetchColumn();
}

/** Ohne aktiven Super-Admin wird der aus ADMIN_EMAIL/ADMIN_PASSWORD angelegt oder wiederhergestellt. */
function ensure_super_admin(PDO $db): void {
    if (has_active_super_admin($db)) return;
    $email = admin_email();
    if ($email === '' || strlen(admin_password()) < 8) {
        error_log('Kein aktiver Super-Admin: ADMIN_EMAIL und ADMIN_PASSWORD (min. 8 Zeichen) setzen.');
        return;
    }
    $params = [':email'=>$email, ':hash'=>password_hash(admin_password(), PASSWORD_DEFAULT), ':now'=>now_iso()];
    $update = $db->prepare("UPDATE users SET password_hash=:hash, role='super_admin', is_active=1, updated_at=:now WHERE email=:email");
    $update->execute($params);
    if ($update->rowCount() === 0) {
        $db->prepare("INSERT INTO users (email,username,password_hash,role,is_active,created_at,updated_at) VALUES (:email,:email,:hash,'super_admin',1,:now,:now)")->execute($params);
    }
}
