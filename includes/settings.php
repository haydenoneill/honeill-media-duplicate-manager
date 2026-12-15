<?php
/**
 * Saving the settings, and dismissing groups that aren't duplicates.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Settings
{
    public static function save_settings(): void
    {
        self::verify_action('honeill_mdm_save_settings');

        $distance = self::post_int('visual_distance', self::DEFAULT_VISUAL_DISTANCE);
        update_option(self::OPT_DISTANCE, max(1, min(20, $distance)));

        $batch = self::post_int('batch_size', self::DEFAULT_BATCH_SIZE);
        update_option(self::OPT_BATCH, max(10, min(300, $batch)));

        $delete_mode = self::post_key('delete_mode') === 'repoint' ? 'repoint' : 'delete';
        update_option(self::OPT_DELETE_MODE, $delete_mode);

        update_option(self::OPT_DEEP_USAGE, self::post_flag('deep_usage') ? 1 : 0);
        update_option(self::OPT_LARGE_VIDEO, max(1, min(100000, self::post_int('large_video', self::DEFAULT_LARGE_VIDEO))), false);
        update_option(self::OPT_QUARANTINE_DAYS, max(1, min(365, self::post_int('quarantine_days', self::DEFAULT_QUARANTINE_DAYS))), false);

        update_option(self::OPT_EXCLUDE, array(
            'folders' => self::clean_folders(self::post_lines('exclude_folders')),
            'types' => self::clean_types(self::post_text('exclude_types')),
            'ids' => array_slice(self::parse_id_list(str_replace(array(' ', "\n", "\r"), ',', self::post_lines('exclude_ids'))), 0, 500),
        ), false);
        self::$exclusions = null;
        self::forget_excluded();
        update_option(self::OPT_OTHER_HOSTS, self::clean_hosts(self::post_lines('other_hosts')), false);

        wp_safe_redirect(self::admin_url('settings', array('honeill_mdm_notice' => 'settings_saved')));
        exit;
    }

    /** @return string[] Folders inside uploads, without slashes at either end. Anything but plain names is dropped. */
    private static function clean_folders(string $text): array
    {
        $folders = array();
        foreach ((array) preg_split('/[\r\n,]+/', $text) as $line) {
            $folder = trim(str_replace('\\', '/', (string) $line), "/ \t");
            if ($folder !== '' && preg_match('#^[A-Za-z0-9._ /-]+$#', $folder) && !preg_match('#(^|/)\.\.?(/|$)#', $folder)) {
                $folders[$folder] = true;
            }
        }

        return array_slice(array_map('strval', array_keys($folders)), 0, 50);
    }

    /** @return string[] File extensions, lower case, without the dot. */
    private static function clean_types(string $text): array
    {
        preg_match_all('/[a-z0-9]{1,8}/', strtolower($text), $found);

        return array_slice(array_values(array_unique($found[0])), 0, 30);
    }

    /** @return string[] Host names (with a port if one was given), never this site's own. */
    private static function clean_hosts(string $text): array
    {
        $own = strtolower((string) wp_parse_url((string) home_url(), PHP_URL_HOST));
        $hosts = array();
        foreach ((array) preg_split('/[\s,]+/', strtolower($text)) as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            $parts = wp_parse_url(strpos($line, '//') === false ? '//' . $line : $line);
            $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';
            if ($host !== '' && $host !== $own && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host)) {
                $hosts[$host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '')] = true;
            }
        }

        return array_slice(array_map('strval', array_keys($hosts)), 0, 20);
    }

    public static function reset_ignored(): void
    {
        self::verify_action('honeill_mdm_reset_ignored');
        delete_option(self::OPT_IGNORED);
        delete_option(self::OPT_DISMISSED);
        wp_safe_redirect(self::admin_url('settings', array('honeill_mdm_notice' => 'ignored_reset')));
        exit;
    }

    public static function dismiss_group(): void
    {
        self::verify_action('honeill_mdm_dismiss_group');

        $tab = self::post_key('mode', 'exact') === 'similar' ? 'similar' : 'exact';
        self::dismiss_ids(self::parse_id_list(self::post_text('group_ids')));

        wp_safe_redirect(self::admin_url($tab, array('honeill_mdm_notice' => 'group_dismissed')));
        exit;
    }

    /**
     * Remember that these images are not duplicates of each other. The group stays hidden through
     * re-scans, and only comes back if a new image joins it.
     *
     * @param int[] $ids
     */
    private static function dismiss_ids(array $ids): bool
    {
        $ids = array_values(array_filter($ids, static function (int $id): bool {
            return get_post_type($id) === 'attachment';
        }));
        if (count($ids) < 2) {
            return false;
        }
        sort($ids, SORT_NUMERIC);

        $sets = self::get_dismissed_sets();
        $sets[] = $ids;
        update_option(self::OPT_DISMISSED, $sets, false);

        return true;
    }

    /** @return int[][] */
    private static function get_dismissed_sets(): array
    {
        $sets = get_option(self::OPT_DISMISSED, array());
        return is_array($sets) ? array_values(array_filter($sets, 'is_array')) : array();
    }

    /**
     * True when every image in the group was marked "not duplicates" together.
     *
     * @param int[] $ids
     * @param int[][] $sets
     */
    private static function is_dismissed(array $ids, array $sets): bool
    {
        foreach ($sets as $set) {
            if (!array_diff($ids, array_map('intval', $set))) {
                return true;
            }
        }
        return false;
    }

    /** @return int[] */
    private static function parse_id_list(string $list): array
    {
        return array_values(array_unique(array_filter(array_map('absint', explode(',', $list)))));
    }
}
