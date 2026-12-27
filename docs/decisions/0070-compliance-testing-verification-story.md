# 0070 - The interface tells the compliance, testing and verification story

- Status: accepted
- Date: 2026-12-26

## Context

OpenGRC grew from a framework-and-control register into a wider engine for
compliance, testing and verification. The interface still described a small
GRC web application, described the product as not ready for production in the
intro widget, and called the assistant the "GRC assistant". Navigation groups
were already domain-based (ADR 0067), but the sign-in screen, dashboard and
about page did not explain how the parts form one operating loop.

The OpenGRC name and logo remain trademarks of OpenGRC, LLC (`TRADEMARKS.md`).
Renaming the product is a separate decision with its own trademark, URL,
settings and migration work; this change updates the story the interface tells,
not the product name.

## Decision

1. **Use one shared narrative in the interface:** OpenGRC is the engine for
   compliance, testing and verification. The three pillars are Compliance (know
   what applies and how you meet it), Testing (prove the control operates) and
   Verification (know it still holds).
2. **Keep the story copy in `lang/{en,es,fr,hr}/story.php`** so every surface
   uses the same words and all shipped locales stay aligned.
3. **Show the story on the sign-in screen, dashboard, About page, welcome page,
   trust-center footer, vendor sidebar and error/password-reset pages.** The
   dashboard story widget shows permission-aware pillar links and counts, and a
   short first-run walkthrough when no controls or audits exist yet.
4. **Name the assistant by the domain it serves:** `GRC assistant` becomes
   `Compliance assistant`, including its navigation label, page title and system
   prompt.
5. **Make the public root show the story to guests.** Guests see the welcome
   page; authenticated users continue to land in the app dashboard.

## Consequences

- The interface explains why compliance, testing and verification records belong
  together instead of presenting a list of registers.
- The dashboard story widget is a read-only narrative; it does not replace the
  outcome metrics or the continuous-verification widget that carry the facts.
- Changing the story copy is a translation change in one file, not a search
  across views.
- A product rename remains open and would supersede this decision for naming,
  brand assets, settings and trademarks.
