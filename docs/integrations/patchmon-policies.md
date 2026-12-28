# PatchMon patch policies

PatchMon stores patch policies, assignments and host exclusions in its internal
API. Its scoped Integration API (`/api/v1/api`) is host-only and does not expose
patch policies. OpenGRC therefore reads policies through PatchMon's internal API
with a dedicated **read-only PatchMon user**:

1. Create a local PatchMon user (role `readonly`) for OpenGRC, for example
   `opengrc-reader`. Store its password in OpenBao under
   `secret/opengrc/patchmon-api` together with the existing API credential.
2. On the OpenGRC **Evidence sources** page, edit the PatchMon source and turn
   on **Collect patch policies**. Enter the policy reader username and password.
   The host collection keeps using the existing PatchMon API credential.
3. Run the source connection test or `php artisan opengrc:evidence:collect
   --source=<id>`.

The connector logs in with `POST /api/v1/auth/login`, receives a short-lived
session token, and performs only GET requests afterwards:

- `GET /api/v1/patching/policies`
- `GET /api/v1/patching/policies/{id}` (assignments and exclusions)
- `GET /api/v1/host-groups` (map group ids to names)

It emits one `patch-policy` evidence record per collection:

- `policyCount`, `assignedPolicies`, `unassignedPolicies`, `exclusionCount`
- `policies[]` with name, description, delay type, delay minutes, fixed time,
  timezone, assignment targets (with host/group names where resolvable) and
  host exclusions (name/hostname when returned by PatchMon)

Status is `Effective` when every policy has at least one assignment, `Failed`
when a policy has no assignment, and `Unknown` when no policies exist or the
read fails. The evidence is immutable and uses the newest policy `updated_at` as
its collection time, so repeated hourly runs deduplicate until a policy changes.

## Permissions and security

- The policy reader only needs PatchMon's `readonly` role; it cannot change
  hosts, policies or settings.
- The session token is kept in memory for one collection run and is never
  logged or written to evidence.
- The login POST is the narrow authentication exception in `ReadOnlyHttp`;
  every other request is GET/HEAD with redirects disabled and TLS verification
  on.
- Passwords are encrypted in the source configuration and never re-hydrated
  into the edit form. A blank password field preserves the stored value.

## Validation rules

Use a rule on the `patch-policy` evidence type, for example:

```json
{
  "match": { "evidence_type": "patch-policy" },
  "assert": [
    { "path": "policyCount", "op": "gt", "value": 0 },
    { "path": "unassignedPolicies", "op": "eq", "value": 0 }
  ]
}
```

Because a policy can be assigned later, the rule opens a finding when no policy
exists or a policy has no assignments and resolves it when corrected.
