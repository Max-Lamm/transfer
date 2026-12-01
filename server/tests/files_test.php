<?php
declare(strict_types=1);
/*
 * Dateilogik gegen eine frische SQLite-Datei. Kein Netz, Bunny-Löschungen
 * landen in einer Liste.
 *   php server/tests/files_test.php
 */
$tmp = sys_get_temp_dir() . '/transfer-test-' . bin2hex(random_bytes(4));
mkdir($tmp);
file_put_contents("$tmp/config.php", '<?php return ' . var_export([
    'ADMIN_PASSWORD_HASH' => 'x', 'SERVER_SECRET' => 's', 'DB_PATH' => "$tmp/t.sqlite",
    'S3_HOST' => 'h', 'S3_REGION' => 'de', 'STORAGE_ZONE' => 'z', 'STORAGE_PASSWORD' => 'p',
    'CDN_HOST' => 'dl', 'CDN_TOKEN_KEY' => 'k', 'TRASH_DAYS' => 30,
], true) . ';');
putenv("TRANSFER_CONFIG=$tmp/config.php");
// is_admin() startet eine Session. Im CLI muss das vor der ersten Ausgabe passieren.
ini_set('session.use_cookies', '0');
session_save_path($tmp);
session_start();

require __DIR__ . '/../core.php';
require __DIR__ . '/../db.php';
require __DIR__ . '/../s3.php';
require __DIR__ . '/../cdn.php';
require __DIR__ . '/../files.php';
require __DIR__ . '/../uploads.php';
require __DIR__ . '/../shares.php';
require __DIR__ . '/../previews.php';

$pass = 0;
$fail = 0;
function check(string $name, mixed $expected, mixed $actual): void {
    global $pass, $fail;
    if ($expected === $actual) {
        echo "  ok    $name\n";
        $pass++;
    } else {
        echo "  FAIL  $name\n        erwartet: " . var_export($expected, true) . "\n        bekommen: " . var_export($actual, true) . "\n";
        $fail++;
    }
}
function throws(string $name, int $status, callable $fn): void {
    try {
        $fn();
        check($name, "FileError $status", 'kein Fehler');
    } catch (FileError $e) {
        check($name, $status, $e->status);
    }
}
/** Datei so anlegen, wie es upload_finish_tree tut. */
function add_file(?int $parent, string $relPath, int $size = 100): array {
    static $n = 0;
    $n++;
    return upload_finish_tree("f/test$n/x", $parent, explode('/', $relPath), $size, 'video/mp4');
}
$names = fn(?int $id) => array_column(folder_list($id), 'name');

echo "Namen\n";
check('NFD wird NFC', "M\u{00FC}ller", clean_name("Mu\u{0308}ller"));
check('Leerraum zusammengefasst', 'a b', clean_name("  a \t b "));
throws('Schrägstrich verboten', 400, fn() => clean_name('a/b'));
throws('leer verboten', 400, fn() => clean_name('  '));
throws('.. verboten', 400, fn() => clean_name('..'));

echo "\nOrdner und Upload-Baum\n";
$proj = folder_create(null, 'Projekt');
throws('doppelter Ordner', 409, fn() => folder_create(null, 'projekt'));
$a = add_file($proj, 'A001/CLIP/c1.mov', 1000);
$b = add_file($proj, 'A001/CLIP/c2.mov', 2000);
add_file($proj, 'A001/CLIP/c1.mov', 500);
$a001 = (int)db_one("SELECT id FROM nodes WHERE name = 'A001'")['id'];
$clip = (int)db_one("SELECT id FROM nodes WHERE name = 'CLIP'")['id'];
check('Ordnerkette nur einmal angelegt', 1, (int)db_one("SELECT COUNT(*) c FROM nodes WHERE name = 'A001'")['c']);
check('gleicher Name bekommt Nummer', ['c1.mov', 'c1 2.mov', 'c2.mov'], $names($clip));
$list = folder_list($proj);
check('Ordnergröße rekursiv', 3500, $list[0]['size']);
check('Dateizahl rekursiv', 3, $list[0]['files']);
check('Pfad', ['Projekt', 'A001', 'CLIP'], array_column(folder_path($clip), 'name'));
add_file($proj, 'notiz.txt', 5);
check('Ordner vor Dateien', ['A001', 'notiz.txt'], $names($proj));

$sortProbe = folder_create(null, 'Sortierung');
foreach (['A010.mov', 'a002.mov', 'Ärger.mov', 'Zebra.mov', 'c2 2.mov', 'c2.mov'] as $f) {
    add_file($sortProbe, $f);
}
folder_create($sortProbe, 'zzz Ordner');
check('natürlich sortiert, Ordner zuerst', ['zzz Ordner', 'a002.mov', 'A010.mov', 'Ärger.mov', 'c2.mov', 'c2 2.mov', 'Zebra.mov'], $names($sortProbe));
nodes_trash([$sortProbe]);
trash_purge([$sortProbe]);
files_gc_blobs(fn($k) => null);

echo "\nUmbenennen\n";
check('umbenennen', 'Tag 1', node_rename($a001, 'Tag 1'));
throws('Name belegt', 409, fn() => node_rename($a001, 'NOTIZ.TXT'));
check('nur Groß/klein am selben Knoten', 'TAG 1', node_rename($a001, 'TAG 1'));

echo "\nVerschieben\n";
$dest = folder_create(null, 'Ziel');
throws('in sich selbst', 409, fn() => nodes_move([$proj], $clip));
throws('in sich selbst direkt', 409, fn() => nodes_move([$clip], $clip));
check('zwei Dateien verschoben', 2, nodes_move([$a['id'], $b['id']], $dest));
check('Ziel hat beide', ['c1.mov', 'c2.mov'], $names($dest));
nodes_move([db_one("SELECT id FROM nodes WHERE name = 'c1 2.mov'")['id']], $dest);
check('Kollision beim Verschieben nummeriert', ['c1.mov', 'c1 2.mov', 'c2.mov'], $names($dest));
check('Verschieben in denselben Ordner zählt nicht', 0, nodes_move([$a['id']], $dest));

echo "\nKopieren\n";
$blobsBefore = (int)db_one('SELECT COUNT(*) c FROM blobs')['c'];
// TAG 1 enthält nur noch den leeren Ordner CLIP, die Clips liegen inzwischen in Ziel.
check('Ordner samt Unterordner kopiert', 2, nodes_copy([$a001], $dest));
check('Kopie teilt die Blobs', $blobsBefore, (int)db_one('SELECT COUNT(*) c FROM blobs')['c']);
nodes_copy([$a['id']], $dest);
check('Kopie im selben Ordner heißt „Kopie“', true, in_array('c1 Kopie.mov', $names($dest), true));
nodes_copy([$a['id']], $dest);
check('zweite Kopie nummeriert', true, in_array('c1 Kopie 2.mov', $names($dest), true));
throws('Ordner in eigenen Unterordner kopieren', 409, fn() => nodes_copy([$proj], $clip));

echo "\nPapierkorb\n";
$copyOfTag = (int)db_one('SELECT id FROM nodes WHERE parent_id = :p AND kind = \'folder\'', [':p' => $dest])['id'];
nodes_trash([$proj]);
check('Ordner weg aus der Liste', ['Ziel'], $names(null));
check('Inhalt gilt als gelöscht', false, node_is_live($clip));
throws('gelöschten Ordner öffnen', 404, fn() => folder_require($clip));
check('Name sofort wieder frei', true, folder_create(null, 'Projekt') > 0);
$t = trash_list();
check('Papierkorb zeigt nur den obersten Knoten', ['Projekt'], array_column($t, 'name'));
check('Papierkorb mit Größe (nur notiz.txt übrig)', 5, $t[0]['size']);
trash_restore([$proj]);
check('Wiederherstellen bei belegtem Namen nummeriert', ['Projekt', 'Projekt 2', 'Ziel'], $names(null));
check('Inhalt wieder da', true, node_is_live($clip));

$inner = (int)db_one("SELECT id FROM nodes WHERE name = 'notiz.txt'")['id'];
nodes_trash([$inner]);
nodes_trash([$proj]);
trash_restore([$inner]);
check('Wiederherstellen aus gelöschtem Ordner landet in der Wurzel', true, in_array('notiz.txt', $names(null), true));

echo "\nEndgültig löschen und Bunny aufräumen\n";
$deleted = [];
$gc = function (string $key) use (&$deleted) { $deleted[] = $key; };
check('Projekt 2 endgültig löschen', 1, trash_purge([$proj]));
check('Projekt 2 hatte keine Datei mehr, nichts bei Bunny zu löschen', 0, files_gc_blobs($gc));
check('keine Bunny-Löschung', [], $deleted);
$c1 = (int)db_one("SELECT id FROM nodes WHERE name = 'c1.mov' AND parent_id = :p", [':p' => $dest])['id'];
$copy = (int)db_one("SELECT id FROM nodes WHERE name = 'c1 Kopie.mov'")['id'];
nodes_trash([$copy]);
trash_purge(null, 0);
check('Kopie gelöscht, Original nutzt den Blob noch: nichts bei Bunny', 0, files_gc_blobs($gc));
nodes_trash([$dest]);
trash_purge(null, 0);
$deleted = [];
$left = files_gc_blobs($gc);
check('nach Löschen von Ziel sind alle Blobs außer notiz.txt weg', (int)db_one('SELECT COUNT(*) c FROM blobs')['c'], 1);
check('Bunny-Löschungen gezählt', $left, count($deleted));
$failing = function (string $key) { throw new S3Error('kaputt', 500); };
nodes_trash([$inner]);
trash_purge(null, 0);
check('Bunny-Fehler: Blob bleibt für den nächsten Lauf', 0, files_gc_blobs($failing));
check('Blob noch da', 1, (int)db_one('SELECT COUNT(*) c FROM blobs')['c']);
check('nächster Lauf löscht', 1, files_gc_blobs($gc));

echo "\nAlter Papierkorb\n";
$old = folder_create(null, 'Alt');
nodes_trash([$old]);
db_run('UPDATE nodes SET trashed_at = :t WHERE id = :id', [':t' => gmdate('Y-m-d\TH:i:s\Z', time() - 31 * 86400), ':id' => $old]);
$new = folder_create(null, 'Neu');
nodes_trash([$new]);
check('nur älter als 30 Tage', 1, trash_purge(null, 30));
check('neuer bleibt', ['Neu'], array_column(trash_list(), 'name'));

echo "\nUpload-Pfade\n";
check('Pfad zerlegt', ['A001', 'CLIP', 'x.mov'], clean_rel_path('/A001//CLIP/x.mov'));
throws('.. im Pfad', 400, fn() => clean_rel_path('A/../x'));
check('Fingerabdruck hängt am Ordner', false,
    upload_fingerprint('admin', 1, 'a', 1, 1) === upload_fingerprint('admin', 2, 'a', 1, 1));

echo "\nFreigaben\n";
$sp   = folder_create(null, 'Kunde');
$f1   = add_file($sp, 'Final/film.mp4', 1000);
$f2   = add_file($sp, 'Final/trailer.mp4', 200);
add_file($sp, 'Rohmaterial/A001/c1.mov', 5000);
$final = (int)db_one("SELECT id FROM nodes WHERE name = 'Final'")['id'];
$raw   = (int)db_one("SELECT id FROM nodes WHERE name = 'Rohmaterial'")['id'];
$a1    = (int)db_one("SELECT id FROM nodes WHERE name = 'A001' AND parent_id = :p", [':p' => $raw])['id'];
$other = add_file(null, 'geheim.mov', 9);

$single = share_create([$f1['id']], []);
check('Titel aus dem Dateinamen', 'film.mp4', $single['title']);
check('Slug 16 Zeichen', 16, strlen($single['slug']));
check('ohne Ablauf unbegrenzt', null, $single['expires']);
$sRow = share_by_slug($single['slug']);
check('Einzeldatei: Liste', ['film.mp4'], array_column(share_list($sRow, null)['items'], 'name'));
throws('Nachbardatei nicht erreichbar', 404, fn() => share_download($sRow, $f2['id']));
throws('fremde Datei nicht erreichbar', 404, fn() => share_download($sRow, $other['id']));
check('Download liefert CDN-URL mit Namen', true, str_contains(share_download($sRow, $f1['id']), 'dl=film.mp4'));
check('Download gezählt', 1, share_public(share_get((int)$sRow['id']))['downloads']);
check('neuer Link: keine Aufrufe', [0, null], [share_public($sRow)['views'], share_public($sRow)['lastView']]);
link_count_view('s', $sRow);
link_count_view('s', $sRow);
$sPub = share_public(share_get((int)$sRow['id']));
check('Aufrufe gezählt, mit Zeitpunkt', [2, true], [$sPub['views'], $sPub['lastView'] !== null]);
$_SESSION['admin'] = true;
link_count_view('s', $sRow);
unset($_SESSION['admin']);
check('Admin zählt nicht', 2, share_public(share_get((int)$sRow['id']))['views']);

$multi = share_create([$final, $raw], ['title' => 'Lieferung', 'expires' => '2099-12-31', 'password' => 'geheim']);
$mRow  = share_by_slug($multi['slug']);
check('Titel übernommen', 'Lieferung', $multi['title']);
check('Ablauf Ende des Tages in Berlin', '2099-12-31T22:59:59Z', $multi['expires']);
check('Passwort gesetzt', true, password_verify('geheim', $mRow['password_hash']));
check('Größe über alles', 6200, $multi['size']);
check('Dateien über alles', 3, $multi['files']);
check('oberste Ebene', ['Final', 'Rohmaterial'], array_column(share_list($mRow, null)['items'], 'name'));
$deep = share_list($mRow, $a1);
check('Unterordner: Pfad ab Freigabe', ['Rohmaterial', 'A001'], array_column($deep['path'], 'name'));
check('Unterordner: Inhalt', ['c1.mov'], array_column($deep['items'], 'name'));
throws('Ordner darüber nicht erreichbar', 404, fn() => share_list($mRow, $sp));
throws('Datei als Ordner', 400, fn() => share_list($mRow, $f2['id']));
add_file($final, 'nachgereicht.mp4', 1);
check('später hinzugefügt erscheint (live)', ['film.mp4', 'nachgereicht.mp4', 'trailer.mp4'], array_column(share_list($mRow, $final)['items'], 'name'));
nodes_trash([$raw]);
check('im Papierkorb: nicht mehr sichtbar (der übrige Ordner geht direkt auf)', ['film.mp4', 'nachgereicht.mp4', 'trailer.mp4'], array_column(share_list($mRow, null)['items'], 'name'));
throws('im Papierkorb: Inhalt nicht erreichbar', 404, fn() => share_list($mRow, $a1));
check('fehlt in der Verwaltung', 1, share_public($mRow)['missing']);
trash_restore([$raw]);
check('wiederhergestellt: wieder da', ['Final', 'Rohmaterial'], array_column(share_list($mRow, null)['items'], 'name'));
check('Markierung in der Liste', [$final], shared_node_ids([$final, $sp]));
$one  = share_by_slug(share_create([$raw], [])['slug']);
check('ein Ordner freigegeben: oberste Ebene ist sein Inhalt', ['A001'], array_column(share_list($one, null)['items'], 'name'));
check('ein Ordner freigegeben: Pfad ohne den Ordner selbst', ['A001'], array_column(share_list($one, $a1)['path'], 'name'));
check('ein Ordner freigegeben: der Ordner selbst ist die Wurzel', [], share_list($one, $raw)['path']);
share_delete((int)$one['id']);

echo "\nFreigaben bearbeiten\n";
check('Version vorher', 1, (int)$mRow['password_version']);
share_update((int)$mRow['id'], ['password' => 'neu1']);
check('neues Passwort erhöht die Version', 2, (int)share_get((int)$mRow['id'])['password_version']);
share_update((int)$mRow['id'], ['title' => 'Neu']);
check('nur Titel: Passwort bleibt', true, password_verify('neu1', share_get((int)$mRow['id'])['password_hash']));
share_update((int)$mRow['id'], ['password' => '']);
check('Passwort entfernt', null, share_get((int)$mRow['id'])['password_hash']);
throws('zu kurzes Passwort', 400, fn() => share_update((int)$mRow['id'], ['password' => 'ab']));
share_update((int)$mRow['id'], ['active' => false]);
check('beendet', 'revoked', link_state(share_get((int)$mRow['id'])));
check('beendet: keine Markierung', [], shared_node_ids([$final]));
share_update((int)$mRow['id'], ['active' => true]);
check('wieder aktiv', 'active', link_state(share_get((int)$mRow['id'])));
share_update((int)$mRow['id'], ['expires' => '2020-01-01']);
check('abgelaufen', 'expired', link_state(share_get((int)$mRow['id'])));
throws('ungültiges Datum', 400, fn() => share_update((int)$mRow['id'], ['expires' => '2024-02-30']));
nodes_trash([$f1['id']]);
trash_purge([$f1['id']]);
check('endgültig gelöscht: fällt aus der Freigabe', 0, (int)db_one('SELECT COUNT(*) c FROM share_items WHERE share_id = :s', [':s' => (int)$sRow['id']])['c']);
check('leere Freigabe zeigt nichts', [], share_list($sRow, null)['items']);
share_delete((int)$mRow['id']);
check('gelöscht', null, share_by_slug($multi['slug']));

echo "\nUpload-Seiten\n";
$inbox = folder_create($sp, 'Von Kunde');
$req   = request_create($inbox, ['limitGb' => '0.000002']);
$rRow  = request_by_slug($req['slug']);
check('Titel aus dem Ordner', 'Von Kunde', $req['title']);
check('Ordnerpfad', 'Kunde / Von Kunde', $req['folder']);
check('Grenze in Bytes', 2000, $req['limit']);
throws('nur für Ordner', 400, fn() => request_create($f2['id'], []));
check('Quelle getrennt vom Admin', 'request:' . $req['id'], request_source($rRow));
throws('über der Grenze: abgelehnt, bevor Bunny gefragt wird', 413, fn() => request_upload_start($rRow, 'gross.mov', 2001, 'video/mp4', 1));
request_count_upload($rRow, 1500);
$rRow = request_get((int)$rRow['id']);
check('Uploads gezählt', [1, 1500], [request_public($rRow)['uploads'], request_public($rRow)['bytes']]);
link_count_view('u', $rRow);
check('Upload-Seite: Aufruf gezählt', 1, request_public(request_get((int)$rRow['id']))['views']);
throws('Rest reicht nicht', 413, fn() => request_upload_start($rRow, 'b.mov', 501, 'video/mp4', 1));
db_run("INSERT INTO uploads (key, upload_id, parent_id, rel_path, size, mime, part_size, fingerprint, source, created_at)
        VALUES ('f/x/y', 'u', :p, 'y', 400, 'video/mp4', 16, 'fp', :s, 't')", [':p' => $inbox, ':s' => request_source($rRow)]);
throws('offene Uploads zählen mit', 413, fn() => request_upload_start($rRow, 'c.mov', 101, 'video/mp4', 1));
throws('fremder Upload nicht erreichbar', 404, fn() => upload_get((int)db_one("SELECT id FROM uploads WHERE key = 'f/x/y'")['id'], 'admin'));
db_run("DELETE FROM uploads WHERE key = 'f/x/y'");
check('Markierung am Ordner', [$inbox], request_folder_ids([$inbox, $sp]));
nodes_trash([$inbox]);
check('Ordner im Papierkorb: Link weg', 'gone', request_state($rRow));
trash_restore([$inbox]);
check('wiederhergestellt: Link wieder aktiv', 'active', request_state(request_get((int)$rRow['id'])));
request_update((int)$rRow['id'], ['limitGb' => '']);
check('Grenze entfernt', null, request_get((int)$rRow['id'])['max_bytes']);
nodes_trash([$inbox]);
trash_purge([$inbox]);
check('Ordner endgültig gelöscht: Link weg', null, request_by_slug($req['slug']));

echo "\nVorschaubilder\n";
$img = imagecreatetruecolor(320, 180);
ob_start(); imagejpeg($img, null, 80); $jpeg = ob_get_clean();
$put = [];
$putFn = function (string $k, string $b) use (&$put) { $put[$k] = strlen($b); };
$pv = folder_create(null, 'Vorschau');
$v1 = add_file($pv, 'clip.mp4', 5000);
check('gespeichert', true, preview_store($v1['id'], $jpeg, ['w' => '3840', 'h' => '2160', 'duration' => '12.345'], $putFn));
check('bei Bunny abgelegt unter p/', 1, count(array_filter(array_keys($put), fn($k) => preg_match('#^p/[0-9a-f]{16}\.jpg$#', $k))));
check('zweite Vorschau für denselben Blob wird ignoriert', false, preview_store($v1['id'], $jpeg, [], $putFn));
nodes_copy([$v1['id']], $pv);
$items = previews_attach(folder_list($pv));
check('Kopie zeigt dieselbe Vorschau', 2, count(array_filter($items, fn($i) => isset($i['thumb']))));
check('Metadaten', [3840, 2160, 12.35], [$items[0]['w'], $items[0]['h'], $items[0]['duration']]);
check('Vorschau-URL signiert über die Pull Zone', true, str_starts_with($items[0]['thumb'], 'https://dl/p/') && str_contains($items[0]['thumb'], 'token=HS256-'));
throws('kein JPEG', 400, fn() => preview_store($v1['id'], 'GIF89a....', [], $putFn));
$big = imagecreatetruecolor(2000, 100);
ob_start(); imagejpeg($big); $bigJpeg = ob_get_clean();
throws('zu groß in Pixeln', 400, fn() => preview_store($v1['id'], $bigJpeg, [], $putFn));
throws('Ordner hat keine Vorschau', 400, fn() => preview_store($pv, $jpeg, [], $putFn));
$blobKey = db_one('SELECT b.key FROM blobs b JOIN nodes n ON n.blob_id = b.id WHERE n.id = :id', [':id' => $v1['id']])['key'];
nodes_trash([$pv]);
trash_purge([$pv]);
$deleted = [];
files_gc_blobs(function (string $k) use (&$deleted) { $deleted[] = $k; });
$pKey = array_key_first($put);
check('beim Löschen: erst Vorschau, dann Datei bei Bunny', true,
    in_array($pKey, $deleted, true) && array_search($pKey, $deleted, true) < array_search($blobKey, $deleted, true));
check('Zeile in previews weg', 0, (int)db_one('SELECT COUNT(*) c FROM previews')['c']);

echo "\nSicherung\n";
require __DIR__ . '/../backup.php';
$bdir = "$tmp/backups";
check('Standardordner neben der Datenbank', $bdir, backup_dir());
$nodes = (int)db_one('SELECT COUNT(*) c FROM nodes')['c'];
$b1 = backup_create($bdir, '2026-10-01');
$copy = new SQLite3($b1, SQLITE3_OPEN_READONLY);
check('Sicherung hat dieselben Nodes', $nodes, (int)$copy->querySingle('SELECT COUNT(*) FROM nodes'));
check('Sicherung ohne WAL', 'delete', (string)$copy->querySingle('PRAGMA journal_mode'));
$copy->close();
check('Rechte 0600', '600', substr(sprintf('%o', fileperms($b1)), -3));
check('keine Temp-Datei übrig', [], glob("$bdir/.*.tmp"));
foreach (['2026-10-02', '2026-10-03', '2026-10-04'] as $d) {
    backup_create($bdir, $d);
}
file_put_contents("$bdir/fremd.txt", 'x');
check('Rotation löscht die ältesten', 2, backup_prune($bdir, 2));
check('übrig: die zwei neuesten plus fremde Datei', ['fremd.txt', 'transfer-2026-10-03.sqlite', 'transfer-2026-10-04.sqlite'],
    array_values(array_diff(scandir($bdir), ['.', '..'])));
$remote = ['db/transfer-2026-10-01.sqlite' => 1, 'db/transfer-2026-10-02.sqlite' => 1, 'db/notiz.txt' => 1];
$gone = backup_upload("$bdir/transfer-2026-10-04.sqlite", 2,
    function (string $k, string $b) use (&$remote) { $remote[$k] = strlen($b); },
    function (string $p) use (&$remote) { return array_map(fn($k) => ['key' => $k], array_keys($remote)); },
    function (string $k) use (&$remote) { unset($remote[$k]); });
$keys = array_keys($remote);
sort($keys);
check('Storage Zone: hochgeladen und rotiert', [1, ['db/notiz.txt', 'db/transfer-2026-10-02.sqlite', 'db/transfer-2026-10-04.sqlite']],
    [$gone, $keys]);
array_map('unlink', glob("$bdir/*"));
rmdir($bdir);

array_map('unlink', glob("$tmp/*"));
rmdir($tmp);
echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
