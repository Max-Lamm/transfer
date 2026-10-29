#!/usr/bin/env bash
# Browser-Test: App + Fake-S3 lokal starten, Playwright klickt den
# Machbarkeitstest durch. Braucht php und Playwright mit Chromium.
#   bash server/tests/e2e.sh
set -euo pipefail
cd "$(dirname "$0")/.."

TMP="$(mktemp -d)"
trap 'kill $(jobs -p) 2>/dev/null || true; rm -rf "$TMP"' EXIT

cat > "$TMP/config.php" <<PHP
<?php return [
  'ADMIN_PASSWORD_HASH' => '$(php -r 'echo password_hash("test", PASSWORD_DEFAULT);')',
  'S3_SCHEME' => 'http', 'S3_HOST' => '127.0.0.1:9100', 'S3_REGION' => 'de',
  'STORAGE_ZONE' => 'zone', 'STORAGE_PASSWORD' => 'pw',
  'CDN_HOST' => 'dl.example', 'CDN_TOKEN_KEY' => 'k',
];
PHP

# 4 Stücke à 64 MB plus Rest. ASCII-Name: Playwright verliert Dateien mit Umlaut im Pfad. Jedes PUT wartet 700 ms, damit Pause greift.
head -c $((200 * 1024 * 1024 + 12345)) /dev/urandom > "$TMP/Gruesse aus Muenchen.mov"

FAKE_S3_DIR="$TMP/s3" FAKE_S3_PUT_DELAY_MS=700 PHP_CLI_SERVER_WORKERS=4 \
  php -S 127.0.0.1:9100 tests/fake_s3.php > "$TMP/s3.log" 2>&1 &
TRANSFER_CONFIG="$TMP/config.php" PHP_CLI_SERVER_WORKERS=4 \
  php -S 127.0.0.1:8100 index.php > "$TMP/app.log" 2>&1 &
sleep 1

NODE_PATH="${NODE_PATH:-$(npm root -g)}" node tests/e2e.js http://127.0.0.1:8100 "$TMP/Gruesse aus Muenchen.mov" "$TMP/s3" \
  || { echo "--- app.log"; tail -20 "$TMP/app.log"; echo "--- s3.log"; tail -20 "$TMP/s3.log"; exit 1; }
