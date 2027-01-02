# GoPhish operator helper add-on

Status: **mounted live on `ocr-prod` 2 January 2027** (`~/gophish/docker-compose.yml`
and `~/gophish/theme/templates/base.html`; backups
`docker-compose.yml.bak-before-ops-helper-20270102` and
`base.html.bak-before-ops-helper-20270102`). The `gophish` container was
recreated; the JS/CSS assets return HTTP 200 from the container and the base
template includes both tags. Not yet opened in a browser session by hand.

`swocts-ops.js` and `swocts-ops.css` add a collapsible **Before you launch**
panel to the GoPhish Dashboard (`/`) and Campaigns (`/campaigns...`) pages:

- copy buttons for the landing bases:
  `https://gophish.swocts.com/landing`,
  `https://sim.secure-vault.me/landing`,
  `https://sim.bankingai.cloud/landing`;
- the preflight checklist (cohort/consent, capture flags 0/0, strict-TLS
  external vs internal sink, HTTPS landing URL, approval record, send-by date,
  OpenGRC evidence/Reporting);
- quick links to OpenGRC, Beyond baseline, Reporting and ARTEX.

It is **static client-side hints only**: no API calls, no campaign or target
data, no secrets, and checklist ticks are stored in the operator's browser
(`localStorage`, key `sw-ops-checklist-v1`). The files are additive and do not
modify the existing SWOCTS theme files.

## Mounting (reference / re-apply after a theme overwrite)

The live theme mounts individual files in `~/gophish/docker-compose.yml`
(`gophish` service). Copy the two files to the host and add the mount and tags:

```bash
# on ocr-prod (back up first)
cp swocts-ops.js  ~/gophish/theme/static/js/swocts-ops.js
cp swocts-ops.css ~/gophish/theme/static/css/swocts-ops.css
```

In `~/gophish/docker-compose.yml` under the `gophish` service volumes, add:

```yaml
      - ./theme/static/js/swocts-ops.js:/opt/gophish/static/js/swocts-ops.js:ro
      - ./theme/static/css/swocts-ops.css:/opt/gophish/static/css/swocts-ops.css:ro
```

In `~/gophish/theme/templates/base.html`:

```html
<!-- in <head>, after swocts-brand.css -->
<link href="/css/swocts-ops.css" rel="stylesheet" type="text/css">

<!-- after swocts-brand.js -->
<script src="/js/swocts-ops.js"></script>
```

Then recreate the `gophish` container (`docker compose up -d gophish`) and open
the Dashboard and Campaigns pages to confirm the panel appears. Keep the
existing theme edits by the other window intact; if the compose/theme files
are being edited concurrently, apply these three additive changes after that
change settles.

## Notes

- If the landing domains change, update `LANDING_URLS` at the top of
  `swocts-ops.js` and remount.
- The links use the authenticated internal hostnames (`opengrc.swocts.com`,
  `reporting.swocts.com`, `artex.swocts.com`); they require the normal
  Authentik session.
- Rollback: remove the two mount lines and the link/script tags, then recreate
  the `gophish` container. No database or GoPhish object changes are involved.
