# 0078 - On-prem AI first; external providers and external reporting are opt-in

Status: proposed
Date: 2026-12-31

## Context

OpenGRC's assistant is a fixed read-only query catalogue with a narrative layer
(ADR 0046). It already supports any OpenAI-compatible endpoint, including
Ollama, and blocks HR, special-category and credential content before egress.
The organisation has on-prem GPU/model infrastructure and wants internal usage
and monitoring to be the priority, while still producing evidence and reports
that external parties (auditors, customers, regulators) can rely on.

Sending internal GRC metadata to a third-party model by default creates an
unnecessary data-egress and provider-retention dependency. Conversely, external
parties need reproducible, sourced outputs that do not depend on a model's
interpretation.

## Decision

1. **On-prem inference is the default.** Set `AI_PROVIDER=ollama` and point
   `OLLAMA_URL` at the internal Ollama service (or another local
   OpenAI-compatible runtime such as vLLM/llama.cpp). No external provider is
   used unless `AI_ALLOW_EXTERNAL=true` is set deliberately after policy and
   privacy review. If the local provider fails, the assistant returns
   **facts-only**; there is no automatic failover to an external provider.
2. **Model/provider registry and pinning.** Internal model IDs, versions,
   runtime (`ollama`, `vllm`, `llama.cpp`) and approved use are recorded; model
   changes are reviewed like any other configuration change. Route tasks by
   sensitivity: local models handle internal/confidential metadata and
   monitoring; external models may only handle public or explicitly approved
   non-sensitive content, with provider retention disabled where supported and
   contract/DPA terms recorded.
3. **Internal usage and monitoring first.** OpenGRC assistant, command centre
   signals, triage/summaries, policy drafting and evidence explanations run on
   local models. Ollama/Open WebUI is private, behind Authentik SSO and ZTNA
   (not publicly exposed); API access uses scoped tokens in OpenBao. Metrics and
   health are monitored like other services; prompt/answer metadata and fact
   hashes are retained per ADR 0046.
4. **External compliance output is deterministic and human-approved.** External
   evidence packs, audit-portal views, trust-centre statements and customer
   reports are built from reviewed queries and stored evidence, not generated
   free-form by an LLM. AI may draft a narrative from bounded facts, but a
   person approves it and the deterministic facts remain visible beside it.
   Outputs carry source, date, scope, model/provider (if used) and the approval
   record. External access is read-only, revocable and scoped.
5. **Data boundary.** The existing `AiService` DLP guard remains the hard block;
   no evidence payloads, attachments, policy/document bodies, raw DLP matches,
   personal contact details or secrets enter a prompt. External providers
   receive only bounded non-sensitive aggregates and never receive raw endpoint
   metadata or tenant identifiers. External parties receive redacted/aggregated
   evidence under the applicable contract and retention policy.
6. **Framework alignment.** Use NIST AI RMF 1.0 and NIST AI 600-1 (Generative AI
   Profile) for internal AI governance, ISO/IEC 42001 as the management-system
   reference, and NIST CSF 2.0 Govern/Protect/Detect mapping. Do not claim
   compliance or certification solely from enabling a model.

## Consequences

- Default deployments need no external AI key; Ollama becomes a managed internal
  dependency (capacity, model updates, health and monitoring).
- External provider use requires an explicit configuration change, policy
  approval and data-egress review; accidental egress is prevented by default.
- External assurance remains reproducible even if the local model changes,
  because the facts, hashes and approval record are authoritative.
- Local models must be evaluated for quality/latency and kept patched; capacity
  limits and fallback to facts-only are normal operating states.
