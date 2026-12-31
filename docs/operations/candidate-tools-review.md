# Candidate open-source tools review

Status: **review only, 31 December 2026.** None of these projects is installed
or integrated into OpenGRC by this review. Licensing and fit are assessed
against `docs/OSS-POLICY.md`, ADR 0002 (training boundary) and ADR 0020
(OpenMetadata boundary).

| Project | What it is | License | Fit and recommendation |
|---|---|---|---|
| [OpenDRP/opendrp](https://github.com/OpenDRP/opendrp) | Self-hosted Digital Risk Protection: domain/typosquat monitoring, DNS/TLS checks, alerts, PDF reports | **Elastic License 2.0** (source-available, not OSI) | **Do not adopt.** ELv2 is explicitly forbidden by the OSS policy. DRP is brand/domain risk monitoring, not detection/response or EDR. If the capability is needed later, evaluate an open alternative separately; do not link or vendor this code. |
| [asymptote-labs/agent-beacon](https://github.com/asymptote-labs/agent-beacon) | Local-first observability and memory for AI coding agents; captures prompts, responses, tool calls, commands, file changes and approvals | MIT | **Pilot on an isolated dev host only, or defer.** It is not an endpoint agent, EDR or ransomware sensor and does not belong on managed endpoints. Its raw trace capture is high-sensitivity (source, secrets, prompts); use local mode only, no Beacon Cloud forwarding, short retention, no production repositories or credentials. Do not confuse it with the OpenGRC endpoint agent. |
| [openobserve/openobserve](https://github.com/openobserve/openobserve) | Observability platform for logs, metrics, traces, RUM and LLM observability; Parquet/S3-native single binary | **AGPL-3.0** (some HA/redaction/enterprise features are commercial) | **Candidate shared OpenTelemetry backend on its own host.** Good open fit for OpenGRC/OCR telemetry and OpenLLMetry traces; AGPL is allowed for a separately deployed service. Do not make it a synchronous dependency or replace Wazuh/OpenSearch until a retention, HA and migration plan exists. Enable Authentik SSO; no raw prompts, secrets or learner rows. |
| [intuitem/ciso-assistant-community](https://github.com/intuitem/ciso-assistant-community) | GRC platform with risk, compliance, audit, TPRM, privacy and 200+ frameworks | **AGPL-3.0** for community core; `enterprise/` is commercial | **Do not deploy alongside OpenGRC.** It duplicates the control catalogue, risk register, audit and evidence authority; one system of record must win. Keep any use to UX/framework research only; copying framework content into OpenGRC requires a per-framework licence review in `config/framework_catalog.php`. Never take `enterprise/` code. |
| [evidence-dev/evidence](https://github.com/evidence-dev/evidence) | BI as code: SQL + Markdown reports compiled to a self-hosted static site | MIT | **Recommended pilot for cross-estate reporting.** Fits board/GRC/readiness reports over read-only aggregate marts (Parquet/Postgres views) without putting report code in OpenGRC. Keep it on a separate host behind Authentik, use read-only credentials and aggregate-only projections; never query learner rows or secrets directly. Complements OpenGRC's built-in reports rather than replacing them. |
| [traceloop/openllmetry](https://github.com/traceloop/openllmetry) | OpenTelemetry instrumentation for GenAI/LLM applications | Apache-2.0 | **Recommended pilot for AI/LLM observability.** Pairs naturally with OpenObserve/OTel Collector for OpenGRC and OCR AI calls. Configure content capture off (no prompts/completions/tool arguments), emit only metadata/token/latency/error spans, and feed only aggregate metrics into OpenGRC AI governance evidence. Requires privacy review before enabling in production. |
| [kestra-io/kestra](https://github.com/kestra-io/kestra) | Declarative YAML/event-driven workflow orchestration platform | Apache-2.0 (open core; cloud/enterprise features separate) | **Candidate for OpenCyberRange workflow labs or a future automation pilot, not a production dependency.** It overlaps Dagster/Airflow/Laravel scheduling and would add another secret-bearing control plane. Do not add a second production orchestrator without an ADR; if piloted, isolate it on a lab host with no production credentials and compare it explicitly with ADR 0069. |
| [moj-analytical-services/splink](https://github.com/moj-analytical-services/splink) ([Splink 5.0](https://moj-analytical-services.github.io/splink/blog/2026/09/28/splink-500-released.html)) | Probabilistic record linkage / entity resolution in Python (DuckDB, Spark, PostgreSQL backends) | MIT | **Lab-only candidate for de-duplication research, not a default production tool.** Useful for evaluating duplicate vendors, assets or identity records where no stable key exists; however it processes personal data and linkage scores, so keep it on an isolated lab host with synthetic data, no production identifiers or secrets, and require a privacy/DPIA review before any production use. Do not make OpenGRC depend on it or feed linkage clusters into compliance decisions without human review. |

## Cross-cutting rules

1. **One authority per domain.** Do not run two GRC consoles, two SIEMs or two
   orchestrators as competing authorities. Separate services must have a
   read-only or aggregate boundary and an owner.
2. **License gate before adoption.** ELv2/source-available is rejected for the
   open build; AGPL services run on separate hosts and are called over HTTP,
   never linked into OpenGRC.
3. **Telemetry is metadata first.** For agent, LLM and observability tools,
   disable prompt/response/command content capture unless a specific lab or
   privacy review approves it. No secrets, raw learner rows, source diffs or
   customer identifiers in shared observability storage.
4. **No new production plane yet.** OpenObserve, Evidence, OpenLLMetry, Beacon
   and Kestra are candidates; none is deployed by this review.

## Lab-isolated evaluation plan (not deployed)

Before any production deployment, evaluate the reporting/telemetry candidates
on a separate lab host (OpenCyberRange lab network or a temporary VM), with no
production credentials, no learner records and no production repositories:

| Candidate | Lab pilot | Acceptance checks |
|---|---|---|
| OpenObserve + OpenLLMetry | Single-node OpenObserve behind local auth; OTLP collector; instrument a synthetic OpenLLMetry client (`TRACELOOP_TRACE_CONTENT=false`) and send metadata/token/latency spans only | Confirm no prompt/completion/tool content in spans or storage; query trace counts; retention delete works; no egress to vendor cloud |
| Evidence.dev | Static report site built from a read-only aggregate mart (Parquet/CSV export of counts and status only), served behind Authentik on a separate host | Confirm read-only source, no learner rows/secrets, reproducible build, export labels/purpose/expiry present |
| OpenObserve as shared backend | Compare against existing Wazuh/OpenSearch and Grafana/Prometheus footprint; document retention, HA and backup cost before proposing replacement | One-page decision note; do not replace the SIEM/catalog without an ADR |

The first pilot implemented from ADR 0080 is the Wazuh canary FIM +
`ransomware-posture` evidence path; it stays independent of these candidates.
