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
function honeill_media_duplicate_manager_uninstall_site()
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
        'honeill_media_duplicate_manager_log_level',
        'honeill_media_duplicate_manager_log_db',
    );

    // If this site opted in to usage statistics, ask for its data to be erased.
    $honeill_install_id = (string) get_option('honeill_media_duplicate_manager_install_id', '');
    if ($honeill_install_id !== '' && get_option('honeill_media_duplicate_manager_telemetry') === 'yes') {
        wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
            'timeout' => 5,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array('install_id' => $honeill_install_id, 'plugin' => 'honeill-media-duplicate-manager')),
        ));
    }
    // An erase request that hadn't been confirmed yet is sent once more.
    $honeill_pending = get_option('honeill_media_duplicate_manager_telemetry_forget', array());
    if (is_array($honeill_pending) && !empty($honeill_pending['id']) && $honeill_pending['id'] !== $honeill_install_id) {
        wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
            'timeout' => 5,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(array('install_id' => (string) $honeill_pending['id'], 'plugin' => 'honeill-media-duplicate-manager')),
        ));
    }
    delete_option('honeill_media_duplicate_manager_telemetry_forget');
    wp_clear_scheduled_hook('honeill_media_duplicate_manager_telemetry_forget');

    foreach ($honeill_options as $honeill_option) {
        delete_option($honeill_option);
    }
    delete_option('honeill_media_duplicate_manager_telemetry');
    delete_option('honeill_media_duplicate_manager_install_id');
    wp_clear_scheduled_hook('honeill_media_duplicate_manager_telemetry_send');
    wp_clear_scheduled_hook('honeill_media_duplicate_manager_prune');
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- dropping this plugin's own diagnostics table on uninstall
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}honeill_media_duplicate_manager_log");
    delete_metadata('user', 0, 'honeill_media_duplicate_manager_telemetry_later', '', true);
    delete_option('honeill_media_duplicate_manager_telemetry_counts');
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
        honeill_media_duplicate_manager_uninstall_site();
        restore_current_blog();
    }
} else {
    honeill_media_duplicate_manager_uninstall_site();
}
