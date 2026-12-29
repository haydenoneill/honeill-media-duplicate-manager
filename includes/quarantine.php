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
        if (!self::is_quarantine_name($name) && $create) {
            // Not from the cache: a request that waited its turn can have it from before the first one made the folder.
            wp_cache_delete('notoptions', 'options');
            wp_cache_delete(self::OPT_QUARANTINE_DIR, 'options');
            $name = (string) get_option(self::OPT_QUARANTINE_DIR, '');
        }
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
     * The files that are an attachment's alone, and so can leave with it: every file its details list, less any that
     * another attachment has on record too. None at all when another record points at the very same main file, or when the
     * database can't say.
     *
     * @return string[] Full paths.
     */
    private static function removable_files(int $id): array
    {
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        $dir = dirname($relative);
        $prefix = $dir === '.' || $dir === '' ? '' : $dir . '/';
        $others = $relative === '' ? null : self::relatives($prefix, self::file_stems($id), $id);
        $twins = array_filter((array) $others, static function (string $main) use ($relative): bool {
            return strtolower($main) === strtolower($relative) && self::one_file(self::uploads_basedir() . '/' . $main, self::uploads_basedir() . '/' . $relative);
        });
        if ($others === null || $twins) {
            return array();
        }
        $files = self::not_on_record(self::attachment_files($id), $others);

        return array_merge($files, self::companion_files($files, $prefix, $id));
    }

    /**
     * The attachments that may have a file with one of these names on record, going by their own: another record of the same
     * image, also where one of the two was cropped; the image that a size belongs to which an import made an item of; and an
     * item made of a size of the image.
     *
     * @param string   $prefix The folder they are in, as "2024/05/", '' for the uploads folder itself.
     * @param string[] $stems  Names without their extension, the image's own first (file_stems()).
     * @param int      $not_id The image they are of, 0 for none.
     * @return array<int,string>|null Their main files in the uploads folder, by ID. Null when the database can't say.
     */
    private static function relatives(string $prefix, array $stems, int $not_id = 0): ?array
    {
        global $wpdb;

        $names = array_map(static function (string $stem): string {
            return (string) preg_replace('/(?<=.)' . self::NAME_ADDED . '$/i', '', $stem);
        }, $stems);
        // Not every size is named by its measurements: "photo-square" may be one of "photo".
        for ($name = $names[0] ?? ''; preg_match('/^(.+)[-_. ]/s', $name, $m); $name = $m[1]) {
            $names[] = $m[1];
        }
        if (!$names) {
            return array();
        }

        $like = array();
        $either = array();
        foreach (array_unique($names) as $name) {
            array_push($like, $wpdb->esc_like($prefix . $name) . '.%', $wpdb->esc_like($prefix . $name) . '-%');
            $either[] = preg_quote($prefix . $name, '/');
        }
        $any = implode(' OR ', array_fill(0, count($like), 'meta_value LIKE %s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- checked just before files move; one placeholder for each name.
        $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND post_id <> %d AND ({$any})", array_merge(array($not_id), $like)));
        if (self::unanswered()) {
            return null;
        }
        // "photo-1.jpg" is another upload, and there can be thousands of those: only the details of the others are read.
        $others = preg_grep('/^(?:' . implode('|', $either) . ')' . self::NAME_ADDED . '\.[^.\/]+$/i', array_column($rows, 'meta_value', 'post_id')) ?: array();
        foreach (array_keys($others) as $other) {
            wp_cache_delete($other, 'post_meta');
        }
        update_meta_cache('post', array_keys($others));

        return self::unanswered() ? null : $others;
    }

    /**
     * Those of these files that none of these attachments has on record. By name, as they are all in one folder.
     *
     * @param string[]          $files  Full paths.
     * @param array<int,string> $others What relatives() gives.
     * @return string[]
     */
    private static function not_on_record(array $files, array $others): array
    {
        $theirs = array();
        foreach ($others as $other => $main) {
            foreach (array_merge(array(self::uploads_basedir() . '/' . $main), self::attachment_files($other)) as $file) {
                $theirs[strtolower(wp_basename($file))][] = $file;
            }
        }

        return array_values(array_filter($files, static function (string $file) use ($theirs): bool {
            foreach ($theirs[strtolower(wp_basename($file))] ?? array() as $their) {
                if (self::one_file($file, $their)) {
                    return false;
                }
            }
            return true;
        }));
    }

    /** Whether two names that differ by capitals at most are of one file. Where the disk tells them apart, "IMG_1.JPG" beside "img_1.jpg" is another. */
    private static function one_file(string $one, string $two): bool
    {
        return wp_basename($one) === wp_basename($two) || !is_file($one) || !is_file($two) || fileinode($one) === fileinode($two);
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
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the rows themselves are what is wanted.
            $stored = $wpdb->get_col($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", $id, $key));
            $known = $known && !self::unanswered();
            if ($stored) {
                $data['meta'][$key] = get_post_meta($id, $key, true);
                $known = $known && ($data['meta'][$key] !== '' || (string) $stored[0] === ''); // WordPress has a question of its own for them
                // Damaged data, or a detail stored twice, wouldn't be written back as it is: that is kept as it is stored.
                if ($stored !== array((string) maybe_serialize($data['meta'][$key]))) {
                    $data['raw'][$key] = $stored;
                }
            }
        }
        $data['orphan'] = !file_exists((string) get_attached_file($id));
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

    /**
     * Take the file details off a record, so that deleting it deletes no files. Here and in reattach() straight in the
     * database: Polylang repeats whatever WordPress's own functions do to these fields on the image's records in the
     * other languages, and those use the same files.
     */
    private static function detach_files(int $id, string $but = ''): void
    {
        global $wpdb;

        foreach (array_diff(self::file_meta_keys(), array($but)) as $key) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one record's rows; its cache is cleared below.
            $wpdb->delete($wpdb->postmeta, array('post_id' => $id, 'meta_key' => $key));
        }
        wp_cache_delete($id, 'post_meta');
    }

    /** Give a record back the file details that were taken off it. False when the database didn't take them all. */
    private static function reattach(int $id, array $data): bool
    {
        global $wpdb;

        // Its file stayed with another record, and the sizes were made again meanwhile: a translation plugin repeats that on
        // this one, in the bin or not, and those are the ones on disk.
        $now = empty($data['files']) ? get_post_meta($id, '_wp_attachment_metadata', true) : '';
        $but = is_array($now) && !empty($now['file']) && $now['file'] === ($data['meta']['_wp_attached_file'] ?? '') ? '_wp_attachment_metadata' : '';
        self::detach_files($id, $but);
        $back = true;
        foreach (array_intersect_key((array) ($data['meta'] ?? array()), array_flip(array_diff(self::file_meta_keys(), array($but)))) as $key => $value) {
            // Byte for byte where it was noted that way: damaged, or stored twice.
            foreach ((array) ($data['raw'][$key] ?? array()) ?: array((string) maybe_serialize($value)) as $stored) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
                $back = $wpdb->insert($wpdb->postmeta, array('post_id' => $id, 'meta_key' => $key, 'meta_value' => $stored)) && $back;
            }
        }
        wp_cache_delete($id, 'post_meta');

        return $back;
    }

    /**
     * Until 1.3.4, taking away one language's record of an image took the file details off its records in the other
     * languages too, on a site where Polylang keeps them in step. The log still has them: the records get them back, and
     * so do the notes about those that went to quarantine without any.
     */
    private static function mend_translations(): void
    {
        global $wpdb;

        $table = self::parts_table();
        $mended = array();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- once, at the update; the plugin's own table and WordPress's, and values are prepared.
        $parts = (array) $wpdb->get_results("SELECT b.object_id AS twin, p.* FROM {$table} p
            INNER JOIN {$wpdb->term_relationships} a ON a.object_id = p.object_id
            INNER JOIN {$wpdb->term_taxonomy} t ON t.term_taxonomy_id = a.term_taxonomy_id AND t.taxonomy = 'post_translations'
            INNER JOIN {$wpdb->term_relationships} b ON b.term_taxonomy_id = a.term_taxonomy_id AND b.object_id <> a.object_id
            LEFT JOIN {$wpdb->postmeta} m ON m.post_id = b.object_id AND m.meta_key = '_wp_attached_file'
            WHERE p.kind = 'attachment' AND p.state = 'held' AND m.meta_id IS NULL ORDER BY p.id ASC");
        foreach ($parts as $part) {
            $id = (int) $part->twin;
            $known = array_intersect_key(self::part_data($part), array('meta' => 1, 'raw' => 1));
            if (empty($known['meta']['_wp_attached_file']) || get_post_type($id) !== 'attachment' || metadata_exists('post', $id, '_wp_attached_file')) {
                continue;
            }
            $ours = self::held_parts_of($id);
            foreach ($ours as $other) {
                $data = self::part_data($other);
                if ($data && empty($data['meta']['_wp_attached_file'])) {
                    $mended[] = $wpdb->update($table, array('place' => $part->place, 'data' => self::pack_data($known + $data)), array('id' => (int) $other->id)) ? $id : 0;
                }
            }
            if (!$ours && self::reattach($id, $known)) {
                $mended[] = $id;
            }
        }

        // Where the one that was taken away has been deleted for good since, the log only knows its file. The others were made
        // from it, address and all, and that says whose file it is. Their sizes can be made again.
        $gone = "FROM {$table} WHERE kind = 'attachment' AND state = 'deleted' AND place";
        $bare = $wpdb->get_var("SELECT 1 {$gone} <> '' LIMIT 1") ? (array) $wpdb->get_results("SELECT o.ID, o.guid FROM {$wpdb->posts} o LEFT JOIN {$wpdb->postmeta} m ON m.post_id = o.ID AND m.meta_key = '_wp_attached_file' WHERE o.post_type = 'attachment' AND m.meta_id IS NULL") : array();
        $folder = preg_replace('/^https?:/', '', (string) wp_get_upload_dir()['baseurl']) . '/';
        foreach ($bare as $post) {
            $address = (string) preg_replace('/^https?:/', '', (string) $post->guid);
            $first = strpos($address, $folder) === 0 ? substr($address, strlen($folder)) : ''; // as it was uploaded: a big one is scaled then
            $place = $first === '' ? '' : (string) $wpdb->get_var($wpdb->prepare("SELECT place {$gone} IN (%s, %s, %s) LIMIT 1", $first, preg_replace('/(\.[^.\/]+)$/', '-scaled$1', $first), preg_replace('/(\.[^.\/]+)$/', '-rotated$1', $first)));
            $there = $place !== '' && (is_file(self::uploads_basedir() . '/' . $place) || $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$table} WHERE place = %s AND kind = 'file' AND state = 'held' LIMIT 1", $place)));
            if ($there && !self::held_parts_of((int) $post->ID) && self::reattach((int) $post->ID, array('meta' => array('_wp_attached_file' => $place)))) {
                $mended[] = (int) $post->ID;
            }
        }

        $mended = array_values(array_unique(array_filter($mended)));
        foreach ($mended as $id) {
            self::fetch_files($id);
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ($mended) {
            Honeill_MDM_Logger::warning('translations_mended', __('Images had lost their file details when their record in another language was removed. They have them back.', 'honeill-media-duplicate-manager'), array('attachments' => $mended));
        }
    }

    /**
     * Until 1.3.4, an item that an import had made of an image's size or original took that file along when it went, and a disk
     * clean-up could take one that had been made again since it was listed. The images in the library that still have such a
     * file on record get it back.
     */
    private static function mend_sizes(): void
    {
        global $wpdb;

        $table = self::parts_table();
        $bare = static function (string $file): string {
            return strtolower((string) preg_replace('/(?<=[^\/])' . self::NAME_ADDED . '\.[^.\/]+$/i', '', $file));
        };
        $names = array();
        $held = array();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- once, at the update; the plugin's own table and WordPress's, and values are prepared.
        foreach ((array) $wpdb->get_col("SELECT place FROM {$table} WHERE state = 'held' AND kind IN ('attachment', 'file') AND bytes > 0") as $place) {
            $held[self::uploads_basedir() . '/' . $place] = true;
            // As in relatives(): "photo-square" may be a size of "photo".
            for ($name = $bare($place); !isset($names[$name]); $name = $m[1] ?? $name) {
                $names[$name] = true;
                preg_match('/^((?:.*\/)?[^\/]+)[-_. ][^\/]*$/s', $name, $m);
            }
        }
        $mended = array();
        $last = 0;
        do {
            $rows = !$names ? array() : (array) $wpdb->get_results($wpdb->prepare("SELECT p.ID, m.meta_value FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file' WHERE p.ID > %d AND p.post_type = 'attachment' AND p.post_status <> 'trash' ORDER BY p.ID ASC LIMIT 5000", $last));
            foreach ($rows as $row) {
                $last = (int) $row->ID;
                if (isset($names[$bare((string) $row->meta_value)])) {
                    // Most have none of the files that are held, and are done with here, without a question to the disk or the database.
                    if (array_intersect_key(array_flip(self::attachment_files($last)), $held) && self::fetch_files($last)) {
                        $mended[] = $last;
                    }
                    self::read_afresh($last); // there can be thousands, so none stays in memory
                }
            }
        } while (count($rows) === 5000);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ($mended) {
            Honeill_MDM_Logger::warning('sizes_mended', __('Images had lost files that went to quarantine with another item. They have them back.', 'honeill-media-duplicate-manager'), array('attachments' => $mended));
        }
    }

    /**
     * Files that an attachment has on record go back where they were, if a disk clean-up put them in quarantine while no
     * record named them, or an item that an import had made of one of its sizes took that along.
     *
     * What went before the attachment was uploaded isn't its own, and nor is an item uploaded after it had gone itself: each
     * is another picture, under a name that was free at the time.
     *
     * @param string $went When it went to quarantine, if it is just back.
     * @return bool Whether there were any.
     */
    private static function fetch_files(int $id, string $went = '9999-12-31 23:59:59'): bool
    {
        global $wpdb;

        $table = self::parts_table();
        $log = self::log_table();
        $base = self::uploads_basedir() . '/';
        $came = max('1000-01-01 00:00:00', (string) get_post_field('post_date_gmt', $id, 'raw'));
        $fetched = false;
        foreach (self::attachment_files($id) as $file) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; values are prepared.
            $part = file_exists($file) ? null : $wpdb->get_row($wpdb->prepare("SELECT p.* FROM {$table} p INNER JOIN {$log} c ON c.id = p.cleanup_id LEFT JOIN {$wpdb->posts} o ON o.ID = p.object_id WHERE p.place = %s AND p.state = 'held' AND c.created >= %s AND (p.kind = 'file' OR (p.kind = 'attachment' AND p.bytes > 0 AND o.post_date_gmt <= %s)) ORDER BY p.id DESC LIMIT 1", mb_substr(substr($file, strlen($base)), 0, 191), $came, $went));
            if ($part && $part->kind === 'attachment') {
                // files_home() has nothing against a quarantine folder that isn't there (a site copied without it): the file has to be.
                $fetched = (self::files_home($part) && file_exists($file) && self::hand_over_files($part, null)) || $fetched;
            } elseif ($part && self::restore_item($part) === '') {
                self::bump_entry((int) $part->cleanup_id, 0, -1, 0, -(int) $part->bytes);
                $fetched = true;
            }
        }

        return $fetched;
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
     *                taken (another file now has one of its names) | missing (its file, or one of them, has disappeared) |
     *                later:{ID} (that clean-up has put it in quarantine since, and has to be undone first) | unanswered (by the database)
     */
    private static function restore_problem(object $part): string
    {
        $data = self::part_data($part);
        if (!$data) {
            return 'unreadable';
        }
        $GLOBALS['wpdb']->last_error = '';
        if ($part->kind === 'attachment' && get_post_type((int) $part->object_id) !== 'attachment') {
            return self::unanswered() ? 'unanswered' : 'gone';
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
                return self::missing_or_later($home, $part);
            }
        }
        $other = self::held_on_same_file($part, true);
        if (self::unanswered()) {
            return 'unanswered';
        }
        if ($other) {
            return self::restore_problem($other);
        }

        // One that went without its file, which another record needed or which was to stay, may have none to come back to now.
        $file = $files || ($data['orphan'] ?? true) ? '' : self::file_of((int) $part->object_id, $data);
        return $file === '' || file_exists($file) ? '' : self::missing_or_later($file, $part);
    }

    /** Where an attachment's file is, as get_attached_file() works it out, also while its details are off the record. */
    private static function file_of(int $id, array $data): string
    {
        if (metadata_exists('post', $id, '_wp_attached_file')) {
            return (string) get_attached_file($id);
        }
        $file = (string) ($data['meta']['_wp_attached_file'] ?? '');
        if ($file !== '' && !path_is_absolute($file)) {
            $file = self::uploads_basedir() . '/' . $file;
        }

        return (string) apply_filters('get_attached_file', $file, $id); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter: files can be kept elsewhere.
    }

    /** What restore_problem() says of a file that isn't where it was: whether another clean-up has it. */
    private static function missing_or_later(string $file, object $part): string
    {
        global $wpdb;

        $table = self::parts_table();
        $file = wp_normalize_path($file);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE state = 'held' AND bytes > 0 AND cleanup_id <> %d AND summary LIKE %s ORDER BY id DESC", (int) $part->cleanup_id, '%' . $wpdb->esc_like(wp_basename($file) . ' (') . '%'));
        if (self::unanswered()) {
            return 'unanswered';
        }
        foreach ($rows as $other) {
            list($base, , $files) = self::item_files(self::part_data($other));
            if (in_array($file, array_map(static function (array $move) use ($base): string { return $base . '/' . $move['from']; }, $files), true)) {
                return 'later:' . (int) $other->cleanup_id;
            }
        }

        return 'missing';
    }

    /**
     * Whether the last question to the database failed: an empty answer isn't a no then. To be asked right after a question
     * of the plugin's own, as a filter of another plugin's can fail with one every time a path is read.
     *
     * @phpstan-impure
     */
    private static function unanswered(): bool
    {
        return $GLOBALS['wpdb']->last_error !== '';
    }

    /** Whether a record has a file at the moment, asked of the database itself: metadata_exists() lets other plugins ask theirs, and unanswered() would hear of those. */
    private static function names_a_file(int $id): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- asked just before files go, and unanswered() has to be about this very question.
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_attached_file' LIMIT 1", $id));
    }

    /**
     * An image has a record in each language on a translated site, all on one file, which leaves with the last of them. So
     * one that went without it can need it back, and needs it kept when that last one is deleted for good.
     *
     * @param bool $with True for the record in quarantine that the file of $part went with, false for one that went without.
     * @return object|null Null too when the database couldn't say: see unanswered().
     */
    private static function held_on_same_file(object $part, bool $with): ?object
    {
        global $wpdb;

        $wpdb->last_error = '';
        $place = (string) $part->place;
        if ($part->kind !== 'attachment' || $place === '' || ((int) $part->bytes > 0) === $with) {
            return null;
        }
        $table = self::parts_table();
        // Where a translation plugin doesn't repeat a crop, the file of one that went before can be among the older ones of $part.
        $places = self::whole_images($place, $with ? array() : array_column((array) (self::part_data($part)['files'] ?? array()), 'from'));
        $in = implode(', ', array_fill(0, count($places), '%s'));
        // The first to go with a file after $part went, or whichever went just before it: a later upload can have had the same name.
        $rest = $with ? 'id > %d AND bytes > 0 ORDER BY id ASC' : 'id < %d ORDER BY id DESC';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix, one placeholder for each place, and one of the two endings above; values are prepared.
        $other = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE place IN ({$in}) AND CAST(place AS BINARY) IN ({$in}) AND kind = 'attachment' AND state = 'held' AND {$rest} LIMIT 1", array_merge($places, $places, array((int) $part->id))));
        $without = $with ? $part : $other;

        return $other && ((int) $other->bytes > 0) === $with && empty(self::part_data($without)['orphan']) ? $other : null;
    }

    /**
     * What another record of the same image can have as its own file: this one's, or one from before a crop. Not a size, which
     * an imported thumbnail has: when its original is deleted for good, that goes with it.
     *
     * @param string[] $files Paths in the uploads folder. @return string[] As the log keeps them.
     */
    private static function whole_images(string $own, array $files): array
    {
        $files = array_filter($files, static function (string $file): bool {
            return !preg_match('/-\d+x\d+\.[^.\/]+$/', $file);
        });

        return array_map(static function (string $file): string {
            return mb_substr($file, 0, 191);
        }, array_values(array_unique(array_merge(array($own), $files))));
    }

    /** From now on $to is the record whose files these are, or none in quarantine is when $to is null. False when the database refused. */
    private static function hand_over_files(object $from, ?object $to): bool
    {
        global $wpdb;

        $data = self::part_data($from);
        $table = self::parts_table();
        $id = (int) $from->id;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; values are prepared.
        // One query for both, so that at no moment both have them, or neither.
        $done = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET bytes = CASE id WHEN %d THEN 0 ELSE %d END, summary = CASE id WHEN %d THEN '' ELSE %s END, data = CASE id WHEN %d THEN %s ELSE %s END WHERE id IN (%d, %d)",
            $id,
            (int) $from->bytes,
            $id,
            (string) $from->summary,
            $id,
            self::pack_data(array('files' => array()) + $data),
            $to ? self::pack_data(array_intersect_key($data, array('dir' => 1, 'token' => 1, 'files' => 1)) + self::part_data($to)) : '',
            $id,
            $to ? (int) $to->id : $id
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ($done === false) {
            return false;
        }
        $files = count((array) ($data['files'] ?? array()));
        self::bump_entry((int) $from->cleanup_id, 0, -$files, 0, -(int) $from->bytes);
        if ($to) {
            self::bump_entry((int) $to->cleanup_id, 0, $files, 0, (int) $from->bytes);
        }

        return true;
    }

    /** Move a part's files from quarantine to where they were: all of them, or none. */
    private static function files_home(object $part): bool
    {
        list($base, $held, $files) = self::item_files(self::part_data($part));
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
                return false;
            }
            $moved[] = $move;
        }
        if ($held !== '') {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- this copy's own folder in the quarantine, now empty.
            @rmdir($held);
        }

        return true;
    }

    private static function restore_problem_text(string $problem, string $file): string
    {
        $name = $file !== '' ? wp_basename($file) : __('a copy', 'honeill-media-duplicate-manager');
        if (strpos($problem, 'later:') === 0) {
            /* translators: 1: file name, 2: the name of an image or a file, as the Clean-up Log lists it. */
            return sprintf(__('%1$s can\'t be put back yet, because a later clean-up (%2$s) put its file, or one of them, in quarantine. Undo that one first.', 'honeill-media-duplicate-manager'), $name, (string) (self::get_entry((int) substr($problem, 6))->label ?? ''));
        }
        switch ($problem) {
            case 'taken':
                /* translators: %s: file name. */
                return sprintf(__('%s can\'t be put back because another file now has one of its names. Rename or remove that file, then try again.', 'honeill-media-duplicate-manager'), $name);
            case 'missing':
                /* translators: %s: file name. */
                return sprintf(__('%s can\'t be put back because its file, or one of them, has gone: it is neither in the quarantine folder nor where it was.', 'honeill-media-duplicate-manager'), $name);
            case 'gone':
                /* translators: %s: file name. */
                return sprintf(__('%s can\'t be put back because its record has been deleted for good.', 'honeill-media-duplicate-manager'), $name);
            case 'failed':
                /* translators: %s: file name. */
                return sprintf(__('%s couldn\'t be moved back. Check that the uploads folder can be written to.', 'honeill-media-duplicate-manager'), $name);
            case 'refused':
                /* translators: %s: file name. */
                return sprintf(__('%s is back in its folder, but the database refused its details.', 'honeill-media-duplicate-manager'), $name);
            case 'unanswered':
                /* translators: %s: file name. */
                return sprintf(__('%s can\'t be put back just now, because the database didn\'t answer.', 'honeill-media-duplicate-manager'), $name);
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
        $other = self::held_on_same_file($part, true);
        if (self::unanswered()) {
            return 'unanswered';
        }
        if (!self::files_home($part) || ($other && !self::files_home($other))) {
            return 'failed';
        }
        if ($other) {
            self::hand_over_files($other, null);
        }

        if ($part->kind !== 'attachment') {
            self::set_part((int) $part->id, 'restored');
            return '';
        }

        // One that has a file was never without: the step was cut short before that, and somebody can have cropped it since.
        if (!metadata_exists('post', $id, '_wp_attached_file') && !self::reattach($id, $data)) {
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
        self::fetch_files($id, (string) (self::get_entry((int) $part->cleanup_id)->created ?? ''));

        return '';
    }

    /**
     * An attachment is about to be deleted for good, and its files with it. Records that went to quarantine without one of
     * those files, because this one still used it, get their details back first: the files are theirs from now on.
     *
     * @return array<int,string[]> For each of those records, the full paths of the files that have to stay. Under 0 all of
     *                             them, when the database couldn't say whether another record needs one.
     */
    private static function leave_files_to_others(int $id): array
    {
        global $wpdb;

        $stay = array();
        $base = self::uploads_basedir() . '/';
        $files = self::attachment_files($id);
        if (!$files || !self::log_ready()) {
            return $stay;
        }
        $places = self::whole_images((string) get_post_meta($id, '_wp_attached_file', true), array_map(static function (string $file) use ($base): string {
            return strpos($file, $base) === 0 ? substr($file, strlen($base)) : $file;
        }, $files));
        $table = self::parts_table();
        $in = implode(', ', array_fill(0, count($places), '%s'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix, and one placeholder for each file.
        $parts = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE place IN ({$in}) AND kind = 'attachment' AND state = 'held' AND bytes = 0 AND object_id <> %d", array_merge($places, array($id))));
        if (self::unanswered()) {
            return array($files);
        }
        foreach ((array) $parts as $part) {
            $data = self::part_data($part);
            $other = (int) $part->object_id;
            $wpdb->last_error = '';
            // Not one whose own file is in quarantine: this one is of a later upload.
            $needs = $data && empty($data['orphan']) && in_array((string) $part->place, $places, true) && get_post_status($other) === 'trash' && !self::held_on_same_file($part, true);
            // The next question would clear the error of the one before it, so each is looked at by itself.
            $has_it = !self::unanswered() && $needs && self::names_a_file($other);
            // One is enough for each file: when that is deleted for good, it does the same.
            $elsewhere = !self::unanswered() && $needs && !$has_it && self::attachment_id_for_file((string) ($data['meta']['_wp_attached_file'] ?? ''), $id) > 0;
            if (self::unanswered()) {
                return array($files);
            }
            if ($needs && !$elsewhere) {
                $stay[$other] = $has_it || self::reattach($other, $data) ? self::attachment_files($other) : array();
                if (!$stay[$other]) {
                    return array($files); // the database refused its details, or didn't give them back
                }
            }
        }

        return $stay;
    }

    /**
     * Delete a quarantined attachment for good: its files in the quarantine folder, then its record, provided that is
     * still in the bin.
     *
     * @return int Bytes freed, or -1 when the database couldn't say what else needs its files: nothing is deleted then.
     */
    private static function purge_item(object $part): int
    {
        $id = (int) $part->object_id;
        list(, $held, $files) = self::item_files(self::part_data($part));
        $other = self::held_on_same_file($part, false);
        if (self::unanswered() || ($other && !self::hand_over_files($part, $other))) {
            return -1;
        }
        $gone = array();
        foreach ($held !== '' && !$other ? $files : array() as $move) {
            $gone[] = $held . '/' . $move['name'];
        }

        self::read_afresh($id);
        $binned = $part->kind === 'attachment' && $id !== self::$handling && get_post_type($id) === 'attachment' && get_post_status($id) === 'trash';
        // Its file details on it again since: Polylang repeats a crop on every language's record, and leave_files_to_others() gives them back.
        $has_file = !self::unanswered() && $binned && self::names_a_file($id);
        if (self::unanswered()) {
            return -1;
        }
        $stay = $has_file ? self::leave_files_to_others($id) : array();
        if (isset($stay[0])) {
            return -1;
        }
        if ($has_file) {
            $gone = array_merge($gone, array_diff(self::removable_files($id), array_merge(array(), ...array_values($stay))));
            self::detach_files($id);
        }

        $freed = 0;
        foreach ($gone as $file) {
            if (is_file($file)) {
                $size = (int) filesize($file);
                wp_delete_file($file);
                $freed += file_exists($file) ? 0 : $size;
            }
        }
        if ($held !== '' && !$other) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- this copy's own folder in the quarantine, now empty.
            @rmdir($held);
        }

        if ($binned) {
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
     * Something other than this plugin is deleting an attachment for good ("Delete permanently", the media bin being
     * emptied, another plugin). If it was in quarantine, its quarantined files go with it. If one in quarantine may still
     * need a file of its, that file stays.
     */
    public static function on_delete_attachment($post_id): void
    {
        $post_id = (int) $post_id;
        if ($post_id === self::$handling) {
            return;
        }
        $stay = self::leave_files_to_others($post_id);
        if ($stay) {
            // Polylang and WPML see to this by themselves, but only while they are switched on.
            add_filter('wp_delete_file', static function ($file) use ($stay) {
                foreach ($stay as $other => $files) {
                    if (in_array(wp_normalize_path((string) $file), $files, true) && (!$other || metadata_exists('post', $other, '_wp_attached_file'))) {
                        return '';
                    }
                }
                return $file;
            });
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
     * @return int Bytes freed, or -1 when nothing was done: somebody has undone it since it was picked, or the database
     *             couldn't be read, and the entry is then left for another time.
     */
    private static function close_entry(int $id, bool $stuck = false): int
    {
        global $wpdb;

        if (!in_array(self::get_entry($id)->state ?? '', array('active', 'stuck'), true)) {
            return -1;
        }
        $freed = 0;
        $parts = self::get_parts($id);
        if (!$parts && self::unanswered()) {
            return -1;
        }
        foreach ($parts as $part) {
            if ($part->kind === 'change' || ($part->state !== 'held' && !($part->state === 'stuck' && $stuck))) {
                continue;
            }
            $wpdb->last_error = '';
            $status = $part->kind === 'attachment' && $part->state === 'held' ? get_post_status((int) $part->object_id) : false;
            if ($status === false && self::unanswered()) {
                return -1;
            }
            if ($status !== false && $status !== 'trash') {
                $problem = self::restore_item($part, false);
                if ($problem === 'refused' || $problem === 'unanswered') {
                    return -1;
                }
                if ($problem !== '') {
                    self::set_part((int) $part->id, 'stuck', true);
                    Honeill_MDM_Logger::warning('quarantine_stuck', __('A quarantined copy was taken out of the bin by something else, and its files couldn\'t be put back beside it. They are still in the quarantine folder: see the entry in the Clean-up Log.', 'honeill-media-duplicate-manager'), array('attachment' => (int) $part->object_id, 'entry' => $id, 'reason' => $problem));
                }
                continue;
            }
            $size = self::purge_item($part);
            if ($size < 0) {
                return -1;
            }
            $freed += $size;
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
        // Not before the update has given back what an earlier version took too much of.
        if (!self::log_ready() || get_option(self::OPT_VERSION) !== self::VERSION) {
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
        self::maybe_upgrade(); // it can be days until somebody opens an admin page after an automatic update
        self::mend_cut_short(true);
        self::find_tables();
        self::forget_old();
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
        $row = $wpdb->get_row("SELECT COUNT(*) AS entries, COALESCE(SUM(files), 0) AS files, COALESCE(SUM(bytes), 0) AS bytes FROM {$table} WHERE state IN ('active', 'stuck') AND type <> 'repoint'");
        if ($row) {
            $totals = array('entries' => (int) $row->entries, 'files' => (int) $row->files, 'bytes' => (int) $row->bytes, 'next' => 0, 'overdue' => 0);
            // Those left for a person to decide about have no next date and aren't late. ponytail: the first 200 are looked at, enough to know whether any is.
            foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT type, keep_id, expires FROM {$table} WHERE state = 'active' AND type <> 'repoint' AND expires >= %s ORDER BY expires ASC, id ASC LIMIT 200", self::log_time(time()))) as $entry) {
                if (!self::kept_image_gone($entry)) {
                    $totals['next'] = (int) strtotime($entry->expires . ' UTC');
                    break;
                }
            }
            $totals['overdue'] = count(array_filter((array) $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE state = 'active' AND expires < %s ORDER BY id ASC LIMIT 200", self::log_time(time() - DAY_IN_SECONDS))), static function (object $entry): bool {
                return !self::kept_image_gone($entry);
            }));
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return $totals;
    }
}
