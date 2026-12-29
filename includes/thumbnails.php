<?php
/**
 * Imported thumbnails: sizes of an image that an import registered as media items of their own. Finding
 * their families, the Thumbnails tab, and folding them back into the original.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Thumbnails
{
    /**
     * Image attachments that look like a generated size by name and haven't been checked yet.
     *
     * @return int[]
     */
    private static function get_unchecked_variant_candidates(int $limit): array
    {
        global $wpdb;

        $sql = "SELECT p.ID FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
            WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND f.meta_value REGEXP %s
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} v WHERE v.post_id = p.ID AND v.meta_key = %s)" . str_replace('%', '%%', self::exclusion_sql()) . '
            ORDER BY p.ID ASC LIMIT %d';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Batched scan query; the exclusions are cut down when saved and escaped in exclusion_sql().
        return array_map('absint', $wpdb->get_col($wpdb->prepare($sql, 'image/%', self::SIZE_SUFFIX_REGEXP, self::VARIANT_META, $limit)));
    }

    private static function count_variant_candidates(): int
    {
        global $wpdb;

        $sql = "SELECT COUNT(*) FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
            WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND f.meta_value REGEXP %s" . str_replace('%', '%%', self::exclusion_sql());

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Live count for scan progress; the exclusions are cut down when saved and escaped in exclusion_sql().
        return (int) $wpdb->get_var($wpdb->prepare($sql, 'image/%', self::SIZE_SUFFIX_REGEXP));
    }

    public static function scan_thumbnails(): void
    {
        self::verify_action('honeill_mdm_scan_thumbnails');
        self::thumbnails_step(self::SCAN_TIME_BUDGET);

        $remaining = self::count_variant_candidates() - self::count_meta_rows(self::VARIANT_META);
        $args = array('honeill_mdm_notice' => $remaining > 0 ? 'thumbs_batch' : 'scan_complete');
        if ($remaining > 0 && self::post_flag('scan_all')) {
            $args['honeill_mdm_auto'] = 1;
        }
        wp_safe_redirect(self::admin_url('thumbnails', $args));
        exit;
    }

    /** One time-boxed slice of the imported-thumbnail check. @return int Attachments finished. */
    private static function thumbnails_step(float $budget): int
    {
        $deadline = microtime(true) + $budget;
        $finished = 0;
        while (microtime(true) < $deadline) {
            $ids = self::get_unchecked_variant_candidates(self::get_batch_size() * 4);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $parent = self::find_variant_parent($id);
                update_post_meta($id, self::VARIANT_META, $parent);
                if ($parent !== 'none') {
                    $file = (string) get_attached_file($id);
                    update_post_meta($id, self::BYTES_META, $file !== '' && is_readable($file) ? (int) filesize($file) : 0);
                }
                $finished++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }
        return $finished;
    }

    /**
     * Whether an attachment is an imported thumbnail: its file is named "-{W}x{H}" (or "-1-{W}x{H}"),
     * it has no metadata of its own, and the original (the same name without the size, in the same
     * folder) exists. Returns the original's attachment ID, "file:{path}" when only the original file
     * exists, or "none". Where media are translated the original's record has to be in the same language:
     * a gallery shows no others.
     */
    private static function find_variant_parent(int $id): string
    {
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        $base_names = self::variant_base_names(wp_basename($relative));
        if (!$base_names) {
            return 'none';
        }

        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta) && !empty($meta['width'])) {
            return 'none'; // it has metadata: a real upload that happens to be named like a size
        }

        $dir = dirname($relative);
        $dir = $dir === '.' ? '' : $dir . '/';
        $uploads = wp_get_upload_dir();

        foreach ($base_names as $base) {
            $parent = self::attachment_id_for_file($dir . $base, $id);
            if ($parent > 0) {
                $parent = self::in_language_of($id, $parent);
                return $parent ? (string) $parent : 'none';
            }
        }
        foreach ($base_names as $base) {
            if (file_exists(trailingslashit($uploads['basedir']) . $dir . $base)) {
                return 'file:' . $dir . $base;
            }
        }

        return 'none';
    }

    /** $parent, or another record of the same file, in the language of $id: $parent itself on most sites, 0 when there is none. */
    private static function in_language_of(int $id, int $parent): int
    {
        $language = Honeill_MDM_Fingerprints::language($id);
        $twins = self::file_twins() ?? array();
        foreach (array_merge(array($parent), isset($twins[$parent]) ? array_keys($twins, $twins[$parent], true) : array()) as $record) {
            if (Honeill_MDM_Fingerprints::language($record) === $language) {
                return $record;
            }
        }

        return 0;
    }

    /**
     * Possible originals for a size-suffixed filename, most likely first:
     * "photo-1-300x200.jpg" → photo-1.jpg, photo-1-scaled.jpg, photo.jpg, photo-scaled.jpg.
     *
     * @return string[]
     */
    private static function variant_base_names(string $basename): array
    {
        if (!preg_match('/^(.+)-(\d+)x(\d+)\.([a-z0-9]+)$/i', $basename, $m)) {
            return array();
        }

        $stems = array($m[1]);
        if (preg_match('/^(.+)-\d{1,3}$/', $m[1], $n)) { // WordPress's "-1", "-2" for repeated names, not years
            $stems[] = $n[1];
        }

        $names = array();
        foreach ($stems as $stem) {
            $names[] = $stem . '.' . $m[4];
            $names[] = $stem . '-scaled.' . $m[4];
        }
        return $names;
    }

    /** The attachment (other than $not_id) whose own file this is: 0 for none, -1 when the database couldn't be asked. */
    private static function attachment_id_for_file(string $relative, int $not_id = 0): int
    {
        global $wpdb;

        // MIN() rather than ORDER BY ... LIMIT 1: with the sort, MySQL walks the post_id index over the whole table
        // (half a second a lookup on a large site); without it, it reads only the attachments' rows by meta_key.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed lookup during a batched scan.
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT MIN(post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d",
            $relative,
            $not_id
        ));

        return $wpdb->last_error === '' ? $id : -1;
    }

    /**
     * Families of imported thumbnails, keyed by parent: an attachment ID, or "file:{path}".
     *
     * @return array<string,int[]>
     */
    private static function get_variant_families(): array
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregation over this plugin's scan results.
        $wpdb->query('SET SESSION group_concat_max_len = 1000000');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_value AS parent, GROUP_CONCAT(post_id ORDER BY post_id) AS ids, COUNT(*) AS total
            FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> 'none'
            GROUP BY meta_value ORDER BY total DESC, MIN(post_id) ASC",
            self::VARIANT_META
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $families = array();
        foreach ($rows as $row) {
            $families[(string) $row->parent] = array_map('absint', explode(',', $row->ids));
        }
        return $families;
    }

    /** @return array{count:int,bytes:int} */
    private static function variant_totals(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Summary over this plugin's scan results.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CAST(b.meta_value AS UNSIGNED)), 0) AS bytes
            FROM {$wpdb->postmeta} v
            LEFT JOIN {$wpdb->postmeta} b ON b.post_id = v.post_id AND b.meta_key = %s
            WHERE v.meta_key = %s AND v.meta_value <> 'none'",
            self::BYTES_META,
            self::VARIANT_META
        ));

        return array('count' => $row ? (int) $row->total : 0, 'bytes' => $row ? (int) $row->bytes : 0);
    }

    private static function render_thumbnails_tab(): void
    {
        $total = self::count_variant_candidates();
        $done = self::count_meta_rows(self::VARIANT_META);
        $remaining = max(0, $total - $done);
        $auto = self::get_flag('honeill_mdm_auto') && $remaining > 0;
        $pct = $total > 0 ? (int) floor(min($done, $total) / $total * 100) : 100;

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Imported thumbnails', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Some imports and migrations add every resized copy of an image to the media library as an attachment of its own (for example photo-300x200.jpg next to photo.jpg). They have no image details of their own, so they clutter the library and are skipped by the other scans. Here they are grouped under their original.', 'honeill-media-duplicate-manager') . '</p>';

        echo '<form class="honeill-mdm-scan-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-honeill-mdm-scan="honeill_mdm_scan_thumbnails"' . ($auto ? ' data-honeill-mdm-autosubmit="1"' : '') . '>';
        self::nonce_field('honeill_mdm_scan_thumbnails');
        echo '<input type="hidden" name="action" value="honeill_mdm_scan_thumbnails">';
        if ($auto) {
            echo '<input type="hidden" name="scan_all" value="1">';
        }
        echo '<div class="honeill-mdm-progress" aria-hidden="true"><span style="width:' . esc_attr((string) $pct) . '%"></span></div>';
        /* translators: 1: attachments checked so far, 2: attachments named like a resized copy. */
        $label = __('Checked %1$s of %2$s attachments named like a resized copy', 'honeill-media-duplicate-manager');
        echo '<p><strong class="honeill-mdm-scan-count" data-label="' . esc_attr($label) . '">' . esc_html(sprintf($label, number_format_i18n(min($done, $total)), number_format_i18n($total))) . '</strong></p>';
        if ($remaining > 0) {
            submit_button(__('Check next batch', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
            echo ' ';
            submit_button(__('Check all remaining', 'honeill-media-duplicate-manager'), 'primary', 'scan_all', false, array('id' => ''));
        }
        echo '<p class="honeill-mdm-scan-status" role="status"></p>';
        echo '</form>';
        if ($remaining > 0) {
            self::render_job_start('honeill_mdm_scan_thumbnails', 'thumbnails', __('Carry on in the background', 'honeill-media-duplicate-manager'));
        }

        $totals = self::variant_totals();
        if ($totals['count'] > 0) {
            /* translators: 1: number of attachments, 2: disk space they use (e.g. "2.1 GB"). */
            echo '<p class="honeill-mdm-scale"><strong>' . esc_html(sprintf(_n('%1$s attachment looks like an imported thumbnail, using %2$s.', '%1$s attachments look like imported thumbnails, using %2$s.', $totals['count'], 'honeill-media-duplicate-manager'), number_format_i18n($totals['count']), size_format($totals['bytes'], 1) ?: '0 B')) . '</strong></p>';
        }
        self::render_rescan_form(
            'honeill_mdm_scan_thumbnails',
            __('Results are kept until you check again. Start again after restoring a backup or copying this site from another one.', 'honeill-media-duplicate-manager'),
            __('Check for imported thumbnails again', 'honeill-media-duplicate-manager'),
            __('Forget which attachments were found to be imported thumbnails and check them all again?', 'honeill-media-duplicate-manager')
        );
        echo '</section>';

        $families = self::get_variant_families();
        if (empty($families)) {
            echo '<section class="honeill-mdm-empty"><p>' . esc_html($done > 0 ? __('No imported thumbnails found.', 'honeill-media-duplicate-manager') : __('Run the check above to look for imported thumbnails.', 'honeill-media-duplicate-manager')) . '</p></section>';
            return;
        }

        $filters = self::get_filters();
        $filter_args = self::filter_args($filters);
        self::render_filter_form('thumbnails', $filters, false);
        if ($filter_args) {
            $families = self::filter_groups($families, $filters);
            if (empty($families)) {
                echo '<section class="honeill-mdm-empty"><p>' . esc_html__('Nothing matches the filters.', 'honeill-media-duplicate-manager') . '</p></section>';
                return;
            }
        } else {
            self::render_thumbnails_bulk_bar(count($families));
        }

        $count = count($families);
        $pages = (int) ceil($count / self::GROUPS_PER_PAGE);
        $page = max(1, min($pages, self::get_int('paged') ?: 1));
        self::render_pagination('thumbnails', $page, $pages, $filter_args);

        foreach (array_slice($families, ($page - 1) * self::GROUPS_PER_PAGE, self::GROUPS_PER_PAGE, true) as $parent => $ids) {
            self::render_variant_family((string) $parent, $ids);
        }

        self::render_pagination('thumbnails', $page, $pages, $filter_args);
    }

    private static function render_thumbnails_bulk_bar(int $families): void
    {
        echo '<div class="honeill-mdm-bulk honeill-mdm-thumbs-bulk" data-nonce="' . esc_attr(wp_create_nonce('honeill_mdm_thumbnails')) . '">';
        /* translators: %d: number of families of imported thumbnails. */
        echo '<p class="honeill-mdm-bulk__intro"><span class="honeill-mdm-as-loaded">' . esc_html(sprintf(_n('%d original with imported thumbnails.', '%d originals with imported thumbnails.', $families, 'honeill-media-duplicate-manager'), $families)) . ' </span>' . esc_html__('Regenerate missing image details first, then delete the thumbnail records.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<button type="button" class="button honeill-mdm-thumbs-all" data-task="regenerate">' . esc_html__('Regenerate missing image details for every original', 'honeill-media-duplicate-manager') . '</button>';
        echo '<button type="button" class="button honeill-mdm-thumbs-all" data-task="keep">' . esc_html__('Delete every thumbnail record, keep the files', 'honeill-media-duplicate-manager') . '</button>';
        if (self::get_delete_mode() === 'delete') {
            echo '<button type="button" class="button honeill-mdm-thumbs-all" data-task="delete">' . esc_html__('Delete every thumbnail record and the files nothing needs', 'honeill-media-duplicate-manager') . '</button>';
        }
        echo '<p class="honeill-mdm-bulk__status" role="status" aria-live="polite"></p>';
        echo '</div>';
    }

    /** @param int[] $ids */
    private static function render_variant_family(string $parent, array $ids): void
    {
        $parent_id = ctype_digit($parent) ? (int) $parent : 0;
        $parent_file = $parent_id ? (string) get_attached_file($parent_id) : '';
        $parent_meta = $parent_id ? wp_get_attachment_metadata($parent_id) : array();
        $needs_meta = $parent_id && (!is_array($parent_meta) || empty($parent_meta['width']));
        $heading_id = 'honeill-mdm-family-' . md5($parent);
        $bytes = 0;
        foreach ($ids as $id) {
            $bytes += (int) get_post_meta($id, self::BYTES_META, true);
        }

        echo '<section class="honeill-mdm-group honeill-mdm-family" aria-labelledby="' . esc_attr($heading_id) . '" data-parent="' . esc_attr($parent) . '">';
        echo '<div class="honeill-mdm-group__header"><div>';
        if ($parent_id) {
            /* translators: %s: file name of the original image. */
            echo '<h2 id="' . esc_attr($heading_id) . '">' . esc_html(sprintf(__('Original: %s', 'honeill-media-duplicate-manager'), wp_basename($parent_file))) . '</h2>';
        } else {
            /* translators: %s: file name of the original image. */
            echo '<h2 id="' . esc_attr($heading_id) . '">' . esc_html(sprintf(__('Original file (not in the media library): %s', 'honeill-media-duplicate-manager'), wp_basename(substr($parent, 5)))) . '</h2>';
        }
        /* translators: 1: number of thumbnail records, 2: disk space they use. */
        echo '<p class="honeill-mdm-muted">' . esc_html(sprintf(_n('%1$d thumbnail record, using %2$s.', '%1$d thumbnail records, using %2$s.', count($ids), 'honeill-media-duplicate-manager'), count($ids), size_format($bytes, 1) ?: '0 B')) . '</p>';
        echo '</div>';
        /* translators: %d: number of images in this family. */
        echo '<span class="honeill-mdm-badge">' . esc_html(sprintf(_n('%d record', '%d records', count($ids), 'honeill-media-duplicate-manager'), count($ids))) . '</span>';
        echo '</div>';

        echo '<div class="honeill-mdm-family__body">';
        if ($parent_id) {
            echo '<div class="honeill-mdm-family__parent">' . wp_get_attachment_image($parent_id, 'thumbnail', false, array('loading' => 'lazy')) . '</div>';
        }
        echo '<ul class="honeill-mdm-family__list">';
        foreach (array_slice($ids, 0, 30) as $id) {
            $file = (string) get_attached_file($id);
            echo '<li><code>' . esc_html(wp_basename($file)) . '</code> <span class="honeill-mdm-muted">#' . esc_html((string) $id) . '</span></li>';
        }
        if (count($ids) > 30) {
            /* translators: %d: number of further records not listed. */
            echo '<li class="honeill-mdm-muted">' . esc_html(sprintf(__('…and %d more', 'honeill-media-duplicate-manager'), count($ids) - 30)) . '</li>';
        }
        echo '</ul></div>';

        if ($needs_meta) {
            echo '<p class="honeill-mdm-card__warning">' . esc_html__('The original has no image details (metadata), so WordPress can\'t make or list its resized copies. Regenerate them before deleting these records.', 'honeill-media-duplicate-manager') . '</p>';
        }

        echo '<div class="honeill-mdm-actions">';
        if ($needs_meta) {
            self::render_family_action($parent, 'regenerate', __('Regenerate the original\'s image details', 'honeill-media-duplicate-manager'), 'secondary');
        }
        if ($parent_id) {
            self::render_family_action($parent, 'keep', __('Delete these records, keep the files', 'honeill-media-duplicate-manager'), 'primary');
            if (self::get_delete_mode() === 'delete') {
                self::render_family_action($parent, 'delete', __('Delete these records and the files nothing needs', 'honeill-media-duplicate-manager'), 'secondary');
            }
        } else {
            self::render_family_action($parent, 'keep', __('Delete the records that aren\'t used anywhere, keep the files', 'honeill-media-duplicate-manager'), 'secondary');
        }
        echo '</div></section>';
    }

    private static function render_family_action(string $parent, string $task, string $label, string $style): void
    {
        $confirm = array(
            'regenerate' => __('Regenerate the image details and resized copies of this original?', 'honeill-media-duplicate-manager'),
            'keep' => __('Delete these attachment records? References to them are moved to the original first, and their files stay on disk.', 'honeill-media-duplicate-manager'),
            'delete' => __('Delete these attachment records and their files? References are moved to the original first. Files that the original still uses as its own resized copies are kept. Records and files go to quarantine, so this can be undone from the Clean-up Log until they are deleted for good.', 'honeill-media-duplicate-manager'),
        );

        echo '<form class="honeill-mdm-ajax-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-ajax-action="honeill_mdm_thumbnails" data-confirm="' . esc_attr($confirm[$task]) . '">';
        self::nonce_field('honeill_mdm_thumbnails');
        echo '<input type="hidden" name="action" value="honeill_mdm_thumbnails">';
        echo '<input type="hidden" name="parent" value="' . esc_attr($parent) . '">';
        echo '<input type="hidden" name="task" value="' . esc_attr($task) . '">';
        $file = ctype_digit($parent) ? (string) get_attached_file((int) $parent) : substr($parent, 5);
        submit_button($label, $style, 'submit', false, array('id' => '', 'aria-label' => $label . ': ' . wp_basename($file)));
        echo '</form>';
    }

    /**
     * Act on one family: regenerate the original's metadata, or remove the thumbnail records
     * (repointing their references to the original first), keeping or deleting their files.
     *
     * With a deadline it stops once time is up and reports "more", so the next request carries on.
     *
     * @return array{type:string,message:string,remove:bool,freed:int,more:bool}
     */
    private static function run_family_task(string $parent, string $task, float $deadline = 0.0): array
    {
        if (!in_array($task, array('regenerate', 'keep', 'delete'), true)) {
            return array('type' => 'error', 'message' => __('Unknown action.', 'honeill-media-duplicate-manager'), 'remove' => false, 'freed' => 0, 'more' => false);
        }
        $families = self::get_variant_families();
        if (!isset($families[$parent])) {
            return array('type' => 'error', 'message' => __('Those records have already been dealt with. Reload the page.', 'honeill-media-duplicate-manager'), 'remove' => true, 'freed' => 0, 'more' => false);
        }
        $ids = $families[$parent];
        $parent_id = ctype_digit($parent) ? (int) $parent : 0;

        if ($task === 'regenerate') {
            $ok = $parent_id && self::regenerate_metadata($parent_id);
            return array(
                'type' => $ok ? 'success' : 'error',
                'message' => $ok ? __('The original\'s image details and resized copies were regenerated.', 'honeill-media-duplicate-manager') : __('The original\'s image details could not be regenerated. Its file may be missing or damaged.', 'honeill-media-duplicate-manager'),
                'remove' => false,
                'freed' => 0,
                'more' => false,
            );
        }

        $gone = array('type' => 'error', 'message' => __('The original image or its file is missing, so nothing was removed: these records may be all that is left of it.', 'honeill-media-duplicate-manager'), 'remove' => false, 'freed' => 0, 'more' => false);
        if ($parent_id && !self::is_usable($parent_id)) {
            return $gone;
        }
        if (!self::take_quiet_turn()) {
            return array('type' => 'error', 'message' => self::turn_text(), 'remove' => false, 'freed' => 0, 'more' => false);
        }

        $delete_files = $task === 'delete' && self::get_delete_mode() === 'delete' && $parent_id;
        $removed = 0;
        $deleted_files = 0;
        $kept_used = 0;
        $failed = 0;
        $freed = 0;
        $refs = 0;
        $more = false;
        $entry = 0;
        $parent_files = $parent_id ? self::attachment_files($parent_id) : array();
        $label = $parent_id ? wp_basename((string) get_attached_file($parent_id)) : wp_basename($parent);

        $goes = array();
        foreach ($ids as $id) {
            if ((string) get_post_meta($id, self::VARIANT_META, true) !== $parent || get_post_type($id) !== 'attachment' || get_post_status($id) === 'trash') {
                continue;
            }
            if ($parent_id && self::in_language_of($id, $parent_id) !== $parent_id) {
                delete_post_meta($id, self::VARIANT_META); // found by 1.3.4, or before the media were in several languages: to be checked again
                continue;
            }
            // Its file goes with it only when nothing else needs that file.
            $file = (string) get_attached_file($id);
            $goes[$id] = $delete_files && $file !== '' && file_exists($file) && self::variant_file_is_unneeded($id, $parent_id, $file);
        }

        // As for a merge: one read finds every row that may refer to one of the records, their references move, and one
        // more read says what still uses them. When a file stays, links to it keep working, so only its record's number counts.
        $moved = array();
        $find = self::new_find_pass($parent_id ? array_keys($goes) : array());
        self::run_find_pass($find);
        foreach (array_keys($goes) as $id) {
            if ($deadline > 0 && $moved && microtime(true) >= $deadline) {
                $more = true;
                break;
            }
            // Every record removed here goes to quarantine and is written to one log entry for the family.
            if (!$entry) {
                $entry = $parent_id ? self::continuing_entry('thumbnails', $parent_id) : 0;
                $entry = $entry ?: self::open_entry('thumbnails', $parent_id, $label);
                if (!$entry) {
                    $failed++;
                    break;
                }
            }
            $moved[$id] = 0;
            if ($parent_id) { // with no original in the library there is nothing to move references to
                self::$entry = $entry;
                self::$copy = $id;
                self::$only_rows = $find['rows'][$id] ?? array();
                $moved[$id] = self::replace_attachment_references($id, $parent_id, false, false, !$goes[$id]);
                $moved[$id] += self::update_yoast_indexables($id, $parent_id);
                self::$only_rows = null;
                self::$entry = 0;
                self::$copy = 0;
                $refs += $moved[$id];
            }
        }
        $check = self::new_usage_pass(array_keys($moved), true, array_keys(array_diff_key($moved, array_filter($goes))));
        self::run_usage_pass($check);

        foreach ($moved as $id => $moved_refs) {
            if ($parent_id && !self::is_usable($parent_id)) {
                self::undo_with_later($entry); // as for a merge whose kept image has just gone
                self::end_turn();
                return $gone;
            }
            delete_transient('honeill_mdm_usage_' . $id);
            $used = self::uses_now($check, $id) > 0;
            $files = $goes[$id] && !$used ? array_values(array_filter(array_diff(self::removable_files($id), $parent_files), 'is_file')) : array();
            $bytes = $used ? -1 : self::quarantine_attachment($entry, $id, $files);
            if ($bytes < 0) {
                self::add_part($entry, 'attachment', 'kept', $id, (string) get_post_meta($id, '_wp_attached_file', true), 0, '', array('orphan' => !file_exists((string) get_attached_file($id))));
                self::bump_entry($entry, 0, 0, $moved_refs, 0);
                if ($used) {
                    $kept_used++;
                } else {
                    $failed++;
                }
                continue;
            }
            self::bump_entry($entry, 1, count($files), $moved_refs, $bytes);
            $freed += $bytes;
            $deleted_files += count($files);
            $removed++;
        }
        if ($entry) {
            self::discard_if_empty($entry);
        }
        self::end_turn();
        delete_transient('honeill_mdm_usage_' . $parent_id);
        self::flush_elementor_css();

        /* translators: %d: number of attachment records removed. */
        $parts = array(sprintf(_n('%d thumbnail record was deleted.', '%d thumbnail records were deleted.', $removed, 'honeill-media-duplicate-manager'), $removed));
        if ($delete_files) {
            /* translators: 1: number of files moved, 2: the disk space they use. */
            $parts[] = sprintf(_n('%1$d file was moved to quarantine (%2$s).', '%1$d files were moved to quarantine (%2$s).', $deleted_files, 'honeill-media-duplicate-manager'), $deleted_files, size_format($freed, 1) ?: '0 B');
        }
        if ($removed > 0) {
            $parts[] = self::quarantine_note();
        }
        if ($refs > 0) {
            /* translators: %d: number of references moved to the original. */
            $parts[] = sprintf(_n('%d reference was moved to the original.', '%d references were moved to the original.', $refs, 'honeill-media-duplicate-manager'), $refs);
        }
        if ($kept_used > 0) {
            /* translators: %d: number of records kept. */
            $parts[] = sprintf(_n('%d record was kept because something still uses it that couldn\'t be moved to the original.', '%d records were kept because something still uses them that couldn\'t be moved to the original.', $kept_used, 'honeill-media-duplicate-manager'), $kept_used);
        }

        if ($failed > 0) {
            /* translators: %d: number of records left where they are. */
            $parts[] = sprintf(_n('%d record couldn\'t be moved to quarantine and was left where it is: see the Diagnostics tab.', '%d records couldn\'t be moved to quarantine and were left where they are: see the Diagnostics tab.', $failed, 'honeill-media-duplicate-manager'), $failed);
        }

        if ($more) {
            $parts[] = __('There are more to do: carrying on.', 'honeill-media-duplicate-manager');
        }

        self::note_cleanup($freed, 'thumbnails', $removed);

        return array('type' => $kept_used || $failed ? 'warning' : 'success', 'message' => implode(' ', $parts), 'remove' => $kept_used === 0 && $failed === 0 && !$more, 'freed' => $freed, 'more' => $more && $failed === 0);
    }

    /**
     * A thumbnail's file can only be deleted if nothing else needs it: not the original's own file or
     * one of its generated sizes (after regenerating, "photo-300x200.jpg" may be both), and not the file
     * of any other attachment.
     */
    private static function variant_file_is_unneeded(int $id, int $parent_id, string $file): bool
    {
        $file = wp_normalize_path($file);
        $parent_file = wp_normalize_path((string) get_attached_file($parent_id));
        if ($file === $parent_file) {
            return false;
        }

        $meta = wp_get_attachment_metadata($parent_id);
        $dir = dirname($parent_file);
        if (is_array($meta)) {
            foreach ((array) ($meta['sizes'] ?? array()) as $size) {
                if (!empty($size['file']) && wp_normalize_path($dir . '/' . $size['file']) === $file) {
                    return false;
                }
            }
            if (!empty($meta['original_image']) && wp_normalize_path($dir . '/' . $meta['original_image']) === $file) {
                return false;
            }
        }

        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        return self::attachment_id_for_file($relative, $id) === 0;
    }

    private static function regenerate_metadata(int $attachment_id): bool
    {
        $file = (string) get_attached_file($attachment_id);
        if ($file === '' || !is_readable($file)) {
            return false;
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        $meta = wp_generate_attachment_metadata($attachment_id, $file);
        if (!is_array($meta) || empty($meta['width'])) {
            return false;
        }

        wp_update_attachment_metadata($attachment_id, $meta);
        $row = Honeill_MDM_Fingerprints::row($attachment_id);
        if ($row && $row->visual_skipped !== '') {
            Honeill_MDM_Fingerprints::visual($attachment_id, $meta); // worth trying again with the new sizes
        }
        return true;
    }

    /** Family actions without JavaScript. */
    public static function thumbnails_action(): void
    {
        self::verify_action('honeill_mdm_thumbnails');

        self::start_run();
        $result = self::run_family_task(self::post_text('parent'), self::post_key('task'), microtime(true) + self::SCAN_TIME_BUDGET);
        if ($result['more']) {
            $result['message'] = str_replace(__('There are more to do: carrying on.', 'honeill-media-duplicate-manager'), __('There are more to do: press the button again to carry on.', 'honeill-media-duplicate-manager'), $result['message']);
        }
        set_transient('honeill_mdm_message_' . get_current_user_id(), array('type' => $result['type'], 'text' => $result['message']), MINUTE_IN_SECONDS);

        wp_safe_redirect(self::admin_url('thumbnails', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    /** Family actions in the background. */
    public static function ajax_thumbnails(): void
    {
        self::verify_ajax('honeill_mdm_thumbnails');

        self::start_run();
        $result = self::run_family_task(self::post_text('parent'), self::post_key('task'), microtime(true) + self::MERGE_TIME_BUDGET);
        if ($result['type'] === 'error') {
            wp_send_json_error($result);
        }
        wp_send_json_success($result);
    }

    /**
     * The next family for a bulk action, run in the background until none are left. The page sends back
     * the families it has already handled so none is done twice.
     */
    public static function ajax_thumbnails_next(): void
    {
        self::verify_ajax('honeill_mdm_thumbnails');

        self::start_run();
        $task = self::post_key('task');
        if (!in_array($task, array('regenerate', 'keep', 'delete'), true)) {
            wp_send_json_error(array('message' => __('Unknown action.', 'honeill-media-duplicate-manager')));
        }

        $skip = array_flip(self::post_text_array('skip'));
        $families = array_diff_key(self::get_variant_families(), $skip);

        foreach (array_keys($families) as $parent) {
            $parent = (string) $parent;
            if ($task === 'regenerate') {
                $meta = ctype_digit($parent) ? wp_get_attachment_metadata((int) $parent) : null;
                if (!ctype_digit($parent) || (is_array($meta) && !empty($meta['width']))) {
                    continue; // nothing to regenerate
                }
            }
            if ($task === 'delete' && !ctype_digit($parent)) {
                continue;
            }

            $result = self::run_family_task($parent, $task, microtime(true) + self::MERGE_TIME_BUDGET);
            wp_send_json_success(array('finished' => false, 'parent' => $parent, 'remaining' => count($families) - 1) + $result);
        }

        wp_send_json_success(array('finished' => true));
    }
}
