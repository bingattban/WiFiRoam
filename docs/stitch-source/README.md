# Stitch design code — WiFiRoam

This directory contains the **code-only** import of the owner-supplied Stitch export, not the live application. All 446 HTML variants are preserved as sanitized design references (desktop, mobile, LTR/RTL and operational states). The surrounding input image files and embedded raster/logo/illustration payloads were not imported. Inline SVG illustrations, external font/CDN links, prototype scripts, dynamic actions, raw form submissions and clickable mock navigation were removed. The local `reference.css` is built from the pinned Tailwind dependency and the shared project tokens; it allows offline source/layout inspection. Icon names are retained as design metadata. Live pages use existing local Lucide Vue components and a Wi-Fi code icon instead of the excluded embedded logo.

**Do not publish or mount these HTML references in the live application.** Text and example values in them are design examples, not real financial, network, health or session data; all their interactive controls are inert. `frontend/src/` contains the real integrated Vue components, with existing API, RBAC and data handling. `hotspot/v1/` contains local router-safe templates with existing RouterOS form actions/variables. The design system document is the original design guidance; its external-image and prototype-asset recommendations are superseded by the owner's code-only directive.

- `SCREEN_INVENTORY.tsv`: exact export entry, title, language/direction, identifiable UI ID, variant classification, original/source hashes and removal counts.
- `SCREEN_RUNTIME_MAPPING.tsv`: associated live component for 358 original mapped variants and adapted runtime counterparts for all 88 previously reference-only variants. Mapping does not certify exact variant parity, live hardware or field results.
- `REMAINING_INTEGRATION_REPORT.md`: follow-up implementation, evidence, boundary conditions and qualification gates.
- `FOLLOWUP_CHANGE_MANIFEST.tsv`: file-level changes against Stitch code-only baseline.
- `DESIGN_SYSTEM.md`: original textual design system.
- `screens/`: sanitized HTML code; all file paths preserved by folder name, no screenshots.
- `reference.css`: offline reference styles built locally, not imported by the production SPA bundle.

To reimport from the original export from the repository root (only into this reference directory):
```bash
python3 infra/scripts/import-stitch-screens.py /path/to/stitch_export.zip
cd frontend
npm ci
npx --no-install tailwindcss --config tailwind.config.js --content '../docs/stitch-source/screens/**/*.html' --input src/style.css --output ../docs/stitch-source/reference.css --minify
cd ..
python3 infra/scripts/verify-stitch-source.py
```

No CDN or illustrative image is required by the integrated code.
