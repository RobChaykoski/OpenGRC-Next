# Network posture client (OPNsense)

Reads an OPNsense `config.xml` and writes one `opengrc.network-posture/v1`
document. OpenGRC ingests the document and evaluates the versioned rule pack
against the facts.

The collector is deliberately local and read-only. It does not call the device
API, does not need credentials, and never transmits the configuration file.

## Run

On the firewall:

```bash
python3 opengrc_network_posture.py --config /conf/config.xml \
    --supported-series 24.7,25.1 --latest-version 24.7.11 \
    --out network-posture.json
```

On a management host with a downloaded backup:

```bash
python3 opengrc_network_posture.py --config ./config-edge-fw-01.xml \
    --supported-series 24.7,25.1 --latest-version 24.7.11 \
    --out network-posture.json
php artisan opengrc:network:ingest network-posture.json --dry-run
php artisan opengrc:network:ingest network-posture.json
```

`--supported-series` is the list of OPNsense series your programme still
supports. `--latest-version` is the approved version for that series. Without
them, the firmware support and currency facts are omitted and the checks are
`Unknown`, not a pass. Separator is a comma.

Both flags are optional when OpenGRC holds the reviewed catalogue in
`config/network_firmware.php`: the ingest fills the missing facts from it. A
collector-supplied fact wins over the catalogue.

Python 3.9+ standard library only. No packages.

## Field mapping

| Fact | Source in `config.xml` | Check |
|---|---|---|
| `management.telnetEnabled` | platform fact: OPNsense has no telnet server | NET-MGMT-001 |
| `management.webGuiHttps` | `system/webgui/protocol` | NET-MGMT-002 |
| `management.sshEnabled` | `system/ssh/enabled` | NET-MGMT-003 |
| `management.sshVersion` | 2 when SSH is configured (OpenSSH) | NET-MGMT-003 |
| `aaa.localUsers` | `system/user` count | information |
| `aaa.rootPasswordSet` | `system/user[name=root]/password` is not empty or locked | NET-AUTH-001 |
| `aaa.mfaEnabled` | every password-holding user that exposes a TOTP field has a seed | NET-AUTH-004 |
| `hardening.idleTimeoutMinutes` | `system/webgui/session_timeout` | NET-AUTH-003 |
| `logging.remoteSyslog` | `syslog/enable` and a `syslog/remoteserver` | NET-LOG-001 |
| `logging.ntpEnabled` | `ntpd/enable` | NET-LOG-002 |
| `logging.ntpServerCount` | `ntpd/server` count | NET-TIME-001 |
| `policy.anyAnyPassRules` | enabled `filter/rule` of type `pass` with source any and destination any | NET-POL-001 |
| `policy.ruleCount` | `filter/rule` count | NET-POL-002 |
| `firmware.version` | `OPNsense/firmware/version` | information |
| `firmware.series` | `OPNsense/firmware/series`, or the first two version parts | catalogue lookup |
| `firmware.current` | `version` matches `--latest-version` | NET-FW-002 |
| `firmware.endOfSupport` | firmware series not in `--supported-series` | NET-FW-001 |

## Unknown is not zero

A field that is absent is omitted, not written as `false`. The rule that needs
it becomes `Unknown`. The `collection` map records why:

```json
"collection": {
  "configXml": {"status": "ok"},
  "totp": {"status": "unavailable", "reason": "no TOTP seed field in config.xml"},
  "firmwareEol": {"status": "unavailable", "reason": "pass --supported-series to evaluate firmware support"}
}
```

An OPNsense version that stores a setting elsewhere therefore produces `Unknown`
and a visible coverage gap. It cannot produce a false `Effective`.

## What is never emitted

- Password hashes, API keys, SNMP communities, pre-shared keys, private keys or
  certificate material.
- Raw firewall rules, interface configuration or user names.
- The configuration file itself.

Only derived booleans, counts, the hostname, the firmware version and a SHA-256
of the file are written. The test suite asserts that fixture secrets do not
appear in the output.

## Limits

- This reads a backup, not live state. A setting changed on the device but not
  yet saved or backed up is not seen. Run it after a change, not on a schedule
  you cannot reconcile.
- OPNsense's default `config.xml` schema changes between major versions. The
  mapping is verified against the fixture in `tests/fixtures/config.xml`; check
  the `collection` map on a new version before trusting a green result.
- The management address is not inferred. The ingest resolves the asset by name
  and records the address only when a later collector supplies one.
- MFA is evaluated only for users whose config exposes a TOTP field. An external
  identity provider is not visible here; that is `Unknown`, not `Failed`.
- Firmware support is a local policy decision. There is no online end-of-life
  feed.

## Development

```bash
python3 -m unittest discover -s tests -p "test_*.py" -v
```
