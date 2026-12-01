<?php
declare(strict_types=1);

/*
 * SQLite. Die Datei liegt AUSSERHALB des DocumentRoots (DB_PATH in
 * config.php), sonst wäre sie samt Passwort-Hashes herunterladbar.
 *
 * Datenmodell:
 *   blobs   eine Datei bei Bunny (unveränderlicher Key f/<zufall>-<name>)
 *   nodes   Ordner und Dateien als Baum. Eine Datei zeigt auf einen Blob,
 *           mehrere Dateien dürfen denselben Blob teilen (Kopie). Ein Blob
 *           ohne Datei wird bei Bunny gelöscht (files_gc_blobs).
 *   uploads offene Multipart-Uploads
 *   shares, share_items  Links zum Herunterladen und was sie freigeben
 *   requests             Upload-Seiten für Externe, je ein Zielordner
 *   previews             Vorschaubild je Blob
 *
 * Papierkorb: trashed_at sitzt nur am obersten gelöschten Knoten. Alles
 * darunter gilt über den Vorfahren als gelöscht.
 */

const DB_SCHEMA = <<<'SQL'
CREATE TABLE IF NOT EXISTS blobs (
    id         INTEGER PRIMARY KEY,
    key        TEXT UNIQUE NOT NULL,
    size       INTEGER NOT NULL,
    mime       TEXT NOT NULL,
    created_at TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS nodes (
    id         INTEGER PRIMARY KEY,
    parent_id  INTEGER REFERENCES nodes(id),
    kind       TEXT NOT NULL CHECK (kind IN ('folder', 'file')),
    name       TEXT NOT NULL,
    blob_id    INTEGER REFERENCES blobs(id),
    size       INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    trashed_at TEXT
);
CREATE INDEX IF NOT EXISTS nodes_parent ON nodes(parent_id);
CREATE INDEX IF NOT EXISTS nodes_blob ON nodes(blob_id);
CREATE INDEX IF NOT EXISTS nodes_trashed ON nodes(trashed_at) WHERE trashed_at IS NOT NULL;
-- Ein Name pro Ordner. Gelöschte oberste Knoten zählen nicht, damit der
-- Name sofort wieder frei ist.
CREATE UNIQUE INDEX IF NOT EXISTS nodes_unique_name
    ON nodes(COALESCE(parent_id, 0), name COLLATE NOCASE) WHERE trashed_at IS NULL;

CREATE TABLE IF NOT EXISTS uploads (
    id          INTEGER PRIMARY KEY,
    key         TEXT UNIQUE NOT NULL,
    upload_id   TEXT NOT NULL,
    parent_id   INTEGER,
    rel_path    TEXT NOT NULL,
    size        INTEGER NOT NULL,
    mime        TEXT NOT NULL,
    part_size   INTEGER NOT NULL,
    fingerprint TEXT NOT NULL,
    source      TEXT NOT NULL DEFAULT 'admin',
    created_at  TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS uploads_fp ON uploads(fingerprint);

-- Vorschaubild je Blob (siehe previews.php). width/height/duration gehören
-- zur Originaldatei, nicht zum Vorschaubild.
CREATE TABLE IF NOT EXISTS previews (
    blob_id    INTEGER PRIMARY KEY REFERENCES blobs(id) ON DELETE CASCADE,
    key        TEXT UNIQUE NOT NULL,
    width      INTEGER,
    height     INTEGER,
    duration   REAL,
    created_at TEXT NOT NULL
);

-- Links. Wird ein Knoten endgültig gelöscht, fällt er aus den Freigaben,
-- ein Upload-Link verschwindet mit seinem Ordner.
CREATE TABLE IF NOT EXISTS shares (
    id               INTEGER PRIMARY KEY,
    slug             TEXT UNIQUE NOT NULL,
    title            TEXT NOT NULL,
    note             TEXT NOT NULL DEFAULT '',
    password_hash    TEXT,
    password_version INTEGER NOT NULL DEFAULT 1,
    expires_at       TEXT,
    revoked_at       TEXT,
    download_count   INTEGER NOT NULL DEFAULT 0,
    last_download_at TEXT,
    view_count       INTEGER NOT NULL DEFAULT 0,
    last_view_at     TEXT,
    created_at       TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS share_items (
    share_id INTEGER NOT NULL REFERENCES shares(id) ON DELETE CASCADE,
    node_id  INTEGER NOT NULL REFERENCES nodes(id) ON DELETE CASCADE,
    PRIMARY KEY (share_id, node_id)
);
CREATE INDEX IF NOT EXISTS share_items_node ON share_items(node_id);

CREATE TABLE IF NOT EXISTS requests (
    id               INTEGER PRIMARY KEY,
    slug             TEXT UNIQUE NOT NULL,
    folder_id        INTEGER NOT NULL REFERENCES nodes(id) ON DELETE CASCADE,
    title            TEXT NOT NULL,
    note             TEXT NOT NULL DEFAULT '',
    password_hash    TEXT,
    password_version INTEGER NOT NULL DEFAULT 1,
    expires_at       TEXT,
    revoked_at       TEXT,
    max_bytes        INTEGER,
    upload_count     INTEGER NOT NULL DEFAULT 0,
    upload_bytes     INTEGER NOT NULL DEFAULT 0,
    last_upload_at   TEXT,
    view_count       INTEGER NOT NULL DEFAULT 0,
    last_view_at     TEXT,
    created_at       TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS requests_folder ON requests(folder_id);

CREATE TABLE IF NOT EXISTS rate_limit (
    bucket       TEXT NOT NULL,
    window_start INTEGER NOT NULL,
    count        INTEGER NOT NULL,
    PRIMARY KEY (bucket, window_start)
);

-- Zuletzt angenommener TOTP-Zeitschritt (totp.php). Ein Code gilt nur einmal.
CREATE TABLE IF NOT EXISTS totp_state (
    id        INTEGER PRIMARY KEY CHECK (id = 1),
    last_step INTEGER NOT NULL
);
SQL;

function db(): SQLite3 {
    static $conn = null;
    if ($conn === null) {
        $path = config()['DB_PATH'];
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        $conn = new SQLite3($path);
        $conn->enableExceptions(true);
        $conn->busyTimeout(10000);
        $conn->exec('PRAGMA journal_mode = WAL;');
        $conn->exec('PRAGMA foreign_keys = ON;');
        $conn->exec(DB_SCHEMA);
        db_migrate($conn);
    }
    return $conn;
}

/**
 * Spalten, die nach dem ersten Deploy dazukamen. CREATE TABLE IF NOT EXISTS
 * ergänzt sie in einer bestehenden Datenbank nicht, deshalb hier per ALTER.
 */
const DB_ADDED_COLUMNS = [
    'shares'   => ['view_count' => 'INTEGER NOT NULL DEFAULT 0', 'last_view_at' => 'TEXT'],
    'requests' => ['view_count' => 'INTEGER NOT NULL DEFAULT 0', 'last_view_at' => 'TEXT'],
];

function db_migrate(SQLite3 $conn): void {
    foreach (DB_ADDED_COLUMNS as $table => $cols) {
        $have = [];
        $res = $conn->query("PRAGMA table_info($table)");
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $have[$row['name']] = true;
        }
        foreach ($cols as $name => $def) {
            if (!isset($have[$name])) {
                $conn->exec("ALTER TABLE $table ADD COLUMN $name $def");
            }
        }
    }
}

function db_bind(SQLite3Stmt $stmt, array $params): SQLite3Stmt {
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, match (true) {
            is_int($v)  => SQLITE3_INTEGER,
            $v === null => SQLITE3_NULL,
            default     => SQLITE3_TEXT,
        });
    }
    return $stmt;
}

function db_one(string $sql, array $params = []): ?array {
    $row = db_bind(db()->prepare($sql), $params)->execute()->fetchArray(SQLITE3_ASSOC);
    return $row === false ? null : $row;
}

function db_all(string $sql, array $params = []): array {
    $res = db_bind(db()->prepare($sql), $params)->execute();
    $out = [];
    while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
        $out[] = $row;
    }
    return $out;
}

function db_run(string $sql, array $params = []): void {
    db_bind(db()->prepare($sql), $params)->execute();
}

function db_insert(string $sql, array $params = []): int {
    db_run($sql, $params);
    return db()->lastInsertRowID();
}

/**
 * Führt $fn in einer Schreib-Transaktion aus. IMMEDIATE holt die Sperre
 * sofort, damit parallele Uploads beim Anlegen von Ordnern nicht beide
 * „gibt es noch nicht“ sehen.
 */
function db_tx(callable $fn): mixed {
    db()->exec('BEGIN IMMEDIATE');
    try {
        $out = $fn();
        db()->exec('COMMIT');
        return $out;
    } catch (Throwable $e) {
        db()->exec('ROLLBACK');
        throw $e;
    }
}

function now_iso(): string {
    return gmdate('Y-m-d\TH:i:s\Z');
}
