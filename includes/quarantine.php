<?php
/**
 * The quarantine: where removed copies wait before they are deleted for good. A copy's files move to a
 * folder of the plugin's own inside the uploads folder, and its record goes to the bin with its file
 * details taken off. Nothing shows it, its ID stays its own, and it can be put back exactly as it was.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Quarantine
{
    private static function get_quarantine_days(): int
    {
        return max(1, min(365, (int) get_option(self::OPT_QUARANTINE_DAYS, self::DEFAULT_QUARANTINE_DAYS)));
    }

    /** One sentence for wherever something has just gone, or is about to go, to quarantine. */
    private static function quarantine_note(): string
    {
        $days = self::get_quarantine_days();
        /* translators: %d: number of days. */
        return sprintf(_n('What goes to quarantine is deleted for good after %d day. Until then it can be undone from the Clean-up Log.', 'What goes to quarantine is deleted for good after %d days. Until then it can be undone from the Clean-up Log.', $days, 'honeill-media-duplicate-manager'), $days);
    }

    private static function is_quarantine_name(string $name): bool
    {
        return preg_match('/^honeill-mdm-quarantine-[a-z0-9]{24}$/', $name) === 1;
    }

    /** @return string[] The post meta that ties an attachment's record to its files. */
    private static function file_meta_keys(): array
    {
        return array('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes');
    }

    /**
     * The quarantine folder's full path: '' if it can't be made, or if there isn't one and $create is false.
     * Its name ends in a random string because the rule in its .htaccess only keeps browsers out on
     * Apache; the empty index file stops a server that lists folders from showing what is inside, and each
     * copy's files sit in a folder with a random name of its own.
     */
    private static function quarantine_dir(bool $create = true): string
    {
        $base = self::uploads_basedir();
        if ($base === '') {
            return '';
        }

        $name = (string) get_option(self::OPT_QUARANTINE_DIR, '');
        if (!self::is_quarantine_name($name)) {
            if (!$create) {
                return '';
            }
            delete_option(self::OPT_QUARANTINE_DIR);
            // add_option() only succeeds once, so two requests at the same moment can't each pick a name.
            add_option(self::OPT_QUARANTINE_DIR, 'honeill-mdm-quarantine-' . strtolower(wp_generate_password(24, false, false)), '', 'no');
            $name = (string) get_option(self::OPT_QUARANTINE_DIR, '');
            if (!self::is_quarantine_name($name)) {
                return '';
            }
        }

        $dir = $base . '/' . $name;
        if (!$create) {
            return is_dir($dir) ? $dir : '';
        }
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return '';
        }
        // phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors -- two small protective files in the plugin's own folder; the random names do the real work if they can't be written.
        if (!file_exists($dir . '/.htaccess')) {
            @file_put_contents($dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        if (!file_exists($dir . '/index.html')) {
            @file_put_contents($dir . '/index.html', '');
        }
        // phpcs:enable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors

        return $dir;
    }

    /**
     * Move one file, never onto another. Both places are on the uploads folder's disk, so this is a rename
     * and takes no time or space.
     * ponytail: no copy-then-delete fallback. If a host ever keeps part of uploads on another disk, the
     * move fails and the copy is simply left where it is.
     */
    private static function move_file(string $from, string $to): bool
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- a file moved within the uploads folder; failure is handled by the caller.
        return !file_exists($to) && @rename($from, $to);
    }

    /**
     * The files that are an attachment's alone, and so can leave with it: every file its details list, less
     * any that is another attachment's own file (common with imported thumbnails, or after regenerating).
     * None at all when another record points at the very same main file.
     *
     * @return string[] Full paths.
     */
    private static function removable_files(int $id): array
    {
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        if ($relative === '' || self::attachment_id_for_file($relative, $id) !== 0) {
            return array();
        }
        $dir = dirname($relative);
        $prefix = ($dir === '.' || $dir === '') ? '' : $dir . '/';

        $files = array_values(array_filter(self::attachment_files($id), static function (string $file) use ($prefix, $id): bool {
            return self::attachment_id_for_file($prefix . wp_basename($file), $id) === 0;
        }));

        return array_merge($files, self::companion_files($files, $prefix, $id));
    }

    /**
     * The WebP and AVIF copies that optimisation plugins make beside an image and each of its sizes:
     * "photo.jpg.webp", or "photo.webp" beside "photo.jpg". No record owns them, so they go with the image.
     * A name that could be another attachment's own file is left where it is.
     *
     * @param string[] $files Full paths of the image's own files.
     * @return string[] Full paths.
     */
    private static function companion_files(array $files, string $prefix, int $id): array
    {
        global $wpdb;

        $found = array();
        $swap_is_safe = array();
        foreach ($files as $file) {
            $stem = (string) preg_replace('/\.[^.\/]+$/', '', $file);
            foreach (array('webp', 'avif') as $type) {
                $appended = $file . '.' . $type;
                if (!in_array($appended, $files, true) && is_file($appended) && self::attachment_id_for_file($prefix . wp_basename($appended), $id) === 0) {
                    $found[] = $appended;
                }
                $swapped = $stem . '.' . $type;
                if ($swapped === $file || in_array($swapped, $files, true) || !is_file($swapped)) {
                    continue;
                }
                if (!isset($swap_is_safe[$type])) {
                    // "photo.webp" could just as well be an image uploaded under that name, with sizes of its own.
                    $main = (string) preg_replace('/(-scaled)?\.[^.\/]+$/', '', (string) get_post_meta($id, '_wp_attached_file', true));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checked just before files move.
                    $swap_is_safe[$type] = $main !== '' && !$wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value LIKE %s AND post_id <> %d LIMIT 1", $wpdb->esc_like($main) . '%.' . $type, $id));
                }
                if ($swap_is_safe[$type]) {
                    $found[] = $swapped;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Write a part to a log entry, then move its files into a new folder in the quarantine. The note of
     * where each file came from is in the log before anything moves, so a request cut short part-way can
     * still be put right.
     *
     * @param string   $kind  attachment | file
     * @param string[] $files Full paths. Ones that aren't on disk are passed over.
     * @param array    $data  Anything else to keep with the part (an attachment's status and file details).
     * @return array{0:int,1:int,2:array}|null The part's ID, the bytes moved and the part's data; null when it
     *         couldn't be done, in which case nothing has moved.
     */
    private static function hold_files(int $entry, string $kind, int $object, string $place, array $files, array $data): ?array
    {
        $base = self::uploads_basedir();
        $moves = array();
        $bytes = 0;
        self::$hold_problem = '';
        foreach (array_unique(array_map('wp_normalize_path', $files)) as $file) {
            if (!is_file($file)) {
                continue;
            }
            // A link, a file kept outside the uploads folder, or two files that would need one name: too unusual to move about.
            // validate_file() is the test item_files() makes before putting a file back, so nothing goes in that couldn't come out.
            $problem = '';
            if ($base === '') {
                $problem = __('The uploads folder couldn\'t be found.', 'honeill-media-duplicate-manager');
            } elseif (strpos($file, $base . '/') !== 0 || validate_file(substr($file, strlen($base) + 1)) !== 0) {
                /* translators: %s: file name. */
                $problem = sprintf(__('%s is outside the uploads folder, so it was left alone.', 'honeill-media-duplicate-manager'), wp_basename($file));
            } elseif (is_link($file)) {
                /* translators: %s: file name. */
                $problem = sprintf(__('%s is a link to another file, so it was left alone.', 'honeill-media-duplicate-manager'), substr($file, strlen($base) + 1));
            } elseif (isset($moves[wp_basename($file)])) {
                /* translators: %s: file name. */
                $problem = sprintf(__('Two of its files are both called %s (in different folders), so they can\'t share the quarantine folder.', 'honeill-media-duplicate-manager'), wp_basename($file));
            }
            if ($problem !== '') {
                self::$hold_problem = $problem;
                return null;
            }
            $size = (int) filesize($file);
            $moves[wp_basename($file)] = array('from' => substr($file, strlen($base) + 1), 'name' => wp_basename($file), 'bytes' => $size);
            $bytes += $size;
        }
        $moves = array_values($moves);
        if (!$entry || (!$moves && $kind === 'file')) {
            self::$hold_problem = $entry ? __('None of its files are on disk.', 'honeill-media-duplicate-manager') : __('The Clean-up Log couldn\'t be written to.', 'honeill-media-duplicate-manager');
            return null;
        }

        $dir = $moves ? self::quarantine_dir() : '';
        if ($moves && $dir === '') {
            self::$hold_problem = __('The quarantine folder couldn\'t be made in the uploads folder. Check that the uploads folder can be written to.', 'honeill-media-duplicate-manager');
            return null;
        }
        $data['dir'] = $dir === '' ? '' : wp_basename($dir);
        $data['token'] = strtolower(wp_generate_password(20, false, false));
        $data['files'] = $moves;
        $lines = array();
        foreach ($moves as $move) {
            $lines[] = $move['name'] . ' (' . (size_format($move['bytes'], 1) ?: '0 B') . ')';
        }

        $part = self::add_part($entry, $kind, 'held', $object, $place, $bytes, wp_check_invalid_utf8(implode("\n", $lines), true), $data);
        if (!$part) {
            self::$hold_problem = __('The Clean-up Log couldn\'t be written to.', 'honeill-media-duplicate-manager');
            return null;
        }

        // Undone or closed since this clean-up last looked: what goes now would never come back.
        if (!self::entry_open($entry)) {
            self::drop_part($part);
            self::$hold_problem = __('The clean-up was undone, or closed, in the Clean-up Log meanwhile.', 'honeill-media-duplicate-manager');
            return null;
        }

        $target = $dir . '/' . $data['token'];
        $ok = !$moves || wp_mkdir_p($target);
        if (!$ok) {
            self::$hold_problem = __('A folder couldn\'t be made in the quarantine folder. Check that the uploads folder can be written to.', 'honeill-media-duplicate-manager');
        }
        foreach ($ok ? $moves : array() as $move) {
            if (!self::move_file($base . '/' . $move['from'], $target . '/' . $move['name'])) {
                $ok = false;
                /* translators: %s: file path inside the uploads folder. */
                self::$hold_problem = sprintf(__('%s couldn\'t be moved. Check that the uploads folder can be written to.', 'honeill-media-duplicate-manager'), $move['from']);
                break;
            }
        }
        if (!$ok) {
            self::release_files($part, $data);
            return null;
        }

        return array($part, $bytes, $data);
    }

    /** Take back a hold that couldn't be completed: whatever had moved goes home, and the part leaves the log. */
    private static function release_files(int $part, array $data): void
    {
        list($base, $held, $files) = self::item_files($data);
        if ($held !== '') {
            foreach ($files as $move) {
                if (is_file($held . '/' . $move['name'])) {
                    self::move_file($held . '/' . $move['name'], $base . '/' . $move['from']);
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- the empty folder just made for this hold.
            @rmdir($held);
        }
        self::drop_part($part);
    }

    /** Take an attachment out of the library, once whatever else is at work has finished (take_away()). @param string[] $files */
    private static function quarantine_attachment(int $entry, int $id, array $files): int
    {
        if (!self::take_turn()) {
            self::$hold_problem = self::turn_text();
            return -1;
        }
        try {
            return self::take_away($entry, $id, $files);
        } finally {
            self::end_turn();
        }
    }

    /**
     * Take an attachment out of the library without deleting it. What is needed to put it back is written
     * to the log entry first. Then the files in $files move to the quarantine folder, the file details come
     * off the record (so that nothing done to the record later can touch a file that has since taken one
     * of those names), and the record goes to the bin.
     *
     * @param string[] $files Full paths: the attachment's own files and nothing another attachment needs. Empty to take the record alone.
     * @return int Bytes moved, or -1 when it couldn't be done, in which case nothing has changed.
     */
    private static function take_away(int $entry, int $id, array $files): int
    {
        global $wpdb;

        self::read_afresh($id);
        $post = get_post($id);
        if (!$entry || !$post || $post->post_type !== 'attachment' || $post->post_status === 'trash') {
            self::$hold_problem = $entry ? __('It is no longer an attachment in the library, or is already in the bin.', 'honeill-media-duplicate-manager') : __('The Clean-up Log couldn\'t be written to.', 'honeill-media-duplicate-manager');
            Honeill_MDM_Logger::warning('quarantine_failed', __('A copy wasn\'t moved to quarantine. The reason is below.', 'honeill-media-duplicate-manager'), array('attachment' => $id, 'reason' => self::$hold_problem));
            return -1;
        }

        // Read again: details that couldn't be read look like none, and what isn't noted here can't be given back.
        wp_cache_delete($id, 'post_meta');
        $data = array('status' => (string) $post->post_status, 'meta' => array());
        $known = true;
        foreach (self::file_meta_keys() as $key) {
            $exists = metadata_exists('post', $id, $key);
            $known = $known && $wpdb->last_error === '';
            if ($exists) {
                $data['meta'][$key] = get_post_meta($id, $key, true);
            }
            // Damaged data, or a detail stored twice, wouldn't be written back as it is: that is kept as it is stored.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the rows themselves are what is wanted.
            $stored = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", $id, $key));
            $known = $known && $wpdb->last_error === '';
            if ($exists && $stored !== array((string) maybe_serialize($data['meta'][$key]))) {
                $data['raw'][$key] = $stored;
            }
        }
        self::$hold_problem = $known ? '' : __('Its file details couldn\'t be read from the database.', 'honeill-media-duplicate-manager');

        $held = !$known ? null : self::hold_files($entry, 'attachment', $id, (string) ($data['meta']['_wp_attached_file'] ?? ''), $files, $data);
        if ($held) {
            self::detach_files($id);
            self::$handling = $id;
            $binned = self::bin_attachment($id, (string) $post->post_status);
            self::$handling = 0;
            if ($binned) {
                return $held[1];
            }
            if (self::reattach($id, $held[2])) {
                self::release_files($held[0], $held[2]);
            }
            self::$hold_problem = __('Its record couldn\'t be put in the bin: another plugin may stop attachments going to the bin.', 'honeill-media-duplicate-manager');
        }
        Honeill_MDM_Logger::error('quarantine_failed', __('A copy couldn\'t be moved to quarantine, so it was left where it is, with nothing changed. The reason is below.', 'honeill-media-duplicate-manager'), array('attachment' => $id, 'reason' => self::$hold_problem));

        return -1;
    }

    /**
     * Move one file that isn't an attachment's record (a leftover size, an original, a file nothing has
     * on record) to quarantine. $owner is the attachment it belongs to, 0 for none.
     *
     * @return int Bytes moved, or -1 when it couldn't be done.
     */
    private static function quarantine_file(int $entry, int $owner, string $file): int
    {
        $base = self::uploads_basedir();
        $file = wp_normalize_path($file);
        $held = self::hold_files($entry, 'file', $owner, $base !== '' && strpos($file, $base . '/') === 0 ? substr($file, strlen($base) + 1) : '', array($file), array());
        return $held ? $held[1] : -1;
    }

    /**
     * Put an attachment's record in the bin, where nothing lists or shows it, and take it off WordPress's
     * own emptying of the bin: the quarantine's clock decides when it goes.
     */
    private static function bin_attachment(int $id, string $status): bool
    {
        global $wpdb;

        if (EMPTY_TRASH_DAYS) {
            wp_trash_post($id);
        } else {
            // This site has switched its bin off, so WordPress would delete the record outright: do what the bin does by hand.
            update_post_meta($id, '_wp_trash_meta_status', $status);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the status of one attachment; its cache is cleared on the next line.
            $wpdb->update($wpdb->posts, array('post_status' => 'trash'), array('ID' => $id));
            clean_post_cache($id);
            self::forget_trashed($id);
        }
        if (get_post_status($id) !== 'trash') {
            return false;
        }
        delete_post_meta($id, '_wp_trash_meta_time');

        return true;
    }

    /** Give a record back the file details that were taken off it. False when the database didn't take them all. */
    private static function reattach(int $id, array $data): bool
    {
        global $wpdb;

        $back = true;
        foreach ((array) ($data['meta'] ?? array()) as $key => $value) {
            if (in_array($key, self::file_meta_keys(), true)) {
                $raw = (array) ($data['raw'][$key] ?? array());
                if ($raw) {
                    delete_post_meta($id, $key);
                } else {
                    update_post_meta($id, $key, wp_slash($value));
                }
                foreach ($raw as $stored) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- written byte for byte, which update_post_meta() can't do; the cache is cleared below.
                    $wpdb->insert($wpdb->postmeta, array('post_id' => $id, 'meta_key' => $key, 'meta_value' => $stored));
                }
                wp_cache_delete($id, 'post_meta');
                $back = metadata_exists('post', $id, $key) && $back;
            }
        }

        return $back;
    }

    /**
     * Where a quarantined attachment's files belong and where they are held.
     *
     * @return array{0:string,1:string,2:array<int,array{from:string,name:string,bytes:int}>} The uploads folder, the
     *         folder holding the files ('' when none were moved or the record can't be trusted) and the files.
     */
    private static function item_files(array $data): array
    {
        $dir = (string) ($data['dir'] ?? '');
        $token = (string) ($data['token'] ?? '');
        $base = self::uploads_basedir();
        $held = $base !== '' && self::is_quarantine_name($dir) && preg_match('/^[a-z0-9]{20}$/', $token) ? $base . '/' . $dir . '/' . $token : '';

        $files = array();
        foreach ((array) ($data['files'] ?? array()) as $move) {
            $from = is_array($move) ? (string) ($move['from'] ?? '') : '';
            $name = is_array($move) ? (string) ($move['name'] ?? '') : '';
            // Paths from the log are checked like any other input: inside the uploads folder, and nothing that climbs out of it.
            if ($from === '' || $name === '' || validate_file($from) !== 0 || wp_basename($name) !== $name) {
                return array($base, '', array());
            }
            $files[] = array('from' => $from, 'name' => $name, 'bytes' => (int) ($move['bytes'] ?? 0));
        }

        return array($base, $held, $files);
    }

    /**
     * Why a quarantined attachment can't be put back right now, or '' if it can.
     *
     * @return string gone (its record no longer exists) | unreadable (the log's note of it can't be read) |
     *                taken (another file now has one of its names) | missing (one of its files has disappeared)
     */
    private static function restore_problem(object $part): string
    {
        $data = self::part_data($part);
        if (!$data) {
            return 'unreadable';
        }
        if ($part->kind === 'attachment' && get_post_type((int) $part->object_id) !== 'attachment') {
            return 'gone';
        }
        list($base, $held, $files) = self::item_files($data);
        if (!$files && !empty($data['files'])) {
            return 'unreadable';
        }
        foreach ($files as $move) {
            $home = $base . '/' . $move['from'];
            if ($held !== '' && is_file($held . '/' . $move['name'])) {
                if (file_exists($home)) {
                    return 'taken';
                }
            } elseif (!is_file($home) || (int) filesize($home) !== $move['bytes']) {
                // Not in quarantine and not at home either (a file that is already home, from an attempt cut short, is fine).
                return 'missing';
            }
        }

        return '';
    }

    private static function restore_problem_text(string $problem, string $file): string
    {
        $name = $file !== '' ? wp_basename($file) : __('a copy', 'honeill-media-duplicate-manager');
        switch ($problem) {
            case 'taken':
                /* translators: %s: file name. */
                return sprintf(__('%s can\'t be put back because another file now has one of its names. Rename or remove that file, then try again.', 'honeill-media-duplicate-manager'), $name);
            case 'missing':
                /* translators: %s: file name. */
                return sprintf(__('%s can\'t be put back because one of its files is no longer in the quarantine folder.', 'honeill-media-duplicate-manager'), $name);
            case 'gone':
                /* translators: %s: file name. */
                return sprintf(__('%s can\'t be put back because its record has been deleted for good.', 'honeill-media-duplicate-manager'), $name);
            case 'failed':
                /* translators: %s: file name. */
                return sprintf(__('%s couldn\'t be moved back. Check that the uploads folder can be written to.', 'honeill-media-duplicate-manager'), $name);
            case 'refused':
                /* translators: %s: file name. */
                return sprintf(__('%s is back in its folder, but the database refused its details.', 'honeill-media-duplicate-manager'), $name);
        }
        /* translators: %s: file name. */
        return sprintf(__('%s can\'t be put back because the log\'s note of where it was can\'t be read.', 'honeill-media-duplicate-manager'), $name);
    }

    /**
     * Put a quarantined attachment back: its files to where they were, its file details onto its record,
     * and (unless WordPress is already doing so) its record out of the bin.
     *
     * @return string '' when done, otherwise why not (see restore_problem(), plus "failed": a file wouldn't move, and
     *                "refused": the database wouldn't take its details). Its part stays as it was then, to try again.
     */
    private static function restore_item(object $part, bool $untrash = true): string
    {
        self::read_afresh((int) $part->object_id);
        $problem = self::restore_problem($part);
        if ($problem !== '') {
            return $problem;
        }
        $data = self::part_data($part);
        $id = (int) $part->object_id;
        list($base, $held, $files) = self::item_files($data);

        $moved = array();
        foreach ($files as $move) {
            if ($held === '' || !is_file($held . '/' . $move['name'])) {
                continue;
            }
            $home = $base . '/' . $move['from'];
            if (!wp_mkdir_p(dirname($home)) || !self::move_file($held . '/' . $move['name'], $home)) {
                foreach ($moved as $back) {
                    self::move_file($base . '/' . $back['from'], $held . '/' . $back['name']);
                }
                return 'failed';
            }
            $moved[] = $move;
        }
        if ($held !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- this copy's own folder in the quarantine, now empty.
            @rmdir($held);
        }

        if ($part->kind !== 'attachment') {
            self::set_part((int) $part->id, 'restored');
            return '';
        }

        if (!self::reattach($id, $data)) {
            return 'refused';
        }
        if ($untrash && get_post_status($id) === 'trash') {
            self::$handling = $id;
            wp_untrash_post($id);
            self::$handling = 0;
            if (($data['status'] ?? '') === 'private') {
                wp_update_post(array('ID' => $id, 'post_status' => 'private'));
            }
        }
        clean_post_cache($id);
        self::set_part((int) $part->id, 'restored');

        return '';
    }

    /**
     * Delete a quarantined attachment for good: its files in the quarantine folder, then its record,
     * provided the record is still in the bin with its file details off, as the quarantine left it.
     *
     * @return int Bytes freed.
     */
    private static function purge_item(object $part): int
    {
        global $wpdb;

        $id = (int) $part->object_id;
        list(, $held, $files) = self::item_files(self::part_data($part));

        $freed = 0;
        if ($held !== '') {
            foreach ($files as $move) {
                $file = $held . '/' . $move['name'];
                if (is_file($file)) {
                    $size = (int) filesize($file);
                    wp_delete_file($file);
                    $freed += file_exists($file) ? 0 : $size;
                }
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- this copy's own folder in the quarantine, now empty.
            @rmdir($held);
        }

        if ($part->kind === 'attachment' && $id !== self::$handling && get_post_type($id) === 'attachment' && get_post_status($id) === 'trash' && !metadata_exists('post', $id, '_wp_attached_file') && $wpdb->last_error === '') {
            self::$handling = $id;
            wp_delete_attachment($id, true);
            self::$handling = 0;
        }
        // Last: cut short before this, it is still down as held, and the next attempt finishes it.
        self::set_part((int) $part->id, 'deleted');
        if ($freed > 0) {
            update_option(self::OPT_FREED, (int) get_option(self::OPT_FREED, 0) + $freed, false);
        }

        return $freed;
    }

    /**
     * Quarantined copies of an attachment (there is normally one at most).
     *
     * @return object[]
     */
    private static function held_parts_of(int $attachment): array
    {
        global $wpdb;

        if (!self::log_ready()) {
            return array();
        }
        $table = self::parts_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; the value is prepared.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE kind = 'attachment' AND object_id = %d AND state = 'held'", $attachment));
        return is_array($rows) ? $rows : array();
    }

    /**
     * Something other than this plugin is deleting an attachment for good (the media bin being emptied,
     * another plugin). If it was in quarantine, its quarantined files go with it.
     */
    public static function on_delete_attachment($post_id): void
    {
        $post_id = (int) $post_id;
        if ($post_id === self::$handling) {
            return;
        }
        foreach (self::held_parts_of($post_id) as $part) {
            self::$handling = $post_id;
            self::purge_item($part);
            self::$handling = 0;
        }
    }

    /**
     * "Restore" in WordPress's media bin, on an attachment that is in quarantine: its files and file
     * details go back first. If they can't, the restore is refused, because the record would come back
     * with nothing behind it.
     */
    public static function on_pre_untrash($check, $post)
    {
        if ($check !== null || !is_object($post) || ($post->post_type ?? '') !== 'attachment' || (int) $post->ID === self::$handling) {
            return $check;
        }
        foreach (self::held_parts_of((int) $post->ID) as $part) {
            if (self::restore_item($part, false) !== '') {
                return false;
            }
        }
        return $check;
    }

    /**
     * Finish with a log entry: what it holds in quarantine is deleted for good, and what undo needed is
     * emptied. A copy that has left the bin by some other route gets its files back instead; if they can't
     * go back, they stay in the quarantine folder and the entry is marked "stuck" until a person deletes them.
     *
     * @param bool $stuck Also delete the files of copies that couldn't be given back (only when a person asks).
     * @return int Bytes freed, or -1 when the database couldn't be read: the entry is then left for another time.
     */
    private static function close_entry(int $id, bool $stuck = false): int
    {
        global $wpdb;

        $freed = 0;
        $parts = self::get_parts($id);
        if (!$parts && $wpdb->last_error !== '') {
            return -1;
        }
        foreach ($parts as $part) {
            if ($part->kind === 'change') {
                continue;
            }
            if ($part->state === 'stuck' && $stuck) {
                $freed += self::purge_item($part);
            }
            if ($part->state !== 'held') {
                continue;
            }
            $status = $part->kind === 'attachment' ? get_post_status((int) $part->object_id) : false;
            if ($status === false && $wpdb->last_error !== '') {
                return -1;
            }
            if ($status !== false && $status !== 'trash') {
                $problem = self::restore_item($part, false);
                if ($problem !== '') {
                    self::set_part((int) $part->id, 'stuck', true);
                    Honeill_MDM_Logger::warning('quarantine_stuck', __('A quarantined copy was taken out of the bin by something else, and its files couldn\'t be put back beside it. They are still in the quarantine folder: see the entry in the Clean-up Log.', 'honeill-media-duplicate-manager'), array('attachment' => (int) $part->object_id, 'entry' => $id, 'reason' => $problem));
                }
                continue;
            }
            $freed += self::purge_item($part);
        }

        $parts = self::parts_table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; the value is prepared.
        $wpdb->query($wpdb->prepare("UPDATE {$parts} SET data = NULL WHERE cleanup_id = %d AND state <> 'stuck'", $id));
        $stuck_left = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$parts} WHERE cleanup_id = %d AND state = 'stuck'", $id));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        self::set_entry_state($id, $stuck_left ? 'stuck' : 'final');

        return $freed;
    }

    /**
     * Whether the image a clean-up's copies were merged into is no longer there, record and file: what it holds in
     * quarantine may then be the last of the picture. One that was itself merged into another since counts as that one.
     */
    private static function kept_image_gone(object $entry): bool
    {
        global $wpdb;

        $keep = (int) $entry->keep_id;
        if (!$keep || $entry->type === 'disk') {
            return false;
        }
        $log = self::log_table();
        $parts = self::parts_table();
        for ($i = 0; $i < 10 && !self::is_usable($keep); $i++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; the value is prepared.
            $keep = (int) $wpdb->get_var($wpdb->prepare("SELECT c.keep_id FROM {$parts} p INNER JOIN {$log} c ON c.id = p.cleanup_id WHERE p.kind = 'attachment' AND p.object_id = %d AND p.state IN ('held', 'deleted') AND c.type = 'merge' ORDER BY p.id DESC LIMIT 1", $keep));
            if (!$keep) {
                return true;
            }
        }

        return $i === 10;
    }

    /**
     * Close log entries until the time is up. Unless one is asked for by itself, those whose kept image has gone are left
     * for a person to undo or delete.
     *
     * @param string $which  expired (past their date: what the daily job does) | all (everything that holds
     *                       something in quarantine) | an entry's ID
     * @param bool   $ticked That entry was one of several ticked in the log.
     * @return array{left:int,closed:int,freed:int,kept:int} "left" is how many are still to do, "kept" how many were left for a person.
     */
    private static function purge_entries(string $which, float $deadline, bool $ticked = false): array
    {
        global $wpdb;

        $result = array('left' => 0, 'closed' => 0, 'freed' => 0, 'kept' => 0);
        if (!self::log_ready()) {
            return $result;
        }
        $table = self::log_table();
        // An entry made in the last minute may still be having copies added to it by a merge in progress.
        $args = array(self::log_time(time() - MINUTE_IN_SECONDS));
        if ($which === 'expired') {
            $where = "state = 'active' AND created < %s AND expires < %s";
            $args[] = self::log_time(time());
        } elseif ($which === 'all') {
            $where = "state IN ('active', 'stuck') AND created < %s AND type <> 'repoint'";
        } else {
            $where = "state IN ('active', 'stuck') AND created < %s AND id = %d";
            $args[] = (int) $which;
        }
        if (self::merge_run_busy()) {
            // Nor may anything that a "Merge all" run is still at work on go.
            $where .= ' AND run <> %s';
            $args[] = (string) (self::get_job()['run'] ?? '');
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table; $where is one of the fixed strings above and every value is a placeholder.
        $last = 0;
        do {
            $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE {$where} AND id > %d ORDER BY id ASC LIMIT 25", array_merge($args, array($last)))));
            foreach ($ids as $id) {
                $last = $id;
                $entry = $ticked || !ctype_digit($which) ? self::get_entry($id) : null;
                if ($entry && self::kept_image_gone($entry)) {
                    $result['kept']++;
                } else {
                    // -1 too while something else is at work, perhaps on this very entry.
                    $freed = self::take_turn(5) ? self::close_entry($id, $which !== 'expired') : -1;
                    self::end_turn();
                    $result['freed'] += max(0, $freed);
                    $result['closed'] += $freed < 0 ? 0 : 1;
                }
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        } while ($ids);
        $result['left'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE {$where} AND id > %d", array_merge($args, array($last))));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter

        if ($result['closed'] > 0) {
            Honeill_MDM_Logger::info('quarantine_emptied', 'Quarantined copies deleted for good.', array('which' => $which, 'entries' => $result['closed'], 'bytes' => $result['freed'], 'left' => $result['left']));
        }

        return $result;
    }

    /** The daily job: delete for good whatever has been in quarantine for its full time, carrying on a minute later if there is a lot. */
    public static function purge_expired(): void
    {
        $result = self::purge_entries('expired', microtime(true) + self::SCAN_TIME_BUDGET);
        if ($result['left'] > 0 && !wp_next_scheduled('honeill_mdm_purge')) {
            wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'honeill_mdm_purge');
        }
    }

    /**
     * What is in quarantine now.
     *
     * @return array{entries:int,files:int,bytes:int,next:int,overdue:int} "next" is when the first of it is due to be
     *         deleted for good (a timestamp, 0 for none); "overdue" is how many entries are past their date.
     */
    private static function quarantine_totals(): array
    {
        global $wpdb;

        $totals = array('entries' => 0, 'files' => 0, 'bytes' => 0, 'next' => 0, 'overdue' => 0);
        if (!self::log_ready()) {
            return $totals;
        }
        $table = self::log_table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; no input.
        $row = $wpdb->get_row($wpdb->prepare("SELECT COUNT(*) AS entries, COALESCE(SUM(files), 0) AS files, COALESCE(SUM(bytes), 0) AS bytes, MIN(CASE WHEN expires >= %s THEN expires END) AS next FROM {$table} WHERE state IN ('active', 'stuck') AND type <> 'repoint'", self::log_time(time())));
        if ($row) {
            $totals = array('entries' => (int) $row->entries, 'files' => (int) $row->files, 'bytes' => (int) $row->bytes, 'next' => $row->next ? (int) strtotime($row->next . ' UTC') : 0, 'overdue' => 0);
            // Those left for a person to decide about aren't late. ponytail: the first 200 are looked at, enough to know whether any is.
            $totals['overdue'] = count(array_filter((array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE state = 'active' AND expires < %s ORDER BY id ASC LIMIT 200", self::log_time(time() - DAY_IN_SECONDS))), static function (object $entry): bool {
                return !self::kept_image_gone($entry);
            }));
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return $totals;
    }
}
