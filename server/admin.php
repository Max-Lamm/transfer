<?php
declare(strict_types=1);

/*
 * Admin-Endpunkte (JSON). index.php prüft Login und CSRF vorher.
 */

/** Fehler aus files.php und s3.php als JSON ausgeben. */
function admin_run(callable $fn): never {
    try {
        json_out($fn());
    } catch (FileError $e) {
        json_fail($e->status, $e->getMessage());
    } catch (S3Error $e) {
        error_log('transfer: ' . $e->getMessage());
        json_fail(502, 'Bunny: ' . $e->getMessage());
    }
}

/** Ordner-ID aus der Anfrage. Fehlt sie oder ist sie 0, ist die Wurzel gemeint. */
function opt_folder_id(mixed $v): ?int {
    return ($v === null || $v === '' || (int)$v <= 0) ? null : (int)$v;
}

function handle_folder_get(?int $id, bool $foldersOnly): never {
    admin_run(function () use ($id, $foldersOnly) {
        folder_require($id);
        return ['id' => $id, 'path' => folder_path($id), 'items' => folder_list($id, $foldersOnly)];
    });
}

function handle_folder_create(array $in): never {
    admin_run(fn() => ['id' => folder_create(opt_folder_id($in['parentId'] ?? null), (string)($in['name'] ?? ''))]);
}

function handle_rename(array $in): never {
    admin_run(fn() => ['name' => node_rename((int)($in['id'] ?? 0), (string)($in['name'] ?? ''))]);
}

function handle_move(array $in): never {
    admin_run(fn() => ['moved' => nodes_move(clean_ids($in['ids'] ?? []), opt_folder_id($in['targetId'] ?? null))]);
}

function handle_copy(array $in): never {
    admin_run(fn() => ['copied' => nodes_copy(clean_ids($in['ids'] ?? []), opt_folder_id($in['targetId'] ?? null))]);
}

function handle_trash(array $in): never {
    admin_run(fn() => ['trashed' => nodes_trash(clean_ids($in['ids'] ?? []))]);
}

/** Beim Öffnen des Papierkorbs räumt der Server auch gleich Abgelaufenes weg. */
function handle_trash_list(): never {
    admin_run(function () {
        if (trash_purge(null, (int)config()['TRASH_DAYS'])) {
            files_gc_blobs('s3_delete', 50);
        }
        return ['items' => trash_list(), 'days' => (int)config()['TRASH_DAYS']];
    });
}

function handle_restore(array $in): never {
    admin_run(fn() => ['restored' => trash_restore(clean_ids($in['ids'] ?? []))]);
}

function handle_purge(array $in): never {
    admin_run(function () use ($in) {
        $purged = ($in['all'] ?? false) === true ? trash_purge(null, 0) : trash_purge(clean_ids($in['ids'] ?? []));
        return ['purged' => $purged, 'blobsDeleted' => files_gc_blobs('s3_delete', 200)];
    });
}

function handle_download(array $in): never {
    admin_run(function () use ($in) {
        $node = node_require_live((int)($in['id'] ?? 0));
        if ($node['kind'] !== 'file') {
            throw new FileError('Ordner lassen sich nicht direkt herunterladen');
        }
        $blob = db_one('SELECT key FROM blobs WHERE id = :id', [':id' => (int)$node['blob_id']]);
        return ['url' => cdn_download_url($blob['key'], $node['name'], 600)];
    });
}

function handle_uploads_list(): never {
    admin_run(fn() => ['uploads' => uploads_open()]);
}

function handle_upload_start(array $in): never {
    admin_run(fn() => upload_start(
        opt_folder_id($in['parentId'] ?? null),
        (string)($in['relPath'] ?? ''),
        (int)($in['size'] ?? -1),
        (string)($in['type'] ?? ''),
        (int)($in['lastModified'] ?? 0),
    ));
}

function handle_upload_sign(int $id, array $in): never {
    admin_run(fn() => upload_sign($id, $in['parts'] ?? []));
}

function handle_upload_complete(int $id): never {
    admin_run(fn() => upload_complete($id));
}

function handle_upload_abort(int $id): never {
    admin_run(function () use ($id) {
        upload_abort($id);
        return ['ok' => true];
    });
}
