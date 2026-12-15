<?php
/**
 * Runs when the plugin is deleted from the WordPress admin.
 * Removes all options, cached usage transients, and per-attachment bookkeeping meta — on every site of a multisite network.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Clean up one site.
 */
function honeill_mdm_uninstall_site()
{
    global $wpdb;

    // Options (0.13 names first, then the generic names used before 0.13).
    $honeill_options = array(
        'honeill_mdm_visual_distance',
        'honeill_mdm_batch_size',
        'honeill_mdm_deep_usage',
        'honeill_mdm_delete_mode',
        'honeill_mdm_ignored_signatures',
        'honeill_mdm_dismissed_sets',
        'honeill_mdm_space_freed',
        'honeill_mdm_cleanup_history',
        'honeill_mdm_usage_pass',
        'honeill_mdm_folders',
        'honeill_mdm_disk_extra',
        'honeill_mdm_large_video',
        'honeill_visual_distance',
        'honeill_batch_size',
        'honeill_deep_usage',
        'honeill_delete_mode',
        'honeill_ignored_signatures',
        'honeill_dismissed_sets',
        'honeill_space_freed',
        'honeill_cleanup_history',
        'honeill_mdm_undo',
        'honeill_mdm_version',
        'honeill_mdm_upgraded',
    );

    foreach ($honeill_options as $honeill_option) {
        delete_option($honeill_option);
    }

    // The diagnostics and usage statistics, under the names used since 0.14.0 and the longer ones before it.
    foreach (array('honeill_mdm', 'honeill_media_duplicate_manager') as $honeill_prefix) {
        // If this site opted in to usage statistics, ask for its data to be erased.
        $honeill_install_id = (string) get_option($honeill_prefix . '_install_id', '');
        $honeill_pending = get_option($honeill_prefix . '_telemetry_forget', array());
        $honeill_erase = array();
        if ($honeill_install_id !== '' && get_option($honeill_prefix . '_telemetry') === 'yes') {
            $honeill_erase[] = $honeill_install_id;
        }
        // An erase request that hadn't been confirmed yet is sent once more.
        if (is_array($honeill_pending) && !empty($honeill_pending['id']) && $honeill_pending['id'] !== $honeill_install_id) {
            $honeill_erase[] = (string) $honeill_pending['id'];
        }
        foreach ($honeill_erase as $honeill_id) {
            wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
                'timeout' => 5,
                'headers' => array('Content-Type' => 'application/json'),
                'body' => wp_json_encode(array('install_id' => $honeill_id, 'plugin' => 'honeill-media-duplicate-manager')),
            ));
        }

        foreach (array('log_db', 'log_level', 'telemetry', 'telemetry_counts', 'telemetry_counts_list', 'telemetry_counts_asked', 'telemetry_forget', 'install_id') as $honeill_option) {
            delete_option($honeill_prefix . '_' . $honeill_option);
        }
        foreach (array('prune', 'telemetry_send', 'telemetry_forget') as $honeill_hook) {
            wp_unschedule_hook($honeill_prefix . '_' . $honeill_hook);
        }
        delete_metadata('user', 0, $honeill_prefix . '_telemetry_later', '', true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- dropping this plugin's own diagnostics table on uninstall.
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $honeill_prefix . '_log');
    }

    // The shared "don't ask" choice belongs to every Honeill plugin: only the last one removes it.
    if (count((array) glob(WP_PLUGIN_DIR . '/honeill-*', GLOB_ONLYDIR)) <= 1) {
        delete_option('honeill_plugins_telemetry_declined');
        delete_metadata('user', 0, 'honeill_plugins_telemetry_later', '', true);
    }

    // Per-attachment meta written by the plugin.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on uninstall using fixed, hardcoded meta keys.
    $wpdb->query(
        "DELETE FROM {$wpdb->postmeta}
        WHERE meta_key IN ('_honeill_mdm_sha256', '_honeill_mdm_filesize', '_honeill_mdm_visual_hash', '_honeill_mdm_visual_skipped', '_honeill_mdm_visual_info', '_honeill_mdm_variant_of', '_honeill_mdm_bytes', '_honeill_mdm_usage', '_honeill_sha256', '_honeill_filesize', '_honeill_visual_hash', '_honeill_visual_skipped', '_honeill_visual_info', '_honeill_scanned_at', '_honeill_variant_of', '_honeill_bytes', '_honeill_usage')"
    );

    delete_transient('honeill_mdm_overview');
    delete_transient('honeill_overview');

    // Cached usage transients.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on uninstall; deletes this plugin's transient option rows by fixed prefix.
    $wpdb->query(
        "DELETE FROM {$wpdb->options}
        WHERE option_name LIKE '\_transient\_honeill\_mdm\_%'
            OR option_name LIKE '\_transient\_timeout\_honeill\_mdm\_%'
            OR option_name LIKE '\_transient\_honeill\_usage\_%'
            OR option_name LIKE '\_transient\_timeout\_honeill\_usage\_%'
            OR option_name LIKE '\_transient\_honeill\_message\_%'
            OR option_name LIKE '\_transient\_timeout\_honeill\_message\_%'"
    );
}

if (is_multisite()) {
    foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $honeill_site_id) {
        switch_to_blog((int) $honeill_site_id);
        honeill_mdm_uninstall_site();
        restore_current_blog();
    }
} else {
    honeill_mdm_uninstall_site();
}
