<?php
declare(strict_types=1);
/*
 * Einmal pro Nacht per Cronjob auf dem Uberspace (siehe README):
 *   - Datenbank sichern (backup.php), vor dem Aufräumen
 *   - Papierkorb: älter als TRASH_DAYS endgültig löschen
 *   - Dateien bei Bunny löschen, auf die keine Datei mehr zeigt
 *   - offene Uploads nach 9 Tagen verwerfen (Bunny verwirft sie nach 10)
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/core.php';
require __DIR__ . '/db.php';
require __DIR__ . '/s3.php';
require __DIR__ . '/cdn.php';
require __DIR__ . '/files.php';
require __DIR__ . '/uploads.php';
require __DIR__ . '/backup.php';

// Eigener try/catch: Ein Fehler beim Sichern hält das Aufräumen nicht auf,
// endet aber mit Exit-Code 1 und einer Zeile auf stderr.
$failed = false;
try {
    backup_run();
} catch (Throwable $e) {
    fwrite(STDERR, now_iso() . ' Sicherung fehlgeschlagen: ' . $e->getMessage() . "\n");
    $failed = true;
}

$purged  = trash_purge(null, (int)config()['TRASH_DAYS']);
$blobs   = files_gc_blobs('s3_delete', 5000);
$expired = uploads_expire(9);

if ($purged || $blobs || $expired) {
    echo now_iso(), " Papierkorb: $purged, Bunny-Dateien gelöscht: $blobs, Uploads verworfen: $expired\n";
}
exit($failed ? 1 : 0);
