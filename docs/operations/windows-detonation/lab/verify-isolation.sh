#!/usr/bin/env bash
# Read-only isolation check for WINDET lab guests. Run on the Proxmox host
# (pve3) as root:
#   ./verify-isolation.sh --vm 1094 --vm 1095 --vm 1096
# Checks that the lab bridge has no physical uplink and no host address, that
# every listed VM only has NICs on the lab bridge with no host shares/USB/PCI
# passthrough, and that no listed VMID is in a vzdump job.

set -euo pipefail

BRIDGE="${LAB_BRIDGE:-vmbr1}"
VMIDS=()
FAILURES=0

usage() {
    cat <<'EOF'
Usage: verify-isolation.sh --vm <vmid> [--vm <vmid> ...] [--bridge <bridge>]

Read-only. Exits 0 when all checks pass, 1 on any violation, 2 on usage error.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --vm)
            [[ $# -ge 2 ]] || { echo "error: --vm needs a VMID" >&2; exit 2; }
            VMIDS+=("$2")
            shift 2
            ;;
        --bridge)
            [[ $# -ge 2 ]] || { echo "error: --bridge needs a name" >&2; exit 2; }
            BRIDGE="$2"
            shift 2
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

if [[ ${#VMIDS[@]} -eq 0 ]]; then
    echo "error: pass at least one --vm <vmid>" >&2
    usage >&2
    exit 2
fi

if [[ -z "$BRIDGE" || ! "$BRIDGE" =~ ^[A-Za-z0-9_.-]+$ ]]; then
    echo "error: invalid bridge name '$BRIDGE'" >&2
    exit 2
fi

if [[ ${EUID:-$(id -u)} -ne 0 ]]; then
    echo "error: run as root (sudo) on the Proxmox host so qm and /etc/pve/jobs.cfg are readable" >&2
    exit 2
fi

if ! command -v qm >/dev/null 2>&1; then
    echo "error: qm not found; this script must run on the Proxmox host" >&2
    exit 2
fi

pass() { echo "PASS  $*"; }
warn() { echo "WARN  $*"; }
fail() { echo "FAIL  $*"; FAILURES=$((FAILURES + 1)); }

echo "Checking bridge $BRIDGE..."
if [[ ! -d "/sys/class/net/$BRIDGE" ]]; then
    fail "bridge $BRIDGE does not exist on this host"
else
    pass "bridge $BRIDGE exists"

    if [[ -d "/sys/class/net/$BRIDGE/brif" ]]; then
        ports="$(ls -1 "/sys/class/net/$BRIDGE/brif" 2>/dev/null || true)"
        if [[ -z "$ports" ]]; then
            pass "bridge $BRIDGE has no attached ports"
        else
            while IFS= read -r port; do
                [[ -n "$port" ]] || continue
                if [[ "$port" =~ ^(tap|veth|fwbr|fwpr|fwln) ]]; then
                    pass "bridge $BRIDGE port $port is a virtual lab port"
                elif [[ -e "/sys/class/net/$port/device" ]]; then
                    fail "bridge $BRIDGE has physical/uplink port $port"
                else
                    fail "bridge $BRIDGE has unexpected non-lab port $port"
                fi
            done <<< "$ports"
        fi
    else
        warn "bridge $BRIDGE has no brif directory; it may not be a Linux bridge"
    fi

    if ip -4 -o addr show dev "$BRIDGE" 2>/dev/null | grep -q ' inet '; then
        fail "bridge $BRIDGE has an IPv4 address (must have no host IP)"
    else
        pass "bridge $BRIDGE has no IPv4 address"
    fi
    if ip -6 -o addr show dev "$BRIDGE" scope global 2>/dev/null | grep -q ' inet6 '; then
        fail "bridge $BRIDGE has a global IPv6 address (must have no host IP)"
    else
        pass "bridge $BRIDGE has no global IPv6 address"
    fi
fi

backup_jobs=""
if [[ -r /etc/pve/jobs.cfg ]]; then
    backup_jobs="$(grep -E '^[[:space:]]*vmid:?[[:space:]]' /etc/pve/jobs.cfg || true)"
else
    warn "/etc/pve/jobs.cfg is not readable; skipping backup-job exclusion check"
fi

for vmid in "${VMIDS[@]}"; do
    echo "Checking VM $vmid..."
    if [[ ! "$vmid" =~ ^[0-9]+$ ]]; then
        fail "VMID '$vmid' is not numeric"
        continue
    fi

    if ! config="$(qm config "$vmid" 2>/dev/null)"; then
        fail "VM $vmid has no readable configuration"
        continue
    fi

    net_count=0
    while IFS= read -r line; do
        [[ -n "$line" ]] || continue
        if [[ "$line" =~ ^net[0-9]+: ]]; then
            net_count=$((net_count + 1))
            if [[ "$line" != *"bridge=$BRIDGE"* ]]; then
                fail "VM $vmid has a NIC not on $BRIDGE: $line"
            else
                pass "VM $vmid NIC on $BRIDGE"
            fi
            if [[ "$line" == *vmbr0* ]]; then
                fail "VM $vmid references vmbr0 in NIC config: $line"
            fi
        fi
        if [[ "$line" =~ ^(hostpci[0-9]*|usb[0-9]*|virtiofs[0-9]*|9p|share|args): ]]; then
            fail "VM $vmid has forbidden passthrough/share key: $line"
        fi
        if [[ "$line" =~ ^onboot:[[:space:]]*1 ]]; then
            warn "VM $vmid has onboot enabled; lab guests should be manual-start only"
        fi
    done <<< "$config"

    if [[ $net_count -eq 0 ]]; then
        fail "VM $vmid has no NIC configured"
    else
        pass "VM $vmid has $net_count NIC(s), all on $BRIDGE"
    fi

    if [[ -n "$backup_jobs" ]] && grep -Eq "(^|[^0-9])$vmid([^0-9]|$)" <<< "$backup_jobs"; then
        fail "VM $vmid appears in a vzdump backup job in /etc/pve/jobs.cfg"
    elif [[ -n "$backup_jobs" ]]; then
        pass "VM $vmid is not listed in vzdump backup jobs"
    fi
done

if [[ $FAILURES -gt 0 ]]; then
    echo "RESULT: FAIL ($FAILURES violation(s))"
    exit 1
fi
echo "RESULT: PASS"
