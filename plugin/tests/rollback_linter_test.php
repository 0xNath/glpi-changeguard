<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\CabDossier;
use GlpiPlugin\Changeguard\RiskScorer;
use GlpiPlugin\Changeguard\RollbackLinter;

$t = new TestRunner('rollback_linter_test');

$t->test('empty rollback plan scores 0 with all 5 missing items', function (): void {
    $res = RollbackLinter::lint('   ');
    assertSame(0, $res['rollback_readiness']);
    assertSame(RollbackLinter::GRADE_MISSING, $res['grade']);
    assertFalse($res['present']);
    assertSame(5, count($res['missing_items']));
});

$t->test('comprehensive rollback plan scores 100 and grade strong', function (): void {
    $plan = <<<TEXT
1. Revert deployment using helm rollback payments-api 42.
2. Restore PostgreSQL database snapshot taken prior to migration.
3. Verify service recovery via /healthz smoke test and check Prometheus error rate.
Estimated duration: 15 minutes (RTO < 20m).
Owner: SRE on-call team (sre-oncall@corp.example.org / #ops-payments).
TEXT;

    $res = RollbackLinter::lint($plan);
    assertSame(100, $res['rollback_readiness']);
    assertSame(RollbackLinter::GRADE_STRONG, $res['grade']);
    assertTrue($res['present']);
    assertSame([], $res['missing_items']);
});

$t->test('partial rollback plan identifies specific missing operational controls', function (): void {
    $plan = 'Revert package to previous version and verify HTTP 200 status on healthcheck.';
    $res = RollbackLinter::lint($plan);

    // backout_steps (25) + verification_check (25) + data_backup_note ("previous version" = 15) = 65
    assertSame(65, $res['rollback_readiness']);
    assertSame(RollbackLinter::GRADE_ADEQUATE, $res['grade']);

    $missingKeys = array_map(static fn (array $m): string => $m['key'], $res['missing_items']);
    assertTrue(in_array('estimated_duration', $missingKeys, true), 'Should flag missing estimated_duration');
    assertTrue(in_array('owner_contact', $missingKeys, true), 'Should flag missing owner_contact');
    assertFalse(in_array('backout_steps', $missingKeys, true), 'Backout steps present');
    assertFalse(in_array('verification_check', $missingKeys, true), 'Verification check present');
});

$t->test('RiskScorer and CabDossier integrate RollbackLinter readiness and missing-item checklist', function (): void {
    $scorer = new RiskScorer();
    $weakRisk = $scorer->score([
        'freeze_status'          => 'clear',
        'highest_ci_criticality' => 'low',
        'collisions_count'       => 0,
        'rollback_plan'          => 'Revert config file.',
        'past_incident_count'    => 0,
    ]);

    assertSame(25, $weakRisk['rollback_readiness']);
    assertSame(7, $weakRisk['breakdown']['rollback_plan']['points']);
    assertSame(RollbackLinter::GRADE_WEAK, $weakRisk['breakdown']['rollback_plan']['grade']);

    $strongRisk = $scorer->score([
        'freeze_status'          => 'clear',
        'highest_ci_criticality' => 'low',
        'collisions_count'       => 0,
        'rollback_plan'          => "1. Rollback via git revert.\n2. Restore DB backup snapshot.\n3. Run smoke test verification.\nEstimated duration: 10 minutes.\nContact: on-call@example.org.",
        'past_incident_count'    => 0,
    ]);

    assertSame(100, $strongRisk['rollback_readiness']);
    assertSame(0, $strongRisk['breakdown']['rollback_plan']['points']);

    $dossier = new CabDossier(
        [
            'id'            => 505,
            'name'          => 'API Gateway Policy Update',
            'rollback_plan' => 'Revert config file.',
        ],
        $weakRisk
    );

    $html = $dossier->renderTablerHtml();
    assertContainsString('Rollback 25/100 (WEAK)', $html);
    assertContainsString('Rollback Plan Linter (25/100 — WEAK)', $html);
    assertNotContainsString('style="', $html);
    assertNotContainsString('onclick=', $html);

    $md = $dossier->toMarkdown();
    assertContainsString('Rollback Readiness', $md);
    assertContainsString('## Rollback Plan Improvements', $md);
});

exit($t->summary());
