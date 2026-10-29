<?php
declare(strict_types=1);

/*
 * Admin-Endpunkte (JSON). index.php prüft Login und CSRF vorher.
 */

/** Fehler aus files.php und s3.php als JSON ausgeben. Auch für die öffentlichen Seiten. */
function api_run(callable $fn): never {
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
    api_run(function () use ($id, $foldersOnly) {
        folder_require($id);
        $items = folder_list($id, $foldersOnly);
        if (!$foldersOnly) {
            $items = previews_attach($items);
            // Markierung in der Liste: freigegeben bzw. Upload-Link aktiv.
            $ids      = array_column($items, 'id');
            $shared   = array_flip(shared_node_ids($ids));
            $requests = array_flip(request_folder_ids($ids));
            foreach ($items as &$item) {
                $item['shared']  = isset($shared[$item['id']]);
                $item['request'] = isset($requests[$item['id']]);
            }
            unset($item);
        }
        return ['id' => $id, 'path' => folder_path($id), 'items' => $items];
    });
}

function handle_folder_create(array $in): never {
    api_run(fn() => ['id' => folder_create(opt_folder_id($in['parentId'] ?? null), (string)($in['name'] ?? ''))]);
}

function handle_rename(array $in): never {
    api_run(fn() => ['name' => node_rename((int)($in['id'] ?? 0), (string)($in['name'] ?? ''))]);
}

function handle_move(array $in): never {
    api_run(fn() => ['moved' => nodes_move(clean_ids($in['ids'] ?? []), opt_folder_id($in['targetId'] ?? null))]);
}

function handle_copy(array $in): never {
    api_run(fn() => ['copied' => nodes_copy(clean_ids($in['ids'] ?? []), opt_folder_id($in['targetId'] ?? null))]);
}

function handle_trash(array $in): never {
    api_run(fn() => ['trashed' => nodes_trash(clean_ids($in['ids'] ?? []))]);
}

/** Beim Öffnen des Papierkorbs räumt der Server auch gleich Abgelaufenes weg. */
function handle_trash_list(): never {
    api_run(function () {
        if (trash_purge(null, (int)config()['TRASH_DAYS'])) {
            files_gc_blobs('s3_delete', 50);
        }
        return ['items' => trash_list(), 'days' => (int)config()['TRASH_DAYS']];
    });
}

function handle_restore(array $in): never {
    api_run(fn() => ['restored' => trash_restore(clean_ids($in['ids'] ?? []))]);
}

function handle_purge(array $in): never {
    api_run(function () use ($in) {
        $purged = ($in['all'] ?? false) === true ? trash_purge(null, 0) : trash_purge(clean_ids($in['ids'] ?? []));
        return ['purged' => $purged, 'blobsDeleted' => files_gc_blobs('s3_delete', 200)];
    });
}

function handle_download(array $in): never {
    api_run(function () use ($in) {
        $node = node_require_live((int)($in['id'] ?? 0));
        if ($node['kind'] !== 'file') {
            throw new FileError('Ordner lassen sich nicht direkt herunterladen');
        }
        $blob = db_one('SELECT key FROM blobs WHERE id = :id', [':id' => (int)$node['blob_id']]);
        return ['url' => cdn_download_url($blob['key'], $node['name'], 600)];
    });
}

function handle_uploads_list(): never {
    api_run(fn() => ['uploads' => uploads_open()]);
}

function handle_upload_start(array $in): never {
    api_run(fn() => upload_start(
        opt_folder_id($in['parentId'] ?? null),
        (string)($in['relPath'] ?? ''),
        (int)($in['size'] ?? -1),
        (string)($in['type'] ?? ''),
        (int)($in['lastModified'] ?? 0),
    ));
}

function handle_upload_sign(int $id, array $in): never {
    api_run(fn() => upload_sign($id, $in['parts'] ?? []));
}

function handle_upload_complete(int $id): never {
    api_run(fn() => upload_complete($id));
}

function handle_upload_abort(int $id): never {
    api_run(function () use ($id) {
        upload_abort($id);
        return ['ok' => true];
    });
}

function handle_preview(int $id): never {
    api_run(fn() => ['stored' => preview_store($id, preview_body(), preview_meta_from_query(), 'preview_put_s3')]);
}

/* ---------- Links ---------- */

function handle_links_list(): never {
    api_run(fn() => ['shares' => shares_list(), 'requests' => requests_list()]);
}

function handle_share_create(array $in): never {
    api_run(fn() => ['share' => share_create(clean_ids($in['ids'] ?? []), $in)]);
}

function handle_share_update(int $id, array $in): never {
    api_run(fn() => ['share' => share_update($id, $in)]);
}

function handle_share_delete(int $id): never {
    api_run(function () use ($id) {
        share_delete($id);
        return ['ok' => true];
    });
}

function handle_request_create(array $in): never {
    api_run(fn() => ['request' => request_create((int)($in['folderId'] ?? 0), $in)]);
}

function handle_request_update(int $id, array $in): never {
    api_run(fn() => ['request' => request_update($id, $in)]);
}

function handle_request_delete(int $id): never {
    api_run(function () use ($id) {
        request_delete($id);
        return ['ok' => true];
    });
}
