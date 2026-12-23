<?php
/**
 * Fingerprints: since 1.3.0 they live in the table this plugin shares with Honeill Media Duplicate Guard
 * (includes/fingerprints.php, Honeill_MDM_Fingerprints). This trait moves what earlier versions kept in
 * post meta into it, and keeps the 1.2.0 Public API.
 *
 * @package Honeill_Media_Duplicate_Manager
 */

defined('ABSPATH') || exit;

trait Honeill_MDM_Fingerprint
{
    /**
     * Images in the library (not in the bin or quarantine) whose file, or whose original, has this size and
     * SHA-256 hash. Public API (since 1.2.0).
     *
     * @return int[] Attachment IDs, lowest first.
     */
    public static function find_duplicates(int $bytes, string $sha256): array
    {
        return self::fingerprints_moved() ? Honeill_MDM_Fingerprints::find_exact($bytes, $sha256) : array();
    }

    /**
     * Fingerprint images already in the library for up to $seconds. Public API (since 1.2.0).
     *
     * @return array{done:int,left:int}
     */
    public static function fingerprint_step(float $seconds = 5.0): array
    {
        if (!self::fingerprints_moved()) {
            self::move_fingerprints($seconds);
            return array('done' => 0, 'left' => max(1, self::count_image_attachments()));
        }

        return Honeill_MDM_Fingerprints::catch_up($seconds);
    }

    /** Whether the table is there and what earlier versions kept in post meta has been moved into it. */
    private static function fingerprints_moved(): bool
    {
        $state = get_option(self::OPT_FINGERPRINTS_MOVED, array());

        return Honeill_MDM_Fingerprints::ready() && is_array($state) && !empty($state['done']);
    }

    /**
     * Coming back from an earlier version: what it wrote to post meta is newer than the table, so those rows
     * go, the move runs again, and an image left untouched is simply read again.
     */
    private static function fingerprints_back_from_earlier(): void
    {
        global $wpdb;

        $state = get_option(self::OPT_FINGERPRINTS_MOVED, array());
        if (is_array($state) && !empty($state['done']) && Honeill_MDM_Fingerprints::ready()) {
            $table = Honeill_MDM_Fingerprints::table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared table, named from the site prefix; values are prepared.
            $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE attachment_id IN (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s))", self::FSIZE_META, self::VISUAL_META, self::VISUAL_SKIP_META));
        }
        update_option(self::OPT_FINGERPRINTS_MOVED, array('cursor' => 0), false);
    }

    /** admin_init and the daily task: carry on moving, a few seconds at a time, until it's done. */
    public static function move_fingerprints_soon(): void
    {
        // Not on Heartbeat or other AJAX, which would each spend seconds on it.
        if (!self::fingerprints_moved() && (wp_doing_cron() || (!wp_doing_ajax() && current_user_can('upload_files')))) {
            self::move_fingerprints(3.0);
        }
    }

    /**
     * Move earlier versions' fingerprints from post meta into the table, a range of attachment IDs at a time:
     * copy (INSERT IGNORE, so a row an upload has just written stays), then delete that range's meta in the
     * same step. If the site goes back to an earlier version, that version finds nothing scanned and scans
     * again: slower, never wrong. Every step can be repeated, so two requests at once do no harm.
     *
     * @return bool Whether everything has been moved.
     */
    private static function move_fingerprints(float $seconds): bool
    {
        // Not before an admin page has run maybe_upgrade() (the 0.13 rename among it), or keys renamed after
        // the move would never be moved.
        if ((string) get_option(self::OPT_VERSION, '') !== self::VERSION) {
            return false;
        }
        global $wpdb;

        if (!Honeill_MDM_Fingerprints::install()) {
            return false;
        }
        $state = get_option(self::OPT_FINGERPRINTS_MOVED, array());
        $state = is_array($state) ? $state : array();
        if (!empty($state['done'])) {
            return true;
        }

        $keys = array(self::FSIZE_META, self::STAT_META, self::SHA_META, self::ORIGINAL_SIZE_META, self::ORIGINAL_SHA_META, self::VISUAL_META, self::VISUAL_INFO_META, self::VISUAL_SKIP_META);
        $in = implode(', ', array_fill(0, count($keys), '%s'));
        $table = Honeill_MDM_Fingerprints::table();
        $deadline = microtime(true) + max(0.5, $seconds);
        $cursor = (int) ($state['cursor'] ?? 0);
        $pick = static function (string $key): string {
            return "MAX(CASE WHEN meta_key = '" . esc_sql($key) . "' THEN meta_value END)";
        };
        // A size without the size and time it was read can't be trusted to describe the file: it is read
        // again ('' stat) and its hashes are dropped (worked out again when needed).
        $stat = "CASE WHEN {$pick(self::FSIZE_META)} IS NULL THEN '' ELSE COALESCE({$pick(self::STAT_META)}, '') END";
        $columns = "post_id,
                    COALESCE({$pick(self::FSIZE_META)}, 0),
                    CASE WHEN {$stat} = '' THEN '' ELSE COALESCE({$pick(self::SHA_META)}, '') END,
                    COALESCE({$pick(self::ORIGINAL_SIZE_META)}, 0),
                    CASE WHEN {$stat} = '' THEN '' ELSE COALESCE({$pick(self::ORIGINAL_SHA_META)}, '') END,
                    COALESCE({$pick(self::VISUAL_META)}, ''),
                    COALESCE({$pick(self::VISUAL_INFO_META)}, ''),
                    COALESCE({$pick(self::VISUAL_SKIP_META)}, ''),
                    {$stat}";

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a one-off move into the shared table; the table is named from the site prefix, the meta keys are the plugin's own constants and every value is prepared.
        $last = (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(post_id) FROM {$wpdb->postmeta} WHERE meta_key IN ({$in})", $keys));
        while ($cursor < $last && microtime(true) < $deadline) {
            $to = $cursor + 2000;
            $copied = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$table} (attachment_id, file_size, sha256, original_size, original_sha256, visual_hash, visual_info, visual_skipped, stat, updated)
                SELECT {$columns}, %s FROM {$wpdb->postmeta} WHERE meta_key IN ({$in}) AND post_id > %d AND post_id <= %d GROUP BY post_id",
                array_merge(array(gmdate('Y-m-d H:i:s')), $keys, array($cursor, $to))
            ));
            if ($copied === false) {
                // Nothing is deleted that wasn't copied: tried again on the next request.
                Honeill_MDM_Logger::error('fingerprints_move', __('Scan results couldn\'t be copied into the shared fingerprint table; they were left where they are and the move will be tried again.', 'honeill-media-duplicate-manager'), array('from' => $cursor, 'error' => (string) ($wpdb->last_error ?? '')));
                return false;
            }
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ({$in}) AND post_id > %d AND post_id <= %d", array_merge($keys, array($cursor, $to))));
            $cursor = $to;
            // Another request may have finished, or got further, meanwhile: never step it back. Not autoloaded,
            // so dropping the cache really reads it again.
            wp_cache_delete(self::OPT_FINGERPRINTS_MOVED, 'options');
            $now = get_option(self::OPT_FINGERPRINTS_MOVED, array());
            if (is_array($now) && !empty($now['done'])) {
                return true;
            }
            if (!is_array($now) || (int) ($now['cursor'] ?? 0) < $cursor) {
                update_option(self::OPT_FINGERPRINTS_MOVED, array('cursor' => $cursor), false);
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ($cursor < $last) {
            return false;
        }
        update_option(self::OPT_FINGERPRINTS_MOVED, array('cursor' => $cursor, 'done' => time()), false);
        delete_transient('honeill_mdm_overview');
        Honeill_MDM_Logger::info('fingerprints_moved', __('Scan results moved into the shared fingerprint table.', 'honeill-media-duplicate-manager'), array('up_to' => $cursor));

        return true;
    }
}
