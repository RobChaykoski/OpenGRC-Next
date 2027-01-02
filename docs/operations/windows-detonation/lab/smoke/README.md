# WINDET smoke test media

`WINDET_TOOLS` ISO on `WINDET-01` `ide2` contains this smoke media plus the
one-time guest-agent installer (`../agent/`). For host-automated runs use
`windet-lab smoke` on `pve3` instead of double-clicking `run-smoke.cmd`.

`smoke.ps1` + `run-smoke.cmd` are a safe, non-destructive network smoke test
for `WINDET-01` (no detonation, no SMB credential, no files outside
`C:\windet\smoke-result.txt`). It configures `10.255.255.10/24` with DNS
`10.255.255.20`, checks no default route, tests TCP 80/443/445, the HTTP sink
and the wildcard DNS answer, then writes `C:\windet\smoke-result.txt`.

On `pve3` build the ISO and attach it to the running `WINDET-01`:

```bash
genisoimage -o /var/lib/vz/template/iso/windet-smoke.iso -V WINDET_SMOKE -J -R .
qm set 1094 --ide2 local:iso/windet-smoke.iso,media=cdrom
```

In the Windows console open **This PC → WINDET_SMOKE** and double-click
`run-smoke.cmd` (accept the UAC prompt). When it finishes, tell the operator
to verify and roll back on `pve3`:

```bash
qm guest exec 1096 -- ls -la /var/log/windet-lab/pcap
qm shutdown 1094
qm rollback 1094 clean-baseline
qm delsnapshot 1094 pre-smoke --force
qm set 1094 --net0 e1000=BC:24:11:DE:70:01,bridge=vmbr1,firewall=1,link_down=1
```
