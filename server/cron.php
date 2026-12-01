<?php
declare(strict_types=1);
/*
 * Einmal pro Nacht per Cronjob auf dem Uberspace (siehe README):
 *   - Datenbank sichern (backup.php), vor dem Aufräumen
 *   - Papierkorb: älter als TRASH_DAYS endgültig löschen
 *   - Dateien bei Bunny löschen, auf die keine Datei mehr zeigt
 *   - offene Uploads nach 9 Tagen verwerfen (Bunny verwirft sie nach 10)
 *
 * Ausgabe nur, wenn etwas im Papierkorb in TRASH_WARN_DAYS Tagen
 * endgültig gelöscht wird, oder bei einem Fehler (stderr). Cron schickt jede
 * Ausgabe per MAILTO, ohne Ausgabe kommt keine Mail.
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

trash_purge(null, (int)config()['TRASH_DAYS']);
files_gc_blobs('s3_delete', 5000);
uploads_expire(9);

const TRASH_WARN_DAYS = 3;
// Nur das 24-Stunden-Fenster genau TRASH_WARN_DAYS Tage vor dem Löschen. So steht
// jeder Eintrag in genau einer Mail. Auf die volle Stunde gerundet, damit die
// Fenster der Nächte (Cron immer zur selben Minute) lückenlos aneinander liegen.
$hour    = intdiv(time(), 3600) * 3600;
$winFrom = $hour + (TRASH_WARN_DAYS - 1) * 86400;
$winTo   = $hour + TRASH_WARN_DAYS * 86400;
$soon    = array_filter(trash_list(), fn($n) => strtotime($n['purgeAt']) > $winFrom && strtotime($n['purgeAt']) <= $winTo);
if ($soon) {
    echo 'Transfer: ', count($soon) === 1 ? '1 Eintrag im Papierkorb wird' : count($soon) . ' Einträge im Papierkorb werden',
        ' in ', TRASH_WARN_DAYS, " Tagen endgültig gelöscht.\n\n";
    foreach (array_reverse($soon) as $n) {
        $from = $n['from'] === '' ? '' : ' (aus ' . $n['from'] . ')';
        echo '- ', $n['kind'] === 'folder' ? 'Ordner' : 'Datei', ' „', $n['name'], '“', $from,
            ', wird am ', date('d.m.Y', strtotime($n['purgeAt'])), " gelöscht\n";
    }
    echo "\nWiederherstellen: https://transfer.maxlamm.de/admin#/papierkorb\n";
}
exit($failed ? 1 : 0);
