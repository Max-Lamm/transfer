<?php
declare(strict_types=1);

/* ============================================================
   Konfiguration
   ============================================================ */

const CONFIG_REQUIRED = [
    'ADMIN_PASSWORD_HASH', 'SERVER_SECRET', 'DB_PATH', 'S3_HOST', 'S3_REGION', 'STORAGE_ZONE', 'STORAGE_PASSWORD', 'CDN_HOST', 'CDN_TOKEN_KEY',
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
    $loaded['TRASH_DAYS'] ??= 30;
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
   Content Security Policy

   Nur Scripts und Styles vom eigenen Host. Bilder, Videos und die
   Download-iframes kommen von der Pull Zone, die Upload-Stücke gehen
   direkt an Bunny Storage (S3).
   ============================================================ */

function csp_header(): string {
    $c   = config();
    $cdn = 'https://' . $c['CDN_HOST'];
    $s3  = s3_scheme() . '://' . $c['S3_HOST'];
    return implode('; ', [
        "default-src 'self'",
        "script-src 'self'",
        "style-src 'self'",
        "img-src 'self' data: blob: {$cdn}",
        "media-src 'self' blob: {$cdn}",
        "connect-src 'self' {$s3}",
        "frame-src {$cdn}",
        "font-src 'self'",
        "object-src 'none'",
        "base-uri 'none'",
        "form-action 'self'",
        "frame-ancestors 'none'",
    ]);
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

/** Passwort und, wenn TOTP_SECRET gesetzt ist, der Code aus der Authenticator-App. */
function login(string $password, string $code = ''): bool {
    start_session();
    if (rate_limit_exceeded('login', 10, 900)) {
        json_fail(429, 'Zu viele Fehlversuche, bitte 15 Minuten warten.');
    }
    if (!password_verify($password, (string)config()['ADMIN_PASSWORD_HASH'])
        || (totp_enabled() && !totp_check($code))) {
        rate_limit_count('login', 900);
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

/* ============================================================
   Rate-Limit (Muster aus video-review)

   Gespeichert wird nur ein gepfefferter Hash der IP, und alte Zeilen
   fallen beim nächsten Zugriff weg.
   ============================================================ */

/**
 * Adresse für die Rate-Limits. IPv6 zählt pro /64-Netz: Ein Anschluss bekommt
 * meist ein ganzes /64 und könnte sonst nach jedem Fehlversuch die Adresse
 * wechseln. IPv4 und IPv4-mapped IPv6 zählen pro Adresse.
 */
function ip_bucket(string $ip): string {
    $bin = @inet_pton($ip);
    if ($bin === false || strlen($bin) === 4) {
        return $ip;
    }
    if (str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
        return inet_ntop(substr($bin, 12));
    }
    return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8)) . '/64';
}

function rate_bucket(string $scope): string {
    return hash('sha256', $scope . '|' . ip_bucket((string)($_SERVER['REMOTE_ADDR'] ?? '')) . '|' . config()['SERVER_SECRET']);
}

function rate_window(int $windowSeconds): int {
    return intdiv(time(), $windowSeconds) * $windowSeconds;
}

/** Nur prüfen. Gezählt wird getrennt, damit erfolgreiche Logins nicht mitzählen. */
function rate_limit_exceeded(string $scope, int $max, int $windowSeconds): bool {
    $window = rate_window($windowSeconds);
    db_run('DELETE FROM rate_limit WHERE window_start < :cutoff', [':cutoff' => $window - $windowSeconds]);
    $row = db_one('SELECT count FROM rate_limit WHERE bucket = :b AND window_start = :w',
        [':b' => rate_bucket($scope), ':w' => $window]);
    return (int)($row['count'] ?? 0) >= $max;
}

function rate_limit_count(string $scope, int $windowSeconds): void {
    db_run('INSERT INTO rate_limit (bucket, window_start, count) VALUES (:b, :w, 1)
            ON CONFLICT(bucket, window_start) DO UPDATE SET count = count + 1',
        [':b' => rate_bucket($scope), ':w' => rate_window($windowSeconds)]);
}
