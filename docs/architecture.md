# Architecture

`glpi-changeguard` is structured as a pure PHP >= 8.2 GLPI 11/12 plugin under `plugin/` with PSR-4 namespace `GlpiPlugin\Changeguard`.

## Component Overview

```
GLPI Change (pre_item_add / pre_item_update / item_add / item_update)
        │
        ▼
  plugin/hook.php (fail-open guard)
        │
        ▼
  ChangeGuardEngine
   ├── FreezeWindow        (entity-scoped + recurring calendar overlap)
   ├── Waiver              (emergency freeze override lifecycle & validation)
   ├── CollisionDetector   (overlapping Changes targeting shared CIs)
   ├── RiskScorer          (deterministic 0-100 score + tier -> approval level)
   │     ├── DynatraceClient (optional read-only Problems API v2)
   │     └── HiveAdapter     (optional advisory AI rationale)
   ├── CabDossier          (checklist, completeness %, JSON/Markdown/Tabler HTML)
   └── Fail-open Adapters  (ApprovalFlowAdapter, RealtimeAdapter, SiemBridgeAdapter)
```

## Database Schema

Installed via `plugin/hook.php`:

1. **`glpi_plugin_changeguard_freezewindows`**: Stores entity-scoped freeze windows (`entities_id`, `is_recursive`), enforcement mode (`warn` / `block`), preset (`payroll`, `fiscal_close`, `peak_retail`, `custom`), recurrence type, JSON `recurrence_rule`, and timezone.
2. **`glpi_plugin_changeguard_waivers`**: Stores emergency freeze waivers bound to `changes_id`, optional `freezewindows_id`, `requested_by`, `approved_by`, mandatory `justification`, `status`, and `expires_at`.
3. **`glpi_plugin_changeguard_riskassessments`**: Caches the latest deterministic risk assessment (`score`, `tier`, `approval_level`, `breakdown_json`, `ai_rationale`, `collisions_count`, `freeze_status`) per Change.

## Deterministic Risk Scoring Model

Total score is clamped to `[0, 100]` across five transparent factors:

| Factor | Max Points | Basis |
|--------|-----------:|-------|
| Freeze-window overlap | 25 | `block` (25), `warn` (15), `waived` (10), `clear` (0) |
| CI criticality & collisions | 25 | Highest CI criticality (0–15) + 5 pts per colliding Change (max 10) |
| Dynatrace Problems | 20 | Open problems (12 + 4/extra, max 20) or recent resolved (5/each, max 10) |
| Rollback plan quality | 15 | Missing (15), brief/unverified (7), documented >= 40 chars or verified (0) |
| Past incident rate | 15 | 0 (0), 1–2 (5), 3–5 (10), >5 (15) |

| Score | Tier | Default Approval Level |
|------:|------|------------------------|
| 0–24 | `low` | `standard` |
| 25–49 | `medium` | `team_lead` |
| 50–74 | `high` | `cab_review` |
| 75–100 | `critical` | `ecab_executive` |
