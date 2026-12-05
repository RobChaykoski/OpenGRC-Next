# 0065 - Practice-first model with four language layers and a publishing gate

- Status: accepted
- Date: 2026-12-05
- Supersedes: nothing
- Related: ADR 0009 (continuous monitoring), ADR 0013 (curated links),
  ADR 0047 (access rules), ADR 0063 (governance data map)

## Context

OpenGRC is aimed at organisations with ten to two thousand people that do not
have a GRC team. The people using it are IT managers, sysadmins, founders,
school IT staff, healthcare administrators and MSP operators. They need to know
what to do, why it matters, how to prove it, and which framework requirement it
supports. They do not start with a control catalogue.

The previous model led with frameworks and controls. That is accurate for an
auditor and hostile to everyone else. It also produced a menu of fifty-six
destinations and a risk that the product becomes a very good GRC tool for people
who already understand GRC.

The opposite failure is just as bad: translating everything into plain language
loses legal, technical and compliance meaning. Consent is not "get permission".
Data minimisation is not the same as the HIPAA minimum-necessary standard. A
crosswalk is not equivalence.

## Decision

1. **Practice is the operational truth.** A practice is the work someone does:
   protect employee accounts, keep systems updated, review vendor security.
   Controls, frameworks, metrics and evidence are views or support around it.
   The `practices` table is the primary register; a framework is a mapping, not
   the starting screen.

2. **Language is a view, not a copy of the data.** Four layers are normalised in
   `language_layers` and `language_contents`:

   - Business: what we are trying to achieve.
   - Operational: what needs to be done.
   - Technical: the systems, settings and tools.
   - Compliance: the exact framework references.

   The same canonical object owns all four. Nothing is duplicated per audience.
   The polymorphic `language_contents` table means every user-facing model can
   adopt the pattern without a column per language.

3. **Required layers depend on the entity.** `config/language_layers.php` maps
   each entity to required layers. A practice requires all four. A risk will
   require business and operational; technical and compliance are optional. An
   evidence record will require all four. A framework requires compliance only.
   The publishing gate checks the required set, not a universal one.

4. **Publishing is the gate, not drafting.** Drafts, imports and legacy records
   can be incomplete. A practice can become active only through
   `PracticePublisher`, which runs `LanguageValidator` and refuses publication
   with layer-specific errors. The same rule will apply to controls, risks,
   findings and metrics as they adopt the trait.

5. **Framework identifiers belong in the compliance layer.** Business and
   operational titles may not contain `SOC 2 CC6.3`, `ISO 27001 A.5.17`,
   `NIST PR.AA` or equivalent. The compliance layer is where those references
   are expected. This preserves traceability without making `A.5.17` the first
   thing a founder sees.

6. **Plain language is checked, not assumed.** The validator checks required
   fields, framework-free titles, banned jargon, acronym expansion, action verbs,
   concrete proof examples and a Flesch-Kincaid grade. A grade above twelve is an
   error; above ten is a warning. The score is published with the object:
   Bronze at 60, Silver at 80, Gold at 95.

7. **Evidence is reusable.** `evidence_practice` attaches one evidence record to
   many practices; `practice_control` attaches one practice to many controls.
   One proof can support many practices and many framework requirements. This is
   the main value driver against spreadsheet duplication.

8. **Relationships carry constraints.** A practice mapped to controls or carrying
   evidence cannot be deleted. Practice dependencies are checked for cycles
   before they are stored. A control mapping records `full`, `partial`, `related`
   or `gap`; "related" is never presented as "full".

9. **Readiness is derived.** Framework readiness is calculated from controls,
   practices, evidence and metrics. It is never typed into a score field. There
   is no single global compliance score; the product will show security health,
   privacy health, resilience, secure development and compliance readiness
   separately when those calculations exist.

## Consequences

- The app panel gains a Practices register and the four-layer editor. The first
  ten practices ship as drafts through `PracticeSeeder`.
- `LanguageValidator` and `PracticePublisher` are the only supported route to
  active practice content. A direct status change bypasses the gate and is a
  defect, not a feature.
- The schema is additive. Existing controls, risks and evidence are untouched;
  they adopt `HasLanguageLayers` when their gate is built.
- The compliance layer keeps the exact references. An auditor can reach
  `SOC 2 CC6.3` from the practice in one click; a founder sees "Protect employee
  accounts" first.
- The first release does not backfill four layers for every existing control.
  An audit command reports the gap instead of blocking the upgrade.

## Alternatives considered

- **Columns on every table** (`business_title`, `technical_title`, ...). Rejected:
  dozens of migrations, no locale support, and the four layers drift apart.
- **One plain-language table with no layers.** Rejected: it loses the technical
  and compliance detail that auditors and architects need.
- **A global "plain language" preference.** Rejected: different users need
  different views at the same time; a personal toggle hides the mapping from the
  auditor and the jargon from the founder.
- **Framework-first navigation.** Rejected: it reproduces the enterprise GRC
  learning curve the product is trying to remove.
- **A single compliance score.** Rejected: it creates false precision and hides
  the difference between security, privacy and resilience.

## Follow-ups

1. Adopt `HasLanguageLayers` on Control, Risk, Finding and Metric, and add their
   publishing gates.
2. Backfill the four layers for the imported control catalogue, starting with the
   practices that appear on the home screen.
3. Build the practice card and the top-three-actions experience on Home.
4. Add the derived readiness calculations and the five health views.
5. Add locale management and translation review for the language layers.
