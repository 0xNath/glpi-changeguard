# glpi-changeguard: notes for coding agents

Change Freeze Windows, CI Collision Detection, Deterministic Risk Scoring & CAB Review plugin for GLPI 11 and 12.

See [`CLAUDE.md`](CLAUDE.md) for the full project rulebook.

## Essentials

- Answer the maintainer in **French**; write code, comments, docs, and commit messages in **English**.
- PHP >= 8.2, `declare(strict_types=1);`, GPL-3.0-or-later, plugin key `changeguard`, namespace `GlpiPlugin\Changeguard`.
- Native **GLPI 11/12 Tabler/Bootstrap** UI (`--tblr-*`, `card`, `btn`, `badge`, `table`, `ti ti-*`), strict CSP (`script-src 'self'`, `style-src 'self'` — zero inline scripts or inline `style=` attributes).
- Every hook and external integration (`glpi-hive`, Dynatrace, `glpi-approvalflow`, `glpi-realtime`, `glpi-siem-bridge`) MUST be **fail-open**.
- Secrets (such as `dynatrace_api_token`) MUST be registered in `Hooks::SECURED_CONFIGS` and never logged.
- Always run `php -l` on all PHP files and execute all `plugin/tests/*_test.php` suites before committing.
- Pin all GitHub Actions in `.github/workflows/` to full commit SHAs.
