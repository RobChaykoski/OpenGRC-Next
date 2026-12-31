#!/usr/bin/env python3
"""Collect metadata-only ransomware posture from Wazuh and push it to OpenGRC.

Runs on the Wazuh manager host as root (root-only config). It reads:

  * Wazuh API agent status via the read-only API user (no admin required);
  * canary file state by comparing hashes against a local manifest;
  * whether the manager FIM config watches the canary directory in realtime;
  * the latest FIM alert timestamp for the canary directory from alerts.json.

It never sends file paths, file contents, raw alerts, command lines, usernames
or credentials to OpenGRC. Only counts, booleans and timestamps cross the
boundary. The OpenGRC external evidence API validates the SHA-256 and stores a
new snapshot for the stable unit `ransomware-posture:wazuh`.
"""

from __future__ import annotations

import argparse
import base64
import hashlib
import json
import os
import re
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

DEFAULT_CONFIG = "/etc/swocts/ransomware-posture.json"
TAIL_BYTES = 4 * 1024 * 1024
TIMESTAMP_PATTERN = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}")


class CollectorError(RuntimeError):
    pass


def utc_now() -> datetime:
    return datetime.now(timezone.utc).replace(microsecond=0)


def iso(value: datetime) -> str:
    return value.astimezone(timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z")


def load_config(path: Path) -> dict[str, Any]:
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise CollectorError(f"Cannot read config {path}: {exc}") from exc
    if not isinstance(data, dict):
        raise CollectorError("Config must be a JSON object")
    for key in ("wazuh_api", "wazuh_username", "wazuh_password", "opengrc_url", "opengrc_token"):
        if not isinstance(data.get(key), str) or not data[key].strip():
            raise CollectorError(f"Config is missing {key}")
    return data


def request_json(
    url: str,
    *,
    method: str = "GET",
    headers: dict[str, str] | None = None,
    body: Any | None = None,
    timeout: int = 20,
    raw_text: bool = False,
    insecure_tls: bool = False,
    ca_file: str | None = None,
) -> tuple[int, Any]:
    data = None
    all_headers = {"Accept": "application/json"}
    if headers:
        all_headers.update(headers)
    if body is not None:
        data = json.dumps(body, ensure_ascii=False).encode("utf-8")
        all_headers["Content-Type"] = "application/json"
    request = urllib.request.Request(url, data=data, method=method, headers=all_headers)
    if insecure_tls:
        context = ssl._create_unverified_context()
    elif ca_file:
        context = ssl.create_default_context(cafile=ca_file)
    else:
        context = None
    try:
        with urllib.request.urlopen(request, timeout=timeout, context=context) as response:
            text = response.read().decode("utf-8", errors="replace")
            if raw_text:
                return response.status, text.strip()
            return response.status, json.loads(text) if text.strip() else {}
    except urllib.error.HTTPError as exc:
        detail = exc.read().decode("utf-8", errors="replace")[:300]
        raise CollectorError(f"{method} {URL_SAFE(url)} -> HTTP {exc.code}: {detail}") from exc
    except urllib.error.URLError as exc:
        raise CollectorError(f"{method} {URL_SAFE(url)} failed: {exc}") from exc


def URL_SAFE(url: str) -> str:
    parsed = urllib.parse.urlparse(url)
    return f"{parsed.scheme}://{parsed.netloc}{parsed.path}"


def wazuh_tls(config: dict[str, Any], *, insecure_tls: bool) -> dict[str, Any]:
    if insecure_tls:
        return {"insecure_tls": True}
    ca_file = config.get("wazuh_ca_file")
    return {"ca_file": str(ca_file)} if isinstance(ca_file, str) and ca_file else {}


def wazuh_session(config: dict[str, Any], *, insecure_tls: bool) -> str:
    api = config["wazuh_api"].rstrip("/")
    auth = base64.b64encode(
        f"{config['wazuh_username']}:{config['wazuh_password']}".encode("utf-8")
    ).decode("ascii")
    _, token = request_json(
        f"{api}/security/user/authenticate?raw=true",
        method="POST",
        headers={"Authorization": f"Basic {auth}"},
        raw_text=True,
        insecure_tls=insecure_tls,
        **wazuh_tls(config, insecure_tls=insecure_tls),
    )
    if not isinstance(token, str) or not token:
        raise CollectorError("Wazuh authentication returned no token")
    return token


def wazuh_agents(config: dict[str, Any], *, insecure_tls: bool) -> list[dict[str, Any]]:
    api = config["wazuh_api"].rstrip("/")
    token = wazuh_session(config, insecure_tls=insecure_tls)
    _, payload = request_json(
        f"{api}/agents?limit=200&select=id,name,status,lastKeepAlive,os.platform",
        headers={"Authorization": f"Bearer {token}"},
        insecure_tls=insecure_tls,
        **wazuh_tls(config, insecure_tls=insecure_tls),
    )
    if not isinstance(payload, dict):
        raise CollectorError("Wazuh agents response was not an object")
    items = payload.get("data", {}).get("affected_items", [])
    if not isinstance(items, list):
        raise CollectorError("Wazuh agents response had no affected_items")
    return [item for item in items if isinstance(item, dict) and str(item.get("id")) != "000"]


def canary_state(config: dict[str, Any]) -> dict[str, Any]:
    canary_dir = Path(config.get("canary_dir", "/etc/swocts-canary"))
    manifest_path = Path(config.get("canary_manifest", "/etc/swocts-canary-manifest.json"))
    try:
        manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise CollectorError(f"Cannot read canary manifest: {exc}") from exc

    files = manifest.get("files") if isinstance(manifest, dict) else None
    if not isinstance(files, list):
        raise CollectorError("Canary manifest must contain a files list")

    configured = intact = missing = modified = 0
    for entry in files:
        if not isinstance(entry, dict) or not isinstance(entry.get("name"), str):
            continue
        name = entry["name"]
        expected = entry.get("sha256")
        if "/" in name or "\\" in name or name in ("", ".", ".."):
            raise CollectorError("Canary manifest contains an unsafe filename")
        configured += 1
        path = canary_dir / name
        if not path.is_file():
            missing += 1
            continue
        if not isinstance(expected, str) or len(expected) != 64:
            raise CollectorError(f"Canary manifest has no valid sha256 for {name}")
        actual = hashlib.sha256(path.read_bytes()).hexdigest()
        if actual == expected:
            intact += 1
        else:
            modified += 1

    return {
        "filesConfigured": configured,
        "filesIntact": intact,
        "filesMissing": missing,
        "filesModified": modified,
    }


def fim_realtime_enabled(config: dict[str, Any]) -> bool:
    conf_path = Path(config.get("manager_ossec_conf", "/var/ossec/etc/ossec.conf"))
    canary_dir = str(config.get("canary_dir", "/etc/swocts-canary")).rstrip("/")
    try:
        text = conf_path.read_text(encoding="utf-8", errors="replace")
    except OSError:
        return False

    for match in re.finditer(r"<directories\b([^>]*)>(.*?)</directories>", text, re.DOTALL):
        attrs = match.group(1)
        dirs = [item.strip().rstrip("/") for item in match.group(2).split(",")]
        if canary_dir in dirs and 'realtime="yes"' in attrs:
            return True
    return False


def last_canary_trigger(config: dict[str, Any]) -> str | None:
    alerts = Path(config.get("alerts_file", "/var/ossec/logs/alerts/alerts.json"))
    canary_dir = str(config.get("canary_dir", "/etc/swocts-canary")).rstrip("/") + "/"
    if not alerts.is_file():
        return None
    try:
        with alerts.open("rb") as handle:
            handle.seek(0, os.SEEK_END)
            size = handle.tell()
            handle.seek(max(0, size - TAIL_BYTES))
            chunk = handle.read().decode("utf-8", errors="replace")
    except OSError:
        return None

    # The first line may be partial after seeking into the middle.
    lines = chunk.splitlines()
    if size > TAIL_BYTES and lines:
        lines = lines[1:]

    latest: str | None = None
    for line in lines:
        if "syscheck" not in line or canary_dir not in line:
            continue
        try:
            alert = json.loads(line)
        except json.JSONDecodeError:
            continue
        path = str((alert.get("syscheck") or {}).get("path") or "")
        if not path.startswith(canary_dir):
            continue
        timestamp = str(alert.get("timestamp") or "")
        if TIMESTAMP_PATTERN.match(timestamp) and (latest is None or timestamp > latest):
            latest = timestamp
    return latest


def canonical(value: Any) -> str:
    return json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":"))


def build_payload(config: dict[str, Any], *, insecure_tls: bool = False) -> tuple[dict[str, Any], datetime]:
    agents = wazuh_agents(config, insecure_tls=insecure_tls)
    total = len(agents)
    active = sum(1 for agent in agents if agent.get("status") == "active")
    disconnected = total - active
    coverage = round((active / total * 100), 1) if total else 0.0

    opnsense_name = str(config.get("opnsense_agent_name", "Home-OPNFW.swocts.com"))
    opnsense_agent = next((agent for agent in agents if agent.get("name") == opnsense_name), None)

    canary = canary_state(config)
    captured = utc_now()
    last_trigger = last_canary_trigger(config)
    payload = {
        "schema": "opengrc.ransomware-posture/v1",
        "platform": "wazuh",
        "canary": {
            **canary,
            "fimRealtime": fim_realtime_enabled(config),
            "lastTriggeredAt": last_trigger,
        },
        "sensors": {
            "agentsTotal": total,
            "agentsActive": active,
            "agentsDisconnected": disconnected,
            "activeCoveragePercent": coverage,
        },
        "opnsense": {
            "agentActive": bool(opnsense_agent and opnsense_agent.get("status") == "active"),
            "lastSeenAt": (opnsense_agent or {}).get("lastKeepAlive"),
        },
        "backup": {
            "tamperProtected": None,
            "lastVerifiedAt": None,
        },
        "capturedAt": iso(captured),
    }
    return payload, captured


def push_evidence(config: dict[str, Any], payload: dict[str, Any], captured: datetime) -> tuple[int, dict[str, Any]]:
    digest = hashlib.sha256(canonical(payload).encode("utf-8")).hexdigest()
    url = config["opengrc_url"].rstrip("/") + "/api/v1/evidence"
    status, response = request_json(
        url,
        method="POST",
        headers={"Authorization": f"Bearer {config['opengrc_token']}"},
        body={
            "id": "ransomware-posture:wazuh",
            "sha256": digest,
            "evidenceType": "ransomware-posture",
            "capturedAt": iso(captured),
            "controlIdentifier": "SI-4",
            "evidence": payload,
        },
        timeout=30,
        insecure_tls=bool(config.get("opengrc_insecure_tls", False)),
    )
    if status not in (200, 201):
        raise CollectorError(f"OpenGRC rejected evidence with HTTP {status}")
    if not isinstance(response, dict):
        response = {}
    return status, response


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--config", default=DEFAULT_CONFIG)
    parser.add_argument("--dry-run", action="store_true", help="Collect and print summary; do not POST")
    args = parser.parse_args(argv)

    try:
        config = load_config(Path(args.config))
        payload, captured = build_payload(config, insecure_tls=bool(config.get("wazuh_insecure_tls", False)))
        if args.dry_run:
            summary = {
                "dryRun": True,
                "capturedAt": payload["capturedAt"],
                "canary": payload["canary"],
                "sensors": payload["sensors"],
                "opnsense": payload["opnsense"],
            }
            print(json.dumps(summary, indent=2))
            return 0

        status, response = push_evidence(config, payload, captured)
        summary = {
            "capturedAt": payload["capturedAt"],
            "canary": payload["canary"],
            "sensors": payload["sensors"],
            "opnsense": payload["opnsense"],
            "httpStatus": status,
            "evidenceId": response.get("evidenceId"),
        }
        print(json.dumps(summary, indent=2))
        return 0
    except CollectorError as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
