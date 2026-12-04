<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Changeguard;

use DateTimeImmutable;
use GlpiPlugin\Changeguard\Integrations\ApprovalFlowAdapter;
use GlpiPlugin\Changeguard\Integrations\DynatraceClient;
use GlpiPlugin\Changeguard\Integrations\HiveAdapter;
use GlpiPlugin\Changeguard\Integrations\RealtimeAdapter;
use GlpiPlugin\Changeguard\Integrations\SiemBridgeAdapter;

/**
 * Core ChangeGuard orchestrator connecting FreezeWindow, Waiver,
 * CollisionDetector, RiskScorer, CabDossier, and fail-open integrations.
 */
final class ChangeGuardEngine
{
    public function __construct(
        private readonly CollisionDetector $collisionDetector,
        private readonly RiskScorer $riskScorer,
        private readonly ApprovalFlowAdapter $approvalFlow,
        private readonly RealtimeAdapter $realtime,
        private readonly SiemBridgeAdapter $siem,
    ) {
    }

    /**
     * Build a ChangeGuardEngine from normalized plugin configuration.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $dynatrace = new DynatraceClient(
            enabled: (bool) ($config['dynatrace_enabled'] ?? false),
            baseUrl: (string) ($config['dynatrace_base_url'] ?? ''),
            apiToken: (string) ($config['dynatrace_api_token'] ?? ''),
            timeoutSeconds: (int) ($config['dynatrace_timeout_seconds'] ?? 3),
            lookbackHours: (int) ($config['dynatrace_lookback_hours'] ?? 24),
        );

        $hive = new HiveAdapter(enabled: (bool) ($config['hive_enabled'] ?? true));
        $approvalFlow = new ApprovalFlowAdapter(enabled: (bool) ($config['approvalflow_enabled'] ?? true));
        $realtime = new RealtimeAdapter(enabled: (bool) ($config['realtime_enabled'] ?? true));
        $siem = new SiemBridgeAdapter(enabled: (bool) ($config['siembridge_enabled'] ?? true));

        $riskScorer = new RiskScorer(
            dynatrace: $dynatrace,
            hive: $hive,
            mediumMin: (int) ($config['risk_tier_medium_min'] ?? 25),
            highMin: (int) ($config['risk_tier_high_min'] ?? 50),
            criticalMin: (int) ($config['risk_tier_critical_min'] ?? 75),
        );

        return new self(
            collisionDetector: new CollisionDetector(),
            riskScorer: $riskScorer,
            approvalFlow: $approvalFlow,
            realtime: $realtime,
            siem: $siem,
        );
    }

    /**
     * Evaluate a Change against freeze windows, waivers, collisions, and risk scoring.
     *
     * @param array<string, mixed>       $change
     * @param list<FreezeWindow>         $freezeWindows
     * @param list<Waiver>               $waivers
     * @param list<array<string, mixed>> $scheduledChanges
     * @param list<int>                  $entityAncestors
     * @return array{
     *   action: 'allow'|'warn'|'block',
     *   message: string,
     *   freeze_status: 'clear'|'warn'|'block'|'waived',
     *   matching_freezes: list<FreezeWindow>,
     *   active_waiver: ?Waiver,
     *   collisions: list<array<string, mixed>>,
     *   risk: array<string, mixed>,
     *   dossier: CabDossier
     * }
     */
    public function evaluate(
        array $change,
        array $freezeWindows,
        array $waivers = [],
        array $scheduledChanges = [],
        array $entityAncestors = [],
        ?DateTimeImmutable $now = null,
    ): array {
        $now ??= new DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $changeId = (int) ($change['id'] ?? 0);
        $entityId = (int) ($change['entities_id'] ?? 0);

        $startAt = $this->parseDate($change['start_at'] ?? null) ?? $now;
        $endAt = $this->parseDate($change['end_at'] ?? null) ?? $startAt;

        $matchingFreezes = FreezeWindow::findMatching(
            $freezeWindows,
            $startAt,
            $endAt,
            $entityId,
            $entityAncestors
        );

        $hasBlockingFreeze = false;
        $blockingWindowIds = [];
        foreach ($matchingFreezes as $fw) {
            if ($fw->enforcement === FreezeWindow::ENFORCEMENT_BLOCK) {
                $hasBlockingFreeze = true;
                $blockingWindowIds[] = $fw->id;
            }
        }

        // Check whether a valid approved emergency waiver covers all blocking freeze windows.
        $activeWaiver = null;
        if ($matchingFreezes !== [] && $changeId > 0) {
            $activeWaiver = $this->findCoveringWaiver($waivers, $changeId, $blockingWindowIds, $now);
        }

        $action = 'allow';
        $freezeStatus = 'clear';
        $message = 'Change window is clear.';

        if ($matchingFreezes !== []) {
            $names = implode(', ', array_map(static fn (FreezeWindow $w): string => $w->name, $matchingFreezes));
            if ($hasBlockingFreeze) {
                if ($activeWaiver !== null) {
                    $freezeStatus = 'waived';
                    $action = 'warn';
                    $message = sprintf(
                        'ChangeGuard: Active freeze window (%s) bypassed via approved emergency waiver #%d.',
                        $names,
                        $activeWaiver->id
                    );
                    $this->siem->emit('changeguard.freeze.waived', 'high', [
                        'changes_id' => $changeId,
                        'waiver_id'  => $activeWaiver->id,
                        'windows'    => $names,
                    ]);
                } else {
                    $freezeStatus = 'block';
                    $action = 'block';
                    $message = sprintf(
                        'ChangeGuard: Blocked by active freeze window (%s). Request an approved emergency waiver to proceed.',
                        $names
                    );
                    $this->realtime->publish('changeguard.freeze_blocked', [
                        'changes_id'  => $changeId,
                        'entities_id' => $entityId,
                        'windows'     => $names,
                    ]);
                    $this->siem->emit('changeguard.freeze.blocked', 'medium', [
                        'changes_id'  => $changeId,
                        'entities_id' => $entityId,
                        'windows'     => $names,
                    ]);
                }
            } else {
                $freezeStatus = 'warn';
                $action = 'warn';
                $message = sprintf('ChangeGuard Warning: Change overlaps freeze window (%s).', $names);
            }
        }

        $collisions = $this->collisionDetector->detect($change, $scheduledChanges);
        if ($collisions !== []) {
            $this->realtime->publish('changeguard.collision_detected', [
                'changes_id'       => $changeId,
                'collisions_count' => count($collisions),
                'collisions'       => $collisions,
            ]);
            if ($action === 'allow') {
                $action = 'warn';
                $message = sprintf(
                    'ChangeGuard Warning: %d overlapping Change(s) detected on shared CIs.',
                    count($collisions)
                );
            }
        }

        $highestCriticality = $this->resolveHighestCiCriticality($change);
        $risk = $this->riskScorer->score([
            'change_id'              => $changeId,
            'change_title'           => (string) ($change['name'] ?? ''),
            'freeze_status'          => $freezeStatus,
            'highest_ci_criticality' => $highestCriticality,
            'collisions_count'       => count($collisions),
            'dynatrace_entity_ids'   => is_array($change['dynatrace_entity_ids'] ?? null) ? $change['dynatrace_entity_ids'] : [],
            'dynatrace_problems'     => $change['dynatrace_problems'] ?? null,
            'rollback_plan'          => (string) ($change['rollback_plan'] ?? ''),
            'rollback_verified'      => (bool) ($change['rollback_verified'] ?? false),
            'past_incident_count'    => (int) ($change['past_incident_count'] ?? 0),
        ]);

        if ($changeId > 0) {
            $this->approvalFlow->requestApprovalLevel($changeId, $risk['tier'], $risk);
            $this->realtime->publish('changeguard.risk_scored', [
                'changes_id'     => $changeId,
                'score'          => $risk['score'],
                'tier'           => $risk['tier'],
                'approval_level' => $risk['approval_level'],
            ]);
            if (in_array($risk['tier'], [RiskScorer::TIER_HIGH, RiskScorer::TIER_CRITICAL], true)) {
                $this->siem->emit('changeguard.risk.elevated', $risk['tier'] === RiskScorer::TIER_CRITICAL ? 'high' : 'medium', [
                    'changes_id'     => $changeId,
                    'score'          => $risk['score'],
                    'tier'           => $risk['tier'],
                    'approval_level' => $risk['approval_level'],
                ]);
            }
        }

        $dossier = new CabDossier($change, $risk, $matchingFreezes, $collisions, $activeWaiver);

        return [
            'action'           => $action,
            'message'          => $message,
            'freeze_status'    => $freezeStatus,
            'matching_freezes' => $matchingFreezes,
            'active_waiver'    => $activeWaiver,
            'collisions'       => $collisions,
            'risk'             => $risk,
            'dossier'          => $dossier,
        ];
    }

    /**
     * Bridge method called from GLPI pre_item_add / pre_item_update hooks.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function evaluateGlpiChangeInput(array $input, object $item, string $operation): array
    {
        $fields = is_array($item->fields ?? null) ? $item->fields : [];
        $merged = array_merge($fields, $input);

        $change = [
            'id'               => (int) ($merged['id'] ?? 0),
            'name'             => (string) ($merged['name'] ?? ''),
            'entities_id'      => (int) ($merged['entities_id'] ?? 0),
            'start_at'         => (string) ($merged['begin_date'] ?? $merged['date'] ?? ''),
            'end_at'           => (string) ($merged['end_date'] ?? $merged['time_to_resolve'] ?? $merged['begin_date'] ?? ''),
            'impact_content'   => (string) ($merged['impactcontent'] ?? ''),
            'rollback_plan'    => (string) ($merged['backoutplancontent'] ?? ''),
            'testing_evidence' => (string) ($merged['checklistcontent'] ?? ''),
            'items'            => [],
        ];

        $windows = $this->loadActiveFreezeWindowsFromDb();
        $waivers = $change['id'] > 0 ? $this->loadWaiversFromDb($change['id']) : [];
        $ancestors = $this->resolveEntityAncestors($change['entities_id']);

        return $this->evaluate($change, $windows, $waivers, [], $ancestors);
    }

    /**
     * Post-save hook handler (fail-open).
     */
    public function onChangeSaved(object $item): void
    {
        $fields = is_array($item->fields ?? null) ? $item->fields : [];
        $changeId = (int) ($fields['id'] ?? 0);
        if ($changeId <= 0) {
            return;
        }

        $decision = $this->evaluateGlpiChangeInput($fields, $item, 'saved');
        $this->persistRiskAssessment($changeId, $decision);
    }

    /**
     * @param list<Waiver> $waivers
     * @param list<int>    $blockingWindowIds
     */
    private function findCoveringWaiver(array $waivers, int $changeId, array $blockingWindowIds, DateTimeImmutable $now): ?Waiver
    {
        foreach ($waivers as $waiver) {
            if ($blockingWindowIds === []) {
                if ($waiver->isValidFor($changeId, 0, $now)) {
                    return $waiver;
                }
                continue;
            }

            $coversAll = true;
            foreach ($blockingWindowIds as $fwId) {
                if (!$waiver->isValidFor($changeId, $fwId, $now)) {
                    $coversAll = false;
                    break;
                }
            }
            if ($coversAll) {
                return $waiver;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $change
     */
    private function resolveHighestCiCriticality(array $change): string
    {
        $explicit = (string) ($change['highest_ci_criticality'] ?? '');
        if ($explicit !== '') {
            return $explicit;
        }

        $rank = ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];
        $best = 'low';
        $items = is_array($change['items'] ?? null) ? $change['items'] : [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $crit = strtolower((string) ($item['criticality'] ?? 'low'));
            if (($rank[$crit] ?? 0) > ($rank[$best] ?? 0)) {
                $best = $crit;
            }
        }
        return $best;
    }

    private function parseDate(mixed $value): ?DateTimeImmutable
    {
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<FreezeWindow>
     */
    private function loadActiveFreezeWindowsFromDb(): array
    {
        global $DB;
        if (!isset($DB) || !is_object($DB) || !$DB->tableExists('glpi_plugin_changeguard_freezewindows')) {
            return [];
        }

        $windows = [];
        try {
            $iterator = $DB->request([
                'FROM'  => 'glpi_plugin_changeguard_freezewindows',
                'WHERE' => ['is_active' => 1],
            ]);
            foreach ($iterator as $row) {
                $windows[] = FreezeWindow::fromArray($row);
            }
        } catch (\Throwable) {
            return [];
        }

        return $windows;
    }

    /**
     * @return list<Waiver>
     */
    private function loadWaiversFromDb(int $changeId): array
    {
        global $DB;
        if (!isset($DB) || !is_object($DB) || !$DB->tableExists('glpi_plugin_changeguard_waivers')) {
            return [];
        }

        $waivers = [];
        try {
            $iterator = $DB->request([
                'FROM'  => 'glpi_plugin_changeguard_waivers',
                'WHERE' => [
                    'changes_id' => $changeId,
                    'status'     => Waiver::STATUS_APPROVED,
                ],
            ]);
            foreach ($iterator as $row) {
                $waivers[] = Waiver::fromArray($row);
            }
        } catch (\Throwable) {
            return [];
        }

        return $waivers;
    }

    /**
     * @return list<int>
     */
    private function resolveEntityAncestors(int $entityId): array
    {
        if (function_exists('getAncestorsOf')) {
            try {
                $ancestors = getAncestorsOf('glpi_entities', $entityId);
                return array_values(array_map('intval', is_array($ancestors) ? $ancestors : []));
            } catch (\Throwable) {
                return [];
            }
        }
        return [];
    }

    /**
     * @param array<string, mixed> $decision
     */
    private function persistRiskAssessment(int $changeId, array $decision): void
    {
        global $DB;
        if (!isset($DB) || !is_object($DB) || !$DB->tableExists('glpi_plugin_changeguard_riskassessments')) {
            return;
        }

        try {
            $risk = $decision['risk'];
            $DB->updateOrInsert(
                'glpi_plugin_changeguard_riskassessments',
                [
                    'score'            => (int) $risk['score'],
                    'tier'             => (string) $risk['tier'],
                    'approval_level'   => (string) $risk['approval_level'],
                    'breakdown_json'   => json_encode($risk['breakdown'], JSON_UNESCAPED_SLASHES),
                    'ai_rationale'     => $risk['ai_rationale'],
                    'collisions_count' => count($decision['collisions']),
                    'freeze_status'    => (string) $decision['freeze_status'],
                    'evaluated_at'     => gmdate('Y-m-d H:i:s'),
                ],
                ['changes_id' => $changeId]
            );
        } catch (\Throwable $e) {
            error_log('[changeguard] persist risk assessment failed (fail-open): ' . $e->getMessage());
        }
    }
}
