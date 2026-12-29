<?php
/**
 * Plugin Name: HONeill Media Duplicate Manager
 * Description: Clean up a bloated media library in minutes. Finds exact (SHA-256) and visually similar duplicate images, lets you choose which copies to keep, and repoints every reference before moving the rest to a quarantine you can undo from.
 * Version: 1.3.6
 * Author: Hayden O'Neill
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: honeill-media-duplicate-manager
 * Requires at least: 5.6
 * Requires PHP: 7.4
 *
 * Media Duplicate Manager is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or (at your option) any
 * later version. It is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR
 * A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 */


if (!defined('ABSPATH')) {
    exit;
}

const HONEILL_MDM_VERSION = '1.3.6';
const HONEILL_MDM_FILE = __FILE__;

require_once __DIR__ . '/includes/upgrade.php';
honeill_mdm_upgrade();

// One trait per area, then the class that uses them.
require_once __DIR__ . '/includes/screen.php';
require_once __DIR__ . '/includes/cards.php';
require_once __DIR__ . '/includes/scan.php';
require_once __DIR__ . '/includes/fingerprint.php';
require_once __DIR__ . '/includes/fingerprints.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/ajax.php';
require_once __DIR__ . '/includes/merge.php';
require_once __DIR__ . '/includes/usage.php';
require_once __DIR__ . '/includes/mentions.php';
require_once __DIR__ . '/includes/replace.php';
require_once __DIR__ . '/includes/replace-values.php';
require_once __DIR__ . '/includes/groups.php';
require_once __DIR__ . '/includes/thumbnails.php';
require_once __DIR__ . '/includes/overview.php';
require_once __DIR__ . '/includes/diagnostics.php';
require_once __DIR__ . '/includes/health.php';
require_once __DIR__ . '/includes/unused.php';
require_once __DIR__ . '/includes/disk.php';
require_once __DIR__ . '/includes/disk-screen.php';
require_once __DIR__ . '/includes/disk-clean.php';
require_once __DIR__ . '/includes/quarantine.php';
require_once __DIR__ . '/includes/log.php';
require_once __DIR__ . '/includes/log-screen.php';
require_once __DIR__ . '/includes/preview.php';
require_once __DIR__ . '/includes/jobs.php';
require_once __DIR__ . '/includes/merge-all.php';
require_once __DIR__ . '/includes/visual.php';
require_once __DIR__ . '/includes/library.php';
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/privacy.php';
require_once __DIR__ . '/includes/help.php';
require_once __DIR__ . '/includes/core.php';
if (defined('WP_CLI') && WP_CLI) {
    require_once __DIR__ . '/includes/cli.php';
}

require_once __DIR__ . '/includes/telemetry.php';
add_filter('plugin_action_links_' . plugin_basename(__FILE__), array('Honeill_MDM', 'action_links'));
Honeill_MDM_Telemetry::boot(__FILE__, Honeill_MDM::VERSION, array('media_page_honeill-media-duplicate-manager'), array(
    1 => static function () {
        return __('how many images were scanned, how many clean-ups ran, how many media items were removed and how much space was freed, plus the delete mode and the image library', 'honeill-media-duplicate-manager');
    },
    2 => static function () {
        return __('whether anything on the site still uses the names this plugin\'s actions and filters had before version 0.14.0 (yes or no, never which or how often)', 'honeill-media-duplicate-manager');
    },
));
add_filter('honeill_mdm_telemetry_metrics', array('Honeill_MDM', 'telemetry_metrics'));
require_once __DIR__ . '/includes/logger.php';
Honeill_MDM_Logger::boot();
require_once __DIR__ . '/includes/deprecated.php';

Honeill_MDM::boot();
