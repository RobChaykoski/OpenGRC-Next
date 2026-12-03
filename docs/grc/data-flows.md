# Data flows

A **data flow** (Entities → Data flows) records the movement of a dataset between
two governed objects. It is a row with an owner, a provenance and a verification
date, not a line drawn because two names look related.

## What a flow records

| Field | Meaning |
|---|---|
| Code, name | Stable identifier and a human name |
| Data asset | The dataset that moves |
| Source type, source | Where it leaves: System, Application, Vendor or Data asset |
| Target type, target | Where it arrives, from the same closed list |
| Direction | Outbound, inbound or internal |
| Method | API, export, sync, backup, manual or other |
| Frequency | Real time, hourly, daily, weekly, monthly or ad hoc |
| Records per month | Measured volume; empty means **Unknown** |
| Encrypted | Yes, No or **Unknown** when nobody has checked |
| Protocol | TLS 1.3, SFTP, SMB, and so on |
| Purpose | Why the movement exists |
| Provenance | Declared, observed or inferred |
| Last verified | When a person last confirmed the flow |
| Owner | The accountable person |

## Unknown volume is not zero

The Sankey and the edge thickness use `records_per_month` only when it is set.
A flow without a measured volume is listed in a table as **Unknown** and is not
drawn. A zero-width ribbon would make an unmeasured path look harmless.

Encryption has three states. Unknown is rendered as Unknown, not as No; a
transport nobody checked is not evidence of a missing control.

## Provenance

- **Declared** — a person entered the flow.
- **Observed** — a collector produced it (there is no collector yet).
- **Inferred** — derived from another record; it must be reviewed before it is
  treated as fact.

The map styles declared and observed edges differently and never merges them
without saying so.

## Where it appears

- **Data flows** register: list, create, edit and view.
- **Data map**: a `FLOWS_TO` edge between the endpoints, with measured volume,
  encryption and method in the edge payload.
- **Flow analytics**: a Sankey of the selected dataset's measured flows; the
  unmeasured flows are listed beside it.

## Endpoint safety

The endpoint type is a closed list (System, Application, Vendor, Data asset).
The model rejects any other class before saving, and checks that the id exists.
A polymorphic column must not become a way to point the map at an arbitrary
record.

## Deliberate gaps

- No flow collector, packet capture or telemetry ingestion. A flow is what a
  person or an importer records.
- No path exploration or scenario simulation yet. Those need the graph API and
  a defensible model.
- No automatic volume estimation. A range or an average would hide the
  difference between measured and guessed.
- Deleting an endpoint does not yet delete or archive its flows. The map skips a
  flow whose source or target is missing, but the register still holds the row.
  A cleanup command or delete observer is the next step.
