<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use GlpiPlugin\Changeguard\CollisionDetector;

$t = new TestRunner('collision_detector_test');
$detector = new CollisionDetector();

$t->test('detects overlapping Changes targeting the same CI and computes overlap minutes', function () use ($detector): void {
    $target = [
        'id'       => 100,
        'name'     => 'Upgrade Core DB',
        'start_at' => '2026-07-10 22:00:00+00:00',
        'end_at'   => '2026-07-11 00:00:00+00:00',
        'items'    => [
            ['itemtype' => 'Computer', 'items_id' => 501, 'name' => 'db-prod-01', 'criticality' => 'critical'],
            ['itemtype' => 'NetworkEquipment', 'items_id' => 99, 'name' => 'core-sw-01', 'criticality' => 'high'],
        ],
    ];

    $scheduled = [
        // Self should be ignored
        $target,
        // Overlapping on db-prod-01 for 60 minutes
        [
            'id'       => 101,
            'name'     => 'OS Kernel Patch',
            'start_at' => '2026-07-10 23:00:00+00:00',
            'end_at'   => '2026-07-11 02:00:00+00:00',
            'status'   => 'accepted',
            'items'    => [
                ['itemtype' => 'Computer', 'items_id' => 501, 'name' => 'db-prod-01', 'criticality' => 'critical'],
            ],
        ],
        // Overlapping time, but disjoint CI -> no collision
        [
            'id'       => 102,
            'name'     => 'Mail Relay Cert',
            'start_at' => '2026-07-10 22:30:00+00:00',
            'end_at'   => '2026-07-10 23:30:00+00:00',
            'items'    => [
                ['itemtype' => 'Computer', 'items_id' => 777, 'name' => 'mail-01', 'criticality' => 'medium'],
            ],
        ],
        // Same CI, but non-overlapping time -> no collision
        [
            'id'       => 103,
            'name'     => 'Morning Backup Tuning',
            'start_at' => '2026-07-11 04:00:00+00:00',
            'end_at'   => '2026-07-11 05:00:00+00:00',
            'items'    => [
                ['itemtype' => 'Computer', 'items_id' => 501, 'name' => 'db-prod-01', 'criticality' => 'critical'],
            ],
        ],
        // Same CI + overlapping time, but closed -> ignored
        [
            'id'       => 104,
            'name'     => 'Cancelled Patch',
            'start_at' => '2026-07-10 22:00:00+00:00',
            'end_at'   => '2026-07-10 23:00:00+00:00',
            'status'   => 'cancelled',
            'items'    => [
                ['itemtype' => 'Computer', 'items_id' => 501, 'name' => 'db-prod-01', 'criticality' => 'critical'],
            ],
        ],
    ];

    $collisions = $detector->detect($target, $scheduled);
    assertSame(1, count($collisions));
    assertSame(101, $collisions[0]['conflicting_change_id']);
    assertSame(60, $collisions[0]['overlap_minutes']);
    assertSame('critical', $collisions[0]['severity']);
    assertSame(1, count($collisions[0]['shared_items']));
    assertSame('db-prod-01', $collisions[0]['shared_items'][0]['name']);
});

$t->test('sorts collisions by highest severity then longest overlap', function () use ($detector): void {
    $target = [
        'id'       => 200,
        'name'     => 'Multi-CI Change',
        'start_at' => '2026-07-10 20:00:00+00:00',
        'end_at'   => '2026-07-10 23:00:00+00:00',
        'items'    => [
            ['itemtype' => 'Computer', 'items_id' => 1, 'criticality' => 'medium'],
            ['itemtype' => 'Computer', 'items_id' => 2, 'criticality' => 'critical'],
        ],
    ];

    $scheduled = [
        [
            'id'       => 201,
            'name'     => 'Medium CI Long Overlap',
            'start_at' => '2026-07-10 20:00:00+00:00',
            'end_at'   => '2026-07-10 23:00:00+00:00',
            'items'    => [['itemtype' => 'Computer', 'items_id' => 1, 'criticality' => 'medium']],
        ],
        [
            'id'       => 202,
            'name'     => 'Critical CI Short Overlap',
            'start_at' => '2026-07-10 22:30:00+00:00',
            'end_at'   => '2026-07-10 23:00:00+00:00',
            'items'    => [['itemtype' => 'Computer', 'items_id' => 2, 'criticality' => 'critical']],
        ],
    ];

    $collisions = $detector->detect($target, $scheduled);
    assertSame(2, count($collisions));
    assertSame(202, $collisions[0]['conflicting_change_id'], 'Critical severity must sort before medium');
    assertSame(201, $collisions[1]['conflicting_change_id']);
});

exit($t->summary());
