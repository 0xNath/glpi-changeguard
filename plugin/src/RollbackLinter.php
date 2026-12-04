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
 * Evaluates a Change's rollback/backout plan text for operational completeness.
 *
 * Criteria (total 100 points):
 *  - backout_steps      (25 pts): explicit numbered/bulleted steps or concrete backout actions
 *  - verification_check (25 pts): post-rollback verification / healthcheck / smoke validation
 *  - estimated_duration (20 pts): explicit RTO or time estimate (e.g., "15 min", "1 hour", "RTO 20m")
 *  - data_backup_note   (15 pts): backup, snapshot, checkpoint, database/schema/config recovery note
 *  - owner_contact      (15 pts): named owner, on-call team, email, phone, or escalation channel
 */
final class RollbackLinter
{
    public const GRADE_MISSING = 'missing';
    public const GRADE_WEAK = 'weak';
    public const GRADE_ADEQUATE = 'adequate';
    public const GRADE_STRONG = 'strong';

    /**
     * Lint a rollback/backout plan text and return readiness score (0-100) and actionable missing items.
     *
     * @return array{
     *   rollback_readiness: int,
     *   score: int,
     *   grade: string,
     *   present: bool,
     *   checks: array<string, array{passed: bool, points: int, max: int, label: string, hint: string}>,
     *   missing_items: list<array{key: string, label: string, hint: string}>
     * }
     */
    public static function lint(string $rollbackPlan): array
    {
        $text = trim($rollbackPlan);
        $present = $text !== '';

        $criteria = [
            'backout_steps' => [
                'max'    => 25,
                'label'  => 'Explicit backout steps',
                'hint'   => 'Document concrete ordered steps to revert, restore, downgrade, or disable the change.',
                'passed' => $present && self::hasBackoutSteps($text),
            ],
            'verification_check' => [
                'max'    => 25,
                'label'  => 'Post-rollback verification check',
                'hint'   => 'Specify how to validate service recovery (healthcheck, smoke test, metrics, or status check).',
                'passed' => $present && self::hasVerificationCheck($text),
            ],
            'estimated_duration' => [
                'max'    => 20,
                'label'  => 'Estimated rollback duration / RTO',
                'hint'   => 'Include an estimated rollback duration or RTO (e.g., "15 minutes", "RTO: 20m", "< 1 hour").',
                'passed' => $present && self::hasEstimatedDuration($text),
            ],
            'data_backup_note' => [
                'max'    => 15,
                'label'  => 'Data / backup recovery note',
                'hint'   => 'Note whether a snapshot, database backup, config backup, or checkpoint is required/available.',
                'passed' => $present && self::hasDataBackupNote($text),
            ],
            'owner_contact' => [
                'max'    => 15,
                'label'  => 'Rollback owner & contact',
                'hint'   => 'Identify the rollback owner, on-call team, email, phone, or escalation channel.',
                'passed' => $present && self::hasOwnerContact($text),
            ],
        ];

        $score = 0;
        $checks = [];
        $missing = [];

        foreach ($criteria as $key => $meta) {
            $pts = $meta['passed'] ? $meta['max'] : 0;
            $score += $pts;

            $checks[$key] = [
                'passed' => $meta['passed'],
                'points' => $pts,
                'max'    => $meta['max'],
                'label'  => $meta['label'],
                'hint'   => $meta['hint'],
            ];

            if (!$meta['passed']) {
                $missing[] = [
                    'key'   => $key,
                    'label' => $meta['label'],
                    'hint'  => $meta['hint'],
                ];
            }
        }

        $score = max(0, min(100, $score));
        $grade = self::gradeForScore($score, $present);

        return [
            'rollback_readiness' => $score,
            'score'              => $score,
            'grade'              => $grade,
            'present'            => $present,
            'checks'             => $checks,
            'missing_items'      => $missing,
        ];
    }

    public static function gradeForScore(int $score, bool $present = true): string
    {
        if (!$present || $score <= 0) {
            return self::GRADE_MISSING;
        }
        if ($score >= 80) {
            return self::GRADE_STRONG;
        }
        if ($score >= 50) {
            return self::GRADE_ADEQUATE;
        }
        return self::GRADE_WEAK;
    }

    private static function hasBackoutSteps(string $text): bool
    {
        // Numbered or bulleted list items (e.g. "1. ...", "- ...", "* ...")
        if (preg_match('/(?:^|\R)\s*(?:\d+[.)]|[-*•])\s+\S+/u', $text) === 1) {
            return true;
        }

        // Actionable backout verbs/commands
        return preg_match(
            '/\b(revert|restore|rollback|roll\s+back|backout|back\s+out|downgrade|redeploy|undo|switch\s+back|failback|disable|uninstall|kubectl\s+rollout\s+undo|helm\s+rollback|git\s+revert|systemctl\s+restart)\b/iu',
            $text
        ) === 1;
    }

    private static function hasVerificationCheck(string $text): bool
    {
        return preg_match(
            '/\b(verif(?:y|ication|ied)|validat(?:e|ion|ed)|smoke\s*test|health\s*check|sanity\s*check|confirm|check\s+(?:logs|metrics|status|service|endpoint|http)|curl|ping|monitor(?:ing)?|probe|assert|test\s+endpoint|synthetics?)\b/iu',
            $text
        ) === 1;
    }

    private static function hasEstimatedDuration(string $text): bool
    {
        return preg_match(
            '/(?:\b(?:rto|eta|duration|time\s+to\s+rollback|estimated(?:\s+time|\s+duration)?)\b.{0,20}\d|\b\d+(?:\.\d+)?\s*(?:s|sec|secs|seconds?|m|min|mins|minutes?|h|hr|hrs|hours?)\b)/iu',
            $text
        ) === 1;
    }

    private static function hasDataBackupNote(string $text): bool
    {
        return preg_match(
            '/\b(backup|back\s*up|snapshot|checkpoint|dump|pg_dump|mysqldump|restore\s+point|state\s+file|schema\s+migration|database\s+restore|db\s+restore|volume\s+snapshot|config(?:uration)?\s+backup|previous\s+(?:revision|version|image|artifact|secret)|stateless|no\s+schema\s+change)\b/iu',
            $text
        ) === 1;
    }

    private static function hasOwnerContact(string $text): bool
    {
        // Email address or Slack/Teams channel or @mention
        if (preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $text) === 1) {
            return true;
        }
        if (preg_match('/(?:^|\s)[@#][a-zA-Z0-9._-]{2,}/', $text) === 1) {
            return true;
        }
        // Phone / pager / escalation / owner keywords
        return preg_match(
            '/\b(owner|contact|on-?call|escalat(?:e|ion)|pagerduty|opsgenie|sre\s+team|dba\s+team|lead|responsible|slack|teams|phone|ext\.?\s*\d{3,})\b/iu',
            $text
        ) === 1;
    }
}
