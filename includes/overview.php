<?php
/**
 * Disk space and the Overview tab: file sizes, the survey scans, what could be saved, the clean-up history,
 * and the figures shared by the dashboard, WP-CLI and usage statistics.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Overview
{
    /**
     * Every file on disk that belongs to an attachment: the main file, its generated sizes, the original
     * of a "scaled" upload and any backups from image edits.
     *
     * @return string[]
     */
    private static function attachment_files(int $id): array
    {
        $file = (string) get_attached_file($id);
        if ($file === '') {
            return array();
        }

        $dir = dirname($file);
        $files = array($file);
        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta)) {
            foreach ((array) ($meta['sizes'] ?? array()) as $size) {
                if (!empty($size['file'])) {
                    $files[] = $dir . '/' . wp_basename($size['file']);
                }
            }
            if (!empty($meta['original_image'])) {
                $files[] = $dir . '/' . wp_basename((string) $meta['original_image']);
            }
        }
        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        if (is_array($backups)) {
            foreach ($backups as $backup) {
                if (!empty($backup['file'])) {
                    $files[] = $dir . '/' . wp_basename($backup['file']);
                }
            }
        }

        return array_values(array_unique(array_map('wp_normalize_path', $files)));
    }

    /** @param string[] $files */
    private static function bytes_of(array $files): int
    {
        $bytes = 0;
        foreach ($files as $file) {
            if (is_file($file)) {
                $bytes += (int) filesize($file);
            }
        }
        return $bytes;
    }

    private static function attachment_bytes(int $id): int
    {
        return self::bytes_of(self::attachment_files($id));
    }

    /** Disk usage of an attachment as it goes into a total: records that share one file have its size once between them. */
    private static function own_bytes(int $id): int
    {
        return (self::file_twins()[$id] ?? $id) === $id ? self::attachment_bytes($id) : 0;
    }

    /** Disk usage of an attachment, from the last measurement if there is one. */
    private static function stored_bytes(int $id): int
    {
        $stored = get_post_meta($id, self::BYTES_META, true);
        return $stored !== '' ? (int) $stored : self::attachment_bytes($id);
    }

    /** Attachments of every type (not just images) that haven't got $meta_key yet. Not those in the bin, which is where quarantined copies are. */
    private static function get_attachments_without(string $meta_key, int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched scan query; progress must reflect live data.
        return array_map('absint', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
            WHERE p.post_type = 'attachment' AND p.post_status <> 'trash'
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s)
            ORDER BY p.ID ASC LIMIT %d",
            $meta_key,
            $limit
        )));
    }

    private static function count_attachments(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the overview.
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash'");
    }

    /** Measure the disk space of every attachment (fast: file sizes only). */
    public static function scan_bytes(): void
    {
        self::verify_action('honeill_mdm_scan_bytes');
        self::survey_step(self::BYTES_META, self::SCAN_TIME_BUDGET);
        self::redirect_after_survey('overview', self::BYTES_META);
    }

    /**
     * Count where every attachment is used, with the same checks a merge uses to repoint references
     * (post content, all post meta including ACF fields, options, term and user meta). Slow on big sites,
     * so it runs in batches and the results are kept.
     */
    public static function scan_usage(): void
    {
        self::verify_action('honeill_mdm_scan_usage');
        self::survey_step(self::USAGE_META, self::SCAN_TIME_BUDGET);
        self::redirect_after_survey('unused', self::USAGE_META);
    }

    /** One time-boxed slice of a survey: disk usage (BYTES_META) or where attachments are used (USAGE_META). */
    private static function survey_step(string $meta_key, float $budget): int
    {
        $deadline = microtime(true) + $budget;
        if ($meta_key === self::USAGE_META) {
            return self::usage_survey_step($deadline);
        }
        $finished = 0;
        $chunk = $meta_key === self::BYTES_META ? 500 : self::get_batch_size();
        $extra = self::disk_extra() ?? array('originals' => array(0, 0), 'sizes' => array());
        while (microtime(true) < $deadline) {
            $ids = self::get_attachments_without($meta_key, $chunk);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                update_post_meta($id, $meta_key, self::own_bytes($id));
                self::measure_extras($id, $extra);
                $finished++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }
        // Only a measurement that began from nothing can say what the whole library holds in these.
        if ($finished > 0 && (self::disk_extra() !== null || self::count_meta_rows(self::BYTES_META) === $finished)) {
            update_option(self::OPT_DISK_EXTRA, $extra, false);
        }
        return $finished;
    }

    /**
     * One time-boxed slice of the usage check: a usage pass over the next batch of unchecked attachments,
     * carried on from where the last request stopped. Counts are saved when the pass has read everything.
     *
     * @return int Attachments finished.
     */
    private static function usage_survey_step(float $deadline): int
    {
        $state = get_option(self::OPT_USAGE_PASS, null);
        if (!is_array($state) || empty($state['ids']) || !isset($state['table'], $state['cursor'], $state['counts'])) {
            $ids = self::get_attachments_without(self::USAGE_META, self::USAGE_PASS_SIZE);
            if (!$ids) {
                delete_option(self::OPT_USAGE_PASS);
                return 0;
            }
            $state = self::new_usage_pass($ids, true);
        }

        if (!self::run_usage_pass($state, $deadline)) {
            update_option(self::OPT_USAGE_PASS, $state, false);
            return 0;
        }
        delete_option(self::OPT_USAGE_PASS);

        $finished = 0;
        foreach ($state['ids'] as $id) {
            if (get_post_type((int) $id) === 'attachment') {
                update_post_meta((int) $id, self::USAGE_META, (int) ($state['counts'][$id] ?? 0));
                $finished++;
            }
        }
        return $finished;
    }

    /**
     * Background "Scan all": one time-boxed slice of the named scan, then the progress the page
     * shows. Same capability and nonce as the scan's own form.
     */
    public static function ajax_scan_step(): void
    {
        $scan = self::post_key('scan');
        if (!in_array($scan, self::STEP_SCANS, true)) {
            wp_send_json_error(array('message' => __('Unknown scan.', 'honeill-media-duplicate-manager')), 400);
        }
        self::verify_ajax($scan);

        wp_send_json_success(self::scan_step_progress($scan, (float) self::STEP_TIME_BUDGET));
    }

    /**
     * One time-boxed slice of the named scan, and where the scan has got to. The same step whether the
     * page, a background run or WP-CLI asks for it. The two duplicate scans first look for files that
     * have changed since they were scanned (freshness_step()); "checking" says that pass isn't finished.
     *
     * @return array{done:int,total:int,remaining:int,checking:bool}
     */
    private static function scan_step_progress(string $scan, float $budget): array
    {
        $started = microtime(true);
        $checking = false;
        $did = 0;
        if ($scan === 'honeill_mdm_scan_folders') {
            $before = self::folder_scan();
            $did = $before && !empty($before['finished']) ? 0 : 1;
            self::folders_step($budget);
            $progress = self::folder_progress(self::folder_scan());
            $done = (int) $progress['done'];
            $total = (int) $progress['total'];
        } elseif ($scan === 'honeill_mdm_scan_exact' || $scan === 'honeill_mdm_scan_visual') {
            self::mark_scanned_here();
            $checking = !self::freshness_step($started + $budget);
            $left = $budget - (microtime(true) - $started);
            if ($left > 0.5) {
                $did = $scan === 'honeill_mdm_scan_exact' ? self::exact_step($left) : self::visual_step($left);
            }
            $counts = self::scan_counts($scan === 'honeill_mdm_scan_exact' ? 'exact' : 'similar');
            $total = $counts['total'];
            $done = min($total, $counts['done']);
        } elseif ($scan === 'honeill_mdm_scan_thumbnails') {
            $did = self::thumbnails_step($budget);
            $total = self::count_variant_candidates();
            $done = min($total, self::count_meta_rows(self::VARIANT_META));
        } else {
            $meta = $scan === 'honeill_mdm_scan_bytes' ? self::BYTES_META : self::USAGE_META;
            $did = self::survey_step($meta, $budget);
            $total = self::count_attachments();
            $done = min($total, self::count_meta_rows($meta));
        }

        $remaining = max($checking ? 1 : 0, $total - $done);
        if ($did > 0 || $remaining > 0) {
            self::note_timing($scan, microtime(true) - $started, $remaining <= 0);
        }

        return array('done' => $done, 'total' => $total, 'remaining' => $remaining, 'checking' => $checking);
    }

    private static function redirect_after_survey(string $tab, string $meta_key): void
    {
        $remaining = self::count_attachments() - self::count_meta_rows($meta_key);
        $args = array('honeill_mdm_notice' => $remaining > 0 ? 'survey_batch' : 'scan_complete');
        if ($remaining > 0 && self::post_flag('scan_all')) {
            $args['honeill_mdm_auto'] = 1;
        }
        wp_safe_redirect(self::admin_url($tab, $args));
        exit;
    }

    /** A survey's progress bar and buttons (shared by disk usage and usage checks). */
    private static function render_survey_form(string $action, string $meta_key, string $label_done, string $button_next, string $button_all): bool
    {
        $total = self::count_attachments();
        $done = min($total, self::count_meta_rows($meta_key));
        self::render_progress_form($action, $done, $total, $total > $done, $label_done, $button_next, $button_all);

        return $total <= $done;
    }

    /**
     * The progress bar, count and buttons of a scan that is measured in something other than images:
     * $label takes the number done and the total. The background loop in admin.js drives it by $action.
     */
    private static function render_progress_form(string $action, int $done, int $total, bool $more, string $label, string $button_next, string $button_all): void
    {
        $auto = self::get_flag('honeill_mdm_auto') && $more;
        $pct = $total > 0 ? (int) floor($done / $total * 100) : 100;

        echo '<form class="honeill-mdm-scan-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-honeill-mdm-scan="' . esc_attr($action) . '"' . ($auto ? ' data-honeill-mdm-autosubmit="1"' : '') . '>';
        self::nonce_field($action);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        if ($auto) {
            echo '<input type="hidden" name="scan_all" value="1">';
        }
        echo '<div class="honeill-mdm-progress" aria-hidden="true"><span style="width:' . esc_attr((string) $pct) . '%"></span></div>';
        echo '<p><strong class="honeill-mdm-scan-count" data-label="' . esc_attr($label) . '">' . esc_html(sprintf($label, number_format_i18n($done), number_format_i18n($total))) . '</strong></p>';
        if ($more) {
            submit_button($button_next, 'secondary', 'submit', false, array('id' => ''));
            echo ' ';
            submit_button($button_all, 'primary', 'scan_all', false, array('id' => ''));
        }
        echo '<p class="honeill-mdm-scan-status" role="status"></p>';
        echo '</form>';
        if ($more) {
            self::render_job_start($action, self::get_key('tab', 'overview'), __('Carry on in the background', 'honeill-media-duplicate-manager'));
        }
    }

    private static function render_overview_tab(): void
    {
        global $wpdb;

        self::render_how_panel();
        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Overview', 'honeill-media-duplicate-manager') . '</h2>';
        /* translators: 1: attachments measured, 2: total attachments. */
        $measured = self::render_survey_form('honeill_mdm_scan_bytes', self::BYTES_META, __('Disk usage measured for %1$s of %2$s attachments', 'honeill-media-duplicate-manager'), __('Measure next batch', 'honeill-media-duplicate-manager'), __('Measure all', 'honeill-media-duplicate-manager'));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Summary figures for the overview.
        $total_bytes = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(CAST(meta_value AS UNSIGNED)), 0) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::BYTES_META));
        $unused = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CAST(b.meta_value AS UNSIGNED)), 0) AS bytes
            FROM {$wpdb->postmeta} u LEFT JOIN {$wpdb->postmeta} b ON b.post_id = u.post_id AND b.meta_key = %s
            WHERE u.meta_key = %s AND u.meta_value = '0'",
            self::BYTES_META,
            self::USAGE_META
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        echo '<div class="honeill-mdm-stats">';
        self::render_stat(__('Attachments', 'honeill-media-duplicate-manager'), number_format_i18n(self::count_attachments()), '');
        self::render_stat(__('Disk used by attachments', 'honeill-media-duplicate-manager'), size_format($total_bytes, 1) ?: '0 B', $measured ? '' : __('so far — measuring isn\'t finished', 'honeill-media-duplicate-manager'));
        $folders = self::folder_scan();
        if ($folders && !empty($folders['finished'])) {
            $uploads = 0;
            foreach ($folders['top'] as $tally) {
                $uploads += (int) array_sum(array_column($tally, 1));
            }
            self::render_stat(__('Uploads folder', 'honeill-media-duplicate-manager'), size_format($uploads, 1) ?: '0 B', __('every file, from the Disk Usage tab', 'honeill-media-duplicate-manager'));
        }
        $held = self::quarantine_totals();
        if ($held['entries'] > 0) {
            self::render_stat(__('In quarantine', 'honeill-media-duplicate-manager'), size_format($held['bytes'], 1) ?: '0 B', __('freed when deleted for good: see the Clean-up Log', 'honeill-media-duplicate-manager'));
        }
        self::render_stat(__('Freed by this plugin', 'honeill-media-duplicate-manager'), size_format((int) get_option(self::OPT_FREED, 0), 1) ?: '0 B', __('running total', 'honeill-media-duplicate-manager'));
        echo '</div>';
        self::render_rescan_form(
            'honeill_mdm_scan_bytes',
            __('"Disk used by attachments" adds up the files WordPress has on record for each attachment: the original, its resized copies and any backups from image edits. Other files in the uploads folder are not counted here, so your host\'s figure for the folder can be higher: the Disk Usage tab counts every file. Sizes are kept once measured: measure again after restoring a backup, copying this site from another one, or regenerating or optimising images.', 'honeill-media-duplicate-manager'),
            __('Measure disk usage again', 'honeill-media-duplicate-manager'),
            __('Clear every stored size and measure all attachments again?', 'honeill-media-duplicate-manager')
        );
        echo '</section>';

        // Grouping a big library takes a few seconds, so the estimates are kept until something changes.
        $state = md5(implode('|', array(self::fingerprint_state(), count(self::get_dismissed_sets()), (int) get_option(self::OPT_FREED, 0), self::count_attachments(), self::get_visual_distance())));
        $savings = get_transient('honeill_mdm_overview');
        if (!is_array($savings) || ($savings['state'] ?? '') !== $state) {
            $capped = false;
            $savings = array(
                'state' => $state,
                'exact' => self::potential_savings(self::get_exact_duplicate_groups()),
                'similar' => self::potential_savings(self::get_similar_groups(self::get_visual_distance(), $capped)),
            );
            set_transient('honeill_mdm_overview', $savings, DAY_IN_SECONDS);
        }

        $categories = array(
            'exact' => array(__('Exact duplicates', 'honeill-media-duplicate-manager'), $savings['exact'], __('Byte-for-byte copies. Safe to merge.', 'honeill-media-duplicate-manager')),
            'similar' => array(__('Similar images', 'honeill-media-duplicate-manager'), $savings['similar'], __('Review each group by eye before merging.', 'honeill-media-duplicate-manager')),
        );
        $thumbs = self::variant_totals();
        $categories['thumbnails'] = array(__('Imported thumbnails', 'honeill-media-duplicate-manager'), array('count' => $thumbs['count'], 'bytes' => $thumbs['bytes']), __('Up to this much, if the files are deleted too.', 'honeill-media-duplicate-manager'));
        $note = __('Attachments with no references found. Check before deleting.', 'honeill-media-duplicate-manager');
        if (!$measured && $unused && $unused->total > 0) {
            $note .= ' ' . __('Not everything has been measured yet, so it may be more space.', 'honeill-media-duplicate-manager');
        }
        $categories['unused'] = array(__('Unused media', 'honeill-media-duplicate-manager'), array('count' => $unused ? (int) $unused->total : 0, 'bytes' => $unused ? (int) $unused->bytes : 0), $note);

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('What could be freed', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p class="honeill-mdm-muted">' . esc_html__('Estimates from the latest scans. An image can be in more than one category, so the figures can overlap. Run a scan on its tab to fill in a category.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('What could be freed', 'honeill-media-duplicate-manager') . '"><table class="widefat striped honeill-mdm-overview"><thead><tr>';
        echo '<th scope="col">' . esc_html__('Category', 'honeill-media-duplicate-manager') . '</th>';
        echo '<th scope="col">' . esc_html__('Attachments that could go', 'honeill-media-duplicate-manager') . '</th>';
        echo '<th scope="col">' . esc_html__('Space', 'honeill-media-duplicate-manager') . '</th>';
        echo '<th scope="col">' . esc_html__('Notes', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
        foreach ($categories as $tab => $row) {
            echo '<tr><th scope="row"><a href="' . esc_url(self::admin_url($tab)) . '">' . esc_html($row[0]) . '</a></th>';
            echo '<td>' . esc_html(number_format_i18n($row[1]['count'])) . '</td>';
            echo '<td>' . esc_html(size_format($row[1]['bytes'], 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html($row[2]) . '</td></tr>';
        }
        echo '</tbody></table></div></section>';

        self::render_history_panel();
    }

    /** What has been cleaned up and when: totals for 30 days and all time, and the latest runs. */
    private static function render_history_panel(): void
    {
        $history = self::cleanup_history();
        $month = self::cleanup_totals(time() - 30 * DAY_IN_SECONDS);
        $labels = self::log_types();

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Clean-up history', 'honeill-media-duplicate-manager') . '</h2>';
        self::render_timings();
        if (!$history) {
            echo '<p class="honeill-mdm-muted">' . esc_html__('Nothing cleaned up yet. Each merge, unused-media removal and thumbnail clean-up will be counted here; the Clean-up Log lists every one, and is where to undo it.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        echo '<div class="honeill-mdm-stats">';
        /* translators: %s: number of clean-ups. */
        self::render_stat(__('Cleaned up in the last 30 days', 'honeill-media-duplicate-manager'), size_format($month['bytes'], 1) ?: '0 B', sprintf(_n('%s clean-up', '%s clean-ups', $month['runs'], 'honeill-media-duplicate-manager'), number_format_i18n($month['runs'])));
        self::render_stat(__('Records removed in the last 30 days', 'honeill-media-duplicate-manager'), number_format_i18n($month['count']), '');
        echo '</div>';
        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Latest clean-ups', 'honeill-media-duplicate-manager') . '"><table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Latest clean-ups, newest first', 'honeill-media-duplicate-manager') . '</caption><thead><tr>';
        echo '<th scope="col">' . esc_html__('When', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('What', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Records', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Space', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('By', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
        foreach (array_slice($history, 0, 10) as $entry) {
            $user = !empty($entry['user']) ? get_userdata((int) $entry['user']) : false;
            echo '<tr><td>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $entry['time'])) . '</td>';
            echo '<td>' . esc_html($labels[$entry['type']] ?? $entry['type']) . '</td>';
            echo '<td>' . esc_html(number_format_i18n((int) $entry['count'])) . '</td>';
            echo '<td>' . esc_html(size_format((int) $entry['bytes'], 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html($user ? $user->display_name : '—') . '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<p><a href="' . esc_url(self::admin_url('log')) . '">' . esc_html__('Open the Clean-up Log to see each one, or to undo it', 'honeill-media-duplicate-manager') . '</a></p></section>';
    }

    /**
     * The feature counts sent with usage statistics, only when the site agreed to share them. Totals
     * only: never file names, image addresses or who ran a clean-up.
     *
     * @param array<string,mixed> $metrics
     * @return array<string,mixed>
     */
    public static function telemetry_metrics($metrics): array
    {
        $month = self::cleanup_totals(time() - 30 * DAY_IN_SECONDS);
        $library = self::image_library();

        return array_merge((array) $metrics, array(
            'images_indexed' => self::scan_counts('exact')['done'],
            'cleanups_30d' => $month['runs'],
            'records_removed_30d' => $month['count'],
            'bytes_freed_30d' => $month['bytes'],
            'bytes_freed_total' => (int) get_option(self::OPT_FREED, 0),
            'delete_mode' => self::get_delete_mode(),
            'image_library' => $library,
        ));
    }

    /** @return array<string,mixed> figures for WP-CLI and integrations */
    public static function stats(): array
    {
        $all = self::cleanup_totals(0);
        $month = self::cleanup_totals(time() - 30 * DAY_IN_SECONDS);
        return array(
            'attachments' => self::count_attachments(),
            'freed_total_bytes' => (int) get_option(self::OPT_FREED, 0),
            'freed_30_days_bytes' => $month['bytes'],
            'cleanups_30_days' => $month['runs'],
            'records_removed_recorded' => $all['count'],
            'image_library' => self::image_library(),
        );
    }

    private static function render_stat(string $label, string $value, string $note): void
    {
        echo '<div class="honeill-mdm-stat"><span class="honeill-mdm-stat__label">' . esc_html($label) . '</span><span class="honeill-mdm-stat__value">' . esc_html($value) . '</span>';
        if ($note !== '') {
            echo '<span class="honeill-mdm-stat__note">' . esc_html($note) . '</span>';
        }
        echo '</div>';
    }

    /**
     * What merging every group would free: every image except the one kept (the largest is assumed
     * kept, so the estimate errs low).
     *
     * @param array<string,int[]> $groups
     * @return array{count:int,bytes:int}
     */
    private static function potential_savings(array $groups): array
    {
        $count = 0;
        $bytes = 0;
        foreach ($groups as $ids) {
            $sizes = array_map(array(__CLASS__, 'stored_bytes'), $ids);
            rsort($sizes);
            array_shift($sizes);
            $count += count($sizes);
            $bytes += array_sum($sizes);
        }
        return array('count' => $count, 'bytes' => $bytes);
    }

    /** How long the last scans took and what a merge takes on average, once there is something to say. */
    private static function render_timings(): void
    {
        $timings = get_option(self::OPT_TIMINGS, array());
        $timings = is_array($timings) ? $timings : array();
        $parts = array();
        /* translators: 1: how long, such as "3 min 5 s", 2: a date. */
        $exact = __('The last exact scan took %1$s (finished %2$s).', 'honeill-media-duplicate-manager');
        /* translators: 1: how long, such as "3 min 5 s", 2: a date. */
        $similar = __('The last similar scan took %1$s (finished %2$s).', 'honeill-media-duplicate-manager');
        foreach (array('honeill_mdm_scan_exact' => $exact, 'honeill_mdm_scan_visual' => $similar) as $scan => $text) {
            if (!empty($timings[$scan]['finished'])) {
                $parts[] = sprintf($text, self::duration_text((float) $timings[$scan]['seconds']), wp_date((string) get_option('date_format'), (int) $timings[$scan]['finished']));
            }
        }
        $merges = (int) ($timings['merge']['count'] ?? 0);
        if ($merges > 0) {
            $average = (float) $timings['merge']['seconds'] / $merges;
            /* translators: 1: seconds, such as "0.8", 2: number of merges. */
            $parts[] = sprintf(_n('A merge takes %1$s seconds on average (%2$s merge so far).', 'A merge takes %1$s seconds on average (%2$s merges so far).', $merges, 'honeill-media-duplicate-manager'), $average < 0.1 ? '<0.1' : number_format_i18n($average, $average < 10 ? 1 : 0), number_format_i18n($merges));
        }
        if ($parts) {
            echo '<p class="honeill-mdm-muted honeill-mdm-timings">' . esc_html(implode(' ', $parts)) . '</p>';
        }
    }

    /** A short "How it works", open until the person closes it; then it stays closed. */
    private static function render_how_panel(): void
    {
        $closed = (bool) get_user_meta(get_current_user_id(), self::HOW_META, true);
        echo '<details class="honeill-mdm-panel honeill-mdm-how"' . ($closed ? '' : ' open') . ' data-nonce="' . esc_attr(wp_create_nonce('honeill_mdm_how')) . '">';
        echo '<summary>' . esc_html__('How it works', 'honeill-media-duplicate-manager') . '</summary>';
        echo '<ol>';
        echo '<li>' . esc_html__('Scan. The Exact Duplicates and Similar Images tabs read every image; nothing is changed.', 'honeill-media-duplicate-manager') . '</li>';
        echo '<li>' . esc_html__('Review a group. Pick the master to keep, tick the copies, and press Preview to see exactly what would change.', 'honeill-media-duplicate-manager') . '</li>';
        echo '<li>' . esc_html__('Merge. Every reference to a ticked copy is repointed to the master, then the copy goes to quarantine. In Safe mode it stays in the library.', 'honeill-media-duplicate-manager') . '</li>';
        echo '<li>' . esc_html(sprintf(/* translators: %d: number of days. */ __('Check the site. Anything wrong can be undone from the Clean-up Log for %d days, after which the quarantine is emptied and the space is freed.', 'honeill-media-duplicate-manager'), self::get_quarantine_days())) . '</li>';
        echo '</ol>';
        echo '<p class="honeill-mdm-muted"><strong>' . esc_html__('Merge', 'honeill-media-duplicate-manager') . '</strong>: ' . esc_html__('keep one image, repoint references to it, remove the copies.', 'honeill-media-duplicate-manager') . ' <strong>' . esc_html__('Delete', 'honeill-media-duplicate-manager') . '</strong>: ' . esc_html__('remove files nothing uses; they wait in quarantine first.', 'honeill-media-duplicate-manager') . ' <strong>' . esc_html__('Ignore', 'honeill-media-duplicate-manager') . '</strong>: ' . esc_html__('these are not duplicates, so stop showing the group.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</details>';
    }

    /** Remember, for this person, whether "How it works" is closed. */
    public static function ajax_how(): void
    {
        self::verify_ajax('honeill_mdm_how');

        if (self::post_flag('closed')) {
            update_user_meta(get_current_user_id(), self::HOW_META, 1);
        } else {
            delete_user_meta(get_current_user_id(), self::HOW_META);
        }
        wp_send_json_success();
    }
}
