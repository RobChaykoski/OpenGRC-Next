# Patch verification evidence (ARTEX)

ARTEX runs authorized verification tasks against internal services after a
patch or remediation. Its verifier wrapper pushes a hash-verified
`patch-verification` snapshot to OpenGRC. OpenGRC stores what was observed and a
validation rule decides whether the remediation passed; the producer never sets
the control outcome.

The producer/verifier implementation lives in the Dashy repository at
`integrations/artex-opengrc/`.

## Provisioning

Create a dedicated viewer account and mint a client-bound token:

```bash
php artisan opengrc:create-user artex-verifier@swocts.local '<password>' --role=viewer
php artisan opengrc:token:create artex-verifier@swocts.local \
  --name=artex-patch-verification \
  --client=artex \
  --ability=evidence.write
```

The token is printed once. `--client` is the tenant binding and the source name
is `Patch verification: <client>`.

## Request

```http
POST /api/v1/evidence
Authorization: Bearer <token>
Content-Type: application/json
Accept: application/json

{
  "id": "artex-pv-rccms-reporting",
  "sha256": "<sha256 of the evidence object>",
  "evidenceType": "patch-verification",
  "capturedAt": "2026-12-28T22:00:00Z",
  "assetIdentifier": "rccms-reporting",
  "controlIdentifier": "SI-2",
  "evidence": {
    "schema": "artex.patch-verification/v1",
    "target": {
      "name": "rccms-reporting",
      "url": "http://172.16.16.88:8092"
    },
    "task": {
      "id": "42",
      "status": "done",
      "completed": true
    },
    "findings": {
      "total": 0,
      "blocking": 0,
      "critical": 0,
      "high": 0,
      "medium": 0,
      "low": 0,
      "fixed": 0,
      "falsePositive": 0
    },
    "findingsDetail": [],
    "verdict": "passed",
    "verifiedAt": "2026-12-28T22:00:00Z"
  }
}
```

`sha256` is the canonical JSON of `evidence`: recursively key-sorted, compact
separators, UTF-8, unescaped slashes. It is the same hash rule as the other
external evidence types. Keep `id` stable per internal service (`artex-pv-<service>`)
so each new verification with a later `capturedAt` supersedes the previous
snapshot; a replay of the identical payload hash returns the original record.

| Field | Meaning |
|---|---|
| `target.name` / `target.url` | Internal service under verification |
| `task.id` | ARTEX task id used as the evidence lineage reference |
| `task.status` | ARTEX terminal status: `done`, `failed` or `timeout` |
| `task.completed` | True only for a `done` task with a usable result |
| `findings.blocking` | Findings not yet resolved (`pending`, `in_progress`, `confirmed`, `risk_accepted`, `ignored`) |
| `findings.critical` ... `low` | Severity counts across open/confirmed findings |
| `findings.fixed` / `falsePositive` | Resolved dispositions |
| `findingsDetail` | Per-finding metadata and evidence hashes; no raw evidence or reports |
| `verdict` | `passed`, `failed` or `inconclusive` computed by the verifier |

A `passed` verdict requires a completed task and zero blocking findings. A task
that fails, times out or cannot produce a usable result is `inconclusive` and
must not satisfy a rule.

## Validation rule

The record is stored as `unknown`. An example rule for NIST 800-53 SI-2:

```json
{
  "match": { "evidence_type": "patch-verification" },
  "assert": [
    { "path": "verdict", "op": "eq", "value": "passed" },
    { "path": "task.completed", "op": "eq", "value": true },
    { "path": "findings.blocking", "op": "eq", "value": 0 },
    { "path": "findings.critical", "op": "eq", "value": 0 },
    { "path": "findings.high", "op": "eq", "value": 0 },
    { "path": "evidenceAgeDays", "op": "lt", "value": 7 }
  ]
}
```

`evidenceAgeDays` is computed by OpenGRC from `capturedAt` at validation time.
The record contents are append-only; post a new snapshot after a re-test instead
of editing a previous one.
