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
 * Plugin configuration repository with Hooks::SECURED_CONFIGS support.
 */
final class Config
{
    public const CONTEXT = 'plugin:changeguard';

    /**
     * Configuration keys encrypted at rest by GLPI via Hooks::SECURED_CONFIGS.
     *
     * @return list<string>
     */
    public static function securedKeys(): array
    {
        return [
            'dynatrace_api_token',
        ];
    }

    /**
     * Default plugin settings.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enabled'                      => true,
            'default_enforcement'          => 'warn',
            'collision_detection_enabled'  => true,
            'dynatrace_enabled'            => false,
            'dynatrace_base_url'           => '',
            'dynatrace_api_token'          => '',
            'dynatrace_timeout_seconds'    => 3,
            'dynatrace_lookback_hours'     => 24,
            'hive_enabled'                 => true,
            'approvalflow_enabled'         => true,
            'realtime_enabled'             => true,
            'siembridge_enabled'           => true,
            'risk_tier_medium_min'         => 25,
            'risk_tier_high_min'           => 50,
            'risk_tier_critical_min'       => 75,
        ];
    }

    /**
     * Load plugin configuration merged with defaults.
     *
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        $defaults = self::defaults();
        if (!class_exists(\Config::class)) {
            return $defaults;
        }

        try {
            $stored = \Config::getConfigurationValues(self::CONTEXT);
            if (!is_array($stored)) {
                return $defaults;
            }
            if (class_exists(\GLPIKey::class)) {
                $glpiKey = new \GLPIKey();
                if (method_exists($glpiKey, 'decrypt')) {
                    foreach (self::securedKeys() as $securedKey) {
                        if (!isset($stored[$securedKey]) || !is_string($stored[$securedKey]) || $stored[$securedKey] === '') {
                            continue;
                        }
                        try {
                            $decrypted = @$glpiKey->decrypt($stored[$securedKey]);
                            if (is_string($decrypted) && $decrypted !== '') {
                                $stored[$securedKey] = $decrypted;
                            }
                        } catch (\Throwable) {
                            // Preserve stored value if not encrypted with GLPIKey (e.g. legacy/test value).
                        }
                    }
                }
            }
            return self::normalize(array_merge($defaults, $stored));
        } catch (\Throwable) {
            return $defaults;
        }
    }

    /**
     * Persist sanitized configuration values into GLPI Config.
     *
     * @param array<string, mixed> $values
     */
    public static function save(array $values): void
    {
        if (!class_exists(\Config::class)) {
            return;
        }

        $normalized = self::normalize(array_merge(self::defaults(), $values));
        $toStore = [];
        foreach ($normalized as $key => $val) {
            $toStore[$key] = is_bool($val) ? ($val ? '1' : '0') : (string) $val;
        }

        \Config::setConfigurationValues(self::CONTEXT, $toStore);
    }

    /**
     * Normalize and validate configuration array.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function normalize(array $raw): array
    {
        $defaults = self::defaults();

        $enforcement = strtolower(trim((string) ($raw['default_enforcement'] ?? $defaults['default_enforcement'])));
        if (!in_array($enforcement, ['warn', 'block'], true)) {
            $enforcement = 'warn';
        }

        $baseUrl = rtrim(trim((string) ($raw['dynatrace_base_url'] ?? '')), '/');
        if ($baseUrl !== '' && !preg_match('#^https://[a-zA-Z0-9._:-]+(/.*)?$#', $baseUrl)) {
            // Require HTTPS for Dynatrace endpoints to avoid leaking API tokens.
            $baseUrl = '';
        }

        $timeout = (int) ($raw['dynatrace_timeout_seconds'] ?? $defaults['dynatrace_timeout_seconds']);
        $timeout = max(1, min(15, $timeout));

        $lookback = (int) ($raw['dynatrace_lookback_hours'] ?? $defaults['dynatrace_lookback_hours']);
        $lookback = max(1, min(168, $lookback));

        $medium = max(1, min(90, (int) ($raw['risk_tier_medium_min'] ?? $defaults['risk_tier_medium_min'])));
        $high = max($medium + 1, min(95, (int) ($raw['risk_tier_high_min'] ?? $defaults['risk_tier_high_min'])));
        $critical = max($high + 1, min(100, (int) ($raw['risk_tier_critical_min'] ?? $defaults['risk_tier_critical_min'])));

        return [
            'enabled'                      => self::toBool($raw['enabled'] ?? $defaults['enabled']),
            'default_enforcement'          => $enforcement,
            'collision_detection_enabled'  => self::toBool($raw['collision_detection_enabled'] ?? $defaults['collision_detection_enabled']),
            'dynatrace_enabled'            => self::toBool($raw['dynatrace_enabled'] ?? $defaults['dynatrace_enabled']),
            'dynatrace_base_url'           => $baseUrl,
            'dynatrace_api_token'          => trim((string) ($raw['dynatrace_api_token'] ?? '')),
            'dynatrace_timeout_seconds'    => $timeout,
            'dynatrace_lookback_hours'     => $lookback,
            'hive_enabled'                 => self::toBool($raw['hive_enabled'] ?? $defaults['hive_enabled']),
            'approvalflow_enabled'         => self::toBool($raw['approvalflow_enabled'] ?? $defaults['approvalflow_enabled']),
            'realtime_enabled'             => self::toBool($raw['realtime_enabled'] ?? $defaults['realtime_enabled']),
            'siembridge_enabled'           => self::toBool($raw['siembridge_enabled'] ?? $defaults['siembridge_enabled']),
            'risk_tier_medium_min'         => $medium,
            'risk_tier_high_min'           => $high,
            'risk_tier_critical_min'       => $critical,
        ];
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
