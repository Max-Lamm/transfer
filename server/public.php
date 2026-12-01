<?php
declare(strict_types=1);

/*
 * Öffentliche Seiten: /s/<slug> (Herunterladen) und /u/<slug> (Upload für
 * Externe). Hat ein Link ein Passwort, braucht jeder Endpunkt die Freigabe
 * in der Session, nicht nur die Seite. Sonst ließen sich Liste oder
 * Download-URLs am Passwort vorbei direkt abrufen.
 */

const LINK_KINDS = ['s' => 'share', 'u' => 'request'];

function link_load(string $kind, string $slug): ?array {
    return $kind === 's' ? share_by_slug($slug) : request_by_slug($slug);
}

function link_state_for(string $kind, ?array $row): string {
    if ($row === null) {
        return 'missing';
    }
    return $kind === 's' ? link_state($row) : request_state($row);
}

function link_session_key(string $kind, array $row): string {
    return $kind . ':' . $row['slug'];
}

/** Freigegeben ohne Passwort, für den Admin und nach Eingabe in der aktuellen password_version. */
function link_unlocked(string $kind, array $row): bool {
    if ($row['password_hash'] === null || is_admin()) {
        return true;
    }
    return ($_SESSION['unlocked'][link_session_key($kind, $row)] ?? null) === (int)$row['password_version'];
}

/** Größe wie im Browser (fmtSize): Dezimal-Einheiten, deutsches Komma. */
function fmt_size(int $b): string {
    if ($b < 1000) {
        return "$b B";
    }
    $units = ['KB', 'MB', 'GB', 'TB'];
    $v = (float)$b;
    $i = -1;
    do {
        $v /= 1000;
        $i++;
    } while ($v >= 1000 && $i < count($units) - 1);
    $s = number_format($v, $v < 10 ? 1 : 0, ',', '.');
    return (str_ends_with($s, ',0') ? substr($s, 0, -2) : $s) . ' ' . $units[$i];
}

function public_headers(): void {
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    header('X-Robots-Tag: noindex, nofollow');
}

/** GET /s/<slug> bzw. /u/<slug> */
function public_page(string $kind, string $slug): never {
    public_headers();
    $row   = link_load($kind, $slug);
    $state = link_state_for($kind, $row);
    $csrf  = csrf_token();
    if ($state !== 'active') {
        http_response_code($state === 'missing' ? 404 : 410);
        $view = 'gone';
    } elseif (!link_unlocked($kind, $row)) {
        $view = 'locked';
    } else {
        $view = LINK_KINDS[$kind];
        link_count_view($kind, $row);
    }
    $link = $row;
    $info = match ($view) {
        'share'   => share_page_info($row),
        'request' => request_page_info($row),
        default   => null,
    };
    require __DIR__ . '/views/public.php';
    exit;
}

function share_page_info(array $s): array {
    $total = share_totals(share_roots((int)$s['id']));
    return ['title' => $s['title'], 'note' => $s['note'], 'expires' => $s['expires_at'], 'size' => $total['size'], 'files' => $total['files']];
}

function request_page_info(array $r): array {
    $left = $r['max_bytes'] === null ? null : max(0, (int)$r['max_bytes'] - (int)$r['upload_bytes']);
    return ['title' => $r['title'], 'note' => $r['note'], 'expires' => $r['expires_at'], 'left' => $left];
}

/** POST /s|u/<slug>/unlock */
function public_unlock(string $kind, array $row, array $in): never {
    if ($row['password_hash'] === null) {
        json_out(['ok' => true]);
    }
    // Wie beim Admin-Login zählen nur Fehlversuche.
    if (rate_limit_exceeded('unlock', 10, 900)) {
        json_fail(429, 'Zu viele Fehlversuche, bitte 15 Minuten warten.');
    }
    if (!password_verify((string)($in['password'] ?? ''), $row['password_hash'])) {
        rate_limit_count('unlock', 900);
        json_fail(401, 'Falsches Passwort');
    }
    session_regenerate_id(true);
    $_SESSION['unlocked'][link_session_key($kind, $row)] = (int)$row['password_version'];
    json_out(['ok' => true]);
}

/**
 * Alles unter /s|u/<slug>/… außer der Seite selbst. Für laufende Uploads
 * reicht ein abgelaufener Link noch (sonst bräche eine große Datei kurz vor
 * Schluss ab), ein beendeter nicht.
 */
function public_api(string $kind, string $slug, string $route, string $method): never {
    public_headers();
    $row   = link_load($kind, $slug);
    $state = link_state_for($kind, $row);
    $inFlight = $kind === 'u' && $state === 'expired' && preg_match('#^/api/uploads/\d+/#', $route);
    if ($state !== 'active' && !$inFlight) {
        json_fail($state === 'missing' ? 404 : 410, match ($state) {
            'expired' => 'Dieser Link ist abgelaufen.',
            'revoked' => 'Dieser Link wurde beendet.',
            default   => 'Diesen Link gibt es nicht mehr.',
        });
    }
    $in = [];
    if ($method === 'POST') {
        require_csrf();
        $in = $route === '/api/preview' ? [] : read_json_body();
    }
    if ($route === '/unlock' && $method === 'POST') {
        public_unlock($kind, $row, $in);
    }
    if (!link_unlocked($kind, $row)) {
        json_fail(403, 'Passwort erforderlich');
    }

    if ($kind === 's') {
        match (true) {
            $route === '/api/list' && $method === 'GET'
                => api_run(fn() => share_list($row, opt_folder_id($_GET['id'] ?? null))),
            $route === '/api/download' && $method === 'POST'
                => api_run(fn() => ['url' => share_download($row, (int)($in['id'] ?? 0))]),
            default => null,
        };
    } else {
        $source = request_source($row);
        // Eine Vorschau darf nur die Sitzung schicken, die die Datei hochgeladen hat.
        $own = function (array $out) use ($row) {
            if (!empty($out['node']['id'])) {
                $_SESSION['uploaded'][$row['slug']][] = (int)$out['node']['id'];
            }
            return $out;
        };
        if ($route === '/api/uploads' && $method === 'POST') {
            api_run(fn() => $own(request_upload_start($row,
                (string)($in['relPath'] ?? ''), (int)($in['size'] ?? -1), (string)($in['type'] ?? ''), (int)($in['lastModified'] ?? 0))));
        }
        if ($route === '/api/preview' && $method === 'POST') {
            $id = (int)($_GET['id'] ?? 0);
            if (!in_array($id, $_SESSION['uploaded'][$row['slug']] ?? [], true)) {
                json_fail(403, 'Nicht erlaubt');
            }
            api_run(fn() => ['stored' => preview_store($id, preview_body(), preview_meta_from_query(), 'preview_put_s3')]);
        }
        if ($method === 'POST' && preg_match('#^/api/uploads/(\d+)/(sign|complete|abort)$#', $route, $m)) {
            $id = (int)$m[1];
            match ($m[2]) {
                'sign'     => api_run(fn() => upload_sign($id, $in['parts'] ?? [], $source)),
                'complete' => api_run(fn() => $own(request_upload_complete($row, $id))),
                'abort'    => api_run(function () use ($id, $source) {
                    upload_abort($id, $source);
                    return ['ok' => true];
                }),
            };
        }
    }
    json_fail(404, 'Nicht gefunden');
}
