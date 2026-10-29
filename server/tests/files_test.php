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

require __DIR__ . '/../core.php';
require __DIR__ . '/../db.php';
require __DIR__ . '/../s3.php';
require __DIR__ . '/../cdn.php';
require __DIR__ . '/../files.php';
require __DIR__ . '/../uploads.php';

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

array_map('unlink', glob("$tmp/*"));
rmdir($tmp);
echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
