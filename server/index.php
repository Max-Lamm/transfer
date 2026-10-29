<?php
declare(strict_types=1);

require_once __DIR__ . '/core.php';
require_once __DIR__ . '/s3.php';
require_once __DIR__ . '/cdn.php';
require_once __DIR__ . '/probe.php';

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

/* ---------- Login ---------- */

if ($path === '/login' && $method === 'POST') {
    $in = read_json_body();
    login((string)($in['password'] ?? ''))
        ? json_out(['ok' => true, 'csrf' => csrf_token()])
        : json_fail(401, 'Falsches Passwort');
}

if ($path === '/logout' && $method === 'POST') {
    require_admin();
    require_csrf();
    logout();
    json_out(['ok' => true]);
}

/* ---------- Machbarkeitstest ---------- */

if ($path === '/probe' && $method === 'GET') {
    $loggedIn = is_admin();
    $csrf     = $loggedIn ? csrf_token() : '';
    $cdnHost  = config()['CDN_HOST'];
    require __DIR__ . '/views/probe.php';
    exit;
}

$probeRoutes = [
    '/api/probe/ping'     => fn($in) => handle_probe_ping(),
    '/api/probe/create'   => 'handle_probe_create',
    '/api/probe/sign'     => 'handle_probe_sign',
    '/api/probe/parts'    => 'handle_probe_parts',
    '/api/probe/complete' => 'handle_probe_complete',
    '/api/probe/abort'    => 'handle_probe_abort',
    '/api/probe/download' => 'handle_probe_download',
    '/api/probe/delete'   => 'handle_probe_delete',
];
if (isset($probeRoutes[$path]) && $method === 'POST') {
    require_admin();
    require_csrf();
    $probeRoutes[$path](read_json_body());
}

/* ---------- Rest ---------- */

if ($path === '/' && $method === 'GET') {
    fail_plain(200, 'transfer.maxlamm.de');
}

str_starts_with($path, '/api/') ? json_fail(404, 'Nicht gefunden') : fail_plain(404, 'Nicht gefunden');
