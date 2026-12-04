<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12 — CAB Review, DORA Metrics & Waiver UI
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Changeguard\CalendarExporter;
use GlpiPlugin\Changeguard\ChangeGuardEngine;
use GlpiPlugin\Changeguard\ChangeMetrics;
use GlpiPlugin\Changeguard\Config;
use GlpiPlugin\Changeguard\FreezeWindow;
use GlpiPlugin\Changeguard\Integrations\RealtimeAdapter;
use GlpiPlugin\Changeguard\Integrations\SiemBridgeAdapter;
use GlpiPlugin\Changeguard\RollbackLinter;
use GlpiPlugin\Changeguard\Waiver;

$glpiRoot = dirname(__DIR__, 3);
if (is_file($glpiRoot . '/inc/includes.php')) {
    include $glpiRoot . '/inc/includes.php';
}

if (class_exists(\Session::class)) {
    \Session::checkRight('change', READ);
}

$changeId = isset($_GET['changes_id']) ? max(0, (int) $_GET['changes_id']) : 0;
$format = strtolower(trim((string) ($_GET['format'] ?? 'html')));
$config = Config::get();
$engine = ChangeGuardEngine::fromConfig($config);

// Handle emergency waiver approval/request submission (CSRF enforced by GLPI).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cg_waiver_action'])) {
    if (class_exists(\Session::class)) {
        \Session::checkRight('change', UPDATE);
    }

    $action = (string) $_POST['cg_waiver_action'];
    $postChangeId = max(0, (int) ($_POST['changes_id'] ?? $changeId));
    $justification = trim((string) ($_POST['justification'] ?? ''));
    $expiresAtRaw = trim((string) ($_POST['expires_at'] ?? '+4 hours'));
    $currentUserId = class_exists(\Session::class) ? (int) \Session::getLoginUserID() : 0;

    try {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expiresAt = new \DateTimeImmutable($expiresAtRaw, new \DateTimeZone('UTC'));
        $waiver = new Waiver(
            id: 0,
            changesId: $postChangeId,
            freezeWindowsId: max(0, (int) ($_POST['freezewindows_id'] ?? 0)),
            entitiesId: class_exists(\Session::class) ? (int) ($_SESSION['glpiactive_entity'] ?? 0) : 0,
            status: Waiver::STATUS_PENDING,
            requestedBy: $currentUserId,
            approvedBy: 0,
            justification: $justification,
            expiresAt: $expiresAt,
        );

        $siem = new SiemBridgeAdapter(enabled: (bool) $config['siembridge_enabled']);
        $realtime = new RealtimeAdapter(enabled: (bool) $config['realtime_enabled']);

        if ($action === 'approve' && $currentUserId > 0 && $justification !== '') {
            $approved = $waiver->approve($currentUserId, trim((string) ($_POST['decision_note'] ?? '')), $now, $siem, $realtime);
            global $DB;
            if (isset($DB) && is_object($DB) && $DB->tableExists('glpi_plugin_changeguard_waivers')) {
                $DB->insert('glpi_plugin_changeguard_waivers', [
                    'changes_id'       => $approved->changesId,
                    'freezewindows_id' => $approved->freezeWindowsId,
                    'entities_id'      => $approved->entitiesId,
                    'status'           => $approved->status,
                    'requested_by'     => $approved->requestedBy,
                    'approved_by'      => $approved->approvedBy,
                    'justification'    => $approved->justification,
                    'decision_note'    => $approved->decisionNote,
                    'expires_at'       => $approved->expiresAt->format('Y-m-d H:i:s'),
                    'decided_at'       => $approved->decidedAt?->format('Y-m-d H:i:s'),
                ]);
            }
            if (class_exists(\Session::class)) {
                \Session::addMessageAfterRedirect('Emergency waiver approved and audited.', false, INFO);
            }
        }
    } catch (\Throwable $e) {
        if (class_exists(\Session::class)) {
            \Session::addMessageAfterRedirect(
                'Waiver error: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                false,
                ERROR
            );
        }
    }

    if (class_exists(\Html::class)) {
        \Html::back();
    }
    exit;
}

// Load Change details from GLPI if available.
$changeData = [
    'id'               => $changeId,
    'name'             => $changeId > 0 ? "Change #{$changeId}" : 'CAB Review Preview',
    'entities_id'      => 0,
    'start_at'         => gmdate('Y-m-d H:i:s'),
    'end_at'           => gmdate('Y-m-d H:i:s', time() + 7200),
    'impact_content'   => '',
    'rollback_plan'    => '',
    'testing_evidence' => '',
    'items'            => [],
];

if ($changeId > 0 && class_exists(\Change::class)) {
    $glpiChange = new \Change();
    if ($glpiChange->getFromDB($changeId)) {
        $f = $glpiChange->fields;
        $changeData = [
            'id'               => (int) ($f['id'] ?? $changeId),
            'name'             => (string) ($f['name'] ?? "Change #{$changeId}"),
            'entities_id'      => (int) ($f['entities_id'] ?? 0),
            'start_at'         => (string) ($f['begin_date'] ?? $f['date'] ?? gmdate('Y-m-d H:i:s')),
            'end_at'           => (string) ($f['end_date'] ?? $f['time_to_resolve'] ?? gmdate('Y-m-d H:i:s')),
            'impact_content'   => (string) ($f['impactcontent'] ?? ''),
            'rollback_plan'    => (string) ($f['backoutplancontent'] ?? ''),
            'testing_evidence' => (string) ($f['checklistcontent'] ?? ''),
            'items'            => [],
        ];
    }
}

$windows = [];
$waivers = [];
$auditRecords = [];
global $DB;
if (isset($DB) && is_object($DB)) {
    if ($DB->tableExists('glpi_plugin_changeguard_freezewindows')) {
        foreach ($DB->request(['FROM' => 'glpi_plugin_changeguard_freezewindows', 'WHERE' => ['is_active' => 1]]) as $row) {
            $windows[] = FreezeWindow::fromArray($row);
        }
    }
    if ($changeId > 0 && $DB->tableExists('glpi_plugin_changeguard_waivers')) {
        foreach ($DB->request(['FROM' => 'glpi_plugin_changeguard_waivers', 'WHERE' => ['changes_id' => $changeId]]) as $row) {
            $waivers[] = Waiver::fromArray($row);
        }
    }
    if ($DB->tableExists('glpi_plugin_changeguard_riskassessments')) {
        foreach ($DB->request(['FROM' => 'glpi_plugin_changeguard_riskassessments', 'ORDER' => 'evaluated_at DESC', 'LIMIT' => 250]) as $row) {
            $breakdown = is_string($row['breakdown_json'] ?? null)
                ? json_decode($row['breakdown_json'], true)
                : [];
            $rbReadiness = is_array($breakdown)
                ? (int) ($breakdown['rollback_plan']['rollback_readiness'] ?? 0)
                : 0;
            $auditRecords[] = [
                'id'                 => (int) ($row['changes_id'] ?? 0),
                'name'               => 'Change #' . (int) ($row['changes_id'] ?? 0),
                'entities_id'        => 0,
                'category'           => 'Change',
                'date'               => (string) ($row['evaluated_at'] ?? gmdate('Y-m-d H:i:s')),
                'status'             => ((string) ($row['freeze_status'] ?? 'clear')) === 'block' ? 'blocked' : 'deployed',
                'freeze_status'      => (string) ($row['freeze_status'] ?? 'clear'),
                'waived'             => ((string) ($row['freeze_status'] ?? '')) === 'waived',
                'collisions_count'   => (int) ($row['collisions_count'] ?? 0),
                'risk_score'         => (int) ($row['score'] ?? 0),
                'risk_tier'          => (string) ($row['tier'] ?? 'low'),
                'approval_level'     => (string) ($row['approval_level'] ?? 'standard'),
                'rollback_readiness' => $rbReadiness,
                'failed'             => false,
            ];
        }
    }
}

$evaluation = $engine->evaluate($changeData, $windows, $waivers);
$dossier = $evaluation['dossier'];
$dossierArray = $dossier->toArray();

$currentAuditRow = [
    'id'                 => (int) $changeData['id'],
    'name'               => (string) $changeData['name'],
    'entities_id'        => (int) $changeData['entities_id'],
    'category'           => 'CAB Review',
    'date'               => (string) $changeData['start_at'],
    'start_at'           => (string) $changeData['start_at'],
    'end_at'             => (string) $changeData['end_at'],
    'status'             => $evaluation['freeze_status'] === 'block' ? 'blocked' : 'planned',
    'freeze_status'      => (string) $evaluation['freeze_status'],
    'waived'             => $evaluation['freeze_status'] === 'waived',
    'collisions_count'   => count($evaluation['collisions']),
    'risk_score'         => (int) ($evaluation['risk']['score'] ?? 0),
    'risk_tier'          => (string) ($evaluation['risk']['tier'] ?? 'low'),
    'approval_level'     => (string) ($evaluation['risk']['approval_level'] ?? 'standard'),
    'rollback_readiness' => (int) ($dossierArray['rollback_quality']['rollback_readiness'] ?? 0),
    'failed'             => false,
];

if ($auditRecords === []) {
    $auditRecords[] = $currentAuditRow;
}

$metrics = ChangeMetrics::analyze($auditRecords, count($windows));

if ($format === 'json') {
    header('Content-Type: application/json; charset=UTF-8');
    echo $dossier->toJson(true);
    exit;
}

if ($format === 'markdown' || $format === 'md') {
    header('Content-Type: text/markdown; charset=UTF-8');
    header('Content-Disposition: inline; filename="cab-dossier-' . $changeId . '.md"');
    echo $dossier->toMarkdown();
    exit;
}

if ($format === 'ics') {
    $exporter = new CalendarExporter();
    $ics = $exporter->export($windows, [$currentAuditRow]);
    header('Content-Type: text/calendar; charset=UTF-8');
    header('Content-Disposition: attachment; filename="changeguard-calendar.ics"');
    echo $ics;
    exit;
}

if ($format === 'csv') {
    $csv = ChangeMetrics::toCsv($auditRecords);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="changeguard-audit.csv"');
    echo $csv;
    exit;
}

if (class_exists(\Html::class)) {
    \Html::header('ChangeGuard — CAB Review', $_SERVER['PHP_SELF'] ?? '', 'helpdesk', 'change');
}

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$csrfToken = (class_exists(\Session::class) && method_exists(\Session::class, 'getNewCSRFToken'))
    ? \Session::getNewCSRFToken()
    : '';

$cfrBand = (string) ($metrics['dora_cfr_band'] ?? 'elite');
$cfrBadge = match ($cfrBand) {
    'elite'  => 'bg-green-lt text-green',
    'high'   => 'bg-azure-lt text-azure',
    'medium' => 'bg-yellow-lt text-yellow',
    default  => 'bg-red-lt text-red',
};

$rbScore = (int) ($dossierArray['rollback_quality']['rollback_readiness'] ?? 0);
$rbGrade = (string) ($dossierArray['rollback_quality']['grade'] ?? RollbackLinter::GRADE_MISSING);
$rbBadge = match ($rbGrade) {
    RollbackLinter::GRADE_STRONG   => 'bg-green-lt text-green',
    RollbackLinter::GRADE_ADEQUATE => 'bg-azure-lt text-azure',
    RollbackLinter::GRADE_WEAK     => 'bg-orange-lt text-orange',
    default                        => 'bg-red-lt text-red',
};
?>
<div class="container-xl py-3 cg-page">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h2 class="page-title mb-0">
                <i class="ti ti-shield-lock me-2"></i>ChangeGuard CAB Review
            </h2>
            <div class="text-secondary small">Freeze windows, CI collision checks, rollback linting, DORA metrics &amp; audited emergency waivers</div>
        </div>
        <div class="btn-list">
            <a class="btn btn-outline-secondary" href="?changes_id=<?= $changeId ?>&amp;format=ics" data-cg-download="ics">
                <i class="ti ti-calendar-down me-1"></i>Freeze Calendar (.ics)
            </a>
            <a class="btn btn-outline-secondary" href="?changes_id=<?= $changeId ?>&amp;format=csv" data-cg-download="csv">
                <i class="ti ti-file-spreadsheet me-1"></i>Audit CSV
            </a>
            <a class="btn btn-outline-secondary" href="?changes_id=<?= $changeId ?>&amp;format=json">
                <i class="ti ti-braces me-1"></i>Export JSON
            </a>
            <a class="btn btn-outline-secondary" href="?changes_id=<?= $changeId ?>&amp;format=markdown">
                <i class="ti ti-markdown me-1"></i>Export Markdown
            </a>
            <button type="button" class="btn btn-primary" data-cg-copy-target="cg-markdown-source">
                <i class="ti ti-copy me-1"></i>Copy CAB Summary
            </button>
        </div>
    </div>

    <div class="row row-deck row-cards mb-3">
        <div class="col-sm-6 col-lg-3">
            <div class="card card-sm cg-kpi-card">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between">
                        <div class="subheader">Change Failure Rate</div>
                        <span class="badge <?= $cfrBadge ?>"><?= $e(strtoupper($cfrBand)) ?></span>
                    </div>
                    <div class="h1 mb-1 cg-kpi-value"><?= $e(number_format((float) $metrics['change_failure_rate_pct'], 1)) ?>%</div>
                    <div class="text-secondary small">
                        <i class="ti ti-chart-line me-1"></i><?= (int) $metrics['totals']['failed_changes'] ?> failed / <?= (int) $metrics['totals']['deployed_changes'] ?> deployed
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-lg-3">
            <div class="card card-sm cg-kpi-card">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between">
                        <div class="subheader">Emergency Waiver Ratio</div>
                        <span class="badge bg-purple-lt text-purple">AUDIT</span>
                    </div>
                    <div class="h1 mb-1 cg-kpi-value"><?= $e(number_format((float) $metrics['emergency_waiver_ratio_pct'], 1)) ?>%</div>
                    <div class="text-secondary small">
                        <i class="ti ti-key me-1"></i><?= (int) $metrics['totals']['waived_changes'] ?> waived / <?= (int) $metrics['totals']['total_changes'] ?> changes
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-lg-3">
            <div class="card card-sm cg-kpi-card">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between">
                        <div class="subheader">Active Freezes</div>
                        <span class="badge bg-azure-lt text-azure"><?= (int) $metrics['freeze_collision_prevented_total'] ?> prevented</span>
                    </div>
                    <div class="h1 mb-1 cg-kpi-value"><?= (int) $metrics['totals']['active_freezes'] ?></div>
                    <div class="text-secondary small">
                        <i class="ti ti-snowflake me-1"></i><?= (int) $metrics['freeze_blocked_count'] ?> freeze blocks &middot; <?= (int) $metrics['collision_prevented_count'] ?> collisions
                    </div>
                </div>
            </div>
        </div>
        <div class="col-sm-6 col-lg-3">
            <div class="card card-sm cg-kpi-card">
                <div class="card-body">
                    <div class="d-flex align-items-center justify-content-between">
                        <div class="subheader">Rollback Quality</div>
                        <span class="badge <?= $rbBadge ?>"><?= $e(strtoupper($rbGrade)) ?></span>
                    </div>
                    <div class="h1 mb-1 cg-kpi-value"><?= $rbScore ?> / 100</div>
                    <div class="text-secondary small">
                        <i class="ti ti-rotate-2 me-1"></i><?= count($dossierArray['rollback_quality']['missing_items'] ?? []) ?> missing control(s)
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?= $dossier->renderTablerHtml() ?>

    <textarea id="cg-markdown-source" class="d-none" readonly><?= $e($dossier->toMarkdown()) ?></textarea>

    <div class="card mt-3">
        <div class="card-header">
            <h3 class="card-title mb-0">
                <i class="ti ti-key me-2"></i>Emergency Freeze Waiver
            </h3>
        </div>
        <div class="card-body">
            <form method="post" action="?changes_id=<?= $changeId ?>">
                <input type="hidden" name="_glpi_csrf_token" value="<?= $e($csrfToken) ?>">
                <input type="hidden" name="changes_id" value="<?= $changeId ?>">
                <input type="hidden" name="cg_waiver_action" value="approve">

                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label required" for="cg-justification">Business &amp; Emergency Justification</label>
                        <textarea class="form-control" id="cg-justification" name="justification" rows="2" required placeholder="Document incident reference, customer impact, and mitigation..."></textarea>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label required" for="cg-expires-at">Waiver Expiry (UTC)</label>
                        <input class="form-control" id="cg-expires-at" name="expires_at" type="text" value="<?= $e(gmdate('Y-m-d H:i:s', time() + 14400)) ?>" required>
                        <div class="form-hint">Audited automatically to glpi-siem-bridge when active.</div>
                    </div>
                </div>
                <div class="mt-3">
                    <button type="submit" class="btn btn-danger">
                        <i class="ti ti-alert-octagon me-1"></i>Approve Emergency Waiver
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php
if (class_exists(\Html::class)) {
    \Html::footer();
}
