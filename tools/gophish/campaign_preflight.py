#!/usr/bin/env python3
"""Read-only preflight for a GoPhish awareness campaign.

Run on ocr-prod against the live SQLite database. It never sends mail, creates
a campaign or reads target rows beyond aggregate counts. It reports blockers
for a proposed completed awareness campaign and the OpenGRC AT-2 rule.
"""

from __future__ import annotations

import argparse
import json
import sqlite3
from typing import Any

MIN_SAMPLE = 10
CLICK_MAX = 10.0
SUBMITTED_MAX = 2.0
REPORTED_MIN = 20.0


def connect(path: str) -> sqlite3.Connection:
    return sqlite3.connect(f"file:{path}?mode=ro", uri=True)


def preflight(db: str, group_id: int, template_id: int, page_id: int, smtp_id: int, landing_url: str) -> dict[str, Any]:
    con = connect(db)
    cur = con.cursor()
    blockers: list[str] = []
    notes: list[str] = []

    group = cur.execute("select id, name from groups where id = ?", (group_id,)).fetchone()
    if not group:
        blockers.append(f"group {group_id} not found")
        group_size = 0
    else:
        group_size = int(cur.execute("select count(*) from group_targets where group_id = ?", (group_id,)).fetchone()[0])
        if group_size < MIN_SAMPLE:
            blockers.append(f"cohort has {group_size} targets; AT-2 rule requires >= {MIN_SAMPLE}")

    template = cur.execute("select id, name from templates where id = ?", (template_id,)).fetchone()
    if not template:
        blockers.append(f"template {template_id} not found")

    page = cur.execute(
        "select id, name, capture_credentials, capture_passwords from pages where id = ?",
        (page_id,),
    ).fetchone()
    if not page:
        blockers.append(f"landing page {page_id} not found")
    else:
        if int(page[2]) != 0 or int(page[3]) != 0:
            blockers.append("landing page has credential/password capture enabled")
        else:
            notes.append("landing page capture_credentials=0 and capture_passwords=0")

    smtp = cur.execute(
        "select id, name, host, ignore_cert_errors from smtp where id = ?",
        (smtp_id,),
    ).fetchone()
    is_internal_sink = False
    if not smtp:
        blockers.append(f"SMTP profile {smtp_id} not found")
    else:
        host = str(smtp[2] or "")
        is_internal_sink = host.startswith(("172.19.", "127.0.0.1", "localhost")) or host.endswith(":2525")
        if int(smtp[3]) != 0 and not is_internal_sink:
            blockers.append("external SMTP profile still has ignore_cert_errors enabled")
        if not is_internal_sink:
            notes.append("external SMTP profile selected; delivery leaves the LAN")
        else:
            notes.append("internal SMTP sink selected; no real recipients receive mail")

    if not landing_url:
        blockers.append("landing_url is required")
    elif landing_url.lower().startswith("http://"):
        loopback_or_docker = landing_url.lower().startswith(("http://127.0.0.1", "http://localhost", "http://172.19."))
        if not (is_internal_sink or loopback_or_docker):
            blockers.append("campaign landing URL is HTTP; use an HTTPS landing hostname for any external delivery")
        elif is_internal_sink:
            notes.append("internal HTTP landing URL allowed for internal-sink lab test")

    con.close()
    return {
        "ready": blockers == [],
        "group": {"id": group_id, "name": group[1] if group else None, "targets": group_size},
        "template": {"id": template_id, "name": template[1] if template else None},
        "page": {"id": page_id, "name": page[1] if page else None},
        "smtp": {"id": smtp_id, "name": smtp[1] if smtp else None, "host": smtp[2] if smtp else None},
        "landingUrl": landing_url,
        "thresholds": {"minSample": MIN_SAMPLE, "clickedPctMax": CLICK_MAX, "submittedPctMax": SUBMITTED_MAX, "reportedPctMin": REPORTED_MIN},
        "blockers": blockers,
        "notes": notes,
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--db", default="/home/rchaykoski/gophish/data/gophish.db")
    parser.add_argument("--group-id", type=int, default=3)
    parser.add_argument("--template-id", type=int, default=3)
    parser.add_argument("--page-id", type=int, default=3)
    parser.add_argument("--smtp-id", type=int, default=3)
    parser.add_argument("--landing-url", default="https://gophish.swocts.com/landing")
    args = parser.parse_args()
    result = preflight(args.db, args.group_id, args.template_id, args.page_id, args.smtp_id, args.landing_url)
    print(json.dumps(result, indent=2, sort_keys=True))
    return 0 if result["ready"] else 2


if __name__ == "__main__":
    raise SystemExit(main())
