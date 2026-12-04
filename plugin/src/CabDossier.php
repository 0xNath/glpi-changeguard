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
 * Structured CAB (Change Advisory Board) Review Dossier.
 *
 * Produces:
 * - Normalized checklist (impact assessment, rollback plan, testing evidence,
 *   freeze status, CI collision check, Dynatrace health, risk breakdown, waiver)
 * - Completeness percentage (0-100) and readiness verdict ('ready'|'needs_attention'|'blocked')
 * - Structured exports: toArray(), toJson(), toMarkdown()
 * - Strict-CSP native GLPI 11/12 Tabler/Bootstrap HTML renderer: renderTablerHtml()
 */
final class CabDossier
{
    public const VERDICT_READY = 'ready';
    public const VERDICT_NEEDS_ATTENTION = 'needs_attention';
    public const VERDICT_BLOCKED = 'blocked';

    /** @var array<string, mixed> */
    private array $data;

    /**
     * @param array<string, mixed>       $change
     * @param array<string, mixed>       $riskAssessment Output from RiskScorer::score()
     * @param list<FreezeWindow>         $matchingFreezes
     * @param list<array<string, mixed>> $collisions
     * @param ?Waiver                    $activeWaiver
     */
    public function __construct(
        array $change,
        array $riskAssessment,
        array $matchingFreezes = [],
        array $collisions = [],
        ?Waiver $activeWaiver = null,
    ) {
        $this->data = $this->build($change, $riskAssessment, $matchingFreezes, $collisions, $activeWaiver);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function toJson(bool $pretty = true): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }
        return json_encode($this->data, $flags);
    }

    public function toMarkdown(): string
    {
        $d = $this->data;
        $lines = [];
        $lines[] = sprintf('# CAB Dossier: Change #%d — %s', $d['change']['id'], $d['change']['name']);
        $lines[] = '';
        $lines[] = sprintf('- **Window**: `%s` → `%s`', $d['change']['start_at'] ?: 'unscheduled', $d['change']['end_at'] ?: 'unscheduled');
        $lines[] = sprintf('- **Readiness Verdict**: `%s` (%d%% complete)', strtoupper($d['readiness']['verdict']), $d['readiness']['completeness_pct']);
        $lines[] = sprintf('- **Risk Score**: **%d / 100** (`%s` tier → `%s` approval)', $d['risk']['score'], strtoupper($d['risk']['tier']), $d['risk']['approval_level']);
        $lines[] = sprintf('- **Rollback Readiness**: **%d / 100** (`%s`)', (int) ($d['rollback_quality']['rollback_readiness'] ?? 0), strtoupper((string) ($d['rollback_quality']['grade'] ?? 'missing')));
        $lines[] = sprintf('- **Freeze Status**: `%s`', $d['freeze']['status']);
        $lines[] = sprintf('- **CI Collisions**: %d', count($d['collisions']));
        $lines[] = '';
        $lines[] = '## CAB Checklist';
        $lines[] = '';
        foreach ($d['checklist'] as $item) {
            $mark = $item['status'] === 'pass' ? 'x' : ' ';
            $lines[] = sprintf('- [%s] **%s** (`%s`): %s', $mark, $item['label'], $item['status'], $item['detail']);
        }
        $lines[] = '';
        $lines[] = '## Risk Breakdown';
        $lines[] = '';
        $lines[] = '| Factor | Points | Max |';
        $lines[] = '|--------|-------:|----:|';
        foreach ($d['risk']['breakdown'] as $factor => $info) {
            $lines[] = sprintf('| %s | %d | %d |', $factor, (int) ($info['points'] ?? 0), (int) ($info['max'] ?? 0));
        }

        if (!empty($d['rollback_quality']['missing_items'])) {
            $lines[] = '';
            $lines[] = '## Rollback Plan Improvements';
            $lines[] = '';
            foreach ($d['rollback_quality']['missing_items'] as $missing) {
                $lines[] = sprintf('- **%s**: %s', (string) $missing['label'], (string) $missing['hint']);
            }
        }

        if (!empty($d['risk']['ai_rationale'])) {
            $lines[] = '';
            $lines[] = '## AI Risk Rationale (glpi-hive)';
            $lines[] = '';
            $lines[] = (string) $d['risk']['ai_rationale'];
        }

        if ($d['waiver'] !== null) {
            $lines[] = '';
            $lines[] = '## Emergency Waiver';
            $lines[] = '';
            $lines[] = sprintf(
                '- Status: `%s` | Approved by user #%d | Expires: `%s`',
                $d['waiver']['status'],
                (int) $d['waiver']['approved_by'],
                (string) $d['waiver']['expires_at']
            );
            $lines[] = '- Justification: ' . (string) $d['waiver']['justification'];
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Render native GLPI 11/12 Tabler/Bootstrap HTML (strict CSP: zero inline scripts/styles).
     */
    public function renderTablerHtml(): string
    {
        $d = $this->data;
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $tierBadge = match ($d['risk']['tier']) {
            RiskScorer::TIER_CRITICAL => 'bg-red-lt text-red',
            RiskScorer::TIER_HIGH     => 'bg-orange-lt text-orange',
            RiskScorer::TIER_MEDIUM   => 'bg-yellow-lt text-yellow',
            default                   => 'bg-green-lt text-green',
        };

        $verdictBadge = match ($d['readiness']['verdict']) {
            self::VERDICT_BLOCKED         => 'bg-red text-white',
            self::VERDICT_NEEDS_ATTENTION => 'bg-yellow text-dark',
            default                       => 'bg-green text-white',
        };

        $rbScore = (int) ($d['rollback_quality']['rollback_readiness'] ?? 0);
        $rbGrade = (string) ($d['rollback_quality']['grade'] ?? RollbackLinter::GRADE_MISSING);
        $rbBadge = match ($rbGrade) {
            RollbackLinter::GRADE_STRONG   => 'bg-green-lt text-green',
            RollbackLinter::GRADE_ADEQUATE => 'bg-azure-lt text-azure',
            RollbackLinter::GRADE_WEAK     => 'bg-orange-lt text-orange',
            default                        => 'bg-red-lt text-red',
        };

        $checklistRows = '';
        foreach ($d['checklist'] as $item) {
            $icon = match ($item['status']) {
                'pass' => '<i class="ti ti-circle-check text-green" aria-hidden="true"></i>',
                'fail' => '<i class="ti ti-circle-x text-red" aria-hidden="true"></i>',
                default => '<i class="ti ti-alert-triangle text-yellow" aria-hidden="true"></i>',
            };
            $statusClass = match ($item['status']) {
                'pass' => 'bg-green-lt text-green',
                'fail' => 'bg-red-lt text-red',
                default => 'bg-yellow-lt text-yellow',
            };
            $checklistRows .= sprintf(
                '<tr><td class="w-1">%s</td><td class="fw-medium">%s</td><td><span class="badge %s">%s</span></td><td class="text-secondary">%s</td></tr>',
                $icon,
                $e((string) $item['label']),
                $statusClass,
                $e(strtoupper((string) $item['status'])),
                $e((string) $item['detail'])
            );
        }

        $breakdownRows = '';
        foreach ($d['risk']['breakdown'] as $factor => $info) {
            $breakdownRows .= sprintf(
                '<tr><td class="text-capitalize">%s</td><td class="text-end fw-semibold">%d / %d</td></tr>',
                $e(str_replace('_', ' ', (string) $factor)),
                (int) ($info['points'] ?? 0),
                (int) ($info['max'] ?? 0)
            );
        }

        $rollbackMissingBlock = '';
        $missingItems = is_array($d['rollback_quality']['missing_items'] ?? null)
            ? $d['rollback_quality']['missing_items']
            : [];
        if ($missingItems !== []) {
            $itemsHtml = '';
            foreach ($missingItems as $item) {
                $itemsHtml .= sprintf(
                    '<li><strong>%s</strong> — %s</li>',
                    $e((string) $item['label']),
                    $e((string) $item['hint'])
                );
            }
            $rollbackMissingBlock = sprintf(
                '<div class="alert alert-warning mt-3 mb-0 cg-rollback-checklist" role="status">'
                . '<div class="d-flex"><div class="me-2"><i class="ti ti-list-check"></i></div>'
                . '<div><h4 class="alert-title">Rollback Plan Linter (%d/100 — %s)</h4>'
                . '<ul class="mb-0 ps-3 small">%s</ul></div></div></div>',
                $rbScore,
                $e(strtoupper($rbGrade)),
                $itemsHtml
            );
        }

        $aiBlock = '';
        if (!empty($d['risk']['ai_rationale'])) {
            $aiBlock = sprintf(
                '<div class="alert alert-info mt-3 mb-0" role="status"><div class="d-flex"><div class="me-2"><i class="ti ti-sparkles"></i></div><div><h4 class="alert-title">AI Risk Rationale (glpi-hive)</h4><div class="text-secondary">%s</div></div></div></div>',
                $e((string) $d['risk']['ai_rationale'])
            );
        }

        return sprintf(
            '<div class="card cg-dossier" data-cg-change-id="%d">'
            . '<div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">'
            . '<h3 class="card-title mb-0"><i class="ti ti-shield-check me-2"></i>CAB Dossier — Change #%d: %s</h3>'
            . '<div class="d-flex gap-2 align-items-center flex-wrap">'
            . '<span class="badge %s">Risk %d/100 (%s)</span>'
            . '<span class="badge %s"><i class="ti ti-rotate-2 me-1"></i>Rollback %d/100 (%s)</span>'
            . '<span class="badge %s">%s (%d%%)</span>'
            . '</div>'
            . '</div>'
            . '<div class="card-body">'
            . '<div class="row g-3 mb-3">'
            . '<div class="col-md-4"><div class="card card-sm"><div class="card-body"><div class="text-secondary small">Required Approval</div><div class="h3 mb-0">%s</div></div></div></div>'
            . '<div class="col-md-4"><div class="card card-sm"><div class="card-body"><div class="text-secondary small">Freeze Status</div><div class="h3 mb-0 text-uppercase">%s</div></div></div></div>'
            . '<div class="col-md-4"><div class="card card-sm"><div class="card-body"><div class="text-secondary small">CI Collisions</div><div class="h3 mb-0">%d</div></div></div></div>'
            . '</div>'
            . '<h4 class="mb-2">CAB Readiness Checklist</h4>'
            . '<div class="table-responsive mb-3"><table class="table table-vcenter card-table table-striped">'
            . '<thead><tr><th></th><th>Control</th><th>Status</th><th>Details</th></tr></thead>'
            . '<tbody>%s</tbody></table></div>'
            . '<h4 class="mb-2">Deterministic Risk Breakdown</h4>'
            . '<div class="table-responsive"><table class="table table-vcenter table-sm">'
            . '<thead><tr><th>Factor</th><th class="text-end">Score</th></tr></thead>'
            . '<tbody>%s</tbody></table></div>'
            . '%s'
            . '%s'
            . '</div>'
            . '</div>',
            (int) $d['change']['id'],
            (int) $d['change']['id'],
            $e((string) $d['change']['name']),
            $tierBadge,
            (int) $d['risk']['score'],
            $e(strtoupper((string) $d['risk']['tier'])),
            $rbBadge,
            $rbScore,
            $e(strtoupper($rbGrade)),
            $verdictBadge,
            $e(strtoupper(str_replace('_', ' ', (string) $d['readiness']['verdict']))),
            (int) $d['readiness']['completeness_pct'],
            $e((string) $d['risk']['approval_level']),
            $e((string) $d['freeze']['status']),
            count($d['collisions']),
            $checklistRows,
            $breakdownRows,
            $rollbackMissingBlock,
            $aiBlock
        );
    }

    /**
     * @param array<string, mixed>       $change
     * @param array<string, mixed>       $risk
     * @param list<FreezeWindow>         $matchingFreezes
     * @param list<array<string, mixed>> $collisions
     * @return array<string, mixed>
     */
    private function build(
        array $change,
        array $risk,
        array $matchingFreezes,
        array $collisions,
        ?Waiver $activeWaiver,
    ): array {
        $hasBlockFreeze = false;
        foreach ($matchingFreezes as $fw) {
            if ($fw->enforcement === FreezeWindow::ENFORCEMENT_BLOCK) {
                $hasBlockFreeze = true;
                break;
            }
        }

        $freezeStatus = 'clear';
        if ($matchingFreezes !== []) {
            if ($activeWaiver !== null && $activeWaiver->status === Waiver::STATUS_APPROVED) {
                $freezeStatus = 'waived';
            } elseif ($hasBlockFreeze) {
                $freezeStatus = 'block';
            } else {
                $freezeStatus = 'warn';
            }
        }

        $impactPresent = trim((string) ($change['impact_content'] ?? '')) !== '';
        $rollbackText = (string) ($change['rollback_plan'] ?? '');
        $rollbackLint = RollbackLinter::lint($rollbackText);
        $rollbackPresent = $rollbackLint['present'];
        $testingPresent = trim((string) ($change['testing_evidence'] ?? '')) !== '';
        $dtOpen = (int) ($risk['breakdown']['dynatrace_problems']['open_count'] ?? 0);

        $rollbackDetail = $rollbackPresent
            ? sprintf(
                'Rollback plan provided (readiness %d/100 — %s).',
                $rollbackLint['rollback_readiness'],
                $rollbackLint['grade']
            )
            : 'No rollback plan documented.';

        $checklist = [
            [
                'key'    => 'impact_assessment',
                'label'  => 'Impact Assessment',
                'status' => $impactPresent ? 'pass' : 'warn',
                'detail' => $impactPresent ? 'Impact analysis documented.' : 'Missing impact analysis.',
            ],
            [
                'key'    => 'rollback_plan',
                'label'  => 'Rollback Plan',
                'status' => $rollbackPresent ? 'pass' : 'fail',
                'detail' => $rollbackDetail,
            ],
            [
                'key'    => 'testing_evidence',
                'label'  => 'Testing Evidence',
                'status' => $testingPresent ? 'pass' : 'warn',
                'detail' => $testingPresent ? 'Pre-deployment test evidence attached.' : 'Testing evidence not yet documented.',
            ],
            [
                'key'    => 'freeze_window',
                'label'  => 'Freeze Calendar Status',
                'status' => match ($freezeStatus) {
                    'clear'  => 'pass',
                    'block'  => 'fail',
                    default  => 'warn',
                },
                'detail' => match ($freezeStatus) {
                    'clear'  => 'Outside all active freeze windows.',
                    'waived' => 'Inside freeze window with approved emergency waiver.',
                    'warn'   => sprintf('Overlaps %d warning freeze window(s).', count($matchingFreezes)),
                    default  => sprintf('Blocked by %d active freeze window(s); emergency waiver required.', count($matchingFreezes)),
                },
            ],
            [
                'key'    => 'ci_collisions',
                'label'  => 'CI Collision Check',
                'status' => $collisions === [] ? 'pass' : 'warn',
                'detail' => $collisions === []
                    ? 'No overlapping Changes on shared CIs.'
                    : sprintf('%d overlapping Change(s) targeting shared CIs.', count($collisions)),
            ],
            [
                'key'    => 'dynatrace_health',
                'label'  => 'Dynatrace Target Health',
                'status' => $dtOpen === 0 ? 'pass' : 'warn',
                'detail' => $dtOpen === 0
                    ? 'No open Dynatrace problems on target entities.'
                    : sprintf('%d open Dynatrace problem(s) detected on target entities.', $dtOpen),
            ],
        ];

        $passed = 0;
        $hasFail = false;
        $hasWarn = false;
        foreach ($checklist as $item) {
            if ($item['status'] === 'pass') {
                $passed++;
            } elseif ($item['status'] === 'fail') {
                $hasFail = true;
            } else {
                $hasWarn = true;
            }
        }

        $completeness = (int) round(($passed / max(1, count($checklist))) * 100);
        $verdict = self::VERDICT_READY;
        if ($hasFail || $freezeStatus === 'block') {
            $verdict = self::VERDICT_BLOCKED;
        } elseif ($hasWarn || in_array($risk['tier'] ?? RiskScorer::TIER_LOW, [RiskScorer::TIER_HIGH, RiskScorer::TIER_CRITICAL], true)) {
            $verdict = self::VERDICT_NEEDS_ATTENTION;
        }

        return [
            'generated_at' => gmdate(DATE_ATOM),
            'change'       => [
                'id'          => (int) ($change['id'] ?? 0),
                'name'        => (string) ($change['name'] ?? 'Untitled Change'),
                'entities_id' => (int) ($change['entities_id'] ?? 0),
                'start_at'    => (string) ($change['start_at'] ?? ''),
                'end_at'      => (string) ($change['end_at'] ?? ''),
            ],
            'readiness' => [
                'verdict'          => $verdict,
                'completeness_pct' => $completeness,
                'passed_controls'  => $passed,
                'total_controls'   => count($checklist),
            ],
            'freeze' => [
                'status'  => $freezeStatus,
                'windows' => array_map(static fn (FreezeWindow $w): array => $w->toArray(), $matchingFreezes),
            ],
            'collisions'       => $collisions,
            'risk'             => $risk,
            'rollback_quality' => $rollbackLint,
            'waiver'           => $activeWaiver?->toArray(),
            'checklist'        => $checklist,
        ];
    }
}
