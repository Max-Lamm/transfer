<?php
declare(strict_types=1);

/* ============================================================
   Konfiguration
   ============================================================ */

const CONFIG_REQUIRED = [
    'ADMIN_PASSWORD_HASH', 'S3_HOST', 'S3_REGION', 'STORAGE_ZONE', 'STORAGE_PASSWORD', 'CDN_HOST', 'CDN_TOKEN_KEY',
];

/** Fehlende oder noch mit Platzhalter („HIER_…“) belegte Schlüssel. */
function config_missing_keys(array $cfg): array {
    return array_values(array_filter(CONFIG_REQUIRED,
        fn($k) => !isset($cfg[$k]) || trim((string)$cfg[$k]) === '' || str_starts_with((string)$cfg[$k], 'HIER_')));
}

function config(): array {
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $file = getenv('TRANSFER_CONFIG') ?: __DIR__ . '/config.php';
    if (!is_file($file)) {
        fail_plain(500, 'config.php fehlt. Siehe config.sample.php.');
    }
    $loaded  = require $file;
    $missing = config_missing_keys($loaded);
    if ($missing) {
        fail_plain(500, 'config.php unvollständig: ' . implode(', ', $missing));
    }
    return $cfg = $loaded;
}

/* ============================================================
   Ausgabe
   ============================================================ */

function fail_plain(int $status, string $message): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $message, "\n";
    exit;
}

function json_out(mixed $data, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_fail(int $status, string $message): never {
    json_out(['error' => $message], $status);
}

function read_json_body(): array {
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_fail(400, 'Ungültiges JSON');
    }
    return $data;
}

function e(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function asset_url(string $file): string {
    $path = __DIR__ . '/assets/' . $file;
    return '/assets/' . $file . '?v=' . (is_file($path) ? filemtime($path) : 0);
}

/* ============================================================
   Session, Login, CSRF (Muster aus video-review)
   ============================================================ */

function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $secure = ($_SERVER['HTTPS'] ?? '') === 'on'
        || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => $secure,
        'samesite' => 'Lax',
    ]);
    session_name('transfer_admin');
    session_start();
}

function is_admin(): bool {
    start_session();
    return ($_SESSION['admin'] ?? false) === true;
}

function require_admin(): void {
    if (!is_admin()) {
        json_fail(401, 'Nicht eingeloggt');
    }
}

function login(string $password): bool {
    start_session();
    if (!password_verify($password, (string)config()['ADMIN_PASSWORD_HASH'])) {
        // Bremse gegen Durchprobieren. Das echte Rate-Limit mit SQLite kommt mit der App.
        sleep(2);
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['admin'] = true;
    $_SESSION['csrf']  = bin2hex(random_bytes(32));
    return true;
}

function logout(): void {
    start_session();
    $_SESSION = [];
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    session_destroy();
}

function csrf_token(): string {
    start_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function require_csrf(): void {
    start_session();
    $provided = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $expected = (string)($_SESSION['csrf'] ?? '');
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        json_fail(401, 'Ungültiges CSRF-Token, bitte die Seite neu laden.');
    }
}
