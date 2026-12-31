#!/usr/bin/env python3
"""Fetch, verify and refresh the OpenCyberRange metadata bundle on a schedule.

The OpenCyberRange repository publishes a manifest-hashed bundle at
``docs/_project_overview/openmetadata/``. This script downloads the manifest
and listed files from a pinned GitHub repository/ref, verifies every byte
against the manifest, runs the idempotent OpenMetadata loader only when the
bundle changed, and swaps the local bundle after a successful load.

It never logs the OpenMetadata token and only writes JSON metadata files.

Usage:
    python3 sync_ocr_metadata.py --dry-run
    python3 sync_ocr_metadata.py
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
from pathlib import Path
from typing import Any

REPO_PATTERN = re.compile(r"^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$")
REF_PATTERN = re.compile(r"^[A-Za-z0-9_.\/-]+$")
FILE_PATTERN = re.compile(r"^[A-Za-z0-9._-]+$")
SHA_PATTERN = re.compile(r"^[a-f0-9]{64}$")
FLAG_PATTERN = re.compile(r"OCR\{[^}\n]*\}")
MAX_FILE_BYTES = 25 * 1024 * 1024
REQUIRED_FILES = (
    "classifications.json",
    "glossary.json",
    "curriculum.json",
    "labs.json",
    "assessments.json",
    "controls.json",
    "data-dictionary.json",
    "policy-context.json",
    "relations.json",
    "summary.json",
)


class SyncError(RuntimeError):
    pass


def fetch_bytes(url: str, max_bytes: int = MAX_FILE_BYTES) -> bytes:
    if not url.startswith("https://"):
        raise SyncError(f"Refusing non-HTTPS URL: {url}")
    request = urllib.request.Request(
        url,
        headers={
            "User-Agent": "OpenGRC-OCR-metadata-sync/1.0",
            "Accept": "application/json, text/plain;q=0.9, */*;q=0.1",
        },
    )
    last_error: Exception | None = None
    for attempt in range(4):
        try:
            with urllib.request.urlopen(request, timeout=30) as response:
                data = response.read(max_bytes + 1)
                if len(data) > max_bytes:
                    raise SyncError(f"Response exceeds {max_bytes} bytes: {url}")
                return data
        except urllib.error.HTTPError as exc:
            if exc.code in (429, 500, 502, 503, 504) and attempt < 3:
                time.sleep(1.5 * (attempt + 1))
                last_error = exc
                continue
            raise SyncError(f"GET {url} -> HTTP {exc.code}") from exc
        except urllib.error.URLError as exc:
            last_error = exc
            if attempt < 3:
                time.sleep(1.5 * (attempt + 1))
                continue
            raise SyncError(f"GET {url} failed: {exc}") from exc
    raise SyncError(f"GET {url} failed after retries: {last_error}")


def parse_manifest(raw: bytes) -> dict[str, Any]:
    try:
        manifest = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError) as exc:
        raise SyncError(f"Remote manifest is not valid JSON: {exc}") from exc

    if not isinstance(manifest, dict) or manifest.get("schema_version") != "1.0":
        raise SyncError("Remote manifest has an unsupported schema_version")

    privacy = manifest.get("privacy") or {}
    for key in ("answerKeysExported", "learnerRecordsExported", "secretsExported"):
        if privacy.get(key) is not False:
            raise SyncError(f"Remote manifest privacy guarantee {key} is not false")

    files = manifest.get("files")
    if not isinstance(files, dict) or not files:
        raise SyncError("Remote manifest has no file list")

    for name in REQUIRED_FILES:
        if name not in files:
            raise SyncError(f"Remote manifest is missing {name}")

    for name, meta in files.items():
        if not isinstance(name, str) or not FILE_PATTERN.match(name):
            raise SyncError(f"Unsafe bundle filename in manifest: {name!r}")
        if not isinstance(meta, dict):
            raise SyncError(f"Malformed manifest entry for {name}")
        sha = meta.get("sha256")
        size = meta.get("bytes")
        if not isinstance(sha, str) or not SHA_PATTERN.match(sha):
            raise SyncError(f"Malformed sha256 for {name}")
        if not isinstance(size, int) or size < 0 or size > MAX_FILE_BYTES:
            raise SyncError(f"Unsafe byte count for {name}")

    return manifest


def local_bundle_matches(bundle_dir: Path, manifest: dict[str, Any]) -> bool:
    manifest_path = bundle_dir / "manifest.json"
    if not manifest_path.is_file():
        return False
    try:
        local_manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
        local_files = local_manifest.get("files") or {}
        remote_files = manifest.get("files") or {}
        if local_manifest.get("schema_version") != manifest.get("schema_version"):
            return False
        if local_files != remote_files:
            return False
    except (OSError, json.JSONDecodeError):
        return False

    for name, expected in (manifest.get("files") or {}).items():
        path = bundle_dir / name
        if not path.is_file():
            return False
        raw = path.read_bytes()
        if len(raw) != expected["bytes"]:
            return False
        if hashlib.sha256(raw).hexdigest() != expected["sha256"]:
            return False
    return True


def download_bundle(base_url: str, manifest: dict[str, Any], staging: Path) -> None:
    for name, expected in manifest["files"].items():
        raw = fetch_bytes(f"{base_url}/{name}", max_bytes=MAX_FILE_BYTES)
        if len(raw) != expected["bytes"]:
            raise SyncError(
                f"Byte count mismatch for {name}: expected {expected['bytes']}, got {len(raw)}"
            )
        actual = hashlib.sha256(raw).hexdigest()
        if actual != expected["sha256"]:
            raise SyncError(f"SHA-256 mismatch for {name}")
        text = raw.decode("utf-8")
        if FLAG_PATTERN.search(text):
            raise SyncError(f"{name} contains an OCR{{...}} flag pattern")
        path = staging / name
        path.write_bytes(raw)
        os.chmod(path, 0o600)

    # Keep the exact verified manifest with the bundle.
    manifest_path = staging / "manifest.json"
    manifest_path.write_text(
        json.dumps(manifest, indent=2, ensure_ascii=False) + "\n",
        encoding="utf-8",
    )
    os.chmod(manifest_path, 0o600)


def swap_bundle(staging: Path, bundle_dir: Path) -> None:
    previous = bundle_dir.with_name(bundle_dir.name + ".prev")
    if previous.exists():
        shutil.rmtree(previous)
    if bundle_dir.exists():
        bundle_dir.rename(previous)
    try:
        staging.rename(bundle_dir)
    except Exception:
        if not bundle_dir.exists() and previous.exists():
            previous.rename(bundle_dir)
        raise
    os.chmod(bundle_dir, 0o700)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--repo", default="RobChaykoski/opencyberrange")
    parser.add_argument("--ref", default="main")
    parser.add_argument("--path", default="docs/_project_overview/openmetadata")
    parser.add_argument(
        "--bundle-dir",
        default="/opt/openmetadata/ocr-metadata/bundle",
        help="Installed bundle directory",
    )
    parser.add_argument(
        "--loader",
        default="/opt/openmetadata/ocr-metadata/load_ocr_metadata.py",
    )
    parser.add_argument("--api", default="https://openmetadata.swocts.com/api")
    parser.add_argument("--token-file", default="/opt/openmetadata/secrets/opengrc-bot-token.txt")
    parser.add_argument("--dry-run", action="store_true", help="Download and verify but do not load or swap")
    parser.add_argument("--force", action="store_true", help="Load even when the local bundle matches")
    args = parser.parse_args(argv)

    if not REPO_PATTERN.match(args.repo):
        print("ERROR: invalid repository name", file=sys.stderr)
        return 2
    if not REF_PATTERN.match(args.ref) or ".." in args.ref:
        print("ERROR: invalid git ref", file=sys.stderr)
        return 2
    if ".." in args.path or args.path.startswith("/"):
        print("ERROR: invalid bundle path", file=sys.stderr)
        return 2

    bundle_dir = Path(args.bundle_dir)
    base_url = f"https://raw.githubusercontent.com/{args.repo}/{args.ref}/{args.path}"

    try:
        manifest_raw = fetch_bytes(f"{base_url}/manifest.json", max_bytes=1024 * 1024)
        manifest = parse_manifest(manifest_raw)
        release = str((manifest.get("product") or {}).get("release") or "")
        staging: Path | None = None

        if not args.force and not args.dry_run and local_bundle_matches(bundle_dir, manifest):
            print(json.dumps({
                "changed": False,
                "release": release,
                "bundle": str(bundle_dir),
                "reason": "local bundle matches manifest",
            }, indent=2))
            return 0

        if not args.dry_run and Path(args.loader).is_file():
            staging = Path(tempfile.mkdtemp(prefix=".ocr-bundle-", dir=str(bundle_dir.parent)))
            os.chmod(staging, 0o700)
        else:
            staging = Path(tempfile.mkdtemp(prefix="ocr-bundle-"))

        try:
            download_bundle(base_url, manifest, staging)
            # Verify via the loader before any API call.
            verify = subprocess.run(
                [
                    sys.executable,
                    args.loader,
                    "--bundle",
                    str(staging),
                    "--dry-run",
                ],
                check=False,
                capture_output=True,
                text=True,
            )
            if verify.returncode != 0:
                raise SyncError(f"Loader dry-run failed: {verify.stderr.strip()[:800]}")

            if args.dry_run:
                print(json.dumps({
                    "dry_run": True,
                    "changed": not local_bundle_matches(bundle_dir, manifest),
                    "release": release,
                    "files": len(manifest["files"]),
                    "verified": True,
                }, indent=2))
                return 0

            load = subprocess.run(
                [
                    sys.executable,
                    args.loader,
                    "--bundle",
                    str(staging),
                    "--api",
                    args.api,
                    "--token-file",
                    args.token_file,
                    "--include-lineage",
                    "--verify",
                ],
                check=False,
            )
            if load.returncode != 0:
                raise SyncError(f"Loader failed with exit code {load.returncode}")

            swap_bundle(staging, bundle_dir)
            staging = None
            print(json.dumps({
                "changed": True,
                "release": release,
                "bundle": str(bundle_dir),
                "files": len(manifest["files"]),
            }, indent=2))
            return 0
        finally:
            if staging is not None and staging.exists():
                shutil.rmtree(staging)
    except SyncError as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
