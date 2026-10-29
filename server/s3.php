<?php
declare(strict_types=1);

/*
 * Jeder Kontakt zur S3-Schnittstelle von Bunny Storage läuft über diese
 * Datei. AWS Signature V4 ist von Hand gebaut, ohne SDK und ohne Composer.
 * unit.php prüft die Signatur gegen die Beispielwerte aus der AWS-Doku.
 *
 * Zwei Wege:
 *   - Presigned URLs: der Browser lädt Multipart-Stücke direkt zu Bunny.
 *     Das Storage-Passwort verlässt den Server nie.
 *   - s3_request(): der Server selbst (Multipart anlegen, abschließen,
 *     Stücke auflisten, löschen).
 *
 * Bunny-Eigenheiten (https://bunny.net/docs/storage/s3, Public Preview):
 *   Access Key ID = Name der Storage Zone, Secret = Zonen-Passwort,
 *   Endpoint https://de-s3.storage.bunnycdn.com, Region "de",
 *   CORS fest auf "*", Presigned URLs höchstens 7 Tage,
 *   Multipart höchstens 10.000 Stücke, Sitzungen verfallen nach 10 Tagen.
 */

const S3_MAX_PARTS     = 10000;
const S3_MIN_PART_SIZE = 5 * 1024 * 1024;   // S3-Minimum für alle Stücke außer dem letzten
const S3_PART_SIZE     = 16 * 1024 * 1024;  // bei 40 Mbit/s ≈ 13 s pro Stück, reicht bis 160 GB
const S3_MAX_PRESIGN   = 7 * 24 * 3600;

/** Fehler der S3-Schnittstelle. $status ist der HTTP-Status, 0 bei Netzwerkfehlern. */
final class S3Error extends RuntimeException {
    public function __construct(string $message, public readonly int $status = 0, public readonly string $s3Code = '') {
        parent::__construct($message, $status);
    }
}

/** URI-Kodierung nach SigV4: alles außer A-Z a-z 0-9 - _ . ~, Schrägstrich wahlweise. */
function s3_uri_encode(string $s, bool $encodeSlash = true): string {
    $e = rawurlencode($s);
    return $encodeSlash ? $e : str_replace('%2F', '/', $e);
}

function s3_canonical_query(array $query): string {
    $pairs = [];
    foreach ($query as $k => $v) {
        $pairs[s3_uri_encode((string)$k)] = s3_uri_encode((string)$v);
    }
    ksort($pairs, SORT_STRING);
    return implode('&', array_map(fn($k, $v) => "$k=$v", array_keys($pairs), $pairs));
}

function s3_signing_key(string $secret, string $date, string $region): string {
    $k = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
    $k = hash_hmac('sha256', $region, $k, true);
    $k = hash_hmac('sha256', 's3', $k, true);
    return hash_hmac('sha256', 'aws4_request', $k, true);
}

/**
 * Kern der Signatur. $headers mit kleingeschriebenen Namen, inklusive host.
 * $path ist bereits kodiert. Gibt [Signatur, SignedHeaders, Scope] zurück.
 */
function s3_sign(string $method, string $path, array $query, array $headers, string $payloadHash,
                 string $amzDate, string $region, string $secret): array {
    ksort($headers, SORT_STRING);
    $canonHeaders = '';
    foreach ($headers as $name => $value) {
        $canonHeaders .= $name . ':' . trim(preg_replace('/\s+/', ' ', (string)$value)) . "\n";
    }
    $signedHeaders = implode(';', array_keys($headers));

    $canonical = implode("\n", [
        $method, $path, s3_canonical_query($query), $canonHeaders, $signedHeaders, $payloadHash,
    ]);
    $date  = substr($amzDate, 0, 8);
    $scope = "$date/$region/s3/aws4_request";
    $toSign = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonical);

    return [hash_hmac('sha256', $toSign, s3_signing_key($secret, $date, $region)), $signedHeaders, $scope];
}

/** Presigned URL (nur host signiert, Payload unsigniert). Reine Funktion für die Tests. */
function s3_presign_raw(string $method, string $host, string $path, array $query, int $ttl,
                        string $accessKey, string $secret, string $region, string $amzDate): string {
    $date = substr($amzDate, 0, 8);
    $query += [
        'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
        'X-Amz-Credential'    => "$accessKey/$date/$region/s3/aws4_request",
        'X-Amz-Date'          => $amzDate,
        'X-Amz-Expires'       => (string)$ttl,
        'X-Amz-SignedHeaders' => 'host',
    ];
    [$sig] = s3_sign($method, $path, $query, ['host' => $host], 'UNSIGNED-PAYLOAD', $amzDate, $region, $secret);
    return "https://$host$path?" . s3_canonical_query($query) . '&X-Amz-Signature=' . $sig;
}

/** Pfad eines Objekts in der Zone (Path-Style: /zone/key), kodiert. */
function s3_object_path(string $key): string {
    return '/' . config()['STORAGE_ZONE'] . '/' . s3_uri_encode($key, false);
}

/** Nur die Tests setzen S3_SCHEME auf http (Fake-S3 auf localhost). */
function s3_scheme(): string {
    return config()['S3_SCHEME'] ?? 'https';
}

function s3_amz_date(): string {
    return gmdate('Ymd\THis\Z');
}

function s3_presign(string $method, string $key, array $query, int $ttl): string {
    $c = config();
    $ttl = max(1, min($ttl, S3_MAX_PRESIGN));
    $url = s3_presign_raw($method, $c['S3_HOST'], s3_object_path($key), $query, $ttl,
        $c['STORAGE_ZONE'], $c['STORAGE_PASSWORD'], $c['S3_REGION'], s3_amz_date());
    return s3_scheme() === 'https' ? $url : 'http' . substr($url, 5);
}

/**
 * Signierter Aufruf vom Server. $key '' meint die Zone selbst (Listen).
 * Gibt [Status, Body] zurück, wirft S3Error bei Status >= 300.
 */
function s3_request(string $method, string $key, array $query = [], string $body = '', array $extraHeaders = []): array {
    $c       = config();
    $host    = $c['S3_HOST'];
    $path    = $key === '' ? '/' . $c['STORAGE_ZONE'] . '/' : s3_object_path($key);
    $amzDate = s3_amz_date();
    $payload = hash('sha256', $body);

    $headers = array_change_key_case($extraHeaders, CASE_LOWER) + [
        'host'                 => $host,
        'x-amz-content-sha256' => $payload,
        'x-amz-date'           => $amzDate,
    ];
    [$sig, $signed, $scope] = s3_sign($method, $path, $query, $headers, $payload, $amzDate, $c['S3_REGION'], $c['STORAGE_PASSWORD']);

    $lines = ["Authorization: AWS4-HMAC-SHA256 Credential={$c['STORAGE_ZONE']}/$scope, SignedHeaders=$signed, Signature=$sig"];
    foreach ($headers as $name => $value) {
        if ($name !== 'host') {
            $lines[] = "$name: $value";
        }
    }
    $lines[] = 'Expect:';   // curl wartet sonst bei POST-Bodies auf 100-continue

    $qs = $query ? '?' . s3_canonical_query($query) : '';
    $ch = curl_init(s3_scheme() . "://$host$path$qs");
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $lines,
    ]);
    if ($method === 'HEAD') {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    }
    if ($body !== '') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw    = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $len    = (int)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
    if ($raw === false) {
        $err = curl_error($ch);
        throw new S3Error('Bunny Storage nicht erreichbar: ' . $err);
    }
    if ($status >= 300) {
        $x = s3_xml((string)$raw);
        $code = $x ? (string)$x->Code : '';
        $msg  = $x ? (string)$x->Message : '';
        throw new S3Error(trim("S3 $method $status $code $msg"), $status, $code);
    }
    return [$status, (string)$raw, $len];
}

/** XML ohne Default-Namespace parsen, damit ->UploadId usw. direkt greifen. */
function s3_xml(string $raw): ?SimpleXMLElement {
    if (trim($raw) === '') {
        return null;
    }
    $raw = preg_replace('/\sxmlns="[^"]*"/', '', $raw, 1);
    $x = @simplexml_load_string($raw);
    return $x === false ? null : $x;
}

/* ---------- Multipart ---------- */

/**
 * 16 MB, verdoppelt erst, wenn die Datei sonst über 10.000 Stücke käme
 * (ab 160 GB). Kleine Stücke halten den Verlust bei Abbruch klein, und bei
 * dieser Größe kostet der Overhead pro Anfrage nichts Messbares.
 */
function s3_part_size(int $fileSize): int {
    $size = S3_PART_SIZE;
    while ((int)ceil($fileSize / $size) > S3_MAX_PARTS) {
        $size *= 2;
    }
    return $size;
}

function s3_create_multipart(string $key, string $contentType): string {
    $headers = $contentType !== '' ? ['content-type' => $contentType] : [];
    [, $body] = s3_request('POST', $key, ['uploads' => ''], '', $headers);
    $id = (string)(s3_xml($body)->UploadId ?? '');
    if ($id === '') {
        throw new S3Error('Keine UploadId in der Antwort');
    }
    return $id;
}

function s3_presign_part(string $key, string $uploadId, int $partNumber, int $ttl): string {
    return s3_presign('PUT', $key, ['partNumber' => (string)$partNumber, 'uploadId' => $uploadId], $ttl);
}

/** Alle hochgeladenen Stücke: [Nummer => ['etag' => …, 'size' => …]]. */
function s3_list_parts(string $key, string $uploadId): array {
    $parts  = [];
    $marker = 0;
    do {
        $query = ['uploadId' => $uploadId, 'max-parts' => '1000'];
        if ($marker > 0) {
            $query['part-number-marker'] = (string)$marker;
        }
        [, $body] = s3_request('GET', $key, $query);
        $x = s3_xml($body);
        foreach ($x->Part ?? [] as $p) {
            $parts[(int)$p->PartNumber] = ['etag' => (string)$p->ETag, 'size' => (int)$p->Size];
        }
        $truncated = $x && strtolower((string)$x->IsTruncated) === 'true';
        $marker    = $x ? (int)$x->NextPartNumberMarker : 0;
    } while ($truncated && $marker > 0);
    ksort($parts);
    return $parts;
}

function s3_complete_multipart(string $key, string $uploadId, array $parts): void {
    $xml = '<CompleteMultipartUpload>';
    foreach ($parts as $n => $p) {
        $xml .= '<Part><PartNumber>' . (int)$n . '</PartNumber><ETag>' . htmlspecialchars($p['etag'], ENT_XML1) . '</ETag></Part>';
    }
    $xml .= '</CompleteMultipartUpload>';
    s3_request('POST', $key, ['uploadId' => $uploadId], $xml, ['content-type' => 'application/xml']);
}

function s3_abort_multipart(string $key, string $uploadId): void {
    try {
        s3_request('DELETE', $key, ['uploadId' => $uploadId]);
    } catch (S3Error $e) {
        if ($e->status !== 404) {
            throw $e;
        }
    }
}

/* ---------- Objekte ---------- */

/** Größe in Bytes, null wenn es das Objekt nicht gibt. */
function s3_head_size(string $key): ?int {
    try {
        [, , $len] = s3_request('HEAD', $key);
        return $len;
    } catch (S3Error $e) {
        if ($e->status === 404) {
            return null;
        }
        throw $e;
    }
}

function s3_delete(string $key): void {
    try {
        s3_request('DELETE', $key);
    } catch (S3Error $e) {
        if ($e->status !== 404) {
            throw $e;
        }
    }
}

/** Objekte unter einem Präfix: [['key' => …, 'size' => …], …], höchstens $max. */
function s3_list(string $prefix, int $max = 1000): array {
    [, $body] = s3_request('GET', '', ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => (string)$max]);
    $out = [];
    foreach (s3_xml($body)->Contents ?? [] as $c) {
        $out[] = ['key' => (string)$c->Key, 'size' => (int)$c->Size];
    }
    return $out;
}
