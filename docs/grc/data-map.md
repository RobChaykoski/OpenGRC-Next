# Data map

The **Data map** page (app panel → Discovery → Data map) is an exploration view
over the data asset register. It answers "what is connected to this dataset, and
what does that connection mean?" — not "which controls failed?".

ADR 0063 records the architecture: the typed relational tables are the authority,
the projector is a read model, and Cytoscape.js draws a bounded subgraph.

## Modes

| Mode | When | What it shows |
|---|---|---|
| Register ego view | At least one active data asset exists | The selected dataset and its immediate typed relationships |
| Demo estate | No active data asset exists | A fixed teaching estate, labelled **Demo estate**, with demo flow volumes |

The demo is never mixed with register rows. It is not read from the database and
nothing is written when it renders. When the register has one row, the demo
disappears.

## Nodes

| Type | Source | Notes |
|---|---|---|
| `data_asset` | `data_assets` | Carries the risk index and band |
| `application` | `applications` | Primary application from the data asset |
| `asset` | `assets` | Primary hosting asset |
| `person` | `users` | The accountable owner |
| `vendor` | `vendors` | Shared-with relationship, with the recorded purpose |
| `implementation` | `implementations` | Protecting implementations linked to the dataset |
| `control` | `controls` | Controls behind those implementations |
| `framework` | `standards` | The standard a control belongs to |
| `risk` | `risks` | Linked risks, with residual risk and owner where set |
| `classification` | `data_classifications` | The dataset's label |

The demo adds `device` nodes. The register view does not invent a device
inventory; OpenGRC has no device register yet.

## Edges

`OWNS`, `HOSTS`, `PROCESSES`, `CLASSIFIED_AS`, `SHARED_WITH`, `PROTECTED_BY`,
`IMPLEMENTS`, `SATISFIES`, `AFFECTED_BY`, `FLOWS_TO`, and `GOVERNED_BY` (demo).
Every edge carries a relation, a provenance (`declared`, `observed`, `inferred`,
or `demo`) and a stable id. An edge with no source is not rendered.

A `FLOWS_TO` edge is a **data flow object** (see
[data-flows.md](data-flows.md)), not an inferred line: it carries the measured
volume when one exists, the encryption state, the method and the frequency. Two
flows between the same endpoints remain two edges because each has its own id,
owner and verification date.

The register view only asserts relationships a person saved. It does not infer an
edge from a shared word in a name.

## Limits and honesty

- **Bounded.** The projector caps each relationship type at 25 and sets a
  `truncated` flag; the page says the view is truncated. It is not the whole
  graph.
- **One hop.** The current view is an ego graph, not an unbounded path query. The
  ADR's depth cap and node/edge budget apply before a subgraph API is exposed.
- **Metadata only.** No row contents, matched values, secrets or file paths are
  sent to the browser.
- **Authorization.** The page uses the app panel's access rule. Every node type in
  this view is covered by the panel policy. Before adding a node type with
  record-level restrictions (for example audit-portal or vendor-portal records),
  the projector must apply the per-record policy and drop the node and its edges.
  That is a prerequisite, not a follow-up.
- **No live telemetry.** There is no flow collector in OpenGRC. A flow is
  recorded by a person or an importer, or comes from the labelled demo estate.
  ADR 0058 describes the optional telemetry pipeline and keeps it outside the
  GRC database.

## Rendering

- **Cytoscape.js** (MIT) for the ego graph. `fcose` layout for the neighbourhood;
  `dagre` is available for directed flow work.
- **Apache ECharts** (Apache-2.0) for the Sankey. It is imported from
  `echarts/core` with only the Sankey, tooltip and canvas modules. The Sankey uses
  the selected dataset's measured flows, or the labelled demo volumes when no
  dataset exists. Unmeasured flows are listed, not drawn.
- ApexCharts remains the library for the simple charts already in the product;
  ECharts is not used to rebuild them.
- Both are lazy-loaded through Vite. The data map chunk is about 1 MB minified
  (≈340 kB gzip); it should stay off every other page. Do not add it to the global
  theme bundle.
- A table of nodes and edges is always rendered as the accessible alternative.
- Status is not colour alone: node shape, label and the selection panel carry the
  same meaning.

## What is not built

- A subgraph HTTP API. The page projects one dataset server-side; expansion is a
  reload with another asset.
- Overlay toggles for risk, sensitivity, controls and frameworks. The data is in
  the node payload; the filter UI is next.
- Data flows as first-class objects are built. Path exploration, scenarios and
  timeline replay are not; those need the flow contract and a real source.
- Neo4j or another graph store. The revisit triggers are in ADR 0063.
