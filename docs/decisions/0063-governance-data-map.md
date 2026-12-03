# 0063 - The governance data map is a relational read model rendered with Cytoscape

- Status: accepted
- Date: 2026-12-03

## Context

OpenGRC is adding a data map: data assets linked to the systems that host them,
the people and vendors that use or receive them, the controls that protect them,
the risks that affect them, and the frameworks those controls satisfy. Users need
to explore that neighbourhood and, later, see data flows and exposure overlays.

Three problems are often conflated: where the graph is stored, how it is queried,
and how it is drawn. Picking a visualisation library as the storage model is the
usual failure. OpenGRC already has relational authority for every object involved
(Assets, Applications, Vendors, Controls, Implementations, Risks, Standards,
Evidence) and a MySQL/PostgreSQL/SQLite deployment target.

ADR 0058 already covers **network-flow telemetry**. That graph is observed
traffic, is optional and profile-gated, and may use a separate streaming graph
store. This decision covers the **governance graph**: declared relationships
between governed objects. They share a renderer and an envelope, not a store.

## Decision

### 1. Typed relational tables remain the system of record

No graph database is added for the governance map. Relationships live in typed
tables (`data_asset_vendor`, `data_asset_implementation`, `data_asset_risk`,
`application_asset`, and the existing control links). A read-model projector
composes them into nodes and edges at query time.

A materialised `graph_edges` cache may be added later if traversal becomes a
measured bottleneck. It is a cache, rebuildable from the typed tables, never the
authority. This preserves foreign keys, migrations, joins and the SQLite test
path.

### 2. The API returns a bounded subgraph, not the graph

`GET /app/data-map/subgraph?node=...&depth=2` returns:

```json
{
  "nodes": [{"id": "data_asset:12", "type": "data_asset", "label": "Customer DB", "risk": {"index": 88, "band": "critical"}}],
  "edges": [{"id": "e:...", "source": "...", "target": "...", "relation": "STORES", "provenance": "declared", "source_ref": "...", "last_seen": "..."}],
  "truncated": false,
  "limits": {"depth": 2, "nodes": 500, "edges": 1000}
}
```

- Depth is capped (default 2, maximum 3). Node and edge counts are capped.
- `truncated` is explicit; the UI must say the map is incomplete rather than
  imply it is the whole estate.
- IDs are stable and typed (`data_asset:12`), never array positions.
- Traversal is server-side. Depth-limited iterative queries or a recursive CTE
  are acceptable; the endpoint, not the browser, decides what is reachable.

### 3. Authorization is applied before serialisation

The page uses the app panel's access rule, and every node type in the first view
is covered by the panel policy. Before a node type with record-level restrictions
(for example audit-portal or vendor-portal records) is added, the projector must
apply the per-record policy and drop the node and its edges. The browser never
receives a node it may not open, even as a hidden element or an edge label.

### 4. Every edge carries provenance and a relation

An edge is not decoration. It records:

| Field | Meaning |
|---|---|
| `relation` | `STORES`, `HOSTS`, `USES`, `SHARES_WITH`, `PROTECTS`, `IMPACTS`, `SATISFIES`, `EVIDENCED_BY` |
| `provenance` | `declared`, `observed`, or `inferred` |
| `source_ref` | The row or connector that asserts the edge |
| `first_seen`, `last_seen` | Validity window |
| `confidence` | Only for `inferred`; absent otherwise |

An edge without a source is not rendered. Unresolved endpoints are `unknown`, not
guessed. Declared and observed edges are visually distinct and are never merged
into one line without saying so.

### 5. Cytoscape.js is the renderer

Cytoscape.js (MIT) draws the subgraph. It is lazy-loaded through Vite on the data
map page, not from a CDN, and is not a dependency of any other page.

- Layout: `fcose` for the ego view; `dagre` for directed flows and lineage.
- Node type is carried by shape, icon and label as well as colour. Risk severity
  is a badge or halo, not the node fill.
- Edge thickness may encode volume **only when volume has a source**; otherwise
  it stays uniform.
- Filters (risk, sensitivity, control state, framework) hide elements client-side
  after the server has already authorized them.
- A table/list alternative renders the same nodes and edges for keyboard,
  printing, screen readers and small screens.

OpenGRC is Livewire + Alpine, not React. Cytoscape mounts in a Blade view with an
Alpine component; there is no React dependency.

### 6. Data flows are first-class objects

A `DataFlow` records source, target, data asset(s), direction, method, frequency,
volume, encryption, vendor, purpose, controls, provenance and last verification.
It is not an attribute of a line. Volume and frequency are optional: when absent
they render as **Unknown**, and the edge is not thickened.

"What if this control fails?" is a **scenario**: it changes an input and shows
the recomputed exposure, labelled as a scenario with the assumption stated. It is
not live telemetry and not a forecast.

### 7. Apache ECharts renders aggregates; ApexCharts stays for existing charts

Cytoscape answers "what is connected to what". It is the wrong tool for a Sankey,
a risk trend, a band distribution or a heat map. Apache ECharts (Apache-2.0)
handles those, including Sankey and large series, and is lazy-loaded on the pages
that need it.

The repository already ships ApexCharts through
`leandrocfe/filament-apex-charts`. That stays for the simple charts already built.
ECharts is added only for the analytics that ApexCharts does not express well
(Sankey, graph-series fallback, large heat maps); do not maintain two libraries
for the same bar chart.

- Import from `echarts/core` with explicit charts/components, not the full bundle.
- Use the OpenGRC palette and semantic colours; do not ship the default ECharts
  theme.
- A Sankey omits unknown volume by definition. When a flow's volume is unknown,
  it is listed in a table with **Unknown**, never drawn as zero-width.
- Canvas charts get a table alternative and a text summary. Colour is not the
  only encoding.

## Consequences

- The map works on the existing database and deployment; no extra service, no
  second authority, no ETL to keep consistent.
- Graph traversal is bounded and may be slower than a native graph store on very
  large estates. The cap and the projector are the escape hatch; a separate store
  is a later, measured decision.
- Every new relationship type needs a projector rule, a policy check and a test.
  That is deliberate: an unlabelled edge is worse than a missing one.
- Flow telemetry (ADR 0058) can reuse the same node/edge envelope and renderer
  when it is enabled, but it keeps its own collector and graph store.
- The map is not an inventory of row-level data. Search and labels cover metadata
  only; matched values are never stored or sent to the browser.
- Two rendering libraries ship by design: Cytoscape for exploration, ECharts for
  Sankey/analytics, ApexCharts for existing simple charts. Each is lazy-loaded;
  the bundle budget and a shared palette keep them from becoming three products.

## Alternatives considered

- **Neo4j Community as the governance store.** GPLv3, so it is acceptable only as
  a separately deployed service reached over Bolt, not linked into the PHP app.
  Deferred: the first map needs bounded ego views, which the relational projector
  answers without a second authority, a sync path, a backup target and a JVM
  service on every self-hosted install. It becomes the better tool when deep,
  variable-length path queries or live flow telemetry are the requirement (ADR
  0058), and then it stays a rebuildable projection.
- **Memgraph.** A strong streaming fit, but its Business Source License 1.1 is
  source-available, not open source, and `docs/OSS-POLICY.md` forbids BUSL. It
  cannot ship in the community edition without a license decision and a
  commercial-licensing review. Do not add the driver or a compose profile until
  that review exists.
- **A universal `graph_edges` table as the source of truth.** Rejected: it
  duplicates typed relations, loses constraints, and drifts. A projection cache
  is acceptable; a second authority is not.
- **Send the whole graph and filter in the browser.** Rejected: leaks hidden
  records and does not scale.
- **D3 from scratch or G6.** Viable, but Cytoscape has the layout, interaction
  and edge-style surface this use case needs with less custom code. D3 remains an
  option for a bespoke Sankey if one is needed.
- **Load Cytoscape from a CDN.** Rejected: internal pages must work without
  third-party egress and under CSP.

## Revisit triggers

Add a graph store as a projection, not as authority, when at least one is true:

- a measured query needs more than three hops or unbounded path enumeration;
- live flow telemetry from ADR 0058 is enabled and the relational read model
  cannot meet its freshness target;
- the estate exceeds the node/edge cap often enough that truncation hides
  decisions users need.

If that happens, supersede this ADR rather than editing it, and keep the
relational tables authoritative. The projection must be rebuildable, health-
checked, labelled with its freshness, and optional: the console falls back to the
relational ego view when it is unavailable.

## Phased delivery

1. Data asset register and its typed relationships.
2. Subgraph projector, authorization and the bounded API.
3. Ego view in Cytoscape with the table fallback.
4. Overlays: risk, sensitivity, control state, framework.
5. Data flows as first-class objects and the flow explorer.
6. Scenario and path views, only after the flow data has a real source.

## References

- ADR 0058 - network-flow telemetry feeds a risk graph
- ADR 0059 - AI model artifact register
- ADR 0062 - posture inventory creates proposed registers
- `docs/grc/data-posture.md`
- `app/Services/Posture/PostureCoverageReport.php`
