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
     * Merge $merge_ids into $keep_id: repoint every reference, then move each copy to quarantine (or, in
     * safe mode, leave it in the library). Each change is written to the clean-up log before it is made.
     * Copies whose file is missing on disk are leftover database records: their references move to the
     * master and the record alone goes to quarantine, because its paths may be the master's.
     *
     * With a deadline, copies not reached in time are returned in "remaining" so the next request can carry
     * on; $continuing adds that request's changes to the same log entry.
     *
     * @param int[] $merge_ids
     * @return array{done:int,refs:int,skipped:array<string,int>,freed:int,remaining:int[]} "freed" is the bytes moved to quarantine.
     */
    private static function merge_group(string $mode, int $keep_id, array $merge_ids, float $deadline = 0.0, bool $continuing = false): array
    {
        $result = array('done' => 0, 'refs' => 0, 'skipped' => array(), 'freed' => 0, 'remaining' => array());
        $started = microtime(true);
        $skip = static function (string $reason, int $n = 1) use (&$result): void {
            $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + $n;
        };

        $merge_ids = array_values(array_diff(array_filter(array_unique(array_map('absint', $merge_ids))), array($keep_id)));

        $keep_file = $keep_id ? (string) get_attached_file($keep_id) : '';
        if (!$keep_id || get_post_type($keep_id) !== 'attachment' || get_post_status($keep_id) === 'trash' || $keep_file === '' || !is_readable($keep_file)) {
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
        $type = $delete_mode === 'delete' ? 'merge' : 'repoint';
        $keep_files = self::attachment_files($keep_id);
        $merged = array();
        $touched = 0;
        $entry = 0;

        foreach ($in_group as $index => $old_id) {
            if ($deadline > 0 && $touched && microtime(true) >= $deadline) {
                $result['remaining'] = array_values(array_slice($in_group, $index));
                break;
            }
            if (get_post_type($old_id) !== 'attachment' || get_post_status($old_id) === 'trash') {
                $skip('notattachment');
                continue;
            }
            if (self::is_excluded($old_id)) {
                $skip('excluded');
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

            if (!$entry) {
                $entry = $continuing ? self::continuing_entry($type, $keep_id) : 0;
                $entry = $entry ?: self::open_entry($type, $keep_id, wp_basename($keep_file));
                if (!$entry) {
                    // Nothing is changed that can't be written down first.
                    $skip('nolog', count($in_group) - $index);
                    break;
                }
            }

            $touched++;
            self::$entry = $entry;
            self::$copy = $old_id;
            self::carry_details($old_id, $keep_id);
            $refs = self::replace_attachment_references($old_id, $keep_id);
            $refs += self::update_yoast_indexables($old_id, $keep_id);
            self::$entry = 0;
            self::$copy = 0;
            $result['refs'] += $refs;

            // Something the merge couldn't rewrite may still show this copy (for example an ACF field while
            // ACF is switched off, or another plugin's custom field). Keep it rather than break that page.
            $left = $delete_mode === 'delete' ? self::still_used($old_id) : 0;
            $bytes = -1;
            if ($left > 0) {
                update_post_meta($old_id, self::USAGE_META, $left);
                $skip('stillused');
            } elseif ($delete_mode === 'delete') {
                // Two attachment records can point at the very same file (e.g. after an import), and an
                // orphan record's generated sizes may be the master's files: then only the record goes.
                // A file the master itself uses never moves.
                $same_file = $old_file !== '' && wp_normalize_path($old_file) === wp_normalize_path($keep_file);
                $files = $orphan || $same_file ? array() : array_values(array_filter(array_diff(self::removable_files($old_id), $keep_files), 'is_file'));
                $bytes = self::quarantine_attachment($entry, $old_id, $files);
                if ($bytes < 0) {
                    $skip('noquarantine');
                }
            }
            delete_transient('honeill_mdm_usage_' . $old_id);

            if ($bytes < 0) {
                // Still in the library: noted in the entry, so its details and undo know about it.
                self::add_part($entry, 'attachment', 'kept', $old_id, (string) get_post_meta($old_id, '_wp_attached_file', true), 0, '', array());
                self::bump_entry($entry, $delete_mode === 'delete' ? 0 : 1, 0, $refs, 0);
                if ($delete_mode === 'delete') {
                    continue;
                }
            } else {
                self::bump_entry($entry, 1, count($files), $refs, $bytes);
                $result['freed'] += $bytes;
            }
            // The master keeps its own title; the copy's is kept here.
            $title = wp_check_invalid_utf8(mb_substr((string) get_post_field('post_title', $old_id, 'raw'), 0, 300), true);
            if ($title !== '') {
                self::add_part($entry, 'note', 'kept', $old_id, 'title', 0, $title, array());
            }
            $result['done']++;
            $merged[] = $old_id;
        }

        self::$entry = 0;
        self::$copy = 0;
        if ($entry) {
            self::discard_if_empty($entry);
        }
        self::flush_elementor_css();

        // Kept image usage changed — drop its cached count.
        delete_transient('honeill_mdm_usage_' . $keep_id);
        delete_post_meta($keep_id, self::USAGE_META);
        if ($result['skipped']) {
            Honeill_MDM_Logger::warning('merge_skipped', __('Some images in a group weren\'t merged. The reasons are below; re-scan and try again.', 'honeill-media-duplicate-manager'), array('kept' => $keep_id, 'skipped' => $result['skipped'], 'mode' => $mode));
        }
        if ($merged) {
            Honeill_MDM_Logger::debug('merged', 'Group merged.', array('kept' => $keep_id, 'merged' => $merged, 'references' => $result['refs'], 'mode' => $mode, 'delete_mode' => $delete_mode, 'entry' => $entry));
            /**
             * Fires after duplicates are merged into $keep_id. $merged_ids no longer have their own
             * references. When the delete mode is "delete" they are in quarantine: their records are in
             * the bin and are deleted for good when their time there is up, unless the merge is undone.
             */
            do_action('honeill_mdm_merged', $keep_id, $merged, $result['refs']);
        }
        self::note_cleanup($result['freed'], $type, $result['done'], $continuing);
        self::note_timing('merge', microtime(true) - $started, !$continuing && $result['done'] > 0);

        return $result;
    }

    /**
     * Keep the copy's alt text, caption and description when the master has none, so pages that showed
     * the copy don't lose them. A dry run only notes what would be copied, for the preview.
     */
    private static function carry_details(int $old_id, int $keep_id, bool $dry_run = false): void
    {
        global $wpdb;

        $old_alt = (string) get_post_meta($old_id, '_wp_attachment_image_alt', true);
        if ($old_alt !== '' && (string) get_post_meta($keep_id, '_wp_attachment_image_alt', true) === '') {
            if (self::note_other('alt', $keep_id, mb_substr($old_alt, 0, 600), array(), $dry_run) && !$dry_run) {
                update_post_meta($keep_id, '_wp_attachment_image_alt', $old_alt);
            }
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
        if ($fields && self::note_other('fields', $keep_id, mb_substr(implode("\n", $fields), 0, 600), array('fields' => array_keys($fields)), $dry_run) && !$dry_run) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the attachment's own caption/description; cache cleared below.
            $wpdb->update($wpdb->posts, $fields, array('ID' => $keep_id));
            clean_post_cache($keep_id);
        }
    }

    /** A one-off message shown on the next page load. */
    private static function flash(string $type, string $text): void
    {
        set_transient('honeill_mdm_message_' . get_current_user_id(), array('type' => $type, 'text' => $text), MINUTE_IN_SECONDS * 5);
    }

    /**
     * Yoast SEO keeps its own copy of each page's social image (the "indexables" table), so after a merge
     * it would keep printing the deleted copy as og:image. Point those records at the master too.
     *
     * @return int Number of Yoast records updated.
     */
    private static function update_yoast_indexables(int $old_id, int $new_id, bool $dry_run = false): int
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
                $before = array();
                $lines = array();
                foreach ($data as $column => $value) {
                    $before[$column] = $row->{$column};
                    if (in_array($column, array('open_graph_image', 'twitter_image', 'open_graph_image_id', 'twitter_image_id'), true)) {
                        $lines[] = $row->{$column} . ' → ' . $value;
                    }
                }
                if (!self::note_other('yoast', (int) $row->id, implode("\n", array_unique($lines)), array('before' => $before), $dry_run)) {
                    continue;
                }
                if (!$dry_run) {
                    $wpdb->update($table, $data, array('id' => (int) $row->id));
                }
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
     * Record a finished clean-up: the history shown on the Overview, the diagnostics log and the
     * `honeill_mdm_cleaned` action. The running total of space freed is added to later, when what went to
     * quarantine is deleted for good (purge_item()).
     *
     * @param int    $bytes      Bytes moved to quarantine.
     * @param string $type       merge | repoint (safe mode: references moved, nothing removed) | unused | thumbnails | disk
     * @param int    $count      Attachment records removed or merged (for disk: files moved).
     * @param bool   $continuing The rest of a clean-up from the previous request: added to its history entry.
     */
    private static function note_cleanup(int $bytes, string $type, int $count, bool $continuing = false): void
    {
        $bytes = max(0, $bytes);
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
         * Fires after a clean-up: $type is merge, repoint, unused or thumbnails; $count records; $bytes moved
         * to quarantine, where they stay until they are deleted for good or the clean-up is undone.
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
                $totals['count'] += in_array($entry['type'] ?? '', array('repoint', 'disk'), true) ? 0 : (int) ($entry['count'] ?? 0);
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
        $content = '<p class="privacy-policy-tutorial">' . esc_html__('Honeill Media Duplicate Manager compares the files in your media library to find duplicates. It collects no information about visitors, sets no cookies and sends nothing anywhere, apart from the optional, opt-in usage statistics described in its readme, which contain no personal data. For its clean-up history and clean-up log it stores the user ID of the administrator who ran each clean-up. WordPress\'s Export Personal Data and Erase Personal Data tools cover both, and they are removed when the plugin is deleted. You don\'t normally need to add anything to your privacy policy for it.', 'honeill-media-duplicate-manager') . '</p>';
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
