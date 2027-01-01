# Architecture and policy decisions

Short records of decisions that are expensive to reverse. One file per decision,
numbered, never edited after acceptance — supersede it instead.

Format:

```
# NNNN — Title
Status: proposed | accepted | superseded by NNNN
Date: YYYY-MM-DD

## Context
What forced a decision.

## Decision
What we chose.

## Consequences
What gets easier, what gets harder, and what we accept as debt.
```

| ID | Title | Status |
|---|---|---|
| [0001](0001-version-policy.md) | Supported-version policy and upgrade tiers | accepted |
| [0002](0002-training-integration-boundary.md) | Boundary between OpenGRC and OpenCyberRange | accepted |
| [0003](0003-framework-provenance.md) | Framework data ships as public-domain sets with a provenance register | accepted |
| [0004](0004-agpl-relicensing.md) | Relicense the community edition to AGPL-3.0-only | accepted |
| [0005](0005-security-defaults.md) | Security defaults for self-hosted deployments | accepted |
| [0006](0006-remove-mcp.md) | Remove MCP from the community edition | accepted |
| [0007](0007-three-role-authorization.md) | Replace granular RBAC with three roles | accepted |
| [0008](0008-evidence-ledger-and-migration-integrity.md) | Evidence ledger and migration change control | accepted |
| [0009](0009-continuous-control-monitoring.md) | Continuous control monitoring and vendor-neutral evidence connectors | accepted |
| [0010](0010-framework-scoping-engine.md) | Deterministic framework scoping before AI narrative | proposed |
| [0011](0011-discovery-engine.md) | Discovery engine as a separate service, not an OpenDLP port | accepted |
| [0012](0012-canonical-control-catalogue.md) | Canonical control catalogue is configuration, synced into the data graph | accepted |
| [0013](0013-curated-control-outcome-links.md) | Control-to-canonical links are curated and many-to-many | accepted |
| [0014](0014-policy-and-evidence-coverage.md) | Policies link directly to outcomes; evidence inherits through its control | accepted |
| [0015](0015-assurance-score-and-confidence.md) | Assurance score is component-visible and confidence is derived | accepted |
| [0016](0016-evidence-pack-boundary.md) | Evidence packs index evidence; they do not export payloads | accepted |
| [0017](0017-connector-authentication-requests.md) | Authentication requests for evidence connectors | accepted |
| [0018](0018-single-console-discovery-integration.md) | OpenGRC is the single console; the discovery engine stays a headless GPL service | accepted |
| [0019](0019-forensic-evidence-handling.md) | Forensic collection is authorized, scoped and append-only; raw content stays in a collector | accepted |
| [0020](0020-openmetadata-metadata-source.md) | OpenMetadata is a read-only catalog source; OpenGRC keeps the compliance console | accepted |
| [0021](0021-detection-rules-as-evidence.md) | YARA and Sigma are detection evidence; the console does not execute rules | accepted |
| [0022](0022-adversary-emulation-evidence.md) | Adversary emulation runs in the range; OpenGRC consumes the summary | accepted |
| [0023](0023-wstg-security-testing-evidence.md) | WSTG is a test methodology; reference IDs, do not copy the guide | accepted |
| [0024](0024-exception-scope-and-expiry.md) | Exceptions are scoped, approved and expire by default | accepted |
| [0025](0025-assurance-report-register.md) | Assurance reports are a register, not a control catalogue | accepted |
| [0026](0026-privacy-request-register.md) | Privacy requests are regime-aware register entries, not audit requests | accepted |
| [0027](0027-non-human-identity-register.md) | Non-human identities are a register, not a secret store | accepted |
| [0028](0028-sbom-and-osv-supply-chain-evidence.md) | SBOM and OSV are supply-chain evidence, not a scanner | accepted |
| [0029](0029-openbao-secret-metadata.md) | OpenBao owns the secret; OpenGRC owns the identity register | accepted |
| [0030](0030-guidance-register.md) | Guidance is a register, not a framework | accepted |
| [0031](0031-risk-acceptance.md) | Risk acceptance is a dated decision, not a mitigation note | accepted |
| [0032](0032-policy-acknowledgement.md) | Policy acknowledgement is a versioned attestation, not a click | accepted |
| [0033](0033-access-review-campaign.md) | Access review is a campaign snapshot, not a live role list | accepted |
| [0034](0034-exercise-register.md) | Exercises are a register, not a training transcript | accepted |
| [0035](0035-sarif-assessment-import.md) | Scanner output is findings evidence, not a scanner | accepted |
| [0036](0036-deps-dev-scorecard-enrichment.md) | deps.dev and Scorecard enrich components; they do not decide compliance | accepted |
| [0037](0037-observable-enrichment-cortex.md) | Observable enrichment is opt-in and privacy-gated | accepted |
| [0038](0038-cset-assessment-import.md) | CSET is an external assessment; import the scrubbed export only | accepted |
| [0039](0039-regulatory-change-register.md) | Regulatory change is a human register, not a feed | accepted |
| [0040](0040-dlp-quality-targets.md) | DLP false-positive targets are programme targets, not a universal benchmark | accepted |
| [0041](0041-control-attestation.md) | Control owner attestation is a dated statement, not a control test | accepted |
| [0042](0042-control-crosswalk.md) | A control crosswalk is a reviewed mapping, not equivalence | accepted |
| [0043](0043-approval-workflow.md) | Approval requests are an ordered chain, not a workflow engine | accepted |
| [0044](0044-remediation-tasks.md) | Remediation tasks are work records, not a project plan | accepted |
| [0045](0045-auditor-portal.md) | Auditor portal access is a revocable link scoped to one audit | accepted |
| [0046](0046-assistant-read-only-catalogue.md) | The assistant is a fixed read-only catalogue, not an agent | accepted |
| [0047](0047-access-rules.md) | Access rules are platform-wide IP and email-domain allow/deny lists | accepted |
| [0048](0048-security-architecture-view.md) | The security architecture view is current-state and function-based | accepted |
| [0049](0049-access-governance.md) | Access governance: policy, decision and just-in-time grant | accepted |
| [0050](0050-gophish-awareness-evidence.md) | Phishing simulation is aggregate evidence, not a target record | accepted |
| [0051](0051-access-decision-endpoint.md) | The decision endpoint is scoped, idempotent and computes its own inputs | accepted |
| [0052](0052-break-glass-grant.md) | A break-glass decision mints the grant and its review | accepted |
| [0053](0053-dlp-policy-and-suppression.md) | DLP policies and suppressions are governance records with an expiry | accepted |
| [0054](0054-streaming-evidence-contract.md) | Streaming evidence is a push contract, not a broker inside OpenGRC | accepted |
| [0055](0055-assistant-proposed-writes.md) | The assistant proposes changes; a human applies a typed diff | accepted |
| [0056](0056-audit-ledger.md) | Audit events are mirrored into an append-only ledger | accepted |
| [0057](0057-multi-tenancy.md) | Multi-tenancy is a deployment decision, not a nullable column | proposed |
| [0058](0058-network-flow-telemetry-risk-graph.md) | Network-flow telemetry feeds a risk graph; OpenGRC stays the GRC authority | proposed |
| [0059](0059-ai-model-artifact-register.md) | AI model artifacts are registered by format and provenance, not by weights | accepted |
| [0060](0060-ai-agent-runtime-evidence.md) | Agent runtime and sensor evidence is imported, not mediated | accepted |
| [0061](0061-general-exceptions.md) | Exceptions share one register with a closed set of subjects | accepted |
| [0062](0062-posture-inventory-ingestion.md) | Posture inventory creates proposed registers, never approved ones | accepted |
| [0063](0063-governance-data-map.md) | The governance data map is a relational read model rendered with Cytoscape | accepted |
| [0064](0064-network-posture-evidence.md) | Network posture is device facts and versioned rules, not a scanner in OpenGRC | accepted |
| [0065](0065-practice-first-language-layers.md) | Practice is the operational truth; four language layers gate publication | accepted |
| [0066](0066-stig-checklist-evidence-ingestion.md) | STIG checklists are ingested as artefacts; OpenRMF is a reference, not a dependency | proposed |
| [0067](0067-grc-domain-navigation.md) | Navigate by GRC domain, not by a flat register list | accepted |
| [0068](0068-grafana-weathermap-companion-only.md) | Grafana Network Weathermap NG is a companion tool, not an OpenGRC dependency | accepted |
| [0069](0069-dagster-external-orchestrator.md) | Dagster is an external data orchestrator, not an OpenGRC dependency | accepted |
| [0070](0070-compliance-testing-verification-story.md) | The interface tells the compliance, testing and verification story | accepted |
| [0071](0071-opnsense-reporting-service.md) | OPNsense reporting is a separate rendering service | accepted |
| [0072](0072-evidence-provenance-model.md) | Evidence is the centre: provenance, artifacts and reproducible assessment | accepted |
| [0073](0073-evidence-connector-runtime-secrets.md) | Evidence connectors fetch their own credentials from OpenBao at runtime | accepted |
| [0074](0074-assurance-score-failing-visibility.md) | Assurance score surfaces failing validations without changing its basis | accepted |
| [0075](0075-openbao-checkout-authorization-and-audit.md) | OpenBao manual checkouts require OpenGRC approval; audit metadata flows back | accepted |
| [0076](0076-endpoint-management-agent.md) | First-party endpoint management agent; no remote support | accepted |
| [0077](0077-endpoint-authorization-and-pqc-credentials.md) | Endpoint RBAC/ABAC/PBAC groups and post-quantum credential lifecycle | accepted |
| [0078](0078-on-prem-ai-first-and-external-boundary.md) | On-prem AI inference first; external providers and external reporting are opt-in | proposed |
| [0079](0079-endpoint-release-signing-and-hardware-keys.md) | Endpoint agent release signing and hardware-backed device keys | proposed |
| [0080](0080-open-detection-and-ransomware-response.md) | Open detection, ransomware response and internal MDR | proposed (first pilot implemented) |
| [0081](0081-behavioural-detection-response-measurement.md) | Measure behavioural detection, investigation and response efficacy separately, not tool activity | accepted |
| [0082](0082-trusted-lan-sign-in-and-notification-step-up.md) | Trusted-LAN sign-in convenience with notification-code step-up | accepted |
