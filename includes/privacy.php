<?php
/**
 * WordPress's privacy tools. The only personal data the plugin keeps is the user ID of the administrator
 * who ran each clean-up, in the clean-up history, the clean-up log and the record of the last background run.
 * Export Personal Data lists those clean-ups and Erase Personal Data takes the ID off all three; the record of
 * what was cleaned up is kept. A year after a clean-up its ID goes by itself (forget_old()).
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Privacy
{
    /**
     * @param array<string,array<string,mixed>> $exporters
     * @return array<string,array<string,mixed>>
     */
    public static function register_exporter($exporters): array
    {
        $exporters = (array) $exporters; // another plugin's filter can have forgotten to return it
        $exporters['honeill-media-duplicate-manager'] = array(
            'exporter_friendly_name' => __('HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            'callback' => array(__CLASS__, 'export_personal_data'),
        );
        return $exporters;
    }

    /**
     * @param array<string,array<string,mixed>> $erasers
     * @return array<string,array<string,mixed>>
     */
    public static function register_eraser($erasers): array
    {
        $erasers = (array) $erasers; // another plugin's filter can have forgotten to return it
        $erasers['honeill-media-duplicate-manager'] = array(
            'eraser_friendly_name' => __('HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            'callback' => array(__CLASS__, 'erase_personal_data'),
        );
        return $erasers;
    }

    /** The clean-ups this person ran: when, what kind, and how many items. */
    public static function export_personal_data(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);
        $items = array();
        foreach ($user ? self::cleanup_history() : array() as $index => $run) {
            if ((int) ($run['user'] ?? 0) !== (int) $user->ID) {
                continue;
            }
            $items[] = array(
                'group_id' => 'honeill-mdm-cleanups',
                'group_label' => __('Media clean-ups', 'honeill-media-duplicate-manager'),
                'item_id' => 'honeill-mdm-cleanup-' . (int) ($run['time'] ?? 0) . '-' . $index,
                'data' => array(
                    array('name' => __('When', 'honeill-media-duplicate-manager'), 'value' => wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) ($run['time'] ?? 0))),
                    array('name' => __('What', 'honeill-media-duplicate-manager'), 'value' => (string) ($run['type'] ?? '')),
                    array('name' => __('Records', 'honeill-media-duplicate-manager'), 'value' => (string) (int) ($run['count'] ?? 0)),
                ),
            );
        }
        if ($user && self::log_ready()) {
            global $wpdb;
            $table = self::log_table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
            $entries = (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE user_id = %d ORDER BY id ASC LIMIT 500 OFFSET %d", (int) $user->ID, ($page - 1) * 500));
            foreach ($entries as $entry) {
                $items[] = array(
                    'group_id' => 'honeill-mdm-cleanup-log',
                    'group_label' => __('Media clean-up log', 'honeill-media-duplicate-manager'),
                    'item_id' => 'honeill-mdm-log-' . (int) $entry->id,
                    'data' => array(
                        array('name' => __('When', 'honeill-media-duplicate-manager'), 'value' => self::log_date((string) $entry->created)),
                        array('name' => __('What', 'honeill-media-duplicate-manager'), 'value' => self::log_entry_text($entry)),
                    ),
                );
            }
            return array('data' => $page > 1 ? array_slice($items, count($items) - count($entries)) : $items, 'done' => count($entries) < 500);
        }
        return array('data' => $items, 'done' => true);
    }

    /** Takes the person's user ID off the clean-ups they ran: in the history, in the log and in the last background run. */
    public static function erase_personal_data(string $email, int $page = 1): array
    {
        $user = get_user_by('email', $email);
        $removed = 0;
        foreach ($user ? array(self::OPT_HISTORY, self::OPT_UNDO) : array() as $option) {
            $rows = get_option($option, array());
            $changed = false;
            foreach (is_array($rows) ? $rows : array() as $index => $row) {
                if (is_array($row) && (int) ($row['user'] ?? 0) === (int) $user->ID) {
                    $rows[$index]['user'] = 0;
                    $changed = true;
                    $removed++;
                }
            }
            if ($changed) {
                update_option($option, $rows, false);
            }
        }
        if ($user && self::log_ready()) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
            $removed += (int) $wpdb->update(self::log_table(), array('user_id' => 0), array('user_id' => (int) $user->ID));
        }
        $removed += $user && self::forget_runner((int) $user->ID) ? 1 : 0;
        // A run that hasn't finished works in this person's name, and would stop without it.
        $job = $user ? self::fresh_job() : null;
        $busy = $job && self::job_active($job) && (int) ($job['user'] ?? 0) === (int) $user->ID;
        $messages = $busy ? array(__('HONeill Media Duplicate Manager: a background run that this person started hasn\'t finished, and is still in their name. Erase again once it has.', 'honeill-media-duplicate-manager')) : array();

        return array('items_removed' => $removed, 'items_retained' => $busy, 'messages' => $messages, 'done' => true);
    }

    /** Takes the person off the last background run, once it has finished. @param int $user Only if it was this one's. */
    private static function forget_runner(int $user = 0): bool
    {
        global $wpdb;

        $job = self::fresh_job();
        if (!$job || self::job_active($job) || empty($job['user']) || ($user && (int) $job['user'] !== $user)) {
            return false;
        }
        // Only while this is still the run on record: somebody can start another at any moment, and that one stays.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- update_option() can't ask for that; the cache is cleared on the next line.
        $done = $wpdb->update($wpdb->options, array('option_value' => maybe_serialize(array_merge($job, array('user' => 0)))), array('option_name' => self::OPT_JOB, 'option_value' => maybe_serialize($job)));
        wp_cache_delete(self::OPT_JOB, 'options');

        return (bool) $done;
    }

    /**
     * Part of the daily job. A year after a clean-up that can no longer be undone, who ran it and the pieces of text it
     * changed are forgotten: the log keeps what was kept, what was removed and where something was changed. The last
     * background run needs its person only until it has finished.
     */
    private static function forget_old(): void
    {
        global $wpdb;

        self::forget_runner();
        $year_ago = time() - YEAR_IN_SECONDS;
        wp_cache_delete(self::OPT_HISTORY, 'options'); // a clean-up can have added to it since this request began
        $history = self::cleanup_history();
        foreach ($history as $index => $run) {
            $history[$index]['user'] = (int) ($run['time'] ?? 0) < $year_ago ? 0 : (int) ($run['user'] ?? 0);
        }
        if ($history) {
            update_option(self::OPT_HISTORY, $history, false);
        }
        if (!self::log_ready()) {
            return;
        }
        $table = self::log_table();
        $parts = self::parts_table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; values are prepared.
        $old = $wpdb->prepare("state IN ('final', 'undone') AND created < %s", self::log_time($year_ago));
        $wpdb->query("UPDATE {$table} SET user_id = 0 WHERE user_id <> 0 AND {$old}");
        $wpdb->query("UPDATE {$parts} SET summary = '' WHERE kind = 'change' AND summary <> '' AND cleanup_id IN (SELECT id FROM {$table} WHERE {$old})");
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }
}
