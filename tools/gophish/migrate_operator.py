#!/usr/bin/env python3
"""Move GoPhish awareness objects to a dedicated non-admin operator account.

Default mode is a read-only dry run. `--apply` creates the operator user (via
the GoPhish admin API), stops GoPhish briefly, moves ownership of awareness
objects from the admin account to the operator in a SQLite transaction, and
restarts GoPhish. It never prints passwords, API keys or password hashes.

Prerequisites for --apply:
- a verified pre-migration SQLite backup (--backup)
- GoPhish admin API reachable on the container network
"""

from __future__ import annotations

import argparse
import json
import os
import secrets
import sqlite3
import subprocess
import sys
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

OWNERSHIP_TABLES = ["campaigns", "groups", "pages", "templates", "smtp", "results", "email_requests", "imap"]


def sqlite_connect_ro(path: str) -> sqlite3.Connection:
    return sqlite3.connect(f"file:{path}?mode=ro", uri=True)


def describe_plan(db: str, username: str) -> dict[str, Any]:
    con = sqlite_connect_ro(db)
    cur = con.cursor()
    users = cur.execute("select id, username, role_id from users order by id").fetchall()
    existing = next((row for row in users if row[1] == username), None)
    admin_id = next((row[0] for row in users if row[1] == "admin"), None)
    if admin_id is None:
        raise SystemExit("admin user not found in GoPhish database")
    moves: dict[str, int] = {}
    totals: dict[str, int] = {}
    for table in OWNERSHIP_TABLES:
        cols = [row[1] for row in cur.execute(f"pragma table_info({table})")]
        if "user_id" not in cols:
            continue
        totals[table] = int(cur.execute(f"select count(*) from {table}").fetchone()[0])
        moves[table] = int(
            cur.execute(f"select count(*) from {table} where user_id = ?", (admin_id,)).fetchone()[0]
        )
    con.close()
    return {
        "db": db,
        "existingOperator": {"id": existing[0], "username": existing[1], "roleId": existing[2]} if existing else None,
        "adminId": admin_id,
        "users": [{"id": row[0], "username": row[1], "roleId": row[2]} for row in users],
        "ownershipMoves": moves,
        "tableTotals": totals,
    }


def resolve_admin_url(explicit: str | None) -> str:
    if explicit:
        return explicit.rstrip("/")
    try:
        out = subprocess.run(
            ["docker", "inspect", "gophish", "--format", "{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}"],
            check=True,
            capture_output=True,
            text=True,
        ).stdout.strip()
    except Exception as exc:  # noqa: BLE001
        raise SystemExit(f"could not resolve gophish container IP: {type(exc).__name__}") from exc
    if not out:
        raise SystemExit("could not resolve gophish container IP")
    return f"http://{out}:3333"


def admin_api_key(db: str) -> str:
    con = sqlite_connect_ro(db)
    row = con.execute(
        "select api_key from users where username = 'admin' and role_id = 1"
    ).fetchone()
    con.close()
    if not row or not row[0]:
        raise SystemExit("admin API key not found in GoPhish database")
    return str(row[0])


def create_operator(admin_url: str, db: str, username: str, password_file: str) -> int:
    password_path = Path(password_file)
    if password_path.exists():
        password = password_path.read_text(encoding="utf-8").strip()
    else:
        password = secrets.token_urlsafe(24)
        password_path.write_text(password + "\n", encoding="utf-8")
        os.chmod(password_path, 0o600)
    if len(password) < 16:
        raise SystemExit("operator password file contains a short password; refusing to continue")

    body = json.dumps({"username": username, "password": password, "role": "user"}).encode("utf-8")
    req = urllib.request.Request(
        f"{admin_url}/api/users/",
        data=body,
        method="POST",
        headers={
            "Authorization": admin_api_key(db),
            "Content-Type": "application/json",
            "Accept": "application/json",
        },
    )
    try:
        with urllib.request.urlopen(req, timeout=20) as resp:
            payload = json.loads(resp.read().decode("utf-8") or "{}")
    except urllib.error.HTTPError as exc:
        # Do not echo response bodies that may contain credential fields.
        raise SystemExit(f"GoPhish create user failed with HTTP {exc.code}") from exc
    if not isinstance(payload, dict):
        raise SystemExit("GoPhish create user returned an unexpected payload")
    user_id = payload.get("id")
    if not isinstance(user_id, int) or user_id <= 0:
        # Fall back to the database id; never print the response.
        plan = describe_plan(db, username)
        if not plan["existingOperator"]:
            raise SystemExit("operator user was not created and is not in the database")
        user_id = int(plan["existingOperator"]["id"])
    return user_id


def verify_operator_api(admin_url: str, db: str, username: str) -> dict[str, Any]:
    con = sqlite_connect_ro(db)
    row = con.execute("select id, api_key, role_id from users where username = ?", (username,)).fetchone()
    con.close()
    if not row or not row[1]:
        raise SystemExit("operator API key missing after creation")
    operator_id, operator_key, role_id = int(row[0]), str(row[1]), int(row[2])
    if role_id != 2:
        raise SystemExit("operator user does not have the non-admin user role")
    req = urllib.request.Request(
        f"{admin_url}/api/campaigns/",
        headers={"Authorization": operator_key, "Accept": "application/json"},
    )
    with urllib.request.urlopen(req, timeout=20) as resp:
        data = json.loads(resp.read().decode("utf-8") or "[]")
    count = len(data) if isinstance(data, list) else None
    if not isinstance(data, list):
        raise SystemExit("operator campaign list was not a JSON list")
    return {"operatorId": operator_id, "roleId": role_id, "campaignCount": count}


def docker_gophish(action: str) -> None:
    result = subprocess.run(["docker", action, "gophish"], capture_output=True, text=True, timeout=60)
    if result.returncode != 0:
        raise SystemExit(f"docker {action} gophish failed: {result.stderr.strip()[:200]}")


def apply_migration(db: str, backup: str, admin_url: str, username: str, password_file: str) -> dict[str, Any]:
    if not Path(backup).exists():
        raise SystemExit(f"missing backup {backup}; refusing to apply")
    con = sqlite_connect_ro(backup)
    integrity = con.execute("pragma integrity_check").fetchone()[0]
    con.close()
    if integrity != "ok":
        raise SystemExit("backup integrity check failed; refusing to apply")

    plan = describe_plan(db, username)
    operator_id = int(plan["existingOperator"]["id"]) if plan["existingOperator"] else None

    if operator_id is None:
        operator_id = create_operator(admin_url, db, username, password_file)
    else:
        # Refuse to migrate if the existing account is privileged.
        if int(plan["existingOperator"]["roleId"]) != 2:
            raise SystemExit("existing operator account is not the non-admin user role")

    admin_id = int(plan["adminId"])
    if operator_id == admin_id:
        raise SystemExit("operator account is the admin account; refusing")

    moves: dict[str, int] = {}
    docker_gophish("stop")
    try:
        con = sqlite3.connect(db, timeout=30)
        cur = con.cursor()
        cur.execute("begin immediate")
        for table in OWNERSHIP_TABLES:
            cols = [row[1] for row in cur.execute(f"pragma table_info({table})")]
            if "user_id" not in cols:
                continue
            cur.execute(f"update {table} set user_id = ? where user_id = ?", (operator_id, admin_id))
            moves[table] = cur.rowcount
        cur.execute("commit")
        con.close()
    finally:
        docker_gophish("start")
        time.sleep(2)

    verification = verify_operator_api(admin_url, db, username)
    return {
        "migrated": True,
        "operatorId": operator_id,
        "adminId": admin_id,
        "ownershipMoves": moves,
        "verification": verification,
        "backup": backup,
    }


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--db", default="/home/rchaykoski/gophish/data/gophish.db")
    parser.add_argument("--backup", default="/home/rchaykoski/gophish/data/gophish.db.bak-before-operator-migration-20270102")
    parser.add_argument("--username", default="awareness-operator")
    parser.add_argument("--password-file", default="/home/rchaykoski/gophish/awareness-operator-password.txt")
    parser.add_argument("--admin-url", default=None)
    parser.add_argument("--apply", action="store_true")
    args = parser.parse_args(argv)

    admin_url = resolve_admin_url(args.admin_url)
    plan = describe_plan(args.db, args.username)
    plan["adminUrl"] = admin_url

    if not args.apply:
        print(json.dumps({"dryRun": True, **plan}, indent=2, sort_keys=True))
        return 0

    result = apply_migration(args.db, args.backup, admin_url, args.username, args.password_file)
    print(json.dumps(result, indent=2, sort_keys=True))
    return 0


if __name__ == "__main__":
    try:
        raise SystemExit(main(sys.argv[1:]))
    except SystemExit:
        raise
    except Exception as exc:  # noqa: BLE001
        print(f"error: {type(exc).__name__}", file=sys.stderr)
        raise SystemExit(1)
