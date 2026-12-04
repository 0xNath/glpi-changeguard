# CLAUDE.md — Project Rulebook for glpi-changeguard

## Mission

`glpi-changeguard` is a GLPI 11 & 12 plugin providing:
1. Entity-scoped and recurring Change freeze calendars (`warn` / `block`) with audited emergency waivers.
2. Automatic CI collision detection across overlapping maintenance windows.
3. Deterministic 0–100 risk scoring (with read-only Dynatrace Problems v2 and optional advisory `glpi-hive` AI rationale).
4. Structured CAB review dossiers (Tabler HTML, JSON, Markdown) integrated fail-open with `glpi-approvalflow`, `glpi-realtime`, and `glpi-siem-bridge`.

## Non-Negotiable Engineering Rules

- **Fail-open everywhere**: Plugin initialization (`setup.php`), GLPI hooks (`hook.php`), and all external/sibling integrations must catch `\Throwable` and fail open so GLPI Change management is never broken by an internal or network error.
- **Deterministic score integrity**: AI rationale from `glpi-hive` is strictly advisory text and must never modify the deterministic 0–100 risk score or risk tier.
- **Read-only Dynatrace access**: Only HTTP `GET` against `/api/v2/problems` over HTTPS with TLS peer verification and short timeouts. API token stored via `Hooks::SECURED_CONFIGS`.
- **Native GLPI 11/12 Tabler UI & Strict CSP**: Use Tabler/Bootstrap classes (`card`, `btn`, `badge`, `table`, `ti ti-*`, `--tblr-*`). Never emit inline `<script>`, inline `on*=` handlers, or inline `style=` attributes. Escape all dynamic HTML with `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.
- **Verification**: Run `php -l` on every `.php` file and run every `plugin/tests/*_test.php` before pushing. Every bug fix must ship with a regression test.
- **CI Hygiene**: Pin all GitHub Actions to full commit SHAs and test PHP 8.2, 8.3, and 8.4.
