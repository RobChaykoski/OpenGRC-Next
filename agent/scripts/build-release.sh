#!/usr/bin/env bash
set -euo pipefail

# ADR 0079 requires signed release artifacts for production distribution.
# This script only produces explicitly-labelled unsigned pilot/lab artifacts;
# Windows Authenticode, macOS Developer ID/notarization and Linux repo signing
# are not implemented yet, so callers must opt in to the unsigned pilot gate.
ALLOW_UNSIGNED=0
for arg in "$@"; do
  case "$arg" in
    --allow-unsigned-pilot) ALLOW_UNSIGNED=1 ;;
    *)
      echo "usage: $0 --allow-unsigned-pilot" >&2
      exit 2
      ;;
  esac
done
if [ "$ALLOW_UNSIGNED" != "1" ]; then
  echo "refusing to build unsigned artifacts: release signing (ADR 0079) is not implemented; pass --allow-unsigned-pilot only for lab/pilot builds" >&2
  exit 1
fi

cd "$(dirname "$0")/.."
VERSION="${RELEASE_VERSION:-$(git describe --tags --always --dirty 2>/dev/null || echo 0.1.0-dev)}"
COMMIT="${RELEASE_COMMIT:-$(git rev-parse HEAD 2>/dev/null || echo unknown)}"
OUT="${RELEASE_OUT_DIR:-dist/release}"
TARGETS="${RELEASE_TARGETS:-linux/amd64 linux/arm64 darwin/amd64 darwin/arm64 windows/amd64 windows/arm64}"

rm -rf "$OUT"
mkdir -p "$OUT"

for target in $TARGETS; do
  os="${target%/*}"
  arch="${target#*/}"
  if [ -z "$os" ] || [ -z "$arch" ] || [ "$os" = "$target" ]; then
    echo "invalid target: $target (expected os/arch)" >&2
    exit 2
  fi
  dest="$OUT/$os-$arch"
  mkdir -p "$dest"
  ext=""
  if [ "$os" = "windows" ]; then ext=".exe"; fi
  CGO_ENABLED=0 GOOS="$os" GOARCH="$arch" go build -trimpath \
    -ldflags "-s -w -X main.version=${VERSION}" \
    -o "$dest/opengrc-agent$ext" ./cmd/opengrc-agent
  CGO_ENABLED=0 GOOS="$os" GOARCH="$arch" go build -trimpath -ldflags "-s -w" \
    -o "$dest/opengrc-pqverify$ext" ./cmd/opengrc-pqverify
done

go run ./scripts/release_metadata.go \
  -dir "$OUT" \
  -version "$VERSION" \
  -commit "$COMMIT" \
  -signing-status "unsigned-pilot"

(cd "$OUT" && sha256sum -c SHA256SUMS)
echo "unsigned pilot artifacts written to $OUT (release signing gate not satisfied)"
