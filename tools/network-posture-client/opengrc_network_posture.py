#!/usr/bin/env python3
"""Produce one opengrc.network-posture/v1 document from an OPNsense config.

The collector reads a local ``config.xml`` (the file OPNsense writes at
``/conf/config.xml``), derives only the facts the checks need, and writes one
JSON document. It never transmits the file, a password hash, a key or a
pre-shared secret.

Run it on the firewall, or copy a backup to a management host and run it there:

    python3 opengrc_network_posture.py --config /conf/config.xml \
        --supported-series 24.7,25.1 --out network-posture.json

A fact that cannot be read from this OPNsense version is omitted. The rule that
needs it becomes Unknown, never a pass.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Any
import xml.etree.ElementTree as ET

SCHEMA = "opengrc.network-posture/v1"
COLLECTOR_NAME = "opengrc-network-posture"
COLLECTOR_VERSION = "0.1.0"


def iso_utc(moment: datetime) -> str:
    return moment.astimezone(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def now_utc() -> datetime:
    return datetime.now(timezone.utc)


def text(node: ET.Element | None, path: str) -> str | None:
    """Return a stripped element value, or None when it is absent or empty."""
    if node is None:
        return None

    found = node.find(path)

    if found is None or found.text is None:
        return None

    value = found.text.strip()

    return value if value != "" else None


def first_text(node: ET.Element, paths: tuple[str, ...]) -> str | None:
    for path in paths:
        value = text(node, path)

        if value is not None:
            return value

    return None


def flag(value: str | None) -> bool:
    return str(value or "").strip().lower() in {"1", "yes", "true", "on", "enabled"}


def count_any_any_pass_rules(root: ET.Element) -> tuple[int, int]:
    """Count enabled pass rules with source any and destination any."""
    any_any = 0
    rules = root.findall("filter/rule")

    for rule in rules:
        if flag(text(rule, "disabled")):
            continue

        rule_type = (text(rule, "type") or "pass").lower()

        if rule_type != "pass":
            continue

        source_any = flag(text(rule, "source/any")) or (text(rule, "source/network") or "").lower() == "any"
        destination_any = flag(text(rule, "destination/any")) or (text(rule, "destination/network") or "").lower() == "any"

        if source_any and destination_any:
            any_any += 1

    return any_any, len(rules)


def has_remote_syslog_destination(root: ET.Element) -> bool:
    """Return True when an enabled OPNsense 25+ Syslog destination has a hostname."""
    for dest in root.findall("OPNsense/Syslog/destinations/destination"):
        enabled = text(dest, "enabled")
        hostname = (text(dest, "hostname") or "").strip()

        if enabled is not None and flag(enabled) and hostname:
            return True

    return False


def users(root: ET.Element) -> list[dict[str, Any]]:
    parsed: list[dict[str, Any]] = []

    for node in root.findall("system/user"):
        name = text(node, "name")

        if name is None:
            continue

        password = text(node, "password") or ""
        has_totp_field = node.find("totp_seed") is not None or node.find("otp_seed") is not None
        totp = text(node, "totp_seed") or text(node, "otp_seed")

        parsed.append(
            {
                "name": name,
                "passwordSet": password not in {"", "*", "!"},
                "totpField": has_totp_field,
                "totp": bool(totp),
            }
        )

    return parsed


def firmware(root: ET.Element) -> tuple[str | None, str | None]:
    version = first_text(
        root,
        (
            "OPNsense/firmware/version",
            "system/firmware/version",
            "firmware/version",
        ),
    )
    series = first_text(
        root,
        (
            "OPNsense/firmware/series",
            "system/firmware/series",
            "firmware/series",
        ),
    )

    if series is None and version is not None:
        parts = version.split(".")

        if len(parts) >= 2:
            series = ".".join(parts[:2])

    return version, series


def build_document(
    root: ET.Element,
    raw: bytes,
    source_path: Path,
    supported_series: list[str] | None = None,
    captured_at: datetime | None = None,
    latest_version: str | None = None,
) -> dict[str, Any]:
    """Build the v1 document. Pure function so tests can call it directly."""
    supported = {value.strip() for value in (supported_series or []) if value.strip()}

    hostname = text(root, "system/hostname") or "opnsense"
    version, series = firmware(root)
    user_rows = users(root)
    any_any, rule_count = count_any_any_pass_rules(root)
    has_filter = root.find("filter") is not None
    has_ntp = root.find("ntpd") is not None
    has_legacy_syslog = root.find("syslog") is not None
    has_modern_syslog = root.find("OPNsense/Syslog") is not None
    has_syslog = has_legacy_syslog or has_modern_syslog

    session_timeout = text(root, "system/webgui/session_timeout")
    root_user = next((row for row in user_rows if row["name"] == "root"), None)
    totp_supported = any(row["totpField"] for row in user_rows)
    totp_accounts = [row for row in user_rows if row["passwordSet"] and row["totpField"]]

    facts: dict[str, Any] = {
        "management": {
            # OPNsense does not run a telnet server; this is a platform fact,
            # not a read value.
            "telnetEnabled": False,
        },
        "aaa": {},
        "hardening": {},
        "logging": {},
        "policy": {},
        "firmware": {},
    }

    protocol = text(root, "system/webgui/protocol")

    if protocol is not None:
        facts["management"]["webGuiHttps"] = protocol.lower() == "https"

    ssh_enabled = text(root, "system/ssh/enabled")

    if ssh_enabled is not None:
        facts["management"]["sshEnabled"] = flag(ssh_enabled)
        # OpenSSH on current OPNsense speaks protocol 2 only.
        facts["management"]["sshVersion"] = 2

    if user_rows:
        facts["aaa"]["localUsers"] = len(user_rows)

    if root_user is not None:
        facts["aaa"]["rootPasswordSet"] = root_user["passwordSet"]

    if totp_supported and totp_accounts:
        facts["aaa"]["mfaEnabled"] = all(row["totp"] for row in totp_accounts)

    if session_timeout is not None and session_timeout.isdigit():
        facts["hardening"]["idleTimeoutMinutes"] = int(session_timeout)

    if has_modern_syslog:
        syslog_enabled = text(root, "OPNsense/Syslog/general/enabled")

        if syslog_enabled is not None:
            facts["logging"]["remoteSyslog"] = flag(syslog_enabled) and has_remote_syslog_destination(root)
    elif has_legacy_syslog:
        syslog_enabled = text(root, "syslog/enable")

        if syslog_enabled is not None:
            facts["logging"]["remoteSyslog"] = flag(syslog_enabled) and bool(
                [node.text.strip() for node in root.findall("syslog/remoteserver") if node.text and node.text.strip()]
            )

    if has_ntp:
        ntp_enabled = text(root, "ntpd/enable")

        if ntp_enabled is not None:
            facts["logging"]["ntpEnabled"] = flag(ntp_enabled)

        facts["logging"]["ntpServerCount"] = len(
            [node.text.strip() for node in root.findall("ntpd/server") if node.text and node.text.strip()]
        )

    if has_filter:
        facts["policy"]["anyAnyPassRules"] = any_any
        facts["policy"]["ruleCount"] = rule_count

    if version is not None:
        facts["firmware"]["version"] = version

        if series is not None:
            facts["firmware"]["series"] = series

        if latest_version:
            facts["firmware"]["latestVersion"] = latest_version
            facts["firmware"]["current"] = version == latest_version

        if supported and series is not None:
            facts["firmware"]["endOfSupport"] = series not in supported

    collection: dict[str, Any] = {
        "configXml": {"status": "ok"},
        "users": {"status": "ok", "items": len(user_rows)} if user_rows else {
            "status": "unavailable",
            "reason": "no user nodes in config.xml",
        },
        "firewall": {"status": "ok", "items": rule_count} if has_filter else {
            "status": "unavailable",
            "reason": "no filter node in config.xml",
        },
        "ntp": {"status": "ok", "items": facts["logging"].get("ntpServerCount", 0)} if has_ntp else {
            "status": "unavailable",
            "reason": "no ntpd node in config.xml",
        },
        "syslog": {"status": "ok"} if has_syslog else {
            "status": "unavailable",
            "reason": "no syslog node in config.xml",
        },
        "totp": {"status": "ok"} if totp_supported else {
            "status": "unavailable",
            "reason": "no TOTP seed field in config.xml",
        },
        "sessionTimeout": {"status": "ok"} if "idleTimeoutMinutes" in facts["hardening"] else {
            "status": "unavailable",
            "reason": "no session timeout in config.xml",
        },
        "firmwareEol": {"status": "ok"} if "endOfSupport" in facts["firmware"] else {
            "status": "unavailable",
            "reason": "pass --supported-series to evaluate firmware support",
        },
        "firmwareCurrent": {"status": "ok"} if "current" in facts["firmware"] else {
            "status": "unavailable",
            "reason": "pass --latest-version to compare the running firmware",
        },
    }

    captured = captured_at or now_utc()
    modified = datetime.fromtimestamp(source_path.stat().st_mtime, tz=timezone.utc)

    device = {
        "identity": {
            "hostname": hostname,
            "managementAddress": None,
            "vendor": "opnsense",
            "model": "OPNsense",
            "os": "OPNsense",
            "osVersion": version,
            "serial": None,
        },
        "reachable": True,
        "lastSeenAt": iso_utc(modified),
        "config": {
            "hash": "sha256:" + hashlib.sha256(raw).hexdigest(),
            "capturedAt": iso_utc(captured),
            "lastChangedAt": iso_utc(modified),
        },
        "collection": collection,
        "facts": facts,
    }

    return {
        "schema": SCHEMA,
        "capturedAt": iso_utc(captured),
        "collector": {
            "name": COLLECTOR_NAME,
            "version": COLLECTOR_VERSION,
            "profile": "opnsense-config-xml",
        },
        "devices": [device],
    }


def load_config(path: Path) -> tuple[ET.Element, bytes]:
    raw = path.read_bytes()

    # config.xml is plain XML. A DOCTYPE is never legitimate here and is the
    # usual vehicle for entity expansion; refuse it before parsing.
    if b"<!DOCTYPE" in raw.upper():
        raise ValueError("config.xml contains a DOCTYPE, which this collector does not accept.")

    return ET.fromstring(raw), raw


def parse_args(argv: list[str] | None = None) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description="Write an OpenGRC network posture document from an OPNsense config.xml.")
    parser.add_argument("--config", required=True, type=Path, help="Path to config.xml")
    parser.add_argument("--out", type=Path, default=Path("network-posture.json"), help="Output JSON path")
    parser.add_argument(
        "--supported-series",
        default="",
        help="Comma-separated OPNsense series still supported, e.g. 24.7,25.1",
    )
    parser.add_argument(
        "--latest-version",
        default="",
        help="Approved current OPNsense version, e.g. 24.7.11",
    )
    parser.add_argument("--quiet", action="store_true", help="Do not print the summary")

    return parser.parse_args(argv)


def main(argv: list[str] | None = None) -> int:
    args = parse_args(argv)

    if not args.config.is_file():
        print(f"No config.xml at {args.config}.", file=sys.stderr)

        return 2

    try:
        root, raw = load_config(args.config)
    except (OSError, ValueError, ET.ParseError) as error:
        print(f"Could not read {args.config}: {error}", file=sys.stderr)

        return 2

    series = [value for value in args.supported_series.split(",") if value.strip()]
    document = build_document(
        root,
        raw,
        args.config,
        series,
        latest_version=args.latest_version.strip() or None,
    )

    args.out.write_text(json.dumps(document, indent=2) + "\n", encoding="utf-8")

    if not args.quiet:
        device = document["devices"][0]
        unreadable = [name for name, entry in device["collection"].items() if entry["status"] != "ok"]
        print(f"{device['identity']['hostname']}: facts written to {args.out}")
        print(f"checks supported: {len(device['facts'])} groups; unknown collectors: {', '.join(unreadable) or 'none'}")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
