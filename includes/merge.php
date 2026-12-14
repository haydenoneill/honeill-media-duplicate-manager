<?php
/**
 * Merging copies into the one being kept: the merge itself, what it carries across, undo, the clean-up
 * history and totals, and the checks that stop anything but true copies being merged.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Merge
{
    public static function merge_duplicates(): void
    {
        self::verify_action('honeill_mdm_merge_duplicates');

        $mode = self::post_key('mode', 'exact');
        $tab = $mode === 'similar' ? 'similar' : 'exact';

        $keep_id = self::post_int('keep_id');
        $merge_ids = self::post_int_array('merge_ids');
        $merge_ids = array_values(array_filter(array_unique($merge_ids)));
        $merge_ids = array_values(array_diff($merge_ids, array($keep_id)));

        if (empty($merge_ids)) {
            wp_safe_redirect(self::admin_url($tab, array('honeill_mdm_notice' => 'nothing_selected')));
            exit;
        }

        $result = self::merge_group($mode, $keep_id, $merge_ids, microtime(true) + self::SCAN_TIME_BUDGET);
        if ($result['remaining']) {
            $result['skipped']['later'] = count($result['remaining']);
        }

        wp_safe_redirect(self::admin_url($tab, array(
            'honeill_mdm_notice' => self::get_delete_mode() === 'delete' ? 'merged' : 'repointed',
            'honeill_mdm_count' => $result['done'],
            'honeill_mdm_refs' => $result['refs'],
            'honeill_mdm_skipped' => self::encode_skipped($result['skipped']),
            'honeill_mdm_freed' => $result['freed'],
        )));
        exit;
    }

    /**
     * Merge $merge_ids into $keep_id: repoint every reference, then delete (or, in safe mode, keep) each copy.
     * Copies whose file is missing on disk are leftover database records: their references move to the
     * master and the record is removed without touching any file, because its paths may be the master's.
     *
     * With a deadline, copies not reached in time are returned in "remaining" so the next request can carry
     * on; $continuing adds that request's changes to the same undo record.
     *
     * @param int[] $merge_ids
     * @return array{done:int,refs:int,skipped:array<string,int>,freed:int,remaining:int[]}
     */
    private static function merge_group(string $mode, int $keep_id, array $merge_ids, float $deadline = 0.0, bool $continuing = false): array
    {
        $result = array('done' => 0, 'refs' => 0, 'skipped' => array(), 'freed' => 0, 'remaining' => array());
        $skip = static function (string $reason, int $n = 1) use (&$result): void {
            $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + $n;
        };

        $merge_ids = array_values(array_diff(array_filter(array_unique(array_map('absint', $merge_ids))), array($keep_id)));

        $keep_file = $keep_id ? (string) get_attached_file($keep_id) : '';
        if (!$keep_id || get_post_type($keep_id) !== 'attachment' || $keep_file === '' || !is_readable($keep_file)) {
            // Never move references to an image whose file is gone: every page using it would break.
            $skip('nomaster', count($merge_ids));
            return $result;
        }

        // Server-side validation: only touch attachments that really belong to this group.
        $in_group = self::filter_same_group($mode, $keep_id, $merge_ids);
        if (count($in_group) < count($merge_ids)) {
            $skip('notingroup', count($merge_ids) - count($in_group));
        }

        $delete_mode = self::get_delete_mode();
        $merged = array();
        $touched = array();
        self::$journal = array();

        foreach ($in_group as $index => $old_id) {
            if ($deadline > 0 && $touched && microtime(true) >= $deadline) {
                $result['remaining'] = array_values(array_slice($in_group, $index));
                break;
            }
            if (get_post_type($old_id) !== 'attachment') {
                $skip('notattachment');
                continue;
            }

            $old_file = (string) get_attached_file($old_id);
            $orphan = $old_file === '' || !file_exists($old_file);

            // Stored hashes can be stale (a file replaced since the scan). Exact groups are only
            // merged when the files on disk are still byte-for-byte identical right now.
            if (!$orphan && $mode !== 'similar' && !self::files_still_identical($keep_id, $keep_file, $old_id, $old_file)) {
                $skip('changed');
                continue;
            }

            $touched[] = $old_id;
            self::carry_details($old_id, $keep_id);
            $result['refs'] += self::replace_attachment_references($old_id, $keep_id);
            $result['refs'] += self::update_yoast_indexables($old_id, $keep_id);

            // Something the merge couldn't rewrite may still show this copy (for example an ACF field while
            // ACF is switched off, or another plugin's custom field). Keep it rather than break that page.
            $left = $delete_mode === 'delete' ? self::still_used($old_id) : 0;
            if ($left > 0) {
                update_post_meta($old_id, self::USAGE_META, $left);
                delete_transient('honeill_mdm_usage_' . $old_id);
                $skip('stillused');
                continue;
            }

            if ($delete_mode === 'delete') {
                // Two attachment records can point at the very same file (e.g. after an import), and an
                // orphan record's generated sizes may be the master's files. Detach the record first so
                // deleting it can never remove the master's file or its sizes.
                $same_file = $old_file !== '' && $keep_file !== '' && wp_normalize_path($old_file) === wp_normalize_path($keep_file);
                $files = array();
                if ($orphan || $same_file) {
                    self::detach_files($old_id);
                } else {
                    self::release_shared_files($old_id);
                    $files = self::attachment_files($old_id);
                }
                $before = self::bytes_of($files);
                self::remove_attachment($old_id);
                $result['freed'] += $before - self::bytes_of($files);
            }

            delete_transient('honeill_mdm_usage_' . $old_id);
            $result['done']++;
            $merged[] = $old_id;
        }

        self::save_undo($keep_id, $merged, $mode, $touched, $continuing);
        self::flush_elementor_css();

        // Kept image usage changed — drop its cached count.
        delete_transient('honeill_mdm_usage_' . $keep_id);
        delete_post_meta($keep_id, self::USAGE_META);
        if ($result['skipped']) {
            Honeill_MDM_Logger::warning('merge_skipped', __('Some images in a group weren\'t merged. The reasons are below; re-scan and try again.', 'honeill-media-duplicate-manager'), array('kept' => $keep_id, 'skipped' => $result['skipped'], 'mode' => $mode));
        }
        if ($merged) {
            Honeill_MDM_Logger::debug('merged', 'Group merged.', array('kept' => $keep_id, 'merged' => $merged, 'references' => $result['refs'], 'mode' => $mode, 'delete_mode' => $delete_mode));
            /**
             * Fires after duplicates are merged into $keep_id. $merged_ids no longer have their own
             * references (and are deleted when the delete mode is "delete").
             */
            do_action('honeill_mdm_merged', $keep_id, $merged, $result['refs']);
        }
        self::add_space_freed($result['freed'], $delete_mode === 'delete' ? 'merge' : 'repoint', $result['done'], $continuing);

        return $result;
    }

    /**
     * Keep the copy's alt text, caption and description when the master has none, so pages that showed
     * the copy don't lose them.
     */
    private static function carry_details(int $old_id, int $keep_id): void
    {
        global $wpdb;

        $old_alt = (string) get_post_meta($old_id, '_wp_attachment_image_alt', true);
        if ($old_alt !== '' && (string) get_post_meta($keep_id, '_wp_attachment_image_alt', true) === '') {
            if (is_array(self::$journal)) {
                self::$journal[] = array('alt', $keep_id);
            }
            update_post_meta($keep_id, '_wp_attachment_image_alt', $old_alt);
        }

        $old = get_post($old_id);
        $keep = get_post($keep_id);
        if (!$old || !$keep) {
            return;
        }
        $fields = array();
        foreach (array('post_excerpt', 'post_content') as $field) {
            if ((string) $keep->{$field} === '' && (string) $old->{$field} !== '') {
                $fields[$field] = (string) $old->{$field};
            }
        }
        if ($fields) {
            if (is_array(self::$journal)) {
                self::$journal[] = array('fields', $keep_id, array_keys($fields));
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the attachment's own caption/description; cache cleared below.
            $wpdb->update($wpdb->posts, $fields, array('ID' => $keep_id));
            clean_post_cache($keep_id);
        }
    }

    /**
     * Save what the merge just changed, so it can be undone. A merge that deleted files for good can't be.
     * A merge carried on over several requests ($continuing) stays one record, undone in one go.
     */
    private static function save_undo(int $keep_id, array $merged, string $mode, array $from = array(), bool $continuing = false): void
    {
        $journal = self::$journal;
        self::$journal = null;
        if (!is_array($journal) || !$journal) {
            return;
        }

        $records = get_option(self::OPT_UNDO, array());
        $records = is_array($records) ? $records : array();

        $deleted = array();
        foreach ($journal as $entry) {
            if ($entry[0] === 'deleted') {
                $deleted[] = (int) $entry[1];
            }
        }
        if ($deleted) {
            // Images deleted for good can't come back, so no earlier merge that moved them can be undone either.
            $records = array_values(array_filter($records, static function ($record) use ($deleted): bool {
                $ids = array_merge(array((int) ($record['keep'] ?? 0)), array_map('intval', (array) ($record['from'] ?? array())), array_map('intval', (array) ($record['merged'] ?? array())));
                return !array_intersect($ids, $deleted);
            }));
            update_option(self::OPT_UNDO, $records, false);
            return;
        }

        $from = array_values(array_map('intval', $from ?: $merged));
        $last = $records ? $records[count($records) - 1] : null;
        if ($continuing && is_array($last) && (int) ($last['keep'] ?? 0) === $keep_id && ($last['mode'] ?? '') === $mode) {
            $last['time'] = time();
            $last['merged'] = array_values(array_unique(array_merge(array_map('intval', (array) $last['merged']), $merged)));
            $last['from'] = array_values(array_unique(array_merge(array_map('intval', (array) ($last['from'] ?? array())), $from)));
            $last['entries'] = array_merge((array) $last['entries'], $journal);
            $records[count($records) - 1] = $last;
        } else {
            $records[] = array('time' => time(), 'user' => get_current_user_id(), 'keep' => $keep_id, 'merged' => $merged, 'from' => $from, 'mode' => $mode, 'entries' => $journal);
        }
        $records = array_slice($records, -self::UNDO_SIZE);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- measuring the stored size only.
        while ($records && strlen(serialize($records)) > self::UNDO_MAX_BYTES) {
            array_shift($records);
        }
        update_option(self::OPT_UNDO, $records, false);
    }

    /** @return array{time:int,keep:int,merged:int[]}|null The merge that "Undo" would reverse. */
    private static function last_undo(): ?array
    {
        $records = get_option(self::OPT_UNDO, array());
        return is_array($records) && $records ? end($records) : null;
    }

    /**
     * Undo the newest merge: put back every reference it moved (unless that place has been edited since),
     * restore the copies from the bin, and take back any alt text, caption or description it carried over.
     */
    public static function undo_merge(): void
    {
        self::verify_action('honeill_mdm_undo_merge');
        global $wpdb;

        $records = get_option(self::OPT_UNDO, array());
        $record = is_array($records) && $records ? array_pop($records) : null;
        update_option(self::OPT_UNDO, is_array($records) ? $records : array(), false);
        if (!is_array($record) || empty($record['entries'])) {
            self::flash('warning', __('There is no merge to undo.', 'honeill-media-duplicate-manager'));
            wp_safe_redirect(self::admin_url('overview', array('honeill_mdm_notice' => 'message')));
            exit;
        }
        // Every image involved must still exist (in the library or the bin), or putting references back would break pages.
        foreach (array_merge(array((int) $record['keep']), array_map('intval', (array) ($record['from'] ?? array(0)))) as $id) {
            if (get_post_type($id) !== 'attachment') {
                self::flash('error', __('That merge can\'t be undone because one of its images has since been deleted. Nothing was changed.', 'honeill-media-duplicate-manager'));
                wp_safe_redirect(self::admin_url('overview', array('honeill_mdm_notice' => 'message')));
                exit;
            }
        }

        $restored = 0;
        $changed_since = 0;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tables and columns come from the plugin's own allowlist, re-checked below; values are prepared.
        foreach (array_reverse($record['entries']) as $e) {
            switch ($e[0]) {
                case 'post':
                    $now = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $e[1]));
                    if ($now !== null && md5((string) $now) === $e[3]) {
                        $wpdb->update($wpdb->posts, array('post_content' => $e[2]), array('ID' => $e[1]));
                        clean_post_cache($e[1]);
                        $restored++;
                    } else {
                        $changed_since++;
                    }
                    break;
                case 'meta':
                    list(, $table, $id_column, $value_column, $row_id, $owner_id, $key, $old, $new_hash) = $e;
                    $owner_column = '';
                    foreach (self::meta_tables() as $t) {
                        if ($t[0] === $table && $t[1] === $id_column && $t[3] === $value_column) {
                            $owner_column = $t[4];
                        }
                    }
                    if (!self::is_allowed_meta_table($table, $id_column, $table === $wpdb->options ? 'option_name' : 'meta_key', $value_column, $owner_column)) {
                        break;
                    }
                    $now = $wpdb->get_var($wpdb->prepare("SELECT {$value_column} FROM {$table} WHERE {$id_column} = %d", $row_id));
                    if ($now !== null && md5((string) $now) === $new_hash) {
                        $wpdb->update($table, array($value_column => $old), array($id_column => $row_id));
                        self::invalidate_meta_cache($table, $owner_id, (string) $key);
                        self::note_elementor_change($table, (string) $key, $owner_id ? (int) $owner_id : null);
                        $restored++;
                    } else {
                        $changed_since++;
                    }
                    break;
                case 'yoast':
                    $table = $wpdb->prefix . 'yoast_indexable';
                    $columns = array_intersect(array_keys((array) $e[2]), array('open_graph_image', 'open_graph_image_id', 'open_graph_image_meta', 'twitter_image', 'twitter_image_id'));
                    if ($columns) {
                        $wpdb->update($table, array_intersect_key((array) $e[2], array_flip($columns)), array('id' => (int) $e[1]));
                        $restored++;
                    }
                    break;
                case 'alt':
                    delete_post_meta($e[1], '_wp_attachment_image_alt');
                    break;
                case 'fields':
                    $wpdb->update($wpdb->posts, array_fill_keys(array_intersect((array) $e[2], array('post_excerpt', 'post_content')), ''), array('ID' => (int) $e[1]));
                    clean_post_cache((int) $e[1]);
                    break;
                case 'trash':
                    wp_untrash_post((int) $e[1]);
                    break;
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        self::flush_elementor_css();
        foreach (array_merge(array((int) $record['keep']), array_map('intval', (array) $record['merged'])) as $id) {
            delete_transient('honeill_mdm_usage_' . $id);
            delete_post_meta($id, self::USAGE_META);
        }
        Honeill_MDM_Logger::info('merge_undone', 'Merge undone.', array('kept' => (int) $record['keep'], 'merged' => $record['merged'], 'restored' => $restored, 'changed_since' => $changed_since));

        /* translators: %d: number of places put back. */
        $text = sprintf(_n('Merge undone: %d place was put back.', 'Merge undone: %d places were put back.', $restored, 'honeill-media-duplicate-manager'), $restored);
        if ($changed_since > 0) {
            /* translators: %d: number of places left as they are. */
            $text .= ' ' . sprintf(_n('%d place was edited after the merge, so it was left as it is.', '%d places were edited after the merge, so they were left as they are.', $changed_since, 'honeill-media-duplicate-manager'), $changed_since);
        }
        $text .= ' ' . __('Run the scans again to see the restored copies in their groups.', 'honeill-media-duplicate-manager');
        self::flash($changed_since ? 'warning' : 'success', $text);
        wp_safe_redirect(self::admin_url('overview', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    /** A one-off message shown on the next page load. */
    private static function flash(string $type, string $text): void
    {
        set_transient('honeill_mdm_message_' . get_current_user_id(), array('type' => $type, 'text' => $text), MINUTE_IN_SECONDS * 5);
    }

    /** "Undo the last merge" button, shown while there is a merge that can be undone. */
    private static function render_undo_panel(): void
    {
        $last = self::last_undo();
        if (!$last) {
            return;
        }
        $file = wp_basename((string) get_attached_file((int) $last['keep']));
        echo '<div class="notice notice-info honeill-mdm-undo"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><p>';
        self::nonce_field('honeill_mdm_undo_merge');
        echo '<input type="hidden" name="action" value="honeill_mdm_undo_merge">';
        $name = $file !== '' ? $file : '#' . (int) $last['keep'];
        $copies = count((array) $last['merged']);
        if ($copies > 0) {
            /* translators: 1: number of copies, 2: file name of the image kept, 3: how long ago. */
            echo esc_html(sprintf(_n('Last merge: %1$d copy into %2$s, %3$s ago.', 'Last merge: %1$d copies into %2$s, %3$s ago.', $copies, 'honeill-media-duplicate-manager'), $copies, $name, human_time_diff((int) $last['time']))) . ' ';
        } else {
            /* translators: 1: file name of the image kept, 2: how long ago. */
            echo esc_html(sprintf(__('Last merge: references moved to %1$s, %2$s ago.', 'honeill-media-duplicate-manager'), $name, human_time_diff((int) $last['time']))) . ' ';
        }
        echo '<button type="submit" class="button">' . esc_html__('Undo the last merge', 'honeill-media-duplicate-manager') . '</button>';
        echo '</p></form></div>';
    }

    /**
     * Yoast SEO keeps its own copy of each page's social image (the "indexables" table), so after a merge
     * it would keep printing the deleted copy as og:image. Point those records at the master too.
     *
     * @return int Number of Yoast records updated.
     */
    private static function update_yoast_indexables(int $old_id, int $new_id): int
    {
        global $wpdb;

        $table = $wpdb->prefix . 'yoast_indexable';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Yoast's own table (fixed name from the site prefix, not input); values are prepared.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return 0;
        }

        $path_seed = self::path_seed($old_id);
        $like = $path_seed !== '' ? '%' . $wpdb->esc_like($path_seed) . '%' : '\0never\0';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, open_graph_image, open_graph_image_id, open_graph_image_meta, twitter_image, twitter_image_id
            FROM {$table}
            WHERE open_graph_image_id = %d OR twitter_image_id = %d OR open_graph_image LIKE %s OR twitter_image LIKE %s",
            $old_id,
            $old_id,
            $like,
            $like
        ));

        if (empty($rows)) {
            return 0;
        }

        $url_map = self::build_url_map($old_id, $new_id);
        self::$resized = self::build_resized_context($old_id, $new_id);
        $count = 0;

        foreach ($rows as $row) {
            $data = array();

            foreach (array('open_graph_image', 'twitter_image') as $column) {
                if ($row->{$column} !== null && $row->{$column} !== '') {
                    $new = self::replace_in_string((string) $row->{$column}, $url_map, $old_id, $new_id);
                    if ($new !== $row->{$column}) {
                        $data[$column] = $new;
                    }
                }
            }
            if ((int) $row->twitter_image_id === $old_id) {
                $data['twitter_image_id'] = $new_id;
            }
            if ((int) $row->open_graph_image_id === $old_id) {
                $data['open_graph_image_id'] = $new_id;
                $data['open_graph_image_meta'] = self::yoast_image_meta($new_id);
            }

            if (!empty($data)) {
                if (is_array(self::$journal)) {
                    $before = array();
                    foreach (array_keys($data) as $column) {
                        $before[$column] = $row->{$column};
                    }
                    self::$journal[] = array('yoast', (int) $row->id, $before, md5(wp_json_encode($data)));
                }
                $wpdb->update($table, $data, array('id' => (int) $row->id));
                $count++;
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        self::$resized = null;

        return $count;
    }

    /** The image details Yoast stores alongside an indexable's social image. */
    private static function yoast_image_meta(int $attachment_id): ?string
    {
        $url = wp_get_attachment_url($attachment_id);
        $meta = wp_get_attachment_metadata($attachment_id);
        if (!$url) {
            return null;
        }

        $width = isset($meta['width']) ? (int) $meta['width'] : 0;
        $height = isset($meta['height']) ? (int) $meta['height'] : 0;

        return (string) wp_json_encode(array(
            'width' => $width,
            'height' => $height,
            'url' => $url,
            'path' => (string) get_attached_file($attachment_id),
            'size' => 'full',
            'id' => $attachment_id,
            'alt' => (string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true),
            'pixels' => $width * $height,
            'type' => (string) get_post_mime_type($attachment_id),
        ));
    }

    /**
     * Record a finished clean-up: the running total, the history shown on the Overview, the
     * diagnostics log and the `honeill_mdm_cleaned` action.
     *
     * @param string $type       merge | repoint (safe mode: references moved, nothing removed) | unused | thumbnails
     * @param int    $count      Attachment records removed or merged.
     * @param bool   $continuing The rest of a clean-up from the previous request: added to its history entry.
     */
    private static function add_space_freed(int $bytes, string $type = '', int $count = 0, bool $continuing = false): void
    {
        $bytes = max(0, $bytes);
        update_option(self::OPT_FREED, (int) get_option(self::OPT_FREED, 0) + $bytes, false);
        if ($type === '' || $count < 1) {
            return;
        }

        $history = get_option(self::OPT_HISTORY, array());
        $history = is_array($history) ? $history : array();
        if ($continuing && isset($history[0]['type']) && $history[0]['type'] === $type) {
            $history[0]['time'] = time();
            $history[0]['count'] = (int) $history[0]['count'] + $count;
            $history[0]['bytes'] = (int) $history[0]['bytes'] + $bytes;
        } else {
            array_unshift($history, array('time' => time(), 'type' => $type, 'count' => $count, 'bytes' => $bytes, 'user' => get_current_user_id()));
        }
        update_option(self::OPT_HISTORY, array_slice($history, 0, self::HISTORY_SIZE), false);

        Honeill_MDM_Logger::info('cleaned_' . $type, __('Clean-up finished.', 'honeill-media-duplicate-manager'), array('type' => $type, 'count' => $count, 'bytes' => $bytes));

        /**
         * Fires after a clean-up: $type is merge, unused or thumbnails; $count records; $bytes freed.
         */
        do_action('honeill_mdm_cleaned', $type, $count, $bytes);
    }

    /** @return array<int,array{time:int,type:string,count:int,bytes:int,user:int}> newest first */
    public static function cleanup_history(): array
    {
        $history = get_option(self::OPT_HISTORY, array());
        return is_array($history) ? array_values(array_filter($history, 'is_array')) : array();
    }

    /** @return array{count:int,bytes:int,runs:int} totals for clean-ups since $since (a timestamp); count is records removed */
    public static function cleanup_totals(int $since = 0): array
    {
        $totals = array('count' => 0, 'bytes' => 0, 'runs' => 0);
        foreach (self::cleanup_history() as $entry) {
            if ((int) ($entry['time'] ?? 0) >= $since) {
                $totals['count'] += ($entry['type'] ?? '') === 'repoint' ? 0 : (int) ($entry['count'] ?? 0);
                $totals['bytes'] += (int) ($entry['bytes'] ?? 0);
                $totals['runs']++;
            }
        }
        return $totals;
    }

    /** Suggested privacy policy text: the plugin handles media files, not people. */
    public static function privacy_policy_content(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $content = '<p class="privacy-policy-tutorial">' . esc_html__('Honeill Media Duplicate Manager compares the files in your media library to find duplicates. It collects no information about visitors, sets no cookies and sends nothing anywhere, apart from the optional, opt-in usage statistics described in its readme, which contain no personal data. For its clean-up history it stores the user ID of the administrator who ran each of the last 100 clean-ups. WordPress\'s Export Personal Data and Erase Personal Data tools cover it, and it is removed when the plugin is deleted. You don\'t normally need to add anything to your privacy policy for it.', 'honeill-media-duplicate-manager') . '</p>';
        wp_add_privacy_policy_content(__('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager'), wp_kses_post($content));
    }

    /** Remove an attachment record's links to files, so deleting the record deletes no files. */
    private static function detach_files(int $attachment_id): void
    {
        delete_post_meta($attachment_id, '_wp_attached_file');
        delete_post_meta($attachment_id, '_wp_attachment_metadata');
        delete_post_meta($attachment_id, '_wp_attachment_backup_sizes');
    }

    /** @param array<string,int> $skipped */
    private static function encode_skipped(array $skipped): string
    {
        $parts = array();
        foreach ($skipped as $reason => $n) {
            $parts[] = sanitize_key($reason) . '-' . (int) $n;
        }
        return implode('_', $parts);
    }

    /** @return array<string,int> */
    private static function decode_skipped(string $encoded): array
    {
        $skipped = array();
        foreach (array_filter(explode('_', $encoded)) as $part) {
            if (preg_match('/^([a-z]+)-(\d+)$/', $part, $m)) {
                $skipped[$m[1]] = (int) $m[2];
            }
        }
        return $skipped;
    }

    /** Re-hash both files now; refresh the stored hash of any file that has changed since the scan. */
    private static function files_still_identical(int $keep_id, string $keep_file, int $old_id, string $old_file): bool
    {
        if ($keep_file === '' || $old_file === '' || !is_readable($keep_file) || !is_readable($old_file)) {
            return false;
        }

        $keep_hash = (string) hash_file('sha256', $keep_file);
        $old_hash = (string) hash_file('sha256', $old_file);

        foreach (array($keep_id => $keep_hash, $old_id => $old_hash) as $id => $hash) {
            if ($hash !== '' && $hash !== (string) get_post_meta($id, self::SHA_META, true)) {
                update_post_meta($id, self::SHA_META, $hash);
            }
        }

        return $keep_hash !== '' && $keep_hash === $old_hash;
    }

    /**
     * Keep only IDs that genuinely share the group with $keep_id.
     *
     * @param int[] $candidate_ids
     * @return int[]
     */
    private static function filter_same_group(string $mode, int $keep_id, array $candidate_ids): array
    {
        if (!$keep_id || empty($candidate_ids)) {
            return array();
        }

        if ($mode === 'similar') {
            $keep_hash = (string) get_post_meta($keep_id, self::VISUAL_META, true);
            if ($keep_hash === '') {
                return array();
            }
            $max = self::get_visual_distance();

            return array_values(array_filter($candidate_ids, static function (int $id) use ($keep_hash, $max): bool {
                $hash = (string) get_post_meta($id, self::VISUAL_META, true);
                return $hash !== '' && self::hamming_distance($keep_hash, $hash) <= $max;
            }));
        }

        $keep_hash = (string) get_post_meta($keep_id, self::SHA_META, true);
        if ($keep_hash === '') {
            return array();
        }

        return array_values(array_filter($candidate_ids, static function (int $id) use ($keep_hash): bool {
            return (string) get_post_meta($id, self::SHA_META, true) === $keep_hash;
        }));
    }
}
