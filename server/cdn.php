<?php
declare(strict_types=1);

/*
 * Signierte Download-URLs über die Pull Zone (dl.maxlamm.de).
 * Die Pull Zone hat Token Authentication an, ohne Signatur liefert sie nichts.
 */

/**
 * Signiert eine CDN-URL nach Bunnys Token Authentication V2 (HS256).
 * Übernommen aus video-review (server/bunny.php), dort gegen die offiziellen
 * Testvektoren aus BunnyWay/BunnyCDN.TokenAuthentication geprüft.
 *
 * $params sind zusätzliche Query-Parameter. Bunny sperrt jeden Parameter,
 * der nicht in der Signatur steht. Sie gehen wie token_path sortiert und
 * unkodiert in die Signatur, in der URL stehen sie kodiert.
 */
function bunny_sign_url(string $url, string $key, int $expires, string $pathAllowed = '', bool $directory = false, array $params = []): string {
    $parts = parse_url($url);
    $path  = $parts['path'] ?? '/';

    if ($pathAllowed !== '') {
        $params['token_path'] = $pathAllowed;
    }
    ksort($params);
    $signingData = implode('&', array_map(fn($k, $v) => "$k=$v", array_keys($params), $params));
    $message     = ($pathAllowed !== '' ? $pathAllowed : $path) . $expires . $signingData;
    $token       = 'HS256-' . rtrim(strtr(base64_encode(hash_hmac('sha256', $message, $key, true)), '+/', '-_'), '=');

    $base = $parts['scheme'] . '://' . $parts['host'];
    $tail = implode('', array_map(fn($k, $v) => '&' . $k . '=' . rawurlencode((string)$v), array_keys($params), $params));

    return $directory
        ? "{$base}/bcdn_token={$token}{$tail}&expires={$expires}{$path}"
        : "{$base}{$path}?token={$token}{$tail}&expires={$expires}";
}

/**
 * Download-Link für ein Objekt. $filename landet über die Edge Rule
 * (Content-Disposition aus %{Query.dl}) als Dateiname beim Kunden.
 * Die Keys bestehen nur aus [A-Za-z0-9._/-], Kodierung ist also nie nötig.
 */
function cdn_download_url(string $key, string $filename, int $ttl = 600): string {
    $c = config();
    return bunny_sign_url('https://' . $c['CDN_HOST'] . '/' . $key, $c['CDN_TOKEN_KEY'], time() + $ttl, '', false,
        ['dl' => download_filename($filename)]);
}

/**
 * Dateiname für den Header. Bunny setzt den Wert ungeprüft ein, ein
 * Anführungszeichen würde ihn brechen. Umlaute sind im Header nicht
 * standardkonform, deshalb ae/oe/ue/ss. Endung bleibt erhalten.
 */
function download_filename(string $name): string {
    $name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
    $name = preg_replace('/[^A-Za-z0-9 ._()-]/', '', $name);
    $name = trim(preg_replace('/\s+/', ' ', $name), ' .');
    return $name === '' ? 'datei' : $name;
}

/** Teil eines Storage-Keys aus einem Dateinamen: nur [A-Za-z0-9._-], höchstens 120 Zeichen. */
function key_safe_name(string $name): string {
    $name = strtr($name, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']);
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);
    $name = preg_replace(['/-{2,}/', '/-+\./'], ['-', '.'], $name);
    $name = trim($name, '-.');
    $name = substr($name, -120);
    return $name === '' ? 'datei' : ltrim($name, '-.');
}

function valid_key(string $key, string $prefix): bool {
    return str_starts_with($key, $prefix)
        && (bool)preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)+$#', $key)
        && !str_contains($key, '..');
}
