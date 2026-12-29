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

        $message = self::merge_result_message(self::get_delete_mode(), $result['done'], $result['refs'], $result['skipped'], $result['freed']);
        self::flash($message['type'], $message['text']);
        wp_safe_redirect(self::admin_url($tab, array('honeill_mdm_notice' => 'message')));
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
        $started = microtime(true);
        $turn = self::take_turn();
        self::file_twins(true);
        $group = self::merge_plan($mode, $keep_id, $merge_ids, $continuing);
        if (!$turn || self::merge_run_busy()) {
            // Two merges at once could each take away what the other keeps.
            $group['ids'] = array();
            $group['result']['skipped'] = array('running' => count($merge_ids));
        }
        if ($group['ids']) {
            // One read finds every row that might refer to one of the copies; each copy is then looked for in those rows alone.
            $pass = self::new_find_pass($group['ids']);
            self::run_find_pass($pass);
            if ($deadline > 0) {
                $deadline += microtime(true) - $started;
            }
            self::merge_repoint($group, $pass['rows'], $deadline);
            self::merge_finish($group, self::merge_left($group));
        }
        $result = self::merge_end($group);
        self::end_turn();
        self::note_timing('merge', microtime(true) - $started, !$continuing && $result['done'] > 0);

        return $result;
    }

    /**
     * What a merge of $merge_ids into $keep_id will work through, after the checks that stop anything but
     * true copies of a usable master being merged. Passed through merge_repoint(), merge_finish() and
     * merge_end(), which a batch of groups ("Merge all") calls in turn, over as many requests as it takes.
     * $safe is for a run that was started in Safe mode: it removes nothing, whatever the setting is by now.
     *
     * @param int[] $merge_ids
     */
    private static function merge_plan(string $mode, int $keep_id, array $merge_ids, bool $continuing = false, bool $safe = false): array
    {
        $merge_ids = array_values(array_diff(array_filter(array_unique(array_map('absint', $merge_ids))), array($keep_id)));
        $delete_mode = $safe ? 'repoint' : self::get_delete_mode();
        $group = array(
            'mode' => $mode,
            'keep' => $keep_id,
            'keep_file' => $keep_id ? (string) get_attached_file($keep_id) : '',
            'keep_files' => array(),
            'delete_mode' => $delete_mode,
            'type' => $delete_mode === 'delete' ? 'merge' : 'repoint',
            'continuing' => $continuing,
            'ids' => array(),
            'next' => 0,
            'entry' => 0,
            'repointed' => array(),
            'finished' => 0,
            'merged' => array(),
            'used_in' => array(),
            'not_moved' => array(),
            'result' => array('done' => 0, 'refs' => 0, 'skipped' => array(), 'freed' => 0, 'remaining' => array()),
        );

        if (!self::is_usable($keep_id)) {
            // Never move references to an image whose file is gone: every page using it would break.
            self::merge_skip($group, 'nomaster', count($merge_ids));
            return $group;
        }

        // Server-side validation: only touch attachments that really belong to this group.
        $group['ids'] = self::filter_same_group($mode, $keep_id, $merge_ids);
        if (count($group['ids']) < count($merge_ids)) {
            self::merge_skip($group, 'notingroup', count($merge_ids) - count($group['ids']));
        }
        $group['keep_files'] = self::attachment_files($keep_id);

        return $group;
    }

    private static function merge_skip(array &$group, string $reason, int $n = 1): void
    {
        $group['result']['skipped'][$reason] = ($group['result']['skipped'][$reason] ?? 0) + $n;
    }

    /** Have an image's record and details read from the database again: another request may have changed them since this one began. */
    private static function read_afresh(int $id): void
    {
        wp_cache_delete($id, 'posts');
        wp_cache_delete($id, 'post_meta');
    }

    /** Whether an image's record and its file are both there, read afresh: either may have gone since this request began. */
    private static function is_usable(int $id): bool
    {
        self::read_afresh($id);
        $file = $id && get_post_type($id) === 'attachment' && get_post_status($id) !== 'trash' ? (string) get_attached_file($id) : '';
        clearstatcache(true, $file);

        return $file !== '' && is_readable($file);
    }

    /**
     * Asked before each copy is touched, and again before it is taken away: is the image being kept still there, is it
     * still the picture this copy was compared with, and is the log entry still this merge's own? If the image has gone
     * or changed, what this merge has done so far is undone, so that no page is left pointing at it. If somebody has
     * undone or closed the entry, there is nothing to put back. Either way every copy of the group stays.
     *
     * @param array{id:int,file:string,stat?:string}|null $copy The copy about to go, as merge_repoint() noted it.
     */
    private static function merge_goes_on(array &$group, ?array $copy = null): bool
    {
        $entry = $group['entry'] ? self::get_entry((int) $group['entry']) : null;
        if ($group['entry'] && (!$entry || $entry->state !== 'active')) {
            $reason = 'undone';
        } elseif (!self::is_usable((int) $group['keep'])) {
            $reason = 'nomaster';
        } elseif (isset($copy['stat']) && is_file((string) $copy['file']) && $copy['stat'] !== self::merge_stat($group, (string) $copy['file']) && !self::files_still_identical((int) $group['keep'], (string) $group['keep_file'], (int) $copy['id'], (string) $copy['file'])) {
            $reason = 'changed';
        } else {
            return true;
        }
        if ($entry && $reason !== 'undone') {
            self::undo_with_later((int) $entry->id);
        }
        $group['next'] = count($group['ids']);
        $group['repointed'] = array();
        $group['merged'] = array();
        $group['result'] = array('done' => 0, 'refs' => 0, 'skipped' => array_intersect_key($group['result']['skipped'], array('notingroup' => 1)) + array($reason => count($group['ids'])), 'freed' => 0, 'remaining' => array());

        return false;
    }

    /** What the two files looked like when they were compared, so that they are only read again if either has changed. */
    private static function merge_stat(array $group, string $file): string
    {
        clearstatcache();

        return self::file_stat((string) $group['keep_file']) . ' ' . self::file_stat($file);
    }

    /**
     * Repoint every reference to each copy in turn, from $group['next'] on. $rows says where each copy might
     * be referred to (run_find_pass()). With a deadline it stops between copies and says where it got to.
     * $worked says whether the request has already done some work: then it stops before this group's first
     * copy too, so a batch of many one-copy groups still stops on time.
     *
     * @return bool True once every copy has been dealt with.
     */
    private static function merge_repoint(array &$group, array $rows, float $deadline = 0.0, bool &$worked = false): bool
    {
        global $wpdb;

        for ($index = (int) $group['next']; $index < count($group['ids']); $index++, $group['next'] = $index) {
            if ($deadline > 0 && $worked && microtime(true) >= $deadline) {
                return false;
            }
            if (!self::merge_goes_on($group)) {
                return true;
            }
            $old_id = (int) $group['ids'][$index];
            self::read_afresh($old_id);
            if (get_post_type($old_id) !== 'attachment' || get_post_status($old_id) === 'trash') {
                self::merge_skip($group, 'notattachment');
                continue;
            }
            if (self::is_excluded($old_id)) {
                self::merge_skip($group, 'excluded');
                continue;
            }
            if (self::shares_file($old_id)) {
                // Its file is another record's too (a translation's, say): that isn't a copy, and may be needed as it is.
                self::merge_skip($group, 'shared');
                continue;
            }
            if (Honeill_MDM_Fingerprints::language($old_id) !== Honeill_MDM_Fingerprints::language((int) $group['keep'])) {
                // Asked again here for a run that was planned before 1.3.5, or an image whose language has changed since.
                self::merge_skip($group, 'notingroup');
                continue;
            }

            $old_file = (string) get_attached_file($old_id);
            $orphan = $old_file === '' || !file_exists($old_file);

            // Stored hashes can be stale (a file replaced since the scan). Exact groups are only
            // merged when the files on disk are still byte-for-byte identical right now.
            $stat = $orphan || $group['mode'] === 'similar' ? null : self::merge_stat($group, $old_file);
            if (!$orphan && $group['mode'] !== 'similar' && !self::files_still_identical((int) $group['keep'], (string) $group['keep_file'], $old_id, $old_file)) {
                self::merge_skip($group, 'changed');
                continue;
            }

            if (!$group['entry']) {
                // A step cut short after opening the entry left it behind: carry on with it rather than open another.
                $entry = self::continuing_entry((string) $group['type'], (int) $group['keep'], !$group['continuing']);
                $group['entry'] = $entry ?: self::open_entry((string) $group['type'], (int) $group['keep'], wp_basename((string) $group['keep_file']));
                if (!$group['entry']) {
                    // Nothing is changed that can't be written down first.
                    self::merge_skip($group, 'nolog', count($group['ids']) - $index);
                    $group['next'] = count($group['ids']);
                    return true;
                }
            }

            $worked = true;
            self::$entry = (int) $group['entry'];
            self::$copy = $old_id;
            self::$only_rows = $rows[$old_id] ?? array();
            if ((self::$only_rows[$wpdb->posts] ?? null) !== false) {
                self::$only_rows[$wpdb->posts][] = (int) $group['keep']; // it may be given the copy's description, with a link to the copy in it
            }
            try {
                self::carry_details($old_id, (int) $group['keep']);
                $refs = self::replace_attachment_references($old_id, (int) $group['keep']);
                $refs += self::update_yoast_indexables($old_id, (int) $group['keep']);
            } finally {
                self::$only_rows = null;
                self::$entry = 0;
                self::$copy = 0;
            }
            $group['result']['refs'] += $refs;
            $group['repointed'][] = array('id' => $old_id, 'refs' => $refs, 'file' => $old_file, 'orphan' => $orphan, 'stat' => $stat);
        }

        return true;
    }

    /**
     * How many places still use each repointed copy, and where, all found in one read (none are counted in
     * Safe mode, where the copies stay). Something the merge couldn't rewrite may still show a copy: an ACF
     * field while ACF is switched off, or another plugin's custom field.
     *
     * @return array{counts:array<int,int>,where:array<int,string[]>,ids_only?:array<int,bool>,since?:string,last?:int,last_field?:int}
     */
    private static function merge_left(array $group): array
    {
        $check = self::merge_check_pass(array($group));
        if ($check !== null) {
            self::run_usage_pass($check);
        }

        return self::merge_check_result($check);
    }

    /**
     * The usage read that checks the repointed copies of these groups before they go: null in Safe mode or
     * when nothing was repointed. A copy whose file is its master's own file is looked for by ID alone, as
     * every link to that file is a link to the master.
     */
    private static function merge_check_pass(array $groups): ?array
    {
        $ids = array();
        $ids_only = array();
        foreach ($groups as $group) {
            if ($group['delete_mode'] !== 'delete') {
                continue;
            }
            foreach ((array) $group['repointed'] as $copy) {
                $ids[] = (int) $copy['id'];
                if ((string) $copy['file'] !== '' && wp_normalize_path((string) $copy['file']) === wp_normalize_path((string) $group['keep_file'])) {
                    $ids_only[] = (int) $copy['id'];
                }
            }
        }

        return $ids ? self::new_usage_pass($ids, true, $ids_only) : null;
    }

    /** @return array{counts:array<int,int>,where:array<int,string[]>,ids_only?:array<int,bool>,since?:string,last?:int,last_field?:int} What uses_now() needs of the check. */
    private static function merge_check_result(?array $check): array
    {
        return array_intersect_key((array) $check, array_flip(array('counts', 'where', 'ids_only', 'since', 'last', 'last_field'))) + array('counts' => array(), 'where' => array());
    }

    /**
     * Move each repointed copy that nothing uses any more to quarantine, from $group['finished'] on, and note
     * the rest in the log as kept. With a deadline it stops between copies; $worked as for merge_repoint().
     *
     * @param array{counts:array<int,int>,where:array<int,string[]>,ids_only?:array<int,bool>,since?:string,last?:int,last_field?:int} $left What merge_left() found.
     * @return bool True once every repointed copy has been dealt with.
     */
    private static function merge_finish(array &$group, array $left, float $deadline = 0.0, bool &$worked = false): bool
    {
        $entry = (int) $group['entry'];
        $delete_mode = (string) $group['delete_mode'];
        $first = (int) $group['finished'];
        for ($index = $first; $index < count($group['repointed']); $index++, $group['finished'] = $index) {
            if ($deadline > 0 && ($index > $first || $worked) && microtime(true) >= $deadline) {
                return false;
            }
            $worked = true;
            $copy = $group['repointed'][$index];
            if (!self::merge_goes_on($group, $copy)) {
                return true;
            }
            $old_id = (int) $copy['id'];
            $refs = (int) $copy['refs'];
            $part = self::copy_part($entry, $old_id);
            if ($part && $part->state === 'held') {
                if (get_post_status($old_id) === 'trash') {
                    // Moved to quarantine by a step that was cut short before it could say so: done, and counted by merge_end().
                    $group['result']['freed'] += (int) $part->bytes;
                    $group['result']['done']++;
                    $group['merged'][] = $old_id;
                    continue;
                }
                // A step was cut short while moving it: put it back as it was, then move it again.
                $problem = self::restore_item($part, false);
                if ($problem !== '') {
                    self::merge_skip($group, 'noquarantine');
                    $group['not_moved'][$old_id] = self::restore_problem_text($problem, (string) $part->place);
                    continue;
                }
                $part = null;
            }
            // Already noted as kept by a step that was cut short: not noted twice.
            $redone = $part && $part->state === 'kept';
            $still = $delete_mode === 'delete' ? self::uses_now($left, $old_id) : 0;
            $bytes = -1;
            $files = array();
            if ($still > 0) {
                update_post_meta($old_id, self::USAGE_META, $still);
                self::merge_skip($group, 'stillused');
                $group['used_in'][$old_id] = (array) ($left['where'][$old_id] ?? array());
            } elseif ($delete_mode === 'delete' && self::get_delete_mode() === 'delete') { // Safe mode can be switched on part-way through a run
                // Two attachment records can point at the very same file (e.g. after an import), and an
                // orphan record's generated sizes may be the master's files: then only the record goes.
                // A file the master itself uses never moves.
                $same_file = (string) $copy['file'] !== '' && wp_normalize_path((string) $copy['file']) === wp_normalize_path((string) $group['keep_file']);
                $files = $copy['orphan'] || $same_file ? array() : array_values(array_filter(array_diff(self::removable_files($old_id), (array) $group['keep_files']), 'is_file'));
                $bytes = self::quarantine_attachment($entry, $old_id, $files);
                if ($bytes < 0 && !self::merge_goes_on($group)) {
                    return true;
                }
                if ($bytes < 0) {
                    self::merge_skip($group, 'noquarantine');
                    $group['not_moved'][$old_id] = self::$hold_problem;
                }
            } elseif ($delete_mode === 'delete') {
                self::merge_skip($group, 'safemode');
            }
            delete_transient('honeill_mdm_usage_' . $old_id);

            if ($bytes < 0) {
                // Still in the library: noted in the entry, so its details and undo know about it.
                if (!$redone) {
                    self::add_part($entry, 'attachment', 'kept', $old_id, (string) get_post_meta($old_id, '_wp_attached_file', true), 0, '', array('orphan' => (bool) $copy['orphan']));
                    self::bump_entry($entry, $delete_mode === 'delete' ? 0 : 1, 0, $refs, 0);
                }
                if ($delete_mode === 'delete') {
                    continue;
                }
            } else {
                self::bump_entry($entry, 1, count($files), $refs, $bytes);
                $group['result']['freed'] += $bytes;
            }
            // The master keeps its own title; the copy's is kept here.
            $title = wp_check_invalid_utf8(mb_substr((string) get_post_field('post_title', $old_id, 'raw'), 0, 300), true);
            if ($title !== '' && !$redone) {
                self::add_part($entry, 'note', 'kept', $old_id, 'title', 0, $title, array());
            }
            $group['result']['done']++;
            $group['merged'][] = $old_id;
        }
        $group['finished'] = count($group['repointed']);

        return true;
    }

    /**
     * Close a group's merge: drop an entry with nothing to undo, clear what was cached about the master, say
     * what happened, and hand back the totals. "remaining" holds the copies not reached.
     *
     * @return array{done:int,refs:int,skipped:array<string,int>,freed:int,remaining:int[]} "freed" is the bytes moved to quarantine.
     */
    private static function merge_end(array $group): array
    {
        $result = $group['result'];
        $result['remaining'] = array_values(array_map('intval', array_slice((array) $group['ids'], (int) $group['next'])));
        $keep_id = (int) $group['keep'];
        if ($group['entry']) {
            self::discard_if_empty((int) $group['entry']);
            self::count_parts('id = ' . (int) $group['entry']);
        }
        self::flush_elementor_css();

        // Kept image usage changed — drop its cached count.
        delete_transient('honeill_mdm_usage_' . $keep_id);
        delete_post_meta($keep_id, self::USAGE_META);
        if ($result['skipped']) {
            $context = array('kept' => $keep_id, 'skipped' => $result['skipped'], 'mode' => $group['mode']);
            if (!empty($group['used_in'])) {
                // "stillused": which copy, and the first few places that still use it.
                $context['still_used_in'] = $group['used_in'];
            }
            if (!empty($group['not_moved'])) {
                // "noquarantine": which copy, and why it couldn't be moved.
                $context['not_moved'] = $group['not_moved'];
            }
            Honeill_MDM_Logger::warning('merge_skipped', __('Some images in a group weren\'t merged. The reasons are below; re-scan and try again.', 'honeill-media-duplicate-manager'), $context);
        }
        if ($group['merged']) {
            Honeill_MDM_Logger::debug('merged', 'Group merged.', array('kept' => $keep_id, 'merged' => $group['merged'], 'references' => $result['refs'], 'mode' => $group['mode'], 'delete_mode' => $group['delete_mode'], 'entry' => $group['entry']));
            /**
             * Fires after duplicates are merged into $keep_id. $merged_ids no longer have their own
             * references. When the delete mode is "delete" they are in quarantine: their records are in
             * the bin and are deleted for good when their time there is up, unless the merge is undone.
             */
            do_action('honeill_mdm_merged', $keep_id, $group['merged'], $result['refs']);
        }
        self::note_cleanup($result['freed'], (string) $group['type'], $result['done'], (bool) $group['continuing']);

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
        if ($old_alt !== '' && (string) get_post_meta($keep_id, '_wp_attachment_image_alt', true) === '' && $wpdb->last_error === '') {
            if (self::note_other('alt', $keep_id, mb_substr($old_alt, 0, 600), array('hashes' => array('alt' => md5($old_alt))), $dry_run) && !$dry_run) {
                update_post_meta($keep_id, '_wp_attachment_image_alt', wp_slash($old_alt));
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
        if ($fields && self::note_other('fields', $keep_id, mb_substr(implode("\n", $fields), 0, 600), array('fields' => array_keys($fields), 'hashes' => array_map('md5', $fields)), $dry_run) && !$dry_run) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the attachment's own caption/description; cache cleared below.
            $wpdb->update($wpdb->posts, $fields, array('ID' => $keep_id));
            clean_post_cache($keep_id);
        }
    }

    /**
     * Take back what carry_details() gave the kept image, where it still holds exactly that: what somebody has written
     * there since stays.
     *
     * @return bool False when something was left.
     */
    private static function take_back_details(object $part, array $data): bool
    {
        global $wpdb;

        $id = (int) $part->object_id;
        clean_post_cache($id);
        $post = get_post($id);
        if (!$post) {
            return true; // gone, and these with it
        }
        $now = array('alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true));
        if ($part->place !== 'alt') {
            $now = array_intersect_key(array('post_excerpt' => (string) $post->post_excerpt, 'post_content' => (string) $post->post_content), array_flip((array) ($data['fields'] ?? array())));
        }
        // Entries from before 1.3.4 only have the start of the text, in their summary, and wrote an alt text without its backslashes.
        $all = implode("\n", $now);
        $as_noted = mb_strlen($all) < 600 && in_array($all, array((string) $part->summary, wp_unslash((string) $part->summary)), true);
        $back = true;
        foreach ($now as $field => $text) {
            if ($text === '') {
                continue;
            }
            if (isset($data['hashes'][$field]) ? md5($text) !== $data['hashes'][$field] : !$as_noted) {
                $back = false;
            } elseif ($field === 'alt') {
                delete_post_meta($id, '_wp_attachment_image_alt');
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the attachment's own caption or description; cache cleared below.
                $wpdb->update($wpdb->posts, array($field => ''), array('ID' => $id));
            }
        }
        clean_post_cache($id);

        return $back;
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
                if (!self::note_other('yoast', (int) $row->id, implode("\n", array_unique($lines)), array('before' => $before, 'after' => $data), $dry_run)) {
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
        // The rest of the same clean-up, or another group of the same run (a Merge all, a bulk action): one line.
        $same_run = self::$run !== '' && ($history[0]['run'] ?? '') === self::$run;
        if (($continuing || $same_run) && isset($history[0]['type']) && $history[0]['type'] === $type) {
            $history[0]['time'] = time();
            $history[0]['count'] = (int) $history[0]['count'] + $count;
            $history[0]['bytes'] = (int) $history[0]['bytes'] + $bytes;
        } else {
            array_unshift($history, array('time' => time(), 'type' => $type, 'count' => $count, 'bytes' => $bytes, 'user' => get_current_user_id(), 'run' => self::$run));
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

    /**
     * Totals for clean-ups since $since (a timestamp), from the Clean-up Log, which has every one (the history
     * above keeps only the latest 100); undone ones aren't counted. count is records removed, runs counts a
     * Merge all or bulk action once.
     *
     * @return array{count:int,bytes:int,runs:int}
     */
    public static function cleanup_totals(int $since = 0): array
    {
        global $wpdb;

        $totals = array('count' => 0, 'bytes' => 0, 'runs' => 0);
        if (self::log_ready()) {
            $table = self::log_table();
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
            $row = $wpdb->get_row($wpdb->prepare("SELECT COALESCE(SUM(CASE WHEN type IN ('repoint', 'disk') THEN 0 ELSE copies END), 0) AS count, COALESCE(SUM(bytes), 0) AS bytes, COUNT(DISTINCT CASE WHEN run <> '' THEN run END) + COALESCE(SUM(CASE WHEN run = '' THEN 1 ELSE 0 END), 0) AS runs FROM {$table} WHERE state <> 'undone' AND created >= %s", self::log_time($since)));
            return $row ? array('count' => (int) $row->count, 'bytes' => (int) $row->bytes, 'runs' => (int) $row->runs) : $totals;
        }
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
        $content = '<p class="privacy-policy-tutorial">' . esc_html__('HONeill Media Duplicate Manager compares the files in your media library to find duplicates. It collects no information about visitors, sets no cookies and sends nothing anywhere, apart from the optional, opt-in usage statistics described in its readme, which hold neither your site\'s address nor anything about visitors. For its clean-up history, its clean-up log and the record of the last background run it stores the user ID of the administrator who ran each. The ID is removed a year after the clean-up, or as soon as WordPress\'s Erase Personal Data tool is used; the Export Personal Data tool covers it too, and everything is removed when the plugin is deleted. If your privacy policy covers the people who manage the site, mention that record.', 'honeill-media-duplicate-manager') . '</p>';
        wp_add_privacy_policy_content(__('HONeill Media Duplicate Manager', 'honeill-media-duplicate-manager'), wp_kses_post($content));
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

        // Whatever the fingerprint table says (it is a cache, shared with HONeill Media Duplicate Guard), the
        // files themselves decide. A file that changed is read again, so the table catches up.
        $keep_hash = (string) hash_file('sha256', $keep_file);
        $old_hash = (string) hash_file('sha256', $old_file);
        Honeill_MDM_Fingerprints::confirm_hash($keep_id, $keep_hash);
        Honeill_MDM_Fingerprints::confirm_hash($old_id, $old_hash);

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
        $language = Honeill_MDM_Fingerprints::language($keep_id);
        $candidate_ids = array_filter($candidate_ids, static function (int $id) use ($language): bool {
            return Honeill_MDM_Fingerprints::language($id) === $language;
        });

        $rows = Honeill_MDM_Fingerprints::rows(array_merge(array($keep_id), $candidate_ids));
        if ($mode === 'similar') {
            $keep_hash = (string) ($rows[$keep_id]->visual_hash ?? '');
            if ($keep_hash === '') {
                return array();
            }
            $max = self::get_visual_distance();

            return array_values(array_filter($candidate_ids, static function (int $id) use ($keep_hash, $max, $rows): bool {
                $hash = (string) ($rows[$id]->visual_hash ?? '');
                return $hash !== '' && self::hamming_distance($keep_hash, $hash) <= $max;
            }));
        }

        $keep_hash = (string) ($rows[$keep_id]->sha256 ?? '');
        if ($keep_hash === '') {
            return array();
        }

        return array_values(array_filter($candidate_ids, static function (int $id) use ($keep_hash, $rows): bool {
            return (string) ($rows[$id]->sha256 ?? '') === $keep_hash;
        }));
    }
}
