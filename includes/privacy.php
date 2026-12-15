<?php
/**
 * WordPress's privacy tools. The only personal data the plugin keeps is the user ID of the administrator
 * who ran each clean-up, in the clean-up history and the clean-up log. Export Personal Data lists those
 * clean-ups and Erase Personal Data takes the ID off them; the record of what was cleaned up is kept.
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
    public static function register_exporter(array $exporters): array
    {
        $exporters['honeill-media-duplicate-manager'] = array(
            'exporter_friendly_name' => __('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            'callback' => array(__CLASS__, 'export_personal_data'),
        );
        return $exporters;
    }

    /**
     * @param array<string,array<string,mixed>> $erasers
     * @return array<string,array<string,mixed>>
     */
    public static function register_eraser(array $erasers): array
    {
        $erasers['honeill-media-duplicate-manager'] = array(
            'eraser_friendly_name' => __('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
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

    /** Takes the person's user ID off the clean-ups they ran, in the history and in the log. */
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
        return array('items_removed' => $removed, 'items_retained' => false, 'messages' => array(), 'done' => true);
    }
}
