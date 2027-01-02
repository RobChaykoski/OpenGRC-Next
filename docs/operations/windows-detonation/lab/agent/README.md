# WINDET Windows tools media (one-time setup + smoke)

`install-agent.ps1` / `install-agent.cmd` install the virtio-serial driver
(virtio-win `w11/amd64`) and the QEMU guest agent MSI from the combined
`WINDET_TOOLS` ISO onto a `WINDET-*` Windows guest. It is the one-time
technical setup step that enables host-side `qm guest exec` automation for
smoke tests and controlled detonation runs.

`smoke.ps1` / `run-smoke.cmd` configure `10.255.255.10/24` with DNS
`10.255.255.20`, test the isolated lab service, and write
`C:\windet\smoke-result.txt`. It is non-destructive and can also be run by the
`windet-lab` orchestrator with `-NonInteractive`.

Build the combined ISO with the smoke scripts, the virtio-win guest-agent MSI
and `vioserial/w11/amd64` files; attach it to `WINDET-01` as `ide2` with volume
label `WINDET_TOOLS`. In the Windows console open **This PC → WINDET_TOOLS**:

- double-click `install-agent.cmd` once to enable host automation (UAC prompt);
- optionally double-click `run-smoke.cmd` for the manual smoke test.

After the agent install, reboot if needed and verify from `pve3` with
`qm agent 1094 ping`; the `windet-lab` orchestrator then handles smoke and
scenario runs end to end with human verification prompts.

The combined `WINDET_TOOLS` ISO is already attached as `ide2` on `WINDET-01`;
source files are here and in `../smoke/`. The ISO also carries the virtio-win
`w11/amd64` vioserial driver and `qemu-ga-x86_64.msi` under the same root.
