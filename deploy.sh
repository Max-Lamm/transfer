#!/usr/bin/env bash
#
# Deploy auf den Uberspace, Muster wie video-review.
#
#   ./deploy.sh             # hochladen
#   ./deploy.sh --dry-run   # nur zeigen, was passieren würde
#
set -euo pipefail

cd "$(dirname "$0")"

# Zugang zum Server steht in deploy.env (gitignoriert). Vorlage: deploy.env.sample.
[[ -f deploy.env ]] && source deploy.env
HOST="${TRANSFER_HOST:?TRANSFER_HOST fehlt, siehe deploy.env.sample}"
TARGET="${TRANSFER_TARGET:?TRANSFER_TARGET fehlt, siehe deploy.env.sample}"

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
echo "Fertig. https://transfer.maxlamm.de/admin"
