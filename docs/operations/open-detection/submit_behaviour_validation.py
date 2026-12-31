#!/usr/bin/env python3
"""Submit a metadata-only behaviour-detection-validation snapshot to OpenGRC.

Reads a single run record in the `opengrc.behaviour-detection-validation/v1`
shape (one tested behaviour/test run), rejects unknown fields so raw logs,
command lines, file paths or learner data cannot be added by accident, computes
the canonical-JSON SHA-256 and posts it to the hash-verified evidence API.

The run record's `test.id` is the stable external unit id. Re-submitting the
same id with a later capturedAt supersedes the earlier snapshot.

Config (JSON, root-owned mode 600) needs `opengrc_url` and `opengrc_token`
(an evidence.write token bound to the correct client, e.g. `wazuh`) and may set
`opengrc_insecure_tls` for a lab-only TLS exception. `--dry-run` does not read
the config or print the token.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import re
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

SCHEMA = "opengrc.behaviour-detection-validation/v1"
DEFAULT_CONFIG = "/etc/swocts/behaviour-validation.json"
MAX_ID_LENGTH = 191
MAX_RULE_ID_LENGTH = 64
SHA256_PATTERN = re.compile(r"^sha256:[0-9a-f]{64}$")
TIMESTAMP_PATTERN = re.compile(r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?Z$")
SIMPLE_TOKEN_PATTERN = re.compile(r"^[A-Za-z0-9_.:-]+$")

TOP_LEVEL_KEYS = {"schema", "test", "telemetry", "detection", "investigation", "response", "evidence"}
TEST_KEYS = {
    "id",
    "source",
    "behaviourId",
    "framework",
    "d3fend",
    "nist80061Phase",
    "labRef",
    "controlled",
    "synthetic",
    "executedAt",
}
TELEMETRY_KEYS = {"expectedSources", "observedSources", "context"}
CONTEXT_KEYS = {"identity", "asset", "process", "network"}
DETECTION_KEYS = {"result", "latencySeconds", "ruleIds"}
INVESTIGATION_KEYS = {"decision", "decisionCorrect", "contextComplete", "reopened"}
RESPONSE_KEYS = {
    "containmentAttempted",
    "containmentResult",
    "containmentVerified",
    "detectionToContainmentSeconds",
    "verificationSeconds",
    "recurrenceAfterRemediation",
}
EVIDENCE_KEYS = {"preserved", "artifactHashes"}
DETECTION_RESULTS = {"detected", "partial", "missed", "unknown"}
CONTAINMENT_RESULTS = {"effective", "partial", "ineffective", "not_attempted", "unknown"}


class SubmitError(RuntimeError):
    pass


def utc_now() -> datetime:
    return datetime.now(timezone.utc).replace(microsecond=0)


def iso(value: datetime) -> str:
    return value.astimezone(timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z")


def canonical_numbers(value: Any) -> Any:
    """Match PHP json_encode: whole-number floats serialize without .0."""
    if isinstance(value, float) and value.is_integer():
        return int(value)
    if isinstance(value, list):
        return [canonical_numbers(item) for item in value]
    if isinstance(value, dict):
        return {key: canonical_numbers(item) for key, item in value.items()}
    return value


def canonical(value: Any) -> str:
    return json.dumps(
        canonical_numbers(value),
        ensure_ascii=False,
        sort_keys=True,
        separators=(",", ":"),
    )


def reject_unknown(block: Any, allowed: set[str], label: str) -> dict[str, Any]:
    if not isinstance(block, dict):
        raise SubmitError(f"{label} must be an object")
    unknown = sorted(set(block) - allowed)
    if unknown:
        raise SubmitError(f"{label} contains disallowed fields: {', '.join(unknown)}")
    return block


def require_bool(value: Any, label: str, *, nullable: bool = False) -> None:
    if nullable and value is None:
        return
    if not isinstance(value, bool):
        raise SubmitError(f"{label} must be a boolean")


def require_string(value: Any, label: str, *, max_length: int = 191) -> str:
    if not isinstance(value, str) or not value.strip():
        raise SubmitError(f"{label} must be a non-empty string")
    if len(value) > max_length:
        raise SubmitError(f"{label} is too long")
    if "\n" in value or "\r" in value:
        raise SubmitError(f"{label} must be a single line")
    return value


def require_sources(value: Any, label: str) -> list[str]:
    if not isinstance(value, list):
        raise SubmitError(f"{label} must be a list")
    sources: list[str] = []
    for item in value:
        source = require_string(item, label, max_length=64)
        if not SIMPLE_TOKEN_PATTERN.match(source):
            raise SubmitError(f"{label} contains an invalid source label")
        sources.append(source)
    return sources


def validate_record(record: Any) -> dict[str, Any]:
    record = reject_unknown(record, TOP_LEVEL_KEYS, "record")
    if record.get("schema") != SCHEMA:
        raise SubmitError(f"record.schema must be {SCHEMA}")

    test = reject_unknown(record.get("test"), TEST_KEYS, "test")
    test_id = require_string(test.get("id"), "test.id")
    if len(test_id) > MAX_ID_LENGTH:
        raise SubmitError("test.id is too long")
    require_string(test.get("source"), "test.source", max_length=64)
    behaviour_id = require_string(test.get("behaviourId"), "test.behaviourId", max_length=32)
    if not re.match(r"^T\d{4}(?:\.\d{3})?$", behaviour_id):
        raise SubmitError("test.behaviourId must be a MITRE ATT&CK technique id (e.g. T1565.001)")
    if "framework" in test:
        require_string(test["framework"], "test.framework", max_length=64)
    if "d3fend" in test:
        if not isinstance(test["d3fend"], list) or not all(
            isinstance(item, str) and re.match(r"^D3-[A-Z0-9]+$", item) for item in test["d3fend"]
        ):
            raise SubmitError("test.d3fend must be a list of D3FEND capability ids")
    if "nist80061Phase" in test:
        require_string(test["nist80061Phase"], "test.nist80061Phase", max_length=64)
    if "labRef" in test:
        require_string(test["labRef"], "test.labRef", max_length=128)
    require_bool(test.get("controlled"), "test.controlled")
    require_bool(test.get("synthetic"), "test.synthetic")
    executed_at = require_string(test.get("executedAt"), "test.executedAt", max_length=40)
    if not TIMESTAMP_PATTERN.match(executed_at):
        raise SubmitError("test.executedAt must be an ISO-8601 UTC timestamp ending in Z")

    telemetry = reject_unknown(record.get("telemetry"), TELEMETRY_KEYS, "telemetry")
    require_sources(telemetry.get("expectedSources", []), "telemetry.expectedSources")
    require_sources(telemetry.get("observedSources", []), "telemetry.observedSources")
    if "context" in telemetry:
        context = reject_unknown(telemetry["context"], CONTEXT_KEYS, "telemetry.context")
        for dimension in CONTEXT_KEYS:
            if dimension in context:
                require_bool(context[dimension], f"telemetry.context.{dimension}")

    detection = reject_unknown(record.get("detection"), DETECTION_KEYS, "detection")
    if detection.get("result") not in DETECTION_RESULTS:
        raise SubmitError(f"detection.result must be one of {sorted(DETECTION_RESULTS)}")
    if "latencySeconds" in detection and detection["latencySeconds"] is not None:
        latency = detection["latencySeconds"]
        if isinstance(latency, bool) or not isinstance(latency, (int, float)) or latency < 0:
            raise SubmitError("detection.latencySeconds must be a non-negative number or null")
    if "ruleIds" in detection:
        if not isinstance(detection["ruleIds"], list):
            raise SubmitError("detection.ruleIds must be a list")
        for rule_id in detection["ruleIds"]:
            rule_id = require_string(rule_id, "detection.ruleIds", max_length=MAX_RULE_ID_LENGTH)
            if not SIMPLE_TOKEN_PATTERN.match(rule_id):
                raise SubmitError("detection.ruleIds contains an invalid identifier")

    if "investigation" in record:
        investigation = reject_unknown(record["investigation"], INVESTIGATION_KEYS, "investigation")
        if "decision" in investigation:
            decision = require_string(investigation["decision"], "investigation.decision", max_length=64)
            if not SIMPLE_TOKEN_PATTERN.match(decision):
                raise SubmitError("investigation.decision contains an invalid identifier")
        for key in ("decisionCorrect", "contextComplete", "reopened"):
            if key in investigation:
                require_bool(investigation[key], f"investigation.{key}", nullable=True)

    if "response" in record:
        response = reject_unknown(record["response"], RESPONSE_KEYS, "response")
        if "containmentAttempted" in response:
            require_bool(response["containmentAttempted"], "response.containmentAttempted", nullable=True)
        if "containmentResult" in response:
            if response["containmentResult"] not in CONTAINMENT_RESULTS:
                raise SubmitError(f"response.containmentResult must be one of {sorted(CONTAINMENT_RESULTS)}")
        if "containmentVerified" in response:
            require_bool(response["containmentVerified"], "response.containmentVerified", nullable=True)
        for key in ("detectionToContainmentSeconds", "verificationSeconds"):
            if key in response and response[key] is not None:
                seconds = response[key]
                if isinstance(seconds, bool) or not isinstance(seconds, (int, float)) or seconds < 0:
                    raise SubmitError(f"response.{key} must be a non-negative number or null")
        if "recurrenceAfterRemediation" in response:
            require_bool(
                response["recurrenceAfterRemediation"],
                "response.recurrenceAfterRemediation",
                nullable=True,
            )

    if "evidence" in record:
        evidence = reject_unknown(record["evidence"], EVIDENCE_KEYS, "evidence")
        if "preserved" in evidence:
            require_bool(evidence["preserved"], "evidence.preserved", nullable=True)
        if "artifactHashes" in evidence:
            if not isinstance(evidence["artifactHashes"], list):
                raise SubmitError("evidence.artifactHashes must be a list")
            for item in evidence["artifactHashes"]:
                digest = require_string(item, "evidence.artifactHashes", max_length=71)
                if not SHA256_PATTERN.match(digest):
                    raise SubmitError("evidence.artifactHashes entries must be sha256:<64 hex>")

    return record


def load_config(path: Path) -> dict[str, Any]:
    try:
        data = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise SubmitError(f"Cannot read config {path}: {exc}") from exc
    if not isinstance(data, dict):
        raise SubmitError("Config must be a JSON object")
    for key in ("opengrc_url", "opengrc_token"):
        if not isinstance(data.get(key), str) or not data[key].strip():
            raise SubmitError(f"Config is missing {key}")
    return data


def push(config: dict[str, Any], record: dict[str, Any], captured_at: str) -> tuple[int, dict[str, Any]]:
    payload = record
    digest = hashlib.sha256(canonical(payload).encode("utf-8")).hexdigest()
    url = config["opengrc_url"].rstrip("/") + "/api/v1/evidence"
    body = {
        "id": payload["test"]["id"],
        "sha256": digest,
        "evidenceType": "behaviour-detection-validation",
        "capturedAt": captured_at,
        "evidence": payload,
    }
    request = urllib.request.Request(
        url,
        data=json.dumps(body, ensure_ascii=False).encode("utf-8"),
        method="POST",
        headers={
            "Accept": "application/json",
            "Content-Type": "application/json",
            "Authorization": f"Bearer {config['opengrc_token']}",
        },
    )
    if config.get("opengrc_insecure_tls"):
        context: ssl.SSLContext | None = ssl._create_unverified_context()
    else:
        context = None
    try:
        with urllib.request.urlopen(request, timeout=30, context=context) as response:
            text = response.read().decode("utf-8", errors="replace")
            parsed = json.loads(text) if text.strip() else {}
            return response.status, parsed if isinstance(parsed, dict) else {}
    except urllib.error.HTTPError as exc:
        detail = exc.read().decode("utf-8", errors="replace")[:300]
        parsed_url = urllib.parse.urlparse(url)
        safe = f"{parsed_url.scheme}://{parsed_url.netloc}{parsed_url.path}"
        raise SubmitError(f"POST {safe} -> HTTP {exc.code}: {detail}") from exc
    except urllib.error.URLError as exc:
        parsed_url = urllib.parse.urlparse(url)
        safe = f"{parsed_url.scheme}://{parsed_url.netloc}{parsed_url.path}"
        raise SubmitError(f"POST {safe} failed: {exc}") from exc


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("record", type=Path, help="Path to a behaviour-detection-validation run JSON file")
    parser.add_argument("--config", default=DEFAULT_CONFIG, help="Root-only JSON config with opengrc_url and opengrc_token")
    parser.add_argument("--captured-at", default=None, help="ISO-8601 UTC snapshot time (defaults to now)")
    parser.add_argument("--dry-run", action="store_true", help="Validate and print the canonical hash/payload; do not POST")
    args = parser.parse_args(argv)

    try:
        record = validate_record(json.loads(args.record.read_text(encoding="utf-8")))
        if args.captured_at is not None:
            if not TIMESTAMP_PATTERN.match(args.captured_at):
                raise SubmitError("--captured-at must be an ISO-8601 UTC timestamp ending in Z")
            captured_at = args.captured_at
        else:
            captured_at = iso(utc_now())
        digest = hashlib.sha256(canonical(record).encode("utf-8")).hexdigest()

        if args.dry_run:
            print(
                json.dumps(
                    {
                        "dryRun": True,
                        "id": record["test"]["id"],
                        "behaviourId": record["test"]["behaviourId"],
                        "detection": record["detection"]["result"],
                        "capturedAt": captured_at,
                        "sha256": digest,
                    },
                    indent=2,
                )
            )
            return 0

        config = load_config(Path(args.config))
        status, response = push(config, record, captured_at)
        if status not in (200, 201):
            raise SubmitError(f"OpenGRC rejected evidence with HTTP {status}")
        print(
            json.dumps(
                {
                    "httpStatus": status,
                    "evidenceId": response.get("evidenceId"),
                    "id": record["test"]["id"],
                    "behaviourId": record["test"]["behaviourId"],
                    "detection": record["detection"]["result"],
                    "capturedAt": captured_at,
                },
                indent=2,
            )
        )
        return 0
    except (SubmitError, OSError, json.JSONDecodeError) as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
