# Data assets and data risk

The **Data assets** register (app panel → Entities → Data assets) records the
datasets an organisation holds, where they live, who owns them, how they can be
reached, and which controls and risks are attached. It is the object behind the
data risk card, the executive view and the data map.

## What the register records

| Field | Meaning |
|---|---|
| Code, name | A stable identifier and a human name |
| Owner | The accountable person; empty means unowned |
| Hosting asset, application | Where the dataset primarily lives or is processed |
| Classification | The label from the existing data-classification catalogue |
| Sensitivity | 1 public, 2 internal, 3 confidential, 4 restricted, 5 regulated or special category |
| Record count | A count, not an estimate; empty means **Unknown** |
| Data types | PII, PHI, cardholder data, financial, credentials, HR, biometric, criminal, children, customer content, source code, commercial |
| Exposure | Isolated, restricted, broad internal, external sharing, public, unknown |
| Jurisdictions, regulatory regimes | Where it is held and which obligations apply; null means not assessed, an empty list means none apply |
| Business criticality | 1 minimal, 3 operational, 5 existential |
| Vendors, implementations, risks | Typed links used by the map and the score |

One system can hold many datasets, and one dataset can be copied to several
systems. The register names the primary hosting asset and application; it does
not claim to be a complete copy inventory. That is a known limitation, not a
hidden one.

## The risk index

Every factor is anchored to a stated scale. The index is only produced when all
five factors are known:

```
impact = 0.35 × sensitivity
       + 0.15 × volume
       + 0.25 × regulatory
       + 0.25 × business criticality

index  = 0.75 × normalise(impact) + 0.25 × normalise(exposure)
```

`normalise(x) = (x - 1) / 4 × 100`, so each input contributes 0–100.

| Factor | 1 | 2 | 3 | 4 | 5 |
|---|---|---|---|---|---|
| Volume | < 1,000 | 1,000–9,999 | 10,000–99,999 | 100,000–999,999 | ≥ 1,000,000 |
| Regulatory | none apply | 1 regime | 2 regimes | 3–4 regimes | 5+ regimes |
| Exposure | isolated | restricted | broad internal | external sharing | public |

Bands: **Low** 0–40, **Moderate** 41–70, **Elevated** 71–85, **Critical** 86–100.

Impact dominates; exposure is a modifier. A restricted, regulated dataset can
still be high risk, and a public but low-impact dataset cannot become critical on
reach alone. The number is an ordinal communication aid, not a probability, a
loss estimate or a compliance percentage.

### Unknown is not zero

- A missing sensitivity, record count, regulatory list, exposure or business
  criticality means **no score**. The page lists the missing fields.
- A null regulatory list means **not assessed**. An empty list means the assessor
  checked and found none.
- Unknown exposure is not treated as restricted.
- No linked controls means control coverage is **Unknown**, not 0% and not 100%.

## Control coverage

Coverage is derived from the implementations linked to the dataset and the latest
validation for each control behind them:

- **effective** — latest validation is Effective
- **failed** — latest validation is Failed
- **unknown** — no validation, or the latest is Unknown
- **coverage** — effective / total, only when at least one control is linked

This is evidence coverage over the linked controls. It is not proof that the
dataset is protected, and it does not weigh control criticality yet.

## What this is not

- Not a row-level data inventory. The register holds metadata only; matched
  values, record contents and secrets are not stored.
- Not an automatic classifier. A person asserts sensitivity, exposure and count;
  discovery and posture ingestion can propose applications and models, not a
  dataset's business criticality.
- Not a loss model. There is no ALE, no probability and no board-ready financial
  figure. Those need calibrated data this module does not collect.
- Not a substitute for the risk register. A high data-risk asset should be linked
  to a `Risk` with an owner, treatment and acceptance; the score is a triage aid.

## Where it appears

- **Data assets** register: list, create, edit and view with the risk card.
- **Data map** (Discovery → Data map): an ego graph around a selected dataset,
  or a labelled demo estate when the register is empty.
- The data asset can be linked to implementations, vendors and risks, which are
  also the edges the map projects.

## Deliberate gaps

- No usage metrics (users, monthly access, exports) yet. Those are inputs to a
  future usage-exposure factor, not something to invent.
- No trend or snapshot history yet. A trend needs comparable, dated snapshots;
  the register does not create them on every edit.
- No per-field lineage, no data-flow telemetry, and no automatic copy discovery.
- No People/Technology/Process sub-scores. Those need a control taxonomy and a
  weighting decision; inventing them would produce a prettier number with no
  basis.
