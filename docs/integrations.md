# Ecosystem Integrations

All integrations in `glpi-changeguard` are **optional and strictly fail-open**. When a sibling plugin or external service is not installed, disabled, or temporarily unreachable, ChangeGuard continues operating cleanly with its core deterministic logic.

## 1. Dynatrace (Read-Only Problems API v2)

- **Class**: `GlpiPlugin\Changeguard\Integrations\DynatraceClient`
- **Access**: Strictly `GET /api/v2/problems` scoped to target entity IDs (`problems.read` token scope only).
- **Role**: Counts open and recently resolved problems on target hosts/services over the configured lookback window (default 24h) and feeds up to 20 points into `RiskScorer`.

## 2. `glpi-hive` (Advisory AI Risk Rationale)

- **Class**: `GlpiPlugin\Changeguard\Integrations\HiveAdapter`
- **Role**: Requests a concise natural-language risk summary for CAB reviewers based on the deterministic breakdown.
- **Invariant**: AI output is strictly advisory text displayed in the CAB dossier and **never** alters the deterministic 0–100 risk score or risk tier.

## 3. `glpi-approvalflow` (Risk-Based Approval Routing)

- **Class**: `GlpiPlugin\Changeguard\Integrations\ApprovalFlowAdapter`
- **Role**: Maps ChangeGuard risk tiers to approval workflow levels:
  - `low` → `standard`
  - `medium` → `team_lead`
  - `high` → `cab_review`
  - `critical` → `ecab_executive`

## 4. `glpi-realtime` (Live Operational Alerts)

- **Class**: `GlpiPlugin\Changeguard\Integrations\RealtimeAdapter`
- **Events published**:
  - `changeguard.freeze_blocked`
  - `changeguard.collision_detected`
  - `changeguard.waiver_approved`
  - `changeguard.risk_scored`

## 5. `glpi-siem-bridge` (Security & Governance Audit Trail)

- **Class**: `GlpiPlugin\Changeguard\Integrations\SiemBridgeAdapter`
- **Events emitted**:
  - `changeguard.waiver.approved` (`high`)
  - `changeguard.waiver.rejected` (`medium`)
  - `changeguard.waiver.revoked` (`high`)
  - `changeguard.freeze.blocked` (`medium`)
  - `changeguard.freeze.waived` (`high`)
  - `changeguard.risk.elevated` (`medium` / `high`)
