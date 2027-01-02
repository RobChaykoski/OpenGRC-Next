#!/usr/bin/env bash
# Provision LAB-SENSOR-01 inside an isolated WINDET lab guest (Debian 13).
# Default is a dry run: it checks isolation and required commands, then prints
# the plan. Pass --apply to write configs and start packet capture.
#
# Safety: refuses to run with a default IPv4 route, with any global IPv4
# address outside 10.255.255.0/24, or if 10.255.255.30/24 is not on LAB_IFACE.

set -euo pipefail

LAB_IFACE="${LAB_IFACE:-eth0}"
LAB_IP="10.255.255.30"
LAB_PREFIX="10.255.255."
APPLY=0

usage() {
    cat <<'EOF'
Usage: provision-lab-sensor.sh [--apply]

  --apply   write configuration and start tcpdump capture (root required)
  no flag   dry run with isolation checks and prerequisite checks

Environment: LAB_IFACE (default eth0). The guest must already have static
10.255.255.30/24 on that interface and no default route.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --apply)
            APPLY=1
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "error: unknown argument: $1" >&2
            usage >&2
            exit 2
            ;;
    esac
done

if [[ -z "$LAB_IFACE" || ! "$LAB_IFACE" =~ ^[A-Za-z0-9_.:-]+$ ]]; then
    echo "error: invalid LAB_IFACE '$LAB_IFACE'" >&2
    exit 2
fi

command -v ip >/dev/null 2>&1 || { echo "error: ip command not found" >&2; exit 1; }

if ip -4 route show default 2>/dev/null | grep -q .; then
    echo "error: refusing to run: a default IPv4 route exists (lab guests must be isolated)" >&2
    ip -4 route show default >&2
    exit 1
fi

if ! ip -4 -o addr show dev "$LAB_IFACE" 2>/dev/null | grep -q "inet $LAB_IP/24"; then
    echo "error: refusing to run: $LAB_IFACE does not have static $LAB_IP/24" >&2
    echo "Configure the isolated lab interface first (see lab README) and retry." >&2
    exit 1
fi

while IFS= read -r addr; do
    [[ -n "$addr" ]] || continue
    if [[ "$addr" != "$LAB_PREFIX"* ]]; then
        echo "error: refusing to run: global IPv4 address $addr is outside 10.255.255.0/24" >&2
        exit 1
    fi
done < <(ip -4 -o addr show scope global | awk '{print $4}' | cut -d/ -f1)

if [[ $APPLY -eq 1 && ${EUID:-$(id -u)} -ne 0 ]]; then
    echo "error: --apply requires root" >&2
    exit 1
fi

REQUIRED=(tcpdump nft systemctl)
MISSING=()
for cmd in "${REQUIRED[@]}"; do
    command -v "$cmd" >/dev/null 2>&1 || MISSING+=("$cmd")
done
if [[ ${#MISSING[@]} -gt 0 ]]; then
    echo "error: missing required commands: ${MISSING[*]}" >&2
    echo "Install the offline bundle first (build-offline-bundle.sh sensor ...)." >&2
    exit 1
fi

TCPDUMP_BIN="$(command -v tcpdump)"
if [[ -z "$TCPDUMP_BIN" || ! -x "$TCPDUMP_BIN" ]]; then
    echo "error: tcpdump executable not found" >&2
    exit 1
fi

if [[ $APPLY -eq 0 ]]; then
    cat <<EOF
Dry run for LAB-SENSOR-01 on $LAB_IFACE ($LAB_IP/24). No changes made.
Would configure:
  - windet-capture systemd unit: tcpdump ($TCPDUMP_BIN) on $LAB_IFACE, 16 x 128 MiB ring in /var/log/windet-lab/pcap
  - /etc/nftables.conf default-deny input/output/forward, lab subnet only
  - /etc/sysctl.d/99-windet-lab.conf (ip_forward=0)
  - log directory /var/log/windet-lab/pcap
Optional (not installed here): Suricata/Zeek if present and approved; the script
reports whether either binary already exists.
Re-run with --apply to apply.
EOF
    exit 0
fi

LOG_DIR="/var/log/windet-lab"
PCAP_DIR="$LOG_DIR/pcap"
install -d -m 0755 /etc/windet-lab "$LOG_DIR"
install -d -m 0750 "$PCAP_DIR"

cat > /etc/systemd/system/windet-capture.service <<EOF
[Unit]
Description=WINDET lab isolated packet capture ($LAB_IFACE)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=$TCPDUMP_BIN -U -i $LAB_IFACE -n -s 0 -C 128 -W 16 -Z root -w $PCAP_DIR/windet-lab.pcap
Restart=on-failure
RestartSec=5

[Install]
WantedBy=multi-user.target
EOF

if [[ -f /etc/nftables.conf ]] && ! grep -q 'WINDET-LAB-SINK' /etc/nftables.conf; then
    cp -a /etc/nftables.conf "/etc/nftables.conf.bak-windet-lab-$(date -u +%Y%m%dT%H%M%SZ)"
fi
cat > /etc/nftables.conf <<EOF
#!/usr/sbin/nft -f
# WINDET-LAB-SINK: isolated lab sensor; no forwarding, no uplink egress.
flush ruleset
table inet windet_lab {
    chain input {
        type filter hook input priority 0; policy drop;
        iifname "lo" accept
        ct state established,related accept
        iifname "$LAB_IFACE" ip saddr 10.255.255.0/24 tcp dport { 22 } accept
    }
    chain forward {
        type filter hook forward priority 0; policy drop;
    }
    chain output {
        type filter hook output priority 0; policy drop;
        oifname "lo" accept
        ct state established,related accept
        oifname "$LAB_IFACE" ip daddr 10.255.255.0/24 accept
    }
}
EOF
nft -c -f /etc/nftables.conf >/dev/null

cat > /etc/sysctl.d/99-windet-lab.conf <<'EOF'
# WINDET lab: no forwarding between isolated lab and anything else.
net.ipv4.ip_forward=0
net.ipv6.conf.all.forwarding=0
EOF

sysctl -p /etc/sysctl.d/99-windet-lab.conf >/dev/null
systemctl daemon-reload
systemctl enable --now windet-capture >/dev/null 2>&1 || true
systemctl restart windet-capture
systemctl enable nftables >/dev/null 2>&1 || true
nft -f /etc/nftables.conf

{
    printf 'WINDET-LAB-SINK sensor provisioned %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf 'lab_ip=%s\n' "$LAB_IP"
    printf 'pcap_dir=%s\n' "$PCAP_DIR"
} > /etc/windet-lab/provisioned
chmod 644 /etc/windet-lab/provisioned

cat <<EOF
LAB-SENSOR-01 provisioned at $LAB_IP.
  Capture:   windet-capture (tcpdump -i $LAB_IFACE, 16 x 128 MiB ring in $PCAP_DIR)
  Firewall:  default-deny inet windet_lab; no forwarding; no default route
EOF

if command -v suricata >/dev/null 2>&1; then
    echo "Suricata is installed; configure it separately against 10.255.255.0/24 if approved."
else
    echo "Suricata/Zeek not installed; optional, add from offline bundle after review."
fi
