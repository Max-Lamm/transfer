<?php
declare(strict_types=1);

/*
 * Vorschaubilder. Der Browser erzeugt sie beim Hochladen selbst, aus dem
 * Bild oder einem Frame des Videos, und schickt ein kleines JPEG. Der
 * Server legt es bei Bunny unter p/<zufall>.jpg ab und hängt es an den
 * Blob. Kopien teilen sich den Blob und damit auch die Vorschau. Gelöscht
 * wird die Vorschau zusammen mit dem Blob (files_gc_blobs).
 *
 * Bilder, die der Browser nicht lesen kann (RAW, ProRes in Chrome …),
 * bekommen keine Vorschau. Die Ansicht zeigt dann ein Symbol.
 */

const PREVIEW_MAX_BYTES = 512 * 1024;
const PREVIEW_MAX_SIDE  = 1024;

/** Nimmt das JPEG an. Gibt false zurück, wenn der Blob schon eine Vorschau hat. */
function preview_store(int $nodeId, string $jpeg, array $meta, callable $put): bool {
    $node = node_require_live($nodeId);
    if ($node['kind'] !== 'file') {
        throw new FileError('Nur Dateien haben eine Vorschau');
    }
    if ($jpeg === '' || strlen($jpeg) > PREVIEW_MAX_BYTES) {
        throw new FileError('Vorschau zu groß', 413);
    }
    $info = getimagesizefromstring($jpeg);
    if (!$info || $info[2] !== IMAGETYPE_JPEG || $info[0] > PREVIEW_MAX_SIDE || $info[1] > PREVIEW_MAX_SIDE) {
        throw new FileError('Vorschau muss ein JPEG bis ' . PREVIEW_MAX_SIDE . ' px sein');
    }
    $blobId = (int)$node['blob_id'];
    if (db_one('SELECT 1 FROM previews WHERE blob_id = :b', [':b' => $blobId])) {
        return false;
    }
    $key = 'p/' . bin2hex(random_bytes(8)) . '.jpg';
    $put($key, $jpeg);
    $dim = fn($v) => is_numeric($v) && $v > 0 && $v < 100000 ? (int)$v : null;
    $dur = is_numeric($meta['duration'] ?? null) && $meta['duration'] > 0 && $meta['duration'] < 1e6 ? round((float)$meta['duration'], 2) : null;
    db_run('INSERT OR IGNORE INTO previews (blob_id, key, width, height, duration, created_at) VALUES (:b, :k, :w, :h, :d, :t)', [
        ':b' => $blobId, ':k' => $key, ':w' => $dim($meta['w'] ?? null), ':h' => $dim($meta['h'] ?? null),
        ':d' => $dur === null ? null : (string)$dur, ':t' => now_iso(),
    ]);
    return true;
}

function preview_put_s3(string $key, string $jpeg): void {
    s3_request('PUT', $key, [], $jpeg, ['content-type' => 'image/jpeg']);
}

/**
 * Vorschau-URL, signiert über die Pull Zone. Der Ablauf springt nur einmal
 * am Tag, damit der Browser das Bild zwischen zwei Aufrufen im Cache behält.
 */
function preview_url(string $key): string {
    $c = config();
    $expires = (intdiv(time(), 86400) + 2) * 86400;
    return bunny_sign_url('https://' . $c['CDN_HOST'] . '/' . $key, $c['CDN_TOKEN_KEY'], $expires);
}

/** Hängt an Dateien der Liste thumb, duration, w, h an (aus node_public-Einträgen). */
function previews_attach(array $items): array {
    $ids = array_column(array_filter($items, fn($i) => $i['kind'] === 'file'), 'id');
    if (!$ids) {
        return $items;
    }
    $rows = db_all('SELECT n.id, p.key, p.width, p.height, p.duration FROM nodes n JOIN previews p ON p.blob_id = n.blob_id
                    WHERE n.id IN (' . implode(',', array_map('intval', $ids)) . ')');
    $by = array_column($rows, null, 'id');
    foreach ($items as &$item) {
        if (isset($by[$item['id']])) {
            $p = $by[$item['id']];
            $item['thumb'] = preview_url($p['key']);
            $item['w'] = $p['width'] === null ? null : (int)$p['width'];
            $item['h'] = $p['height'] === null ? null : (int)$p['height'];
            $item['duration'] = $p['duration'] === null ? null : (float)$p['duration'];
        }
    }
    unset($item);
    return $items;
}

/** Metadaten aus der Anfrage (Query): w, h, duration. */
function preview_meta_from_query(): array {
    return ['w' => $_GET['w'] ?? null, 'h' => $_GET['h'] ?? null, 'duration' => $_GET['duration'] ?? null];
}

function preview_body(): string {
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > PREVIEW_MAX_BYTES) {
        throw new FileError('Vorschau zu groß', 413);
    }
    return (string)file_get_contents('php://input', false, null, 0, PREVIEW_MAX_BYTES + 1);
}
