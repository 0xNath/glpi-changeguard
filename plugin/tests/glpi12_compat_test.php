<?php

declare(strict_types=1);

/**
 * Verifies GLPI 12 compatibility:
 * - Glpi\Plugin\Hooks exists WITHOUT Hooks::CSRF_COMPLIANT (removed in GLPI 12)
 * - plugin_init_changeguard() succeeds cleanly without throwing Error/Undefined constant
 * - Hooks::SECURED_CONFIGS, relative asset paths, and hooks are registered properly
 */

namespace Glpi\Plugin {
    if (!class_exists(Hooks::class, false)) {
        final class Hooks
        {
            // Intentionally omit CSRF_COMPLIANT to mirror GLPI 12!
            public const SECURED_CONFIGS = 'secured_configs';
            public const CONFIG_PAGE     = 'config_page';
            public const ADD_CSS         = 'add_css';
            public const ADD_JAVASCRIPT  = 'add_javascript';
            public const PRE_ITEM_ADD    = 'pre_item_add';
            public const PRE_ITEM_UPDATE = 'pre_item_update';
            public const ITEM_ADD        = 'item_add';
            public const ITEM_UPDATE     = 'item_update';
        }
    }
}

namespace {
    if (!class_exists('Config', false)) {
        final class Config
        {
            /** @var array<string, array<string, mixed>> */
            public static array $store = [];

            /** @return array<string, mixed> */
            public static function getConfigurationValues(string $context): array
            {
                return self::$store[$context] ?? [];
            }

            /** @param array<string, mixed> $values */
            public static function setConfigurationValues(string $context, array $values): void
            {
                self::$store[$context] = array_merge(self::$store[$context] ?? [], $values);
            }
        }
    }

    if (!class_exists('GLPIKey', false)) {
        final class GLPIKey
        {
            public function decrypt(?string $value): ?string
            {
                if ($value === null || $value === '') {
                    return $value;
                }
                return str_starts_with($value, 'ENC:') ? substr($value, 4) : '';
            }
        }
    }

    require_once __DIR__ . '/bootstrap.php';

    $t = new TestRunner('glpi12_compat_test');

    $t->test('plugin_init_changeguard succeeds when Hooks::CSRF_COMPLIANT is undefined (GLPI 12)', function (): void {
        assertTrue(class_exists(\Glpi\Plugin\Hooks::class), 'Glpi\\Plugin\\Hooks stub must be loaded');
        assertFalse(
            defined(\Glpi\Plugin\Hooks::class . '::CSRF_COMPLIANT'),
            'Hooks::CSRF_COMPLIANT must be undefined to simulate GLPI 12'
        );

        global $PLUGIN_HOOKS;
        $PLUGIN_HOOKS = [];

        plugin_init_changeguard();

        assertSame(true, $PLUGIN_HOOKS['csrf_compliant']['changeguard'] ?? null);
        assertSame(['dynatrace_api_token'], $PLUGIN_HOOKS['secured_configs']['changeguard'] ?? null);
        assertSame('front/config.form.php', $PLUGIN_HOOKS['config_page']['changeguard'] ?? null);
        assertSame(['css/changeguard.css'], $PLUGIN_HOOKS['add_css']['changeguard'] ?? null);
        assertSame(['js/changeguard.js'], $PLUGIN_HOOKS['add_javascript']['changeguard'] ?? null);
        assertSame('plugin_changeguard_pre_item_add_change', $PLUGIN_HOOKS['pre_item_add']['changeguard']['Change'] ?? null);
        assertSame('plugin_changeguard_pre_item_update_change', $PLUGIN_HOOKS['pre_item_update']['changeguard']['Change'] ?? null);
        assertSame('plugin_changeguard_item_change_saved', $PLUGIN_HOOKS['item_add']['changeguard']['Change'] ?? null);
        assertSame('plugin_changeguard_item_change_saved', $PLUGIN_HOOKS['item_update']['changeguard']['Change'] ?? null);
    });

    $t->test('plugin version is bumped to 0.2.0 and supports GLPI 11 & 12', function (): void {
        $meta = plugin_version_changeguard();
        assertSame('0.2.0', $meta['version']);
        assertSame('11.0.0', $meta['requirements']['glpi']['min']);
        assertSame('12.99.99', $meta['requirements']['glpi']['max']);
    });

    $t->test('Config::get decrypts SECURED_CONFIGS via GLPIKey and falls back on plaintext', function (): void {
        \Config::setConfigurationValues(\GlpiPlugin\Changeguard\Config::CONTEXT, [
            'dynatrace_api_token' => 'ENC:dt0c01.live-secret-token',
            'dynatrace_base_url'  => 'https://tenant.live.dynatrace.com',
        ]);
        $cfg = \GlpiPlugin\Changeguard\Config::get();
        assertSame('dt0c01.live-secret-token', $cfg['dynatrace_api_token']);
        assertSame('https://tenant.live.dynatrace.com', $cfg['dynatrace_base_url']);

        \Config::setConfigurationValues(\GlpiPlugin\Changeguard\Config::CONTEXT, [
            'dynatrace_api_token' => 'plaintext-legacy-token',
        ]);
        $cfgPlain = \GlpiPlugin\Changeguard\Config::get();
        assertSame('plaintext-legacy-token', $cfgPlain['dynatrace_api_token']);
    });

    exit($t->summary());
}
