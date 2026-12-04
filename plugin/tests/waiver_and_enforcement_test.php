<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\ChangeGuardEngine;
use GlpiPlugin\Changeguard\CollisionDetector;
use GlpiPlugin\Changeguard\FreezeWindow;
use GlpiPlugin\Changeguard\Integrations\ApprovalFlowAdapter;
use GlpiPlugin\Changeguard\Integrations\RealtimeAdapter;
use GlpiPlugin\Changeguard\Integrations\SiemBridgeAdapter;
use GlpiPlugin\Changeguard\RiskScorer;
use GlpiPlugin\Changeguard\Waiver;

$t = new TestRunner('waiver_and_enforcement_test');

$t->test('warn freeze window warns without blocking', function (): void {
    $engine = new ChangeGuardEngine(
        new CollisionDetector(),
        new RiskScorer(),
        new ApprovalFlowAdapter(false),
        new RealtimeAdapter(false),
        new SiemBridgeAdapter(false),
    );

    $warnWindow = FreezeWindow::fromArray([
        'id'          => 10,
        'name'        => 'Soft Retail Freeze',
        'entities_id' => 1,
        'enforcement' => FreezeWindow::ENFORCEMENT_WARN,
        'recurrence'  => FreezeWindow::RECURRENCE_ONCE,
        'start_at'    => '2026-11-20 00:00:00',
        'end_at'      => '2026-11-30 23:59:59',
    ]);

    $res = $engine->evaluate(
        [
            'id'          => 50,
            'name'        => 'Cache Tuning',
            'entities_id' => 1,
            'start_at'    => '2026-11-22 10:00:00+00:00',
            'end_at'      => '2026-11-22 11:00:00+00:00',
        ],
        [$warnWindow],
        [],
        [],
        [],
        new DateTimeImmutable('2026-11-21 09:00:00+00:00')
    );

    assertSame('warn', $res['action']);
    assertSame('warn', $res['freeze_status']);
});

$t->test('block freeze window blocks when no valid waiver exists and emits SIEM + Realtime events', function (): void {
    $siemEvents = [];
    $realtimeEvents = [];

    $engine = new ChangeGuardEngine(
        new CollisionDetector(),
        new RiskScorer(),
        new ApprovalFlowAdapter(false),
        new RealtimeAdapter(true, static function (string $type, array $payload) use (&$realtimeEvents): bool {
            $realtimeEvents[] = $type;
            return true;
        }),
        new SiemBridgeAdapter(true, static function (string $event, string $severity, array $record) use (&$siemEvents): bool {
            $siemEvents[] = $event;
            return true;
        }),
    );

    $blockWindow = FreezeWindow::fromArray([
        'id'          => 11,
        'name'        => 'Payroll Hard Freeze',
        'entities_id' => 1,
        'enforcement' => FreezeWindow::ENFORCEMENT_BLOCK,
        'recurrence'  => FreezeWindow::RECURRENCE_ONCE,
        'start_at'    => '2026-03-25 00:00:00',
        'end_at'      => '2026-03-28 23:59:59',
    ]);

    $res = $engine->evaluate(
        [
            'id'          => 51,
            'name'        => 'ERP Upgrade',
            'entities_id' => 1,
            'start_at'    => '2026-03-26 10:00:00+00:00',
            'end_at'      => '2026-03-26 12:00:00+00:00',
        ],
        [$blockWindow],
        [],
        [],
        [],
        new DateTimeImmutable('2026-03-25 08:00:00+00:00')
    );

    assertSame('block', $res['action']);
    assertSame('block', $res['freeze_status']);
    assertTrue(in_array('changeguard.freeze_blocked', $realtimeEvents, true), 'Realtime freeze_blocked expected');
    assertTrue(in_array('changeguard.freeze.blocked', $siemEvents, true), 'SIEM freeze.blocked expected');
});

$t->test('approved non-expired waiver bypasses block freeze and audits to SIEM', function (): void {
    $siemEvents = [];
    $siem = new SiemBridgeAdapter(true, static function (string $event, string $severity, array $record) use (&$siemEvents): bool {
        $siemEvents[] = [$event, $severity];
        return true;
    });
    $realtime = new RealtimeAdapter(false);

    $now = new DateTimeImmutable('2026-03-26 09:00:00+00:00');
    $pendingWaiver = new Waiver(
        id: 77,
        changesId: 52,
        freezeWindowsId: 11,
        entitiesId: 1,
        status: Waiver::STATUS_PENDING,
        requestedBy: 10,
        approvedBy: 0,
        justification: 'Critical CVE-2026-0001 hotfix required by SecOps',
        expiresAt: new DateTimeImmutable('2026-03-26 18:00:00+00:00'),
    );

    $approvedWaiver = $pendingWaiver->approve(99, 'Approved by eCAB chair', $now, $siem, $realtime);
    assertSame(Waiver::STATUS_APPROVED, $approvedWaiver->status);
    assertTrue($approvedWaiver->isValidFor(52, 11, $now));

    $engine = new ChangeGuardEngine(
        new CollisionDetector(),
        new RiskScorer(),
        new ApprovalFlowAdapter(false),
        $realtime,
        $siem,
    );

    $blockWindow = FreezeWindow::fromArray([
        'id'          => 11,
        'name'        => 'Payroll Hard Freeze',
        'entities_id' => 1,
        'enforcement' => FreezeWindow::ENFORCEMENT_BLOCK,
        'recurrence'  => FreezeWindow::RECURRENCE_ONCE,
        'start_at'    => '2026-03-25 00:00:00',
        'end_at'      => '2026-03-28 23:59:59',
    ]);

    $res = $engine->evaluate(
        [
            'id'          => 52,
            'name'        => 'Emergency Security Hotfix',
            'entities_id' => 1,
            'start_at'    => '2026-03-26 10:00:00+00:00',
            'end_at'      => '2026-03-26 11:00:00+00:00',
        ],
        [$blockWindow],
        [$approvedWaiver],
        [],
        [],
        $now
    );

    assertSame('warn', $res['action'], 'Waived block freeze should downgrade to warn');
    assertSame('waived', $res['freeze_status']);
    assertSame(77, $res['active_waiver']?->id);
    assertTrue(
        in_array(['changeguard.waiver.approved', 'high'], $siemEvents, true),
        'SIEM must record waiver approval'
    );
    assertTrue(
        in_array(['changeguard.freeze.waived', 'high'], $siemEvents, true),
        'SIEM must record freeze bypass via waiver'
    );
});

$t->test('expired, revoked, or pending waivers do NOT bypass block freeze', function (): void {
    $now = new DateTimeImmutable('2026-03-26 12:00:00+00:00');

    $expired = new Waiver(
        id: 80,
        changesId: 53,
        freezeWindowsId: 11,
        entitiesId: 1,
        status: Waiver::STATUS_APPROVED,
        requestedBy: 10,
        approvedBy: 99,
        justification: 'Urgent patch',
        expiresAt: new DateTimeImmutable('2026-03-26 11:00:00+00:00'),
    );
    assertFalse($expired->isValidFor(53, 11, $now), 'Expired waiver must be invalid');

    $revoked = $expired->revoke(99, 'Postponed', $now);
    assertFalse($revoked->isValidFor(53, 11, new DateTimeImmutable('2026-03-26 10:00:00+00:00')), 'Revoked waiver must be invalid');

    $pending = new Waiver(
        id: 81,
        changesId: 53,
        freezeWindowsId: 11,
        entitiesId: 1,
        status: Waiver::STATUS_PENDING,
        requestedBy: 10,
        approvedBy: 0,
        justification: 'Awaiting CAB',
        expiresAt: new DateTimeImmutable('2026-03-27 12:00:00+00:00'),
    );
    assertFalse($pending->isValidFor(53, 11, $now), 'Pending waiver must be invalid');
});

exit($t->summary());
