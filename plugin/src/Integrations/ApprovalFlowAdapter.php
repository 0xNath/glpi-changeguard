<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

namespace GlpiPlugin\Changeguard\Integrations;

/**
 * Fail-open adapter for glpi-approvalflow.
 *
 * Maps ChangeGuard risk tiers to approval workflow levels and optionally
 * triggers glpi-approvalflow when installed and active.
 */
final class ApprovalFlowAdapter
{
    /** @var callable(int, string, array<string, mixed>): bool|null */
    private $dispatcher;

    /**
     * @param callable(int, string, array<string, mixed>): bool|null $dispatcher
     */
    public function __construct(
        private readonly bool $enabled = true,
        ?callable $dispatcher = null,
    ) {
        $this->dispatcher = $dispatcher;
    }

    /**
     * Deterministic mapping from risk tier to required approval level.
     */
    public static function approvalLevelForTier(string $tier): string
    {
        return match (strtolower($tier)) {
            'critical' => 'ecab_executive',
            'high'     => 'cab_review',
            'medium'   => 'team_lead',
            default    => 'standard',
        };
    }

    /**
     * Notify glpi-approvalflow of the required approval level for a Change (fail-open).
     *
     * @param array<string, mixed> $riskSummary
     */
    public function requestApprovalLevel(int $changesId, string $tier, array $riskSummary): bool
    {
        if (!$this->enabled || $changesId <= 0) {
            return false;
        }

        $level = self::approvalLevelForTier($tier);

        try {
            if ($this->dispatcher !== null) {
                return (bool) ($this->dispatcher)($changesId, $level, $riskSummary);
            }

            if (!IntegrationStatus::isPluginActive('approvalflow')) {
                return false;
            }

            $engineClass = 'GlpiPlugin\\Approvalflow\\WorkflowTrigger';
            if (class_exists($engineClass) && method_exists($engineClass, 'assignForChange')) {
                return (bool) $engineClass::assignForChange($changesId, $level, $riskSummary);
            }
        } catch (\Throwable $e) {
            error_log('[changeguard] glpi-approvalflow sync failed (fail-open): ' . $e->getMessage());
        }

        return false;
    }
}
