<?php
declare(strict_types=1);
/*
 * Fake-S3 für den Browser-Test (tests/e2e.sh). Spielt Bunny Storage nach:
 * Multipart, ListParts, HEAD, DELETE, ListObjectsV2, CORS mit "*".
 * Prüft jede Signatur mit s3_sign() nach, presigned wie per Header. So
 * fällt auf, wenn Kodierung oder Sortierung auf dem Weg durch Browser und
 * HTTP anders ankommen als signiert.
 *
 *   FAKE_S3_DIR=/tmp/x php -S 127.0.0.1:9100 tests/fake_s3.php
 */
require __DIR__ . '/../s3.php';

const ZONE   = 'zone';
const SECRET = 'pw';
const REGION = 'de';

$dir    = getenv('FAKE_S3_DIR') ?: sys_get_temp_dir() . '/fake_s3';
$delay  = (int)(getenv('FAKE_S3_PUT_DELAY_MS') ?: 0);
$method = $_SERVER['REQUEST_METHOD'];
$uri    = $_SERVER['REQUEST_URI'];
$rawPath = explode('?', $uri, 2)[0];
$rawQs   = explode('?', $uri, 2)[1] ?? '';

header('Access-Control-Allow-Origin: *');
if ($method === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, PUT, POST, DELETE, HEAD');
    header('Access-Control-Allow-Headers: *');
    http_response_code(200);
    exit;
}

function out(int $status, string $xml = ''): never {
    http_response_code($status);
    if ($xml !== '') {
        header('Content-Type: application/xml');
        echo '<?xml version="1.0" encoding="UTF-8"?>' . $xml;
    }
    exit;
}
function s3err(int $status, string $code): never {
    out($status, "<Error><Code>$code</Code><Message>fake</Message></Error>");
}

$query = [];
foreach ($rawQs === '' ? [] : explode('&', $rawQs) as $pair) {
    [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
    $query[rawurldecode($k)] = rawurldecode($v);
}

/* ---------- Signatur prüfen ---------- */

$host = $_SERVER['HTTP_HOST'];
if (isset($query['X-Amz-Signature'])) {
    $given = $query['X-Amz-Signature'];
    unset($query['X-Amz-Signature']);
    $amzDate = $query['X-Amz-Date'] ?? '';
    [$sig] = s3_sign($method, $rawPath, $query, ['host' => $host], 'UNSIGNED-PAYLOAD', $amzDate, REGION, SECRET);
    $t = DateTime::createFromFormat('Ymd\THis\Z', $amzDate, new DateTimeZone('UTC'));
    if (!$t || $t->getTimestamp() + (int)($query['X-Amz-Expires'] ?? 0) < time()) {
        s3err(403, 'AccessDenied');
    }
    foreach (['X-Amz-Algorithm', 'X-Amz-Credential', 'X-Amz-Date', 'X-Amz-Expires', 'X-Amz-SignedHeaders'] as $k) {
        unset($query[$k]);
    }
} else {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/Credential=([^,]+), SignedHeaders=([^,]+), Signature=([0-9a-f]+)/', $auth, $m)) {
        s3err(403, 'AccessDenied');
    }
    $given = $m[3];
    $all = array_change_key_case(getallheaders(), CASE_LOWER);
    $headers = [];
    foreach (explode(';', $m[2]) as $h) {
        $headers[$h] = $all[$h] ?? '';
    }
    [$sig] = s3_sign($method, $rawPath, $query, $headers, $all['x-amz-content-sha256'] ?? '', $all['x-amz-date'] ?? '', REGION, SECRET);
}
if (!hash_equals($sig, $given)) {
    s3err(403, 'SignatureDoesNotMatch');
}

/* ---------- Routen ---------- */

if (!str_starts_with($rawPath, '/' . ZONE . '/')) {
    s3err(404, 'NoSuchBucket');
}
$key = rawurldecode(substr($rawPath, strlen(ZONE) + 2));
$obj = "$dir/objects/$key";
@mkdir("$dir/mp", 0777, true);

if ($key === '' && $method === 'GET') {
    $xml = '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">';
    $prefix = $query['prefix'] ?? '';
    $base = "$dir/objects/";
    if (is_dir($base)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $k = substr($f->getPathname(), strlen($base));
            if (str_starts_with($k, $prefix)) {
                $xml .= '<Contents><Key>' . htmlspecialchars($k) . '</Key><Size>' . $f->getSize() . '</Size></Contents>';
            }
        }
    }
    out(200, $xml . '</ListBucketResult>');
}

if ($method === 'POST' && array_key_exists('uploads', $query)) {
    $id = bin2hex(random_bytes(12)) . '+/=';   // Sonderzeichen wie bei echten IDs
    $safe = rtrim(strtr(base64_encode($id), '+/', '-_'), '=');
    mkdir("$dir/mp/$safe", 0777, true);
    file_put_contents("$dir/mp/$safe/key", $key);
    out(200, "<InitiateMultipartUploadResult xmlns=\"http://s3.amazonaws.com/doc/2006-03-01/\"><Bucket>zone</Bucket><Key>" . htmlspecialchars($key) . "</Key><UploadId>" . htmlspecialchars($id) . "</UploadId></InitiateMultipartUploadResult>");
}

$mp = isset($query['uploadId']) ? "$dir/mp/" . rtrim(strtr(base64_encode($query['uploadId']), '+/', '-_'), '=') : '';
if ($mp !== '' && (!is_dir($mp) || file_get_contents("$mp/key") !== $key)) {
    s3err(404, 'NoSuchUpload');
}

if ($method === 'PUT' && $mp !== '') {
    $n = (int)$query['partNumber'];
    $in = fopen('php://input', 'rb');
    $tmp = "$mp/$n." . getmypid() . '.tmp';
    $outF = fopen($tmp, 'wb');
    $got = stream_copy_to_stream($in, $outF);
    fclose($outF);
    if ($delay) {
        usleep($delay * 1000);
    }
    // Abgerissene Anfrage: wie bei echtem S3 kein halbes Stück speichern.
    if ($got !== (int)($_SERVER['CONTENT_LENGTH'] ?? -1)) {
        unlink($tmp);
        s3err(400, 'IncompleteBody');
    }
    rename($tmp, "$mp/$n");
    header('ETag: "' . md5_file("$mp/$n") . '"');
    out(200);
}

if ($method === 'GET' && $mp !== '') {
    $xml = '<ListPartsResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><IsTruncated>false</IsTruncated>';
    $nums = array_map('intval', array_values(array_filter(scandir($mp), fn($f) => ctype_digit($f))));
    sort($nums);
    foreach ($nums as $n) {
        // Ein paralleler Abbruch kann das Stück gerade weggeräumt haben.
        $sum = @md5_file("$mp/$n");
        if ($sum !== false) {
            $xml .= "<Part><PartNumber>$n</PartNumber><ETag>\"$sum\"</ETag><Size>" . filesize("$mp/$n") . "</Size></Part>";
        }
    }
    out(200, $xml . '</ListPartsResult>');
}

if ($method === 'POST' && $mp !== '') {
    $x = s3_xml(file_get_contents('php://input'));
    @mkdir(dirname($obj), 0777, true);
    $outF = fopen($obj, 'wb');
    $prev = 0;
    foreach ($x->Part as $p) {
        $n = (int)$p->PartNumber;
        if ($n <= $prev || !is_file("$mp/$n") || (string)$p->ETag !== '"' . md5_file("$mp/$n") . '"') {
            s3err(400, 'InvalidPart');
        }
        $prev = $n;
        $in = fopen("$mp/$n", 'rb');
        stream_copy_to_stream($in, $outF);
        fclose($in);
    }
    fclose($outF);
    array_map('unlink', glob("$mp/*"));
    rmdir($mp);
    out(200, '<CompleteMultipartUploadResult><Key>' . htmlspecialchars($key) . '</Key></CompleteMultipartUploadResult>');
}

if ($method === 'DELETE' && $mp !== '') {
    array_map('unlink', glob("$mp/*"));
    rmdir($mp);
    out(204);
}

if ($method === 'PUT') {
    @mkdir(dirname($obj), 0777, true);
    file_put_contents($obj, file_get_contents('php://input'));
    out(200);
}

if ($method === 'HEAD') {
    if (!is_file($obj)) {
        out(404);
    }
    header('Content-Length: ' . filesize($obj));
    out(200);
}

if ($method === 'DELETE') {
    is_file($obj) ? unlink($obj) : null;
    out(204);
}

s3err(501, 'NotImplemented');
