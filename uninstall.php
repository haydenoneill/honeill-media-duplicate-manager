<?php
/**
 * Runs when the plugin is deleted from the WordPress admin.
 * Removes all options, cached usage transients, per-attachment bookkeeping meta, the clean-up log and whatever
 * is still in quarantine — on every site of a multisite network.
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Remove a folder of the plugin's own and everything in it (never following a link out of it).
 */
function honeill_mdm_uninstall_remove_dir($honeill_dir)
{
    if (!is_dir($honeill_dir) || is_link($honeill_dir)) {
        return;
    }
    foreach ((array) scandir($honeill_dir) as $honeill_name) {
        if ($honeill_name === '.' || $honeill_name === '..' || !is_string($honeill_name)) {
            continue;
        }
        $honeill_path = $honeill_dir . '/' . $honeill_name;
        if (is_dir($honeill_path) && !is_link($honeill_path)) {
            honeill_mdm_uninstall_remove_dir($honeill_path);
        } else {
            wp_delete_file($honeill_path);
        }
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- the plugin's own, now empty, folder.
    @rmdir($honeill_dir);
}

require_once __DIR__ . '/includes/uninstall.php'; // the diagnostics, the usage statistics and each site of a network

// Names from before 0.14.0 (honeill_media_duplicate_manager_…) are removed too, in case the plugin is deleted before its one-time upgrade has run on a site.
honeill_mdm_uninstall(array('honeill_mdm', 'honeill_media_duplicate_manager'), static function () {
    global $wpdb;

    // What is still in quarantine is deleted for good with the plugin: first the records it put in the bin and that are
    // still there, then its folder. One that got its file details back (Polylang repeats a crop on it, and it can have the
    // file of the last one that was deleted) takes its files along, but none where an image is left whose name begins the
    // same: it can be a record in another language, cropped or not, or have one of the files as a size or its original.
    $honeill_parts = $wpdb->prefix . 'honeill_mdm_cleanup_parts';
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix, read once and dropped on uninstall.
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($honeill_parts))) === $honeill_parts) {
        foreach ((array) $wpdb->get_col("SELECT object_id FROM {$honeill_parts} WHERE kind = 'attachment' AND state IN ('held', 'stuck')") as $honeill_attachment) {
            $honeill_attachment = (int) $honeill_attachment;
            if (get_post_type($honeill_attachment) === 'attachment' && get_post_status($honeill_attachment) === 'trash') {
                // As far as the first dash, dot or space: a size, an original and a crop have at least that much of the name in common.
                $honeill_name = preg_match('/^(?:.*\/)?[^\/][^-_.@ \/]*/s', (string) get_post_meta($honeill_attachment, '_wp_attached_file', true), $honeill_match) ? $honeill_match[0] : '';
                if ($honeill_name !== '' && ($wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s AND post_id <> %d LIMIT 1", $wpdb->esc_like($honeill_name) . '%', $honeill_attachment)) || $wpdb->last_error !== '')) {
                    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')", $honeill_attachment));
                    wp_cache_delete($honeill_attachment, 'post_meta');
                }
                wp_delete_attachment($honeill_attachment, true);
            }
        }
    }
    $honeill_quarantine = (string) get_option('honeill_mdm_quarantine_dir', '');
    $honeill_uploads = wp_get_upload_dir();
    if (preg_match('/^honeill-mdm-quarantine-[a-z0-9]{24}$/', $honeill_quarantine) && !empty($honeill_uploads['basedir'])) {
        honeill_mdm_uninstall_remove_dir(untrailingslashit($honeill_uploads['basedir']) . '/' . $honeill_quarantine);
    }
    $wpdb->query('DROP TABLE IF EXISTS ' . $honeill_parts);
    $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'honeill_mdm_cleanups');
    // The fingerprint table is shared with HONeill Media Duplicate Guard: it stays while the Guard is installed.
    // It is only a cache, so a Guard that was missed here (renamed folder) just builds it again.
    if (!is_dir(WP_PLUGIN_DIR . '/honeill-media-duplicate-guard')) {
        $wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'honeill_media_fingerprints');
        delete_option('honeill_media_fingerprints_db');
        delete_transient('honeill_media_fingerprints_db_failed');
    }
    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    foreach (array('honeill_mdm_prune', 'honeill_media_duplicate_manager_prune', 'honeill_mdm_purge', 'honeill_mdm_job_step') as $honeill_hook) {
        wp_unschedule_hook($honeill_hook);
    }
    delete_metadata('user', 0, 'honeill_mdm_live_note_hidden', '', true);
    delete_metadata('user', 0, 'honeill_mdm_how_closed', '', true);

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
        'honeill_mdm_fingerprints_moved',
        'honeill_mdm_folders',
        'honeill_mdm_disk_extra',
        'honeill_mdm_large_video',
        'honeill_mdm_quarantine_days',
        'honeill_mdm_quarantine_dir',
        'honeill_mdm_cleanup_db',
        'honeill_mdm_disk_clean',
        'honeill_mdm_exclude',
        'honeill_mdm_other_hosts',
        'honeill_mdm_job',
        'honeill_mdm_job_lock',
        'honeill_mdm_fresh',
        'honeill_mdm_scanned_on',
        'honeill_mdm_timings',
        'honeill_visual_distance',
        'honeill_batch_size',
        'honeill_deep_usage',
        'honeill_delete_mode',
        'honeill_ignored_signatures',
        'honeill_dismissed_sets',
        'honeill_space_freed',
        'honeill_cleanup_history',
        'honeill_mdm_undo',
        'honeill_mdm_old_names_day',
        'honeill_media_duplicate_manager_old_names_day',
        'honeill_mdm_version',
        'honeill_mdm_upgraded',
    );

    foreach ($honeill_options as $honeill_option) {
        delete_option($honeill_option);
    }

    // Per-attachment meta written by the plugin.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on uninstall using fixed, hardcoded meta keys.
    $wpdb->query(
        "DELETE FROM {$wpdb->postmeta}
        WHERE meta_key IN ('_honeill_mdm_sha256', '_honeill_mdm_filesize', '_honeill_mdm_original_size', '_honeill_mdm_original_sha256', '_honeill_mdm_stat', '_honeill_mdm_visual_hash', '_honeill_mdm_visual_skipped', '_honeill_mdm_visual_info', '_honeill_mdm_variant_of', '_honeill_mdm_bytes', '_honeill_mdm_usage', '_honeill_sha256', '_honeill_filesize', '_honeill_visual_hash', '_honeill_visual_skipped', '_honeill_visual_info', '_honeill_scanned_at', '_honeill_variant_of', '_honeill_bytes', '_honeill_usage')"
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
});
