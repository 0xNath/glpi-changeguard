# glpi-changeguard

[![CI](https://github.com/0xNath/glpi-changeguard/actions/workflows/ci.yml/badge.svg)](https://github.com/0xNath/glpi-changeguard/actions/workflows/ci.yml)
[![GLPI](https://img.shields.io/badge/GLPI-11%20%7C%2012-007ec6.svg)](https://glpi-project.org/)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D%208.2-777bb4.svg)](https://www.php.net/)
[![License: GPL v3+](https://img.shields.io/badge/License-GPLv3%2B-blue.svg)](LICENSE)

**ChangeGuard** is an open-source **Change Freeze Windows, CI Collision Detection, Deterministic Risk Scoring & CAB Review** plugin for **GLPI 11 and 12**.

Designed with a native **GLPI 11/12 Tabler/Bootstrap UI**, strict Content Security Policy (`script-src 'self'`, `style-src 'self'`), encrypted secret storage (`Hooks::SECURED_CONFIGS`), and fail-open integrations across the GLPI operational ecosystem.

## Features

1. **Entity-Scoped & Recurring Freeze Windows (`src/FreezeWindow.php`)**
   - Supports one-off, daily, weekly (including overnight spans), monthly day ranges, Nth weekday of month, and year-wrapping ranges (`12-20..01-05`).
   - Built-in presets for **Payroll**, **Fiscal Year-End Close**, and **Peak Retail / Black Friday**.
   - Entity hierarchy inheritance (`is_recursive`) with `warn` or `block` enforcement on GLPI `Change` (`pre_item_add` / `pre_item_update`) unless an approved, non-expired emergency waiver exists.
2. **Automatic CI Collision Detection (`src/CollisionDetector.php`)**
   - Flags overlapping Changes targeting the same Configuration Items, assets, or services within the same maintenance window.
   - Computes shared CIs, overlap duration in minutes, and sorts conflicts by highest CI criticality.
3. **Deterministic + AI-Assisted Risk Scorer (`src/RiskScorer.php`)**
   - Transparent 0–100 deterministic score combining:
     - Freeze-window overlap (0–25)
     - CI criticality & collision count (0–25)
     - Recent **Dynatrace Problems** on target entities via read-only API v2 (0–20)
     - Rollback plan presence & verification (0–15)
     - Past incident rate on same category/CI (0–15)
   - Risk tiers (`low`, `medium`, `high`, `critical`) automatically map to required approval levels (`standard`, `team_lead`, `cab_review`, `ecab_executive`) and integrate with `glpi-approvalflow`.
   - Optional fail-open AI risk rationale from `glpi-hive` (purely advisory — never mutates the deterministic score).
4. **CAB Dossier & Audited Emergency Waivers (`src/CabDossier.php`, `src/Waiver.php`, `front/cab.php`)**
   - Structured CAB review summary with completeness checklist (impact assessment, rollback plan, testing evidence, freeze status, CI collisions, Dynatrace health).
   - Native GLPI Tabler view plus one-click **JSON** and **Markdown** exports.
   - Emergency freeze waivers with mandatory justification, expiry timestamp, and fail-open audit logging to `glpi-siem-bridge` + live alerts via `glpi-realtime`.

## Screenshots

Captured directly from a live GLPI 12.0.2 instance:

### CAB Review & Risk Dossier
![ChangeGuard CAB Dashboard](docs/img/cab-dashboard.png)

### Plugin Configuration
![ChangeGuard Configuration](docs/img/config.png)

## Installation

1. Copy `plugin/` into your GLPI `plugins/changeguard/` directory:
   ```bash
   cp -r plugin /var/www/glpi/plugins/changeguard
   ```
2. Install and enable **ChangeGuard** from **Setup → Plugins** in GLPI 11 or 12.
3. Configure freeze enforcement and optional integrations under **Setup → Plugins → ChangeGuard**.

## Verification & Local Tests

```bash
# Syntax check all PHP files
find plugin -type f -name '*.php' -exec php -l {} +

# Run all unit test suites
for f in plugin/tests/*_test.php; do php "$f"; done
```

## Documentation

- [Architecture](docs/architecture.md)
- [Security](docs/security.md)
- [Ecosystem Integrations](docs/integrations.md)
- [Roadmap](docs/roadmap.md)

## License

GNU General Public License v3.0 or later ([LICENSE](LICENSE)).
