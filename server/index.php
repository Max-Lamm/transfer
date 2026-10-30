<?php
declare(strict_types=1);

require_once __DIR__ . '/core.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/totp.php';
require_once __DIR__ . '/s3.php';
require_once __DIR__ . '/cdn.php';
require_once __DIR__ . '/files.php';
require_once __DIR__ . '/uploads.php';
require_once __DIR__ . '/shares.php';
require_once __DIR__ . '/previews.php';
require_once __DIR__ . '/admin.php';
require_once __DIR__ . '/public.php';

$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

/*
 * Nur für den Dev-Server (`php -S localhost:8000 index.php`): echte Dateien
 * direkt ausliefern wie die .htaccess unter Apache.
 */
if (php_sapi_name() === 'cli-server' && $path !== '/index.php') {
    $candidate = __DIR__ . $path;
    if (is_file($candidate) && !str_ends_with($candidate, '.php')) {
        return false;
    }
}

// Erst nur melden, nicht blockieren: echte Uploads, CDN-Vorschauen und Downloads
// lassen sich lokal nicht prüfen. Nach der Prüfung auf false setzen.
const CSP_REPORT_ONLY = true;
header((CSP_REPORT_ONLY ? 'Content-Security-Policy-Report-Only: ' : 'Content-Security-Policy: ') . csp_header());

/* ---------- Login ---------- */

if ($path === '/admin/login' && $method === 'POST') {
    $in = read_json_body();
    login((string)($in['password'] ?? ''), (string)($in['code'] ?? ''))
        ? json_out(['ok' => true])
        : json_fail(401, totp_enabled() ? 'Passwort oder Code falsch' : 'Falsches Passwort');
}

if ($path === '/admin/logout' && $method === 'POST') {
    require_admin();
    require_csrf();
    logout();
    json_out(['ok' => true]);
}

/* ---------- Admin-Oberfläche ---------- */

if ($path === '/admin' && $method === 'GET') {
    header('Cache-Control: no-store');
    header('X-Frame-Options: DENY');
    $loggedIn = is_admin();
    $csrf     = $loggedIn ? csrf_token() : '';
    require __DIR__ . '/views/admin.php';
    exit;
}

/* ---------- Admin-API ---------- */

if (str_starts_with($path, '/admin/api/')) {
    require_admin();
    if ($method === 'POST') {
        require_csrf();
    }
    $route = substr($path, strlen('/admin/api'));
    // Die Vorschau kommt als JPEG, nicht als JSON.
    $in    = $method === 'POST' && $route !== '/preview' ? read_json_body() : [];

    match (true) {
        $route === '/folder'   && $method === 'GET'  => handle_folder_get(opt_folder_id($_GET['id'] ?? null), false),
        $route === '/folders'  && $method === 'GET'  => handle_folder_get(opt_folder_id($_GET['id'] ?? null), true),
        $route === '/folders'  && $method === 'POST' => handle_folder_create($in),
        $route === '/rename'   && $method === 'POST' => handle_rename($in),
        $route === '/move'     && $method === 'POST' => handle_move($in),
        $route === '/copy'     && $method === 'POST' => handle_copy($in),
        $route === '/trash'    && $method === 'POST' => handle_trash($in),
        $route === '/trash'    && $method === 'GET'  => handle_trash_list(),
        $route === '/restore'  && $method === 'POST' => handle_restore($in),
        $route === '/purge'    && $method === 'POST' => handle_purge($in),
        $route === '/download' && $method === 'POST' => handle_download($in),
        $route === '/uploads'  && $method === 'GET'  => handle_uploads_list(),
        $route === '/uploads'  && $method === 'POST' => handle_upload_start($in),
        $route === '/links'    && $method === 'GET'  => handle_links_list(),
        $route === '/preview'  && $method === 'POST' => handle_preview((int)($_GET['id'] ?? 0)),
        $route === '/shares'   && $method === 'POST' => handle_share_create($in),
        $route === '/requests' && $method === 'POST' => handle_request_create($in),
        default => null,
    };
    if ($method === 'POST' && preg_match('#^/(shares|requests)/(\d+)(/delete)?$#', $route, $m)) {
        $id = (int)$m[2];
        match ($m[1] . ($m[3] ?? '')) {
            'shares'          => handle_share_update($id, $in),
            'shares/delete'   => handle_share_delete($id),
            'requests'        => handle_request_update($id, $in),
            'requests/delete' => handle_request_delete($id),
        };
    }
    if ($method === 'POST' && preg_match('#^/uploads/(\d+)/(sign|complete|abort)$#', $route, $m)) {
        match ($m[2]) {
            'sign'     => handle_upload_sign((int)$m[1], $in),
            'complete' => handle_upload_complete((int)$m[1]),
            'abort'    => handle_upload_abort((int)$m[1]),
        };
    }
    json_fail(404, 'Nicht gefunden');
}

/* ---------- Links nach außen ---------- */

if (preg_match('#^/(s|u)/([a-z0-9]{10,32})(/.*)?$#', $path, $m)) {
    $sub = $m[3] ?? '';
    if ($sub === '' && $method === 'GET') {
        public_page($m[1], $m[2]);
    }
    public_api($m[1], $m[2], $sub, $method);
}

/* ---------- Rest ---------- */

if ($path === '/' && $method === 'GET') {
    header('Location: https://maxlamm.de', true, 302);
    exit;
}

fail_plain(404, 'Nicht gefunden');
