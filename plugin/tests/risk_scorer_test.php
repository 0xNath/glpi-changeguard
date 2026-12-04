<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\Integrations\DynatraceClient;
use GlpiPlugin\Changeguard\Integrations\HiveAdapter;
use GlpiPlugin\Changeguard\RiskScorer;

$t = new TestRunner('risk_scorer_test');

$t->test('low risk change scores 0 and maps to standard approval', function (): void {
    $scorer = new RiskScorer();
    $res = $scorer->score([
        'freeze_status'          => 'clear',
        'highest_ci_criticality' => 'low',
        'collisions_count'       => 0,
        'rollback_plan'          => 'Full verified snapshot restore and config revert tested in staging.',
        'rollback_verified'      => true,
        'past_incident_count'    => 0,
    ]);

    assertSame(0, $res['score']);
    assertSame(RiskScorer::TIER_LOW, $res['tier']);
    assertSame('standard', $res['approval_level']);
});

$t->test('maximum risk factors clamp cleanly at 100 and map to critical / ecab_executive', function (): void {
    $scorer = new RiskScorer();
    $res = $scorer->score([
        'freeze_status'          => 'block',        // 25
        'highest_ci_criticality' => 'critical',     // 15
        'collisions_count'       => 4,              // +10 (capped) => 25
        'dynatrace_problems'     => [
            'open_count'            => 5,           // 20 (capped)
            'recent_resolved_count' => 2,
        ],
        'rollback_plan'          => '',             // 15
        'past_incident_count'    => 9,              // 15
    ]);

    assertSame(100, $res['score']);
    assertSame(RiskScorer::TIER_CRITICAL, $res['tier']);
    assertSame('ecab_executive', $res['approval_level']);
});

$t->test('tier boundaries map deterministically at 24/25, 49/50, 74/75', function (): void {
    $scorer = new RiskScorer();
    assertSame(RiskScorer::TIER_LOW, $scorer->mapTier(24));
    assertSame(RiskScorer::TIER_MEDIUM, $scorer->mapTier(25));
    assertSame(RiskScorer::TIER_MEDIUM, $scorer->mapTier(49));
    assertSame(RiskScorer::TIER_HIGH, $scorer->mapTier(50));
    assertSame(RiskScorer::TIER_HIGH, $scorer->mapTier(74));
    assertSame(RiskScorer::TIER_CRITICAL, $scorer->mapTier(75));
});

$t->test('read-only Dynatrace client feeds open problems into risk score', function (): void {
    $transportCalled = false;
    $dt = new DynatraceClient(
        enabled: true,
        baseUrl: 'https://tenant.live.dynatrace.com',
        apiToken: 'dt0c01.test-token',
        timeoutSeconds: 2,
        lookbackHours: 12,
        transport: static function (string $url, array $headers, int $timeout) use (&$transportCalled): array {
            $transportCalled = true;
            assertContainsString('/api/v2/problems?', $url);
            assertSame('Api-Token dt0c01.test-token', $headers['Authorization']);
            return [
                'status' => 200,
                'body'   => json_encode([
                    'problems' => [
                        [
                            'displayId'     => 'P-2607001',
                            'title'         => 'CPU saturation on db-prod-01',
                            'status'        => 'OPEN',
                            'severityLevel' => 'RESOURCE_CONTENTION',
                            'impactLevel'   => 'INFRASTRUCTURE',
                        ],
                        [
                            'displayId'     => 'P-2607002',
                            'title'         => 'Response time degradation',
                            'status'        => 'OPEN',
                            'severityLevel' => 'PERFORMANCE',
                            'impactLevel'   => 'SERVICES',
                        ],
                    ],
                ]),
            ];
        }
    );

    $scorer = new RiskScorer(dynatrace: $dt);
    $res = $scorer->score([
        'freeze_status'          => 'warn',         // 15
        'highest_ci_criticality' => 'high',         // 10
        'collisions_count'       => 1,              // +5 => 15
        'dynatrace_entity_ids'   => ['HOST-ABC12345'],
        'rollback_plan'          => 'Short revert', // 7
        'past_incident_count'    => 2,              // 5
    ]);

    assertTrue($transportCalled, 'Dynatrace transport should be called');
    // 15 (freeze) + 15 (ci+collision) + 16 (2 open DT problems) + 7 (partial rollback) + 5 (2 incidents) = 58
    assertSame(58, $res['score']);
    assertSame(RiskScorer::TIER_HIGH, $res['tier']);
    assertSame('cab_review', $res['approval_level']);
    assertSame(2, $res['breakdown']['dynatrace_problems']['open_count']);
});

$t->test('glpi-hive AI rationale is advisory and never mutates deterministic score', function (): void {
    $hive = new HiveAdapter(
        enabled: true,
        provider: static fn (array $ctx): string => 'High risk due to active freeze window and missing rollback plan.'
    );

    $scorer = new RiskScorer(hive: $hive);
    $res = $scorer->score([
        'freeze_status'          => 'warn', // 15
        'highest_ci_criticality' => 'medium', // 5
        'collisions_count'       => 0,
        'rollback_plan'          => '', // 15
        'past_incident_count'    => 0,
    ]);

    assertSame(35, $res['score']);
    assertSame(RiskScorer::TIER_MEDIUM, $res['tier']);
    assertSame('High risk due to active freeze window and missing rollback plan.', $res['ai_rationale']);
});

exit($t->summary());
