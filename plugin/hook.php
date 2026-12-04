<?php

declare(strict_types=1);

/**
 * -------------------------------------------------------------------------
 * ChangeGuard plugin for GLPI 11 & 12
 * Copyright (C) 2026 0xNath
 * License: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

use GlpiPlugin\Changeguard\ChangeGuardEngine;
use GlpiPlugin\Changeguard\Config;

/**
 * Install database schema and default configuration.
 */
function plugin_changeguard_install(): bool
{
    global $DB;

    try {
        if (isset($DB) && is_object($DB)) {
            $charset = method_exists($DB, 'getDefaultCharset') ? $DB->getDefaultCharset() : 'utf8mb4';
            $collation = method_exists($DB, 'getDefaultCollation') ? $DB->getDefaultCollation() : 'utf8mb4_unicode_ci';

            if (!$DB->tableExists('glpi_plugin_changeguard_freezewindows')) {
                $DB->doQuery(
                    "CREATE TABLE `glpi_plugin_changeguard_freezewindows` (
                        `id` int unsigned NOT NULL AUTO_INCREMENT,
                        `entities_id` int unsigned NOT NULL DEFAULT '0',
                        `is_recursive` tinyint NOT NULL DEFAULT '1',
                        `name` varchar(255) NOT NULL,
                        `preset` varchar(32) NOT NULL DEFAULT 'custom',
                        `enforcement` varchar(16) NOT NULL DEFAULT 'warn',
                        `recurrence` varchar(32) NOT NULL DEFAULT 'once',
                        `start_at` timestamp NULL DEFAULT NULL,
                        `end_at` timestamp NULL DEFAULT NULL,
                        `recurrence_rule` text DEFAULT NULL,
                        `timezone` varchar(64) NOT NULL DEFAULT 'UTC',
                        `is_active` tinyint NOT NULL DEFAULT '1',
                        `comment` text DEFAULT NULL,
                        `date_creation` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                        `date_mod` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        KEY `entities_id` (`entities_id`),
                        KEY `is_active` (`is_active`),
                        KEY `enforcement` (`enforcement`)
                    ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;"
                );
            }

            if (!$DB->tableExists('glpi_plugin_changeguard_waivers')) {
                $DB->doQuery(
                    "CREATE TABLE `glpi_plugin_changeguard_waivers` (
                        `id` int unsigned NOT NULL AUTO_INCREMENT,
                        `changes_id` int unsigned NOT NULL,
                        `freezewindows_id` int unsigned NOT NULL DEFAULT '0',
                        `entities_id` int unsigned NOT NULL DEFAULT '0',
                        `status` varchar(16) NOT NULL DEFAULT 'pending',
                        `requested_by` int unsigned NOT NULL DEFAULT '0',
                        `approved_by` int unsigned NOT NULL DEFAULT '0',
                        `justification` text NOT NULL,
                        `decision_note` text DEFAULT NULL,
                        `expires_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        `decided_at` timestamp NULL DEFAULT NULL,
                        `date_creation` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                        `date_mod` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        KEY `changes_id` (`changes_id`),
                        KEY `freezewindows_id` (`freezewindows_id`),
                        KEY `status` (`status`),
                        KEY `expires_at` (`expires_at`)
                    ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;"
                );
            }

            if (!$DB->tableExists('glpi_plugin_changeguard_riskassessments')) {
                $DB->doQuery(
                    "CREATE TABLE `glpi_plugin_changeguard_riskassessments` (
                        `id` int unsigned NOT NULL AUTO_INCREMENT,
                        `changes_id` int unsigned NOT NULL,
                        `score` tinyint unsigned NOT NULL DEFAULT '0',
                        `tier` varchar(16) NOT NULL DEFAULT 'low',
                        `approval_level` varchar(32) NOT NULL DEFAULT 'standard',
                        `breakdown_json` longtext DEFAULT NULL,
                        `ai_rationale` text DEFAULT NULL,
                        `collisions_count` int unsigned NOT NULL DEFAULT '0',
                        `freeze_status` varchar(16) NOT NULL DEFAULT 'clear',
                        `evaluated_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (`id`),
                        UNIQUE KEY `changes_id` (`changes_id`),
                        KEY `tier` (`tier`)
                    ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC;"
                );
            }
        }

        Config::save(Config::defaults());
        return true;
    } catch (\Throwable $e) {
        error_log('[changeguard] install failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * Uninstall database schema and configuration.
 */
function plugin_changeguard_uninstall(): bool
{
    global $DB;

    try {
        if (isset($DB) && is_object($DB)) {
            foreach ([
                'glpi_plugin_changeguard_riskassessments',
                'glpi_plugin_changeguard_waivers',
                'glpi_plugin_changeguard_freezewindows',
            ] as $table) {
                if ($DB->tableExists($table)) {
                    $DB->doQuery("DROP TABLE `{$table}`");
                }
            }
        }

        if (class_exists(\Config::class)) {
            \Config::deleteConfigurationValues(Config::CONTEXT, array_keys(Config::defaults()));
        }

        return true;
    } catch (\Throwable $e) {
        error_log('[changeguard] uninstall failed: ' . $e->getMessage());
        return false;
    }
}

/**
 * GLPI pre_item_add hook for Change.
 *
 * @param object $item
 */
function plugin_changeguard_pre_item_add_change(object $item): void
{
    plugin_changeguard_guard_change($item, 'add');
}

/**
 * GLPI pre_item_update hook for Change.
 *
 * @param object $item
 */
function plugin_changeguard_pre_item_update_change(object $item): void
{
    plugin_changeguard_guard_change($item, 'update');
}

/**
 * Shared fail-open guard executed before adding or updating a GLPI Change.
 */
function plugin_changeguard_guard_change(object $item, string $operation): void
{
    try {
        $config = Config::get();
        if (!$config['enabled']) {
            return;
        }

        $input = is_array($item->input ?? null) ? $item->input : [];
        if ($input === []) {
            return;
        }

        $engine = ChangeGuardEngine::fromConfig($config);
        $decision = $engine->evaluateGlpiChangeInput($input, $item, $operation);

        if ($decision['action'] === 'block') {
            $item->input = false;
            if (class_exists(\Session::class) && method_exists(\Session::class, 'addMessageAfterRedirect')) {
                \Session::addMessageAfterRedirect(
                    htmlspecialchars($decision['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    false,
                    ERROR
                );
            }
        } elseif ($decision['action'] === 'warn') {
            if (class_exists(\Session::class) && method_exists(\Session::class, 'addMessageAfterRedirect')) {
                \Session::addMessageAfterRedirect(
                    htmlspecialchars($decision['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                    false,
                    WARNING
                );
            }
        }
    } catch (\Throwable $e) {
        // Fail-open: never block Change creation/update because of an internal ChangeGuard error.
        error_log('[changeguard] pre-hook failed (fail-open): ' . $e->getMessage());
    }
}

/**
 * Post-save hook for Change (computes & persists risk score and dispatches fail-open events).
 */
function plugin_changeguard_item_change_saved(object $item): void
{
    try {
        $config = Config::get();
        if (!$config['enabled']) {
            return;
        }

        $engine = ChangeGuardEngine::fromConfig($config);
        $engine->onChangeSaved($item);
    } catch (\Throwable $e) {
        error_log('[changeguard] post-hook failed (fail-open): ' . $e->getMessage());
    }
}
