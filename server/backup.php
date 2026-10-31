<?php
declare(strict_types=1);
/*
 * Nächtliche Sicherung der SQLite-Datenbank, aufgerufen aus cron.php.
 *
 *   - SQLite3::backup() statt copy(): Die Datenbank läuft im WAL-Modus, eine
 *     Dateikopie kann bestätigte Daten verpassen.
 *   - Erst unter einem temporären Namen schreiben, dann integrity_check, dann
 *     umbenennen. Eine kaputte Sicherung verdrängt so nie eine gute.
 *   - Ablage: BACKUP_DIR (Standard: <Ordner von DB_PATH>/backups), eine Datei
 *     pro Tag, BACKUP_KEEP Generationen (Standard 14).
 *   - Optional (BACKUP_TO_STORAGE): Kopie in die Storage Zone unter db/,
 *     ebenfalls BACKUP_KEEP Generationen. files_gc_blobs() löscht nur Keys
 *     aus der Tabelle blobs, db/ fasst es nicht an.
 */

const BACKUP_PATTERN = '/^transfer-\d{4}-\d{2}-\d{2}\.sqlite$/';
const BACKUP_PREFIX  = 'db/';

function backup_dir(): string {
    $c = config();
    return rtrim($c['BACKUP_DIR'] ?? dirname($c['DB_PATH']) . '/backups', '/');
}

function backup_keep(): int {
    return max(1, (int)(config()['BACKUP_KEEP'] ?? 14));
}

/** Schreibt die Sicherung für $day (YYYY-MM-DD) und gibt den Pfad zurück. */
function backup_create(string $dir, string $day): string {
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $final = "$dir/transfer-$day.sqlite";
    $tmp   = "$dir/.transfer-$day.sqlite.tmp";
    if (is_file($tmp)) {
        unlink($tmp);
    }
    $dest = new SQLite3($tmp);
    try {
        if (!db()->backup($dest)) {
            throw new RuntimeException('SQLite3::backup() fehlgeschlagen');
        }
        $check = (string)$dest->querySingle('PRAGMA integrity_check');
        if ($check !== 'ok') {
            throw new RuntimeException("integrity_check: $check");
        }
        // Die Kopie erbt den WAL-Modus. Für eine einzelne Datei ohne -wal/-shm zurückstellen.
        $dest->exec('PRAGMA journal_mode = DELETE;');
    } catch (Throwable $e) {
        $dest->close();
        @unlink($tmp);
        throw $e;
    }
    $dest->close();
    if (!chmod($tmp, 0600) || !rename($tmp, $final)) {
        @unlink($tmp);
        throw new RuntimeException("Sicherung nicht abgelegt: $final");
    }
    return $final;
}

/** Behält die $keep neuesten Sicherungen in $dir, gibt die Zahl der gelöschten zurück. */
function backup_prune(string $dir, int $keep): int {
    $files = array_values(array_filter(scandir($dir) ?: [], fn($f) => preg_match(BACKUP_PATTERN, $f)));
    rsort($files);   // Datum im Namen, also neueste zuerst
    $gone = 0;
    foreach (array_slice($files, $keep) as $f) {
        if (unlink("$dir/$f")) {
            $gone++;
        }
    }
    return $gone;
}

/**
 * Lädt die Sicherung nach db/ und behält dort $keep Generationen.
 * $put(key, body), $list(prefix) → [['key' => …], …], $delete(key).
 */
function backup_upload(string $path, int $keep, callable $put, callable $list, callable $delete): int {
    $put(BACKUP_PREFIX . basename($path), (string)file_get_contents($path));
    $keys = array_values(array_filter(array_column($list(BACKUP_PREFIX), 'key'),
        fn($k) => preg_match(BACKUP_PATTERN, substr($k, strlen(BACKUP_PREFIX)))));
    rsort($keys);
    $gone = 0;
    foreach (array_slice($keys, $keep) as $k) {
        $delete($k);
        $gone++;
    }
    return $gone;
}

/** Ein Durchlauf für cron.php. Gibt eine Zeile für das Protokoll zurück. */
function backup_run(): string {
    $dir  = backup_dir();
    $keep = backup_keep();
    $path = backup_create($dir, gmdate('Y-m-d'));
    $line = 'Sicherung: ' . basename($path) . ', ' . round(filesize($path) / 1024) . ' KB';
    $gone = backup_prune($dir, $keep);
    if ($gone) {
        $line .= ", $gone alte gelöscht";
    }
    if (config()['BACKUP_TO_STORAGE'] ?? false) {
        $remoteGone = backup_upload($path, $keep,
            fn(string $k, string $b) => s3_request('PUT', $k, [], $b, ['content-type' => 'application/octet-stream']),
            's3_list', 's3_delete');
        $line .= ', Kopie in der Storage Zone' . ($remoteGone ? ", $remoteGone alte dort gelöscht" : '');
    }
    return $line;
}
