<?php
declare(strict_types=1);

/*
 * Ordner und Dateien. Alles hier arbeitet nur mit der Datenbank, Bunny
 * kommt erst ins Spiel, wenn ein Blob keine Datei mehr hat
 * (files_gc_blobs). Verschieben, Umbenennen und Kopieren kosten deshalb
 * bei Bunny nichts, egal wie groß die Dateien sind.
 *
 * Ordner-IDs: null ist die Wurzel.
 */

const NAME_MAX = 200;

/** Fehler mit HTTP-Status für die Handler (400, 404, 409). */
final class FileError extends RuntimeException {
    public function __construct(string $message, public readonly int $status = 400) {
        parent::__construct($message, $status);
    }
}

/**
 * Prüft und normalisiert einen Namen. macOS liefert Umlaute zerlegt (NFD),
 * Windows zusammengesetzt (NFC). Ohne Normalisierung stünden „Müller“ und
 * „Müller“ als zwei verschiedene Ordner nebeneinander.
 */
function clean_name(string $name): string {
    if (class_exists('Normalizer')) {
        $name = Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
    }
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if ($name === '' || $name === '.' || $name === '..') {
        throw new FileError('Name fehlt');
    }
    if (preg_match('/[\/\\\\\x00-\x1f\x7f]/', $name)) {
        throw new FileError('Name darf keinen Schrägstrich enthalten');
    }
    if (mb_strlen($name) > NAME_MAX) {
        throw new FileError('Name ist zu lang (höchstens ' . NAME_MAX . ' Zeichen)');
    }
    return $name;
}

/* ---------- Lesen ---------- */

function node_get(int $id): ?array {
    return db_one('SELECT * FROM nodes WHERE id = :id', [':id' => $id]);
}

/** Kette vom Knoten bis zur Wurzel, der Knoten selbst zuerst. */
function node_ancestors(int $id): array {
    return db_all('
        WITH RECURSIVE anc(id, parent_id, name, trashed_at, depth) AS (
            SELECT id, parent_id, name, trashed_at, 0 FROM nodes WHERE id = :id
            UNION ALL
            SELECT n.id, n.parent_id, n.name, n.trashed_at, anc.depth + 1
            FROM nodes n JOIN anc ON n.id = anc.parent_id
        )
        SELECT id, parent_id, name, trashed_at FROM anc ORDER BY depth', [':id' => $id]);
}

/** Existiert und liegt weder selbst noch über einen Vorfahren im Papierkorb. */
function node_is_live(int $id): bool {
    $chain = node_ancestors($id);
    return $chain && !array_filter($chain, fn($n) => $n['trashed_at'] !== null);
}

function node_require_live(int $id): array {
    $node = node_get($id);
    if (!$node || !node_is_live($id)) {
        throw new FileError('Nicht gefunden', 404);
    }
    return $node;
}

/** Ordner-ID prüfen. null bleibt null (Wurzel). */
function folder_require(?int $id): ?int {
    if ($id === null) {
        return null;
    }
    if (node_require_live($id)['kind'] !== 'folder') {
        throw new FileError('Kein Ordner');
    }
    return $id;
}

/** Pfad von der Wurzel bis zum Ordner: [['id' => …, 'name' => …], …]. */
function folder_path(?int $id): array {
    if ($id === null) {
        return [];
    }
    return array_map(fn($n) => ['id' => $n['id'], 'name' => $n['name']], array_reverse(node_ancestors($id)));
}

/** Gesamtgröße und Dateizahl für Ordner, einmal für alle Ordner der Liste. */
function folder_totals(array $folderIds): array {
    if (!$folderIds) {
        return [];
    }
    $in = implode(',', array_map('intval', $folderIds));
    $rows = db_all("
        WITH RECURSIVE sub(root, id) AS (
            SELECT id, id FROM nodes WHERE id IN ($in)
            UNION ALL
            SELECT sub.root, n.id FROM nodes n JOIN sub ON n.parent_id = sub.id WHERE n.trashed_at IS NULL
        )
        SELECT sub.root, COALESCE(SUM(n.size), 0) AS size, SUM(n.kind = 'file') AS files
        FROM sub JOIN nodes n ON n.id = sub.id GROUP BY sub.root");
    $out = [];
    foreach ($rows as $r) {
        $out[(int)$r['root']] = ['size' => (int)$r['size'], 'files' => (int)$r['files']];
    }
    return $out;
}

function node_public(array $n, array $totals = []): array {
    $out = [
        'id'      => (int)$n['id'],
        'kind'    => $n['kind'],
        'name'    => $n['name'],
        'size'    => (int)$n['size'],
        'updated' => $n['updated_at'],
    ];
    if ($n['kind'] === 'folder') {
        $out['size']  = $totals[(int)$n['id']]['size'] ?? 0;
        $out['files'] = $totals[(int)$n['id']]['files'] ?? 0;
    }
    return $out;
}

/**
 * Sortierung wie im Finder: Ordner zuerst, Zahlen als Zahlen (A002 vor A010),
 * Umlaute deutsch, Name vor Endung („c2.mov“ vor „c2 2.mov“).
 */
function sort_nodes(array $rows): array {
    static $coll = null;
    if ($coll === null && class_exists('Collator')) {
        $coll = new Collator('de_DE');
        $coll->setAttribute(Collator::NUMERIC_COLLATION, Collator::ON);
    }
    $split = fn($r) => $r['kind'] === 'file' && preg_match('/^(.+?)(\.[^.\s]{1,10})$/u', $r['name'], $m) ? [$m[1], $m[2]] : [$r['name'], ''];
    $cmp = fn(string $a, string $b) => $coll ? $coll->compare($a, $b) : strnatcasecmp($a, $b);
    usort($rows, function ($a, $b) use ($split, $cmp) {
        if ($a['kind'] !== $b['kind']) {
            return $a['kind'] === 'folder' ? -1 : 1;
        }
        [$sa, $ea] = $split($a);
        [$sb, $eb] = $split($b);
        return $cmp($sa, $sb) ?: $cmp($ea, $eb);
    });
    return $rows;
}

/** Inhalt eines Ordners, sortiert wie im Finder. */
function folder_list(?int $id, bool $foldersOnly = false): array {
    $rows = sort_nodes(db_all('
        SELECT * FROM nodes
        WHERE parent_id IS :p AND trashed_at IS NULL' . ($foldersOnly ? " AND kind = 'folder'" : ''), [':p' => $id]));
    $totals = folder_totals(array_column(array_filter($rows, fn($r) => $r['kind'] === 'folder'), 'id'));
    return array_map(fn($r) => node_public($r, $totals), $rows);
}

/* ---------- Namen ---------- */

function name_taken(?int $parent, string $name, ?int $exceptId = null): bool {
    return db_one('
        SELECT 1 FROM nodes
        WHERE parent_id IS :p AND name = :n COLLATE NOCASE AND trashed_at IS NULL AND id IS NOT :x',
        [':p' => $parent, ':n' => $name, ':x' => $exceptId]) !== null;
}

/** "clip.mov" → "clip.mov", "clip 2.mov", … bzw. mit $suffix "clip Kopie.mov", "clip Kopie 2.mov". */
function unique_name(?int $parent, string $name, string $kind, string $suffix = ''): string {
    $ext  = '';
    $base = $name;
    if ($kind === 'file' && preg_match('/^(.+?)(\.[^.\s]{1,10})$/u', $name, $m)) {
        [$base, $ext] = [$m[1], $m[2]];
    }
    $first = $suffix === '' ? $name : "$base $suffix$ext";
    if (!name_taken($parent, $first)) {
        return $first;
    }
    $stem = $suffix === '' ? $base : "$base $suffix";
    for ($i = 2; ; $i++) {
        $candidate = "$stem $i$ext";
        if (!name_taken($parent, $candidate)) {
            return $candidate;
        }
    }
}

/* ---------- Schreiben ---------- */

function folder_create(?int $parent, string $name): int {
    $name = clean_name($name);
    return db_tx(function () use ($parent, $name) {
        folder_require($parent);
        if (name_taken($parent, $name)) {
            throw new FileError("„{$name}“ gibt es hier schon", 409);
        }
        $now = now_iso();
        return db_insert('INSERT INTO nodes (parent_id, kind, name, created_at, updated_at) VALUES (:p, \'folder\', :n, :t, :t)',
            [':p' => $parent, ':n' => $name, ':t' => $now]);
    });
}

/**
 * Legt die Ordnerkette unter $parent an, soweit sie fehlt (mkdir -p).
 * Muss in einer Transaktion laufen. Steht an einer Stelle eine Datei mit
 * dem Namen, bekommt der Ordner eine Nummer.
 */
function folder_ensure_path(?int $parent, array $segments): ?int {
    foreach ($segments as $seg) {
        $seg = clean_name($seg);
        $hit = db_one('SELECT id FROM nodes WHERE parent_id IS :p AND name = :n COLLATE NOCASE AND trashed_at IS NULL AND kind = \'folder\'',
            [':p' => $parent, ':n' => $seg]);
        if ($hit) {
            $parent = (int)$hit['id'];
            continue;
        }
        $now = now_iso();
        $parent = db_insert('INSERT INTO nodes (parent_id, kind, name, created_at, updated_at) VALUES (:p, \'folder\', :n, :t, :t)',
            [':p' => $parent, ':n' => unique_name($parent, $seg, 'folder'), ':t' => $now]);
    }
    return $parent;
}

/** Neue Datei auf einen Blob. Muss in einer Transaktion laufen. Gibt [id, name] zurück. */
function file_create(?int $parent, string $name, int $blobId, int $size): array {
    $name = unique_name($parent, clean_name($name), 'file');
    $now  = now_iso();
    $id   = db_insert('INSERT INTO nodes (parent_id, kind, name, blob_id, size, created_at, updated_at) VALUES (:p, \'file\', :n, :b, :s, :t, :t)',
        [':p' => $parent, ':n' => $name, ':b' => $blobId, ':s' => $size, ':t' => $now]);
    return [$id, $name];
}

function node_rename(int $id, string $name): string {
    $name = clean_name($name);
    return db_tx(function () use ($id, $name) {
        $node = node_require_live($id);
        if (name_taken($node['parent_id'] === null ? null : (int)$node['parent_id'], $name, $id)) {
            throw new FileError("„{$name}“ gibt es hier schon", 409);
        }
        db_run('UPDATE nodes SET name = :n, updated_at = :t WHERE id = :id', [':n' => $name, ':t' => now_iso(), ':id' => $id]);
        return $name;
    });
}

/** IDs aus der Anfrage: ganze Zahlen, ohne Doppelte, höchstens 1000. */
function clean_ids(mixed $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)$ids), fn($i) => $i > 0)));
    if (!$ids) {
        throw new FileError('Nichts ausgewählt');
    }
    if (count($ids) > 1000) {
        throw new FileError('Zu viele auf einmal');
    }
    return $ids;
}

/**
 * Verschiebt Knoten nach $target. Gleichnamiges im Ziel bekommt eine Nummer.
 * Ein Ordner darf nicht in sich selbst oder in einen Unterordner.
 * Gibt die Zahl der verschobenen Knoten zurück.
 */
function nodes_move(array $ids, ?int $target): int {
    return db_tx(function () use ($ids, $target) {
        folder_require($target);
        $targetChain = $target === null ? [] : array_column(node_ancestors($target), 'id');
        $moved = 0;
        foreach ($ids as $id) {
            $node = node_require_live($id);
            if (in_array($id, $targetChain, true)) {
                throw new FileError("„{$node['name']}“ kann nicht in sich selbst verschoben werden", 409);
            }
            $from = $node['parent_id'] === null ? null : (int)$node['parent_id'];
            if ($from === $target) {
                continue;
            }
            db_run('UPDATE nodes SET parent_id = :p, name = :n, updated_at = :t WHERE id = :id', [
                ':p' => $target, ':n' => unique_name($target, $node['name'], $node['kind']), ':t' => now_iso(), ':id' => $id,
            ]);
            $moved++;
        }
        return $moved;
    });
}

/** Kopiert Knoten samt Inhalt nach $target. Dateien teilen sich den Blob. */
function nodes_copy(array $ids, ?int $target): int {
    return db_tx(function () use ($ids, $target) {
        folder_require($target);
        $targetChain = $target === null ? [] : array_column(node_ancestors($target), 'id');
        $count = 0;
        foreach ($ids as $id) {
            $node = node_require_live($id);
            if (in_array($id, $targetChain, true)) {
                throw new FileError("„{$node['name']}“ kann nicht in sich selbst kopiert werden", 409);
            }
            $from   = $node['parent_id'] === null ? null : (int)$node['parent_id'];
            $suffix = $from === $target ? 'Kopie' : '';
            $count += node_copy_tree($node, $target, unique_name($target, $node['name'], $node['kind'], $suffix));
        }
        return $count;
    });
}

function node_copy_tree(array $node, ?int $parent, string $name): int {
    $now = now_iso();
    $id  = db_insert('INSERT INTO nodes (parent_id, kind, name, blob_id, size, created_at, updated_at) VALUES (:p, :k, :n, :b, :s, :t, :t)', [
        ':p' => $parent, ':k' => $node['kind'], ':n' => $name,
        ':b' => $node['blob_id'] === null ? null : (int)$node['blob_id'], ':s' => (int)$node['size'], ':t' => $now,
    ]);
    $count = 1;
    if ($node['kind'] === 'folder') {
        foreach (db_all('SELECT * FROM nodes WHERE parent_id = :p AND trashed_at IS NULL', [':p' => (int)$node['id']]) as $child) {
            $count += node_copy_tree($child, $id, $child['name']);
        }
    }
    return $count;
}

/* ---------- Papierkorb ---------- */

function nodes_trash(array $ids): int {
    return db_tx(function () use ($ids) {
        $now = now_iso();
        foreach ($ids as $id) {
            node_require_live($id);
            db_run('UPDATE nodes SET trashed_at = :t WHERE id = :id', [':t' => $now, ':id' => $id]);
        }
        return count($ids);
    });
}

/** Oberste gelöschte Knoten, neueste zuerst, mit Herkunftspfad. */
function trash_list(): array {
    $rows   = db_all('SELECT * FROM nodes WHERE trashed_at IS NOT NULL ORDER BY trashed_at DESC, name COLLATE NOCASE');
    $totals = folder_totals(array_column(array_filter($rows, fn($r) => $r['kind'] === 'folder'), 'id'));
    $days   = (int)config()['TRASH_DAYS'];
    return array_map(function ($r) use ($totals, $days) {
        $parent = $r['parent_id'] === null ? null : (int)$r['parent_id'];
        return node_public($r, $totals) + [
            'trashed' => $r['trashed_at'],
            'purgeAt' => gmdate('Y-m-d\TH:i:s\Z', strtotime($r['trashed_at']) + $days * 86400),
            'from'    => implode(' / ', array_column(folder_path($parent), 'name')),
        ];
    }, $rows);
}

/**
 * Holt Knoten zurück an ihren alten Platz. Liegt der alte Ordner selbst im
 * Papierkorb, landet der Knoten in der Wurzel. Belegte Namen bekommen eine Nummer.
 */
function trash_restore(array $ids): int {
    return db_tx(function () use ($ids) {
        $count = 0;
        foreach ($ids as $id) {
            $node = node_get($id);
            if (!$node || $node['trashed_at'] === null) {
                continue;
            }
            $parent = $node['parent_id'] === null ? null : (int)$node['parent_id'];
            if ($parent !== null && !node_is_live($parent)) {
                $parent = null;
            }
            db_run('UPDATE nodes SET trashed_at = NULL, parent_id = :p, name = :n, updated_at = :t WHERE id = :id', [
                ':p' => $parent, ':n' => unique_name($parent, $node['name'], $node['kind']), ':t' => now_iso(), ':id' => $id,
            ]);
            $count++;
        }
        return $count;
    });
}

/**
 * Löscht Knoten aus dem Papierkorb endgültig, samt allem darunter.
 * $ids null: alles, was älter als $olderThanDays ist (bzw. alles bei 0).
 * Die Dateien bei Bunny räumt danach files_gc_blobs() weg.
 */
function trash_purge(?array $ids, int $olderThanDays = 0): int {
    return db_tx(function () use ($ids, $olderThanDays) {
        if ($ids === null) {
            $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - $olderThanDays * 86400);
            $ids = array_map('intval', array_column(
                db_all('SELECT id FROM nodes WHERE trashed_at IS NOT NULL AND trashed_at <= :c', [':c' => $cutoff]), 'id'));
        } else {
            $ids = array_map('intval', array_column(
                db_all('SELECT id FROM nodes WHERE trashed_at IS NOT NULL AND id IN (' . implode(',', array_map('intval', $ids)) . ')'), 'id'));
        }
        if (!$ids) {
            return 0;
        }
        $in   = implode(',', $ids);
        $tree = db_all("
            WITH RECURSIVE sub(id) AS (
                SELECT id FROM nodes WHERE id IN ($in)
                UNION ALL
                SELECT n.id FROM nodes n JOIN sub ON n.parent_id = sub.id
            )
            SELECT DISTINCT id FROM sub");
        db_run('DELETE FROM nodes WHERE id IN (' . implode(',', array_column($tree, 'id')) . ')');
        return count($ids);
    });
}

/**
 * Löscht Blobs ohne Datei: erst bei Bunny (Vorschau, dann Datei), dann in
 * der Datenbank. Scheitert Bunny, bleibt die Zeile stehen und der nächste
 * Lauf versucht es wieder. So bleibt nie eine Datei bei Bunny ohne Eintrag
 * zurück. Die Zeile in previews fällt per Fremdschlüssel mit weg.
 * Gibt die Zahl der gelöschten Blobs zurück.
 */
function files_gc_blobs(callable $deleteRemote, int $limit = 200): int {
    $orphans = db_all('SELECT b.id, b.key, p.key AS preview FROM blobs b LEFT JOIN previews p ON p.blob_id = b.id
                       WHERE NOT EXISTS (SELECT 1 FROM nodes n WHERE n.blob_id = b.id) LIMIT :l',
        [':l' => $limit]);
    $done = 0;
    foreach ($orphans as $b) {
        try {
            if ($b['preview'] !== null) {
                $deleteRemote($b['preview']);
            }
            $deleteRemote($b['key']);
        } catch (Throwable $e) {
            error_log('transfer: Blob ' . $b['key'] . ' nicht gelöscht: ' . $e->getMessage());
            continue;
        }
        db_run('DELETE FROM blobs WHERE id = :id AND NOT EXISTS (SELECT 1 FROM nodes WHERE blob_id = :id)', [':id' => (int)$b['id']]);
        $done++;
    }
    return $done;
}
