<?php
/**
 * Deleting the plugin: what every HONeill plugin has to do. Only uninstall.php loads this file.
 *
 * Shared across the HONeill plugins: each copy differs only in the prefix and the slug. It writes out the names that
 * includes/logger.php and includes/telemetry.php store things under instead of loading those files: when a second
 * copy of the plugin (a ZIP from GitHub, say) is deleted while the first is active, their classes are there already,
 * and declaring one twice stops the deletion with a fatal error. tests/uninstall.php checks that none is missing.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Cleans up this site, or every site of a network: first what is the plugin's own, then the usage statistics and the log.
 * The log goes last: WP-CLI can uninstall a plugin while its code is loaded, and what that writes while its data goes has to go too.
 *
 * @param string[] $prefixes The plugin's prefix, and the one from before if it had one: a plugin can be deleted before its one-time upgrade has run on a site.
 * @param callable $own      Removes what only this plugin stores, on the site it is called on.
 */
function honeill_mdm_uninstall(array $prefixes, callable $own) {
    foreach (is_multisite() ? get_sites(array('fields' => 'ids', 'number' => 0)) : array(0) as $site) {
        if ($site) {
            switch_to_blog((int) $site);
        }
        call_user_func($own);
        honeill_mdm_uninstall_shared($prefixes);
        if ($site) {
            restore_current_blog();
        }
    }
}

/** @param string[] $prefixes */
function honeill_mdm_uninstall_shared(array $prefixes) {
    global $wpdb;

    foreach ($prefixes as $prefix) {
        // If this site opted in to usage statistics, ask for its data to be erased.
        $install_id = (string) get_option($prefix . '_install_id', '');
        $pending = get_option($prefix . '_telemetry_forget', array());
        $erase = array();
        if ($install_id !== '' && get_option($prefix . '_telemetry') === 'yes') {
            $erase[] = $install_id;
        }
        // An erase request that hadn't been confirmed yet is sent once more.
        if (is_array($pending) && !empty($pending['id']) && $pending['id'] !== $install_id) {
            $erase[] = (string) $pending['id'];
        }
        foreach ($erase as $id) {
            wp_safe_remote_post('https://plugin-telemetry.haydenoneill.co.uk/api/v1/forget', array(
                'timeout' => 5,
                'user-agent' => 'honeill-media-duplicate-manager', // WordPress's own names the site
                'headers' => array('Content-Type' => 'application/json'),
                'body' => wp_json_encode(array('install_id' => $id, 'plugin' => 'honeill-media-duplicate-manager')),
            ));
        }

        foreach (array('install_id', 'telemetry', 'telemetry_counts', 'telemetry_counts_list', 'telemetry_counts_asked', 'telemetry_forget', 'log_db', 'log_level') as $option) {
            delete_option($prefix . '_' . $option);
        }
        delete_transient($prefix . '_log_refused');
        wp_unschedule_hook($prefix . '_telemetry_send');
        wp_unschedule_hook($prefix . '_telemetry_forget');
        delete_metadata('user', 0, $prefix . '_telemetry_later', '', true);
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . $prefix . '_log'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, dropped on uninstall
    }

    // The shared "don't ask" choice belongs to every HONeill plugin: only the last one removes it.
    if (count((array) glob(WP_PLUGIN_DIR . '/honeill-*', GLOB_ONLYDIR)) <= 1) {
        delete_option('honeill_plugins_telemetry_declined');
        delete_metadata('user', 0, 'honeill_plugins_telemetry_later', '', true);
    }
}
