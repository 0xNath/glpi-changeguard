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
 * Fail-open adapter for glpi-siem-bridge.
 *
 * Emits structured audit events for emergency waiver approvals/rejections/revocations,
 * freeze-window overrides, and high/critical risk Change evaluations.
 */
final class SiemBridgeAdapter
{
    /** @var callable(string, string, array<string, mixed>): bool|null */
    private $emitter;

    /**
     * @param callable(string, string, array<string, mixed>): bool|null $emitter
     */
    public function __construct(
        private readonly bool $enabled = true,
        ?callable $emitter = null,
    ) {
        $this->emitter = $emitter;
    }

    /**
     * Emit a structured audit event to glpi-siem-bridge (fail-open).
     *
     * @param array<string, mixed> $context
     */
    public function emit(string $eventName, string $severity, array $context): bool
    {
        if (!$this->enabled || trim($eventName) === '') {
            return false;
        }

        $record = [
            'source'    => 'glpi-changeguard',
            'event'     => $eventName,
            'severity'  => strtolower($severity),
            'timestamp' => gmdate(DATE_ATOM),
            'context'   => $context,
        ];

        try {
            if ($this->emitter !== null) {
                return (bool) ($this->emitter)($eventName, $severity, $record);
            }

            if (!IntegrationStatus::isPluginActive('siembridge')) {
                return false;
            }

            $bridgeClass = 'GlpiPlugin\\Siembridge\\EventDispatcher';
            if (class_exists($bridgeClass) && method_exists($bridgeClass, 'dispatch')) {
                $bridgeClass::dispatch($eventName, $severity, $record);
                return true;
            }
        } catch (\Throwable $e) {
            error_log('[changeguard] glpi-siem-bridge emit failed (fail-open): ' . $e->getMessage());
        }

        return false;
    }
}
