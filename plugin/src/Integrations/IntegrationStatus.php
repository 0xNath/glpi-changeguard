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
 * Safe fail-open detector for sibling GLPI plugins.
 */
final class IntegrationStatus
{
    /**
     * Check if a GLPI plugin is installed and active.
     */
    public static function isPluginActive(string $pluginKey): bool
    {
        try {
            if (class_exists(\Plugin::class) && method_exists(\Plugin::class, 'isPluginActive')) {
                return (bool) \Plugin::isPluginActive($pluginKey);
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Summary of all optional ecosystem integrations.
     *
     * @param array<string, mixed> $config
     * @return array<string, bool>
     */
    public static function summary(array $config): array
    {
        return [
            'dynatrace'    => !empty($config['dynatrace_enabled']) && !empty($config['dynatrace_base_url']) && !empty($config['dynatrace_api_token']),
            'hive'         => !empty($config['hive_enabled']) && self::isPluginActive('hive'),
            'approvalflow' => !empty($config['approvalflow_enabled']) && self::isPluginActive('approvalflow'),
            'realtime'     => !empty($config['realtime_enabled']) && self::isPluginActive('realtime'),
            'siembridge'   => !empty($config['siembridge_enabled']) && self::isPluginActive('siembridge'),
        ];
    }
}
