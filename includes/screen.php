<?php
/**
 * Media → HONeill Media Duplicate Manager: the page, its notices and tabs, the Exact, Similar and Settings
 * tabs, the scan forms, and the list of images a scan had to skip.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Screen
{
    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'honeill-media-duplicate-manager'), '', array('response' => 403));
        }

        $tab = self::get_key('tab', 'overview');

        if (!in_array($tab, self::TABS, true)) {
            $tab = 'overview';
        }
        self::mend_cut_short();
        self::find_tables();

        echo '<div class="wrap honeill-mdm-wrap honeill-mdm-page">';
        echo '<h1>' . esc_html__('HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager') . '</h1>';
        echo '<p class="honeill-mdm-muted">' . esc_html__('Always back up your database and uploads and double-check results before and after merging. This plugin is provided as is and with no warranty, as its GPL licence says.', 'honeill-media-duplicate-manager') . '</p>';
        self::render_notices();
        if (!self::log_ready() && $tab !== 'log') { // that tab has nothing else to say
            echo '<p class="honeill-mdm-card__warning">' . esc_html(self::no_tables_text()) . '</p>';
        }
        self::render_copy_note($tab);
        self::render_job_panel($tab);
        self::render_live_note($tab);
        if (in_array($tab, array('overview', 'exact', 'similar', 'thumbnails', 'unused'), true)) {
            self::render_undo_panel();
        }
        self::render_tabs($tab);

        if ($tab === 'overview') {
            self::render_overview_tab();
        } elseif ($tab === 'similar') {
            self::render_similar_tab();
        } elseif ($tab === 'unused') {
            self::render_unused_tab();
        } elseif ($tab === 'thumbnails') {
            self::render_thumbnails_tab();
        } elseif ($tab === 'disk') {
            self::render_disk_tab();
        } elseif ($tab === 'log') {
            self::render_log_tab();
        } elseif ($tab === 'settings') {
            self::render_settings_tab();
        } elseif ($tab === 'diagnostics') {
            self::render_diagnostics_tab();
        } elseif ($tab === 'help') {
            honeill_mdm_help_tab();
        } else {
            self::render_exact_tab();
        }
        self::render_confirm_dialog();
        echo '</div>';
    }

    /**
     * The one dialog every question is asked in (ask() in assets/admin.js), in place of the browser's own
     * pop-ups. It names itself, focus moves into it and back to the button that opened it, and Escape closes it.
     */
    private static function render_confirm_dialog(): void
    {
        echo '<dialog class="honeill-mdm-confirm" aria-labelledby="honeill-mdm-confirm-title" aria-describedby="honeill-mdm-confirm-text">';
        echo '<h2 id="honeill-mdm-confirm-title">' . esc_html__('Please confirm', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p id="honeill-mdm-confirm-text" class="honeill-mdm-confirm__text"></p>';
        echo '<p class="honeill-mdm-confirm__actions"><button type="button" class="button button-primary honeill-mdm-confirm__yes">' . esc_html__('Yes, go ahead', 'honeill-media-duplicate-manager') . '</button> ';
        echo '<button type="button" class="button honeill-mdm-confirm__no" data-cancel="' . esc_attr__('Cancel', 'honeill-media-duplicate-manager') . '" data-ok="' . esc_attr__('OK', 'honeill-media-duplicate-manager') . '">' . esc_html__('Cancel', 'honeill-media-duplicate-manager') . '</button></p>';
        echo '</dialog>';
    }

    /**
     * On a live site, say so on the tabs where things can be removed, and suggest a staging copy. WordPress
     * calls a site "production" unless it has been told otherwise, so this is a quiet note each person can hide.
     */
    private static function render_live_note(string $tab): void
    {
        if (!in_array($tab, array('exact', 'similar', 'thumbnails', 'unused'), true) || wp_get_environment_type() !== 'production' || get_user_meta(get_current_user_id(), self::LIVE_NOTE_META, true)) {
            return;
        }
        echo '<div class="notice notice-warning inline honeill-mdm-live-note"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><p>';
        self::nonce_field('honeill_mdm_hide_live_note');
        echo '<input type="hidden" name="action" value="honeill_mdm_hide_live_note"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
        echo '<strong>' . esc_html__('This is a live site.', 'honeill-media-duplicate-manager') . '</strong> ';
        echo esc_html__('If you have a staging copy, try a clean-up there first and look at the pages that matter.', 'honeill-media-duplicate-manager') . ' ';
        echo esc_html(self::get_delete_mode() === 'delete' ? self::quarantine_note() : __('Safe mode is on, so nothing is removed here: only references are moved, and that can be undone from the Clean-up Log.', 'honeill-media-duplicate-manager')) . ' ';
        echo '<button type="submit" class="button-link">' . esc_html__('Hide this note', 'honeill-media-duplicate-manager') . '</button>';
        echo '</p></form></div>';
    }

    public static function hide_live_note(): void
    {
        self::verify_action('honeill_mdm_hide_live_note');
        update_user_meta(get_current_user_id(), self::LIVE_NOTE_META, 1);
        wp_safe_redirect(self::admin_url(self::post_key('tab', 'overview')));
        exit;
    }

    /** A message is said once, and a scan started once: WordPress takes these out of the address once the page is open, so a refresh does neither again. @param mixed $names An array, unless another plugin's filter forgot to return it. */
    public static function forget_notice($names): array
    {
        return array_merge((array) $names, array('honeill_mdm_notice', 'honeill_mdm_auto'));
    }

    private static function render_notices(): void
    {
        $notice = self::get_key('honeill_mdm_notice');

        if ($notice === '') {
            return;
        }

        if ($notice === 'message') {
            $message = get_transient('honeill_mdm_message_' . get_current_user_id());
            delete_transient('honeill_mdm_message_' . get_current_user_id());
            if (is_array($message) && isset($message['type'], $message['text'])) {
                $type = in_array($message['type'], array('success', 'warning', 'error'), true) ? $message['type'] : 'info';
                echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html((string) $message['text']) . '</p></div>';
            }
            return;
        }

        $messages = array(
            'exact_batch' => __('Exact duplicate scan batch complete.', 'honeill-media-duplicate-manager'),
            'visual_batch' => __('Similar image scan batch complete.', 'honeill-media-duplicate-manager'),
            'thumbs_batch' => __('Imported thumbnail check: batch complete.', 'honeill-media-duplicate-manager'),
            'survey_batch' => __('Batch complete.', 'honeill-media-duplicate-manager'),
            'scan_complete' => __('Finished. Everything has been checked.', 'honeill-media-duplicate-manager'),
            'settings_saved' => __('Settings saved.', 'honeill-media-duplicate-manager'),
            'nothing_selected' => __('Nothing was selected.', 'honeill-media-duplicate-manager'),
            'group_dismissed' => __('Group ignored: it is marked "not duplicates" and won\'t be shown again.', 'honeill-media-duplicate-manager'),
            'ignored_reset' => __('Ignored groups will be shown again.', 'honeill-media-duplicate-manager'),
            'skips_cleared' => __('Skipped images will be tried again on the next scan.', 'honeill-media-duplicate-manager'),
            'rescan' => __('Earlier results cleared. Scanning everything again from the start.', 'honeill-media-duplicate-manager'),
        );

        if (!isset($messages[$notice])) {
            return;
        }

        $type = in_array($notice, array('nothing_selected'), true) ? 'warning' : 'success';
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($messages[$notice]) . '</p></div>';
    }

    /**
     * The outcome of a merge in plain words, including why any copies were skipped.
     *
     * @param array<string,int> $skipped
     * @return array{type:string,text:string}
     */
    private static function merge_result_message(string $delete_mode, int $done, int $refs, array $skipped, int $freed = 0): array
    {
        $parts = array();

        if ($done > 0) {
            if ($delete_mode === 'delete') {
                /* translators: %d: number of duplicates merged and moved to quarantine. */
                $parts[] = sprintf(_n('%d duplicate was merged and moved to quarantine.', '%d duplicates were merged and moved to quarantine.', $done, 'honeill-media-duplicate-manager'), $done);
            } else {
                /* translators: %d: number of files whose references were repointed. */
                $parts[] = sprintf(_n('References for %d file were repointed to the master. Files were kept.', 'References for %d files were repointed to the master. Files were kept.', $done, 'honeill-media-duplicate-manager'), $done);
            }
            /* translators: %d: number of places (posts, meta or options rows) that were updated. */
            $parts[] = sprintf(_n('%d reference was updated.', '%d references were updated.', $refs, 'honeill-media-duplicate-manager'), $refs);
            if ($delete_mode === 'delete') {
                if ($freed > 0) {
                    /* translators: %s: disk space. */
                    $parts[] = sprintf(__('Space this will free: %s.', 'honeill-media-duplicate-manager'), size_format($freed, 1));
                }
                $parts[] = self::quarantine_note();
            } elseif ($refs > 0) {
                /* translators: %d: number of days. */
                $parts[] = sprintf(_n('This can be undone from the Clean-up Log for %d day.', 'This can be undone from the Clean-up Log for %d days.', self::get_quarantine_days(), 'honeill-media-duplicate-manager'), self::get_quarantine_days());
            }
        } elseif (!empty($skipped['stillused']) && $refs > 0) {
            $parts[] = __('Nothing was removed.', 'honeill-media-duplicate-manager');
        } else {
            $parts[] = __('Nothing was merged.', 'honeill-media-duplicate-manager');
        }

        foreach ($skipped as $reason => $n) {
            $text = self::skip_reason_text($reason, $n);
            if ($n > 0 && $text !== '') {
                $parts[] = $text;
            }
        }

        $type = $done > 0 || (!empty($skipped['stillused']) && $refs > 0) ? (empty($skipped) ? 'success' : 'warning') : 'error';

        return array('type' => $type, 'text' => implode(' ', $parts));
    }

    private static function skip_reason_text(string $reason, int $n): string
    {
        switch ($reason) {
            case 'changed':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was skipped because its file is no longer identical to the master (it changed after the scan). Re-run the exact scan to refresh the groups.', '%d copies were skipped because their files are no longer identical to the master (they changed after the scan). Re-run the exact scan to refresh the groups.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'notingroup':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was skipped because it no longer matches the master. Re-run the scan to refresh the groups.', '%d copies were skipped because they no longer match the master. Re-run the scan to refresh the groups.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'notattachment':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was skipped because it has already been deleted.', '%d copies were skipped because they have already been deleted.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'nomaster':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was skipped because the master image or its file no longer exists. Pick another master.', '%d copies were skipped because the master image or its file no longer exists. Pick another master.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'later':
                /* translators: %d: number of copies not merged yet. */
                return sprintf(_n('%d copy wasn\'t reached before the server\'s time limit. Press the button again to carry on.', '%d copies weren\'t reached before the server\'s time limit. Press the button again to carry on.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'excluded':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was left alone because Settings says to leave it out.', '%d copies were left alone because Settings says to leave them out.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'nolog':
                /* translators: %d: number of copies left untouched. */
                return sprintf(_n('%d copy was left untouched because the clean-up log couldn\'t be written, and nothing is changed that couldn\'t be undone. See the Diagnostics tab.', '%d copies were left untouched because the clean-up log couldn\'t be written, and nothing is changed that couldn\'t be undone. See the Diagnostics tab.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'noquarantine':
                /* translators: %d: number of copies kept. */
                return sprintf(_n('%d copy was kept because it couldn\'t be moved to quarantine (see the Diagnostics tab). Its references were moved.', '%d copies were kept because they couldn\'t be moved to quarantine (see the Diagnostics tab). Their references were moved.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'stillused':
                /* translators: %d: number of copies kept. */
                return sprintf(_n('%d copy was kept because something may still show it that couldn\'t be moved to the master automatically (for example a theme or plugin setting that only has its number, or an ACF field while ACF is switched off). Its other references were moved. The Diagnostics tab says where it is used.', '%d copies were kept because something may still show them that couldn\'t be moved to the master automatically (for example a theme or plugin setting that only has their number, or an ACF field while ACF is switched off). Their other references were moved. The Diagnostics tab says where they are used.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'safemode':
                /* translators: %d: number of copies kept. */
                return sprintf(_n('%d copy stays in the library, because Safe mode was switched on before its turn. Its references were moved.', '%d copies stay in the library, because Safe mode was switched on before their turn. Their references were moved.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'shared':
                /* translators: %d: number of copies left alone. */
                return sprintf(_n('%d item was left alone because it shares its file with another one in the media library (its translation, for example), so it isn\'t a copy.', '%d items were left alone because they share their file with another one in the media library (a translation, for example), so they aren\'t copies.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'undone':
                /* translators: %d: number of copies left alone. */
                return sprintf(_n('%d copy was left alone because its merge was undone, or closed, in the Clean-up Log meanwhile.', '%d copies were left alone because their merge was undone, or closed, in the Clean-up Log meanwhile.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'running':
                /* translators: %d: number of copies left alone. */
                return sprintf(_n('%d copy was left alone because another merge or clean-up hasn\'t finished, and two at once could take the same image. Wait for it (a "Merge all" run can also be cancelled), then try again.', '%d copies were left alone because another merge or clean-up hasn\'t finished, and two at once could take the same image. Wait for it (a "Merge all" run can also be cancelled), then try again.', $n, 'honeill-media-duplicate-manager'), $n);
        }
        return '';
    }

    private static function render_tabs(string $active): void
    {
        $tabs = array(
            'overview' => __('Overview', 'honeill-media-duplicate-manager'),
            'exact' => __('Exact Duplicates', 'honeill-media-duplicate-manager'),
            'similar' => __('Similar Images', 'honeill-media-duplicate-manager'),
            'thumbnails' => __('Imported Thumbnails', 'honeill-media-duplicate-manager'),
            'unused' => __('Unused Media', 'honeill-media-duplicate-manager'),
            'disk' => __('Disk Usage', 'honeill-media-duplicate-manager'),
            'log' => __('Clean-up Log', 'honeill-media-duplicate-manager'),
            'settings' => __('Settings', 'honeill-media-duplicate-manager'),
            'diagnostics' => __('Diagnostics', 'honeill-media-duplicate-manager'),
            'help' => __('Help', 'honeill-media-duplicate-manager'),
        );

        echo '<nav class="nav-tab-wrapper honeill-mdm-tabs" aria-label="' . esc_attr__('HONeill Media Duplicate Manager sections', 'honeill-media-duplicate-manager') . '">';

        foreach ($tabs as $slug => $label) {
            printf(
                '<a href="%s" class="nav-tab %s"%s>%s</a>',
                esc_url(self::admin_url($slug)),
                $active === $slug ? 'nav-tab-active' : '',
                $active === $slug ? ' aria-current="page"' : '',
                esc_html($label)
            );
        }

        echo '</nav>';
    }

    private static function render_exact_tab(): void
    {
        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Exact Duplicate Scan', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Exact duplicates are files with the same SHA-256 hash — byte-for-byte identical files. Their WordPress attachment IDs may still be used in different places, so references are repointed before anything is removed.', 'honeill-media-duplicate-manager') . '</p>';
        self::render_scan_form('honeill_mdm_scan_exact', 'exact');
        self::render_rescan_form(
            'honeill_mdm_scan_exact',
            __('Results are kept until you scan again. Start again after restoring a backup or copying this site from another one, so every file is checked afresh.', 'honeill-media-duplicate-manager'),
            __('Start the exact scan again', 'honeill-media-duplicate-manager'),
            __('Clear every stored file hash and scan all images again? Duplicate groups will be empty until the scan has run.', 'honeill-media-duplicate-manager')
        );
        echo '</section>';

        self::render_groups(self::get_exact_duplicate_groups(), 'exact');
    }

    private static function render_similar_tab(): void
    {
        $distance = self::get_visual_distance();

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Similar Image Scan', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Similar images are matched by visual hash distance. Always review these by eye before merging: different crops or edits can look alike.', 'honeill-media-duplicate-manager') . '</p>';
        self::render_scan_form('honeill_mdm_scan_visual', 'similar');

        self::render_rescan_form(
            'honeill_mdm_scan_visual',
            __('Fingerprints are kept until you scan again. Start again after restoring a backup or copying this site from another one, or if some images were fingerprinted by version 0.5 or earlier (they have no detail or colour information, which helps keep logos and icons apart).', 'honeill-media-duplicate-manager'),
            __('Start the similar scan again', 'honeill-media-duplicate-manager'),
            __('Clear every visual fingerprint and scan all images again? Duplicate groups will be empty until the scan has run.', 'honeill-media-duplicate-manager')
        );
        echo '</section>';

        $skipped_reason = self::get_key('skipped');
        if ($skipped_reason !== '') {
            self::render_skipped_list($skipped_reason);
            return;
        }

        $capped = false;
        $groups = self::get_similar_groups($distance, $capped);
        $kind = self::get_key('kind', 'all');
        self::render_kind_filter($groups, $kind);
        if ($kind !== 'all') {
            $groups = array_filter($groups, static function (array $ids) use ($kind): bool {
                return self::group_kind($ids) === $kind;
            });
        }
        self::render_groups($groups, 'similar');

        if ($capped) {
            /* translators: %d: maximum number of distinct image signatures compared per pass. */
            echo '<section class="honeill-mdm-empty"><p>' . esc_html(sprintf(__('Note: only the first %d distinct image signatures were compared this pass. Tighten "Visual match strictness" to narrow results on very large libraries.', 'honeill-media-duplicate-manager'), self::MAX_DISTINCT_HASHES)) . '</p></section>';
        }
    }

    private static function render_settings_tab(): void
    {
        $distance = self::get_visual_distance();
        $batch = self::get_batch_size();
        $deep = self::is_deep_usage();
        $delete_mode = self::get_delete_mode();
        $ignored = array_merge(array_keys(self::get_ignored_signatures()), self::get_dismissed_sets());
        $exclusions = self::get_exclusions();

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_save_settings');
        echo '<input type="hidden" name="action" value="honeill_mdm_save_settings">';

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Scanning', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row"><label for="honeill-mdm-visual-distance">' . esc_html__('Visual match strictness', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<input id="honeill-mdm-visual-distance" type="number" min="1" max="20" name="visual_distance" value="' . esc_attr((string) $distance) . '" aria-describedby="honeill-mdm-visual-distance-help">';
        echo '<p class="description" id="honeill-mdm-visual-distance-help">' . esc_html__('Lower is stricter. Start at 6. Increase only if too few similar images are found.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="honeill-mdm-batch-size">' . esc_html__('Scan batch size', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<input id="honeill-mdm-batch-size" type="number" min="10" max="300" name="batch_size" value="' . esc_attr((string) $batch) . '" aria-describedby="honeill-mdm-batch-size-help">';
        echo '<p class="description" id="honeill-mdm-batch-size-help">' . esc_html__('Images processed per request. Lower this if scans time out on large images or slow hosting.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';
        echo '<tr><th scope="row">' . esc_html__('Deep usage scan', 'honeill-media-duplicate-manager') . '</th><td>';
        echo '<label><input type="checkbox" name="deep_usage" value="1"' . checked($deep, true, false) . '> ' . esc_html__('Also scan term meta, user meta and comments when counting usage (for example category images and descriptions, author fields and photos sent with reviews). Post content, excerpts, post meta and options, including ACF fields inside repeaters, flexible content and options pages, are always counted. Slower on big sites.', 'honeill-media-duplicate-manager') . '</label>';
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="honeill-mdm-exclude-folders">' . esc_html__('Folders to leave out', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<textarea id="honeill-mdm-exclude-folders" name="exclude_folders" rows="3" cols="40" class="code" aria-describedby="honeill-mdm-exclude-help">' . esc_textarea(implode("\n", $exclusions['folders'])) . '</textarea>';
        echo '<p class="description" id="honeill-mdm-exclude-help">' . esc_html__('One folder a line, inside the uploads folder: 2019, 2019/03 or woocommerce_uploads. Attachments in these folders, of the file types below, or with the IDs below are left out of the duplicate scans, Imported Thumbnails and Unused Media, and are never merged or deleted. Saving clears the scan results of anything newly left out.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="honeill-mdm-exclude-types">' . esc_html__('File types to leave out', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<input id="honeill-mdm-exclude-types" type="text" name="exclude_types" class="regular-text code" value="' . esc_attr(implode(', ', $exclusions['types'])) . '" aria-describedby="honeill-mdm-exclude-types-help">';
        echo '<p class="description" id="honeill-mdm-exclude-types-help">' . esc_html__('File extensions with commas between them, such as gif, svg.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="honeill-mdm-exclude-ids">' . esc_html__('Attachments to leave out', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<input id="honeill-mdm-exclude-ids" type="text" name="exclude_ids" class="regular-text code" value="' . esc_attr(implode(', ', $exclusions['ids'])) . '" aria-describedby="honeill-mdm-exclude-ids-help">';
        echo '<p class="description" id="honeill-mdm-exclude-ids-help">' . esc_html__('Attachment IDs with commas between them. An image\'s ID is on its card and in its edit link.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="honeill-mdm-large-video">' . esc_html__('Point out videos larger than', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<input id="honeill-mdm-large-video" type="number" min="1" max="100000" name="large_video" value="' . esc_attr((string) self::get_large_video_mb()) . '" aria-describedby="honeill-mdm-large-video-help"> ' . esc_html__('MB', 'honeill-media-duplicate-manager');
        echo '<p class="description" id="honeill-mdm-large-video-help">' . esc_html__('On the Disk Usage tab, videos over this size get a note suggesting they are compressed or hosted elsewhere. Nothing is done to them.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';
        echo '</table>';
        echo '</section>';

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Merging', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<table class="form-table" role="presentation">';
        echo '<tr><th scope="row">' . esc_html__('When merging duplicates', 'honeill-media-duplicate-manager') . '</th><td>';
        echo '<fieldset><legend class="screen-reader-text">' . esc_html__('When merging duplicates', 'honeill-media-duplicate-manager') . '</legend>';
        echo '<label><input type="radio" name="delete_mode" value="delete"' . checked($delete_mode, 'delete', false) . '> ' . esc_html__('Repoint references, then move the duplicates to quarantine. They are deleted for good after the number of days below.', 'honeill-media-duplicate-manager') . '</label><br>';
        echo '<label><input type="radio" name="delete_mode" value="repoint"' . checked($delete_mode, 'repoint', false) . '> ' . esc_html__('Safe mode: repoint references only and leave the duplicates in the library. The default for new installs.', 'honeill-media-duplicate-manager') . '</label>';
        echo '</fieldset>';
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="honeill-mdm-quarantine-days">' . esc_html__('Keep removed files in quarantine for', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<input id="honeill-mdm-quarantine-days" type="number" min="1" max="365" name="quarantine_days" value="' . esc_attr((string) self::get_quarantine_days()) . '" aria-describedby="honeill-mdm-quarantine-days-help"> ' . esc_html__('days', 'honeill-media-duplicate-manager');
        echo '<p class="description" id="honeill-mdm-quarantine-days-help">' . esc_html__('Duplicates, unused media and imported thumbnails that are removed wait in a private folder for this long before they are deleted for good. Until then a clean-up can be undone from the Clean-up Log, in either mode. A change here applies to clean-ups from now on.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="honeill-mdm-other-hosts">' . esc_html__('Other addresses this site has had', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<textarea id="honeill-mdm-other-hosts" name="other_hosts" rows="3" cols="40" class="code" aria-describedby="honeill-mdm-other-hosts-help">' . esc_textarea(implode("\n", self::get_other_hosts())) . '</textarea>';
        echo '<p class="description" id="honeill-mdm-other-hosts-help">' . esc_html__('One a line, such as example.sg-host.com or staging.example.com: a staging or temporary address whose links are still in the content. A link to the uploads folder on one of these is then treated as this site\'s own, so a merge repoints it (keeping the address it was written with). Leave empty if the site has only ever had one address. Links to any other address are never changed, but they keep the copy they seem to point at.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';
        echo '</table>';
        echo '</section>';

        submit_button(__('Save settings', 'honeill-media-duplicate-manager'), 'primary', 'submit', true, array('id' => ''));
        echo '</form>';

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Data', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('What the plugin keeps: scan results (fingerprints in a table that HONeill Media Duplicate Guard shares, and other results beside each attachment), these settings, the Clean-up Log, the quarantine folder and the diagnostics. Deleting the plugin removes all of it, including whatever is still in quarantine (the fingerprint table stays while HONeill Media Duplicate Guard is installed).', 'honeill-media-duplicate-manager') . '</p>';
        echo '<h3>' . esc_html__('Usage statistics', 'honeill-media-duplicate-manager') . '</h3>';
        Honeill_MDM_Telemetry::render_setting();
        if (!empty($ignored)) {
            echo '<h3>' . esc_html__('Ignored groups', 'honeill-media-duplicate-manager') . '</h3>';
            /* translators: %d: number of duplicate groups currently hidden. */
            echo '<p>' . esc_html(sprintf(_n('%d group is ignored: marked "not duplicates" and hidden.', '%d groups are ignored: marked "not duplicates" and hidden.', count($ignored), 'honeill-media-duplicate-manager'), count($ignored))) . '</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::nonce_field('honeill_mdm_reset_ignored');
            echo '<input type="hidden" name="action" value="honeill_mdm_reset_ignored">';
            submit_button(__('Show ignored groups again', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
            echo '</form>';
        }
        echo '</section>';
    }

    private static function render_scan_form(string $action, string $scan): void
    {
        $counts = self::scan_counts($scan);
        $total = $counts['total'];
        $done = $counts['done'];
        $skipped = $scan === 'similar' ? array_sum(self::count_skip_reasons()) : 0;
        $remaining = max(0, $total - $done);
        $checking = self::freshness_active();
        $auto = self::get_flag('honeill_mdm_auto') && ($remaining > 0 || $checking);

        $pct = $total > 0 ? (int) floor(($done / $total) * 100) : 100;

        echo '<form class="honeill-mdm-scan-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-honeill-mdm-scan="' . esc_attr($action) . '"' . ($auto ? ' data-honeill-mdm-autosubmit="1"' : '') . '>';
        self::nonce_field($action);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        if ($auto) {
            echo '<input type="hidden" name="scan_all" value="1">';
        }

        echo '<div class="honeill-mdm-progress" aria-hidden="true"><span style="width:' . esc_attr((string) $pct) . '%"></span></div>';
        /* translators: 1: number of images indexed so far, 2: total number of images. */
        $label = __('Indexed %1$s of %2$s images', 'honeill-media-duplicate-manager');
        echo '<p><strong class="honeill-mdm-scan-count" data-label="' . esc_attr($label) . '">' . esc_html(sprintf($label, number_format_i18n(min($done, $total)), number_format_i18n($total))) . '</strong>';
        echo '</p>';
        /* translators: %s: number of images still to be scanned. */
        $remaining_label = __('Remaining: %s', 'honeill-media-duplicate-manager');
        echo '<p class="honeill-mdm-scan-remaining" data-label="' . esc_attr($remaining_label) . '">' . esc_html(sprintf($remaining_label, number_format_i18n($remaining))) . '</p>';

        if ($remaining > 0 || $checking) {
            submit_button(__('Scan next batch', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
            echo ' ';
            submit_button(__('Scan all remaining', 'honeill-media-duplicate-manager'), 'primary', 'scan_all', false, array('id' => ''));
        } else {
            echo '<p class="honeill-mdm-muted">' . esc_html__('Nothing left to scan.', 'honeill-media-duplicate-manager') . '</p>';
        }
        echo '<p class="honeill-mdm-scan-status" role="status"></p>';
        echo '</form>';
        $tab = self::RESCANS[$action][0];
        if ($remaining > 0) {
            self::render_job_start($action, $tab, __('Carry on in the background', 'honeill-media-duplicate-manager'));
        } elseif (!$checking) {
            echo '<form class="honeill-mdm-inline-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::nonce_field('honeill_mdm_recheck');
            echo '<input type="hidden" name="action" value="honeill_mdm_recheck"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
            echo '<button type="submit" class="button">' . esc_html__('Check for new or changed files', 'honeill-media-duplicate-manager') . '</button>';
            echo ' <span class="honeill-mdm-muted">' . esc_html__('New uploads are picked up, and a file whose size or date has changed since it was scanned is scanned again.', 'honeill-media-duplicate-manager') . '</span></form>';
        }

        if ($skipped > 0) {
            self::render_skip_breakdown($skipped);
        }
    }

    /**
     * "Start again", under a scan's own form: one button that clears what the scan stored and sets it
     * running from the beginning (rescan() in includes/scan.php).
     */
    private static function render_rescan_form(string $scan, string $text, string $button, string $confirm): void
    {
        echo '<form class="honeill-mdm-reset-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr($confirm) . '">';
        self::nonce_field('honeill_mdm_rescan');
        echo '<input type="hidden" name="action" value="honeill_mdm_rescan">';
        echo '<input type="hidden" name="scan" value="' . esc_attr($scan) . '">';
        echo '<p class="honeill-mdm-muted">' . esc_html($text) . '</p>';
        submit_button($button, 'secondary', 'submit', false, array('id' => ''));
        echo '</form>';
    }

    /** @return array<string,string> */
    private static function skip_reason_labels(): array
    {
        return array(
            'missing' => __('File missing on disk', 'honeill-media-duplicate-manager'),
            'unsupported' => __('File type not supported (for example SVG)', 'honeill-media-duplicate-manager'),
            'toolarge' => __('Too large to open on this server', 'honeill-media-duplicate-manager'),
            'memory' => __('Ran out of memory or time while opening', 'honeill-media-duplicate-manager'),
            'corrupt' => __('Could not be read (damaged, or a format this server can\'t open)', 'honeill-media-duplicate-manager'),
            'unknown' => __('Skipped by an earlier version (reason not recorded)', 'honeill-media-duplicate-manager'),
        );
    }

    /** @return array<string,int> reason => count */
    private static function count_skip_reasons(): array
    {
        global $wpdb;

        if (!Honeill_MDM_Fingerprints::ready()) {
            return array();
        }
        $table = Honeill_MDM_Fingerprints::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- live tally for the scan panel; the shared table is named from the site prefix and the exclusions are escaped in exclusion_sql().
        $rows = $wpdb->get_results("SELECT f.visual_skipped AS reason, COUNT(*) AS total FROM {$table} f INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' AND p.post_status = 'inherit' WHERE f.visual_skipped <> ''" . self::exclusion_sql() . ' GROUP BY f.visual_skipped');

        $counts = array();
        $labels = self::skip_reason_labels();
        foreach ($rows as $row) {
            $reason = isset($labels[(string) $row->reason]) ? (string) $row->reason : 'unknown';
            $counts[$reason] = ($counts[$reason] ?? 0) + (int) $row->total;
        }
        arsort($counts);

        return $counts;
    }

    private static function render_skip_breakdown(int $skipped): void
    {
        $labels = self::skip_reason_labels();

        echo '<div class="honeill-mdm-skips">';
        /* translators: %d: number of images that could not be fingerprinted. */
        echo '<p><strong>' . esc_html(sprintf(_n('%d image could not be fingerprinted:', '%d images could not be fingerprinted:', $skipped, 'honeill-media-duplicate-manager'), $skipped)) . '</strong></p><ul>';
        foreach (self::count_skip_reasons() as $reason => $count) {
            $url = self::admin_url('similar', array('skipped' => $reason));
            echo '<li><a href="' . esc_url($url) . '">' . esc_html($labels[$reason]) . '</a>: ' . esc_html(number_format_i18n($count)) . '</li>';
        }
        echo '</ul>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_retry_skipped');
        echo '<input type="hidden" name="action" value="honeill_mdm_retry_skipped">';
        submit_button(__('Retry all skipped images', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
        echo '</form></div>';
    }

    /** The images skipped for one reason, so they can be checked by hand. */
    private static function render_skipped_list(string $reason): void
    {
        global $wpdb;

        $labels = self::skip_reason_labels();
        if (!isset($labels[$reason])) {
            return;
        }

        $per_page = 50;
        $page = max(1, self::get_int('paged') ?: 1);
        $known = array_diff(array_keys($labels), array('unknown'));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Admin listing; the IN() placeholders are generated from a fixed list.
        if ($reason === 'unknown') {
            $in = implode(',', array_fill(0, count($known), '%s'));
            $where = $wpdb->prepare("f.visual_skipped <> '' AND f.visual_skipped NOT IN ($in)", $known);
        } else {
            $where = $wpdb->prepare('f.visual_skipped = %s', $reason);
        }
        $from = Honeill_MDM_Fingerprints::table() . " f INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' AND p.post_status = 'inherit'";
        $where .= str_replace('%', '%%', self::exclusion_sql());
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$from} WHERE " . str_replace('%%', '%', $where)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
        $ids = array_map('absint', $wpdb->get_col($wpdb->prepare("SELECT f.attachment_id FROM {$from} WHERE {$where} ORDER BY f.attachment_id ASC LIMIT %d OFFSET %d", $per_page, ($page - 1) * $per_page)));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        echo '<section class="honeill-mdm-panel">';
        echo '<p><a href="' . esc_url(self::admin_url('similar')) . '">&larr; ' . esc_html__('Back to similar images', 'honeill-media-duplicate-manager') . '</a></p>';
        /* translators: 1: reason images were skipped, 2: number of images. */
        echo '<h2>' . esc_html(sprintf(__('Skipped: %1$s (%2$s)', 'honeill-media-duplicate-manager'), $labels[$reason], number_format_i18n($total))) . '</h2>';

        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Skipped images', 'honeill-media-duplicate-manager') . '"><table class="widefat striped"><thead><tr>';
        foreach (array(__('ID', 'honeill-media-duplicate-manager'), __('File', 'honeill-media-duplicate-manager'), __('Type', 'honeill-media-duplicate-manager'), __('Dimensions', 'honeill-media-duplicate-manager'), __('File size', 'honeill-media-duplicate-manager')) as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($ids as $id) {
            $file = (string) get_attached_file($id);
            $details = self::image_details($id);
            $edit = get_edit_post_link($id);
            echo '<tr><td>' . ($edit ? '<a href="' . esc_url($edit) . '">' . esc_html((string) $id) . '</a>' : esc_html((string) $id)) . '</td>';
            echo '<td><code>' . esc_html($file !== '' ? wp_basename($file) : '—') . '</code></td>';
            echo '<td>' . esc_html($details['type']) . '</td>';
            echo '<td>' . esc_html($details['dimensions']) . '</td>';
            echo '<td>' . esc_html($file !== '' && is_readable($file) ? size_format((int) filesize($file)) : '—') . '</td></tr>';
        }
        echo '</tbody></table></div>';

        $pages = (int) ceil($total / $per_page);
        if ($pages > 1) {
            $links = paginate_links(array(
                'base' => add_query_arg('paged', '%#%', self::admin_url('similar', array('skipped' => $reason))),
                'format' => '',
                'current' => $page,
                'total' => $pages,
            ));
            echo '<nav class="honeill-mdm-pagination">' . wp_kses_post((string) $links) . '</nav>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_retry_skipped');
        echo '<input type="hidden" name="action" value="honeill_mdm_retry_skipped">';
        echo '<input type="hidden" name="reason" value="' . esc_attr($reason) . '">';
        submit_button(__('Retry these images', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
        echo '</form></section>';
    }

    /** Type and pixel dimensions, from the attachment's metadata or, failing that, the file itself. */
    private static function image_details(int $id): array
    {
        $meta = wp_get_attachment_metadata($id);
        $width = isset($meta['width']) ? (int) $meta['width'] : 0;
        $height = isset($meta['height']) ? (int) $meta['height'] : 0;

        if (!$width || !$height) {
            $file = (string) get_attached_file($id);
            $dims = $file !== '' && is_readable($file) ? @getimagesize($file) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable files just show no dimensions
            if (is_array($dims)) {
                $width = (int) $dims[0];
                $height = (int) $dims[1];
            }
        }

        $mime = (string) get_post_mime_type($id);

        return array(
            'width' => $width,
            'height' => $height,
            'dimensions' => $width && $height ? $width . ' × ' . $height : '—',
            'type' => $mime !== '' ? strtoupper((string) preg_replace('#^image/#', '', $mime)) : '—',
        );
    }

    public static function retry_skipped(): void
    {
        self::verify_action('honeill_mdm_retry_skipped');
        global $wpdb;

        $reason = self::post_key('reason');
        if (Honeill_MDM_Fingerprints::ready()) {
            $table = Honeill_MDM_Fingerprints::table();
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared table, named from the site prefix; values are prepared.
            if ($reason !== '' && isset(self::skip_reason_labels()[$reason])) {
                // Versions before 0.6 stored "1" instead of a reason.
                $wpdb->query($wpdb->prepare("UPDATE {$table} SET visual_skipped = '' WHERE visual_skipped = %s", $reason === 'unknown' ? '1' : $reason));
            } else {
                $wpdb->query("UPDATE {$table} SET visual_skipped = '' WHERE visual_skipped <> ''");
            }
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        }

        wp_safe_redirect(self::admin_url('similar', array('honeill_mdm_notice' => 'skips_cleared')));
        exit;
    }
}
