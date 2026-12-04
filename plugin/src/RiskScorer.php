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

use GlpiPlugin\Changeguard\Integrations\ApprovalFlowAdapter;
use GlpiPlugin\Changeguard\Integrations\DynatraceClient;
use GlpiPlugin\Changeguard\Integrations\HiveAdapter;

/**
 * Deterministic 0-100 Change Risk Scorer with optional fail-open
 * Dynatrace Problems enrichment and glpi-hive AI rationale.
 *
 * Deterministic factor budget (max 100 points):
 *  1. Freeze-window overlap (0-25):
 *       - block freeze (unwaived) = 25
 *       - warn freeze (unwaived)  = 15
 *       - waived freeze           = 10
 *       - clear                   = 0
 *  2. CI criticality & collision count (0-25):
 *       - highest CI criticality: critical=15, high=10, medium=5, low=0
 *       - colliding changes: +5 per collision (capped at +10)
 *  3. Recent Dynatrace Problems on target entities (0-20):
 *       - open problems: +12 for first, +4 per additional open (capped at 20)
 *       - recent resolved problems (when no open): +5 per resolved (capped at 10)
 *  4. Rollback plan presence & quality (0-15):
 *       - verified/documented (>= 40 chars or flag 'verified') = 0
 *       - partial/brief (1..39 chars)                          = 7
 *       - missing                                              = 15
 *  5. Past incident rate on same category/CI (0-15):
 *       - 0 incidents   = 0
 *       - 1-2 incidents = 5
 *       - 3-5 incidents = 10
 *       - >5 incidents  = 15
 *
 * Risk Tiers (default thresholds, configurable):
 *  - 0..24   => low      (approval: standard)
 *  - 25..49  => medium   (approval: team_lead)
 *  - 50..74  => high     (approval: cab_review)
 *  - 75..100 => critical (approval: ecab_executive)
 */
final class RiskScorer
{
    public const TIER_LOW = 'low';
    public const TIER_MEDIUM = 'medium';
    public const TIER_HIGH = 'high';
    public const TIER_CRITICAL = 'critical';

    public function __construct(
        private readonly ?DynatraceClient $dynatrace = null,
        private readonly ?HiveAdapter $hive = null,
        private readonly int $mediumMin = 25,
        private readonly int $highMin = 50,
        private readonly int $criticalMin = 75,
    ) {
    }

    /**
     * Evaluate deterministic risk score and optional AI rationale.
     *
     * Input array keys:
     * - freeze_status: 'clear'|'warn'|'block'|'waived'
     * - highest_ci_criticality: 'low'|'medium'|'high'|'critical'
     * - collisions_count: int
     * - dynatrace_entity_ids: list<string>
     * - dynatrace_problems?: array{open_count: int, recent_resolved_count: int, problems?: list<array<string, mixed>>}
     * - rollback_plan: string (or null)
     * - rollback_verified?: bool
     * - past_incident_count: int
     * - change_title?: string
     * - change_id?: int
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function score(array $input): array
    {
        $freezePoints = $this->scoreFreezeStatus((string) ($input['freeze_status'] ?? 'clear'));
        $ciPoints = $this->scoreCiAndCollisions(
            (string) ($input['highest_ci_criticality'] ?? 'low'),
            max(0, (int) ($input['collisions_count'] ?? 0))
        );

        $dtData = $this->resolveDynatraceData($input);
        $dynatracePoints = $this->scoreDynatraceProblems(
            (int) ($dtData['open_count'] ?? 0),
            (int) ($dtData['recent_resolved_count'] ?? 0)
        );

        $rollbackPlan = (string) ($input['rollback_plan'] ?? '');
        $rollbackLint = RollbackLinter::lint($rollbackPlan);
        $rollbackPoints = $this->scoreRollbackPlan(
            $rollbackPlan,
            (bool) ($input['rollback_verified'] ?? false),
            $rollbackLint
        );

        $incidentPoints = $this->scorePastIncidents(max(0, (int) ($input['past_incident_count'] ?? 0)));

        $total = max(0, min(100, $freezePoints + $ciPoints + $dynatracePoints + $rollbackPoints + $incidentPoints));
        $tier = $this->mapTier($total);
        $approvalLevel = ApprovalFlowAdapter::approvalLevelForTier($tier);

        $breakdown = [
            'freeze_window' => [
                'points' => $freezePoints,
                'max'    => 25,
                'status' => (string) ($input['freeze_status'] ?? 'clear'),
            ],
            'ci_and_collisions' => [
                'points'           => $ciPoints,
                'max'              => 25,
                'criticality'      => strtolower((string) ($input['highest_ci_criticality'] ?? 'low')),
                'collisions_count' => max(0, (int) ($input['collisions_count'] ?? 0)),
            ],
            'dynatrace_problems' => [
                'points'                => $dynatracePoints,
                'max'                   => 20,
                'available'             => (bool) ($dtData['available'] ?? false),
                'open_count'            => (int) ($dtData['open_count'] ?? 0),
                'recent_resolved_count' => (int) ($dtData['recent_resolved_count'] ?? 0),
                'problems'              => is_array($dtData['problems'] ?? null) ? $dtData['problems'] : [],
            ],
            'rollback_plan' => [
                'points'             => $rollbackPoints,
                'max'                => 15,
                'present'            => $rollbackLint['present'],
                'verified'           => (bool) ($input['rollback_verified'] ?? false),
                'rollback_readiness' => $rollbackLint['rollback_readiness'],
                'grade'              => $rollbackLint['grade'],
                'missing_items'      => $rollbackLint['missing_items'],
                'checks'             => $rollbackLint['checks'],
            ],
            'past_incidents' => [
                'points' => $incidentPoints,
                'max'    => 15,
                'count'  => max(0, (int) ($input['past_incident_count'] ?? 0)),
            ],
        ];

        // Optional fail-open AI rationale from glpi-hive (never mutates deterministic score/tier).
        $aiRationale = null;
        if ($this->hive !== null) {
            $aiRationale = $this->hive->generateRiskRationale([
                'change_id'      => (int) ($input['change_id'] ?? 0),
                'change_title'   => (string) ($input['change_title'] ?? ''),
                'score'          => $total,
                'tier'           => $tier,
                'approval_level' => $approvalLevel,
                'breakdown'      => $breakdown,
            ]);
        }

        return [
            'score'              => $total,
            'tier'               => $tier,
            'approval_level'     => $approvalLevel,
            'rollback_readiness' => $rollbackLint['rollback_readiness'],
            'breakdown'          => $breakdown,
            'ai_rationale'       => $aiRationale,
        ];
    }

    public function mapTier(int $score): string
    {
        if ($score >= $this->criticalMin) {
            return self::TIER_CRITICAL;
        }
        if ($score >= $this->highMin) {
            return self::TIER_HIGH;
        }
        if ($score >= $this->mediumMin) {
            return self::TIER_MEDIUM;
        }
        return self::TIER_LOW;
    }

    private function scoreFreezeStatus(string $status): int
    {
        return match (strtolower(trim($status))) {
            'block', 'blocked' => 25,
            'warn', 'warning'  => 15,
            'waived'           => 10,
            default            => 0,
        };
    }

    private function scoreCiAndCollisions(string $criticality, int $collisionsCount): int
    {
        $base = match (strtolower(trim($criticality))) {
            'critical', 'very_high', 'tier0', 'tier1' => 15,
            'high', 'tier2'                           => 10,
            'medium', 'normal', 'tier3'               => 5,
            default                                   => 0,
        };

        $collisionPenalty = min(10, $collisionsCount * 5);

        return min(25, $base + $collisionPenalty);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function resolveDynatraceData(array $input): array
    {
        if (isset($input['dynatrace_problems']) && is_array($input['dynatrace_problems'])) {
            return array_merge([
                'available'             => true,
                'open_count'            => 0,
                'recent_resolved_count' => 0,
                'problems'              => [],
            ], $input['dynatrace_problems']);
        }

        $entityIds = is_array($input['dynatrace_entity_ids'] ?? null) ? $input['dynatrace_entity_ids'] : [];
        if ($this->dynatrace !== null && $entityIds !== []) {
            return $this->dynatrace->fetchProblemsForEntities($entityIds);
        }

        return [
            'available'             => false,
            'open_count'            => 0,
            'recent_resolved_count' => 0,
            'problems'              => [],
        ];
    }

    private function scoreDynatraceProblems(int $openCount, int $resolvedCount): int
    {
        if ($openCount > 0) {
            return min(20, 12 + (($openCount - 1) * 4));
        }
        if ($resolvedCount > 0) {
            return min(10, $resolvedCount * 5);
        }
        return 0;
    }

    /**
     * @param array<string, mixed> $lint
     */
    private function scoreRollbackPlan(string $rollbackPlan, bool $verified, array $lint): int
    {
        if (trim($rollbackPlan) === '') {
            return 15;
        }
        $readiness = (int) ($lint['rollback_readiness'] ?? 0);
        if ($verified || $readiness >= 80) {
            return 0;
        }
        if ($readiness >= 50) {
            return 4;
        }
        return 7;
    }

    private function scorePastIncidents(int $count): int
    {
        if ($count <= 0) {
            return 0;
        }
        if ($count <= 2) {
            return 5;
        }
        if ($count <= 5) {
            return 10;
        }
        return 15;
    }
}
