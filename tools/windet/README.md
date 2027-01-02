# WINDET lab automation (`windet-lab`)

Host-side operator orchestrator for the isolated WINDET detonation chamber on
`pve3`. It automates snapshots, the isolated link, packet mirroring, guest
commands, result collection and rollback, while keeping a **human verification
gate** before any result is recorded as accepted. It never submits evidence to
OpenGRC automatically.

Deployed at `/usr/local/sbin/windet-lab` on `pve3`; tools are staged in
`/var/lib/windet-lab/tools/` and run records in `/var/lib/windet-lab/runs/`.
VM/number facts: `WINDET-01` 1094, `LAB-SVC-01` 1095, `LAB-SENSOR-01` 1096.

## Operator commands

```bash
sudo windet-lab menu       # simple numbered menu for non-technical operators
sudo windet-lab status     # VM state, guest-agent, baseline, mirror, sensor pcap
sudo windet-lab scenarios  # supported tests
sudo windet-lab smoke      # non-destructive network smoke test
sudo windet-lab run T1490 --approval <BRC/change ref> --operator <name>
sudo windet-lab restore    # rollback to baseline, link_down, mirror cleanup
sudo windet-lab promote-baseline
sudo windet-lab attach-tools
```

Every technical run prints the result and asks the operator to **verify and
accept** before writing a run record; it also asks whether to restore the VM
to the lab baseline. Declining leaves the VM running for inspection. Run
records live in `/var/lib/windet-lab/runs/<timestamp>-<scenario>/run.json`
plus the local result and transcript. Raw data stays in the lab; no automatic
OpenGRC submission.

## One-time guest agent install (the only current manual step)

`WINDET-01` baseline does not run a QEMU guest agent, so host automation
cannot execute PowerShell inside Windows until the agent is installed once.
The combined `WINDET_TOOLS` ISO is attached as `ide2`:

1. In the WINDET-01 Proxmox console, open **This PC → WINDET_TOOLS**.
2. Double-click **`install-agent.cmd`** (accept UAC). It installs the
   virtio-serial driver + QEMU guest agent and writes
   `C:\windet\agent-install.txt`.
3. On `pve3`, verify `qm agent 1094 ping`; if it is not answering, reboot the
   guest once (`qm reboot 1094`).
4. Run `sudo windet-lab smoke`. After human verification it offers to promote
   the agent-installed state as `automation-baseline`; future runs use it.

The Windows tools media is built from `tools/windet` sources (actually
`docs/operations/windows-detonation/lab/smoke` and `.../agent` plus the
virtio-win `w11/amd64` vioserial driver and `qemu-ga-x86_64.msi`).

## Automation boundaries / future

- Automated now: snapshot creation, isolated link, mirror setup, guest
  network config, smoke/scenario runner upload, result capture, pcap summary,
  human verification prompt, run record, restore/rollback, baseline
  promotion.
- Human in the loop: approval/authorization reference for behaviour tests,
  acceptance of every result, baseline promotion, OpenGRC evidence
  submission, and any change to the clean baseline or production systems.
- Future (as the programme matures): expose the same operations through a
  simple web/OpenGRC-facing page for non-technical users, integrate the
  metadata-only validation template handoff, and add additional scenarios to
  `SCENARIOS` in `windet_lab.py`.
