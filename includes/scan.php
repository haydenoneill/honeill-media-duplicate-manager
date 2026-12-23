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
        self::scan_step_progress('honeill_mdm_scan_exact', (float) self::SCAN_TIME_BUDGET);
        self::redirect_after_scan('exact');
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
        if (!self::fingerprints_moved() && !self::move_fingerprints($budget)) {
            return 0;
        }

        while (microtime(true) < $deadline) {
            $ids = self::get_unfingerprinted_ids('exact', 500);
            if (!$ids) {
                break;
            }
            foreach ($ids as $id) {
                Honeill_MDM_Fingerprints::size($id);
                $finished++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }

        $tried = array();
        while (microtime(true) < $deadline) {
            $ids = array_diff(self::get_same_size_unhashed_ids(200), $tried);
            if (!$ids) {
                break;
            }
            foreach ($ids as $id) {
                // A file that can't be hashed (unreadable since it was sized) is read again, so it drops out.
                $tried[] = $id;
                Honeill_MDM_Fingerprints::hash($id);
                $hashed++;
                $finished++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }

        Honeill_MDM_Logger::info('scan_exact', __('Exact-duplicate scan batch finished.', 'honeill-media-duplicate-manager'), array('finished' => $finished, 'hashed' => $hashed, 'seconds' => $budget));
        return $finished;
    }

    /**
     * Images (not excluded, not in the bin) whose file size matches another image's and that have no hash
     * yet: only these can be byte-for-byte copies.
     *
     * @return int[]
     */
    private static function get_same_size_unhashed_ids(int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- built from fixed fragments and the exclusions (escaped in exclusion_sql()); $limit is an integer.
        return array_map('absint', $wpdb->get_col(self::same_size_unhashed_sql('p.ID') . ' ORDER BY p.ID ASC LIMIT ' . (int) $limit));
    }

    private static function count_same_size_unhashed(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- built from fixed fragments and the exclusions (escaped in exclusion_sql()).
        return (int) $wpdb->get_var(self::same_size_unhashed_sql('COUNT(*)'));
    }

    private static function same_size_unhashed_sql(string $select): string
    {
        global $wpdb;

        $table = Honeill_MDM_Fingerprints::table();

        return "SELECT {$select} FROM {$table} f
            INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' AND p.post_status = 'inherit'
            INNER JOIN (
                SELECT file_size FROM {$table} WHERE stat <> '' AND file_size > 0 GROUP BY file_size HAVING COUNT(*) > 1
            ) shared ON shared.file_size = f.file_size
            WHERE f.stat <> '' AND f.sha256 = ''" . self::exclusion_sql();
    }

    public static function scan_visual(): void
    {
        self::verify_action('honeill_mdm_scan_visual');
        self::scan_step_progress('honeill_mdm_scan_visual', (float) self::SCAN_TIME_BUDGET);
        self::redirect_after_scan('similar');
    }

    /** One time-boxed slice of the similar-image scan. @return int Images finished. */
    private static function visual_step(float $budget): int
    {
        $deadline = microtime(true) + $budget;
        $fingerprinted = 0;
        $skips = array();

        if (!self::fingerprints_moved() && !self::move_fingerprints($budget)) {
            return 0;
        }

        while (microtime(true) < $deadline) {
            $ids = self::get_unfingerprinted_ids('similar', self::get_batch_size());
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $attachment_id) {
                $reason = Honeill_MDM_Fingerprints::visual($attachment_id);
                if ($reason !== '') {
                    Honeill_MDM_Logger::debug('visual_skip', 'An image couldn\'t be fingerprinted.', array('attachment' => $attachment_id, 'reason' => $reason));
                }
                if ($reason === '') {
                    $fingerprinted++;
                } else {
                    $skips[$reason] = ($skips[$reason] ?? 0) + 1;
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
        if ($scan === 'all') {
            foreach (array_keys(self::RESCANS) as $each) {
                self::forget_scan($each);
            }
            delete_option(self::OPT_SCANNED_ON);
            delete_option(self::OPT_FRESH);
            Honeill_MDM_Logger::info('rescan', __('Stored results cleared so a scan can start again.', 'honeill-media-duplicate-manager'), array('scan' => 'all'));
            self::flash('success', __('Every stored result has been cleared. Run the scans again, starting with Exact Duplicates.', 'honeill-media-duplicate-manager'));
            wp_safe_redirect(self::admin_url('exact', array('honeill_mdm_notice' => 'message')));
            exit;
        }
        if (!isset(self::RESCANS[$scan])) {
            wp_safe_redirect(self::admin_url('overview'));
            exit;
        }

        self::forget_scan($scan);
        Honeill_MDM_Logger::info('rescan', __('Stored results cleared so a scan can start again.', 'honeill-media-duplicate-manager'), array('scan' => $scan));

        wp_safe_redirect(self::admin_url(self::RESCANS[$scan][0], array('honeill_mdm_notice' => 'rescan', 'honeill_mdm_auto' => 1)));
        exit;
    }

    /** Forget everything one scan has stored. */
    private static function forget_scan(string $scan): void
    {
        global $wpdb;

        // Before the move from post meta has finished, the results still there would be moved in afterwards.
        $legacy = array(
            'honeill_mdm_scan_exact' => array(self::STAT_META, self::SHA_META, self::ORIGINAL_SHA_META),
            'honeill_mdm_scan_visual' => array(self::VISUAL_META, self::VISUAL_INFO_META, self::VISUAL_SKIP_META),
        );
        if (isset($legacy[$scan]) && !self::fingerprints_moved()) {
            foreach ($legacy[$scan] as $meta_key) {
                delete_post_meta_by_key($meta_key);
            }
        }
        // The exact and similar scans' results are in the shared fingerprint table: read the files again, rather
        // than delete rows Honeill Media Duplicate Guard also uses.
        $columns = array(
            'honeill_mdm_scan_exact' => "stat = '', sha256 = '', original_sha256 = ''",
            'honeill_mdm_scan_visual' => "visual_hash = '', visual_info = '', visual_skipped = ''",
        );
        if (isset($columns[$scan]) && Honeill_MDM_Fingerprints::ready()) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared table, named from the site prefix; fixed SQL.
            $wpdb->query('UPDATE ' . Honeill_MDM_Fingerprints::table() . ' SET ' . $columns[$scan]);
        }
        list(, $meta_keys, $options) = self::RESCANS[$scan];
        foreach ($meta_keys as $meta_key) {
            delete_post_meta_by_key($meta_key);
        }
        foreach ($options as $option) {
            delete_option($option);
        }
        delete_transient('honeill_mdm_overview');
    }

    /** "Check for new or changed files": start the pass that compares scanned files with what the scans saw. */
    public static function recheck_action(): void
    {
        self::verify_action('honeill_mdm_recheck');

        self::start_freshness_pass();
        $tab = self::post_key('tab') === 'similar' ? 'similar' : 'exact';
        wp_safe_redirect(self::admin_url($tab, array('honeill_mdm_auto' => 1)));
        exit;
    }

    /** "These results are right": the stored results are this site's after all. */
    public static function keep_results_action(): void
    {
        self::verify_action('honeill_mdm_keep_results');

        update_option(self::OPT_SCANNED_ON, self::site_mark(), false);
        wp_safe_redirect(self::admin_url(in_array(self::post_key('tab'), self::TABS, true) ? self::post_key('tab') : 'overview'));
        exit;
    }

    /** Say so when the stored results came with a copy of another site, and offer to start again. */
    private static function render_copy_note(string $tab): void
    {
        $from = self::results_from_elsewhere();
        if (!$from || !in_array($tab, array('overview', 'exact', 'similar', 'thumbnails', 'unused', 'disk'), true)) {
            return;
        }
        if (self::scan_counts('exact')['done'] + self::scan_counts('similar')['done'] === 0) {
            return;
        }
        echo '<div class="notice notice-warning inline honeill-mdm-copy-note"><p><strong>' . esc_html__('These scan results look as if they came with a copy of another site.', 'honeill-media-duplicate-manager') . '</strong> ';
        /* translators: %s: the address of the site the scan results were made on. */
        echo esc_html(sprintf(__('They were made on %s. Scan results are kept with a site\'s content, so a copy of the site brings them along, but they describe the other site\'s files. Start again so that every file here is checked.', 'honeill-media-duplicate-manager'), $from['url'])) . '</p>';
        echo '<form class="honeill-mdm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Clear every stored scan result and measurement, so the scans start from the beginning? Nothing in the media library is changed.', 'honeill-media-duplicate-manager') . '">';
        self::nonce_field('honeill_mdm_rescan');
        echo '<input type="hidden" name="action" value="honeill_mdm_rescan"><input type="hidden" name="scan" value="all">';
        echo '<button type="submit" class="button button-primary">' . esc_html__('Clear the results and start again', 'honeill-media-duplicate-manager') . '</button></form> ';
        echo '<form class="honeill-mdm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_keep_results');
        echo '<input type="hidden" name="action" value="honeill_mdm_keep_results"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
        echo '<button type="submit" class="button">' . esc_html__('These results are this site\'s: keep them', 'honeill-media-duplicate-manager') . '</button></form></div>';
    }

    private static function redirect_after_scan(string $tab): void
    {
        $counts = self::scan_counts($tab === 'similar' ? 'similar' : 'exact');
        $remaining = max(0, $counts['total'] - $counts['done']);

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
