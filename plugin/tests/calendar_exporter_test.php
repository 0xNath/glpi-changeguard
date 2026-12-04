<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\CalendarExporter;
use GlpiPlugin\Changeguard\FreezeWindow;

$t = new TestRunner('calendar_exporter_test');

$t->test('exports RFC 5545 VCALENDAR with CRLF, UTC timestamps, deterministic UIDs, and risk-tier categories', function (): void {
    $freeze = FreezeWindow::fromArray([
        'id'           => 10,
        'name'         => 'Monthly Payroll Freeze; Finance, EU',
        'entities_id'  => 2,
        'is_recursive' => true,
        'enforcement'  => FreezeWindow::ENFORCEMENT_BLOCK,
        'preset'       => FreezeWindow::PRESET_PAYROLL,
        'recurrence'   => FreezeWindow::RECURRENCE_ONCE,
        'start_at'     => '2026-06-25 00:00:00',
        'end_at'       => '2026-06-28 23:59:59',
        'timezone'     => 'UTC',
        'comment'      => 'No ERP deployments during payroll run.',
    ]);

    $changes = [
        [
            'id'                 => 401,
            'name'               => 'Core DB PostgreSQL 17 Upgrade',
            'start_at'           => '2026-06-15 02:00:00+02:00',
            'end_at'             => '2026-06-15 04:00:00+02:00',
            'risk_score'         => 82,
            'risk_tier'          => 'critical',
            'approval_level'     => 'ecab_executive',
            'freeze_status'      => 'clear',
            'rollback_readiness' => 90,
        ],
    ];

    $exporter = new CalendarExporter('corp.example.org', 'Corp ChangeGuard');
    $stamp = new DateTimeImmutable('2026-06-01 00:00:00+00:00');
    $rangeStart = new DateTimeImmutable('2026-06-01 00:00:00+00:00');
    $rangeEnd = new DateTimeImmutable('2026-07-01 00:00:00+00:00');

    $ics1 = $exporter->export([$freeze], $changes, $rangeStart, $rangeEnd, $stamp);
    $ics2 = $exporter->export([$freeze], $changes, $rangeStart, $rangeEnd, $stamp);

    // Deterministic output & UIDs
    assertSame($ics1, $ics2, 'Export must be deterministic for identical inputs');

    // Strict CRLF line endings (no bare LF)
    assertTrue(str_ends_with($ics1, "\r\n"), 'ICS must end with CRLF');
    $withoutCrlf = str_replace("\r\n", '', $ics1);
    assertFalse(str_contains($withoutCrlf, "\n"), 'ICS must not contain bare LF');
    assertFalse(str_contains($withoutCrlf, "\r"), 'ICS must not contain bare CR');

    // VCALENDAR envelope & UTC timestamps
    assertContainsString("BEGIN:VCALENDAR\r\n", $ics1);
    assertContainsString("VERSION:2.0\r\n", $ics1);
    assertContainsString("END:VCALENDAR\r\n", $ics1);
    assertContainsString("DTSTART:20260625T000000Z\r\n", $ics1);
    assertContainsString("DTEND:20260628T235959Z\r\n", $ics1);
    // 02:00+02:00 converts to 00:00Z
    assertContainsString("DTSTART:20260615T000000Z\r\n", $ics1);
    assertContainsString("DTEND:20260615T020000Z\r\n", $ics1);

    // Deterministic UIDs and categories
    assertContainsString("UID:changeguard-change-401@corp.example.org\r\n", $ics1);
    assertContainsString("CATEGORIES:CHANGEGUARD,FREEZE,FREEZE-BLOCK,PAYROLL\r\n", $ics1);
    assertContainsString("CATEGORIES:CHANGEGUARD,CHANGE,RISK-CRITICAL\r\n", $ics1);

    // RFC 5545 text escaping (; and ,)
    $unfolded = str_replace("\r\n ", '', $ics1);
    assertContainsString('Monthly Payroll Freeze\; Finance\, EU', $unfolded);
});

$t->test('enforces RFC 5545 75-octet folding without splitting multi-byte UTF-8 characters', function (): void {
    $longUtf8 = 'SUMMARY:' . str_repeat('Événement-gel-production-', 8);
    $folded = CalendarExporter::foldLine($longUtf8);

    assertContainsString("\r\n ", $folded, 'Long line must be folded with CRLF + space');

    foreach (explode("\r\n", $folded) as $segment) {
        assertTrue(strlen($segment) <= 75, 'Each folded segment must be <= 75 octets, got ' . strlen($segment));
        assertTrue(mb_check_encoding($segment, 'UTF-8'), 'Folded segment must remain valid UTF-8');
    }

    assertSame($longUtf8, str_replace("\r\n ", '', $folded), 'Unfolding must recover original line');
});

$t->test('expands recurring weekly and yearly_range freeze windows within horizon', function (): void {
    $weekly = FreezeWindow::fromArray([
        'id'              => 20,
        'name'            => 'Friday Freeze',
        'entities_id'     => 1,
        'enforcement'     => FreezeWindow::ENFORCEMENT_WARN,
        'recurrence'      => FreezeWindow::RECURRENCE_WEEKLY,
        'recurrence_rule' => ['days' => [5], 'start_time' => '14:00', 'end_time' => '22:00'],
        'timezone'        => 'UTC',
    ]);

    $yearly = FreezeWindow::fromArray([
        'id'              => 21,
        'name'            => 'Fiscal Year-End',
        'entities_id'     => 1,
        'enforcement'     => FreezeWindow::ENFORCEMENT_BLOCK,
        'recurrence'      => FreezeWindow::RECURRENCE_YEARLY_RANGE,
        'recurrence_rule' => ['start_md' => '12-20', 'end_md' => '01-05'],
        'timezone'        => 'UTC',
    ]);

    $exporter = new CalendarExporter();
    $ics = $exporter->export(
        [$weekly, $yearly],
        [],
        new DateTimeImmutable('2026-12-01 00:00:00+00:00'),
        new DateTimeImmutable('2026-12-31 23:59:59+00:00'),
        new DateTimeImmutable('2026-12-01 00:00:00+00:00')
    );

    // December 2026 has 4 Fridays (4, 11, 18, 25) + 1 yearly fiscal close occurrence = 5 VEVENTs
    assertSame(5, substr_count($ics, 'BEGIN:VEVENT'));
    assertContainsString('DTSTART:20261220T000000Z', $ics);
    assertContainsString('DTEND:20270105T235959Z', $ics);
});

exit($t->summary());
