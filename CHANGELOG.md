# Changelog

All notable changes to `glpi-changeguard` are documented in this file.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
