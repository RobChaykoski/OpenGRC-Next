#!/usr/bin/env bash
set -euo pipefail
umask 077
LOG="$HOME/ocr-labdb-ingest.log"
CFG="$HOME/.config/ocr-labdb"
if [ ! -r "$CFG/metadata-ingest.yaml" ]; then
  echo "missing metadata ingestion workflow" >> "$LOG"
  exit 2
fi
echo "[$(date -u +%Y-%m-%dT%H:%M:%SZ)] starting OCR labdb metadata ingestion" >> "$LOG"
RC=0
docker run --rm -u 0:0 --network host \
  -v "$CFG:/work" \
  -e PYTHONPATH=/work -e HOME=/tmp \
  --entrypoint metadata \
  docker.getcollate.io/openmetadata/ingestion:2.1.2 \
  ingest -c /work/metadata-ingest.yaml >> "$LOG" 2>&1 || RC=$?
echo "[$(date -u +%Y-%m-%dT%H:%M:%SZ)] finished OCR labdb metadata ingestion (rc=$RC)" >> "$LOG"
exit "$RC"
