#!/usr/bin/env python3
"""windet-lab — safe operator orchestrator for the WINDET detonation chamber.

Runs on pve3 as root. Automates the repetitive host-side lifecycle (snapshots,
isolated link, packet mirror, guest-agent commands, evidence collection and
rollback) while keeping a human verification gate: results are only recorded
as accepted after the operator reviews them. Evidence is never submitted to
OpenGRC automatically.

Examples:
    windet-lab status
    windet-lab scenarios
    windet-lab menu
    windet-lab smoke
    windet-lab run T1490
    windet-lab restore
    windet-lab promote-baseline
"""

from __future__ import annotations

import argparse
import base64
import json
import re
import shutil
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

WINDET = 1094
LAB_SVC = 1095
LAB_SENSOR = 1096
WINDET_MAC = "BC:24:11:DE:70:01"
DRY_RUN = False

TOOLS_DIR = Path("/var/lib/windet-lab/tools")
RUNS_DIR = Path("/var/lib/windet-lab/runs")
MIRROR_SCRIPT = "/usr/local/sbin/windet-lab-mirror.sh"
LEGACY_BASELINE = "clean-baseline"
AUTOMATION_BASELINE = "automation-baseline"

SCENARIOS: dict[str, dict[str, Any]] = {
    "smoke": {
        "title": "Network smoke test (non-destructive)",
        "description": "Static IP/DNS, TCP 80/443/445, HTTP sink, wildcard DNS and no-default-route check.",
        "requires_approval": False,
    },
    "T1490": {
        "title": "Inhibit System Recovery (lab success path)",
        "description": "Create and delete VSS shadow copies in the disposable clone.",
        "requires_approval": True,
        "template": "T1490.json",
    },
    "T1070.001": {
        "title": "Clear Windows Event Logs",
        "description": "Clear the Security event log in the disposable clone.",
        "requires_approval": True,
        "template": "T1070.001.json",
    },
    "T1562.001": {
        "title": "Impair Defenses (service stop/disable)",
        "description": "Stop and disable the Print Spooler service in the disposable clone.",
        "requires_approval": True,
        "template": "T1562.001.json",
    },
    "T1041": {
        "title": "Exfiltration Over C2 Channel (synthetic marker)",
        "description": "POST a synthetic marker and query DNS against LAB-SVC-01; captures sensor PCAP.",
        "requires_approval": True,
        "template": "T1041.json",
    },
    "T1021.002": {
        "title": "SMB/Admin Share access",
        "description": "Map the synthetic lab SMB share and list/write a marker; captures logon and PCAP.",
        "requires_approval": True,
        "template": "T1021.002.json",
    },
}


class LabError(RuntimeError):
    pass


def now_iso() -> str:
    return datetime.now(timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z")


def stamp() -> str:
    return datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")


def log(message: str) -> None:
    print(message, flush=True)


def shell(argv: list[str], *, check: bool = True, timeout: int = 180) -> subprocess.CompletedProcess[str]:
    if DRY_RUN:
        log("DRY-RUN: " + " ".join(argv))
        return subprocess.CompletedProcess(argv, 0, "", "")
    proc = subprocess.run(argv, capture_output=True, text=True, timeout=timeout)
    if check and proc.returncode != 0:
        detail = (proc.stderr or proc.stdout or "").strip()
        raise LabError(f"command failed ({proc.returncode}): {' '.join(argv)}\n{detail}")
    return proc


def qm(*args: str, check: bool = True, timeout: int = 180) -> str:
    return shell(["qm", *args], check=check, timeout=timeout).stdout


def require_pve3() -> None:
    if shutil.which("qm") is None:
        raise LabError("qm not found; run windet-lab on pve3")
    if not Path("/etc/pve").is_dir():
        raise LabError("run windet-lab on the Proxmox host (pve3)")


def vm_status(vmid: int) -> str:
    out = qm("status", str(vmid), check=False)
    match = re.search(r"status:\s*(\w+)", out)
    return match.group(1) if match else "unknown"


def wait_vm_status(vmid: int, wanted: str, timeout: int = 90) -> None:
    deadline = time.time() + timeout
    while time.time() < deadline:
        if vm_status(vmid) == wanted:
            return
        time.sleep(2)
    raise LabError(f"VM {vmid} did not reach status {wanted} within {timeout}s")


def agent_ready(vmid: int) -> bool:
    if DRY_RUN:
        return True
    proc = subprocess.run(["qm", "agent", str(vmid), "ping"], capture_output=True, text=True, timeout=15)
    return proc.returncode == 0


def wait_agent(vmid: int, timeout: int = 120) -> bool:
    deadline = time.time() + timeout
    while time.time() < deadline:
        if agent_ready(vmid):
            return True
        time.sleep(2)
    return False


def guest_exec(vmid: int, argv: list[str], timeout: int = 180) -> tuple[int, str, str]:
    if DRY_RUN:
        log(f"DRY-RUN guest {vmid}: {' '.join(argv)}")
        return 0, "", ""
    proc = subprocess.run(["qm", "guest", "exec", str(vmid), "--", *argv], capture_output=True, text=True, timeout=timeout)
    if proc.returncode != 0:
        raise LabError(f"guest exec failed on VM {vmid}: {(proc.stderr or proc.stdout).strip()}")
    try:
        payload = json.loads(proc.stdout)
    except json.JSONDecodeError as exc:
        raise LabError(f"guest exec returned non-JSON on VM {vmid}: {proc.stdout[:300]}") from exc
    return int(payload.get("exitcode", 1)), payload.get("out-data", "") or "", payload.get("err-data", "") or ""


def ps_encoded(script: str) -> str:
    return base64.b64encode(script.encode("utf-16le")).decode("ascii")


def guest_powershell(vmid: int, script: str, timeout: int = 180) -> tuple[int, str, str]:
    return guest_exec(
        vmid,
        ["powershell.exe", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-EncodedCommand", ps_encoded(script)],
        timeout=timeout,
    )


def upload_text(vmid: int, remote_path: str, text: str) -> None:
    blob = base64.b64encode(text.encode("utf-8")).decode("ascii")
    ps = f"$p = '{remote_path}'; $d = [IO.Path]::GetDirectoryName($p); [IO.Directory]::CreateDirectory($d) | Out-Null; [IO.File]::WriteAllBytes($p, [Convert]::FromBase64String('{blob}'))"
    code, out, err = guest_powershell(vmid, ps)
    if code != 0:
        raise LabError(f"upload failed to {remote_path}: {err.strip() or out.strip()}")


def read_text(vmid: int, remote_path: str) -> str:
    ps = f"if (Test-Path -LiteralPath '{remote_path}') {{ [IO.File]::ReadAllText('{remote_path}') }} else {{ exit 3 }}"
    code, out, err = guest_powershell(vmid, ps)
    if code != 0:
        raise LabError(f"read failed {remote_path}: {err.strip() or out.strip()}")
    return out.lstrip("\ufeff")


def list_snapshots(vmid: int) -> list[str]:
    out = qm("listsnapshot", str(vmid), check=False)
    names: list[str] = []
    for line in out.splitlines():
        match = re.search(r"->\s+(\S+)\s+\d{4}-\d{2}-\d{2}", line)
        if match and match.group(1) != "current":
            names.append(match.group(1))
    return names


def resolve_baseline() -> str:
    snaps = list_snapshots(WINDET)
    return AUTOMATION_BASELINE if AUTOMATION_BASELINE in snaps else LEGACY_BASELINE


def ask_yes_no(question: str, default: bool = False) -> bool:
    suffix = "[Y/n]" if default else "[y/N]"
    try:
        answer = input(f"{question} {suffix} ").strip().lower()
    except EOFError:
        return default
    if not answer:
        return default
    return answer in ("y", "yes")


def ask_text(question: str, default: str = "") -> str:
    prompt = f"{question} [{default}]: " if default else f"{question}: "
    try:
        answer = input(prompt).strip()
    except EOFError:
        return default
    return answer or default


def human_verify(scenario: str, summary: str) -> tuple[bool, str, str]:
    log("")
    log("================ HUMAN VERIFICATION REQUIRED ================")
    log(summary)
    log("=============================================================")
    accepted = ask_yes_no("Do you verify and accept this result? (technical checks only, no OpenGRC submission)", default=False)
    verifier = ask_text("Verifier name / approval reference", default="") if accepted else ""
    notes = ask_text("Verification notes (optional)", default="") if accepted else ""
    return accepted, verifier, notes


def write_run_record(scenario: str, accepted: bool, verifier: str, notes: str, details: dict[str, Any]) -> Path:
    runs_dir = RUNS_DIR
    run_id = f"{stamp()}-{scenario.replace('.', '-')}"
    run_dir = runs_dir / run_id
    if not DRY_RUN:
        run_dir.mkdir(parents=True, exist_ok=True)
    record = {
        "runId": run_id,
        "scenario": scenario,
        "recordedAt": now_iso(),
        "accepted": accepted,
        "verifier": verifier,
        "notes": notes,
        "details": details,
    }
    if not DRY_RUN:
        (run_dir / "run.json").write_text(json.dumps(record, indent=2, sort_keys=True), encoding="utf-8")
        log(f"Run record: {run_dir / 'run.json'}")
    return run_dir


def ensure_lab_running() -> None:
    for vmid, name in ((LAB_SVC, "LAB-SVC-01"), (LAB_SENSOR, "LAB-SENSOR-01")):
        if vm_status(vmid) != "running":
            log(f"Starting {name} (VM {vmid})...")
            qm("start", str(vmid))
            wait_vm_status(vmid, "running", timeout=60)
        if not wait_agent(vmid, timeout=90):
            raise LabError(f"{name} guest agent not responding")
    svc_code, svc_out, _ = guest_exec(LAB_SVC, ["systemctl", "is-active", "dnsmasq", "nginx", "smbd"])
    if svc_code != 0 or any(state != "active" for state in svc_out.split()):
        raise LabError(f"LAB-SVC-01 services not active: {svc_out.strip()}")
    sensor_code, sensor_out, _ = guest_exec(LAB_SENSOR, ["systemctl", "is-active", "windet-capture"])
    if sensor_code != 0 or sensor_out.strip() != "active":
        raise LabError(f"LAB-SENSOR-01 capture not active: {sensor_out.strip()}")


def mirror(action: str) -> str:
    out = shell([MIRROR_SCRIPT, action, "--vm", str(WINDET), "--vm", str(LAB_SVC), "--sensor", str(LAB_SENSOR)], check=False).stdout
    if action != "status":
        out += shell([MIRROR_SCRIPT, "status", "--vm", str(WINDET), "--vm", str(LAB_SVC), "--sensor", str(LAB_SENSOR)], check=False).stdout
    return out.strip()


def sensor_pcap_summary() -> str:
    code, out, _ = guest_exec(LAB_SENSOR, ["/bin/sh", "-c", "ls -l /var/log/windet-lab/pcap; cat /var/log/windet-lab/pcap/windet-lab.pcap00 2>/dev/null | wc -c"])
    return out.strip() if code == 0 else "pcap summary unavailable"


def set_windet_link(up: bool) -> None:
    net = f"e1000={WINDET_MAC},bridge=vmbr1,firewall=1"
    if not up:
        net += ",link_down=1"
    qm("set", str(WINDET), "--net0", net)


def prepare_windet(purpose: str) -> str:
    """Create a temporary pre-run snapshot (if stopping from baseline) and start."""
    if vm_status(WINDET) == "running":
        if not agent_ready(WINDET):
            raise LabError(
                "WINDET-01 is running but QEMU guest agent is not responding. "
                "In the console open WINDET_TOOLS and run install-agent.cmd once, then retry."
            )
        return "existing-running"
    snap_name = f"pre-{purpose}-{stamp()}"
    snaps = list_snapshots(WINDET)
    if LEGACY_BASELINE not in snaps and AUTOMATION_BASELINE not in snaps:
        raise LabError("Neither clean-baseline nor automation-baseline snapshot exists")
    qm("snapshot", str(WINDET), snap_name, "--description", f"Pre-run snapshot for {purpose}; temporary", timeout=180)
    set_windet_link(True)
    qm("start", str(WINDET))
    wait_vm_status(WINDET, "running", timeout=90)
    if not wait_agent(WINDET, timeout=120):
        raise LabError("WINDET-01 guest agent did not respond (install-agent.cmd via WINDET_TOOLS ISO once)")
    return snap_name


def restore_windet(interactive: bool = True) -> None:
    baseline = resolve_baseline()
    if interactive and not ask_yes_no(f"Restore WINDET-01 to {baseline} and detach the lab link?", default=True):
        log("Restore cancelled; WINDET-01 left as-is.")
        return
    if vm_status(WINDET) == "running":
        log(f"Shutting down WINDET-01 and restoring {baseline}...")
        shell(["qm", "shutdown", str(WINDET), "--timeout", "60"], check=False, timeout=90)
        deadline = time.time() + 70
        while time.time() < deadline and vm_status(WINDET) != "stopped":
            time.sleep(2)
    if vm_status(WINDET) != "stopped":
        raise LabError("WINDET-01 did not stop; refusing to roll back")
    shell(["qm", "rollback", str(WINDET), baseline], timeout=180)
    # Delete temporary pre-* snapshots where possible; keep baselines.
    for snap in list_snapshots(WINDET):
        if snap.startswith("pre-"):
            shell(["qm", "delsnapshot", str(WINDET), snap, "--force"], check=False)
    set_windet_link(False)
    log(f"WINDET-01 stopped at {baseline} with link_down=1.")
    log(mirror("down"))


def promote_baseline(interactive: bool = True) -> None:
    if vm_status(WINDET) != "running" or not agent_ready(WINDET):
        raise LabError("WINDET-01 must be running with guest agent for promotion")
    if interactive and not ask_yes_no(
        "Promote the current WINDET-01 state as 'automation-baseline' (includes installed guest agent)? "
        "Only accept after smoke verification; temporary test files may remain.", default=False):
        log("Baseline promotion cancelled.")
        return
    shell(["qm", "shutdown", str(WINDET), "--timeout", "60"], check=False, timeout=90)
    deadline = time.time() + 70
    while time.time() < deadline and vm_status(WINDET) != "stopped":
        time.sleep(2)
    if vm_status(WINDET) != "stopped":
        raise LabError("WINDET-01 did not shut down cleanly for baseline promotion")
    # Detach the tools ISO and restore link_down before snapshotting.
    config = qm("config", str(WINDET), check=False)
    if re.search(r"^ide2:", config, re.M):
        qm("set", str(WINDET), "--delete", "ide2")
    set_windet_link(False)
    snaps = list_snapshots(WINDET)
    if AUTOMATION_BASELINE in snaps:
        qm("delsnapshot", str(WINDET), AUTOMATION_BASELINE, "--force", check=False)
    qm("snapshot", str(WINDET), AUTOMATION_BASELINE, "--description",
       "Automated lab baseline: clean-baseline + virtio-serial/QEMU guest agent; isolated link down", timeout=180)
    log(f"Created {AUTOMATION_BASELINE}. Future runs use this baseline.")


def load_tool_script(name: str) -> str:
    path = TOOLS_DIR / name
    if not path.exists():
        raise LabError(f"missing tool script {path}; deploy the windet-lab tools directory")
    return path.read_text(encoding="utf-8")


def cmd_smoke(args: argparse.Namespace) -> int:
    ensure_lab_running()
    state = prepare_windet("smoke")
    log(f"Prepared WINDET-01 ({state}); mirroring lab traffic...")
    log(mirror("up"))
    if not agent_ready(WINDET):
        raise LabError("WINDET-01 guest agent is not responding")
    upload_text(WINDET, r"C:\windet\smoke.ps1", load_tool_script("smoke.ps1"))
    code, out, err = guest_exec(
        WINDET,
        ["powershell.exe", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass",
         "-File", r"C:\windet\smoke.ps1", "-NonInteractive"],
        timeout=180,
    )
    result = read_text(WINDET, r"C:\windet\smoke-result.txt")
    log(out.strip())
    if err.strip():
        log(err.strip())
    log("Sensor: " + sensor_pcap_summary())
    summary = result.strip()
    technical_pass = "overall=PASS" in summary
    log(f"Smoke technical result: {'PASS' if technical_pass else 'FAIL'}")
    accepted, verifier, notes = human_verify("smoke", summary)
    record_dir = write_run_record("smoke", accepted, verifier, notes, {
        "technicalPass": technical_pass,
        "smokeResult": summary.splitlines(),
        "sensorPcap": sensor_pcap_summary().splitlines(),
        "liveResultPush": False,
        "note": "No OpenGRC evidence submitted; human reviews and submits separately if needed.",
    })
    if not DRY_RUN:
        (record_dir / "smoke-result.txt").write_text(result, encoding="utf-8")
    if accepted:
        if AUTOMATION_BASELINE not in list_snapshots(WINDET):
            if ask_yes_no(
                "Promote this verified agent-installed state as the new 'automation-baseline' so future runs stay automated?",
                default=True):
                promote_baseline(interactive=False)
                return 0 if technical_pass else 2
        if ask_yes_no("Restore WINDET-01 to the lab baseline now?", default=True):
            restore_windet(interactive=False)
    else:
        log("Result not accepted. WINDET-01 left running for inspection; use 'windet-lab restore' when done.")
    return 0 if (technical_pass and accepted) else 2


def configure_windet_network() -> None:
    ps = r"""
$adapter = @(Get-NetAdapter -Physical -ErrorAction Stop | Where-Object { $_.Status -eq 'Up' }) | Select-Object -First 1
if (-not $adapter) { throw 'No up physical network adapter found' }
& netsh.exe interface ipv4 set address name="$($adapter.Name)" static 10.255.255.10 255.255.255.0 | Out-Null
if ($LASTEXITCODE -ne 0) { throw "netsh failed ($LASTEXITCODE)" }
Set-DnsClientServerAddress -InterfaceIndex $adapter.ifIndex -ServerAddresses @('10.255.255.20')
Clear-DnsClientCache -ErrorAction SilentlyContinue
Start-Sleep -Seconds 2
"""
    code, out, err = guest_powershell(WINDET, ps)
    if code != 0:
        raise LabError(f"could not configure WINDET network: {err.strip() or out.strip()}")


def get_lab_smb_credentials() -> tuple[str, str]:
    code, out, err = guest_exec(LAB_SVC, ["/bin/sh", "-c", "cat /etc/windet-lab/smb-credentials.txt"])
    if code != 0:
        raise LabError(f"could not read LAB-SVC SMB credentials: {err.strip()}")
    user = "WINDETLAB\\labuser"
    password = ""
    for line in out.splitlines():
        if line.startswith("LAB_SMB_USER="):
            user = line.split("=", 1)[1].strip()
        elif line.startswith("LAB_SMB_PASSWORD="):
            password = line.split("=", 1)[1].strip()
    if not password:
        raise LabError("LAB-SVC SMB credentials file did not contain a password")
    return user, password


def cmd_run(args: argparse.Namespace) -> int:
    scenario = args.scenario
    if scenario not in SCENARIOS or scenario == "smoke":
        raise LabError(f"unknown scenario '{scenario}'; use 'windet-lab scenarios'")
    info = SCENARIOS[scenario]
    if resolve_baseline() != AUTOMATION_BASELINE:
        raise LabError(
            "WINDET-01 baseline has no QEMU guest agent yet. Install the agent once from WINDET_TOOLS, "
            "run the smoke test and promote it as automation-baseline before behaviour scenarios."
        )
    ensure_lab_running()
    if vm_status(WINDET) == "running":
        if not ask_yes_no("WINDET-01 is already running; restore the lab baseline before this scenario?", default=True):
            raise LabError("restore WINDET-01 before running a new scenario")
        restore_windet(interactive=False)
    if not agent_ready(WINDET) and vm_status(WINDET) == "stopped":
        # agent is checked after start below; early hint if baseline has no agent
        pass
    state = prepare_windet(scenario)
    log(f"Prepared WINDET-01 ({state}); mirroring lab traffic...")
    log(mirror("up"))
    approval = args.approval or ask_text("Approval / authorization reference", default="")
    if info["requires_approval"] and not approval:
        raise LabError("approval/authorization reference is required for behaviour scenarios")
    operator = args.operator or ask_text("Operator name", default="")
    if not operator:
        raise LabError("operator name is required")
    marker = (
        f"WINDOW: approved lab window\n"
        f"AUTHORIZATION: {approval}\n"
        f"OPERATOR: {operator}\n"
        f"SCOPE: WINDET-01 isolated detonation chamber only\n"
    )
    upload_text(WINDET, r"C:\windet\lab-authorized.txt", marker)
    configure_windet_network()
    upload_text(WINDET, r"C:\windet\Invoke-WindetLabTest.ps1", load_tool_script("Invoke-WindetLabTest.ps1"))
    if scenario == "T1021.002":
        smb_user, smb_password = get_lab_smb_credentials()
        safe_pw = smb_password.replace("'", "''")
        safe_user = smb_user.replace("'", "''")
        wrapper = (
            f"$sec = ConvertTo-SecureString '{safe_pw}' -AsPlainText -Force\n"
            f"$cred = New-Object System.Management.Automation.PSCredential('{safe_user}', $sec)\n"
            f"& 'C:\\windet\\Invoke-WindetLabTest.ps1' -Test 'T1021.002' -ConfirmIsolatedLab -Credential $cred\n"
        )
        upload_text(WINDET, r"C:\windet\run-scenario.ps1", wrapper)
        run_file = r"C:\windet\run-scenario.ps1"
    else:
        run_file = r"C:\windet\Invoke-WindetLabTest.ps1"
        # The runner takes -Test when invoked directly.
        upload_text(WINDET, r"C:\windet\run-scenario.ps1",
                    f"& 'C:\\windet\\Invoke-WindetLabTest.ps1' -Test '{scenario}' -ConfirmIsolatedLab\n")
        run_file = r"C:\windet\run-scenario.ps1"
    code, out, err = guest_exec(
        WINDET,
        ["powershell.exe", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", run_file],
        timeout=300,
    )
    log(out.strip())
    if err.strip():
        log(err.strip())
    # The runner writes C:\windet\results\<test>-<stamp>.json
    ps = "Get-ChildItem -LiteralPath 'C:\\windet\\results' -Filter '*.json' | Sort-Object LastWriteTime | Select-Object -Last 1 | ForEach-Object { $_.FullName + \"`n\" + [IO.File]::ReadAllText($_.FullName) }"
    rcode, rdata, rerr = guest_powershell(WINDET, ps)
    result_file = ""
    result_json: dict[str, Any] = {}
    if rcode == 0 and rdata.strip():
        lines = rdata.splitlines()
        result_file = lines[0].strip()
        try:
            result_json = json.loads("\n".join(lines[1:]).lstrip("\ufeff"))
        except Exception:
            result_json = {}
    summary_lines = [
        f"Scenario: {scenario} — {info['title']}",
        f"Operator: {operator}  Approval: {approval}",
        f"Runner exit: {code}",
        f"Local result: {result_file or 'not found'}",
        json.dumps(result_json, indent=2, sort_keys=True) if result_json else (out.strip() or rdata.strip()),
        "Sensor: " + sensor_pcap_summary(),
    ]
    accepted, verifier, notes = human_verify(scenario, "\n".join(summary_lines))
    record_dir = write_run_record(scenario, accepted, verifier, notes, {
        "scenario": scenario,
        "operator": operator,
        "approvalRef": approval,
        "runnerExit": code,
        "resultFile": result_file,
        "result": result_json,
        "sensorPcap": sensor_pcap_summary().splitlines(),
        "note": "No OpenGRC evidence submitted; human reviews and submits the metadata-only template separately.",
    })
    if not DRY_RUN:
        if result_file:
            try:
                (record_dir / "local-result.json").write_text(
                    json.dumps(result_json, indent=2, sort_keys=True), encoding="utf-8")
            except Exception:
                pass
        (record_dir / "transcript.txt").write_text(out + ("\n" + err if err else ""), encoding="utf-8")
    if accepted:
        if ask_yes_no("Restore WINDET-01 to the lab baseline now?", default=True):
            restore_windet(interactive=False)
    else:
        log("Result not accepted. WINDET-01 left running for inspection; use 'windet-lab restore' when done.")
    return 0 if accepted and code == 0 else 2


def cmd_status(args: argparse.Namespace) -> int:
    log(f"WINDET lab status — {now_iso()}")
    for vmid, name in ((WINDET, "WINDET-01"), (LAB_SVC, "LAB-SVC-01"), (LAB_SENSOR, "LAB-SENSOR-01")):
        status = vm_status(vmid)
        agent = "guest-agent=ok" if agent_ready(vmid) else "guest-agent=no"
        log(f"  {vmid} {name:13s} {status:8s} {agent}")
    log(f"  Baseline in use: {resolve_baseline()}")
    log("  Snapshots: " + (", ".join(list_snapshots(WINDET)) or "(none)"))
    log("  Mirror:\n" + "\n".join("    " + line for line in mirror("status").splitlines()))
    log("  Sensor pcap: " + sensor_pcap_summary().replace("\n", " | "))
    if RUNS_DIR.exists():
        runs = sorted(RUNS_DIR.iterdir(), key=lambda p: p.stat().st_mtime, reverse=True)[:3]
        if runs:
            log("  Recent run records:")
            for path in runs:
                record = path / "run.json"
                if record.exists():
                    data = json.loads(record.read_text(encoding="utf-8"))
                    log(f"    {data.get('runId')} scenario={data.get('scenario')} accepted={data.get('accepted')} verifier={data.get('verifier')}")
    return 0


def cmd_scenarios(args: argparse.Namespace) -> int:
    for key, info in SCENARIOS.items():
        log(f"{key:10s} {info['title']}")
        log(f"           {info['description']}")
    return 0


def cmd_restore(args: argparse.Namespace) -> int:
    restore_windet(interactive=not args.yes)
    return 0


def cmd_promote(args: argparse.Namespace) -> int:
    promote_baseline(interactive=True)
    return 0


def cmd_agent_media(args: argparse.Namespace) -> int:
    config = qm("config", str(WINDET), check=False)
    if not re.search(r"^ide2:\s*local:iso/windet-tools\.iso", config, re.M):
        qm("set", str(WINDET), "--ide2", "local:iso/windet-tools.iso,media=cdrom")
    log("WINDET_TOOLS media attached as ide2.")
    log("In the WINDET-01 console: This PC -> WINDET_TOOLS -> double-click install-agent.cmd (UAC prompt).")
    log("That one-time technical action installs virtio-serial + QEMU guest agent for host automation.")
    log("Then verify on pve3 with: qm agent 1094 ping")
    return 0


def menu() -> int:
    while True:
        log("")
        log("WINDET lab automation (human verification required)")
        log("  1) Status")
        log("  2) Attach WINDET_TOOLS / one-time guest agent instructions")
        log("  3) Run network smoke test")
        log("  4) Run behaviour scenario")
        log("  5) Promote current verified state as automation-baseline")
        log("  6) Restore WINDET-01 to baseline / detach lab link")
        log("  0) Exit")
        try:
            choice = input("Select: ").strip()
        except EOFError:
            return 0
        try:
            if choice == "1":
                cmd_status(argparse.Namespace())
            elif choice == "2":
                cmd_agent_media(argparse.Namespace())
            elif choice == "3":
                cmd_smoke(argparse.Namespace())
            elif choice == "4":
                scenario = ask_text("Scenario (" + ", ".join(k for k in SCENARIOS if k != "smoke") + ")", default="")
                if scenario:
                    cmd_run(argparse.Namespace(scenario=scenario, approval="", operator=""))
            elif choice == "5":
                cmd_promote(argparse.Namespace())
            elif choice == "6":
                cmd_restore(argparse.Namespace(yes=False))
            elif choice in ("0", "q", "quit"):
                return 0
            else:
                log("Unknown choice.")
        except LabError as exc:
            log(f"ERROR: {exc}")


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--dry-run", action="store_true", help="print host commands without changing VMs")
    sub = parser.add_subparsers(dest="command")
    sub.add_parser("status", help="show VM, agent, mirror and baseline state")
    sub.add_parser("scenarios", help="list supported scenarios")
    sub.add_parser("menu", help="interactive menu for non-technical operators")
    sub.add_parser("smoke", help="run the non-destructive network smoke test with human verification")
    p_run = sub.add_parser("run", help="run a behaviour scenario with approval and human verification")
    p_run.add_argument("scenario")
    p_run.add_argument("--approval", default="", help="approval / authorization reference")
    p_run.add_argument("--operator", default="", help="operator name")
    p_restore = sub.add_parser("restore", help="rollback WINDET-01 to the lab baseline and detach link")
    p_restore.add_argument("--yes", action="store_true")
    sub.add_parser("promote-baseline", help="promote current verified WINDET state as automation-baseline")
    sub.add_parser("attach-tools", help="attach WINDET_TOOLS media / print one-time agent instructions")
    return parser


def main(argv: list[str]) -> int:
    global DRY_RUN
    parser = build_parser()
    args = parser.parse_args(argv)
    DRY_RUN = bool(args.dry_run)
    if args.command == "menu" or args.command is None:
        return menu()
    require_pve3()
    if args.command == "status":
        return cmd_status(args)
    if args.command == "scenarios":
        return cmd_scenarios(args)
    if args.command == "smoke":
        return cmd_smoke(args)
    if args.command == "run":
        return cmd_run(args)
    if args.command == "restore":
        return cmd_restore(args)
    if args.command == "promote-baseline":
        return cmd_promote(args)
    if args.command == "attach-tools":
        return cmd_agent_media(args)
    parser.print_help()
    return 2


if __name__ == "__main__":
    try:
        raise SystemExit(main(sys.argv[1:]))
    except LabError as exc:
        print(f"error: {exc}", file=sys.stderr)
        raise SystemExit(1)
    except KeyboardInterrupt:
        print("\ncancelled", file=sys.stderr)
        raise SystemExit(130)
