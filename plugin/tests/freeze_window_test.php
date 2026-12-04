<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\FreezeWindow;

$t = new TestRunner('freeze_window_test');

$t->test('one-off freeze window matches overlapping change and ignores non-overlapping', function (): void {
    $fw = FreezeWindow::fromArray([
        'id'           => 1,
        'name'         => 'Q4 Release Freeze',
        'entities_id'  => 10,
        'is_recursive' => true,
        'enforcement'  => 'block',
        'recurrence'   => 'once',
        'start_at'     => '2026-11-25 00:00:00',
        'end_at'       => '2026-11-30 23:59:59',
        'timezone'     => 'UTC',
    ]);

    assertTrue($fw->overlaps(
        new DateTimeImmutable('2026-11-24 22:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-11-25 02:00:00', new DateTimeZone('UTC')),
        10
    ), 'Partial overlap at start should match');

    assertFalse($fw->overlaps(
        new DateTimeImmutable('2026-12-01 00:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-12-01 03:00:00', new DateTimeZone('UTC')),
        10
    ), 'After window should not match');
});

$t->test('entity scoping respects is_recursive and ancestor chain', function (): void {
    $recursive = FreezeWindow::fromArray([
        'id'           => 2,
        'name'         => 'Root Freeze',
        'entities_id'  => 0,
        'is_recursive' => true,
        'recurrence'   => 'once',
        'start_at'     => '2026-06-01 00:00:00',
        'end_at'       => '2026-06-02 00:00:00',
    ]);

    $nonRecursive = FreezeWindow::fromArray([
        'id'           => 3,
        'name'         => 'Root Only Freeze',
        'entities_id'  => 0,
        'is_recursive' => false,
        'recurrence'   => 'once',
        'start_at'     => '2026-06-01 00:00:00',
        'end_at'       => '2026-06-02 00:00:00',
    ]);

    $start = new DateTimeImmutable('2026-06-01 10:00:00', new DateTimeZone('UTC'));
    $end = new DateTimeImmutable('2026-06-01 12:00:00', new DateTimeZone('UTC'));

    assertTrue($recursive->overlaps($start, $end, 42, [0, 5]), 'Recursive root freeze should apply to child entity');
    assertFalse($nonRecursive->overlaps($start, $end, 42, [0, 5]), 'Non-recursive root freeze should not apply to child');
    assertTrue($nonRecursive->overlaps($start, $end, 0, []), 'Non-recursive freeze still applies to exact entity');
});

$t->test('monthly_day payroll preset matches 25..28 and skips day 24/29', function (): void {
    $presets = FreezeWindow::presets();
    $payroll = FreezeWindow::fromArray(array_merge(['id' => 4, 'entities_id' => 0, 'is_recursive' => true], $presets[FreezeWindow::PRESET_PAYROLL]));

    assertTrue($payroll->overlaps(
        new DateTimeImmutable('2026-03-26 14:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-03-26 15:00:00', new DateTimeZone('UTC')),
        0
    ));
    assertFalse($payroll->overlaps(
        new DateTimeImmutable('2026-03-24 14:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-03-24 15:00:00', new DateTimeZone('UTC')),
        0
    ));
    assertFalse($payroll->overlaps(
        new DateTimeImmutable('2026-03-29 01:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-03-29 02:00:00', new DateTimeZone('UTC')),
        0
    ));
});

$t->test('yearly_range fiscal close wraps cleanly across New Year', function (): void {
    $presets = FreezeWindow::presets();
    $fiscal = FreezeWindow::fromArray(array_merge(['id' => 5, 'entities_id' => 0, 'is_recursive' => true], $presets[FreezeWindow::PRESET_FISCAL_CLOSE]));

    assertTrue($fiscal->overlaps(
        new DateTimeImmutable('2026-12-28 10:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-12-28 12:00:00', new DateTimeZone('UTC')),
        0
    ));
    assertTrue($fiscal->overlaps(
        new DateTimeImmutable('2027-01-03 10:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2027-01-03 12:00:00', new DateTimeZone('UTC')),
        0
    ));
    assertFalse($fiscal->overlaps(
        new DateTimeImmutable('2027-01-10 10:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2027-01-10 12:00:00', new DateTimeZone('UTC')),
        0
    ));
});

$t->test('weekly overnight window catches early-morning change from previous weekday', function (): void {
    // Friday 22:00 .. Saturday 04:00
    $fw = FreezeWindow::fromArray([
        'id'              => 6,
        'name'            => 'Friday Night Batch Freeze',
        'entities_id'     => 1,
        'recurrence'      => 'weekly',
        'recurrence_rule' => ['days' => [5], 'start_time' => '22:00', 'end_time' => '04:00'],
        'timezone'        => 'UTC',
    ]);

    // 2026-05-02 is Saturday 02:00 UTC (falls inside Friday 2026-05-01 22:00..04:00)
    assertTrue($fw->overlaps(
        new DateTimeImmutable('2026-05-02 02:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-05-02 02:30:00', new DateTimeZone('UTC')),
        1
    ));

    // Saturday 06:00 UTC is outside
    assertFalse($fw->overlaps(
        new DateTimeImmutable('2026-05-02 06:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-05-02 07:00:00', new DateTimeZone('UTC')),
        1
    ));
});

$t->test('monthly_nth_weekday matches last Friday of month', function (): void {
    $fw = FreezeWindow::fromArray([
        'id'              => 7,
        'name'            => 'Last Friday Freeze',
        'entities_id'     => 0,
        'recurrence'      => 'monthly_nth_weekday',
        'recurrence_rule' => ['weekday' => 5, 'nth' => -1, 'start_time' => '08:00', 'end_time' => '20:00'],
        'timezone'        => 'UTC',
    ]);

    // May 2026: last Friday is May 29
    assertTrue($fw->overlaps(
        new DateTimeImmutable('2026-05-29 10:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-05-29 11:00:00', new DateTimeZone('UTC')),
        0
    ));
    // May 22 is the 4th Friday, not the last
    assertFalse($fw->overlaps(
        new DateTimeImmutable('2026-05-22 10:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-05-22 11:00:00', new DateTimeZone('UTC')),
        0
    ));
});

$t->test('inactive freeze window never matches', function (): void {
    $fw = FreezeWindow::fromArray([
        'id'        => 8,
        'name'      => 'Disabled Freeze',
        'is_active' => false,
        'recurrence' => 'daily',
        'recurrence_rule' => ['start_time' => '00:00', 'end_time' => '23:59'],
    ]);

    assertFalse($fw->overlaps(
        new DateTimeImmutable('2026-05-01 12:00:00', new DateTimeZone('UTC')),
        new DateTimeImmutable('2026-05-01 13:00:00', new DateTimeZone('UTC')),
        0
    ));
});

exit($t->summary());
