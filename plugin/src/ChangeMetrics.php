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

/**
 * Change Velocity & DORA Metrics Analyzer with OWASP CSV formula-injection safe export.
 *
 * Computes:
 * - Change Failure Rate (CFR %) and DORA performance band
 * - Emergency Waiver Ratio %
 * - Freeze-Collision Prevention counts (blocked freezes + prevented CI collisions)
 * - Average Risk Score overall, by category, and by entity
 * - Chronological Monthly Change Volume Trend
 */
final class ChangeMetrics
{
    /**
     * Analyze a collection of change records and compute DORA & ChangeGuard metrics.
     *
     * Each change record may contain:
     * - id: int
     * - name: string
     * - category?: string (default 'Uncategorized')
     * - entity?: string (or entities_id: int)
     * - status?: 'deployed'|'closed'|'solved'|'failed'|'rolled_back'|'incident'|'blocked'|'planned'|string
     * - failed?: bool
     * - waived?: bool (or freeze_status === 'waived')
     * - freeze_status?: 'clear'|'warn'|'block'|'waived'
     * - collisions_count?: int
     * - risk_score?: int|float (or score: int|float)
     * - risk_tier?: string (or tier: string)
     * - rollback_readiness?: int
     * - date?: string (or start_at / evaluated_at, YYYY-MM-DD...)
     *
     * @param list<array<string, mixed>> $changes
     * @param int                        $activeFreezesCount
     * @return array<string, mixed>
     */
    public static function analyze(array $changes, int $activeFreezesCount = 0): array
    {
        $totalChanges = count($changes);
        $deployedChanges = 0;
        $failedChanges = 0;
        $waivedChanges = 0;
        $freezeBlockedCount = 0;
        $collisionPreventedCount = 0;

        $riskSum = 0.0;
        $riskCount = 0;
        $catSums = [];
        $catCounts = [];
        $entitySums = [];
        $entityCounts = [];
        $monthly = [];

        foreach ($changes as $c) {
            $status = strtolower(trim((string) ($c['status'] ?? 'deployed')));
            $freezeStatus = strtolower(trim((string) ($c['freeze_status'] ?? 'clear')));
            $collisions = max(0, (int) ($c['collisions_count'] ?? 0));

            $isFailed = (bool) ($c['failed'] ?? false)
                || in_array($status, ['failed', 'rolled_back', 'rollback', 'incident', 'reverted'], true);

            $isBlocked = $freezeStatus === 'block' || $status === 'blocked';
            $isWaived = (bool) ($c['waived'] ?? false) || $freezeStatus === 'waived';

            // A change counts toward deployed denominator if it was executed (not merely planned/blocked).
            $isDeployed = $isFailed
                || in_array($status, ['deployed', 'closed', 'solved', 'completed', 'applied', 'success'], true);

            if ($isDeployed) {
                $deployedChanges++;
            }
            if ($isFailed) {
                $failedChanges++;
            }
            if ($isWaived) {
                $waivedChanges++;
            }
            if ($isBlocked) {
                $freezeBlockedCount++;
            }
            if ($collisions > 0) {
                $collisionPreventedCount++;
            }

            $score = null;
            if (isset($c['risk_score']) && is_numeric($c['risk_score'])) {
                $score = (float) $c['risk_score'];
            } elseif (isset($c['score']) && is_numeric($c['score'])) {
                $score = (float) $c['score'];
            }

            $category = trim((string) ($c['category'] ?? ''));
            if ($category === '') {
                $category = 'Uncategorized';
            }

            $entity = trim((string) ($c['entity'] ?? ''));
            if ($entity === '') {
                $entity = 'Entity #' . (int) ($c['entities_id'] ?? 0);
            }

            if ($score !== null) {
                $riskSum += $score;
                $riskCount++;

                $catSums[$category] = ($catSums[$category] ?? 0.0) + $score;
                $catCounts[$category] = ($catCounts[$category] ?? 0) + 1;

                $entitySums[$entity] = ($entitySums[$entity] ?? 0.0) + $score;
                $entityCounts[$entity] = ($entityCounts[$entity] ?? 0) + 1;
            }

            $monthKey = self::extractMonth((string) ($c['date'] ?? $c['start_at'] ?? $c['evaluated_at'] ?? ''));
            if ($monthKey !== '') {
                if (!isset($monthly[$monthKey])) {
                    $monthly[$monthKey] = [
                        'month'      => $monthKey,
                        'total'      => 0,
                        'failed'     => 0,
                        'waived'     => 0,
                        'risk_sum'   => 0.0,
                        'risk_count' => 0,
                    ];
                }
                $monthly[$monthKey]['total']++;
                if ($isFailed) {
                    $monthly[$monthKey]['failed']++;
                }
                if ($isWaived) {
                    $monthly[$monthKey]['waived']++;
                }
                if ($score !== null) {
                    $monthly[$monthKey]['risk_sum'] += $score;
                    $monthly[$monthKey]['risk_count']++;
                }
            }
        }

        $cfrPct = $deployedChanges > 0
            ? round(($failedChanges / $deployedChanges) * 100, 1)
            : 0.0;

        $waiverRatioPct = $totalChanges > 0
            ? round(($waivedChanges / $totalChanges) * 100, 1)
            : 0.0;

        $avgRisk = $riskCount > 0 ? round($riskSum / $riskCount, 1) : 0.0;

        $avgRiskByCategory = [];
        foreach ($catSums as $cat => $sum) {
            $avgRiskByCategory[$cat] = round($sum / max(1, $catCounts[$cat]), 1);
        }
        ksort($avgRiskByCategory);

        $avgRiskByEntity = [];
        foreach ($entitySums as $ent => $sum) {
            $avgRiskByEntity[$ent] = round($sum / max(1, $entityCounts[$ent]), 1);
        }
        ksort($avgRiskByEntity);

        ksort($monthly);
        $monthlyTrend = [];
        foreach ($monthly as $bucket) {
            $monthlyTrend[] = [
                'month'    => $bucket['month'],
                'total'    => $bucket['total'],
                'failed'   => $bucket['failed'],
                'waived'   => $bucket['waived'],
                'avg_risk' => $bucket['risk_count'] > 0
                    ? round($bucket['risk_sum'] / $bucket['risk_count'], 1)
                    : 0.0,
            ];
        }

        return [
            'change_failure_rate_pct'          => $cfrPct,
            'dora_cfr_band'                    => self::doraCfrBand($cfrPct),
            'emergency_waiver_ratio_pct'       => $waiverRatioPct,
            'freeze_blocked_count'             => $freezeBlockedCount,
            'collision_prevented_count'        => $collisionPreventedCount,
            'freeze_collision_prevented_total' => $freezeBlockedCount + $collisionPreventedCount,
            'avg_risk_score'                   => $avgRisk,
            'avg_risk_by_category'             => $avgRiskByCategory,
            'avg_risk_by_entity'               => $avgRiskByEntity,
            'monthly_volume_trend'             => $monthlyTrend,
            'totals'                           => [
                'total_changes'    => $totalChanges,
                'deployed_changes' => $deployedChanges,
                'failed_changes'   => $failedChanges,
                'waived_changes'   => $waivedChanges,
                'active_freezes'   => max(0, $activeFreezesCount),
            ],
        ];
    }

    /**
     * Map Change Failure Rate % to standard DORA performance band.
     */
    public static function doraCfrBand(float $cfrPct): string
    {
        if ($cfrPct <= 5.0) {
            return 'elite';
        }
        if ($cfrPct <= 10.0) {
            return 'high';
        }
        if ($cfrPct <= 15.0) {
            return 'medium';
        }
        return 'low';
    }

    /**
     * Neutralize spreadsheet formula injection payloads per OWASP CSV Injection guidance.
     *
     * Prefixes any string starting with '=', '+', '-', '@', "\t", "\r", or "\n"
     * (or leading spaces before '=', '+', '-', '@') with a single quote "'".
     */
    public static function sanitizeCsvCell(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $firstChar = $value[0];
        if (in_array($firstChar, ['=', '+', '-', '@', "\t", "\r", "\n"], true)) {
            return "'" . $value;
        }

        $trimmedLeft = ltrim($value, ' ');
        if ($trimmedLeft !== '' && in_array($trimmedLeft[0], ['=', '+', '-', '@'], true)) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Format a single RFC 4180 CSV row with OWASP formula-injection sanitization on string cells.
     *
     * @param list<int|float|string|bool|null> $cells
     */
    public static function formatCsvRow(array $cells): string
    {
        $encoded = [];
        foreach ($cells as $cell) {
            if ($cell === null) {
                $str = '';
            } elseif (is_bool($cell)) {
                $str = $cell ? 'true' : 'false';
            } elseif (is_int($cell) || is_float($cell)) {
                $str = (string) $cell;
            } else {
                $str = self::sanitizeCsvCell((string) $cell);
            }

            $escaped = str_replace('"', '""', $str);
            $encoded[] = '"' . $escaped . '"';
        }

        return implode(',', $encoded);
    }

    /**
     * Export change audit records as an OWASP CSV formula-injection safe RFC 4180 CSV document.
     *
     * @param list<array<string, mixed>> $changes
     */
    public static function toCsv(array $changes): string
    {
        $rows = [];
        $rows[] = self::formatCsvRow([
            'change_id',
            'name',
            'entity',
            'category',
            'date',
            'status',
            'freeze_status',
            'waived',
            'collisions_count',
            'risk_score',
            'risk_tier',
            'rollback_readiness',
            'failed',
        ]);

        foreach ($changes as $c) {
            $status = strtolower(trim((string) ($c['status'] ?? 'deployed')));
            $freezeStatus = strtolower(trim((string) ($c['freeze_status'] ?? 'clear')));
            $isFailed = (bool) ($c['failed'] ?? false)
                || in_array($status, ['failed', 'rolled_back', 'rollback', 'incident', 'reverted'], true);
            $isWaived = (bool) ($c['waived'] ?? false) || $freezeStatus === 'waived';

            $entity = trim((string) ($c['entity'] ?? ''));
            if ($entity === '') {
                $entity = 'Entity #' . (int) ($c['entities_id'] ?? 0);
            }

            $category = trim((string) ($c['category'] ?? '')) ?: 'Uncategorized';
            $date = (string) ($c['date'] ?? $c['start_at'] ?? $c['evaluated_at'] ?? '');
            $score = isset($c['risk_score']) ? (int) $c['risk_score'] : (int) ($c['score'] ?? 0);
            $tier = (string) ($c['risk_tier'] ?? $c['tier'] ?? 'low');
            $rollbackReadiness = isset($c['rollback_readiness']) ? (int) $c['rollback_readiness'] : 0;

            $rows[] = self::formatCsvRow([
                (int) ($c['id'] ?? 0),
                (string) ($c['name'] ?? ''),
                $entity,
                $category,
                $date,
                $status,
                $freezeStatus,
                $isWaived ? 'yes' : 'no',
                max(0, (int) ($c['collisions_count'] ?? 0)),
                $score,
                $tier,
                $rollbackReadiness,
                $isFailed ? 'yes' : 'no',
            ]);
        }

        return implode("\r\n", $rows) . "\r\n";
    }

    private static function extractMonth(string $dateStr): string
    {
        $trimmed = trim($dateStr);
        if (preg_match('/^(\d{4}-\d{2})/', $trimmed, $m) === 1) {
            return $m[1];
        }
        return '';
    }
}
