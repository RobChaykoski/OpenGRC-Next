#!/usr/bin/env bash
# Build an offline Debian 13 .deb bundle for LAB-SVC-01 or LAB-SENSOR-01.
# Recommended: run inside a fresh debian:13 container so every dependency is
# downloaded:
#   docker run --rm -v "$PWD:/work" -w /work debian:13 \
#     bash docs/operations/windows-detonation/lab/build-offline-bundle.sh svc out/svc
#   docker run --rm -v "$PWD:/work" -w /work debian:13 \
#     bash docs/operations/windows-detonation/lab/build-offline-bundle.sh sensor out/sensor

set -euo pipefail

usage() {
    cat <<'EOF'
Usage: build-offline-bundle.sh <svc|sensor> <output-dir>

Downloads .deb files and writes SHA256SUMS into <output-dir>. Run as root on
Debian 13 (or in a fresh debian:13 container) with internet access. Optional:
WITH_SURICATA=1 for the sensor bundle.
EOF
}

if [[ $# -ne 2 ]]; then
    usage >&2
    exit 2
fi

ROLE="$1"
OUT="$2"

case "$ROLE" in
    svc)
        PACKAGES=(dnsmasq nginx samba nftables openssl ca-certificates qemu-guest-agent)
        ;;
    sensor)
        PACKAGES=(tcpdump nftables qemu-guest-agent)
        if [[ "${WITH_SURICATA:-0}" == "1" ]]; then
            PACKAGES+=(suricata)
        fi
        ;;
    *)
        echo "error: role must be 'svc' or 'sensor'" >&2
        usage >&2
        exit 2
        ;;
esac

if [[ ${EUID:-$(id -u)} -ne 0 ]]; then
    echo "error: run as root (inside the debian:13 container or on a Debian 13 build host)" >&2
    exit 2
fi

if ! command -v apt-get >/dev/null 2>&1; then
    echo "error: apt-get not found; this script targets Debian 13" >&2
    exit 2
fi

if [[ -r /etc/os-release ]]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    if [[ "${ID:-}" != "debian" || "${VERSION_ID:-}" != "13" ]]; then
        echo "warning: expected Debian 13; found ${PRETTY_NAME:-unknown}. Package compatibility is your responsibility." >&2
    fi
fi

mkdir -p "$OUT"
OUT_ABS="$(cd "$OUT" && pwd)"
rm -f "$OUT_ABS"/*.deb "$OUT_ABS"/SHA256SUMS

export DEBIAN_FRONTEND=noninteractive
apt-get update -qq -o APT::Sandbox::User=root

# Solve the dependency closure against an empty dpkg status so the bundle
# contains every dependency and only one side of package alternatives (for
# example dnsmasq-base, not both dnsmasq-base and its conflicting lua variant),
# even when this script runs on a populated Debian 13 host.
STATE_DIR="$(mktemp -d)"
trap 'rm -rf "$STATE_DIR"' EXIT
mkdir -p "$STATE_DIR/archives/partial"
: > "$STATE_DIR/status"
apt-get -y --download-only \
    -o APT::Sandbox::User=root \
    -o "Dir::State::status=$STATE_DIR/status" \
    -o "Dir::Cache::archives=$OUT_ABS" \
    install "${PACKAGES[@]}"

shopt -s nullglob
debs=("$OUT_ABS"/*.deb)
if [[ ${#debs[@]} -eq 0 ]]; then
    echo "error: no .deb files were downloaded to $OUT_ABS" >&2
    exit 1
fi

(
    cd "$OUT_ABS"
    sha256sum ./*.deb > SHA256SUMS
)

echo "Bundle role: $ROLE"
echo "Packages: ${PACKAGES[*]}"
echo "Files: ${#debs[@]} .deb in $OUT_ABS"
echo "Checksums: $OUT_ABS/SHA256SUMS"
echo
echo "Make an ISO on the build host / Proxmox host:"
echo "  xorriso -as mkisofs -o windet-debs-${ROLE}.iso -V WINDET_DEBS '$OUT_ABS'"
echo "Inside the lab guest: mount /dev/sr0 /mnt && dpkg -i /mnt/*.deb"
