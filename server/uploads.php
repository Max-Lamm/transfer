<?php
declare(strict_types=1);

/*
 * Uploads: S3-Multipart aus dem Browser direkt zu Bunny.
 *
 *   upload_start     legt an oder findet einen offenen Upload derselben Datei
 *   upload_sign      presigned URLs für einzelne Stücke
 *   upload_complete  schließt bei Bunny ab und legt die Datei im Baum an
 *
 * Ein offener Upload hängt am Fingerabdruck aus Zielordner, relativem Pfad,
 * Größe und Änderungszeit. Wer dieselbe Datei erneut in denselben Ordner
 * zieht, macht dort weiter, auch von einem anderen Rechner aus.
 */

const UPLOAD_SIGN_TTL  = 6 * 3600;
const UPLOAD_SIGN_MAX  = 100;
const UPLOAD_MAX_DEPTH = 32;

/** "A001/CLIP/x.mov" → ['A001', 'CLIP', 'x.mov'], jeder Teil geprüft. */
function clean_rel_path(string $relPath): array {
    $parts = array_values(array_filter(explode('/', str_replace('\\', '/', $relPath)), fn($p) => $p !== ''));
    if (!$parts || count($parts) > UPLOAD_MAX_DEPTH) {
        throw new FileError('Ungültiger Pfad');
    }
    return array_map('clean_name', $parts);
}

function upload_fingerprint(string $source, ?int $parent, string $relPath, int $size, int $lastModified): string {
    return hash('sha256', implode("\0", [$source, (string)$parent, $relPath, (string)$size, (string)$lastModified]));
}

function upload_get(int $id, string $source = 'admin'): array {
    $u = db_one('SELECT * FROM uploads WHERE id = :id AND source = :s', [':id' => $id, ':s' => $source]);
    if (!$u) {
        throw new FileError('Upload nicht gefunden', 404);
    }
    return $u;
}

function upload_public(array $u, array $doneParts = []): array {
    return [
        'id'        => (int)$u['id'],
        'relPath'   => $u['rel_path'],
        'size'      => (int)$u['size'],
        'partSize'  => (int)$u['part_size'],
        'partCount' => max(1, (int)ceil($u['size'] / $u['part_size'])),
        'doneParts' => $doneParts,
        'created'   => $u['created_at'],
        'folder'    => implode(' / ', array_column(folder_path($u['parent_id'] === null ? null : (int)$u['parent_id']), 'name')),
    ];
}

/** Stücke, die schon vollständig bei Bunny liegen. Abgerissene zählen nicht. */
function upload_done_parts(array $u): array {
    $partSize = (int)$u['part_size'];
    $size     = (int)$u['size'];
    $done     = [];
    foreach (s3_list_parts($u['key'], $u['upload_id']) as $n => $p) {
        if ($p['size'] === min($partSize, $size - ($n - 1) * $partSize)) {
            $done[] = $n;
        }
    }
    return $done;
}

/**
 * Neuer Upload oder Fortsetzung. Leere Dateien legt der Server sofort selbst
 * an, denn ein Multipart-Upload ohne Stück gibt es bei S3 nicht. $admit
 * prüft einen neuen Upload vorab (Grenze der Upload-Seite) und wirft, wenn er
 * nicht passt.
 */
function upload_start(?int $parent, string $relPath, int $size, string $mime, int $lastModified, string $source = 'admin', ?callable $admit = null): array {
    folder_require($parent);
    $segments = clean_rel_path($relPath);
    $relPath  = implode('/', $segments);
    if ($size < 0) {
        throw new FileError('Ungültige Größe');
    }
    if (!preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $mime)) {
        $mime = 'application/octet-stream';
    }

    $fp = upload_fingerprint($source, $parent, $relPath, $size, $lastModified);
    $existing = db_one('SELECT * FROM uploads WHERE fingerprint = :f', [':f' => $fp]);
    if ($existing) {
        try {
            return upload_public($existing, upload_done_parts($existing)) + ['resumed' => true];
        } catch (S3Error $e) {
            if ($e->status !== 404) {
                throw $e;
            }
            // Bei Bunny verfallen (10 Tage) oder schon abgeschlossen: neu anfangen.
            db_run('DELETE FROM uploads WHERE id = :id', [':id' => (int)$existing['id']]);
        }
    }

    // Nur neue Uploads prüfen, eine Fortsetzung ist schon zugelassen.
    if ($admit !== null) {
        $admit($size);
    }
    // Flach, ohne Ordner pro Datei: Bunny Storage legt Ordner wirklich an und
    // lässt sie leer stehen, wenn die Datei gelöscht wird.
    $key = 'f/' . bin2hex(random_bytes(8)) . '-' . key_safe_name(end($segments));
    if ($size === 0) {
        s3_request('PUT', $key, [], '', ['content-type' => $mime]);
        $node = upload_finish_tree($key, $parent, $segments, 0, $mime);
        return ['done' => true, 'node' => $node];
    }

    $uploadId = s3_create_multipart($key, $mime);
    $id = db_insert('INSERT INTO uploads (key, upload_id, parent_id, rel_path, size, mime, part_size, fingerprint, source, created_at)
                     VALUES (:k, :u, :p, :r, :s, :m, :ps, :f, :src, :t)', [
        ':k' => $key, ':u' => $uploadId, ':p' => $parent, ':r' => $relPath, ':s' => $size, ':m' => $mime,
        ':ps' => s3_part_size($size), ':f' => $fp, ':src' => $source, ':t' => now_iso(),
    ]);
    return upload_public(upload_get($id, $source)) + ['resumed' => false];
}

function upload_sign(int $id, mixed $parts, string $source = 'admin'): array {
    $u     = upload_get($id, $source);
    $count = max(1, (int)ceil($u['size'] / $u['part_size']));
    $parts = array_values(array_unique(array_map('intval', (array)$parts)));
    if (!$parts || count($parts) > UPLOAD_SIGN_MAX) {
        throw new FileError('Zwischen 1 und ' . UPLOAD_SIGN_MAX . ' Stücke pro Anfrage');
    }
    $urls = [];
    foreach ($parts as $n) {
        if ($n < 1 || $n > $count) {
            throw new FileError("Ungültige Stücknummer $n");
        }
        $urls[$n] = s3_presign_part($u['key'], $u['upload_id'], $n, UPLOAD_SIGN_TTL);
    }
    return ['urls' => $urls, 'expiresIn' => UPLOAD_SIGN_TTL];
}

/**
 * Schließt bei Bunny ab und legt die Datei an. Ging die Antwort auf einen
 * früheren Abschluss verloren, meldet Bunny den Upload als unbekannt. Liegt
 * das Objekt dann in voller Größe da, gilt der Upload als fertig.
 */
function upload_complete(int $id, string $source = 'admin'): array {
    $u     = upload_get($id, $source);
    $size  = (int)$u['size'];
    $count = max(1, (int)ceil($size / $u['part_size']));
    try {
        $parts   = s3_list_parts($u['key'], $u['upload_id']);
        $missing = array_values(array_diff(range(1, $count), array_keys($parts)));
        if ($missing) {
            throw new FileError('Es fehlen noch ' . count($missing) . ' Stücke', 409);
        }
        s3_complete_multipart($u['key'], $u['upload_id'], array_intersect_key($parts, array_flip(range(1, $count))));
    } catch (S3Error $e) {
        if ($e->status !== 404) {
            throw $e;
        }
    }
    $actual = s3_head_size($u['key']);
    if ($actual !== $size) {
        throw new FileError('Bunny meldet ' . var_export($actual, true) . " Bytes statt $size", 502);
    }
    $parent = $u['parent_id'] === null ? null : (int)$u['parent_id'];
    $node   = upload_finish_tree($u['key'], $parent, explode('/', $u['rel_path']), $size, $u['mime'], (int)$u['id']);
    return ['done' => true, 'node' => $node];
}

/**
 * Blob und Datei anlegen, Ordnerkette aus dem relativen Pfad dazu. Liegt der
 * Zielordner inzwischen im Papierkorb, landet alles in der Wurzel.
 */
function upload_finish_tree(string $key, ?int $parent, array $segments, int $size, string $mime, ?int $uploadId = null): array {
    return db_tx(function () use ($key, $parent, $segments, $size, $mime, $uploadId) {
        if ($parent !== null && !node_is_live($parent)) {
            $parent = null;
        }
        $name   = array_pop($segments);
        $folder = folder_ensure_path($parent, $segments);
        $blob   = db_insert('INSERT INTO blobs (key, size, mime, created_at) VALUES (:k, :s, :m, :t)',
            [':k' => $key, ':s' => $size, ':m' => $mime, ':t' => now_iso()]);
        [$nodeId, $finalName] = file_create($folder, $name, $blob, $size);
        if ($uploadId !== null) {
            db_run('DELETE FROM uploads WHERE id = :id', [':id' => $uploadId]);
        }
        return ['id' => $nodeId, 'name' => $finalName, 'folderId' => $folder];
    });
}

function upload_abort(int $id, string $source = 'admin'): void {
    $u = upload_get($id, $source);
    s3_abort_multipart($u['key'], $u['upload_id']);
    db_run('DELETE FROM uploads WHERE id = :id', [':id' => $id]);
}

function uploads_open(string $source = 'admin'): array {
    return array_map('upload_public', db_all('SELECT * FROM uploads WHERE source = :s ORDER BY created_at DESC', [':s' => $source]));
}

/** Für den Cronjob: Uploads verwerfen, die länger als $days offen sind. */
function uploads_expire(int $days): int {
    $cutoff = gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400);
    $count = 0;
    foreach (db_all('SELECT * FROM uploads WHERE created_at < :c', [':c' => $cutoff]) as $u) {
        try {
            s3_abort_multipart($u['key'], $u['upload_id']);
        } catch (S3Error $e) {
            error_log('transfer: Upload ' . $u['key'] . ' nicht abgebrochen: ' . $e->getMessage());
            continue;
        }
        db_run('DELETE FROM uploads WHERE id = :id', [':id' => (int)$u['id']]);
        $count++;
    }
    return $count;
}
