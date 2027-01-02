#!/usr/bin/env python3
"""Read-only readiness check for a GoPhish landing/sending domain.

Checks DNS resolution, TLS certificate validity and hostname match, and the
HTTPS landing response from GoPhish. A generic Apache/WordPress 404 is not
accepted: the response must match the GoPhish phish server's plain-text
"404 page not found" for a bogus rid. It does not change DNS, NPM, GoPhish or
OpenGRC and does not read target rows or campaign data.

Examples:
    python3 tools/gophish/check_domain.py new-domain.example
    python3 tools/gophish/check_domain.py new-domain.example \
        --landing-url https://new-domain.example/landing/?rid=preflight
    # when local/internal DNS is split-horizon and does not resolve the public host:
    python3 tools/gophish/check_domain.py secure-vault.me \
        --address 173.236.198.118 \
        --landing-url https://secure-vault.me/landing/?rid=preflight

Pass condition: DNS resolves (or --address pins a verification address), TLS
verifies for the hostname, the HTTPS response is the GoPhish 404 for the bogus
rid and there is no redirect to Authentik/login or the admin console.
"""

from __future__ import annotations

import argparse
import http.client
import ipaddress
import json
import socket
import ssl
import urllib.parse
from datetime import datetime, timezone
from typing import Any


class PinnedHTTPSConnection(http.client.HTTPSConnection):
    """HTTPSConnection that connects to a pinned IP while verifying SNI/Host."""

    def __init__(self, host: str, port: int = 443, *, address: str | None = None,
                 timeout: float = 15.0, context: ssl.SSLContext | None = None) -> None:
        super().__init__(host, port=port, timeout=timeout, context=context or ssl.create_default_context())
        self._address = address

    def connect(self) -> None:
        if not self._address:
            super().connect()
            return
        sock = socket.create_connection((self._address, self.port), self.timeout)
        self.sock = self._context.wrap_socket(sock, server_hostname=self.host)


def check_dns(host: str) -> dict[str, Any]:
    try:
        infos = socket.getaddrinfo(host, 443, type=socket.SOCK_STREAM)
    except OSError as exc:
        return {"ok": False, "error": str(exc), "addresses": []}
    addresses = sorted({info[4][0] for info in infos})
    return {"ok": bool(addresses), "addresses": addresses}


def check_tls(host: str, port: int = 443, timeout: float = 10.0, address: str | None = None) -> dict[str, Any]:
    context = ssl.create_default_context()
    connect_host = address or host
    try:
        with socket.create_connection((connect_host, port), timeout=timeout) as sock:
            with context.wrap_socket(sock, server_hostname=host) as tls:
                cert = tls.getpeercert()
                not_after = cert.get("notAfter")
                days = None
                if not_after:
                    expires = datetime.strptime(not_after, "%b %d %H:%M:%S %Y %Z").replace(tzinfo=timezone.utc)
                    days = int((expires - datetime.now(timezone.utc)).total_seconds() // 86400)
                sans = [value for kind, value in cert.get("subjectAltName", ()) if kind == "DNS"]
                return {
                    "ok": True,
                    "subject": cert.get("subject"),
                    "issuer": cert.get("issuer"),
                    "notAfter": not_after,
                    "daysRemaining": days,
                    "sans": sans,
                }
    except (OSError, ssl.SSLError) as exc:
        return {"ok": False, "error": str(exc)}


def check_https(url: str, timeout: float = 15.0, address: str | None = None) -> dict[str, Any]:
    parsed = urllib.parse.urlparse(url)
    if parsed.scheme != "https" or not parsed.hostname:
        return {"ok": False, "error": "landing URL must be an https:// URL with a hostname", "url": url}
    port = parsed.port or 443
    path = parsed.path or "/"
    if parsed.query:
        path = f"{path}?{parsed.query}"
    context = ssl.create_default_context()
    connection = PinnedHTTPSConnection(
        parsed.hostname,
        port=port,
        address=address,
        timeout=timeout,
        context=context,
    )
    try:
        connection.request("GET", path, headers={
            "User-Agent": "gophish-domain-preflight/1.0",
            "Host": parsed.hostname,
        })
        response = connection.getresponse()
        status = response.status
        headers = {key.lower(): value for key, value in response.getheaders()}
        body = response.read(512).decode("utf-8", errors="replace")
    except (OSError, ssl.SSLError, http.client.HTTPException) as exc:
        return {"ok": False, "error": str(exc), "url": url}
    finally:
        connection.close()

    location = headers.get("location", "")
    auth_redirect = any(
        marker in location.lower()
        for marker in ("/outpost.goauthentik.io", "auth.", "/login", "authorize")
    )
    content_type = headers.get("content-type", "")
    gophish_404 = (
        status == 404
        and content_type.lower().startswith("text/plain")
        and "404 page not found" in body
    )
    return {
        "ok": True,
        "url": url,
        "status": status,
        "location": location or None,
        "authRedirect": auth_redirect,
        "server": headers.get("server"),
        "contentType": content_type,
        "gophishLanding": gophish_404,
        "bodyPrefix": body[:120].replace("\n", "\\n"),
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("domain", help="landing/console domain to check")
    parser.add_argument("--landing-url", default=None,
                        help="full HTTPS landing URL (default https://<domain>/landing/?rid=preflight)")
    parser.add_argument("--expected-status", type=int, default=404)
    parser.add_argument("--address", default=None,
                        help="optional IP address to connect to while still checking the hostname (for split-horizon DNS)")
    parser.add_argument("--json", action="store_true", help="emit only JSON")
    args = parser.parse_args()

    domain = args.domain.strip().rstrip(".")
    if not domain or any(ch in domain for ch in " /\\"):
        parser.error("domain must be a hostname")

    address = args.address
    if address is not None:
        try:
            ipaddress.ip_address(address)
        except ValueError:
            parser.error("--address must be an IP address")

    landing_url = args.landing_url or f"https://{domain}/landing/?rid=preflight"

    dns = check_dns(domain)
    notes: list[str] = []
    if not dns["ok"] and address:
        notes.append("DNS did not resolve locally; verification used --address")
    tls = check_tls(domain, address=address)
    https = check_https(landing_url, address=address) if (dns["ok"] or address) else {
        "ok": False, "error": "DNS did not resolve",
    }

    blockers: list[str] = []
    if not dns["ok"] and not address:
        blockers.append("DNS resolution failed")
    if not tls["ok"]:
        blockers.append("TLS verification failed for the hostname")
    if not https.get("ok"):
        blockers.append("HTTPS landing request failed")
    else:
        if https.get("authRedirect"):
            blockers.append("landing URL redirects to Authentik/login (wrong endpoint exposure)")
        if https.get("status") != args.expected_status:
            blockers.append(f"landing URL returned {https.get('status')}, expected {args.expected_status}")
        elif args.expected_status == 404 and not https.get("gophishLanding"):
            blockers.append(
                "landing URL returned 404 but not from GoPhish "
                f"(server={https.get('server')}, content-type={https.get('contentType')})"
            )
    if tls.get("ok") and tls.get("daysRemaining") is not None and tls["daysRemaining"] < 14:
        blockers.append(f"certificate expires in {tls['daysRemaining']} day(s)")

    result = {
        "domain": domain,
        "landingUrl": landing_url,
        "verifiedAddress": address,
        "ready": not blockers,
        "blockers": blockers,
        "notes": notes,
        "dns": dns,
        "tls": tls,
        "https": https,
    }
    if args.json:
        print(json.dumps(result, indent=2, sort_keys=True))
    else:
        print(f"Domain: {domain}")
        print(f"DNS:    {'PASS' if dns['ok'] else 'FAIL'} {dns.get('addresses') or dns.get('error')}")
        if address:
            print(f"Pinned: {address}")
        print(f"TLS:    {'PASS' if tls['ok'] else 'FAIL'} {tls.get('notAfter', tls.get('error'))}")
        https_status = https.get("status", https.get("error"))
        print(f"HTTPS:  {'PASS' if https.get('ok') else 'FAIL'} status={https_status} location={https.get('location')} server={https.get('server')}")
        if https.get("ok"):
            print(f"GoPhish landing signature: {'PASS' if https.get('gophishLanding') else 'FAIL'} ({https.get('bodyPrefix')})")
        for note in notes:
            print(f"NOTE:   {note}")
        if blockers:
            print("BLOCKERS:")
            for blocker in blockers:
                print(f"  - {blocker}")
        print("RESULT:", "READY" if not blockers else "NOT READY")
    return 0 if not blockers else 1


if __name__ == "__main__":
    raise SystemExit(main())
