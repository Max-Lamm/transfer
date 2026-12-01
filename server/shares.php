<?php
declare(strict_types=1);

/*
 * Links nach außen.
 *
 *   shares    Freigabe zum Herunterladen: eine oder mehrere Dateien und
 *             Ordner (share_items). Ordner sind live: Was später dazukommt,
 *             sieht der Kunde auch. Liegt etwas im Papierkorb, ist es weg,
 *             nach dem Wiederherstellen wieder da.
 *   requests  Upload-Seite für Externe. Alles landet in einem festen Ordner,
 *             die Struktur hochgeladener Ordner bleibt erhalten.
 *
 * Zugang ist der unerratbare Slug, optional dazu ein Passwort. Die Freigabe
 * per Passwort gilt pro Session und password_version (Muster aus
 * video-review): Ändert sich das Passwort, enden alte Freigaben.
 */

const SLUG_CHARS = 'abcdefghjkmnpqrstuvwxyz23456789';
const LINK_NOTE_MAX = 2000;
const LINK_TITLE_MAX = 120;

/** 16 Zeichen aus 31 (ohne i, l, o, 0, 1): rund 79 Bit, nicht erratbar. */
function random_slug(int $len = 16): string {
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= SLUG_CHARS[random_int(0, strlen(SLUG_CHARS) - 1)];
    }
    return $out;
}

function valid_slug(string $slug): bool {
    return (bool)preg_match('/^[a-z0-9]{10,32}$/', $slug);
}

function link_url(string $kind, string $slug): string {
    return 'https://transfer.maxlamm.de/' . $kind . '/' . $slug;
}

/** 'YYYY-MM-DD' → Ende dieses Tages in Berlin, als UTC. Leer heißt unbegrenzt. */
function expiry_from_date(mixed $date): ?string {
    if ($date === null || $date === '') {
        return null;
    }
    $date = (string)$date;
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Europe/Berlin'));
    if (!$d || $d->format('Y-m-d') !== $date) {
        throw new FileError('Ungültiges Ablaufdatum');
    }
    return $d->setTime(23, 59, 59)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

/** Ablauf als Tag in Berlin, für die Formulare. */
function expiry_to_date(?string $iso): ?string {
    return $iso === null ? null
        : (new DateTimeImmutable($iso))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m-d');
}

/** aktiv, abgelaufen oder beendet. */
function link_state(array $row): string {
    if ($row['revoked_at'] !== null) {
        return 'revoked';
    }
    if ($row['expires_at'] !== null && $row['expires_at'] <= now_iso()) {
        return 'expired';
    }
    return 'active';
}

/**
 * Gemeinsame Felder aus der Anfrage: Titel, Notiz, Ablauf, Passwort.
 * Beim Bearbeiten bleibt, was fehlt. Passwort: Text setzt es, "" oder null
 * entfernt es, fehlt der Schlüssel, bleibt es.
 */
function link_fields(array $in, ?array $current = null): array {
    $out = [];
    if (array_key_exists('title', $in) || $current === null) {
        $title = trim(preg_replace('/\s+/u', ' ', (string)($in['title'] ?? '')) ?? '');
        if (mb_strlen($title) > LINK_TITLE_MAX) {
            throw new FileError('Titel ist zu lang');
        }
        $out['title'] = $title;
    }
    if (array_key_exists('note', $in) || $current === null) {
        $note = trim(str_replace("\r\n", "\n", (string)($in['note'] ?? '')));
        if (mb_strlen($note) > LINK_NOTE_MAX) {
            throw new FileError('Notiz ist zu lang');
        }
        $out['note'] = $note;
    }
    if (array_key_exists('expires', $in) || $current === null) {
        $out['expires_at'] = expiry_from_date($in['expires'] ?? null);
    }
    if (array_key_exists('password', $in)) {
        $pw = (string)($in['password'] ?? '');
        if ($pw !== '' && mb_strlen($pw) < 4) {
            throw new FileError('Passwort: mindestens 4 Zeichen');
        }
        $out['password_hash'] = $pw === '' ? null : password_hash($pw, PASSWORD_DEFAULT);
        if ($current !== null) {
            $out['password_version'] = (int)$current['password_version'] + 1;
        }
    }
    if (array_key_exists('active', $in) && $current !== null) {
        $out['revoked_at'] = $in['active'] ? null : ($current['revoked_at'] ?? now_iso());
    }
    return $out;
}

/** UPDATE für die geänderten Spalten. Spaltennamen kommen nur aus link_fields(). */
function link_update(string $table, int $id, array $fields): void {
    if (!$fields) {
        return;
    }
    $set    = implode(', ', array_map(fn($k) => "$k = :$k", array_keys($fields)));
    $params = [':id' => $id];
    foreach ($fields as $k => $v) {
        $params[":$k"] = $v;
    }
    db_run("UPDATE $table SET $set WHERE id = :id", $params);
}

function link_public_common(array $row, string $kind): array {
    return [
        'id'        => (int)$row['id'],
        'slug'      => $row['slug'],
        'url'       => link_url($kind, $row['slug']),
        'title'     => $row['title'],
        'note'      => $row['note'],
        'password'  => $row['password_hash'] !== null,
        'expires'   => $row['expires_at'],
        'expiresDay'=> expiry_to_date($row['expires_at']),
        'state'     => link_state($row),
        'created'   => $row['created_at'],
        'views'     => (int)$row['view_count'],
        'lastView'  => $row['last_view_at'],
    ];
}

/**
 * Zählt einen Aufruf der Kundenseite. Jedes Neuladen zählt mit, es sind
 * Aufrufe, keine Personen. Die Passwortseite zählt nicht, der Admin auch nicht.
 */
function link_count_view(string $kind, array $row): void {
    if (is_admin()) {
        return;
    }
    $table = $kind === 's' ? 'shares' : 'requests';
    db_run("UPDATE $table SET view_count = view_count + 1, last_view_at = :t WHERE id = :id",
        [':t' => now_iso(), ':id' => (int)$row['id']]);
}

/* ============================================================
   Freigaben zum Herunterladen
   ============================================================ */

function share_get(int $id): array {
    $s = db_one('SELECT * FROM shares WHERE id = :id', [':id' => $id]);
    if (!$s) {
        throw new FileError('Link nicht gefunden', 404);
    }
    return $s;
}

function share_by_slug(string $slug): ?array {
    return valid_slug($slug) ? db_one('SELECT * FROM shares WHERE slug = :s', [':s' => $slug]) : null;
}

/** Freigegebene Knoten, die gerade nicht im Papierkorb liegen, sortiert. */
function share_roots(int $shareId): array {
    $rows = db_all('SELECT n.* FROM share_items si JOIN nodes n ON n.id = si.node_id WHERE si.share_id = :s', [':s' => $shareId]);
    return sort_nodes(array_values(array_filter($rows, fn($r) => node_is_live((int)$r['id']))));
}

function share_create(array $ids, array $in): array {
    $fields = link_fields($in);
    return db_tx(function () use ($ids, $fields) {
        $nodes = array_map('node_require_live', $ids);
        if ($fields['title'] === '') {
            $fields['title'] = count($nodes) === 1 ? $nodes[0]['name'] : $nodes[0]['name'] . ' + ' . (count($nodes) - 1) . ' weitere';
        }
        $id = db_insert('INSERT INTO shares (slug, title, note, password_hash, expires_at, created_at)
                         VALUES (:slug, :title, :note, :pw, :exp, :t)', [
            ':slug' => random_slug(), ':title' => $fields['title'], ':note' => $fields['note'],
            ':pw' => $fields['password_hash'] ?? null, ':exp' => $fields['expires_at'], ':t' => now_iso(),
        ]);
        foreach ($nodes as $n) {
            db_run('INSERT INTO share_items (share_id, node_id) VALUES (:s, :n)', [':s' => $id, ':n' => (int)$n['id']]);
        }
        return share_public(share_get($id));
    });
}

function share_update(int $id, array $in): array {
    $share = share_get($id);
    link_update('shares', $id, link_fields($in, $share));
    return share_public(share_get($id));
}

function share_delete(int $id): void {
    share_get($id);
    db_run('DELETE FROM shares WHERE id = :id', [':id' => $id]);
}

/** Für die Verwaltung. */
function share_public(array $s): array {
    $roots  = share_roots((int)$s['id']);
    $total  = share_totals($roots);
    $all    = (int)db_one('SELECT COUNT(*) c FROM share_items WHERE share_id = :s', [':s' => (int)$s['id']])['c'];
    return link_public_common($s, 's') + [
        'items'        => array_map(fn($r) => ['id' => (int)$r['id'], 'kind' => $r['kind'], 'name' => $r['name'],
                                               'path' => implode(' / ', array_column(folder_path($r['parent_id'] === null ? null : (int)$r['parent_id']), 'name'))], $roots),
        'missing'      => $all - count($roots),
        'size'         => $total['size'],
        'files'        => $total['files'],
        'downloads'    => (int)$s['download_count'],
        'lastDownload' => $s['last_download_at'],
    ];
}

function shares_list(): array {
    return array_map('share_public', db_all('SELECT * FROM shares ORDER BY created_at DESC, id DESC'));
}

/** Größe und Dateizahl über alle freigegebenen Knoten. */
function share_totals(array $roots): array {
    $totals = folder_totals(array_column(array_filter($roots, fn($r) => $r['kind'] === 'folder'), 'id'));
    $size = 0;
    $files = 0;
    foreach ($roots as $r) {
        if ($r['kind'] === 'folder') {
            $size  += $totals[(int)$r['id']]['size'] ?? 0;
            $files += $totals[(int)$r['id']]['files'] ?? 0;
        } else {
            $size += (int)$r['size'];
            $files++;
        }
    }
    return ['size' => $size, 'files' => $files];
}

/**
 * Prüft, ob $nodeId über die Freigabe erreichbar ist: Der Knoten selbst oder
 * ein Vorfahr ist freigegeben, und nichts auf dem Weg liegt im Papierkorb.
 * Gibt den Weg vom freigegebenen Knoten bis $nodeId zurück, oben zuerst.
 */
function share_resolve(array $share, int $nodeId): array {
    $chain = node_ancestors($nodeId);
    if (!$chain || array_filter($chain, fn($n) => $n['trashed_at'] !== null)) {
        throw new FileError('Nicht gefunden', 404);
    }
    $shared = array_flip(array_map('intval', array_column(
        db_all('SELECT node_id FROM share_items WHERE share_id = :s', [':s' => (int)$share['id']]), 'node_id')));
    $path = [];
    foreach ($chain as $n) {
        array_unshift($path, $n);
        if (isset($shared[(int)$n['id']])) {
            return $path;
        }
    }
    throw new FileError('Nicht gefunden', 404);
}

/**
 * Was der Kunde sieht: oberste Ebene ($folderId null) oder ein Ordner darin.
 * Gibt die Freigabe genau einen Ordner frei, ist dieser Ordner die oberste
 * Ebene. Sonst müsste der Kunde erst auf den einzigen Eintrag klicken.
 */
function share_list(array $share, ?int $folderId): array {
    $roots = share_roots((int)$share['id']);
    $home  = count($roots) === 1 && $roots[0]['kind'] === 'folder' ? (int)$roots[0]['id'] : null;
    if ($folderId === null && $home === null) {
        $totals = folder_totals(array_column(array_filter($roots, fn($r) => $r['kind'] === 'folder'), 'id'));
        return ['path' => [], 'items' => previews_attach(array_map(fn($r) => node_public($r, $totals), $roots))];
    }
    $folderId ??= $home;
    $path = share_resolve($share, $folderId);
    if (end($path)['id'] !== $folderId || node_get($folderId)['kind'] !== 'folder') {
        throw new FileError('Kein Ordner');
    }
    if ($home !== null) {
        array_shift($path);
    }
    return [
        'path'  => array_map(fn($n) => ['id' => (int)$n['id'], 'name' => $n['name']], $path),
        'items' => previews_attach(folder_list($folderId)),
    ];
}

/** Signierte Download-URL für eine Datei der Freigabe. Zählt mit. */
function share_download(array $share, int $nodeId): string {
    share_resolve($share, $nodeId);
    $node = node_get($nodeId);
    if ($node['kind'] !== 'file') {
        throw new FileError('Ordner lassen sich nicht direkt herunterladen');
    }
    $blob = db_one('SELECT key FROM blobs WHERE id = :id', [':id' => (int)$node['blob_id']]);
    db_run('UPDATE shares SET download_count = download_count + 1, last_download_at = :t WHERE id = :id',
        [':t' => now_iso(), ':id' => (int)$share['id']]);
    return cdn_download_url($blob['key'], $node['name'], 600);
}

/** Knoten-IDs aus $ids, die in einem aktiven Link freigegeben sind. */
function shared_node_ids(array $ids): array {
    if (!$ids) {
        return [];
    }
    $in = implode(',', array_map('intval', $ids));
    $rows = db_all("SELECT DISTINCT si.node_id, s.revoked_at, s.expires_at FROM share_items si JOIN shares s ON s.id = si.share_id
                    WHERE si.node_id IN ($in)");
    return array_values(array_unique(array_map(fn($r) => (int)$r['node_id'],
        array_filter($rows, fn($r) => link_state($r) === 'active'))));
}

/* ============================================================
   Upload-Seiten für Externe
   ============================================================ */

function request_get(int $id): array {
    $r = db_one('SELECT * FROM requests WHERE id = :id', [':id' => $id]);
    if (!$r) {
        throw new FileError('Link nicht gefunden', 404);
    }
    return $r;
}

function request_by_slug(string $slug): ?array {
    return valid_slug($slug) ? db_one('SELECT * FROM requests WHERE slug = :s', [':s' => $slug]) : null;
}

/** Wie link_state, dazu „gone“, wenn der Zielordner im Papierkorb liegt. */
function request_state(array $r): string {
    $state = link_state($r);
    return $state === 'active' && !node_is_live((int)$r['folder_id']) ? 'gone' : $state;
}

function request_source(array $r): string {
    return 'request:' . (int)$r['id'];
}

/** Grenze in Bytes aus GB, leer heißt keine. */
function request_limit(mixed $gb): ?int {
    if ($gb === null || $gb === '' || (float)$gb <= 0) {
        return null;
    }
    return (int)round((float)$gb * 1e9);
}

function request_create(int $folderId, array $in): array {
    $fields = link_fields($in);
    $limit  = request_limit($in['limitGb'] ?? null);
    return db_tx(function () use ($folderId, $fields, $limit) {
        $folder = node_require_live($folderId);
        if ($folder['kind'] !== 'folder') {
            throw new FileError('Upload-Links gibt es nur für Ordner');
        }
        $id = db_insert('INSERT INTO requests (slug, folder_id, title, note, password_hash, expires_at, max_bytes, created_at)
                         VALUES (:slug, :f, :title, :note, :pw, :exp, :max, :t)', [
            ':slug' => random_slug(), ':f' => $folderId, ':title' => $fields['title'] ?: $folder['name'], ':note' => $fields['note'],
            ':pw' => $fields['password_hash'] ?? null, ':exp' => $fields['expires_at'], ':max' => $limit, ':t' => now_iso(),
        ]);
        return request_public(request_get($id));
    });
}

function request_update(int $id, array $in): array {
    $r = request_get($id);
    $fields = link_fields($in, $r);
    if (array_key_exists('limitGb', $in)) {
        $fields['max_bytes'] = request_limit($in['limitGb']);
    }
    link_update('requests', $id, $fields);
    return request_public(request_get($id));
}

/** Löscht den Link. Offene Uploads darüber bricht der Cronjob nach 9 Tagen ab. */
function request_delete(int $id): void {
    request_get($id);
    db_run('DELETE FROM requests WHERE id = :id', [':id' => $id]);
}

function request_public(array $r): array {
    $folder = (int)$r['folder_id'];
    return link_public_common($r, 'u') + [
        'state'      => request_state($r),
        'folderId'   => $folder,
        'folder'     => implode(' / ', array_column(folder_path($folder), 'name')),
        'limit'      => $r['max_bytes'] === null ? null : (int)$r['max_bytes'],
        'uploads'    => (int)$r['upload_count'],
        'bytes'      => (int)$r['upload_bytes'],
        'lastUpload' => $r['last_upload_at'],
    ];
}

function requests_list(): array {
    return array_map('request_public', db_all('SELECT * FROM requests ORDER BY created_at DESC, id DESC'));
}

/** Ordner-IDs aus $ids mit aktivem Upload-Link. */
function request_folder_ids(array $ids): array {
    if (!$ids) {
        return [];
    }
    $in = implode(',', array_map('intval', $ids));
    $rows = db_all("SELECT folder_id, revoked_at, expires_at FROM requests WHERE folder_id IN ($in)");
    return array_values(array_unique(array_map(fn($r) => (int)$r['folder_id'],
        array_filter($rows, fn($r) => link_state($r) === 'active'))));
}

/**
 * Upload über die Seite starten. Bei einer Grenze zählt, was schon da ist,
 * plus alles, was gerade offen ist. Eine Fortsetzung prüft upload_start
 * nicht erneut.
 */
function request_upload_start(array $r, string $relPath, int $size, string $mime, int $lastModified): array {
    $source = request_source($r);
    $admit = function (int $size) use ($r, $source) {
        if ($r['max_bytes'] === null) {
            return;
        }
        $open = (int)db_one('SELECT COALESCE(SUM(size), 0) s FROM uploads WHERE source = :s', [':s' => $source])['s'];
        if ((int)$r['upload_bytes'] + $open + $size > (int)$r['max_bytes']) {
            throw new FileError('Das passt nicht mehr in die vereinbarte Menge. Bitte bei Max melden.', 413);
        }
    };
    $out = upload_start((int)$r['folder_id'], $relPath, $size, $mime, $lastModified, $source, $admit);
    if (!empty($out['done'])) {
        request_count_upload($r, $size);
    }
    return $out;
}

function request_upload_complete(array $r, int $uploadId): array {
    $size = (int)upload_get($uploadId, request_source($r))['size'];
    $out = upload_complete($uploadId, request_source($r));
    request_count_upload($r, $size);
    return $out;
}

function request_count_upload(array $r, int $size): void {
    db_run('UPDATE requests SET upload_count = upload_count + 1, upload_bytes = upload_bytes + :b, last_upload_at = :t WHERE id = :id',
        [':b' => $size, ':t' => now_iso(), ':id' => (int)$r['id']]);
}
