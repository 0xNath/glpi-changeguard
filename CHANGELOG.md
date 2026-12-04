# Changelog

All notable changes to `glpi-changeguard` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] - 2026-12-04

### Added
- **Change & Freeze Calendar RFC 5545 `.ics` Exporter (`src/CalendarExporter.php`)**: standards-compliant `.ics` feed exporting entity freeze windows (including recurring rules) and scheduled CAB changes with CRLF `\r\n`, 75-octet UTF-8 safe folding, UTC timestamps, deterministic UIDs, and risk-tier/enforcement categories.
- **Rollback Plan Quality Linter (`src/RollbackLinter.php`)**: 0–100 `rollback_readiness` scoring across five operational completeness controls (explicit backout steps, verification check, estimated duration/RTO, data/backup recovery note, owner contact) with actionable missing-item checklists integrated directly into `RiskScorer` and `CabDossier`.
- **Change Velocity & DORA Metrics Analyzer (`src/ChangeMetrics.php`)**: computes Change Failure Rate (CFR % and DORA band), Emergency Waiver Ratio %, Freeze-Collision Prevention counts, Average Risk Score by category/entity, and chronological monthly volume trend, with OWASP CSV formula-injection safe export (`=`, `+`, `-`, `@`, `\t`, `\r`, `\n`).
- **Enhanced Native Tabler CAB & Metrics UI (`front/cab.php`, `public/css/changeguard.css`, `public/js/changeguard.js`)**: DORA KPI cards (Change Failure Rate, Emergency Waiver Ratio, Active Freezes, Rollback Quality), per-dossier Rollback Quality badge and linter checklist, one-click `.ics` Freeze Calendar download (`?format=ics`), and CSV audit export (`?format=csv`) under strict CSP.
- **GLPI 12 Compatibility & Unit Tests**: added `calendar_exporter_test.php`, `rollback_linter_test.php`, `change_metrics_test.php`, and `glpi12_compat_test.php` (verifying `plugin_init_changeguard()` succeeds when `Hooks::CSRF_COMPLIANT` is undefined).

### Changed
- Explicitly guarded `Hooks::CSRF_COMPLIANT` in `plugin/setup.php` and `\Session::getNewCSRFToken()` in `plugin/front/cab.php` and `plugin/front/config.form.php` for GLPI 12 compatibility.
- Bumped plugin version to `0.2.0`.

## [0.1.0] - 2026-12-04

### Added
- Entity-scoped and recurring Change freeze windows (`FreezeWindow`) with `warn` and `block` enforcement, entity hierarchy inheritance, overnight window support, and Payroll / Fiscal Close / Peak Retail presets.
- Automatic CI collision detection (`CollisionDetector`) flagging overlapping Changes on shared CIs, sorted by CI criticality and overlap duration.
- Deterministic 0–100 Change risk scorer (`RiskScorer`) combining freeze overlap, CI criticality & collisions, read-only Dynatrace Problems v2 (`DynatraceClient`), rollback plan quality, and past incident history, with risk tiers (`low`, `medium`, `high`, `critical`) mapped to approval levels.
- Optional fail-open AI risk rationale via `glpi-hive` (`HiveAdapter`) without altering the deterministic score.
- Structured CAB Review Dossier (`CabDossier`) with checklist completeness, readiness verdict, JSON/Markdown exports, and strict-CSP native GLPI 11/12 Tabler UI (`front/cab.php`, `front/config.form.php`).
- Audited emergency freeze waivers (`Waiver`) with fail-open event emission to `glpi-siem-bridge` and live notifications to `glpi-realtime`, plus tier-to-approval routing for `glpi-approvalflow`.
- GLPI 11 & 12 fail-open `setup.php` & `hook.php` with `Hooks::SECURED_CONFIGS` encryption for the Dynatrace API token.
- Comprehensive PHP unit test suite (`plugin/tests/*_test.php`) and GitHub Actions CI across PHP 8.2, 8.3, and 8.4.
