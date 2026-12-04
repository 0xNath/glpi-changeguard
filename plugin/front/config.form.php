<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12 — Configuration Form
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Changeguard\Config;
use GlpiPlugin\Changeguard\Integrations\IntegrationStatus;

$glpiRoot = dirname(__DIR__, 3);
if (is_file($glpiRoot . '/inc/includes.php')) {
    include $glpiRoot . '/inc/includes.php';
}

if (class_exists(\Session::class)) {
    \Session::checkRight('config', UPDATE);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cg_save_config'])) {
    $current = Config::get();
    $payload = [
        'enabled'                     => isset($_POST['enabled']),
        'default_enforcement'         => (string) ($_POST['default_enforcement'] ?? 'warn'),
        'collision_detection_enabled' => isset($_POST['collision_detection_enabled']),
        'dynatrace_enabled'           => isset($_POST['dynatrace_enabled']),
        'dynatrace_base_url'          => (string) ($_POST['dynatrace_base_url'] ?? ''),
        'dynatrace_api_token'         => trim((string) ($_POST['dynatrace_api_token'] ?? '')) !== ''
            ? (string) $_POST['dynatrace_api_token']
            : (string) $current['dynatrace_api_token'],
        'dynatrace_timeout_seconds'   => (int) ($_POST['dynatrace_timeout_seconds'] ?? 3),
        'dynatrace_lookback_hours'    => (int) ($_POST['dynatrace_lookback_hours'] ?? 24),
        'hive_enabled'                => isset($_POST['hive_enabled']),
        'approvalflow_enabled'        => isset($_POST['approvalflow_enabled']),
        'realtime_enabled'            => isset($_POST['realtime_enabled']),
        'siembridge_enabled'          => isset($_POST['siembridge_enabled']),
    ];

    Config::save($payload);

    if (class_exists(\Session::class)) {
        \Session::addMessageAfterRedirect('ChangeGuard configuration saved.', false, INFO);
    }
    if (class_exists(\Html::class)) {
        \Html::back();
    }
    exit;
}

$config = Config::get();
$integrations = IntegrationStatus::summary($config);
$e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$csrfToken = (class_exists(\Session::class) && method_exists(\Session::class, 'getNewCSRFToken'))
    ? \Session::getNewCSRFToken()
    : '';

if (class_exists(\Html::class)) {
    \Html::header('ChangeGuard — Configuration', $_SERVER['PHP_SELF'] ?? '', 'config', 'plugins');
}
?>
<div class="container-xl py-3 cg-page">
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title mb-0">
                <i class="ti ti-shield-check me-2"></i>ChangeGuard Settings
            </h3>
            <span class="badge bg-azure-lt text-azure">v<?= $e(PLUGIN_CHANGEGUARD_VERSION) ?></span>
        </div>
        <div class="card-body">
            <form method="post" action="">
                <input type="hidden" name="_glpi_csrf_token" value="<?= $e($csrfToken) ?>">
                <input type="hidden" name="cg_save_config" value="1">

                <div class="row g-3 mb-4">
                    <div class="col-md-4">
                        <label class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="enabled" value="1" <?= $config['enabled'] ? 'checked' : '' ?>>
                            <span class="form-check-label fw-medium">Enable ChangeGuard Hooks</span>
                        </label>
                    </div>
                    <div class="col-md-4">
                        <label class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="collision_detection_enabled" value="1" <?= $config['collision_detection_enabled'] ? 'checked' : '' ?>>
                            <span class="form-check-label fw-medium">Enable CI Collision Detection</span>
                        </label>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="cg-enforcement">Default Freeze Enforcement</label>
                        <select class="form-select" id="cg-enforcement" name="default_enforcement">
                            <option value="warn" <?= $config['default_enforcement'] === 'warn' ? 'selected' : '' ?>>Warn only</option>
                            <option value="block" <?= $config['default_enforcement'] === 'block' ? 'selected' : '' ?>>Block (waiver required)</option>
                        </select>
                    </div>
                </div>

                <h4 class="mb-2"><i class="ti ti-activity-heartbeat me-1"></i>Dynatrace Read-Only Problems Integration</h4>
                <div class="row g-3 mb-4">
                    <div class="col-md-12">
                        <label class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" name="dynatrace_enabled" value="1" <?= $config['dynatrace_enabled'] ? 'checked' : '' ?>>
                            <span class="form-check-label">Query Dynatrace Problems API v2 (GET-only, fail-open)</span>
                        </label>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label" for="cg-dt-url">Dynatrace Base URL (HTTPS)</label>
                        <input class="form-control" id="cg-dt-url" name="dynatrace_base_url" type="url" value="<?= $e((string) $config['dynatrace_base_url']) ?>" placeholder="https://abc12345.live.dynatrace.com">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="cg-dt-token">API Token (problems.read)</label>
                        <input class="form-control" id="cg-dt-token" name="dynatrace_api_token" type="password" value="" autocomplete="new-password" placeholder="<?= $config['dynatrace_api_token'] !== '' ? '•••••••• (stored encrypted)' : 'dt0c01...' ?>">
                        <div class="form-hint">Encrypted at rest via GLPI Hooks::SECURED_CONFIGS.</div>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="cg-dt-lookback">Lookback (hours)</label>
                        <input class="form-control" id="cg-dt-lookback" name="dynatrace_lookback_hours" type="number" min="1" max="168" value="<?= (int) $config['dynatrace_lookback_hours'] ?>">
                    </div>
                </div>

                <h4 class="mb-2"><i class="ti ti-plug-connected me-1"></i>Ecosystem Integrations (Fail-Open)</h4>
                <div class="row g-3 mb-4">
                    <?php
                    $plugins = [
                        'hive'         => ['label' => 'glpi-hive (AI risk rationale)', 'key' => 'hive_enabled'],
                        'approvalflow' => ['label' => 'glpi-approvalflow (tier -> approval routing)', 'key' => 'approvalflow_enabled'],
                        'realtime'     => ['label' => 'glpi-realtime (live freeze/collision alerts)', 'key' => 'realtime_enabled'],
                        'siembridge'   => ['label' => 'glpi-siem-bridge (waiver & override audit)', 'key' => 'siembridge_enabled'],
                    ];
                    foreach ($plugins as $slug => $meta):
                        $active = $integrations[$slug] ?? false;
                    ?>
                    <div class="col-md-6">
                        <div class="card card-sm">
                            <div class="card-body d-flex justify-content-between align-items-center">
                                <label class="form-check form-switch mb-0">
                                    <input class="form-check-input" type="checkbox" name="<?= $e($meta['key']) ?>" value="1" <?= $config[$meta['key']] ? 'checked' : '' ?>>
                                    <span class="form-check-label"><?= $e($meta['label']) ?></span>
                                </label>
                                <span class="badge <?= $active ? 'bg-green-lt text-green' : 'bg-secondary-lt text-secondary' ?>">
                                    <?= $active ? 'Active' : 'Standby' ?>
                                </span>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <button type="submit" class="btn btn-primary">
                    <i class="ti ti-device-floppy me-1"></i>Save Configuration
                </button>
            </form>
        </div>
    </div>
</div>
<?php
if (class_exists(\Html::class)) {
    \Html::footer();
}
