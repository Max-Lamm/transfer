#!/usr/bin/env bash
#
# Deploy auf den Uberspace, Muster wie video-review.
#
#   ./deploy.sh             # hochladen
#   ./deploy.sh --dry-run   # nur zeigen, was passieren würde
#
set -euo pipefail

HOST="${TRANSFER_HOST:-maxlamm@hernmann.uberspace.de}"
TARGET="${TRANSFER_TARGET:-/var/www/virtual/maxlamm/html/transfer/}"

cd "$(dirname "$0")"

DRY=""
if [[ "${1:-}" == "--dry-run" ]]; then
  DRY="--dry-run"
  echo "== Trockenlauf, es wird nichts geschrieben =="
fi

# $DRY bewusst unquoted, siehe video-review/deploy.sh (Bash 3.2 auf macOS).
rsync -av --delete $DRY \
  --exclude 'config.php' \
  --exclude 'tests/' \
  --exclude '.DS_Store' \
  server/ "$HOST:$TARGET"

echo
echo "Fertig. https://transfer.maxlamm.de/probe"
