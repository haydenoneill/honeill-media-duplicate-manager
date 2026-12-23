<?php
/**
 * Counting and listing the media library's images.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Library
{
    /**
     * Image attachments that do not yet have $done_meta (and not $skip_meta).
     * Using NOT EXISTS makes scan progress monotonic — no offset drift or stalls.
     *
     * @return int[]
     */
    private static function get_unscanned_image_ids(string $done_meta, int $limit, string $skip_meta = ''): array
    {
        global $wpdb;

        $sql = "SELECT p.ID FROM {$wpdb->posts} p
            WHERE p.post_type = 'attachment'
                AND p.post_status = 'inherit'
                AND p.post_mime_type LIKE %s
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} md WHERE md.post_id = p.ID AND md.meta_key = %s
                )";
        $params = array('image/%', $done_meta);

        if ($skip_meta !== '') {
            $sql .= " AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} ms WHERE ms.post_id = p.ID AND ms.meta_key = %s
                )";
            $params[] = $skip_meta;
        }

        $sql .= str_replace('%', '%%', self::exclusion_sql());
        $sql .= ' ORDER BY p.ID ASC LIMIT %d';
        $params[] = $limit;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is assembled from fixed string fragments only (no input) and executed through $wpdb->prepare() with $params.
        return array_map('absint', $wpdb->get_col($wpdb->prepare($sql, $params)));
    }

    private static function count_image_attachments(): int
    {
        global $wpdb;

        $sql = "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type LIKE 'image/%'" . self::exclusion_sql();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- COUNT for scan progress; the exclusions are cut down when saved and escaped in exclusion_sql().
        return (int) $wpdb->get_var($sql);
    }

    private static function count_meta_rows(string $meta_key): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- COUNT for scan progress; must reflect live data each call.
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s",
                $meta_key
            )
        );
    }

    /**
     * What the scans leave alone (Settings): folders inside uploads, file types and single attachments.
     *
     * @return array{folders:string[],types:string[],ids:int[]}
     */
    private static function get_exclusions(): array
    {
        if (self::$exclusions === null) {
            $stored = get_option(self::OPT_EXCLUDE, array());
            $stored = is_array($stored) ? $stored : array();
            self::$exclusions = array(
                'folders' => array_values(array_filter(array_map('strval', (array) ($stored['folders'] ?? array())), 'strlen')),
                'types' => array_values(array_filter(array_map('strval', (array) ($stored['types'] ?? array())), 'strlen')),
                'ids' => array_values(array_filter(array_map('absint', (array) ($stored['ids'] ?? array())))),
            );
        }

        return self::$exclusions;
    }

    private static function is_excluded(int $id): bool
    {
        $exclusions = self::get_exclusions();
        if (in_array($id, $exclusions['ids'], true)) {
            return true;
        }
        if (!$exclusions['folders'] && !$exclusions['types']) {
            return false;
        }
        $file = (string) get_post_meta($id, '_wp_attached_file', true);
        foreach ($exclusions['folders'] as $folder) {
            if (strpos($file, $folder . '/') === 0) {
                return true;
            }
        }

        return in_array(strtolower((string) pathinfo($file, PATHINFO_EXTENSION)), $exclusions['types'], true);
    }

    /**
     * " AND …" for a query over attachments (whose ID is $id_column) that leaves the excluded ones out. Not for
     * a query that goes through prepare() as it is: double its percent signs first.
     */
    private static function exclusion_sql(string $id_column = 'p.ID'): string
    {
        global $wpdb;

        $exclusions = self::get_exclusions();
        $sql = '';
        if ($exclusions['ids']) {
            $sql .= " AND {$id_column} NOT IN (" . implode(',', array_map('absint', $exclusions['ids'])) . ')';
        }
        $likes = array();
        foreach ($exclusions['folders'] as $folder) {
            $likes[] = "xf.meta_value LIKE '" . esc_sql($wpdb->esc_like($folder . '/')) . "%'";
        }
        foreach ($exclusions['types'] as $type) {
            $likes[] = "xf.meta_value LIKE '%" . esc_sql($wpdb->esc_like('.' . $type)) . "'";
        }
        if ($likes) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} xf WHERE xf.post_id = {$id_column} AND xf.meta_key = '_wp_attached_file' AND (" . implode(' OR ', $likes) . '))';
        }

        return $sql;
    }

    /** Forget what the scans stored about one image, so they read its file again. */
    private static function forget_scan_results(int $id): void
    {
        foreach (array(self::SHA_META, self::FSIZE_META, self::STAT_META, self::ORIGINAL_SIZE_META, self::ORIGINAL_SHA_META, self::VISUAL_META, self::VISUAL_INFO_META, self::VISUAL_SKIP_META, self::VARIANT_META, self::BYTES_META) as $key) {
            delete_post_meta($id, $key);
        }
    }

    /** After the exclusions change: forget the results of everything now excluded, so it leaves the groups. */
    private static function forget_excluded(): void
    {
        global $wpdb;

        $included = self::exclusion_sql();
        if ($included === '') {
            return;
        }
        $last = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the exclusions are cut down when saved and escaped in exclusion_sql().
            $ids = array_map('absint', (array) $wpdb->get_col("SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.ID > " . (int) $last . " AND NOT (1 = 1{$included}) ORDER BY p.ID ASC LIMIT 500"));
            foreach ($ids as $id) {
                $last = $id;
                self::forget_scan_results($id);
            }
        } while ($ids);
        delete_transient('honeill_mdm_overview');
    }

    /** A file's size and modified time as one value. "0:0" when it can't be read. */
    private static function file_stat(string $file): string
    {
        if ($file === '' || !is_readable($file)) {
            return '0:0';
        }
        clearstatcache(true, $file);

        return (int) filesize($file) . ':' . (int) filemtime($file);
    }

    private static function start_freshness_pass(): void
    {
        update_option(self::OPT_FRESH, array('cursor' => 0, 'active' => 1, 'reset' => 0, 'finished' => 0), false);
    }

    private static function freshness_active(): bool
    {
        $state = get_option(self::OPT_FRESH, array());

        return is_array($state) && !empty($state['active']);
    }

    /**
     * Notice files that have changed since a scan read them: go through the scanned images, compare each
     * file's size and modified time with what the scan saw, and forget the results of any that differ so
     * the scans read it again. One pass at a time, in slices. A pass starts when asked for, or with the
     * first scan step more than FRESH_EVERY seconds after the last one finished.
     *
     * @return bool True when no pass is under way (any more).
     */
    private static function freshness_step(float $deadline): bool
    {
        global $wpdb;

        $state = get_option(self::OPT_FRESH, array());
        $state = is_array($state) ? $state : array();
        if (empty($state['active'])) {
            if ((int) ($state['finished'] ?? 0) > time() - self::FRESH_EVERY) {
                return true;
            }
            $state = array('cursor' => 0, 'active' => 1, 'reset' => 0, 'finished' => 0);
        }

        $cursor = (int) ($state['cursor'] ?? 0);
        $finished = false;
        while (!$finished && microtime(true) < $deadline) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live scan state.
            $ids = array_map('absint', (array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s) AND post_id > %d ORDER BY post_id ASC LIMIT 500", self::FSIZE_META, self::VISUAL_META, $cursor)));
            if (!$ids) {
                $finished = true;
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $cursor = $id;
                $now = self::file_stat((string) get_attached_file($id));
                $then = (string) get_post_meta($id, self::STAT_META, true);
                if ($then === '') {
                    // Scanned before sizes and times were kept: taken as it is, unless the size the scan saw says otherwise.
                    $size = get_post_meta($id, self::FSIZE_META, true);
                    if ($size === '' || (int) $size === (int) $now) {
                        update_post_meta($id, self::STAT_META, $now);
                        $then = $now;
                    }
                }
                if ($then !== $now) {
                    self::forget_scan_results($id);
                    $state['reset'] = (int) ($state['reset'] ?? 0) + 1;
                }
                if (microtime(true) >= $deadline) {
                    break;
                }
            }
        }

        if ($finished) {
            if (!empty($state['reset'])) {
                delete_transient('honeill_mdm_overview');
                Honeill_MDM_Logger::info('files_changed', __('Some files had changed since they were scanned, so their results were cleared and they will be scanned again.', 'honeill-media-duplicate-manager'), array('files' => (int) $state['reset']));
            }
            $state = array('cursor' => 0, 'active' => 0, 'reset' => (int) ($state['reset'] ?? 0), 'finished' => time());
        } else {
            $state['cursor'] = $cursor;
        }
        update_option(self::OPT_FRESH, $state, false);

        return $finished;
    }

    /** @return array{url:string,dir:string} This site, as scan results are marked with it. */
    private static function site_mark(): array
    {
        $uploads = wp_get_upload_dir();

        return array(
            'url' => (string) preg_replace('#^https?://#i', '', untrailingslashit((string) home_url())),
            'dir' => untrailingslashit(wp_normalize_path((string) ($uploads['basedir'] ?? ''))),
        );
    }

    /** Note which site the scan results are being made on, the first time a scan runs. */
    private static function mark_scanned_here(): void
    {
        if (!is_array(get_option(self::OPT_SCANNED_ON))) {
            update_option(self::OPT_SCANNED_ON, self::site_mark(), false);
        }
    }

    /**
     * Scan results are kept with the site's content, so a copy of the site brings them along, describing
     * the other site's files.
     *
     * @return array{url:string,dir:string}|null Where the stored results were made, when that isn't here.
     */
    private static function results_from_elsewhere(): ?array
    {
        $mark = get_option(self::OPT_SCANNED_ON);
        if (!is_array($mark) || empty($mark['url'])) {
            return null;
        }
        $here = self::site_mark();

        return (string) $mark['url'] === $here['url'] && (string) ($mark['dir'] ?? '') === $here['dir'] ? null : array('url' => (string) $mark['url'], 'dir' => (string) ($mark['dir'] ?? ''));
    }

    /** Add to how long a scan or the merges have taken; a scan's total is kept when it finishes. */
    private static function note_timing(string $what, float $seconds, bool $finished): void
    {
        $timings = get_option(self::OPT_TIMINGS, array());
        $timings = is_array($timings) ? $timings : array();
        $row = isset($timings[$what]) && is_array($timings[$what]) ? $timings[$what] : array();
        if ($what === 'merge') {
            $row = array('seconds' => (float) ($row['seconds'] ?? 0) + $seconds, 'count' => (int) ($row['count'] ?? 0) + ($finished ? 1 : 0));
        } else {
            $row['running'] = (float) ($row['running'] ?? 0) + $seconds;
            if ($finished) {
                $row = array('seconds' => $row['running'], 'finished' => time(), 'running' => 0);
            }
        }
        $timings[$what] = $row;
        update_option(self::OPT_TIMINGS, $timings, false);
    }
}
