#!/usr/bin/env python3
"""Run a bounded, operator-scoped ARTEX read-only GoPhish review.

Creates an ARTEX task for the gophish-awareness-safety skill, approves the
target hostname AND any private IP it resolves to for that task only (the
sandbox otherwise refuses private addresses), waits for completion and prints
a metadata-only summary. It never posts OpenGRC evidence; gophish_verify.py
remains the evidence producer.
"""

from __future__ import annotations

import argparse
import ipaddress
import json
import socket
import sys
import urllib.parse
from pathlib import Path
from typing import Any

import artex_verify as av

DEFAULT_GOAL = (
    "Use the gophish-awareness-safety skill for an authorized read-only review of the GoPhish "
    "console and API at https://gophish.swocts.com: verify Authentik SSO, TLS and security headers, "
    "API authentication and GET-only guards, and non-admin operator separation; never send campaigns, "
    "read target rows or timelines, fetch template or landing-page HTML, or print secrets."
)


def resolved_ips(host: str, port: int) -> list[str]:
    try:
        infos = socket.getaddrinfo(host, port, type=socket.SOCK_STREAM)
    except OSError:
        return []
    return sorted({str(info[4][0]) for info in infos})


def private_scopes(host: str, port: int) -> list[str]:
    scopes: list[str] = []
    for value in resolved_ips(host, port):
        try:
            addr = ipaddress.ip_address(value)
        except ValueError:
            continue
        if addr.is_private or addr.is_loopback:
            scopes.append(str(addr))
    return scopes


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--env-file", type=Path, default=Path(__file__).resolve().parent / ".env")
    parser.add_argument("--target-name", default="gophish")
    parser.add_argument("--target-url", default="https://gophish.swocts.com")
    parser.add_argument("--task-name", default="GoPhish awareness safety review")
    parser.add_argument("--description", default="Bounded read-only review of GoPhish console/API boundaries using the gophish-awareness-safety skill.")
    parser.add_argument("--goal", default=DEFAULT_GOAL)
    parser.add_argument("--max-wait", type=float, default=1200)
    parser.add_argument("--poll-interval", type=float, default=15)
    parser.add_argument("--task-timeout", type=int, default=900)
    parser.add_argument("--llm-profile-id", type=int, default=None)
    parser.add_argument("--dry-run", action="store_true")
    parser.add_argument("--create-only", action="store_true")
    args = parser.parse_args(argv)

    parsed = urllib.parse.urlparse(args.target_url)
    host = (parsed.hostname or "").strip()
    if not host:
        raise SystemExit("target URL needs a hostname")
    port = parsed.port or (443 if parsed.scheme == "https" else 80)
    private = private_scopes(host, port)

    plan = {
        "targetUrl": args.target_url,
        "host": host,
        "resolvedIps": resolved_ips(host, port),
        "privateScopeIps": private,
        "taskName": args.task_name,
        "goal": args.goal,
    }
    if args.dry_run:
        print(json.dumps({"dryRun": True, **plan}, indent=2, sort_keys=True))
        return 0

    cfg = av.Config(args.env_file)
    base_url = cfg.get("ARTEX_URL", "http://172.16.16.88:8787").rstrip("/")
    user = cfg.get("ARTEX_USERNAME", "ARTEX")
    password = cfg.require("ARTEX_PASSWORD")
    timeout = 30.0
    token = av.artex_login(base_url, user, password, timeout)
    task = av.create_task(
        base_url,
        token,
        name=args.task_name,
        description=args.description,
        goal=args.goal,
        seed_first=True,
        task_timeout=args.task_timeout,
        llm_profile_id=args.llm_profile_id,
        timeout=timeout,
    )
    task_id = str(task["id"])
    if host and parsed.scheme:
        av.approve_target_scope(base_url, token, task_id, args.target_url, args.target_name, timeout)
    for ip in private:
        status, response = av.request_json(
            "POST",
            f"{base_url}/api/tasks/{task_id}/scope",
            token=token,
            payload={"kind": "ip", "value": ip, "reason": f"Operator-approved resolved endpoint for {args.target_name}"},
            timeout=timeout,
        )
        if status != 200:
            raise RuntimeError(f"ARTEX IP scope approval failed for {ip}: HTTP {status}")
    print(json.dumps({"taskId": task_id, "status": task.get("status"), "approvedPrivateIps": private}, indent=2, sort_keys=True))
    if args.create_only:
        return 0

    final = av.wait_for_task(base_url, token, task_id, poll_interval=args.poll_interval, max_wait=args.max_wait, timeout=timeout)
    status, outcome = av.request_json("GET", f"{base_url}/api/tasks/{task_id}/outcome", token=token, timeout=timeout)
    if status != 200 or not isinstance(outcome, dict):
        raise RuntimeError("ARTEX outcome lookup failed")
    status, findings = av.request_json("GET", f"{base_url}/api/exploration/findings?task={urllib.parse.quote(task_id)}", token=token, timeout=timeout)
    findings_count = len(findings) if status == 200 and isinstance(findings, list) else None
    print(json.dumps({
        "taskId": task_id,
        "status": final.get("status"),
        "goalsMet": final.get("goals_met"),
        "goalsTotal": final.get("goals_total"),
        "toolCalls": outcome.get("tool_calls"),
        "wallSeconds": outcome.get("wall_seconds"),
        "findingsCount": findings_count,
    }, indent=2, sort_keys=True))
    return 0 if final.get("status") == "done" else 2


if __name__ == "__main__":
    try:
        raise SystemExit(main(sys.argv[1:]))
    except RuntimeError as exc:
        print(f"error: {exc}", file=sys.stderr)
        raise SystemExit(1)
