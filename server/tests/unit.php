<?php
declare(strict_types=1);
/*
 * Offline-Tests für die reinen Funktionen. Kein Server, kein Netz.
 *   php server/tests/unit.php
 */
require __DIR__ . '/../core.php';
require __DIR__ . '/../s3.php';
require __DIR__ . '/../cdn.php';
require __DIR__ . '/../totp.php';

$pass = 0;
$fail = 0;

function check(string $name, mixed $expected, mixed $actual): void {
    global $pass, $fail;
    if ($expected === $actual) {
        echo "  ok    $name\n";
        $pass++;
    } else {
        echo "  FAIL  $name\n        erwartet: " . var_export($expected, true)
            . "\n        bekommen: " . var_export($actual, true) . "\n";
        $fail++;
    }
}

const AWS_KEY    = 'AKIAIOSFODNN7EXAMPLE';
const AWS_SECRET = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
const AWS_DATE   = '20130524T000000Z';
const EMPTY_SHA  = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

echo "SigV4 (Beispiele aus der AWS-Doku „Signature Calculations for the Authorization Header“ und „Query String Auth“)\n";
[$sig] = s3_sign('GET', '/test.txt', [], [
    'host'                 => 'examplebucket.s3.amazonaws.com',
    'range'                => 'bytes=0-9',
    'x-amz-content-sha256' => EMPTY_SHA,
    'x-amz-date'           => AWS_DATE,
], EMPTY_SHA, AWS_DATE, 'us-east-1', AWS_SECRET);
check('GET Object mit Range', 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41', $sig);

$body = 'Welcome to Amazon S3.';
check('Payload-Hash PUT-Beispiel', '44ce7dd67c959e0d3524ffac1771dfbba87d2b6b4b4e99e42034a8b803f8b072', hash('sha256', $body));
[$sig] = s3_sign('PUT', '/' . s3_uri_encode('test$file.text', false), [], [
    'date'                 => 'Fri, 24 May 2013 00:00:00 GMT',
    'host'                 => 'examplebucket.s3.amazonaws.com',
    'x-amz-content-sha256' => hash('sha256', $body),
    'x-amz-date'           => AWS_DATE,
    'x-amz-storage-class'  => 'REDUCED_REDUNDANCY',
], hash('sha256', $body), AWS_DATE, 'us-east-1', AWS_SECRET);
check('PUT Object, $ im Key kodiert', '98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd', $sig);

[$sig] = s3_sign('GET', '/', ['lifecycle' => ''], [
    'host'                 => 'examplebucket.s3.amazonaws.com',
    'x-amz-content-sha256' => EMPTY_SHA,
    'x-amz-date'           => AWS_DATE,
], EMPTY_SHA, AWS_DATE, 'us-east-1', AWS_SECRET);
check('GET Bucket Lifecycle (leerer Query-Wert)', 'fea454ca298b7da1c68078a5d1bdbfbbe0d65c699e0f91ac7a200a0136783543', $sig);

[$sig] = s3_sign('GET', '/', ['max-keys' => '2', 'prefix' => 'J'], [
    'host'                 => 'examplebucket.s3.amazonaws.com',
    'x-amz-content-sha256' => EMPTY_SHA,
    'x-amz-date'           => AWS_DATE,
], EMPTY_SHA, AWS_DATE, 'us-east-1', AWS_SECRET);
check('List Objects (sortierte Query)', '34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $sig);

check('Presigned GET (86400 s)',
    'https://examplebucket.s3.amazonaws.com/test.txt?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request&X-Amz-Date=20130524T000000Z&X-Amz-Expires=86400&X-Amz-SignedHeaders=host&X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404',
    s3_presign_raw('GET', 'examplebucket.s3.amazonaws.com', '/test.txt', [], 86400, AWS_KEY, AWS_SECRET, 'us-east-1', AWS_DATE));

$url = s3_presign_raw('PUT', 'de-s3.storage.bunnycdn.com', '/zone/probe/ab/c.mov',
    ['partNumber' => '7', 'uploadId' => 'a+b/c='], 3600, 'zone', 'pw', 'de', AWS_DATE);
check('Presigned UploadPart: Query sortiert und kodiert', true,
    str_contains($url, '?X-Amz-Algorithm=') && str_contains($url, '&partNumber=7&uploadId=a%2Bb%2Fc%3D&X-Amz-Signature='));

echo "\nKodierung\n";
check('Leerzeichen und Umlaut', 'a%20b%C3%A4', s3_uri_encode('a bä'));
check('Tilde bleibt', 'a~b', s3_uri_encode('a~b'));
check('Schrägstrich im Pfad bleibt', 'a/b%2Bc', s3_uri_encode('a/b+c', false));

echo "\nStückgröße\n";
check('5 GB → 16 MB', 16 * 1024 * 1024, s3_part_size(5 * 1024 ** 3));
check('50 GB → 16 MB (3200 Stücke)', 16 * 1024 * 1024, s3_part_size(50 * 1024 ** 3));
check('156 GB → 16 MB (knapp unter 10.000)', 16 * 1024 * 1024, s3_part_size(156 * 1024 ** 3));
check('200 GB → 32 MB', 32 * 1024 * 1024, s3_part_size(200 * 1024 ** 3));
check('1 TB → 128 MB', 128 * 1024 * 1024, s3_part_size(1024 ** 4));

echo "\nXML\n";
$x = s3_xml('<?xml version="1.0"?><InitiateMultipartUploadResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Bucket>z</Bucket><Key>k</Key><UploadId>abc123</UploadId></InitiateMultipartUploadResult>');
check('UploadId trotz Namespace', 'abc123', (string)$x->UploadId);
check('leere Antwort', null, s3_xml(''));

echo "\nCDN-Signatur (Vektoren aus BunnyWay/BunnyCDN.TokenAuthentication, wie in video-review)\n";
check('plain',
    'https://token-tester.b-cdn.net/300kb.jpg?token=HS256-o10JRWlsAItyAsdKS6jJKjabHN4FrFsplDHPV1idcX4&expires=1598024587',
    bunny_sign_url('https://token-tester.b-cdn.net/300kb.jpg', 'SecurityKey', 1598024587));
check('path_only',
    'https://token-tester.b-cdn.net/abc/300kb.jpg?token=HS256-uVZvT3SbEoVKYJyDJgbcsDmSFf73cv-uNUVaJiKWpbQ&token_path=%2Fabc&expires=1598024587',
    bunny_sign_url('https://token-tester.b-cdn.net/abc/300kb.jpg', 'SecurityKey', 1598024587, '/abc'));
check('dl in der Signatur (live geprüft in video-review)',
    'https://vz-test.b-cdn.net/0f2d7c1e-guid/original?token=HS256-0pA82KBohzw9tbaLPf0stvVhgDab_NEieVFPyVd4uQo&dl=Mein%20Spot.mov&expires=1598024587',
    bunny_sign_url('https://vz-test.b-cdn.net/0f2d7c1e-guid/original', 'SecurityKey', 1598024587, '', false, ['dl' => 'Mein Spot.mov']));

echo "\nDateinamen\n";
check('Download: Umlaute', 'Gruesse aus Muenchen.mov', download_filename('Grüße aus München.mov'));
check('Download: Anführungszeichen weg', 'ab cd.mp4', download_filename('a"b / c\\d.mp4'));
check('Download: leer', 'datei', download_filename('"""'));
check('Key: Leerzeichen und Klammern', 'A001_C002-Take-3.mov', key_safe_name('A001_C002 (Take 3).mov'));
check('Key: Umlaute', 'Muenchen-Dreh.mxf', key_safe_name('München Dreh.mxf'));
check('Key: nur Unsinn', 'datei', key_safe_name('///'));
check('Key gültig', true, valid_key('probe/0a1b/clip.mov', 'probe/'));
check('Key: falsches Präfix', false, valid_key('f/0a1b/clip.mov', 'probe/'));
check('Key: ..', false, valid_key('probe/../config.php', 'probe/'));
check('Key: Leerzeichen', false, valid_key('probe/a b/c', 'probe/'));

echo "\nTOTP (Testvektoren aus RFC 6238, SHA1, letzte 6 Ziffern)\n";
$rfc = base32_encode('12345678901234567890');
check('Base32 hin und zurück', '12345678901234567890', base32_decode($rfc));
check('Base32 mit Leerzeichen und klein', '12345678901234567890', base32_decode(strtolower(chunk_split($rfc, 4, ' '))));
check('Base32 ungültig', null, base32_decode('AB1C'));
check('T = 59', '287082', totp_code('12345678901234567890', intdiv(59, 30)));
check('T = 1111111109', '081804', totp_code('12345678901234567890', intdiv(1111111109, 30)));
check('T = 2000000000', '279037', totp_code('12345678901234567890', intdiv(2000000000, 30)));
$now = 1111111109;
check('Code passt', intdiv($now, 30), totp_match($rfc, '081804', $now, null));
check('Code mit Leerzeichen', intdiv($now, 30), totp_match($rfc, '081 804', $now, null));
check('Code vom Schritt davor', intdiv($now, 30), totp_match($rfc, '081804', $now + 30, null));
check('Code zwei Schritte alt', null, totp_match($rfc, '081804', $now + 60, null));
check('Code schon benutzt', null, totp_match($rfc, '081804', $now, intdiv($now, 30)));
check('Falscher Code', null, totp_match($rfc, '000000', $now, null));
check('Fünf Ziffern', null, totp_match($rfc, '81804', $now, null));

echo "\nRate-Limit: IPv6 pro /64\n";
check('IPv4 bleibt', '203.0.113.7', ip_bucket('203.0.113.7'));
check('IPv6 wird /64', '2001:a61:2b3a:a701::/64', ip_bucket('2001:a61:2b3a:a701:284c:510b:d7dc:c0ee'));
check('IPv6 gleiches /64', ip_bucket('2001:a61:2b3a:a701::1'), ip_bucket('2001:a61:2b3a:a701:ffff::2'));
check('IPv6 anderes /64', false, ip_bucket('2001:a61:2b3a:a701::1') === ip_bucket('2001:a61:2b3a:a702::1'));
check('IPv4-mapped wie IPv4', '203.0.113.7', ip_bucket('::ffff:203.0.113.7'));
check('Unsinn bleibt', 'kaputt', ip_bucket('kaputt'));

echo "\nKonfiguration\n";
check('Platzhalter erkannt', ['STORAGE_PASSWORD', 'CDN_TOKEN_KEY'], config_missing_keys([
    'ADMIN_PASSWORD_HASH' => 'x', 'SERVER_SECRET' => 's', 'DB_PATH' => '/x', 'S3_HOST' => 'h', 'S3_REGION' => 'de', 'STORAGE_ZONE' => 'z',
    'STORAGE_PASSWORD' => 'HIER_X', 'CDN_HOST' => 'dl',
]));

echo "\n$pass ok, $fail fehlgeschlagen\n";
exit($fail ? 1 : 0);
