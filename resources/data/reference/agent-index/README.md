---
license: cc-by-4.0
pretty_name: "Agent Index: AI Agents for Compliance, Security & Risk + Verified Audit Firms"
size_categories:
  - n<1K
task_categories:
  - tabular-classification
  - text-classification
  - question-answering
  - feature-extraction
language:
  - en
tags:
  - ai-agents
  - compliance
  - grc
  - cybersecurity
  - soc-2
  - iso-27001
  - hipaa
  - pci-dss
  - fedramp
  - cmmc
  - hitrust
  - dpdp
  - cert-in
  - audit-firms
  - risk-management
  - b2b-saas
---

# Agent Index: AI Agents for Compliance, Security & Risk + Verified Audit Firms

**Canonical Open Data Hub:** [https://theagentindex.io/data/](https://theagentindex.io/data/)  
**Live Directory:** [https://theagentindex.io](https://theagentindex.io)  
**Maintainer:** Agent Index by Heritage Services ([sales@heritageservices.online](mailto:sales@heritageservices.online))  
**License:** [Creative Commons Attribution 4.0 International (CC BY 4.0)](https://creativecommons.org/licenses/by/4.0/)

---

## Dataset Summary

**Agent Index** is an open, source-verified dataset cataloging **407+ AI agents and automation platforms** across compliance, cybersecurity, code security, risk management, privacy, and business operations, alongside **503+ independently verified compliance audit and assessment firms** across 15 countries.

Unlike unverified directories or scraped vendor lists, every record in Agent Index is anchored to primary official sources:
- **For AI Agents (`agents.json`):** Vendor documentation, public pricing disclosures (including AWS Marketplace contracts), and government authorization registries (FedRAMP Marketplace, TX-RAMP DIR Certified Cloud Products, GovRAMP Authorized Product List, and DoD CMMC). Vendor-stated framework claims are explicitly separated from registry-verified authorizations.
- **For Compliance Audit Firms (`auditors.json`):** Every listed firm is verified directly against official accreditation and licensing bodies—including the **PCI SSC Qualified Security Assessor (QSA)** list, **HITRUST Authorized External Assessor** directory, **FedRAMP 3PAO Marketplace**, **Cyber AB C3PAO Marketplace** (CMMC), **CERT-In Empanelled Information Security Auditing Organizations** (India), **ISMAP** (Japan), **ANAB / UKAS / NABCB / RvA / DAkkS / JAS-ANZ / JAB / ISMS-AC / SCC / INAB / INMETRO / SAC / SAAC** ISO/IEC 27001, 27701, and 42001 certification body registries, and **AICPA Peer Review / CPAverify** state board licensing for SOC 1 and SOC 2 engagements.

This dataset is **not a ranking, rating, or endorsement**. Listings are presented with dated source citations (`last_checked`) so security, GRC, procurement, and AI research teams can evaluate tools and auditors on verifiable facts.

---

## Files Included

| File | Live Canonical Endpoint | Records | Description |
| :--- | :--- | :--- | :--- |
| `agents.json` | [`https://theagentindex.io/agents.json`](https://theagentindex.io/agents.json) | **407+ AI agents** | Sourced catalog of AI agents for compliance, security, code security, risk, privacy, and business operations, plus category, framework, region, and comparison definitions. |
| `auditors.json` | [`https://theagentindex.io/auditors.json`](https://theagentindex.io/auditors.json) | **503+ audit firms** | Independently verified compliance audit and assessment firms across 15 countries and 12 accreditation/audit frameworks, with registry URLs and check dates. |

---

## Schema Documentation

### 1. `agents.json`

Top-level JSON keys:
- `meta`: Dataset version, generation date (`YYYY-MM-DD`), license (`CC-BY-4.0`), citation string, and publishing organization metadata (`Heritage Services`, `https://theagentindex.io`, `sales@heritageservices.online`).
- `categories`: Array of category definitions (`compliance`, `security`, `code-security`, `risk`, `privacy`, `business-ops`).
- `frameworks`: Array of regulatory and compliance framework definitions (`soc2`, `iso27001`, `hipaa`, `dpdp`, `cert-in`, `gdpr`, `fedramp`, `govramp`, `tx-ramp`, `cmmc`) with official regulator URLs and key statutory facts.
- `regions`: Array of headquarters region definitions (`north-america`, `uk-eu`, `india`, `apac`, `anz`, `middle-east-africa`, `latin-america`).
- `agents`: Array of **407+ AI agent objects** (schema below).
- `comparisons` & `group_comparisons`: Curated side-by-side and use-case group comparison metadata.

#### `agents[]` Record Schema

| Field | Type | Description |
| :--- | :--- | :--- |
| `slug` | `string` | Unique URL-safe identifier (maps to `https://theagentindex.io/agents/{slug}/`). |
| `name` | `string` | Product or AI agent name (e.g., `"Vanta"`, `"CrowdStrike Charlotte AI"`). |
| `vendor` | `string` | Legal or operating vendor name (e.g., `"Vanta Inc."`). |
| `hq_country` | `string` | Country of vendor headquarters (e.g., `"United States"`, `"United Kingdom"`, `"Germany"`, `"India"`). |
| `hq_region` | `string` | Normalized region slug (`north-america`, `uk-eu`, `india`, `apac`, `anz`, `middle-east-africa`, `latin-america`). |
| `hq_entity` | `string` *(optional)* | Specific corporate entity verified for headquarters location. |
| `hq_basis` / `hq_source` | `string` *(optional)* | Basis and source URL confirming headquarters jurisdiction. |
| `url` | `string` | Official product or vendor homepage URL. |
| `category` | `string` | Primary category slug (`compliance`, `security`, `code-security`, `risk`, `privacy`, `business-ops`). |
| `categories` | `string[]` | All applicable category slugs for multi-category tools. |
| `summary` | `string` | Concise 1-sentence factual summary of what the agent does. |
| `description` | `string` | Detailed factual description of capabilities, architecture, and verified authorizations. |
| `pricing` | `string` | Published pricing details (or `"Quote-based"` with public marketplace figures where documented). |
| `pricing_model` | `string` | Normalized pricing model (`annual-contract`, `subscription`, `usage-based`, `per-seat`, `freemium`, `open-source`, `quote-based`). |
| `frameworks` | `string[]` | Indexed framework tags (`soc2`, `iso27001`, `hipaa`, `dpdp`, `cert-in`, `gdpr`, `fedramp`, `govramp`, `tx-ramp`, `cmmc`). |
| `frameworks_claimed` | `string[]` | Frameworks explicitly stated on the vendor's public product or documentation pages. |
| `tasks` | `string[]` | Functional workflow tags (e.g., `evidence-collection`, `control-monitoring`, `questionnaire-automation`, `policy-management`, `trust-center`, `vulnerability-remediation`). |
| `integrations` | `string[]` | Documented cloud, identity, source-control, and ticketing integrations (e.g., `aws`, `azure`, `gcp`, `github`, `okta`, `jira`). |
| `authorizations` | `object[]` *(optional)* | Registry-verified government authorizations (`program`, `status`, `product`, `id`, `impact`, `date`, `scope`, `source_url`, `checked`). |
| `india_relevance` | `string` | Specific relevance to Indian regulatory frameworks (DPDP Act 2023 / Rules 2025, CERT-In, RBI, SEBI) if applicable. |
| `featured` | `boolean` | Boolean flag (currently `false` across all records; directory is 100% free and non-ranked). |
| `source_url` | `string` | Primary verification URL for product and pricing claims. |
| `sources` | `string[]` | Complete list of primary vendor and registry URLs checked for this record. |
| `last_checked` | `string` | ISO 8601 date (`YYYY-MM-DD`) when the record was last verified against its sources. |
| `added` | `string` *(optional)* | ISO 8601 date (`YYYY-MM-DD`) when the record was added to the dataset. |

---

### 2. `auditors.json`

Top-level JSON keys:
- `meta`: Dataset name, version, generation date (`YYYY-MM-DD`), batch number, license (`CC-BY-4.0`), citation string, and verification methodology note.
- `firms`: Array of **503+ verified audit firm objects** (schema below).

#### `firms[]` Record Schema

| Field | Type | Description |
| :--- | :--- | :--- |
| `slug` | `string` | Unique URL-safe identifier (maps to `https://theagentindex.io/auditors/{slug}/`). |
| `name` | `string` | Audit or assessment firm name (e.g., `"Schellman"`, `"A-LIGN"`, `"BSI"`). |
| `website` | `string` | Official firm website URL. |
| `hq_country` | `string` | ISO country code or country identifier of firm headquarters (`US`, `UK`, `India`, `Japan`, `Germany`, `Australia`, `Netherlands`, `Canada`, `Brazil`, `Singapore`, `UAE`, `Ireland`, `Saudi Arabia`, `Israel`, `Mexico`). |
| `offices` | `object[]` | Verified office locations, each containing `country`, optional `state`, and `city`. |
| `frameworks` | `string[]` | Verified audit/certification frameworks (`ISO 27001`, `PCI DSS`, `CERT-In`, `CMMC`, `HITRUST`, `ISO 27701`, `ISO 42001`, `FedRAMP`, `SOC 2`, `SOC 1`, `HIPAA`, `ISMAP`). |
| `accreditations` | `object[]` | Array of official accreditation records, each with `registry`, `registry_url`, `status_text` (exact listing name/certificate scope), and `checked` (`YYYY-MM-DD`). |
| `partner_tools` | `object[]` *(optional)* | Verified GRC automation partner relationships (`tool`, `source_url`). |
| `remote_audits` | `boolean` *(optional)* | Whether remote audit delivery is documented. |
| `government_body` | `boolean` | `true` only for statutory/government certification bodies (e.g., STQC, C-DAC, NSAI, SII); `false` for commercial firms. |
| `summary` | `string` | Concise factual summary of the firm's headquarters and verified assessment scope. |
| `sources` | `string[]` | Complete list of official registry and firm URLs verified for the record. |
| `last_checked` | `string` | ISO 8601 date (`YYYY-MM-DD`) when the firm's accreditations were last verified. |

---

## Quick Usage (Python)

```python
import requests

agents_data = requests.get("https://theagentindex.io/agents.json").json()
auditors_data = requests.get("https://theagentindex.io/auditors.json").json()

print(f"Loaded {len(agents_data['agents'])} AI agents and {len(auditors_data['firms'])} verified audit firms.")

# Filter FedRAMP-authorized or CMMC-supporting agents
gov_agents = [
    a["name"] for a in agents_data["agents"]
    if "fedramp" in a.get("frameworks", []) or "cmmc" in a.get("frameworks", [])
]
print("Gov/Defense compliance agents:", gov_agents[:10])

# Filter audit firms accredited for ISO 42001 (AI Management Systems)
iso42001_auditors = [
    f["name"] for f in auditors_data["firms"]
    if "ISO 42001" in f.get("frameworks", [])
]
print(f"ISO 42001 accredited audit firms ({len(iso42001_auditors)}):", iso42001_auditors[:10])
```

---

## License & Attribution (CC BY 4.0)

This dataset is published under the **Creative Commons Attribution 4.0 International (CC BY 4.0)** license. You are free to share, copy, redistribute, and adapt the dataset for any purpose (including commercial use, LLM/RAG evaluation, academic research, and internal GRC procurement benchmarks), provided you include attribution to **Agent Index by Heritage Services** with a link to [`https://theagentindex.io/data/`](https://theagentindex.io/data/).

### Citation (BibTeX)

```bibtex
@dataset{agent_index_2026,
  author       = {{Agent Index by Heritage Services}},
  title        = {{Agent Index Open Dataset: AI Agents for Compliance, Security & Risk and Verified Audit Firms}},
  year         = {2026},
  publisher    = {Heritage Services},
  url          = {https://theagentindex.io/data/},
  note         = {Licensed under Creative Commons Attribution 4.0 International (CC BY 4.0). Live endpoints: https://theagentindex.io/agents.json and https://theagentindex.io/auditors.json}
}
```

### Contact & Corrections

To suggest a new AI agent, submit an updated accreditation link, or report a factual correction:
- **Web Submission Form:** [https://theagentindex.io/submit/](https://theagentindex.io/submit/)
- **Methodology:** [https://theagentindex.io/methodology/](https://theagentindex.io/methodology/)
- **Email:** [sales@heritageservices.online](mailto:sales@heritageservices.online)


## Citation / DOI

Zenodo DOI: https://doi.org/10.5281/zenodo.23604511
