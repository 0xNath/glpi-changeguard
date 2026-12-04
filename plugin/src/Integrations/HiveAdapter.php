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
 * Fail-open adapter for glpi-hive (optional AI-assisted risk rationale).
 *
 * Important invariant: AI rationale is purely advisory narrative text and
 * MUST NEVER alter ChangeGuard's deterministic 0-100 risk score or tier.
 */
final class HiveAdapter
{
    /** @var callable(array<string, mixed>): ?string|null */
    private $provider;

    /**
     * @param callable(array<string, mixed>): ?string|null $provider
     */
    public function __construct(
        private readonly bool $enabled = true,
        ?callable $provider = null,
    ) {
        $this->provider = $provider;
    }

    /**
     * Request a concise risk rationale for a CAB reviewer (fail-open: returns null on error).
     *
     * @param array<string, mixed> $riskContext
     */
    public function generateRiskRationale(array $riskContext): ?string
    {
        if (!$this->enabled) {
            return null;
        }

        try {
            if ($this->provider !== null) {
                $result = ($this->provider)($riskContext);
                return is_string($result) && trim($result) !== '' ? trim($result) : null;
            }

            if (!IntegrationStatus::isPluginActive('hive')) {
                return null;
            }

            $hiveClass = 'GlpiPlugin\\Hive\\Advisor';
            if (class_exists($hiveClass) && method_exists($hiveClass, 'summarizeChangeRisk')) {
                $result = $hiveClass::summarizeChangeRisk($riskContext);
                return is_string($result) && trim($result) !== '' ? trim($result) : null;
            }
        } catch (\Throwable $e) {
            error_log('[changeguard] glpi-hive rationale failed (fail-open): ' . $e->getMessage());
        }

        return null;
    }
}
