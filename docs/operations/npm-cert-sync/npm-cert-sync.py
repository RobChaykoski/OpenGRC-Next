#!/usr/bin/env python3
"""Sync a renewed certbot certificate to Nginx Proxy Manager.

Installed as a certbot deploy hook on the OpenMetadata VM
(/etc/letsencrypt/renewal-hooks/deploy/npm-cert-sync.py).  Certbot runs it
after a successful renewal with RENEWED_LINEAGE pointing at
/etc/letsencrypt/live/<name>.  Only lineages listed in LINEAGES are synced;
other certificates are left alone.

The NPM API credentials live in /etc/letsencrypt/npm-sync.json (root-only,
mode 600) and are never printed.  NPM's certificate upload endpoint writes the
new files but does not reload nginx, so the hook then re-applies one enabled
proxy host that uses the certificate to trigger NPM's own nginx reload.
"""

import json
import os
import secrets
import stat
import sys
import urllib.error
import urllib.request
from pathlib import Path

CREDENTIALS = Path("/etc/letsencrypt/npm-sync.json")
# Certbot lineage name == NPM certificate nice_name for these certificates.
LINEAGES = {
    "swocts-internal-20261228": "swocts-internal-20261228",
    "immich.swocts.com": "immich.swocts.com",
}


def fail(message):
    print(f"npm-cert-sync: {message}", file=sys.stderr)
    raise SystemExit(1)


def api(base, token, method, path, body=None, raw=None, ctype=None):
    headers = {"Authorization": "Bearer " + token, "Accept": "application/json"}
    if body is not None:
        raw = json.dumps(body).encode()
        headers["Content-Type"] = "application/json"
    if ctype:
        headers["Content-Type"] = ctype
    request = urllib.request.Request(base + path, data=raw, method=method, headers=headers)
    try:
        with urllib.request.urlopen(request, timeout=30) as response:
            data = response.read()
            return response.status, (json.loads(data) if data else {})
    except urllib.error.HTTPError as exc:
        # NPM error bodies are short JSON messages; never includes the key or cert.
        return exc.code, exc.read().decode("utf-8", "ignore")[:500]
    except urllib.error.URLError as exc:
        return 0, str(exc.reason)


def load_credentials():
    info = CREDENTIALS.stat()
    if info.st_uid != 0 or info.st_mode & (stat.S_IRWXG | stat.S_IRWXO):
        fail(f"{CREDENTIALS} must be owned by root and mode 600")
    data = json.loads(CREDENTIALS.read_text())
    base = str(data["base_url"]).rstrip("/")
    return base, data["username"], data["password"]


def main():
    lineage = os.environ.get("RENEWED_LINEAGE", "")
    name = Path(lineage).name if lineage else ""
    if name not in LINEAGES:
        print(f"npm-cert-sync: lineage {name or '<unset>'} is not synced to NPM; skipping")
        return 0

    live = Path(lineage)
    cert = (live / "fullchain.pem").read_bytes()
    key = (live / "privkey.pem").read_bytes()
    base, username, password = load_credentials()

    status, body = api(base, "", "POST", "/api/tokens",
                       body={"identity": username, "secret": password})
    if status != 200 or not isinstance(body, dict) or not body.get("token"):
        fail(f"NPM login failed (HTTP {status})")
    token = body["token"]

    status, certs = api(base, token, "GET", "/api/nginx/certificates")
    if status != 200 or not isinstance(certs, list):
        fail(f"NPM certificate list failed (HTTP {status}): {certs}")
    matches = [c for c in certs if c.get("nice_name") == LINEAGES[name]]
    if len(matches) != 1:
        fail(f"expected one NPM certificate named {LINEAGES[name]}, found {len(matches)}")
    cert_id = matches[0]["id"]

    boundary = "----OpenGRCCertSync" + secrets.token_hex(16)

    def field(field_name, filename, content):
        head = (
            f"--{boundary}\r\n"
            f'Content-Disposition: form-data; name="{field_name}"; filename="{filename}"\r\n'
            "Content-Type: application/x-pem-file\r\n\r\n"
        ).encode()
        return head + content + b"\r\n"

    multipart = (
        field("certificate", "fullchain.pem", cert)
        + field("certificate_key", "privkey.pem", key)
        + f"--{boundary}--\r\n".encode()
    )
    status, body = api(
        base, token, "POST", f"/api/nginx/certificates/{cert_id}/upload",
        raw=multipart, ctype=f"multipart/form-data; boundary={boundary}",
    )
    if status != 200:
        fail(f"NPM certificate upload for {LINEAGES[name]} (id {cert_id}) failed "
             f"(HTTP {status}): {body}")

    status, updated = api(base, token, "GET", f"/api/nginx/certificates/{cert_id}")
    if status != 200:
        fail(f"NPM certificate read-back failed (HTTP {status})")

    status, hosts = api(base, token, "GET", "/api/nginx/proxy-hosts")
    if status != 200 or not isinstance(hosts, list):
        fail(f"NPM proxy host list failed (HTTP {status}): {hosts}")
    using = [h for h in hosts if h.get("certificate_id") == cert_id and h.get("enabled")]
    if not using:
        fail(f"no enabled NPM proxy host uses certificate id {cert_id}")
    host_id = sorted(h["id"] for h in using)[0]

    # Re-applying the host regenerates its config and makes NPM reload nginx,
    # which is what actually serves the new certificate files.
    status, body = api(base, token, "PUT", f"/api/nginx/proxy-hosts/{host_id}",
                       body={"enabled": True})
    if status != 200:
        fail(f"NPM nginx reload via host {host_id} failed (HTTP {status}): {body}")

    print(
        f"npm-cert-sync: synced {LINEAGES[name]} to NPM certificate {cert_id}; "
        f"expires_on={updated.get('expires_on')}; reloaded via host {host_id}"
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
