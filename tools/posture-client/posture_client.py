#!/usr/bin/env python3
"""OpenGRC posture client.

Collects the facts the GRC registers need from the host it runs on and emits one
JSON document. It is intentionally read-only and stdlib-only:

- no file contents, environment variables, command lines or credentials
- no network calls except a loopback probe of a known AI runtime
- nothing is uploaded; the operator decides where the JSON goes

The contract is `opengrc.posture/v1`. See README.md for the register mapping.
"""

from __future__ import annotations

import argparse
import json
import os
import platform
import socket
import subprocess
import sys
import urllib.error
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

SCHEMA = "opengrc.posture/v1"
TOOL_VERSION = "0.1.0"

# A port is a weak signal: any process can listen on it. The signature only
# raises a candidate, and confidence records how weak the signal is.
PORT_SIGNATURES: dict[int, tuple[str, str, int]] = {
    11434: ("ollama", "Ollama", 85),
    3000: ("open-webui", "Open WebUI", 60),
    1234: ("lm-studio", "LM Studio", 60),
    8000: ("vllm", "vLLM", 55),
    8080: ("http-service", "HTTP service", 30),
    8443: ("https-service", "HTTPS service", 30),
    5432: ("postgresql", "PostgreSQL", 60),
    3306: ("mysql", "MySQL", 60),
    6379: ("redis", "Redis", 60),
    27017: ("mongodb", "MongoDB", 60),
    9000: ("portainer", "Portainer", 45),
}

# A data directory is a stronger signal than a port: it survives a stopped app.
PATH_SIGNATURES: tuple[tuple[str, str, str, int], ...] = (
    (".open-webui", "open-webui", "Open WebUI", 75),
    (".ollama", "ollama", "Ollama", 75),
    (".cache/huggingface", "huggingface", "Hugging Face cache", 55),
    (".cache/lm-studio", "lm-studio", "LM Studio", 60),
    ("/opt/open-webui", "open-webui", "Open WebUI", 70),
    ("/opt/ollama", "ollama", "Ollama", 70),
    ("/var/lib/grafana", "grafana", "Grafana", 65),
    ("/var/lib/prometheus", "prometheus", "Prometheus", 65),
    ("/var/lib/postgresql", "postgresql", "PostgreSQL", 60),
    ("/var/lib/mysql", "mysql", "MySQL", 60),
)

MODEL_EXTENSIONS = {".gguf", ".safetensors", ".onnx", ".pt", ".pth", ".ckpt"}


def _run(command: list[str], timeout: int = 5) -> str | None:
    """Run a read-only command; return stdout, or None when it did not run.

    None is deliberately distinct from "". An empty successful result means the
    collector ran and found nothing; None means the caller must record Unknown,
    not a clean zero.
    """
    try:
        result = subprocess.run(
            command,
            capture_output=True,
            text=True,
            timeout=timeout,
            check=False,
        )
    except (OSError, subprocess.SubprocessError):
        return None

    return result.stdout.strip() if result.returncode == 0 else None


def _http_json(url: str, timeout: float = 3.0) -> Any:
    try:
        with urllib.request.urlopen(url, timeout=timeout) as response:
            return json.loads(response.read().decode("utf-8", errors="replace"))
    except (OSError, ValueError, urllib.error.URLError):
        return None


def read_os_release(path: str = "/etc/os-release") -> dict[str, str]:
    values: dict[str, str] = {}

    try:
        content = Path(path).read_text(encoding="utf-8", errors="replace")
    except OSError:
        return values

    for line in content.splitlines():
        if "=" not in line:
            continue

        key, value = line.split("=", 1)
        values[key.strip()] = value.strip().strip('"')

    return values


def host_facts() -> dict[str, Any]:
    os_release = read_os_release()
    machine_id = ""

    try:
        machine_id = Path("/etc/machine-id").read_text(encoding="utf-8").strip()
    except OSError:
        pass

    return {
        "hostname": socket.gethostname(),
        "fqdn": socket.getfqdn(),
        "os": os_release.get("PRETTY_NAME") or platform.platform(),
        "osId": os_release.get("ID"),
        "osVersion": os_release.get("VERSION_ID"),
        "kernel": platform.release(),
        "architecture": platform.machine(),
        "machineId": machine_id or None,
    }


def parse_systemd_services(output: str) -> list[dict[str, Any]]:
    services: list[dict[str, Any]] = []

    for line in output.splitlines():
        parts = line.split(None, 4)

        if len(parts) < 4 or not parts[0].endswith(".service"):
            continue

        unit, load, active, sub = parts[:4]
        description = parts[4] if len(parts) > 4 else ""

        services.append({
            "unit": unit,
            "description": description,
            "load": load,
            "active": active,
            "sub": sub,
        })

    return services


def systemd_services() -> tuple[list[dict[str, Any]], dict[str, Any]]:
    output = _run([
        "systemctl", "list-units", "--type=service", "--state=running",
        "--no-legend", "--plain", "--no-pager",
    ])

    if output is None:
        return [], {"status": "error", "reason": "systemctl did not return a list"}

    services = parse_systemd_services(output)

    return services, {"status": "ok", "items": len(services)}


def parse_docker_containers(output: str) -> list[dict[str, Any]]:
    containers: list[dict[str, Any]] = []

    for line in output.splitlines():
        line = line.strip()

        if not line:
            continue

        try:
            data = json.loads(line)
        except ValueError:
            continue

        name = str(data.get("Names") or "").split(",")[0].strip()

        if not name:
            continue

        containers.append({
            "name": name,
            "image": data.get("Image"),
            "state": data.get("State"),
            "status": data.get("Status"),
            "ports": data.get("Ports"),
            "containerId": data.get("ID"),
        })

    return containers


def docker_containers() -> tuple[list[dict[str, Any]], dict[str, Any]]:
    if not Path("/var/run/docker.sock").exists():
        return [], {"status": "unavailable", "reason": "no docker socket"}

    output = _run(["docker", "ps", "--no-trunc", "--format", "{{json .}}"], timeout=8)

    if output is None:
        return [], {"status": "error", "reason": "docker ps failed"}

    containers = parse_docker_containers(output)

    return containers, {"status": "ok", "items": len(containers)}


def listening_ports() -> list[int]:
    ports: set[int] = set()

    for table in ("/proc/net/tcp", "/proc/net/tcp6"):
        try:
            lines = Path(table).read_text(encoding="utf-8").splitlines()[1:]
        except OSError:
            continue

        for line in lines:
            fields = line.split()

            if len(fields) < 4 or fields[3] != "0A":
                continue

            _, _, port_hex = fields[1].partition(":")
            try:
                ports.add(int(port_hex, 16))
            except ValueError:
                continue

    return sorted(ports)


def dpkg_packages(limit: int = 500) -> tuple[list[dict[str, str]], dict[str, Any]]:
    output = _run([
        "dpkg-query", "-W", "-f=${Package}\\t${Version}\\t${Architecture}\\n",
    ], timeout=10)

    if output is None:
        return [], {"status": "unavailable", "reason": "dpkg-query failed or is not present"}

    packages: list[dict[str, str]] = []

    for line in output.splitlines():
        parts = line.split("\t")

        if len(parts) < 2:
            continue

        packages.append({
            "name": parts[0],
            "version": parts[1],
            "architecture": parts[2] if len(parts) > 2 else "",
        })

        if len(packages) >= limit:
            break

    return packages, {"status": "ok", "items": len(packages)}


def ollama_runtime() -> tuple[dict[str, Any] | None, dict[str, Any]]:
    version = _http_json("http://127.0.0.1:11434/api/version")
    tags = _http_json("http://127.0.0.1:11434/api/tags")

    if version is None and tags is None:
        return None, {"status": "unavailable", "reason": "no response on 127.0.0.1:11434"}

    models: list[dict[str, Any]] = []

    for model in (tags or {}).get("models", []):
        name = str(model.get("name") or model.get("model") or "").strip()

        if not name:
            continue

        details = model.get("details") or {}
        models.append({
            "key": "ollama:" + name,
            "name": name,
            "runtime": "ollama",
            "runtimeVersion": (version or {}).get("version"),
            "format": "gguf",
            "digest": model.get("digest"),
            "sizeBytes": model.get("size"),
            "modifiedAt": model.get("modified_at"),
            "family": details.get("family"),
            "parameterSize": details.get("parameter_size"),
            "quantization": details.get("quantization_level"),
        })

    runtime = {
        "key": "ai-runtime:ollama",
        "name": "Ollama",
        "port": 11434,
        "version": (version or {}).get("version"),
        "modelCount": len(models),
        "models": models,
    }

    return runtime, {"status": "ok", "items": len(models)}


def model_files(roots: list[str], limit: int = 50) -> list[dict[str, Any]]:
    found: list[dict[str, Any]] = []
    seen: set[str] = set()
    roots_present = 0

    for root in roots:
        path = Path(root)

        if not path.exists():
            continue

        roots_present += 1

        try:
            candidates = path.rglob("*") if path.is_dir() else [path]
        except OSError:
            continue

        for item in candidates:
            if len(found) >= limit:
                return found, {"status": "ok", "items": len(found)}

            try:
                if not item.is_file() or item.suffix.lower() not in MODEL_EXTENSIONS:
                    continue

                stat = item.stat()
            except OSError:
                continue

            key = str(item.resolve())

            if key in seen:
                continue

            seen.add(key)
            found.append({
                "key": "file:" + key,
                "name": item.name,
                "path": key,
                "format": item.suffix.lower().lstrip("."),
                "sizeBytes": stat.st_size,
                "modifiedAt": datetime.fromtimestamp(stat.st_mtime, tz=timezone.utc).isoformat(),
            })

    if roots_present == 0:
        return found, {"status": "unavailable", "reason": "no model roots present"}

    return found, {"status": "ok", "items": len(found)}


def path_applications() -> list[dict[str, Any]]:
    candidates: list[dict[str, Any]] = []
    home = os.path.expanduser("~")
    checked: set[str] = set()

    for fragment, key, name, confidence in PATH_SIGNATURES:
        if fragment.startswith("/"):
            paths = [fragment]
        else:
            paths = [
                os.path.join(home, fragment),
                os.path.join("/root", fragment),
            ]

            home_dirs = Path("/home")

            if home_dirs.is_dir():
                try:
                    paths.extend(str(child / fragment) for child in home_dirs.iterdir() if child.is_dir())
                except OSError:
                    pass

        for candidate in paths:
            if candidate in checked:
                continue

            checked.add(candidate)

            if not Path(candidate).exists():
                continue

            candidates.append({
                "key": "app:" + key,
                "name": name,
                "kind": "data-directory",
                "confidence": confidence,
                "evidence": {"path": candidate},
            })

    return candidates


def _merge_application(
    applications: dict[str, dict[str, Any]],
    candidate: dict[str, Any],
) -> None:
    key = candidate["key"]
    existing = applications.get(key)

    if existing is None:
        applications[key] = candidate

        return

    existing["confidence"] = max(existing.get("confidence", 0), candidate.get("confidence", 0))
    existing["evidence"] = {**(existing.get("evidence") or {}), **(candidate.get("evidence") or {})}

    if not existing.get("status") and candidate.get("status"):
        existing["status"] = candidate["status"]


def build_applications(
    services: list[dict[str, Any]],
    containers: list[dict[str, Any]],
) -> list[dict[str, Any]]:
    applications: dict[str, dict[str, Any]] = {}

    for service in services:
        unit = service["unit"]
        key = "systemd:" + unit
        name = service.get("description") or unit.removesuffix(".service")
        applications[key] = {
            "key": key,
            "name": name,
            "kind": "systemd-service",
            "status": "running" if service.get("sub") == "running" else service.get("active"),
            "confidence": 80,
            "evidence": {"unit": unit, "description": service.get("description")},
        }

    for container in containers:
        key = "docker:" + container["name"]
        applications[key] = {
            "key": key,
            "name": container["name"],
            "kind": "docker-container",
            "status": container.get("state"),
            "confidence": 90,
            "evidence": {
                "image": container.get("image"),
                "containerId": container.get("containerId"),
                "ports": container.get("ports"),
            },
        }

    for port in listening_ports():
        signature = PORT_SIGNATURES.get(port)

        if signature is None:
            continue

        app_key, name, confidence = signature
        _merge_application(applications, {
            "key": "app:" + app_key,
            "name": name,
            "kind": "listening-port",
            "status": "listening",
            "confidence": confidence,
            "evidence": {"port": port},
        })

    for candidate in path_applications():
        _merge_application(applications, candidate)

    return sorted(applications.values(), key=lambda item: item["key"])


def build_inventory(args: argparse.Namespace) -> dict[str, Any]:
    host = host_facts()

    services, systemd_status = systemd_services()
    containers, docker_status = docker_containers()
    ports = listening_ports()
    ports_status = (
        {"status": "ok", "items": len(ports)}
        if Path("/proc/net/tcp").exists()
        else {"status": "unavailable", "reason": "no /proc/net/tcp"}
    )

    ollama, ollama_status = ollama_runtime()
    runtimes = [ollama] if ollama is not None else []
    models: list[dict[str, Any]] = []

    for runtime in runtimes:
        models.extend(runtime.pop("models", []))

    model_items, model_status = model_files(args.model_root, limit=args.max_model_files)
    models.extend(model_items)

    if args.no_packages:
        packages: list[dict[str, str]] = []
        package_status = {"status": "skipped", "reason": "--no-packages"}
    else:
        packages, package_status = dpkg_packages(limit=args.max_packages)

    software = {"packageCount": len(packages), "packages": packages}

    return {
        "schema": SCHEMA,
        "tool": {"name": "opengrc-posture", "version": TOOL_VERSION},
        "capturedAt": datetime.now(tz=timezone.utc).isoformat(),
        "asset": {
            "identifier": host["hostname"],
            "hostname": host["hostname"],
        },
        "host": host,
        "collection": {
            "systemd": systemd_status,
            "docker": docker_status,
            "ports": ports_status,
            "packages": package_status,
            "ollama": ollama_status,
            "modelFiles": model_status,
        },
        "applications": build_applications(services, containers),
        "aiRuntimes": runtimes,
        "aiModels": sorted(models, key=lambda item: item["key"]),
        "software": software,
    }


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Collect GRC posture facts for one host.")
    parser.add_argument("--output", help="Write JSON here instead of stdout")
    parser.add_argument("--pretty", action="store_true", help="Indent the JSON")
    parser.add_argument("--no-packages", action="store_true", help="Skip the package inventory")
    parser.add_argument("--max-packages", type=int, default=500)
    parser.add_argument("--max-model-files", type=int, default=50)
    parser.add_argument(
        "--model-root",
        action="append",
        default=None,
        help="Directory to search for model files (repeatable; defaults to common roots)",
    )
    args = parser.parse_args(argv)

    if args.model_root is None:
        args.model_root = [
            os.path.expanduser("~/.ollama/models"),
            "/usr/share/ollama/.ollama/models",
            os.path.expanduser("~/.cache/huggingface"),
        ]

    inventory = build_inventory(args)
    payload = json.dumps(inventory, indent=2 if args.pretty else None, sort_keys=True)

    if args.output:
        target = Path(args.output)
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(payload + "\n", encoding="utf-8")
    else:
        print(payload)

    return 0


if __name__ == "__main__":
    sys.exit(main())
