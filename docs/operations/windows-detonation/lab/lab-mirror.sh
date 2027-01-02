#!/usr/bin/env bash
# Mirror isolated lab bridge traffic to the LAB-SENSOR-01 tap on pve3.
#
# Linux bridges forward known unicast only to the destination port, so a
# third VM on vmbr1 does not see WINDET <-> LAB-SVC traffic unless it is
# mirrored. This attaches a tc ingress mirror on each source VM's bridge-facing
# port (fwpr<vmid>p0, or tap<vmid>i0 if the firewall is disabled) to the sensor
# tap (tap<sensor_vmid>i0). Run as root on pve3 after the VMs are started:
#
#   ./lab-mirror.sh up --vm 1094 --vm 1095 --sensor 1096
#   ./lab-mirror.sh status --vm 1094 --vm 1095 --sensor 1096
#   ./lab-mirror.sh down --vm 1094 --vm 1095 --sensor 1096
#
# The filters are not persistent across VM stop/start; re-run `up` before each
# lab window. No traffic leaves the isolated bridge.

set -euo pipefail

ACTION="${1:-status}"
shift || true
SOURCES=(1094 1095)
SENSOR_VMID=1096

while [[ $# -gt 0 ]]; do
    case "$1" in
        --vm)
            [[ $# -ge 2 ]] || { echo "error: --vm needs a VMID" >&2; exit 2; }
            if [[ ${#SOURCES[@]} -eq 2 && "${SOURCES[0]}" == "1094" && "${SOURCES[1]}" == "1095" && "${SOURCES_SET:-0}" == "0" ]]; then
                SOURCES=()
                SOURCES_SET=1
            fi
            SOURCES+=("$2")
            shift 2
            ;;
        --sensor)
            [[ $# -ge 2 ]] || { echo "error: --sensor needs a VMID" >&2; exit 2; }
            SENSOR_VMID="$2"
            shift 2
            ;;
        -h|--help)
            sed -n '2,20p' "$0" | sed 's/^# \{0,1\}//'
            exit 0
            ;;
        *)
            echo "error: unknown argument: $1" >&2
            exit 2
            ;;
    esac
done

if [[ ${EUID:-$(id -u)} -ne 0 ]]; then
    echo "error: run as root on pve3" >&2
    exit 2
fi

if ! command -v tc >/dev/null 2>&1; then
    echo "error: tc not found; run on the Proxmox host" >&2
    exit 2
fi

find_port() {
    local vmid="$1"
    if [[ -d "/sys/class/net/fwpr${vmid}p0" ]]; then
        echo "fwpr${vmid}p0"
    elif [[ -d "/sys/class/net/tap${vmid}i0" ]]; then
        echo "tap${vmid}i0"
    fi
}

sensor_tap="tap${SENSOR_VMID}i0"
if [[ ! -d "/sys/class/net/${sensor_tap}" ]]; then
    echo "error: sensor tap ${sensor_tap} not found; start LAB-SENSOR-01 (VM ${SENSOR_VMID}) first" >&2
    exit 1
fi

case "$ACTION" in
    up)
        for vmid in "${SOURCES[@]}"; do
            port="$(find_port "$vmid")"
            if [[ -z "$port" ]]; then
                echo "skip VM ${vmid}: no running bridge port (fwpr${vmid}p0/tap${vmid}i0)"
                continue
            fi
            tc qdisc del dev "$port" clsact 2>/dev/null || true
            tc qdisc add dev "$port" clsact
            tc filter add dev "$port" ingress matchall action mirred egress mirror dev "$sensor_tap"
            echo "mirroring ${port} ingress -> ${sensor_tap}"
        done
        ;;
    down)
        for vmid in "${SOURCES[@]}"; do
            port="$(find_port "$vmid")"
            [[ -n "$port" ]] || continue
            if tc qdisc show dev "$port" 2>/dev/null | grep -q clsact; then
                tc qdisc del dev "$port" clsact 2>/dev/null || true
                echo "removed mirror on ${port}"
            fi
        done
        ;;
    status)
        for vmid in "${SOURCES[@]}"; do
            port="$(find_port "$vmid")"
            if [[ -z "$port" ]]; then
                echo "VM ${vmid}: no running bridge port"
                continue
            fi
            if tc filter show dev "$port" ingress 2>/dev/null | grep -qi "mirror"; then
                echo "VM ${vmid} (${port}): mirroring -> ${sensor_tap}"
            else
                echo "VM ${vmid} (${port}): no mirror"
            fi
        done
        ;;
    *)
        echo "error: action must be up, down or status" >&2
        exit 2
        ;;
esac
