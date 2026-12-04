# Roadmap

## v0.1.0 (Current)
- Entity-scoped & recurring freeze calendars (once, daily, weekly overnight, monthly day, monthly Nth weekday, yearly range + Payroll/Fiscal Close/Peak Retail presets).
- Automatic CI collision detector across overlapping maintenance windows.
- Deterministic 0–100 risk scorer with read-only Dynatrace Problems v2 & fail-open `glpi-hive` rationale.
- Native GLPI 11/12 Tabler CAB Dossier (HTML, JSON, Markdown) and audited emergency waivers.
- Fail-open adapters for `glpi-approvalflow`, `glpi-realtime`, and `glpi-siem-bridge`.

## v0.2.0 (Planned)
- Interactive Freeze Calendar management UI with visual monthly timeline and preset one-click installer.
- Native `Change` tab integration showing live risk score badge, colliding Changes, and inline CAB dossier.
- GLPI `Change_Item` database loader for automatic CI & Dynatrace entity ID resolution from CMDB custom fields.

## v0.3.0 (Planned)
- Post-Implementation Review (PIR) feedback loop automatically adjusting category/CI historical incident rates.
- Scheduled CAB digest report (upcoming high/critical Changes) and iCal/ICS export for freeze calendars.
- PHPStan level 8 & GLPI 11/12 container e2e test matrix in CI.
