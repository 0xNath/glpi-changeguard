<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\ChangeMetrics;

$t = new TestRunner('change_metrics_test');

$t->test('computes DORA CFR, emergency waiver ratio, preventions, averages, and monthly trend', function (): void {
    $changes = [
        [
            'id'                 => 1,
            'name'               => 'Deploy Payment API v2.1',
            'category'           => 'Application',
            'entity'             => 'Production EU',
            'date'               => '2026-01-10 10:00:00',
            'status'             => 'deployed',
            'freeze_status'      => 'clear',
            'collisions_count'   => 0,
            'risk_score'         => 20,
            'risk_tier'          => 'low',
            'rollback_readiness' => 100,
        ],
        [
            'id'                 => 2,
            'name'               => 'Emergency Kernel Hotfix',
            'category'           => 'Infrastructure',
            'entity'             => 'Production EU',
            'date'               => '2026-01-26 22:00:00',
            'status'             => 'rolled_back',
            'freeze_status'      => 'waived',
            'waived'             => true,
            'collisions_count'   => 1,
            'risk_score'         => 80,
            'risk_tier'          => 'critical',
            'rollback_readiness' => 65,
        ],
        [
            'id'                 => 3,
            'name'               => 'ERP Schema Migration',
            'category'           => 'Database',
            'entity'             => 'Production US',
            'date'               => '2026-02-05 03:00:00',
            'status'             => 'blocked',
            'freeze_status'      => 'block',
            'collisions_count'   => 2,
            'risk_score'         => 90,
            'risk_tier'          => 'critical',
            'rollback_readiness' => 25,
        ],
        [
            'id'                 => 4,
            'name'               => 'CDN Cache Rule Update',
            'category'           => 'Application',
            'entity'             => 'Production US',
            'date'               => '2026-02-14 08:00:00',
            'status'             => 'closed',
            'freeze_status'      => 'clear',
            'collisions_count'   => 0,
            'risk_score'         => 30,
            'risk_tier'          => 'medium',
            'rollback_readiness' => 85,
        ],
    ];

    $m = ChangeMetrics::analyze($changes, 3);

    // 3 deployed (#1, #2, #4; #3 was blocked), 1 failed (#2) => 33.3%
    assertSame(33.3, $m['change_failure_rate_pct']);
    assertSame('low', $m['dora_cfr_band']);
    // 1 waived out of 4 total => 25.0%
    assertSame(25.0, $m['emergency_waiver_ratio_pct']);
    // 1 freeze blocked (#3) + 2 collision prevented (#2, #3) = 3 total
    assertSame(1, $m['freeze_blocked_count']);
    assertSame(2, $m['collision_prevented_count']);
    assertSame(3, $m['freeze_collision_prevented_total']);
    assertSame(3, $m['totals']['active_freezes']);

    // Average risk: (20 + 80 + 90 + 30) / 4 = 55.0
    assertSame(55.0, $m['avg_risk_score']);
    assertSame(25.0, $m['avg_risk_by_category']['Application']);
    assertSame(90.0, $m['avg_risk_by_category']['Database']);
    assertSame(80.0, $m['avg_risk_by_category']['Infrastructure']);
    assertSame(50.0, $m['avg_risk_by_entity']['Production EU']);
    assertSame(60.0, $m['avg_risk_by_entity']['Production US']);

    // Monthly trend sorted chronologically
    assertSame(2, count($m['monthly_volume_trend']));
    assertSame('2026-01', $m['monthly_volume_trend'][0]['month']);
    assertSame(2, $m['monthly_volume_trend'][0]['total']);
    assertSame(1, $m['monthly_volume_trend'][0]['failed']);
    assertSame(1, $m['monthly_volume_trend'][0]['waived']);
    assertSame(50.0, $m['monthly_volume_trend'][0]['avg_risk']);
    assertSame('2026-02', $m['monthly_volume_trend'][1]['month']);
    assertSame(2, $m['monthly_volume_trend'][1]['total']);
    assertSame(0, $m['monthly_volume_trend'][1]['failed']);
});

$t->test('handles empty input cleanly without division by zero', function (): void {
    $m = ChangeMetrics::analyze([], 0);
    assertSame(0.0, $m['change_failure_rate_pct']);
    assertSame('elite', $m['dora_cfr_band']);
    assertSame(0.0, $m['emergency_waiver_ratio_pct']);
    assertSame(0.0, $m['avg_risk_score']);
    assertSame([], $m['monthly_volume_trend']);
});

$t->test('OWASP CSV formula-injection sanitizer neutralizes =, +, -, @, tab, CR, LF payloads', function (): void {
    assertSame("'=CMD|' /C calc'!A0", ChangeMetrics::sanitizeCsvCell("=CMD|' /C calc'!A0"));
    assertSame("'+1+1", ChangeMetrics::sanitizeCsvCell('+1+1'));
    assertSame("'-2+3", ChangeMetrics::sanitizeCsvCell('-2+3'));
    assertSame("'@SUM(1+1)*cmd|' /C calc'!A0", ChangeMetrics::sanitizeCsvCell("@SUM(1+1)*cmd|' /C calc'!A0"));
    assertSame("'\t=1+1", ChangeMetrics::sanitizeCsvCell("\t=1+1"));
    assertSame("'\r=1+1", ChangeMetrics::sanitizeCsvCell("\r=1+1"));
    assertSame("'\n=1+1", ChangeMetrics::sanitizeCsvCell("\n=1+1"));
    assertSame("'  =HYPERLINK(\"http://evil\")", ChangeMetrics::sanitizeCsvCell('  =HYPERLINK("http://evil")'));
    assertSame('Normal Change Title', ChangeMetrics::sanitizeCsvCell('Normal Change Title'));

    $csv = ChangeMetrics::toCsv([
        [
            'id'       => 99,
            'name'     => '=HYPERLINK("https://evil.example","Click")',
            'entity'   => '@Org',
            'category' => '+Critical',
            'date'     => '2026-03-01',
            'status'   => '-bad',
        ],
    ]);

    assertContainsString('"\'=HYPERLINK(""https://evil.example"",""Click"")"', $csv);
    assertContainsString('"\'@Org"', $csv);
    assertContainsString('"\'+Critical"', $csv);
    assertContainsString('"\'-bad"', $csv);
});

exit($t->summary());
