# 0067 - Navigate by GRC domain, not by a flat register list

- Status: accepted
- Date: 2026-12-25

## Context

The app panel had 51 visible destinations. The Registers group held 22 of
them and mixed governance records, risk work, evidence, assurance reports,
asset and data registers, privacy requests and framework mappings. Risk,
Vendor Management and Trust Center sat outside every group, so the three most
important decisions in the product looked like afterthoughts. Users could not
tell whether "Coverage" was a report, a register or a compliance score.

ADR 0065 made Practice the operational truth and rejected framework-first
navigation. Grouping by the GRC domain does not reverse that: Practices stays
first in Compliance, and the group names tell a reader which part of the
programme a screen belongs to before they know the jargon.

The three roles remain admin, editor and viewer (ADR 0007). Navigation is not
an authorization control; the policy still decides whether a screen or action
is allowed. The Trust Center manager remains admin-only and the app does not
advertise it to editors or viewers.

## Decision

1. **Use the GRC domains as the app navigation groups**, in operating order:
   - **My work** - personal queues: tasks, policies, attestations, approvals,
     approval requests.
   - **Governance** - programme scope, policies, policy gaps, exceptions,
     document templates, guidance and advisories, regulatory changes, trust
     center.
   - **Risk** - risk register, findings, remediation tasks, vendor management.
   - **Compliance** - practices, frameworks, controls, how we meet it, what
     applies to us, assurance matrix, framework mappings, audits, GRC assistant.
   - **Assurance** - evidence, checklists, exercises, assurance reports.
   - **Registers** - assets, applications, data assets, data flows, software
     inventory, AI systems, service accounts and keys, privacy requests.
   - **Access** - overview, protected resources, access policies, access grants,
     access reviews.
   - **Exposure** - data exposure, asset coverage, detection quality, network
     posture, discovery scans, discovery findings.
2. **Keep the Dashboard and the admin-only Administration link at the top.**
   The Dashboard is the landing page; Administration is the hand-off to the
   admin panel. Nothing else sits ungrouped.
3. **Keep derived views behind their parent register.** The risk heat map, data
   map, mapping coverage report, assurance outcome, security architecture view,
   policy acknowledgements and other read-only reports stay hidden from the menu
   and are reached from the parent record page, so the menu names places to work
   rather than every chart.
4. **Give each group a stable sort order.** Sort numbers are spaced by ten so a
   new item can be inserted without renumbering the group. The order inside each
   group is part of the tested contract in
   `tests/Feature/NavigationStructureTest.php`.
5. **Use sentence case for labels and specific names for ambiguous screens.**
   "Risk" becomes "Risk register"; "Coverage" becomes "Assurance matrix";
   "Vendor Management" becomes "Vendor management"; "Trust Center" becomes
   "Trust center"; "Policy gaps", "Evidence" and the other registers keep their
   existing operational names. Admin settings use the same case ("Mail
   templates", "Risk settings", "Vendor portal") and the obvious typos are
   corrected ("Taxonomy types", "Vendor users", "Activity log").
6. **Translate group labels in every shipped locale.** The new keys are in
   `lang/en`, `lang/es`, `lang/fr` and `lang/hr`. A missing translation falls
   back, but the group structure is kept aligned.

## Consequences

- The app sidebar is eight scannable groups instead of a flat register list, and
  every group is small enough to read without scrolling past 22 rows.
- A founder reaches Practices first in Compliance; an auditor can go straight to
  Assurance, Registers or Access; a risk owner works in Risk; an access
  administrator works in Access.
- The hidden report pages are still reachable and remain authorized by their
  own policies. No route was removed and no record became inaccessible.
- The navigation is a tested contract. Adding a resource now requires choosing a
  group and a sort, and the test fails if an item is left ungrouped or a group
  grows past nine items.
- The admin panel remains a separate panel and keeps its own groups; only labels
  and tool names were cleaned up.
- Role-based visibility still comes from `canAccess()` and policies. A menu item
  hidden from an editor is a usability choice, not the security boundary; the
  authorization matrix tests continue to cover the negative paths.

## Alternatives considered

- **One flat Registers group with collapsible sub-groups.** Rejected: Filament
  navigation groups are one level, and long collapsible lists still hide the
  governance/risk/compliance distinction the user needs.
- **Group by role (Privacy, Auditor, Administrator).** Rejected: roles overlap and
  an object has one home; duplicating a register under several roles makes
  ownership and permissions ambiguous.
- **Hide most registers and expose only dashboards.** Rejected: a dashboard
  without a reachable record is a dead end, and the system of record must let a
  user open the underlying evidence.
- **Add a new fourth role or per-item permissions to hide items.** Rejected by
  ADR 0007; the three-role model and policies stay.
