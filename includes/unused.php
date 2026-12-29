<?php
/**
 * The Unused tab: media that nothing on the site uses, and deleting it.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Unused
{
    private static function render_unused_tab(): void
    {
        global $wpdb;

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Unused media', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Attachments that no post, page, field or setting refers to, found with the same checks a merge uses to repoint references: post content and excerpts (including resized copies), all post meta (including ACF fields in repeaters, flexible content and options pages), options, term descriptions, term and user meta, and comments with their fields.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<p class="honeill-mdm-card__warning">' . esc_html__('"Unused" means no reference was found, not that it is safe to delete. Images can also be used by theme files, CSS, custom database tables, other websites or emails, and some page builders store images in ways that can\'t be checked. Look through the list before deleting anything.', 'honeill-media-duplicate-manager') . '</p>';
        /* translators: 1: attachments checked, 2: total attachments. */
        $complete = self::render_survey_form('honeill_mdm_scan_usage', self::USAGE_META, __('Usage checked for %1$s of %2$s attachments', 'honeill-media-duplicate-manager'), __('Check next batch', 'honeill-media-duplicate-manager'), __('Check all remaining', 'honeill-media-duplicate-manager'));

        self::render_rescan_form(
            'honeill_mdm_scan_usage',
            __('Usage counts are kept until you check again, and refreshed for images you merge or delete here. After editing a lot of content, restoring a backup or copying this site from another one, start again.', 'honeill-media-duplicate-manager'),
            __('Check usage again from the start', 'honeill-media-duplicate-manager'),
            __('Forget every stored usage count and check all attachments again?', 'honeill-media-duplicate-manager')
        );
        echo '</section>';

        $per_page = 50;
        $page = max(1, self::get_int('paged') ?: 1);

        $filters = self::get_filters();
        $filter_args = self::filter_args($filters);
        $where = str_replace('%', '%%', self::exclusion_sql('u.post_id'));
        $params = array(self::BYTES_META, self::USAGE_META);
        $named = array();
        if ($filters['s'] !== '') {
            $named[] = "SUBSTRING_INDEX(ff.meta_value, '/', -1) LIKE %s";
            $params[] = '%' . $wpdb->esc_like($filters['s']) . '%';
        }
        if ($filters['folder'] !== '') {
            $named[] = 'ff.meta_value LIKE %s';
            $params[] = $wpdb->esc_like($filters['folder'] . '/') . '%';
        }
        if ($filters['type'] !== '') {
            $named[] = 'ff.meta_value LIKE %s';
            $params[] = '%' . $wpdb->esc_like('.' . $filters['type']);
        }
        if ($named) {
            $where .= " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} ff WHERE ff.post_id = u.post_id AND ff.meta_key = '_wp_attached_file' AND " . implode(' AND ', $named) . ')';
        }
        if ($filters['min'] > 0) {
            $where .= ' AND CAST(b.meta_value AS UNSIGNED) >= %d';
            $params[] = (int) $filters['min'] * MB_IN_BYTES;
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Admin listing over this plugin's scan results; $where is fixed fragments with a placeholder for every value, and the exclusions are escaped in exclusion_sql().
        $summary = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CAST(b.meta_value AS UNSIGNED)), 0) AS bytes, COUNT(*) - COUNT(b.meta_id) AS unmeasured
            FROM {$wpdb->postmeta} u LEFT JOIN {$wpdb->postmeta} b ON b.post_id = u.post_id AND b.meta_key = %s
            WHERE u.meta_key = %s AND u.meta_value = '0'" . $where,
            $params
        ));
        $ids = array_map('absint', $wpdb->get_col($wpdb->prepare(
            "SELECT u.post_id FROM {$wpdb->postmeta} u
            LEFT JOIN {$wpdb->postmeta} b ON b.post_id = u.post_id AND b.meta_key = %s
            WHERE u.meta_key = %s AND u.meta_value = '0'" . $where . "
            ORDER BY CAST(b.meta_value AS UNSIGNED) DESC, u.post_id ASC LIMIT %d OFFSET %d",
            array_merge($params, array($per_page, ($page - 1) * $per_page))
        )));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $total = $summary ? (int) $summary->total : 0;
        if ($total > 0 || $filter_args) {
            self::render_filter_form('unused', $filters, false);
        }
        if ($total === 0 && $filter_args) {
            echo '<section class="honeill-mdm-empty"><p>' . esc_html__('Nothing matches the filters.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        if ($total === 0) {
            echo '<section class="honeill-mdm-empty"><p>' . esc_html($complete ? __('No unused attachments found.', 'honeill-media-duplicate-manager') : __('Run the usage check above to find unused attachments.', 'honeill-media-duplicate-manager')) . '</p></section>';
            return;
        }

        // What hasn't been measured yet isn't in the total. The ones on this page are measured to be listed, so they count too.
        $bytes = (int) $summary->bytes;
        $unmeasured = (int) $summary->unmeasured;
        foreach ($ids as $id) {
            if (get_post_meta($id, self::BYTES_META, true) === '') {
                $bytes += self::own_bytes($id);
                $unmeasured--;
            }
        }
        $space = size_format($bytes, 1) ?: '0 B';
        if ($unmeasured > 0) {
            /* translators: %s: disk space, such as "3.2 MB". */
            $space = sprintf(__('at least %s', 'honeill-media-duplicate-manager'), $space);
        }
        echo '<section class="honeill-mdm-panel">';
        /* translators: 1: number of attachments, 2: disk space they use. */
        echo '<h2>' . esc_html(sprintf(_n('%1$s unused attachment, using %2$s', '%1$s unused attachments, using %2$s', $total, 'honeill-media-duplicate-manager'), number_format_i18n($total), $space)) . '</h2>';
        if (!$complete) {
            echo '<p class="honeill-mdm-muted">' . esc_html__('The usage check hasn\'t finished, so there may be more.', 'honeill-media-duplicate-manager') . '</p>';
        }

        $can_delete = self::get_delete_mode() === 'delete';
        echo '<form class="honeill-mdm-unused-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-ajax-action="honeill_mdm_delete_unused">';
        self::nonce_field('honeill_mdm_delete_unused');
        echo '<input type="hidden" name="action" value="honeill_mdm_delete_unused">';
        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('Unused media', 'honeill-media-duplicate-manager') . '"><table class="widefat striped"><thead><tr>';
        echo '<td class="check-column">' . ($can_delete ? '<input type="checkbox" class="honeill-mdm-unused-all" aria-label="' . esc_attr__('Select all on this page', 'honeill-media-duplicate-manager') . '">' : '') . '</td>';
        foreach (array(__('Image', 'honeill-media-duplicate-manager'), __('File', 'honeill-media-duplicate-manager'), __('Space', 'honeill-media-duplicate-manager'), __('Uploaded', 'honeill-media-duplicate-manager'), __('Uploaded to', 'honeill-media-duplicate-manager')) as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($ids as $id) {
            $file = (string) get_attached_file($id);
            $parent = (int) wp_get_post_parent_id($id);
            $edit = get_edit_post_link($id);
            echo '<tr>';
            echo '<th scope="row" class="check-column">' . ($can_delete ? '<input type="checkbox" name="ids[]" value="' . esc_attr((string) $id) . '" aria-label="' . esc_attr(sprintf(/* translators: %s: file name. */ __('Select %s', 'honeill-media-duplicate-manager'), wp_basename($file))) . '">' : '') . '</th>';
            echo '<td class="honeill-mdm-unused__thumb">' . wp_get_attachment_image($id, array(60, 60), true, array('loading' => 'lazy')) . '</td>';
            echo '<td>' . ($edit ? '<a href="' . esc_url($edit) . '">' . esc_html(wp_basename($file)) . '</a>' : esc_html(wp_basename($file))) . '</td>';
            echo '<td>' . esc_html(size_format(self::stored_bytes($id), 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html((string) get_the_date('', $id)) . '</td>';
            echo '<td>' . ($parent ? '<a href="' . esc_url((string) get_edit_post_link($parent)) . '">' . esc_html(get_the_title($parent) ?: '#' . $parent) . '</a>' : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';

        if ($can_delete) {
            echo '<p class="honeill-mdm-actions">';
            submit_button(__('Delete selected', 'honeill-media-duplicate-manager'), 'delete', 'submit', false, array('id' => ''));
            echo ' <span class="honeill-mdm-muted">' . esc_html__('Each one is checked again just before it goes, and skipped if a reference has appeared.', 'honeill-media-duplicate-manager') . ' ' . esc_html(self::quarantine_note()) . '</span></p>';
        } else {
            echo '<p class="honeill-mdm-muted">' . esc_html__('Safe mode is on (Settings), so nothing can be deleted from here.', 'honeill-media-duplicate-manager') . '</p>';
        }
        echo '</form>';

        $pages = (int) ceil($total / $per_page);
        self::render_pagination('unused', $page, $pages, $filter_args);
        echo '</section>';
    }

    /**
     * Move attachments the usage check found unused to quarantine, after checking each one again right
     * now. Each gets a log entry of its own, so any one of them can be put back by itself.
     *
     * @param int[] $ids
     * @return array{deleted:int[],kept:int,failed:int,freed:int,busy?:bool} "freed" is the bytes moved to quarantine.
     */
    private static function delete_unused(array $ids): array
    {
        $result = array('deleted' => array(), 'kept' => 0, 'failed' => 0, 'freed' => 0);
        if (self::get_delete_mode() !== 'delete') {
            return $result;
        }
        // Before anything is counted: a merge that is at work can be moving references to one of these.
        if (!self::take_turn()) {
            return array('failed' => count($ids), 'busy' => true) + $result;
        }

        $ids = array_values(array_filter(array_unique(array_map('absint', $ids)), static function (int $id): bool {
            return get_post_type($id) === 'attachment' && get_post_status($id) !== 'trash' && (string) get_post_meta($id, self::USAGE_META, true) === '0' && !self::is_excluded($id);
        }));
        // Checked again right now, all in one read of the site.
        $check = self::new_usage_pass($ids, true);
        $check['counts'] = array_replace($check['counts'], self::count_usage_batch($ids));

        foreach ($ids as $id) {
            $usage = self::uses_now($check, $id);
            if ($usage > 0) {
                update_post_meta($id, self::USAGE_META, $usage);
                $result['kept']++;
                continue;
            }

            $name = wp_basename((string) get_post_meta($id, '_wp_attached_file', true));
            $entry = self::open_entry('unused', 0, $name !== '' ? $name : '#' . $id);
            // If another attachment points at the same file, removable_files() gives none and only this record goes.
            $files = array_values(array_filter(self::removable_files($id), 'is_file'));
            $bytes = $entry ? self::quarantine_attachment($entry, $id, $files) : -1;
            if ($bytes < 0) {
                if ($entry) {
                    self::discard_if_empty($entry);
                }
                $result['failed']++;
                continue;
            }
            self::bump_entry($entry, 1, count($files), 0, $bytes);
            $result['freed'] += $bytes;
            $result['deleted'][] = $id;
        }

        self::end_turn();
        self::note_cleanup($result['freed'], 'unused', count($result['deleted']));
        return $result;
    }

    /** @param array{deleted:int[],kept:int,failed:int,freed:int,busy?:bool} $result */
    private static function delete_unused_message(array $result): string
    {
        if (!empty($result['busy'])) {
            return self::turn_text();
        }
        $n = count($result['deleted']);
        /* translators: 1: number of attachments, 2: the disk space they use. */
        $text = sprintf(_n('%1$d unused attachment was moved to quarantine (%2$s).', '%1$d unused attachments were moved to quarantine (%2$s).', $n, 'honeill-media-duplicate-manager'), $n, size_format($result['freed'], 1) ?: '0 B');
        if ($n > 0) {
            $text .= ' ' . self::quarantine_note();
        }
        if ($result['kept'] > 0) {
            /* translators: %d: number of attachments kept. */
            $text .= ' ' . sprintf(_n('%d was kept because a reference to it was found.', '%d were kept because references to them were found.', $result['kept'], 'honeill-media-duplicate-manager'), $result['kept']);
        }
        if ($result['failed'] > 0) {
            /* translators: %d: number of attachments left where they are. */
            $text .= ' ' . sprintf(_n('%d couldn\'t be moved to quarantine and was left where it is: see the Diagnostics tab.', '%d couldn\'t be moved to quarantine and were left where they are: see the Diagnostics tab.', $result['failed'], 'honeill-media-duplicate-manager'), $result['failed']);
        }
        return $text;
    }

    /** Deletes what was ticked. The page is loaded again afterwards, because the list, its totals and the last clean-up have changed: the message waits for it. */
    private static function delete_ticked(): void
    {
        self::start_run(true);
        $result = self::delete_unused(self::post_int_array('ids'));
        set_transient('honeill_mdm_message_' . get_current_user_id(), array('type' => $result['kept'] || $result['failed'] ? 'warning' : 'success', 'text' => self::delete_unused_message($result)), MINUTE_IN_SECONDS);
    }

    public static function delete_unused_action(): void
    {
        self::verify_action('honeill_mdm_delete_unused');
        self::delete_ticked();

        wp_safe_redirect(self::admin_url('unused', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    public static function ajax_delete_unused(): void
    {
        self::verify_ajax('honeill_mdm_delete_unused');
        self::delete_ticked();
        wp_send_json_success();
    }
}
