#!/usr/bin/env bash
# Browser-Test: App + Fake-S3 lokal starten, Playwright klickt die
# Dateiverwaltung durch. Braucht php (mit sqlite3) und Playwright mit Chromium.
#   bash server/tests/e2e.sh
set -euo pipefail
cd "$(dirname "$0")/.."

TMP="$(mktemp -d)"
# Erst die Worker (PHP_CLI_SERVER_WORKERS), dann die Server. Sonst bleiben die
# Worker auf den Ports hängen, und der nächste Lauf startet nicht.
cleanup() {
  for p in $(jobs -p); do pkill -P "$p" 2>/dev/null || true; kill "$p" 2>/dev/null || true; done
  rm -rf "$TMP"
}
trap cleanup EXIT

cat > "$TMP/config.php" <<PHP
<?php return [
  'ADMIN_PASSWORD_HASH' => '$(php -r 'echo password_hash("test", PASSWORD_DEFAULT);')',
  'SERVER_SECRET' => 'test', 'DB_PATH' => '$TMP/db/transfer.sqlite',
  'S3_SCHEME' => 'http', 'S3_HOST' => '127.0.0.1:9100', 'S3_REGION' => 'de',
  'STORAGE_ZONE' => 'zone', 'STORAGE_PASSWORD' => 'pw',
  'CDN_HOST' => 'dl.example', 'CDN_TOKEN_KEY' => 'k',
];
PHP

# Testdaten. ASCII-Pfade: Playwright verliert Dateien mit Umlaut im Pfad.
D="$TMP/data"
mkdir -p "$D/Karte/A001"
head -c $((20 * 1024 * 1024 + 7)) /dev/urandom > "$D/Karte/A001/c1.mov"
head -c $((3 * 1024 * 1024)) /dev/urandom > "$D/Karte/A001/c2.mov"
: > "$D/Karte/A001/leer.txt"
echo junk > "$D/Karte/.DS_Store"
head -c $((90 * 1024 * 1024 + 99)) /dev/urandom > "$D/gross.mov"
# Echte Medien für die Vorschaubilder: ein JPEG (PHP-GD) und ein kurzes WebM
# (ffmpeg, VP8 kann auch das Chromium von Playwright).
mkdir -p "$D/Bilder"
php -r '$i = imagecreatetruecolor(1200, 800); imagefilledrectangle($i, 0, 0, 600, 800, imagecolorallocate($i, 232, 85, 78)); imagejpeg($i, $argv[1]);' "$D/Bilder/foto.jpg"
ffmpeg -loglevel error -f lavfi -i testsrc=duration=3:size=640x360:rate=25 -c:v libvpx -b:v 300k "$D/Bilder/clip.webm"

# Jedes Stück wartet 150 ms, damit Pause greift.
FAKE_S3_DIR="$TMP/s3" FAKE_S3_PUT_DELAY_MS=150 PHP_CLI_SERVER_WORKERS=6 \
  php -S 127.0.0.1:9100 tests/fake_s3.php > "$TMP/s3.log" 2>&1 &
TRANSFER_CONFIG="$TMP/config.php" PHP_CLI_SERVER_WORKERS=6 \
  php -S 127.0.0.1:8100 index.php > "$TMP/app.log" 2>&1 &
sleep 1

NODE_PATH="${NODE_PATH:-$(npm root -g)}" node tests/e2e.js http://127.0.0.1:8100 "$D" "$TMP/s3" \
  || { echo "--- app.log"; grep -v -E 'Accepted|Closing|poll event' "$TMP/app.log" | tail -30; echo "--- s3.log"; grep -v -E 'Accepted|Closing|poll event' "$TMP/s3.log" | tail -20; exit 1; }
