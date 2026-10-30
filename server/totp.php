<?php
declare(strict_types=1);

/*
 * Zweiter Faktor für den Admin-Login: TOTP nach RFC 6238 (HMAC-SHA1,
 * 30 Sekunden, 6 Ziffern). Jede Authenticator-App kann das, auch Apple
 * Passwörter. Aktiv nur, wenn TOTP_SECRET in config.php steht. Ein neues
 * Geheimnis erzeugt ../totp-secret.php.
 *
 * Angenommen wird ein Code aus dem aktuellen Zeitschritt oder einem daneben
 * (Uhrabweichung). Jeder Zeitschritt gilt nur einmal, der zuletzt benutzte
 * steht in totp_state.
 */

const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function base32_encode(string $bytes): string {
    $bits = '';
    foreach (str_split($bytes) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

/** Leerzeichen, Kleinbuchstaben und Padding sind erlaubt. Ungültige Zeichen ergeben null. */
function base32_decode(string $s): ?string {
    $s = rtrim(strtoupper(str_replace(' ', '', $s)), '=');
    $bits = '';
    foreach (str_split($s) as $c) {
        $v = strpos(BASE32_ALPHABET, $c);
        if ($v === false) {
            return null;
        }
        $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

/** Code für einen Zeitschritt (RFC 4226, dynamische Kürzung). */
function totp_code(string $key, int $step, int $digits = TOTP_DIGITS): string {
    $hash   = hash_hmac('sha1', pack('J', $step), $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $value  = unpack('N', substr($hash, $offset, 4))[1] & 0x7fffffff;
    return str_pad((string)($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

/**
 * Zeitschritt, zu dem der Code passt, oder null. Nur Schritte nach $lastStep
 * zählen, damit ein abgefangener Code nicht ein zweites Mal funktioniert.
 */
function totp_match(string $secret, string $code, int $now, ?int $lastStep): ?int {
    $key  = base32_decode($secret);
    $code = preg_replace('/\s+/', '', $code);
    if ($key === null || $key === '' || !preg_match('/^\d{' . TOTP_DIGITS . '}$/', $code)) {
        return null;
    }
    $current = intdiv($now, TOTP_PERIOD);
    foreach ([$current, $current - 1, $current + 1] as $step) {
        if (($lastStep === null || $step > $lastStep) && hash_equals(totp_code($key, $step), $code)) {
            return $step;
        }
    }
    return null;
}

function totp_enabled(): bool {
    return trim((string)(config()['TOTP_SECRET'] ?? '')) !== '';
}

/** Prüft den Code und sperrt seinen Zeitschritt für weitere Logins. */
function totp_check(string $code): bool {
    $row  = db_one('SELECT last_step FROM totp_state WHERE id = 1');
    $step = totp_match((string)config()['TOTP_SECRET'], $code, time(), $row === null ? null : (int)$row['last_step']);
    if ($step === null) {
        return false;
    }
    db_run('INSERT INTO totp_state (id, last_step) VALUES (1, :s)
            ON CONFLICT(id) DO UPDATE SET last_step = excluded.last_step', [':s' => $step]);
    return true;
}
