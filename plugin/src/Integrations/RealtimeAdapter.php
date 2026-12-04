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
 * Fail-open adapter for glpi-realtime.
 *
 * Publishes live ChangeGuard notifications (freeze blocks, CI collisions,
 * waiver approvals, risk score updates) to connected GLPI browser sessions.
 */
final class RealtimeAdapter
{
    /** @var callable(string, array<string, mixed>): bool|null */
    private $publisher;

    /**
     * @param callable(string, array<string, mixed>): bool|null $publisher
     */
    public function __construct(
        private readonly bool $enabled = true,
        ?callable $publisher = null,
    ) {
        $this->publisher = $publisher;
    }

    /**
     * Publish an event through glpi-realtime (fail-open).
     *
     * @param array<string, mixed> $payload
     */
    public function publish(string $eventType, array $payload): bool
    {
        if (!$this->enabled || trim($eventType) === '') {
            return false;
        }

        try {
            if ($this->publisher !== null) {
                return (bool) ($this->publisher)($eventType, $payload);
            }

            if (!IntegrationStatus::isPluginActive('realtime')) {
                return false;
            }

            $emitterClass = 'GlpiPlugin\\Realtime\\EventEmitter';
            if (class_exists($emitterClass) && method_exists($emitterClass, 'emit')) {
                $emitterClass::emit($eventType, $payload);
                return true;
            }
        } catch (\Throwable $e) {
            error_log('[changeguard] glpi-realtime publish failed (fail-open): ' . $e->getMessage());
        }

        return false;
    }
}
