#!/usr/bin/env bash
# Build latency-pilot.zip with a single latency-pilot/ root, honouring .distignore.
# Usage: bin/build-zip.sh [output-dir]
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
OUT="${1:-$ROOT/dist}"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
( cd "$ROOT" && npm run build --silent )
mkdir -p "$STAGE/latency-pilot" "$OUT"
rsync -a --exclude-from="$ROOT/.distignore" "$ROOT/" "$STAGE/latency-pilot/"
rm -f "$OUT/latency-pilot.zip"
( cd "$STAGE" && zip -qr "$OUT/latency-pilot.zip" latency-pilot )
echo "$OUT/latency-pilot.zip"
