<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12 — CAB Review & Emergency Waiver UI
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Changeguard\ChangeGuardEngine;
use GlpiPlugin\Changeguard\Config;
use GlpiPlugin\Changeguard\FreezeWindow;
use GlpiPlugin\Changeguard\Integrations\RealtimeAdapter;
use GlpiPlugin\Changeguard\Integrations\SiemBridgeAdapter;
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
}

$evaluation = $engine->evaluate($changeData, $windows, $waivers);
$dossier = $evaluation['dossier'];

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

if (class_exists(\Html::class)) {
    \Html::header('ChangeGuard — CAB Review', $_SERVER['PHP_SELF'] ?? '', 'helpdesk', 'change');
}

$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$csrfToken = class_exists(\Session::class) ? \Session::getNewCSRFToken() : '';
?>
<div class="container-xl py-3 cg-page">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h2 class="page-title mb-0">
                <i class="ti ti-shield-lock me-2"></i>ChangeGuard CAB Review
            </h2>
            <div class="text-secondary small">Freeze windows, CI collision checks, deterministic risk scoring &amp; audited emergency waivers</div>
        </div>
        <div class="btn-list">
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
