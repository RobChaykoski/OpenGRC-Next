# 0068 - Grafana Network Weathermap NG is a companion tool, not an OpenGRC dependency

- Status: accepted
- Date: 2026-12-26

## Context

`allamiro/grafana-network-weathermap-ng` (v1.8.19, inspected 2026-12-26) is an
actively maintained, community-signed Grafana panel plugin for drawing network
topologies with live metrics. It is a good operational weathermap: in-panel
editing, colour scales, incident replay, bundled icons, hostile-option and URL
sanitisation tests, release provenance attestations and an SBOM. It is
Apache-2.0, which `docs/OSS-POLICY.md` allows, and it has no telemetry or backend
component.

It is still a poor fit as part of OpenGRC:

- **Runtime mismatch.** It is a Grafana 11+ panel plugin built on React 18 and
  `@grafana/{data,runtime,ui}`. OpenGRC is Laravel 13 + Filament 4 + Livewire 3
  with Alpine and Vite, and already ships Cytoscape for graphs
  (`resources/js/data-map.js`, ADR 0063). Using the plugin would require running
  Grafana and a metrics store alongside OpenGRC.
- **Product boundary.** ADR 0058 considered a Grafana-only view, kept it as a
  phase-1 operations view, and rejected it as the control-owner investigation
  surface. Live link utilisation is not the governed flow/risk graph, and the
  map model is Grafana dashboard JSON with no relationship to OpenGRC assets,
  controls, risks or findings. ADR 0002 keeps training and lab content in
  OpenCyberRange.
- **Asset licensing.** The code is Apache-2.0, but `NOTICE` states that several
  bundled vendor logos (`dynfi`, `ruckus`, `stormshield`) were taken from vendor
  websites with no free licence, and the official AWS/Azure/GCP icon packs are
  deliberately excluded for licensing reasons. Redistributing or vendoring the
  icon set would create a copyright and trademark risk that an ADR 0068
  implementation should not carry by default.
- **Dependency hygiene.** The build pulls a large npm tree, runs
  `patch-package` in `postinstall`, and contains locally vendored patched copies
  of `braces` and `deepmerge`. Vendoring it would conflict with OpenGRC's
  dependency and lockfile rules.

## Decision

1. **Do not add the plugin to OpenGRC dependencies, containers, or Compose
   stacks, and do not vendor its code or icons.** OpenGRC does not require
   Grafana to operate.
2. **Keep it as an optional companion view and OpenCyberRange lab demo.** An
   operator who already runs Grafana may use the plugin for a NOC view and link
   to it from a runbook or evidence note. Any evidence that must reach OpenGRC
   enters through the existing evidence import path, not by embedding Grafana.
3. **Build OpenGRC's topology view on the existing stack.** Future network/flow
   views use the Cytoscape-based data map and the phased plan in ADR 0058. The
   plugin's editor, threshold and replay interactions may inform design; no code
   or bundled assets are copied.
4. **Revisit only with a new decision.** A future integration needs a supported
   Grafana surface, a licence review of bundled icons, and Apache-2.0 `NOTICE`
   retention if any code or assets are redistributed.

## Consequences

- OpenGRC keeps one runtime and does not inherit Grafana, Prometheus or the
  plugin's npm supply chain.
- The icon licensing risk stays outside the repository.
- Users who want a live weathermap run the plugin as a separate service; the
  OpenGRC console remains the system of record for controls, risks and evidence.
