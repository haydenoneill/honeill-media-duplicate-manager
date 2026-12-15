<?php
/**
 * The exact and similar scans: one time-boxed step at a time, so a big library never times out.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Scan
{
    public static function scan_exact(): void
    {
        self::verify_action('honeill_mdm_scan_exact');
        self::exact_step(self::SCAN_TIME_BUDGET);
        self::redirect_after_scan('exact', self::SHA_META, '');
    }

    /**
     * One time-boxed slice of the exact scan. Reading every byte of every image is what makes exact
     * scans slow, and a file can only be a byte-for-byte copy of another file of exactly the same
     * size, so: record every file's size (a cheap stat), hash only files that share a size, and mark
     * the rest as checked. A file marked unique is hashed later if a same-sized file arrives.
     *
     * @return int Images finished in this slice.
     */
    private static function exact_step(float $budget): int
    {
        $deadline = microtime(true) + $budget;
        $finished = 0;
        $hashed = 0;

        while (microtime(true) < $deadline) {
            $ids = self::get_unscanned_image_ids(self::FSIZE_META, 500);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $file = (string) get_attached_file($id);
                update_post_meta($id, self::FSIZE_META, $file !== '' && is_readable($file) ? (int) filesize($file) : 0);
            }
        }

        while (microtime(true) < $deadline) {
            $ids = self::get_same_size_unhashed_ids(200);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $file = (string) get_attached_file($id);
                $hash = $file !== '' && is_readable($file) ? (string) hash_file('sha256', $file) : '';
                if ($hash === '') {
                    update_post_meta($id, self::FSIZE_META, 0); // unreadable: never picked again
                }
                update_post_meta($id, self::SHA_META, $hash);
                $hashed++;
                $finished++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }

        // Every size is known and every shared size hashed: what's left has a size no other file has.
        while (microtime(true) < $deadline && !self::get_unscanned_image_ids(self::FSIZE_META, 1) && !self::get_same_size_unhashed_ids(1)) {
            $ids = self::get_unscanned_image_ids(self::SHA_META, 500);
            if (!$ids) {
                break;
            }
            foreach ($ids as $id) {
                update_post_meta($id, self::SHA_META, '');
                $finished++;
            }
        }

        Honeill_MDM_Logger::info('scan_exact', __('Exact-duplicate scan batch finished.', 'honeill-media-duplicate-manager'), array('finished' => $finished, 'hashed' => $hashed, 'seconds' => $budget));
        return $finished;
    }

    /**
     * Images whose file size matches another image's and that have no hash yet (or were marked
     * unique before the other file arrived).
     *
     * @return int[]
     */
    private static function get_same_size_unhashed_ids(int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live scan state; fixed SQL with prepared values.
        return array_map('absint', $wpdb->get_col($wpdb->prepare(
            "SELECT f.post_id FROM {$wpdb->postmeta} f
            INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_type = 'attachment' AND p.post_status = 'inherit'
            INNER JOIN (
                SELECT meta_value FROM {$wpdb->postmeta}
                WHERE meta_key = %s AND meta_value NOT IN ('', '0')
                GROUP BY meta_value HAVING COUNT(*) > 1
            ) shared ON shared.meta_value = f.meta_value
            LEFT JOIN {$wpdb->postmeta} h ON h.post_id = f.post_id AND h.meta_key = %s
            WHERE f.meta_key = %s AND (h.meta_id IS NULL OR h.meta_value = '')
            ORDER BY f.post_id ASC LIMIT %d",
            self::FSIZE_META,
            self::SHA_META,
            self::FSIZE_META,
            $limit
        )));
    }

    public static function scan_visual(): void
    {
        self::verify_action('honeill_mdm_scan_visual');
        self::visual_step(self::SCAN_TIME_BUDGET);
        self::redirect_after_scan('similar', self::VISUAL_META, self::VISUAL_SKIP_META);
    }

    /** One time-boxed slice of the similar-image scan. @return int Images finished. */
    private static function visual_step(float $budget): int
    {
        $deadline = microtime(true) + $budget;
        $fingerprinted = 0;
        $skips = array();

        while (microtime(true) < $deadline) {
            $ids = self::get_unscanned_image_ids(self::VISUAL_META, self::get_batch_size(), self::VISUAL_SKIP_META);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $attachment_id) {
                // Mark skipped BEFORE decoding: if an oversized or corrupt image kills the request,
                // the next batch moves past it instead of retrying it forever (and it is reported as
                // having run out of memory).
                update_post_meta($attachment_id, self::VISUAL_SKIP_META, 'memory');

                $reason = '';
                $file = self::visual_source_file($attachment_id, $reason);
                $fingerprint = $file !== '' ? self::create_visual_fingerprint($file, $reason) : null;

                if ($fingerprint) {
                    update_post_meta($attachment_id, self::VISUAL_META, $fingerprint['hash']);
                    update_post_meta($attachment_id, self::VISUAL_INFO_META, $fingerprint['info']);
                    delete_post_meta($attachment_id, self::VISUAL_SKIP_META);
                    $fingerprinted++;
                } else {
                    $reason = $reason !== '' ? $reason : 'corrupt';
                    update_post_meta($attachment_id, self::VISUAL_SKIP_META, $reason);
                    $skips[$reason] = ($skips[$reason] ?? 0) + 1;
                    Honeill_MDM_Logger::debug('visual_skip', 'An image couldn\'t be fingerprinted.', array('attachment' => $attachment_id, 'reason' => $reason));
                }

                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }

        $level = $skips ? Honeill_MDM_Logger::WARNING : Honeill_MDM_Logger::INFO;
        Honeill_MDM_Logger::log($level, 'scan_similar', $skips ? __('Similar-image scan batch finished; some images were skipped (see the Similar Images tab for which and why).', 'honeill-media-duplicate-manager') : __('Similar-image scan batch finished.', 'honeill-media-duplicate-manager'), array('fingerprinted' => $fingerprinted, 'skipped' => $skips, 'seconds' => $budget));

        return $fingerprinted + array_sum($skips);
    }

    /**
     * "Start again": forget what one scan has stored and set it running from the beginning. For when
     * the stored results describe files that have since changed: a restored backup, or a site copied
     * from another one (scan results are kept with the site's content, so a copy brings them along).
     */
    public static function rescan(): void
    {
        self::verify_action('honeill_mdm_rescan');

        $scan = self::post_key('scan');
        if (!isset(self::RESCANS[$scan])) {
            wp_safe_redirect(self::admin_url('overview'));
            exit;
        }

        list($tab, $meta_keys) = self::RESCANS[$scan];
        foreach ($meta_keys as $meta_key) {
            delete_post_meta_by_key($meta_key);
        }
        if ($scan === 'honeill_mdm_scan_usage') {
            delete_option(self::OPT_USAGE_PASS);
        }
        delete_transient('honeill_mdm_overview');
        Honeill_MDM_Logger::info('rescan', __('Stored results cleared so a scan can start again.', 'honeill-media-duplicate-manager'), array('scan' => $scan));

        wp_safe_redirect(self::admin_url($tab, array('honeill_mdm_notice' => 'rescan', 'honeill_mdm_auto' => 1)));
        exit;
    }

    private static function redirect_after_scan(string $tab, string $done_meta, string $skip_meta): void
    {
        $total = self::count_image_attachments();
        $done = self::count_meta_rows($done_meta);
        $skipped = $skip_meta ? self::count_meta_rows($skip_meta) : 0;
        $remaining = max(0, $total - $done - $skipped);

        $auto = self::post_flag('scan_all');
        $args = array();

        if ($remaining <= 0) {
            $args['honeill_mdm_notice'] = 'scan_complete';
        } else {
            $args['honeill_mdm_notice'] = $tab === 'similar' ? 'visual_batch' : 'exact_batch';
            if ($auto) {
                $args['honeill_mdm_auto'] = 1;
            }
        }

        wp_safe_redirect(self::admin_url($tab, $args));
        exit;
    }
}
