#!/usr/bin/env python3
"""Load the publication-safe OpenCyberRange metadata bundle into OpenMetadata.

The OpenCyberRange export is a static, manifest-hashed bundle. This loader is
stdlib-only, idempotent and metadata-only:

  * verifies every output file against manifest.json before any API call;
  * creates the OpenCyberRange classifications, tags and table custom
    properties;
  * creates the OpenCyberRange CustomDatabase service, the curriculum database,
    one schema per track and one table asset per lab;
  * optionally loads the data dictionary as table/column policy metadata;
  * imports the OpenCyberRange glossary;
  * never reads learner rows, flag values, answer keys or secrets.

The bot token is read from a file or environment variable and is never printed.

Usage:
    python3 load_ocr_metadata.py --bundle /path/to/openmetadata \
        --api https://openmetadata.swocts.com/api \
        --token-file /opt/openmetadata/secrets/opengrc-bot-token.txt

    python3 load_ocr_metadata.py --bundle ... --dry-run
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path
from typing import Any

SERVICE = "OpenCyberRange"
CURRICULUM_DATABASE = "curriculum"
PLATFORM_DATABASE = "platform"
DATA_DICTIONARY_SCHEMA = "data_dictionary"
GLOSSARY = "OpenCyberRangeGlossary"
DEFAULT_OWNER = "rob"
FLAG_PATTERN = re.compile(r"OCR\{[^}\n]*\}")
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
LEVELS = ("beginner", "intermediate", "advanced", "expert")


class LoaderError(RuntimeError):
    """A fatal bundle or API error."""


def canonical_json(value: Any) -> str:
    return json.dumps(value, ensure_ascii=False, separators=(",", ":"), sort_keys=True)


def sha256_bytes(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()


def load_json(path: Path) -> Any:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise LoaderError(f"Cannot read {path.name}: {exc}") from exc


def verify_bundle(directory: Path) -> tuple[dict[str, Any], dict[str, Any]]:
    manifest_path = directory / "manifest.json"
    if not manifest_path.is_file():
        raise LoaderError(f"manifest.json is missing from {directory}")

    manifest = load_json(manifest_path)

    if not isinstance(manifest, dict):
        raise LoaderError("manifest.json must be a JSON object")
    if manifest.get("schema_version") != "1.0":
        raise LoaderError(f"Unsupported bundle schema version: {manifest.get('schema_version')!r}")

    privacy = manifest.get("privacy") or {}
    for key in ("answerKeysExported", "learnerRecordsExported", "secretsExported"):
        if privacy.get(key) is not False:
            raise LoaderError(f"The bundle privacy guarantee {key} is not false")

    files = manifest.get("files")
    if not isinstance(files, dict) or not files:
        raise LoaderError("manifest.json has no output file inventory")

    payloads: dict[str, Any] = {}
    for name in REQUIRED_FILES:
        if name not in files:
            raise LoaderError(f"manifest.json does not list {name}")

    for name, expected in files.items():
        if not isinstance(expected, dict) or not isinstance(expected.get("sha256"), str):
            raise LoaderError(f"manifest entry for {name} is malformed")
        path = directory / name
        if not path.is_file():
            raise LoaderError(f"Bundle file is missing: {name}")
        raw = path.read_bytes()
        expected_bytes = expected.get("bytes")
        if isinstance(expected_bytes, int) and len(raw) != expected_bytes:
            raise LoaderError(
                f"Byte count mismatch for {name}: expected {expected_bytes}, got {len(raw)}"
            )
        actual_sha = sha256_bytes(raw)
        if actual_sha != expected["sha256"]:
            raise LoaderError(f"SHA-256 mismatch for {name}")

        text = raw.decode("utf-8")
        if FLAG_PATTERN.search(text):
            raise LoaderError(f"{name} contains an OCR{{...}} flag pattern")

        if name in REQUIRED_FILES:
            try:
                payloads[name] = json.loads(text)
            except json.JSONDecodeError as exc:
                raise LoaderError(f"{name} is not valid JSON: {exc}") from exc

    return manifest, payloads


class OpenMetadataClient:
    def __init__(self, api_url: str, token: str, timeout: int = 60) -> None:
        parsed = urllib.parse.urlparse(api_url)
        if parsed.scheme not in ("http", "https") or not parsed.netloc:
            raise LoaderError("The API URL must be http(s) with a host")
        self.api_url = api_url.rstrip("/")
        self.token = token
        self.timeout = timeout

    def request(
        self,
        method: str,
        path: str,
        body: Any | None = None,
        *,
        allow_404: bool = False,
    ) -> Any:
        url = self.api_url + path
        data = json.dumps(body, ensure_ascii=False).encode("utf-8") if body is not None else None
        headers = {
            "Authorization": "Bearer " + self.token,
            "Accept": "application/json",
        }
        if data is not None:
            headers["Content-Type"] = "application/json"

        last_error: Exception | None = None
        for attempt in range(4):
            req = urllib.request.Request(url, data=data, method=method, headers=headers)
            try:
                with urllib.request.urlopen(req, timeout=self.timeout) as response:
                    raw = response.read().decode("utf-8")
                    return json.loads(raw) if raw.strip() else {}
            except urllib.error.HTTPError as exc:
                detail = exc.read().decode("utf-8", errors="replace")[:1200]
                if exc.code == 404 and allow_404:
                    return None
                if exc.code in (429, 500, 502, 503, 504) and attempt < 3:
                    time.sleep(1.5 * (attempt + 1))
                    last_error = LoaderError(f"{method} {path} -> HTTP {exc.code}: {detail}")
                    continue
                raise LoaderError(f"{method} {path} -> HTTP {exc.code}: {detail}") from exc
            except urllib.error.URLError as exc:
                last_error = exc
                if attempt < 3:
                    time.sleep(1.5 * (attempt + 1))
                    continue
                raise LoaderError(f"{method} {path} failed: {exc}") from exc

        raise LoaderError(f"{method} {path} failed after retries: {last_error}")

    def get(self, path: str, *, allow_404: bool = True) -> Any:
        return self.request("GET", path, allow_404=allow_404)

    def post(self, path: str, body: Any) -> Any:
        return self.request("POST", path, body)

    def put(self, path: str, body: Any) -> Any:
        return self.request("PUT", path, body)


def quote(value: str) -> str:
    return urllib.parse.quote(value, safe="")


def ensure_classifications_and_tags(
    client: OpenMetadataClient,
    document: dict[str, Any],
    *,
    dry_run: bool,
) -> dict[str, int]:
    summary = {"classifications_created": 0, "classifications_existing": 0, "tags_created": 0, "tags_existing": 0}
    classifications = document.get("classifications") or []

    for classification in classifications:
        name = classification["name"]
        if dry_run:
            summary["classifications_existing"] += 1
            summary["tags_existing"] += len(classification.get("tags") or [])
            continue

        existing = client.get(f"/v1/classifications/name/{quote(name)}")
        if existing is None:
            client.post(
                "/v1/classifications",
                {
                    "name": name,
                    "description": classification.get("description") or name,
                    "mutuallyExclusive": bool(classification.get("mutuallyExclusive", False)),
                    "provider": "user",
                },
            )
            summary["classifications_created"] += 1
        else:
            summary["classifications_existing"] += 1

        for tag in classification.get("tags") or []:
            tag_name = tag["name"]
            fqn = f"{name}.{tag_name}"
            existing_tag = client.get(f"/v1/tags/name/{quote(fqn)}")
            if existing_tag is None:
                client.post(
                    "/v1/tags",
                    {
                        "name": tag_name,
                        "description": tag.get("description") or tag_name,
                        "classification": name,
                        "provider": "user",
                    },
                )
                summary["tags_created"] += 1
            else:
                summary["tags_existing"] += 1

    return summary


def ensure_custom_properties(
    client: OpenMetadataClient,
    entity_type: str,
    properties: list[dict[str, Any]],
    *,
    dry_run: bool,
) -> dict[str, int]:
    summary = {"created": 0, "existing": 0}
    if dry_run or not properties:
        summary["existing"] += len(properties)
        return summary

    entity = client.get(f"/v1/metadata/types/name/{quote(entity_type)}?fields=customProperties")
    if not isinstance(entity, dict) or not entity.get("id"):
        raise LoaderError(f"Cannot read metadata type {entity_type}")

    existing_names = {
        item.get("name")
        for item in (entity.get("customProperties") or [])
        if isinstance(item, dict)
    }

    field_types_raw = client.get("/v1/metadata/types?category=field&limit=1000")
    field_types = {
        item.get("name"): item.get("id")
        for item in (field_types_raw or {}).get("data", [])
        if isinstance(item, dict) and item.get("name") and item.get("id")
    }

    for prop in properties:
        name = prop["name"]
        if name in existing_names:
            summary["existing"] += 1
            continue

        prop_type = prop.get("type", "string")
        if prop_type == "boolean":
            field_type_name = "string"
        elif prop_type in ("string", "integer"):
            field_type_name = prop_type
        else:
            field_type_name = "string"

        type_id = field_types.get(field_type_name) or field_types.get("string")
        if not type_id:
            raise LoaderError(f"Cannot find field type {field_type_name}")

        client.put(
            f"/v1/metadata/types/{quote(str(entity['id']))}",
            {
                "name": name,
                "description": prop.get("description") or name,
                "propertyType": {"id": type_id, "type": "type"},
            },
        )
        summary["created"] += 1

    return summary


def bool_text(value: Any) -> str:
    return "true" if bool(value) else "false"


def json_text(value: Any) -> str:
    return json.dumps(value, ensure_ascii=False, separators=(",", ":"))


def custom_property_values_for_lab(lab: dict[str, Any]) -> dict[str, Any]:
    assessment = lab.get("assessment") or {}
    contract = lab.get("contract") or {}
    evidence = lab.get("evidenceNotebook") or {}
    flag = lab.get("flagPosture") or {}
    coverage = lab.get("coverage") or {}
    nice = lab.get("nice") or {}

    return {
        "slug": str(lab.get("name") or ""),
        "trackSlug": str((lab.get("track") or {}).get("slug") or ""),
        "difficulty": str(lab.get("difficulty") or ""),
        "estimatedTimeMinutes": int(lab.get("estimatedTimeMinutes") or 0),
        "owner": str(lab.get("owner") or ""),
        "contentVersion": str(lab.get("contentVersion") or ""),
        "reviewStatus": str(lab.get("reviewStatus") or ""),
        "contractReviewStatus": str(contract.get("reviewStatus") or ""),
        "evidencePolicy": str(evidence.get("decision") or evidence.get("required") or ""),
        "flagEffective": str(flag.get("effective") or ""),
        "flagRotationMode": str(flag.get("rotationMode") or ""),
        "flagRotationSound": bool_text(flag.get("rotationSound")),
        "hasManifest": bool_text(coverage.get("manifest")),
        "hasContract": bool_text(coverage.get("contract")),
        "hasWorkbook": bool_text(coverage.get("workbook")),
        "hasNiceMapping": bool_text(coverage.get("niceMapping")),
        "niceReviewStatus": str(nice.get("reviewStatus") or ""),
        "analystFindingRequired": bool_text(assessment.get("analystFindingRequired")),
        "hintCount": int(assessment.get("hintCount") or 0),
        "controlCount": len(lab.get("controls") or []),
        "competencyIds": json_text(contract.get("competencyIds") or []),
        "frameworks": json_text(lab.get("frameworkRefs") or lab.get("frameworks") or []),
        "mitreAttack": json_text(lab.get("mitreAttack") or []),
        "tools": json_text(lab.get("tools") or []),
        "prerequisites": json_text(lab.get("prerequisites") or []),
        "controls": json_text(lab.get("controls") or []),
    }


def tag_labels(tags: list[dict[str, Any]]) -> list[dict[str, Any]]:
    labels = []
    for item in tags:
        if not isinstance(item, dict):
            continue
        fqn = str(item.get("tagFQN") or "").strip()
        if not fqn or "." not in fqn:
            continue
        name = fqn.split(".")[-1]
        labels.append(
            {
                "tagFQN": fqn,
                "name": name,
                "displayName": str(item.get("label") or name),
                "source": "Classification",
                "labelType": "Manual",
                "state": "Confirmed",
            }
        )
    return labels


def lab_description(lab: dict[str, Any]) -> str:
    parts = [str(lab.get("description") or lab.get("displayName") or lab.get("name") or "").strip()]
    outcomes = lab.get("learningOutcomes") or []
    if outcomes:
        parts.append("Learning outcomes:\n" + "\n".join(f"- {outcome}" for outcome in outcomes))
    source_path = lab.get("sourcePath")
    if source_path:
        parts.append(f"Source: {source_path}")
    resource_id = lab.get("resourceId")
    if resource_id:
        parts.append(f"Resource ID: {resource_id}")
    return "\n\n".join(part for part in parts if part)


def ensure_owner(client: OpenMetadataClient, owner_name: str) -> dict[str, Any]:
    owner = client.get(f"/v1/users/name/{quote(owner_name)}", allow_404=True)
    if not isinstance(owner, dict) or not owner.get("id"):
        raise LoaderError(f"OpenMetadata user {owner_name!r} was not found")
    return {"id": owner["id"], "type": "user"}


def ensure_service(
    client: OpenMetadataClient,
    owner: dict[str, Any],
) -> dict[str, Any]:
    existing = client.get(f"/v1/services/databaseServices/name/{quote(SERVICE)}")
    if isinstance(existing, dict):
        return existing

    base = {
        "name": SERVICE,
        "displayName": SERVICE,
        "description": (
            "OpenCyberRange curriculum, lab, assessment, OpenGRC control and "
            "data-dictionary metadata export. Publication-safe metadata only; "
            "no live database connection."
        ),
        "serviceType": "CustomDatabase",
        "owners": [owner],
    }

    candidates = [
        base,
        {**base, "connection": {"config": {"type": "CustomDatabase"}}},
        {
            **base,
            "connection": {
                "config": {
                    "type": "CustomDatabase",
                    "sourcePythonClass": (
                        "metadata.ingestion.source.database.customdatabase.metadata.CustomDatabaseSource"
                    ),
                }
            },
        },
    ]

    last_error: LoaderError | None = None
    for body in candidates:
        try:
            created = client.post("/v1/services/databaseServices", body)
            if isinstance(created, dict):
                return created
        except LoaderError as exc:
            last_error = exc
            if "HTTP 400" not in str(exc) and "HTTP 422" not in str(exc):
                raise

    raise LoaderError(f"Could not create service {SERVICE}: {last_error}")


def ensure_database(
    client: OpenMetadataClient,
    name: str,
    description: str,
    owner: dict[str, Any],
) -> dict[str, Any]:
    fqn = f"{SERVICE}.{name}"
    existing = client.get(f"/v1/databases/name/{quote(fqn)}")
    if isinstance(existing, dict):
        return existing

    created = client.post(
        "/v1/databases",
        {
            "name": name,
            "displayName": name,
            "description": description,
            "service": SERVICE,
            "owners": [owner],
        },
    )
    if not isinstance(created, dict):
        raise LoaderError(f"Could not create database {name}")
    return created


def ensure_schema(
    client: OpenMetadataClient,
    database_fqn: str,
    name: str,
    display_name: str,
    description: str,
    owner: dict[str, Any],
) -> dict[str, Any]:
    fqn = f"{database_fqn}.{name}"
    existing = client.get(f"/v1/databaseSchemas/name/{quote(fqn)}")
    if isinstance(existing, dict):
        return existing

    created = client.post(
        "/v1/databaseSchemas",
        {
            "name": name,
            "displayName": display_name,
            "description": description,
            "database": database_fqn,
            "owners": [owner],
        },
    )
    if not isinstance(created, dict):
        raise LoaderError(f"Could not create schema {fqn}")
    return created


def build_lab_tables(
    labs: list[dict[str, Any]],
    schema_fqn: str,
    owner: dict[str, Any],
) -> list[dict[str, Any]]:
    tables = []
    for lab in labs:
        track_slug = str((lab.get("track") or {}).get("slug") or "")
        if not track_slug:
            raise LoaderError(f"Lab {lab.get('name')!r} has no track slug")
        source_hash = sha256_bytes(canonical_json(lab).encode("utf-8"))[:32]
        tables.append(
            {
                "name": lab["name"],
                "displayName": lab.get("displayName") or lab["name"],
                "description": lab_description(lab),
                "tableType": "Regular",
                "columns": [
                    {
                        "name": "resource_id",
                        "dataType": "STRING",
                        "dataLength": 128,
                        "description": "Stable OpenCyberRange resource identifier.",
                    }
                ],
                "databaseSchema": f"{schema_fqn}.{track_slug}",
                "owners": [owner],
                "tags": tag_labels(lab.get("tags") or []),
                "extension": custom_property_values_for_lab(lab),
                "sourceHash": source_hash,
            }
        )
    return tables


def build_data_dictionary_tables(
    document: dict[str, Any],
    schema_fqn: str,
    owner: dict[str, Any],
) -> list[dict[str, Any]]:
    section_by_field = {
        str(field.get("field")): str(field.get("section") or "")
        for field in (document.get("fields") or [])
        if isinstance(field, dict) and field.get("field")
    }
    tables = []
    for table in document.get("tables") or []:
        if not isinstance(table, dict) or not table.get("name"):
            continue
        columns = []
        for raw_column in table.get("columns") or []:
            if not isinstance(raw_column, dict) or not raw_column.get("name"):
                continue
            classification = str(raw_column.get("classification") or "").lower()
            tags = []
            classification_tag = {
                "public": "Classification.Public",
                "internal": "Classification.Internal",
                "confidential": "Classification.Confidential",
                "restricted": "Classification.Restricted",
            }.get(classification)
            if classification_tag:
                name = classification_tag.split(".")[-1]
                tags.append(
                    {
                        "tagFQN": classification_tag,
                        "name": name,
                        "displayName": name,
                        "source": "Classification",
                        "labelType": "Manual",
                        "state": "Confirmed",
                    }
                )
            for key, tag_name in (
                ("containsPii", "ContainsPII"),
                ("containsSecrets", "ContainsSecrets"),
                ("publicationSafe", "PublicationSafe"),
            ):
                if raw_column.get(key) is True:
                    tags.append(
                        {
                            "tagFQN": f"ContentFlags.{tag_name}",
                            "name": tag_name,
                            "displayName": tag_name,
                            "source": "Classification",
                            "labelType": "Manual",
                            "state": "Confirmed",
                        }
                    )

            description = str(raw_column.get("description") or raw_column.get("purpose") or "").strip()
            purpose = str(raw_column.get("purpose") or "").strip()
            if purpose and description and purpose not in description:
                description = f"{description}\nPurpose: {purpose}"

            columns.append(
                {
                    "name": raw_column["name"],
                    "dataType": "STRING",
                    "dataLength": 512,
                    "description": description or raw_column["name"],
                    "tags": tags,
                    "extension": {
                        "section": section_by_field.get(str(raw_column.get("field") or ""), ""),
                        "field": str(raw_column.get("field") or ""),
                        "table": str(raw_column.get("table") or table["name"]),
                        "authority": str(raw_column.get("authority") or ""),
                        "retention": str(raw_column.get("retention") or ""),
                        "access": str(raw_column.get("access") or ""),
                        "exports": str(raw_column.get("exports") or ""),
                        "onDeletion": str(raw_column.get("onDeletion") or ""),
                        "classification": classification,
                        "containsPii": bool_text(raw_column.get("containsPii")),
                        "containsSecrets": bool_text(raw_column.get("containsSecrets")),
                        "publicationSafe": bool_text(raw_column.get("publicationSafe")),
                    },
                }
            )

        if not columns:
            continue

        tables.append(
            {
                "name": table["name"],
                "displayName": table["name"],
                "description": (
                    f"OpenCyberRange platform data-dictionary metadata for table {table['name']}. "
                    "Reviewed policy fields are stored on each column plus derived triage indicators."
                ),
                "tableType": "Regular",
                "columns": columns,
                "databaseSchema": schema_fqn,
                "owners": [owner],
                "extension": {},
                "sourceHash": sha256_bytes(canonical_json(table).encode("utf-8"))[:32],
            }
        )
    return tables


def upsert_tables(
    client: OpenMetadataClient,
    tables: list[dict[str, Any]],
    *,
    batch_size: int = 25,
) -> int:
    written = 0
    for start in range(0, len(tables), batch_size):
        batch = tables[start : start + batch_size]
        result = client.put("/v1/tables/bulk", batch)
        if isinstance(result, dict):
            for key in ("failed", "errors"):
                value = result.get(key)
                if isinstance(value, list) and value:
                    raise LoaderError(f"Bulk table upsert reported failures: {str(value)[:800]}")
                if isinstance(value, int) and value > 0:
                    raise LoaderError(f"Bulk table upsert reported {value} failures")
        written += len(batch)
        print(f"  tables: {written}/{len(tables)}", flush=True)
    return written


def list_tables(client: OpenMetadataClient, service: str, *, page_size: int = 500) -> list[dict[str, Any]]:
    rows: list[dict[str, Any]] = []
    after: str | None = None
    while True:
        query = f"service={quote(service)}&limit={page_size}"
        if after:
            query += f"&after={quote(after)}"
        response = client.get(f"/v1/tables?{query}", allow_404=False)
        if not isinstance(response, dict):
            raise LoaderError("OpenMetadata returned a non-object table list")
        rows.extend(item for item in response.get("data") or [] if isinstance(item, dict))
        paging = response.get("paging") or {}
        after = paging.get("after") if isinstance(paging.get("after"), str) and paging.get("after") else None
        if not after:
            break
    return rows


def load_prerequisite_lineage(
    client: OpenMetadataClient,
    relations_document: dict[str, Any],
) -> dict[str, int]:
    """Load lab-to-lab prerequisite edges; non-table assets are not created."""
    tables = list_tables(client, SERVICE)
    lab_ids: dict[str, str] = {}
    for table in tables:
        fqn = str(table.get("fullyQualifiedName") or "")
        parts = fqn.split(".")
        if len(parts) != 4 or parts[0] != SERVICE or parts[1] != CURRICULUM_DATABASE:
            continue
        if isinstance(table.get("id"), str) and table.get("name"):
            lab_ids[str(table["name"])] = str(table["id"])

    relations = [
        item for item in (relations_document.get("relations") or [])
        if isinstance(item, dict) and item.get("type") == "HAS_PREREQUISITE"
    ]
    total = 0
    written = 0
    skipped = 0
    for relation in relations:
        source = str(relation.get("from") or "")
        target = str(relation.get("to") or "")
        if not source.startswith("lab:") or not target.startswith("lab:"):
            skipped += 1
            continue
        source_slug = source[4:]
        target_slug = target[4:]
        if source_slug == target_slug:
            skipped += 1
            continue
        source_id = lab_ids.get(source_slug)
        target_id = lab_ids.get(target_slug)
        if not source_id or not target_id:
            skipped += 1
            continue
        total += 1
        # Lineage flows from the prerequisite lesson to the next lesson.
        client.put(
            "/v1/lineage",
            {
                "edge": {
                    "fromEntity": {"id": target_id, "type": "table"},
                    "toEntity": {"id": source_id, "type": "table"},
                    "description": f"OpenCyberRange prerequisite: {target_slug} before {source_slug}",
                    "lineageDetails": {"source": "Manual"},
                }
            },
        )
        written += 1
        if written % 50 == 0:
            print(f"  prerequisite lineage: {written}/{total}", flush=True)
    return {"relations": len(relations), "written": written, "skipped": skipped}


def ensure_glossary(
    client: OpenMetadataClient,
    glossary: dict[str, Any],
    owner: dict[str, Any],
) -> dict[str, Any]:
    existing = client.get(f"/v1/glossaries/name/{quote(GLOSSARY)}")
    if isinstance(existing, dict):
        return existing

    created = client.post(
        "/v1/glossaries",
        {
            "name": GLOSSARY,
            "displayName": "OpenCyberRange Glossary",
            "description": glossary.get("description") or "OpenCyberRange curriculum glossary",
            "owners": [owner],
        },
    )
    if not isinstance(created, dict):
        raise LoaderError(f"Could not create glossary {GLOSSARY}")
    return created


def build_glossary_terms(glossary: dict[str, Any]) -> list[dict[str, Any]]:
    raw_terms = glossary.get("terms") or []
    terms = [term for term in raw_terms if isinstance(term, dict) and term.get("fqn") and term.get("name")]
    known_fqns = {term["fqn"] for term in terms}

    placeholders: dict[str, dict[str, Any]] = {}
    for term in terms:
        parts = term["fqn"].split(".")
        if len(parts) > 2:
            # The direct parent of a term is everything before its own name.
            parent_fqn = ".".join(parts[:-1])
            if parent_fqn not in known_fqns and parent_fqn not in placeholders:
                placeholders[parent_fqn] = {
                    "fqn": parent_fqn,
                    "name": parent_fqn.split(".")[-1],
                    "displayName": parent_fqn.split(".")[-1],
                    "description": "OpenCyberRange glossary category.",
                }

    combined = list(placeholders.values()) + terms
    combined.sort(key=lambda item: (len(item["fqn"].split(".")), item["fqn"]))

    # OpenMetadata requires glossary term names to be unique across the whole
    # glossary, unlike the bundle's FQN hierarchy where e.g. Track.ai and the
    # top-level AI framework can both exist. Disambiguate only on collision.
    used_names: set[str] = set()
    requests = []
    for term in combined:
        fqn = term["fqn"]
        parts = fqn.split(".")
        parent = ".".join(parts[:-1]) if len(parts) > 2 else None
        name = str(term["name"])
        unique_name = name
        if unique_name.lower() in used_names:
            suffix = re.sub(r"[^a-z0-9]+", "-", str(term.get("termType") or "term").lower()).strip("-")
            candidate = f"{name}-{suffix or 'term'}"
            counter = 2
            while candidate.lower() in used_names:
                candidate = f"{name}-{suffix or 'term'}-{counter}"
                counter += 1
            unique_name = candidate
        used_names.add(unique_name.lower())

        description = term.get("description") or term.get("displayName") or name
        if term.get("source"):
            description = f"{description}\n\nSource: {term['source']}"
        if unique_name != name:
            description = (
                f"{description}\n\nOpenMetadata name disambiguated from bundle term "
                f"{fqn} because glossary term names must be unique."
            )

        request = {
            "glossary": GLOSSARY,
            "name": unique_name,
            "displayName": term.get("displayName") or name,
            "description": description,
        }
        if parent:
            request["parent"] = parent
        requests.append(request)

    return requests


def parse_bulk_outcome(response: Any) -> tuple[int, int, int, list[str]]:
    if isinstance(response, dict):
        def count(value: Any) -> int | None:
            if isinstance(value, int):
                return value
            if isinstance(value, list):
                return len(value)
            if isinstance(value, dict):
                for key in ("count", "total"):
                    if isinstance(value.get(key), int):
                        return value[key]
            return None

        created = count(response.get("createdCount"))
        skipped = count(response.get("skippedCount"))
        failed = count(response.get("failedCount"))
        if created is None:
            created = count(response.get("created"))
        if skipped is None:
            skipped = count(response.get("skipped"))
        if failed is None:
            failed = count(response.get("failed"))
        errors = []
        for item in response.get("results") or []:
            if isinstance(item, dict) and item.get("status") == "failed":
                errors.append(
                    f"{item.get('fullyQualifiedName') or item.get('name')}: "
                    f"{item.get('reason') or ''} {item.get('message') or ''}".strip()
                )
        if created is not None or skipped is not None or failed is not None:
            return created or 0, skipped or 0, failed or 0, errors[:5]
    if isinstance(response, list):
        return len(response), 0, 0, []
    return 0, 0, 0, []


def import_glossary_terms(
    client: OpenMetadataClient,
    glossary_document: dict[str, Any],
    *,
    batch_size: int = 100,
) -> dict[str, int]:
    requests = build_glossary_terms(glossary_document)
    created = skipped = failed = 0
    failures: list[str] = []

    # Group by depth so parent terms exist before children.
    for depth in sorted({len((req.get("parent") or "").split(".")) for req in requests}):
        batch = [
            req
            for req in requests
            if len((req.get("parent") or "").split(".")) == depth
        ]
        for start in range(0, len(batch), batch_size):
            chunk = batch[start : start + batch_size]
            response = client.post("/v1/glossaryTerms/createMany?onConflict=skip", chunk)
            c, s, f, errors = parse_bulk_outcome(response)
            created += c
            skipped += s
            failed += f
            failures.extend(errors)
            print(
                f"  glossary terms: {created + skipped + failed}/{len(requests)} "
                f"(created={created}, skipped={skipped}, failed={failed})",
                flush=True,
            )
    if failed > 0:
        raise LoaderError(
            f"Glossary term creation reported {failed} failure(s): "
            + "; ".join(failures[:3] or ["no detail returned"])
        )
    return {"terms": len(requests), "created": created, "skipped": skipped, "failed": failed}


def verify_counts(client: OpenMetadataClient) -> dict[str, Any]:
    result: dict[str, Any] = {}
    for label, path in (
        ("tables", f"/v1/tables?service={quote(SERVICE)}&limit=1000"),
        ("classifications", "/v1/classifications?limit=1000"),
    ):
        try:
            response = client.get(path, allow_404=False)
            if isinstance(response, dict):
                paging = response.get("paging") or {}
                result[label] = paging.get("total", len(response.get("data") or []))
        except LoaderError as exc:
            result[label] = f"unavailable: {exc}"

    try:
        glossary = client.get(f"/v1/glossaries/name/{quote(GLOSSARY)}", allow_404=False)
        if isinstance(glossary, dict) and glossary.get("id"):
            response = client.get(
                f"/v1/glossaryTerms?glossary={quote(str(glossary['id']))}&limit=1000",
                allow_404=False,
            )
            if isinstance(response, dict):
                paging = response.get("paging") or {}
                result["glossaryTerms"] = paging.get("total", len(response.get("data") or []))
    except LoaderError as exc:
        result["glossaryTerms"] = f"unavailable: {exc}"

    return result


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Load OpenCyberRange metadata bundle into OpenMetadata")
    parser.add_argument("--bundle", required=True, help="Directory containing manifest.json and the bundle files")
    parser.add_argument("--api", default="https://openmetadata.swocts.com/api", help="OpenMetadata API base URL")
    parser.add_argument("--token-file", help="Path to a file containing the OpenMetadata bot JWT")
    parser.add_argument("--token-env", default="OPENMETADATA_TOKEN", help="Environment variable holding the bot JWT")
    parser.add_argument("--owner", default=DEFAULT_OWNER, help="OpenMetadata username that owns imported assets")
    parser.add_argument("--dry-run", action="store_true", help="Verify the bundle and print the plan; no API calls")
    parser.add_argument("--skip-data-dictionary", action="store_true", help="Do not load data-dictionary tables")
    parser.add_argument("--skip-glossary", action="store_true", help="Do not load glossary terms")
    parser.add_argument(
        "--include-lineage",
        action="store_true",
        help="Load lab-to-lab prerequisite lineage from relations.json (no non-table assets)",
    )
    parser.add_argument("--verify", action="store_true", help="Query counts after loading")
    args = parser.parse_args(argv)

    bundle_dir = Path(args.bundle).resolve()
    if not bundle_dir.is_dir():
        print(f"ERROR: bundle directory not found: {bundle_dir}", file=sys.stderr)
        return 1

    try:
        manifest, payloads = verify_bundle(bundle_dir)
    except LoaderError as exc:
        print(f"ERROR: bundle verification failed: {exc}", file=sys.stderr)
        return 1

    labs = payloads["labs.json"].get("labs") or []
    classifications = payloads["classifications.json"]
    data_dictionary = payloads["data-dictionary.json"]
    glossary = payloads["glossary.json"].get("glossary") or {}
    summary = payloads["summary.json"]
    expected_labs = int(summary.get("labs") or 0)
    if expected_labs != len(labs):
        print(f"ERROR: labs.json has {len(labs)} labs but summary.json says {expected_labs}", file=sys.stderr)
        return 1

    tracks = sorted({str((lab.get("track") or {}).get("slug") or "") for lab in labs if (lab.get("track") or {}).get("slug")})
    data_tables = data_dictionary.get("tables") or []
    glossary_terms = build_glossary_terms(glossary)

    plan = {
        "bundle": manifest.get("bundle"),
        "release": (manifest.get("product") or {}).get("release"),
        "labs": len(labs),
        "tracks": len(tracks),
        "dataDictionaryTables": 0 if args.skip_data_dictionary else len(data_tables),
        "glossaryTerms": 0 if args.skip_glossary else len(glossary_terms),
        "classifications": len(classifications.get("classifications") or []),
        "customProperties": sum(
            len(value)
            for key, value in (classifications.get("customProperties") or {}).items()
            if key in (("lab",) if args.skip_data_dictionary else ("lab", "data_dictionary_field"))
        ),
    }

    if args.dry_run:
        print(json.dumps({"dry_run": True, "verified": True, "plan": plan}, indent=2))
        return 0

    token = os.environ.get(args.token_env, "").strip()
    if args.token_file:
        try:
            token = Path(args.token_file).read_text(encoding="utf-8").strip()
        except OSError as exc:
            print(f"ERROR: cannot read token file: {exc}", file=sys.stderr)
            return 1
    if not token:
        print("ERROR: no OpenMetadata bot token supplied", file=sys.stderr)
        return 1

    try:
        client = OpenMetadataClient(args.api, token)
        owner = ensure_owner(client, args.owner)

        print("classifications and tags", flush=True)
        cls_summary = ensure_classifications_and_tags(client, classifications, dry_run=False)

        custom_props = classifications.get("customProperties") or {}
        print("custom properties", flush=True)
        prop_summary = {
            "lab": ensure_custom_properties(
                client, "table", custom_props.get("lab") or [], dry_run=False
            )
        }
        if not args.skip_data_dictionary:
            prop_summary["data_dictionary_field"] = ensure_custom_properties(
                client,
                "tableColumn",
                custom_props.get("data_dictionary_field") or [],
                dry_run=False,
            )

        print("service, databases and schemas", flush=True)
        ensure_service(client, owner)
        curriculum = ensure_database(
            client,
            CURRICULUM_DATABASE,
            "OpenCyberRange curriculum, lab, assessment and control metadata.",
            owner,
        )
        curriculum_fqn = curriculum.get("fullyQualifiedName") or f"{SERVICE}.{CURRICULUM_DATABASE}"
        for track in tracks:
            display = track
            for item in summary.get("byTrack") or []:
                if item.get("slug") == track:
                    display = str(item.get("displayName") or track)
                    break
            ensure_schema(
                client,
                curriculum_fqn,
                track,
                display,
                f"OpenCyberRange curriculum track: {display}.",
                owner,
            )

        print("lab tables", flush=True)
        lab_tables = build_lab_tables(labs, curriculum_fqn, owner)
        lab_written = upsert_tables(client, lab_tables, batch_size=25)

        data_written = 0
        if not args.skip_data_dictionary:
            platform = ensure_database(
                client,
                PLATFORM_DATABASE,
                "OpenCyberRange platform data-dictionary metadata (no live database connection).",
                owner,
            )
            platform_fqn = platform.get("fullyQualifiedName") or f"{SERVICE}.{PLATFORM_DATABASE}"
            ensure_schema(
                client,
                platform_fqn,
                DATA_DICTIONARY_SCHEMA,
                "Data dictionary",
                "Reviewed OpenCyberRange platform data-dictionary tables and column policy metadata.",
                owner,
            )
            data_schema_fqn = f"{platform_fqn}.{DATA_DICTIONARY_SCHEMA}"
            print("data dictionary tables", flush=True)
            data_tables_payload = build_data_dictionary_tables(data_dictionary, data_schema_fqn, owner)
            data_written = upsert_tables(client, data_tables_payload, batch_size=20)

        glossary_summary: dict[str, int] = {"terms": 0, "created": 0, "skipped": 0, "failed": 0}
        if not args.skip_glossary:
            print("glossary", flush=True)
            ensure_glossary(client, glossary, owner)
            glossary_summary = import_glossary_terms(client, glossary)

        lineage_summary: dict[str, int] = {"relations": 0, "written": 0, "skipped": 0}
        if args.include_lineage:
            print("prerequisite lineage", flush=True)
            lineage_summary = load_prerequisite_lineage(client, payloads["relations.json"])

        result = {
            "service": SERVICE,
            "release": (manifest.get("product") or {}).get("release"),
            "owner": args.owner,
            "labs": len(lab_tables),
            "labs_written": lab_written,
            "data_dictionary_tables": len(data_tables) if not args.skip_data_dictionary else 0,
            "data_dictionary_written": data_written,
            "classified": cls_summary,
            "custom_properties": prop_summary,
            "glossary": glossary_summary,
            "lineage": lineage_summary,
        }
        if args.verify:
            result["verify"] = verify_counts(client)
        print(json.dumps(result, indent=2))
        return 0
    except LoaderError as exc:
        print(f"ERROR: {exc}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    raise SystemExit(main())
