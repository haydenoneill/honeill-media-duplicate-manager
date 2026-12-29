<?php
/**
 * Settings getters, the one-time upgrades, small shared helpers, and the one place request data is read
 * after the capability and nonce checks.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Helpers
{
    private static function get_visual_distance(): int
    {
        return (int) get_option(self::OPT_DISTANCE, self::DEFAULT_VISUAL_DISTANCE);
    }

    private static function get_batch_size(): int
    {
        return max(10, min(300, (int) get_option(self::OPT_BATCH, self::DEFAULT_BATCH_SIZE)));
    }

    private static function is_deep_usage(): bool
    {
        return (bool) get_option(self::OPT_DEEP_USAGE, 0);
    }

    private static function get_delete_mode(): string
    {
        // Safe mode unless the site has chosen deletion (sites that used the plugin before 0.12 keep deleting).
        return get_option(self::OPT_DELETE_MODE, 'repoint') === 'delete' ? 'delete' : 'repoint';
    }

    /**
     * New installs start in safe mode. A site that already used the plugin and never chose a mode keeps
     * the old default (delete), so nothing changes for it.
     */
    public static function maybe_upgrade(): void
    {
        if ((string) get_option(self::OPT_VERSION, '') === self::VERSION || !self::take_turn(0)) {
            return; // done, or somebody is at it in another tab: if not, the next admin page sees to it
        }
        try {
            // Whoever had the turn just now can have finished it since this request read its options.
            foreach (array('alloptions', 'notoptions', self::OPT_VERSION, self::OPT_UNDO) as $cached) {
                wp_cache_delete($cached, 'options');
            }
            self::upgrade();
        } finally {
            self::end_turn();
        }
    }

    private static function upgrade(): void
    {
        $stored = (string) get_option(self::OPT_VERSION, '');
        if ($stored === self::VERSION) {
            return;
        }
        if ($stored === '' || version_compare($stored, '0.13.0', '<')) {
            self::migrate_legacy_names();
        }
        if (get_option(self::OPT_DELETE_MODE, null) === null) {
            update_option(self::OPT_DELETE_MODE, self::has_been_used() ? 'delete' : 'repoint');
        }
        // 0.16.0: the clean-up log's tables, and the merges an earlier version kept for undo.
        self::install_log();
        self::migrate_undo_records();
        if (!self::log_ready()) {
            return; // tried again on the next admin page, and the Clean-up Log tab says what is wrong
        }
        // 0.17.0: results an earlier version stored are taken to be this site's, so a later copy of the site is noticed.
        if (self::count_meta_rows(self::SHA_META) + self::count_meta_rows(self::VISUAL_META) > 0) {
            self::mark_scanned_here();
        }
        // 1.3.0: coming back from an earlier version, which wrote its results to post meta again, moves them again.
        if (version_compare($stored, '1.3.0', '<')) {
            self::fingerprints_back_from_earlier();
        }
        // 1.3.5: what earlier versions took off an image's records in other languages, and files that images still use.
        foreach ($stored !== '' && version_compare($stored, '1.3.5', '<') ? array('mend_translations', 'mend_sizes') : array() as $mend) {
            try {
                call_user_func(array(__CLASS__, $mend));
            } catch (\Throwable $e) { // a filter of another plugin's, for an image it can't cope with: that mustn't close the admin
                Honeill_MDM_Logger::error('mend_stopped', __('Another plugin stopped the repair of images that an earlier version took files from. Its message is below.', 'honeill-media-duplicate-manager'), array('error' => $e->getMessage()));
            }
        }
        update_option(self::OPT_VERSION, self::VERSION);
    }

    /**
     * Versions before 0.13 used generic honeill_ names that another HONeill plugin could also use. Move
     * every setting and scan result to the plugin's own names; nothing is lost and nothing is re-scanned.
     */
    private static function migrate_legacy_names(): void
    {
        global $wpdb;

        $autoloaded = array(self::OPT_DISTANCE, self::OPT_BATCH, self::OPT_DEEP_USAGE, self::OPT_DELETE_MODE);
        foreach (self::LEGACY_OPTIONS as $old => $new) {
            $value = get_option($old, null);
            if ($value === null) {
                continue;
            }
            if (get_option($new, null) === null) {
                add_option($new, $value, '', in_array($new, $autoloaded, true) ? 'yes' : 'no');
            }
            delete_option($old);
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off rename of this plugin's own meta keys (indexed column).
        $renamed = 0;
        foreach (self::LEGACY_META as $old => $new) {
            // An attachment that already has the new key keeps it; its old row goes.
            $wpdb->query($wpdb->prepare("DELETE o FROM {$wpdb->postmeta} o INNER JOIN {$wpdb->postmeta} n ON n.post_id = o.post_id AND n.meta_key = %s WHERE o.meta_key = %s", $new, $old));
            $renamed += (int) $wpdb->update($wpdb->postmeta, array('meta_key' => $new), array('meta_key' => $old));
        }
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_honeill\\_usage\\_%' OR option_name LIKE '\\_transient\\_timeout\\_honeill\\_usage\\_%' OR option_name LIKE '\\_transient\\_honeill\\_message\\_%' OR option_name LIKE '\\_transient\\_timeout\\_honeill\\_message\\_%'");
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
        delete_transient('honeill_overview');

        // A persistent object cache still holds each attachment's meta under the old keys.
        if ($renamed > 0 && wp_using_ext_object_cache()) {
            foreach (self::LEGACY_META as $new) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off, right after the rename above.
                foreach ($wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", $new)) as $post_id) {
                    wp_cache_delete((int) $post_id, 'post_meta');
                }
            }
        }
    }

    private static function has_been_used(): bool
    {
        global $wpdb;

        if (get_option(self::OPT_HISTORY, null) !== null || get_option(self::OPT_FREED, null) !== null) {
            return true;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed lookup, once per upgrade.
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) LIMIT 1", self::SHA_META, self::VISUAL_META, self::USAGE_META));
    }

    /**
     * A binned image leaves the unused lists until it is restored and scanned again. Its fingerprints stay
     * (the duplicate lists only take images that aren't in the bin), so undoing a clean-up needs no rescan.
     */
    public static function forget_trashed($post_id): void
    {
        if (get_post_type((int) $post_id) !== 'attachment') {
            return;
        }
        foreach (array(self::USAGE_META, self::BYTES_META, self::VARIANT_META) as $key) {
            delete_post_meta((int) $post_id, $key);
        }
        delete_transient('honeill_mdm_usage_' . (int) $post_id);
    }

    /** @return array<string,int> */
    private static function get_ignored_signatures(): array
    {
        $ignored = get_option(self::OPT_IGNORED, array());
        return is_array($ignored) ? $ignored : array();
    }

    /** A form's nonce without the id wp_nonce_field() gives it: a page holds many forms, and an id must be unique. */
    private static function nonce_field(string $action): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
    }

    public static function admin_url(string $tab, array $args = array()): string
    {
        if (!in_array($tab, self::TABS, true)) {
            $tab = 'exact';
        }

        return add_query_arg(
            array_merge(array('page' => 'honeill-media-duplicate-manager', 'tab' => $tab), $args),
            admin_url('upload.php')
        );
    }

    private static function verify_action(string $action): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-media-duplicate-manager'), '', array('response' => 403));
        }
        check_admin_referer($action);
    }

    /*
     * Centralised superglobal access. All admin-post handlers call verify_action()
     * (capability + check_admin_referer) before reading any POST value, and GET values
     * are only used for read-only UI routing/display. The phpcs:ignore annotations live
     * here so the justification is stated once instead of at every call site.
     */

    private static function get_key(string $key, string $default = ''): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only UI routing/display value; not state-changing.
        return isset($_GET[$key]) ? sanitize_key(wp_unslash($_GET[$key])) : $default;
    }

    private static function get_text(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only UI routing/display value; not state-changing.
        return isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
    }

    private static function get_int(string $key): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only UI display value; not state-changing.
        return isset($_GET[$key]) ? absint($_GET[$key]) : 0;
    }

    private static function get_flag(string $key): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only UI flag; not state-changing.
        return !empty($_GET[$key]);
    }

    private static function post_key(string $key, string $default = ''): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return isset($_POST[$key]) ? sanitize_key(wp_unslash($_POST[$key])) : $default;
    }

    private static function post_int(string $key, int $default = 0): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return isset($_POST[$key]) ? absint($_POST[$key]) : $default;
    }

    private static function post_text(string $key, string $default = ''): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : $default;
    }

    /** A text area's lines. */
    private static function post_lines(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return isset($_POST[$key]) ? sanitize_textarea_field(wp_unslash($_POST[$key])) : '';
    }

    private static function post_flag(string $key): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return !empty($_POST[$key]);
    }

    /** @return string[] */
    private static function post_text_array(string $key): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified via verify_ajax(); every element is sanitized on the next line.
        $raw = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : array();
        return array_map('sanitize_text_field', array_map('strval', (array) $raw));
    }

    /** @return int[] */
    private static function post_int_array(string $key): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified via verify_action(); every element is sanitized with absint() on the next line.
        $raw = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : array();
        return array_map('absint', (array) $raw);
    }
}
