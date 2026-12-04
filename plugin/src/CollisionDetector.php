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

/**
 * Automatic collision detector flagging overlapping Changes targeting
 * the same Configuration Items (CIs), assets, or services within the
 * same maintenance window.
 */
final class CollisionDetector
{
    /**
     * Detect collisions between a target Change and existing scheduled Changes.
     *
     * Each change entry expects:
     * - id: int
     * - name: string
     * - start_at: string|DateTimeImmutable
     * - end_at: string|DateTimeImmutable
     * - status?: string (closed/cancelled/refused are ignored)
     * - items: list<array{itemtype: string, items_id: int, name?: string, criticality?: string}>
     *
     * @param array<string, mixed>       $targetChange
     * @param list<array<string, mixed>> $scheduledChanges
     * @return list<array<string, mixed>>
     */
    public function detect(array $targetChange, array $scheduledChanges): array
    {
        $targetId = (int) ($targetChange['id'] ?? 0);
        $targetStart = $this->parseDate($targetChange['start_at'] ?? null);
        $targetEnd = $this->parseDate($targetChange['end_at'] ?? null);
        if ($targetStart === null || $targetEnd === null) {
            return [];
        }
        if ($targetEnd < $targetStart) {
            $targetEnd = $targetStart;
        }

        $targetCis = $this->indexItems($targetChange['items'] ?? []);
        if ($targetCis === []) {
            return [];
        }

        $collisions = [];
        foreach ($scheduledChanges as $other) {
            $otherId = (int) ($other['id'] ?? 0);
            if ($targetId > 0 && $otherId === $targetId) {
                continue;
            }

            $status = strtolower((string) ($other['status'] ?? 'active'));
            if (in_array($status, ['closed', 'cancelled', 'refused', 'solved'], true)) {
                continue;
            }

            $otherStart = $this->parseDate($other['start_at'] ?? null);
            $otherEnd = $this->parseDate($other['end_at'] ?? null);
            if ($otherStart === null || $otherEnd === null) {
                continue;
            }
            if ($otherEnd < $otherStart) {
                $otherEnd = $otherStart;
            }

            // Intervals overlap when startA <= endB && endA >= startB.
            if ($targetStart > $otherEnd || $targetEnd < $otherStart) {
                continue;
            }

            $otherCis = $this->indexItems($other['items'] ?? []);
            $sharedKeys = array_intersect(array_keys($targetCis), array_keys($otherCis));
            if ($sharedKeys === []) {
                continue;
            }

            $overlapStart = $targetStart > $otherStart ? $targetStart : $otherStart;
            $overlapEnd = $targetEnd < $otherEnd ? $targetEnd : $otherEnd;
            $overlapMinutes = max(0, (int) round(($overlapEnd->getTimestamp() - $overlapStart->getTimestamp()) / 60));

            $sharedItems = [];
            $maxCriticality = 'low';
            foreach ($sharedKeys as $key) {
                $ci = $targetCis[$key];
                $crit = $this->maxCriticality($ci['criticality'], $otherCis[$key]['criticality']);
                $maxCriticality = $this->maxCriticality($maxCriticality, $crit);
                $sharedItems[] = [
                    'itemtype'    => $ci['itemtype'],
                    'items_id'    => $ci['items_id'],
                    'name'        => $ci['name'] !== '' ? $ci['name'] : $otherCis[$key]['name'],
                    'criticality' => $crit,
                ];
            }

            $collisions[] = [
                'conflicting_change_id'   => $otherId,
                'conflicting_change_name' => (string) ($other['name'] ?? "Change #{$otherId}"),
                'overlap_start'           => $overlapStart->format(DATE_ATOM),
                'overlap_end'             => $overlapEnd->format(DATE_ATOM),
                'overlap_minutes'         => $overlapMinutes,
                'severity'                => $maxCriticality,
                'shared_items'            => $sharedItems,
            ];
        }

        // Sort highest severity first, then longest overlap.
        usort($collisions, function (array $a, array $b): int {
            $cmp = $this->criticalityRank($b['severity']) <=> $this->criticalityRank($a['severity']);
            if ($cmp !== 0) {
                return $cmp;
            }
            return $b['overlap_minutes'] <=> $a['overlap_minutes'];
        });

        return $collisions;
    }

    /**
     * @param mixed $items
     * @return array<string, array{itemtype: string, items_id: int, name: string, criticality: string}>
     */
    private function indexItems(mixed $items): array
    {
        if (!is_array($items)) {
            return [];
        }

        $indexed = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $type = trim((string) ($item['itemtype'] ?? ''));
            $id = (int) ($item['items_id'] ?? 0);
            if ($type === '' || $id <= 0) {
                continue;
            }
            $key = strtolower($type) . ':' . $id;
            $indexed[$key] = [
                'itemtype'    => $type,
                'items_id'    => $id,
                'name'        => trim((string) ($item['name'] ?? '')),
                'criticality' => $this->normalizeCriticality((string) ($item['criticality'] ?? 'medium')),
            ];
        }

        return $indexed;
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

    private function normalizeCriticality(string $level): string
    {
        $level = strtolower(trim($level));
        return match ($level) {
            'critical', 'very_high', 'tier0', 'tier1' => 'critical',
            'high', 'tier2' => 'high',
            'medium', 'normal', 'tier3' => 'medium',
            default => 'low',
        };
    }

    private function criticalityRank(string $level): int
    {
        return match ($level) {
            'critical' => 4,
            'high'     => 3,
            'medium'   => 2,
            default    => 1,
        };
    }

    private function maxCriticality(string $a, string $b): string
    {
        return $this->criticalityRank($a) >= $this->criticalityRank($b) ? $a : $b;
    }
}
