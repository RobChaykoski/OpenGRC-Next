#!/usr/bin/env bash
# Provision LAB-SVC-01 inside an isolated WINDET lab guest (Debian 13).
# Default is a dry run: it checks isolation and required commands, then prints
# the plan. Pass --apply to write configs and start services.
#
# Safety: refuses to run with a default IPv4 route, with any global IPv4
# address outside 10.255.255.0/24, or if 10.255.255.20/24 is not on LAB_IFACE.

set -euo pipefail

LAB_IFACE="${LAB_IFACE:-eth0}"
LAB_IP="10.255.255.20"
LAB_PREFIX="10.255.255."
APPLY=0

usage() {
    cat <<'EOF'
Usage: provision-lab-svc.sh [--apply]

  --apply   write configuration and start services (root required)
  no flag   dry run with isolation checks and prerequisite checks

Environment: LAB_IFACE (default eth0). The guest must already have static
10.255.255.20/24 on that interface and no default route.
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

REQUIRED=(dnsmasq nginx smbd smbpasswd testparm nft openssl systemctl useradd)
MISSING=()
for cmd in "${REQUIRED[@]}"; do
    command -v "$cmd" >/dev/null 2>&1 || MISSING+=("$cmd")
done
if [[ ${#MISSING[@]} -gt 0 ]]; then
    echo "error: missing required commands: ${MISSING[*]}" >&2
    echo "Install the offline bundle first (build-offline-bundle.sh svc ...)." >&2
    exit 1
fi

if [[ $APPLY -eq 0 ]]; then
    cat <<EOF
Dry run for LAB-SVC-01 on $LAB_IFACE ($LAB_IP/24). No changes made.
Would configure:
  - /etc/dnsmasq.conf (DNS wildcard to $LAB_IP, query log, no upstream)
  - /etc/nginx sites windet-lab on $LAB_IP:80 and :443 (self-signed) with metadata access log
  - /etc/samba/smb.conf standalone share \\\\$LAB_IP\\windet-lab (synthetic user labuser)
  - /etc/nftables.conf default-deny input/output/forward, lab subnet only
  - /etc/sysctl.d/99-windet-lab.conf (ip_forward=0), logrotate, synthetic sample data
  - SMB credential file /etc/windet-lab/smb-credentials.txt (root-only, generated once)
Re-run with --apply to apply.
EOF
    exit 0
fi

LOG_DIR="/var/log/windet-lab"
CREDS_FILE="/etc/windet-lab/smb-credentials.txt"

install -d -m 0755 /etc/windet-lab /var/lib/windet-lab/nginx-body "$LOG_DIR"
install -d -m 0750 /srv/windet-lab/share

# --- synthetic SMB credential (generated once, root-only) --------------------
if [[ -s "$CREDS_FILE" ]]; then
    SMB_PASSWORD="$(sed -n 's/^LAB_SMB_PASSWORD=//p' "$CREDS_FILE" | head -n 1)"
else
    SMB_PASSWORD="$(openssl rand -base64 24 | tr -d '/+=\n' | cut -c1-20)"
    {
        printf 'LAB_SMB_USER=WINDETLAB\\labuser\n'
        printf 'LAB_SMB_PASSWORD=%s\n' "$SMB_PASSWORD"
    } > "$CREDS_FILE"
fi
if [[ -z "$SMB_PASSWORD" ]]; then
    echo "error: could not read or generate SMB password" >&2
    exit 1
fi
chmod 600 "$CREDS_FILE"

if ! id -u labuser >/dev/null 2>&1; then
    useradd --system --no-create-home --shell /usr/sbin/nologin labuser
fi
chown labuser:labuser /srv/windet-lab/share

if [[ ! -f /srv/windet-lab/share/synthetic-customer-data.csv ]]; then
    cat > /srv/windet-lab/share/synthetic-customer-data.csv <<'CSV'
record_id,name,email,note
SYN-001,Synthetic Person One,synthetic1@example.invalid,lab-only fake row
SYN-002,Synthetic Person Two,synthetic2@example.invalid,lab-only fake row
SYN-003,Synthetic Person Three,synthetic3@example.invalid,lab-only fake row
CSV
    chown labuser:labuser /srv/windet-lab/share/synthetic-customer-data.csv
    chmod 0640 /srv/windet-lab/share/synthetic-customer-data.csv
fi
printf '%s\n%s\n' "$SMB_PASSWORD" "$SMB_PASSWORD" | smbpasswd -s -a labuser >/dev/null

# --- dnsmasq wildcard sink ---------------------------------------------------
if [[ -f /etc/dnsmasq.conf ]] && ! grep -q 'WINDET-LAB-SINK' /etc/dnsmasq.conf; then
    cp -a /etc/dnsmasq.conf "/etc/dnsmasq.conf.bak-windet-lab-$(date -u +%Y%m%dT%H%M%SZ)"
fi
rm -f /etc/dnsmasq.d/windet-lab.conf
cat > /etc/dnsmasq.conf <<EOF
# WINDET-LAB-SINK: isolated lab DNS sink; no upstream resolvers.
listen-address=$LAB_IP
bind-interfaces
no-resolv
no-hosts
cache-size=0
address=/#/$LAB_IP
log-queries
log-facility=$LOG_DIR/dns.log
EOF
install -d -m 0755 "$LOG_DIR"
touch "$LOG_DIR/dns.log"
chown dnsmasq:adm "$LOG_DIR/dns.log" 2>/dev/null || true
chmod 0640 "$LOG_DIR/dns.log"

# --- nginx HTTP/HTTPS sink ---------------------------------------------------
install -d -m 0755 /etc/windet-lab/tls
if [[ ! -s /etc/windet-lab/tls/sink.crt || ! -s /etc/windet-lab/tls/sink.key ]]; then
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 \
        -subj '/CN=lab-sink.windet.test' \
        -keyout /etc/windet-lab/tls/sink.key \
        -out /etc/windet-lab/tls/sink.crt >/dev/null 2>&1
    chmod 600 /etc/windet-lab/tls/sink.key
fi

cat > /etc/nginx/conf.d/windet-log-format.conf <<'EOF'
# WINDET-LAB-SINK metadata access log format.
log_format windet_sink '$time_iso8601 $remote_addr $request_method $uri $status $request_length $body_bytes_sent';
EOF

cat > /etc/nginx/sites-available/windet-lab <<EOF
# WINDET-LAB-SINK: isolated lab HTTP/HTTPS sink.
server {
    listen $LAB_IP:80 default_server;
    server_name _;
    access_log $LOG_DIR/http-access.log windet_sink;
    client_max_body_size 1m;

    location / {
        default_type text/plain;
        return 200 "windet-lab-sink\n";
    }
}

server {
    listen $LAB_IP:443 ssl default_server;
    server_name _;
    ssl_certificate /etc/windet-lab/tls/sink.crt;
    ssl_certificate_key /etc/windet-lab/tls/sink.key;
    access_log $LOG_DIR/https-access.log windet_sink;
    client_max_body_size 1m;

    location / {
        default_type text/plain;
        return 200 "windet-lab-sink\n";
    }
}
EOF
ln -sf /etc/nginx/sites-available/windet-lab /etc/nginx/sites-enabled/windet-lab
if [[ -e /etc/nginx/sites-enabled/default || -L /etc/nginx/sites-enabled/default ]]; then
    rm -f /etc/nginx/sites-enabled/default
fi
for f in http-access.log https-access.log; do
    touch "$LOG_DIR/$f"
    chown www-data:adm "$LOG_DIR/$f" 2>/dev/null || true
    chmod 0640 "$LOG_DIR/$f"
done
nginx -t >/dev/null

# --- Samba synthetic share ---------------------------------------------------
if [[ -f /etc/samba/smb.conf ]] && ! grep -q 'WINDET-LAB-SINK' /etc/samba/smb.conf; then
    cp -a /etc/samba/smb.conf "/etc/samba/smb.conf.bak-windet-lab-$(date -u +%Y%m%dT%H%M%SZ)"
fi
cat > /etc/samba/smb.conf <<EOF
# WINDET-LAB-SINK: isolated synthetic lab share only.
[global]
   workgroup = WINDETLAB
   server role = standalone server
   security = user
   map to guest = never
   server min protocol = SMB2
   smb ports = 445
   interfaces = $LAB_IP/24
   bind interfaces only = yes
   hosts allow = 10.255.255.0/24 127.0.0.1
   hosts deny = ALL
   log file = $LOG_DIR/smb.log
   max log size = 1000
   load printers = no
   printing = bsd
   printcap name = /dev/null
   disable spoolss = yes
   server string = WINDET lab synthetic sink

[windet-lab]
   path = /srv/windet-lab/share
   read only = no
   browseable = yes
   valid users = labuser
   create mask = 0640
   directory mask = 0750
EOF
testparm -s >/dev/null

# --- nftables default deny ---------------------------------------------------
if [[ -f /etc/nftables.conf ]] && ! grep -q 'WINDET-LAB-SINK' /etc/nftables.conf; then
    cp -a /etc/nftables.conf "/etc/nftables.conf.bak-windet-lab-$(date -u +%Y%m%dT%H%M%SZ)"
fi
cat > /etc/nftables.conf <<EOF
#!/usr/sbin/nft -f
# WINDET-LAB-SINK: isolated lab service; no forwarding, no uplink egress.
flush ruleset
table inet windet_lab {
    chain input {
        type filter hook input priority 0; policy drop;
        iifname "lo" accept
        ct state established,related accept
        iifname "$LAB_IFACE" ip saddr 10.255.255.0/24 tcp dport { 22, 53, 80, 443, 445 } accept
        iifname "$LAB_IFACE" ip saddr 10.255.255.0/24 udp dport { 53 } accept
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

cat > /etc/logrotate.d/windet-lab <<EOF
$LOG_DIR/*.log {
    daily
    rotate 7
    compress
    missingok
    notifempty
    copytruncate
}
EOF

sysctl -p /etc/sysctl.d/99-windet-lab.conf >/dev/null
systemctl enable --now dnsmasq >/dev/null 2>&1 || true
systemctl restart dnsmasq
systemctl enable --now nginx >/dev/null 2>&1 || true
# Debian package postinst may have started nginx with the default site before
# the files were written; always restart so the new listen addresses apply.
systemctl restart nginx
systemctl enable --now smbd >/dev/null 2>&1 || true
systemctl restart smbd
systemctl enable nftables >/dev/null 2>&1 || true
nft -f /etc/nftables.conf

{
    printf 'WINDET-LAB-SINK provisioned %s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf 'lab_ip=%s\n' "$LAB_IP"
    printf 'smb_credentials=%s\n' "$CREDS_FILE"
} > /etc/windet-lab/provisioned
chmod 644 /etc/windet-lab/provisioned

cat <<EOF
LAB-SVC-01 provisioned at $LAB_IP.
  DNS sink:      dnsmasq (wildcard A -> $LAB_IP), log $LOG_DIR/dns.log
  HTTP/HTTPS:    nginx on $LAB_IP:80 and :443, logs $LOG_DIR/http(s)-access.log
  SMB sink:      \\\\$LAB_IP\\windet-lab, user WINDETLAB\\labuser
  SMB credential: $CREDS_FILE (mode 600; synthetic, lab-only; do not copy to OpenGRC)
  Firewall:      default-deny inet windet_lab; no forwarding; no default route
Verify: dig @$LAB_IP anything.windet.test +short ; curl -s http://$LAB_IP/
EOF
