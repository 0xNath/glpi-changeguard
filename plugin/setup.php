<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Changeguard\Config;

define('PLUGIN_CHANGEGUARD_VERSION', '0.2.0');
define('PLUGIN_CHANGEGUARD_MIN_GLPI', '11.0.0');
define('PLUGIN_CHANGEGUARD_MAX_GLPI', '12.99.99');

/**
 * Register ChangeGuard autoloader when Composer autoload is not present.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'GlpiPlugin\\Changeguard\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

/**
 * Fail-open plugin initialization for GLPI 11 & 12.
 */
function plugin_init_changeguard(): void
{
    global $PLUGIN_HOOKS;

    try {
        $csrfKey = (class_exists(Hooks::class) && defined(Hooks::class . '::CSRF_COMPLIANT'))
            ? Hooks::CSRF_COMPLIANT
            : 'csrf_compliant';
        $PLUGIN_HOOKS[$csrfKey]['changeguard'] = true;

        $securedKey = class_exists(Hooks::class) ? Hooks::SECURED_CONFIGS : 'secured_configs';
        $PLUGIN_HOOKS[$securedKey]['changeguard'] = Config::securedKeys();

        $configKey = class_exists(Hooks::class) ? Hooks::CONFIG_PAGE : 'config_page';
        $PLUGIN_HOOKS[$configKey]['changeguard'] = 'front/config.form.php';

        $cssKey = class_exists(Hooks::class) ? Hooks::ADD_CSS : 'add_css';
        $PLUGIN_HOOKS[$cssKey]['changeguard'] = ['css/changeguard.css'];

        $jsKey = class_exists(Hooks::class) ? Hooks::ADD_JAVASCRIPT : 'add_javascript';
        $PLUGIN_HOOKS[$jsKey]['changeguard'] = ['js/changeguard.js'];

        $preAddKey = class_exists(Hooks::class) ? Hooks::PRE_ITEM_ADD : 'pre_item_add';
        $PLUGIN_HOOKS[$preAddKey]['changeguard'] = [
            'Change' => 'plugin_changeguard_pre_item_add_change',
        ];

        $preUpdateKey = class_exists(Hooks::class) ? Hooks::PRE_ITEM_UPDATE : 'pre_item_update';
        $PLUGIN_HOOKS[$preUpdateKey]['changeguard'] = [
            'Change' => 'plugin_changeguard_pre_item_update_change',
        ];

        $itemAddKey = class_exists(Hooks::class) ? Hooks::ITEM_ADD : 'item_add';
        $PLUGIN_HOOKS[$itemAddKey]['changeguard'] = [
            'Change' => 'plugin_changeguard_item_change_saved',
        ];

        $itemUpdateKey = class_exists(Hooks::class) ? Hooks::ITEM_UPDATE : 'item_update';
        $PLUGIN_HOOKS[$itemUpdateKey]['changeguard'] = [
            'Change' => 'plugin_changeguard_item_change_saved',
        ];
    } catch (\Throwable $e) {
        // Fail-open: never break GLPI boot or Change workflows on plugin init errors.
        error_log('[changeguard] init failed (fail-open): ' . $e->getMessage());
    }
}

/**
 * Plugin metadata.
 *
 * @return array<string, mixed>
 */
function plugin_version_changeguard(): array
{
    return [
        'name'         => 'ChangeGuard',
        'version'      => PLUGIN_CHANGEGUARD_VERSION,
        'author'       => '0xNath',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => 'https://github.com/0xNath/glpi-changeguard',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_CHANGEGUARD_MIN_GLPI,
                'max' => PLUGIN_CHANGEGUARD_MAX_GLPI,
            ],
            'php' => [
                'min' => '8.2.0',
            ],
        ],
    ];
}

/**
 * Verify runtime prerequisites.
 */
function plugin_changeguard_check_prerequisites(): bool
{
    if (version_compare(PHP_VERSION, '8.2.0', '<')) {
        return false;
    }

    if (defined('GLPI_VERSION')) {
        if (
            version_compare(GLPI_VERSION, PLUGIN_CHANGEGUARD_MIN_GLPI, '<')
            || version_compare(GLPI_VERSION, PLUGIN_CHANGEGUARD_MAX_GLPI, '>')
        ) {
            return false;
        }
    }

    return true;
}

/**
 * Check plugin configuration (fail-open).
 */
function plugin_changeguard_check_config(bool $verbose = false): bool
{
    return true;
}
