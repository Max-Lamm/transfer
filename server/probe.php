<?php
declare(strict_types=1);

/*
 * Machbarkeitstest: Multipart-Upload aus dem Browser direkt zu Bunny (S3)
 * und signierter Download über die Pull Zone. Nur für den Admin, nur unter
 * dem Präfix probe/. Fliegt raus, sobald die App steht.
 */

const PROBE_PREFIX   = 'probe/';
const PROBE_SIGN_TTL = 6 * 3600;   // Stück-URLs: reicht für einen langsamen Upload, wird bei Bedarf neu geholt
const PROBE_SIGN_MAX = 100;        // Stück-URLs pro Anfrage

function probe_key(array $in): string {
    $key = (string)($in['key'] ?? '');
    if (!valid_key($key, PROBE_PREFIX)) {
        json_fail(400, 'Ungültiger Key');
    }
    return $key;
}

function probe_upload_id(array $in): string {
    $id = (string)($in['uploadId'] ?? '');
    if ($id === '' || strlen($id) > 512 || !preg_match('/^[A-Za-z0-9._~=+\/-]+$/', $id)) {
        json_fail(400, 'Ungültige UploadId');
    }
    return $id;
}

/** Fängt S3Error und gibt sie als JSON aus, damit die Testseite sie anzeigt. */
function probe_run(callable $fn): never {
    try {
        json_out($fn());
    } catch (S3Error $e) {
        json_fail(502, $e->getMessage());
    }
}

function handle_probe_ping(): never {
    probe_run(fn() => ['ok' => true, 'objects' => s3_list(PROBE_PREFIX, 50)]);
}

function handle_probe_create(array $in): never {
    $name = trim((string)($in['name'] ?? ''));
    $size = (int)($in['size'] ?? 0);
    $type = (string)($in['type'] ?? '');
    if ($name === '' || $size <= 0) {
        json_fail(400, 'Name und Größe fehlen');
    }
    if (!preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $type)) {
        $type = 'application/octet-stream';
    }
    $key      = PROBE_PREFIX . bin2hex(random_bytes(8)) . '/' . key_safe_name($name);
    $partSize = s3_part_size($size);
    probe_run(fn() => [
        'key'       => $key,
        'uploadId'  => s3_create_multipart($key, $type),
        'partSize'  => $partSize,
        'partCount' => (int)ceil($size / $partSize),
    ]);
}

function handle_probe_sign(array $in): never {
    $key   = probe_key($in);
    $id    = probe_upload_id($in);
    $parts = array_values(array_unique(array_map('intval', (array)($in['parts'] ?? []))));
    if (!$parts || count($parts) > PROBE_SIGN_MAX) {
        json_fail(400, 'Zwischen 1 und ' . PROBE_SIGN_MAX . ' Stücke pro Anfrage');
    }
    $urls = [];
    foreach ($parts as $n) {
        if ($n < 1 || $n > S3_MAX_PARTS) {
            json_fail(400, "Ungültige Stücknummer $n");
        }
        $urls[$n] = s3_presign_part($key, $id, $n, PROBE_SIGN_TTL);
    }
    json_out(['urls' => $urls, 'expiresIn' => PROBE_SIGN_TTL]);
}

function handle_probe_parts(array $in): never {
    $key = probe_key($in);
    $id  = probe_upload_id($in);
    probe_run(function () use ($key, $id) {
        $out = [];
        foreach (s3_list_parts($key, $id) as $n => $p) {
            $out[] = ['n' => $n, 'size' => $p['size']];
        }
        return ['parts' => $out];
    });
}

/**
 * Schließt den Upload ab. Die ETags holt der Server selbst per ListParts,
 * so hängt nichts davon ab, ob der Browser den ETag-Header lesen darf.
 */
function handle_probe_complete(array $in): never {
    $key       = probe_key($in);
    $id        = probe_upload_id($in);
    $partCount = (int)($in['partCount'] ?? 0);
    $size      = (int)($in['size'] ?? 0);
    probe_run(function () use ($key, $id, $partCount, $size) {
        $parts   = s3_list_parts($key, $id);
        $missing = array_values(array_diff(range(1, max(1, $partCount)), array_keys($parts)));
        if ($missing) {
            throw new S3Error('Es fehlen noch Stücke: ' . implode(', ', array_slice($missing, 0, 20)));
        }
        $t = microtime(true);
        s3_complete_multipart($key, $id, $parts);
        $final = s3_head_size($key);
        return [
            'ok'         => $final === $size,
            'size'       => $final,
            'expected'   => $size,
            'completeMs' => (int)round((microtime(true) - $t) * 1000),
        ];
    });
}

function handle_probe_abort(array $in): never {
    $key = probe_key($in);
    $id  = probe_upload_id($in);
    probe_run(function () use ($key, $id) {
        s3_abort_multipart($key, $id);
        return ['ok' => true];
    });
}

function handle_probe_download(array $in): never {
    $key  = probe_key($in);
    $name = (string)($in['name'] ?? basename($key));
    json_out(['url' => cdn_download_url($key, $name, 600), 'filename' => download_filename($name)]);
}

function handle_probe_delete(array $in): never {
    $key = probe_key($in);
    probe_run(function () use ($key) {
        s3_delete($key);
        return ['ok' => true];
    });
}
