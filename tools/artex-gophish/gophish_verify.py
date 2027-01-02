#!/usr/bin/env python3
"""Verify the GoPhish boundary configuration and post metadata-only evidence.

This is the deterministic companion to the ARTEX `gophish-awareness-safety`
skill. It checks SSO gating, API authentication, the GET-only proxy guard and
TLS, then posts a hash-verified `security-testing` snapshot to OpenGRC.

It never sends a simulation, never reads target rows, timelines, template HTML
or landing-page HTML, and never prints API keys, cookies or tokens.
"""

from __future__ import annotations

import argparse
import json
import ssl
import sys
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import artex_verify as av

SCHEMA = "artex.gophish-posture/v1"
DEFAULT_LANDING_URLS = (
    "https://gophish.swocts.com/landing/?rid=artex-preflight",
    "https://sim.secure-vault.me/landing/?rid=artex-preflight",
    "https://sim.bankingai.cloud/landing/?rid=artex-preflight",
)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):  # noqa: ANN001
        return None


def request_raw(
    method: str,
    url: str,
    *,
    headers: dict[str, str] | None = None,
    data: bytes | None = None,
    timeout: float = 15,
    follow_redirects: bool = False,
    verify_tls: bool = True,
) -> tuple[int, dict[str, str], bytes]:
    request_headers = {"Accept": "application/json, text/html;q=0.8", "User-Agent": "artex-gophish-posture/1.0"}
    if headers:
        request_headers.update(headers)
    request = urllib.request.Request(url, data=data, headers=request_headers, method=method)
    context = ssl.create_default_context() if verify_tls else ssl._create_unverified_context()
    opener = urllib.request.build_opener(
        urllib.request.HTTPSHandler(context=context),
        *( [] if follow_redirects else [NoRedirect()] ),
    )
    try:
        with opener.open(request, timeout=timeout) as response:
            return response.status, {k.lower(): v for k, v in response.headers.items()}, response.read(2_000_000)
    except urllib.error.HTTPError as exc:
        body = exc.read(2_000_000) if exc.fp is not None else b""
        return exc.code, {k.lower(): v for k, v in exc.headers.items()}, body


def host_only(url: str) -> str:
    parsed = urllib.parse.urlparse(url)
    return parsed.hostname or ""


def location_host(location: str) -> str:
    parsed = urllib.parse.urlparse(location)
    return parsed.hostname or ""


def check(checks: list[dict[str, Any]], check_id: str, status: str, detail: str, **extra: Any) -> None:
    checks.append({"id": check_id, "status": status, "detail": detail, **extra})


def run_checks(
    public_url: str,
    internal_url: str,
    gophish_key: str,
    timeout: float,
    landing_urls: list[str] | None = None,
) -> dict[str, Any]:
    checks: list[dict[str, Any]] = []
    public_url = public_url.rstrip("/")
    internal_url = internal_url.rstrip("/")
    summary: dict[str, Any] = {}

    # 1. Public console must redirect to Authentik and present a valid TLS cert.
    try:
        status, headers, _ = request_raw("GET", public_url + "/", timeout=timeout, verify_tls=True)
        location = headers.get("location", "")
        sso = status in (301, 302, 303, 307, 308) and (
            "outpost.goauthentik.io" in location or location_host(location) == "auth.swocts.com"
        )
        redirect_host = location_host(location) or host_only(public_url)
        check(checks, "public_console_sso", "passed" if sso else "failed",
              "Public console redirects to Authentik" if sso else "Public console did not redirect to Authentik",
              httpStatus=status, redirectHost=redirect_host or None)
        hsts = "strict-transport-security" in headers
        frame = "x-frame-options" in headers or "frame-ancestors" in headers.get("content-security-policy", "")
        nosniff = headers.get("x-content-type-options", "").lower() == "nosniff"
        check(checks, "public_security_headers", "passed" if (hsts and frame and nosniff) else "failed",
              "HSTS, frame protection and nosniff present" if (hsts and frame and nosniff) else "One or more security headers missing",
              hsts=hsts, frameProtection=frame, nosniff=nosniff)
        summary["tlsVerified"] = True
    except Exception as exc:  # noqa: BLE001
        check(checks, "public_console_sso", "failed", f"Public console request failed: {type(exc).__name__}")
        summary["tlsVerified"] = False

    # 1b. Each GoPhish landing base must present valid TLS and the GoPhish
    # plain-text 404 signature for a bogus rid. Generic Apache/WordPress 404s
    # do not pass. Only status/content-type/server are recorded, never HTML.
    for landing_url in (landing_urls or DEFAULT_LANDING_URLS):
        landing_host = host_only(landing_url)
        check_id = "landing_" + landing_host.replace(".", "_").replace("-", "_")
        try:
            status, headers, body = request_raw("GET", landing_url, timeout=timeout, verify_tls=True)
            content_type = headers.get("content-type", "")
            gophish_404 = (
                status == 404
                and content_type.lower().startswith("text/plain")
                and b"404 page not found" in body[:512]
            )
            check(
                checks,
                check_id,
                "passed" if gophish_404 else "failed",
                "Landing host serves the GoPhish 404 signature over verified TLS"
                if gophish_404
                else "Landing host did not serve the GoPhish 404 signature over verified TLS",
                host=landing_host,
                httpStatus=status,
                contentType=content_type or None,
                server=headers.get("server"),
            )
        except Exception as exc:  # noqa: BLE001
            check(
                checks,
                check_id,
                "failed",
                f"Landing probe failed: {type(exc).__name__}",
                host=landing_host,
            )

    # 2. Internal proxy must canonicalise the browser to the SSO-gated host or
    # redirect straight to the Authentik outpost.
    try:
        status, headers, _ = request_raw("GET", internal_url + "/", timeout=timeout, verify_tls=False)
        location = headers.get("location", "")
        parsed_location = urllib.parse.urlparse(location)
        canonical = parsed_location.hostname == host_only(public_url)
        sso = status in (301, 302, 303, 307, 308) and (
            "outpost.goauthentik.io" in location or canonical
        )
        detail = (
            "Internal proxy redirects to the SSO-gated canonical host"
            if sso and canonical
            else ("Internal proxy redirects to Authentik" if sso else "Internal proxy did not redirect to Authentik or canonical host")
        )
        check(checks, "internal_console_sso", "passed" if sso else "failed", detail,
              httpStatus=status, redirectHost=location_host(location) or None)
    except Exception as exc:  # noqa: BLE001
        check(checks, "internal_console_sso", "failed", f"Internal proxy request failed: {type(exc).__name__}")

    # 3. API without key must reject and not expose campaign data.
    try:
        status, _, body = request_raw("GET", internal_url + "/api/campaigns/", timeout=timeout, verify_tls=False)
        rejected = status == 401 and b"[" not in body[:1]
        check(checks, "api_unauthenticated_rejected", "passed" if rejected else "failed",
              "API rejects unauthenticated reads with 401" if rejected else "Unauthenticated API read was not rejected with 401",
              httpStatus=status)
    except Exception as exc:  # noqa: BLE001
        check(checks, "api_unauthenticated_rejected", "failed", f"Unauthenticated API probe failed: {type(exc).__name__}")

    # 4. Authenticated read-only checks. The key is never logged or included in evidence.
    if not gophish_key:
        check(checks, "api_methods_read_only", "skipped", "No GoPhish API key provided; write-method guard not probed")
        check(checks, "api_state_changing_get_blocked", "skipped", "No GoPhish API key provided")
        check(checks, "api_user_admin_endpoints_forbidden", "skipped", "No GoPhish API key provided")
        check(checks, "api_campaign_list", "skipped", "No GoPhish API key provided")
    else:
        headers = {"Authorization": gophish_key}
        try:
            status, _, body = request_raw("GET", internal_url + "/api/campaigns/", headers=headers, timeout=timeout)
            ok = status == 200
            count = None
            if ok:
                try:
                    payload = json.loads(body.decode("utf-8"))
                    if isinstance(payload, list):
                        count = len(payload)
                    else:
                        ok = False
                except Exception:  # noqa: BLE001
                    ok = False
            check(checks, "api_campaign_list", "passed" if ok else "failed",
                  "Authenticated aggregate campaign read succeeded" if ok else "Authenticated campaign read failed",
                  httpStatus=status, campaignCount=count)
            summary["campaignCount"] = count
        except Exception as exc:  # noqa: BLE001
            check(checks, "api_campaign_list", "failed", f"Authenticated campaign read failed: {type(exc).__name__}")

        write_status: dict[str, int] = {}
        for method in ("POST", "PUT", "DELETE"):
            try:
                status, _, _ = request_raw(
                    method,
                    internal_url + "/api/campaigns/",
                    headers={**headers, "Content-Type": "application/json"},
                    data=b"{}" if method in ("POST", "PUT") else None,
                    timeout=timeout,
                )
                write_status[method] = status
            except urllib.error.HTTPError as exc:
                write_status[method] = exc.code
            except Exception as exc:  # noqa: BLE001
                write_status[method] = -1
                summary.setdefault("probeErrors", []).append(f"{method}:{type(exc).__name__}")
        blocked = all(code == 405 for code in write_status.values())
        check(checks, "api_methods_read_only", "passed" if blocked else "failed",
              "Proxy rejects API writes with 405" if blocked else "Proxy did not reject every API write method",
              writeStatus=write_status)

        # GoPhish 0.12.1 completes a campaign through a state-changing GET.
        # Probe a non-existent id so an unguarded proxy cannot mutate a real campaign.
        try:
            status, _, _ = request_raw(
                "GET",
                internal_url + "/api/campaigns/999999/complete",
                headers=headers,
                timeout=timeout,
            )
            get_blocked = status == 405
        except Exception as exc:  # noqa: BLE001
            status = -1
            get_blocked = False
            summary.setdefault("probeErrors", []).append(f"GET_COMPLETE:{type(exc).__name__}")
        check(checks, "api_state_changing_get_blocked", "passed" if get_blocked else "failed",
              "Proxy rejects the state-changing campaign-complete GET" if get_blocked else "Proxy allowed the state-changing campaign-complete GET",
              httpStatus=status)

        # The connector key belongs to a non-admin operator; user management is admin-only.
        try:
            status, _, _ = request_raw("GET", internal_url + "/api/users/", headers=headers, timeout=timeout)
            users_forbidden = status == 403
        except Exception as exc:  # noqa: BLE001
            status = -1
            users_forbidden = False
            summary.setdefault("probeErrors", []).append(f"GET_USERS:{type(exc).__name__}")
        check(checks, "api_user_admin_endpoints_forbidden", "passed" if users_forbidden else "failed",
              "Non-admin operator cannot list users" if users_forbidden else "Non-admin operator key was not refused on the users endpoint",
              httpStatus=status)

    failed = sum(1 for item in checks if item["status"] == "failed")
    passed = sum(1 for item in checks if item["status"] == "passed")
    skipped = sum(1 for item in checks if item["status"] == "skipped")
    verdict = "failed" if failed else ("inconclusive" if skipped else "passed")

    return {
        "schema": SCHEMA,
        "target": {
            "name": "gophish-production",
            "publicHost": host_only(public_url) or None,
            "apiHost": host_only(internal_url) or None,
            "apiPort": urllib.parse.urlparse(internal_url).port,
        },
        "checks": checks,
        "summary": {
            "passed": passed,
            "failed": failed,
            "skipped": skipped,
            **summary,
        },
        "verdict": verdict,
        "aggregateOnly": True,
        "capturedAt": datetime.now(timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z"),
    }


def post_evidence(
    *,
    opengrc_url: str,
    token: str,
    evidence: dict[str, Any],
    external_id: str,
    timeout: float,
) -> dict[str, Any]:
    canonical = av.canonical_json(evidence)
    digest = av.sha256_hex(canonical)
    payload = {
        "id": external_id,
        "sha256": digest,
        "evidenceType": "security-testing",
        "capturedAt": evidence["capturedAt"],
        "assetIdentifier": "gophish",
        "controlIdentifier": "AT-2",
        "evidence": evidence,
    }
    try:
        status, response = av.request_json(
            "POST",
            f"{opengrc_url.rstrip('/')}/api/v1/evidence",
            token=token,
            payload=payload,
            timeout=timeout,
        )
    except RuntimeError as exc:
        # Keep the sensitive request out of the error path; only the status is useful.
        raise RuntimeError(f"OpenGRC evidence ingestion failed: {str(exc)[:240]}") from exc
    if status not in (200, 201) or not isinstance(response, dict):
        raise RuntimeError(f"OpenGRC evidence ingestion failed ({status})")
    return {
        "id": external_id,
        "sha256": digest,
        "evidenceType": "security-testing",
        "evidenceId": response.get("evidenceId"),
        "ingestStatus": response.get("status"),
        "httpStatus": status,
        "verdict": evidence["verdict"],
    }


def parse_args(argv: list[str]) -> argparse.Namespace:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--env-file", type=Path, default=Path(__file__).resolve().parent / ".env")
    parser.add_argument("--gophish-env-file", type=Path, default=None,
                        help="optional mode-600 env file containing GOPHISH_KEY")
    parser.add_argument("--public-url", default="https://gophish.swocts.com")
    parser.add_argument("--internal-url", default="http://172.16.16.41:3333")
    parser.add_argument("--landing-url", action="append", default=None,
                        help="landing base URL to probe (repeatable; defaults to the three GoPhish landing bases)")
    parser.add_argument("--external-id", default="artex-gophish-posture")
    parser.add_argument("--timeout", type=float, default=15)
    parser.add_argument("--request-timeout", type=float, default=30)
    parser.add_argument("--dry-run", action="store_true")
    parser.add_argument("--no-ingest", action="store_true")
    return parser.parse_args(argv)


def main(argv: list[str]) -> int:
    args = parse_args(argv)
    config = av.Config(args.env_file)
    gophish_key = config.get("GOPHISH_KEY", "")
    if not gophish_key and args.gophish_env_file:
        gophish_key = av.load_env_file(args.gophish_env_file).get("GOPHISH_KEY", "")

    evidence = run_checks(
        args.public_url,
        args.internal_url,
        gophish_key,
        args.timeout,
        args.landing_url,
    )

    if args.dry_run:
        print(json.dumps({"evidence": evidence, "dryRun": True}, indent=2, sort_keys=True))
        return 0

    if args.no_ingest:
        print(json.dumps({"evidence": evidence, "ingested": False}, indent=2, sort_keys=True))
        return 0

    token = config.get("OPENGRC_EVIDENCE_TOKEN", "")
    if not token:
        raise SystemExit("Missing OPENGRC_EVIDENCE_TOKEN (needed to post evidence)")
    opengrc_url = config.get("OPENGRC_URL", "http://172.16.16.88:8080")
    result = post_evidence(
        opengrc_url=opengrc_url,
        token=token,
        evidence=evidence,
        external_id=args.external_id,
        timeout=args.request_timeout,
    )
    print(json.dumps({"evidence": evidence, **result}, indent=2, sort_keys=True))
    return 0 if evidence["verdict"] == "passed" else 2


if __name__ == "__main__":
    try:
        raise SystemExit(main(sys.argv[1:]))
    except RuntimeError as exc:
        print(f"error: {exc}", file=sys.stderr)
        raise SystemExit(1)
