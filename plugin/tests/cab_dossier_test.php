<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\CabDossier;
use GlpiPlugin\Changeguard\FreezeWindow;
use GlpiPlugin\Changeguard\RiskScorer;

$t = new TestRunner('cab_dossier_test');

$t->test('complete low-risk change yields 100% completeness and ready verdict', function (): void {
    $scorer = new RiskScorer();
    $risk = $scorer->score([
        'freeze_status'          => 'clear',
        'highest_ci_criticality' => 'low',
        'collisions_count'       => 0,
        'rollback_plan'          => 'Restore VM snapshot and run smoke validation checklist.',
        'rollback_verified'      => true,
        'past_incident_count'    => 0,
    ]);

    $dossier = new CabDossier(
        [
            'id'               => 301,
            'name'             => 'TLS Certificate Renewal',
            'entities_id'      => 1,
            'start_at'         => '2026-08-01 06:00:00+00:00',
            'end_at'           => '2026-08-01 06:30:00+00:00',
            'impact_content'   => 'Zero downtime reload of ingress controller.',
            'rollback_plan'    => 'Restore previous secret revision via gitops.',
            'testing_evidence' => 'Verified on staging-eu-01 with openssl s_client.',
        ],
        $risk,
        [],
        [],
        null
    );

    $arr = $dossier->toArray();
    assertSame(CabDossier::VERDICT_READY, $arr['readiness']['verdict']);
    assertSame(100, $arr['readiness']['completeness_pct']);
    assertSame(6, $arr['readiness']['passed_controls']);

    $json = $dossier->toJson();
    $decoded = json_decode($json, true);
    assertTrue(is_array($decoded));
    assertSame(301, $decoded['change']['id']);

    $md = $dossier->toMarkdown();
    assertContainsString('# CAB Dossier: Change #301', $md);
    assertContainsString('- [x] **Rollback Plan**', $md);
});

$t->test('missing rollback plan and block freeze yields blocked verdict', function (): void {
    $fw = FreezeWindow::fromArray([
        'id'          => 20,
        'name'        => 'Fiscal Year-End Close',
        'enforcement' => FreezeWindow::ENFORCEMENT_BLOCK,
    ]);

    $scorer = new RiskScorer();
    $risk = $scorer->score([
        'freeze_status'          => 'block',
        'highest_ci_criticality' => 'critical',
        'collisions_count'       => 1,
        'rollback_plan'          => '',
        'past_incident_count'    => 3,
    ]);

    $dossier = new CabDossier(
        [
            'id'   => 302,
            'name' => 'Core Switch Firmware <script>alert(1)</script>',
        ],
        $risk,
        [$fw],
        [['conflicting_change_id' => 99]],
        null
    );

    $arr = $dossier->toArray();
    assertSame(CabDossier::VERDICT_BLOCKED, $arr['readiness']['verdict']);
    assertTrue($arr['readiness']['completeness_pct'] < 50);

    $html = $dossier->renderTablerHtml();
    // Strict XSS escaping check
    assertNotContainsString('<script>', $html, 'HTML output must escape script tags');
    assertContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    // Strict CSP check: no inline style= or onclick= attributes
    assertNotContainsString('style="', $html, 'Strict CSP: no inline style attributes');
    assertNotContainsString('onclick=', $html, 'Strict CSP: no inline JS handlers');
    // Native GLPI Tabler classes present
    assertContainsString('class="card cg-dossier"', $html);
    assertContainsString('ti ti-shield-check', $html);
});

exit($t->summary());
