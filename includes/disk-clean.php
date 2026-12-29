<?php
/**
 * Removing what the Disk Usage tab finds: resized copies the image's details don't list, media files
 * nothing has on record, sizes the site no longer registers and originals kept beside a scaled copy.
 * Each file is checked against the site's content first, links to it are repointed where there is
 * something to repoint them to, and the file then goes to quarantine like any other removal.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Disk_Clean
{
    /** @return array<string,string> The kinds of file a disk clean-up can remove. */
    private static function disk_clean_kinds(): array
    {
        return array(
            'copy' => __('Resized copies not on record', 'honeill-media-duplicate-manager'),
            'orphan' => __('Media files nothing has on record', 'honeill-media-duplicate-manager'),
            'sizes' => __('Sizes the site no longer registers', 'honeill-media-duplicate-manager'),
            'originals' => __('Originals kept beside a scaled copy', 'honeill-media-duplicate-manager'),
        );
    }

    /** The clean-up in progress, or null. */
    private static function disk_clean_job(): ?array
    {
        wp_cache_delete(self::OPT_DISK_CLEAN, 'options');
        $job = get_option(self::OPT_DISK_CLEAN, null);
        return is_array($job) && isset($job['kind'], $job['cursor']) && empty($job['finished']) ? $job : null;
    }

    /**
     * The next files of the job's kind, up to a batch: each with its path in the uploads folder and the
     * attachment it belongs to (0 for none). Empty when there are no more.
     *
     * @return array<int,array{path:string,owner:int}>
     */
    private static function disk_clean_list(array &$job): array
    {
        global $wpdb;

        $base = self::uploads_basedir();
        $batch = array();

        if ($job['kind'] === 'copy' || $job['kind'] === 'orphan') {
            // The folders the last check of the uploads folder found such files in, read again as they are now.
            $walk = self::folder_scan();
            $dirs = $walk && isset($walk['dirs']) ? array_keys((array) $walk['dirs']) : array();
            sort($dirs, SORT_STRING);
            while (count($batch) < self::DISK_CLEAN_BATCH && isset($dirs[$job['cursor'][0]])) {
                $dir = (string) $dirs[$job['cursor'][0]];
                $dir = $dir === '.' ? '' : $dir;
                $path = $dir === '' ? $base : $base . '/' . $dir;
                $names = self::list_folder($path) ?? array();
                $owned = $names ? self::owned_names($dir) : array();
                for ($i = self::position_after($names, (string) $job['cursor'][1]); $i < count($names); $i++) {
                    $name = (string) $names[$i];
                    $job['cursor'][1] = $name;
                    if (is_link($path . '/' . $name) || !is_file($path . '/' . $name)) {
                        continue;
                    }
                    list($kind, $owner) = self::file_kind($name, $owned);
                    if ($kind === $job['kind']) {
                        $batch[] = array('path' => ($dir === '' ? '' : $dir . '/') . $name, 'owner' => $owner);
                        if (count($batch) >= self::DISK_CLEAN_BATCH) {
                            return $batch;
                        }
                    }
                }
                $job['cursor'] = array($job['cursor'][0] + 1, '');
            }
            return $batch;
        }

        // Sizes no longer registered and originals are in each image's own details: go through the attachments.
        $registered = wp_get_registered_image_subsizes();
        $shared = false;
        while (count($batch) < self::DISK_CLEAN_BATCH) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the next attachments, in ID order.
            $ids = array_map('absint', (array) $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status <> 'trash' AND ID > %d ORDER BY ID ASC LIMIT 200", (int) $job['cursor'][0])));
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $job['cursor'][0] = $id;
                $names = self::disk_clean_extras($id, $job['kind'], $registered, $shared);
                $job['shared'] = !empty($job['shared']) || $shared;
                foreach ($names as $name) {
                    $relative = (string) get_post_meta($id, '_wp_attached_file', true);
                    $dir = dirname($relative);
                    $batch[] = array('path' => ($dir === '.' || $dir === '' ? '' : $dir . '/') . $name, 'owner' => $id);
                }
            }
        }
        return $batch;
    }

    /**
     * The file names an attachment's details list that a clean-up of this kind would remove: files of
     * sizes no longer registered (never one a registered size, the main file or another attachment also
     * uses), or the original kept beside a scaled copy.
     *
     * @param bool $shared Set to whether there are more, that another attachment has on record.
     * @return string[]
     */
    private static function disk_clean_extras(int $id, string $kind, array $registered, bool &$shared = false): array
    {
        $shared = false;
        $meta = wp_get_attachment_metadata($id);
        $file = (string) get_attached_file($id);
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        // With another record on the same file, that one's details would still list what goes.
        if (!is_array($meta) || $file === '' || $relative === '' || self::shares_file($id)) {
            return array();
        }
        $dir = dirname($file);
        $main = wp_basename($file);
        $names = array();

        if ($kind === 'originals') {
            $name = empty($meta['original_image']) ? '' : wp_basename((string) $meta['original_image']);
            if ($name !== '' && $name !== $main && is_file($dir . '/' . $name)) {
                $names[] = $name;
            }
        } else {
            $in_use = array($main => true);
            foreach ((array) ($meta['sizes'] ?? array()) as $size_name => $size) {
                if (isset($registered[$size_name]) && !empty($size['file'])) {
                    $in_use[wp_basename((string) $size['file'])] = true;
                }
            }
            foreach ((array) ($meta['sizes'] ?? array()) as $size) {
                $name = empty($size['file']) ? '' : wp_basename((string) $size['file']);
                if ($name !== '' && !isset($in_use[$name]) && is_file($dir . '/' . $name)) {
                    $in_use[$name] = true;
                    $names[] = $name;
                }
            }
        }

        $prefix = dirname($relative) === '.' ? '' : dirname($relative) . '/';
        $others = $names ? self::relatives($prefix, self::file_stems($id), $id) : null;
        if ($others === null) {
            return array();
        }
        $alone = self::not_on_record(array_map(static function (string $name) use ($dir): string {
            return $dir . '/' . $name;
        }, $names), $others);
        $shared = count($alone) < count($names);

        return array_map('wp_basename', $alone);
    }

    /**
     * One read of the site's content for a batch of file names: the rows each of them appears in, however it is
     * written there. A name that never appears can't be linked to; one that does is looked at properly afterwards.
     * One with more than FIND_ROWS_MAX rows, or one more than FIND_ROWS_ALL for them all, or that a table which couldn't
     * be read may hold, gets false: its file is left alone. With a deadline the read stops between chunks and carries on from $pass next time. With "posts"
     * in $pass only those posts and their fields are read.
     *
     * @param array{names:array<string,bool>,hits:array<string,array<int,int[]>|false>,table:int,cursor:int,held?:int,posts?:int[]} $pass
     * @return bool True once every table has been read.
     */
    private static function file_pass(array &$pass, float $deadline): bool
    {
        global $wpdb;

        // A name with a space or a bracket in it comes apart in content, so it is looked up by its last piece.
        $names = array();
        foreach (array_keys($pass['names']) as $name) {
            $pieces = preg_split(self::NAME_BREAK, strtolower((string) $name)) ?: array('');
            $names[(string) end($pieces)][] = (string) $name;
        }
        $tables = self::content_tables();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is built from fixed fragments and the core table list only, and run through $wpdb->prepare() with every value as a placeholder.
        for ($t = (int) $pass['table']; $t < count($tables); $t++, $pass['table'] = $t, $pass['cursor'] = 0) {
            list($table, $id_column, $key_column, $value_column) = $tables[$t];
            $only = self::only_posts($pass, $table);
            if ($only === null) {
                continue;
            }
            if ($t === 0) {
                $sql = "SELECT ID AS row_id, post_content AS row_value FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_content <> ''{$only} ORDER BY ID ASC LIMIT %d";
                $limit = (int) (self::PASS_ROWS / 4);
            } else {
                $sql = "SELECT {$id_column} AS row_id, {$value_column} AS row_value FROM {$table} WHERE {$id_column} > %d AND " . self::content_rows($table, $key_column) . "{$only} ORDER BY {$id_column} ASC LIMIT %d";
                $limit = self::PASS_ROWS;
            }
            do {
                $rows = $wpdb->get_results($wpdb->prepare($sql, (int) $pass['cursor'], $limit));
                if ($wpdb->last_error !== '') {
                    $pass['hits'] = array_fill_keys(array_keys($pass['names']), false);
                }
                foreach ($rows as $row) {
                    foreach (self::readings((string) $row->row_value) as $text) {
                        // A row PCRE couldn't read may link to any of them: each is then looked for by its path.
                        foreach (array_unique(array_map('strtolower', self::file_names_in($text) ?? array_keys($names))) as $piece) {
                            foreach ($names[$piece] ?? array() as $name) {
                                if (($pass['hits'][$name] ?? null) !== false && !isset($pass['hits'][$name][$t][(int) $row->row_id])) {
                                    $pass['hits'][$name][$t][(int) $row->row_id] = (int) $row->row_id;
                                    $pass['held'] = (int) ($pass['held'] ?? 0) + 1;
                                    if (count($pass['hits'][$name][$t]) > self::FIND_ROWS_MAX || $pass['held'] > self::FIND_ROWS_ALL) {
                                        $pass['held'] -= array_sum(array_map('count', $pass['hits'][$name]));
                                        $pass['hits'][$name] = false;
                                    }
                                }
                            }
                        }
                    }
                    $pass['cursor'] = (int) $row->row_id;
                }
                if ($deadline > 0 && microtime(true) >= $deadline && count($rows) === $limit) {
                    return false;
                }
            } while (count($rows) === $limit);
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return true;
    }

    /** A read for the files of a batch that haven't been dealt with yet (file_pass()). "part" is the newest row of the log. */
    private static function new_file_pass(array $job): array
    {
        global $wpdb;

        $names = array();
        foreach (array_slice((array) $job['batch'], (int) $job['index']) as $file) {
            $names[wp_basename($file['path'])] = true;
        }
        $parts = self::parts_table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; no input.
        return array('names' => $names, 'hits' => array(), 'table' => 0, 'cursor' => 0, 'done' => 0, 'part' => (int) $wpdb->get_var("SELECT MAX(id) FROM {$parts}")) + self::stored_now();
    }

    /** Undo is about to put links back, and nothing would tell file_pass_holds(): the files still waiting are looked up again. */
    private static function forget_file_pass(): void
    {
        $job = self::disk_clean_job();
        if ($job && !empty($job['batch'])) {
            $job['pass'] = self::new_file_pass($job);
            update_option(self::OPT_DISK_CLEAN, $job, false);
        }
    }

    /**
     * Right before files go: what was saved since they were looked up is looked through for them too, as uses_now() does for
     * images. False when they all have to be looked up again, which is when another clean-up has moved links since, or when
     * more than five minutes have passed: a setting doesn't say when it was changed.
     */
    private static function file_pass_holds(array &$job): bool
    {
        global $wpdb;

        $pass = $job['pass'];
        $table = self::log_table();
        $parts = self::parts_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; values are prepared.
        $moved = $wpdb->get_var($wpdb->prepare("SELECT p.id FROM {$parts} p INNER JOIN {$table} c ON c.id = p.cleanup_id WHERE p.id > %d AND p.kind = 'change' AND c.run <> %s LIMIT 1", (int) ($pass['part'] ?? 0), (string) $job['run']));
        if ($moved || $wpdb->last_error !== '' || (int) $pass['done'] < time() - 5 * MINUTE_IN_SECONDS) {
            return false;
        }
        $saved = self::saved_since($pass);
        if ($saved === null) {
            return false;
        }
        $job['pass'] = array_intersect_key($pass, array('hits' => 1, 'held' => 1, 'done' => 1)) + self::new_file_pass($job);
        if ($saved) {
            $job['pass']['posts'] = $saved;
            self::file_pass($job['pass'], 0.0);
            unset($job['pass']['posts']);
        }

        return true;
    }

    /**
     * The WHERE fragment for the rows of a meta table that can hold a link: not the plugin's own records,
     * not the file details attachments keep about themselves, and not transients.
     */
    private static function content_rows(string $table, string $key_column): string
    {
        global $wpdb;

        $where = "{$key_column} NOT LIKE '\\_honeill\\_%'";
        if ($table === $wpdb->postmeta) {
            $where .= " AND {$key_column} NOT IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')";
        } elseif ($table === $wpdb->options) {
            $where .= " AND {$key_column} NOT LIKE '\\_transient\\_%' AND {$key_column} NOT LIKE '\\_site\\_transient\\_%' AND {$key_column} NOT LIKE 'honeill\\_mdm\\_%'";
        } elseif ($table === $wpdb->comments) {
            $where .= " AND comment_content LIKE '%/%'"; // as in run_usage_pass()
        }
        return $where . self::live_rows($table);
    }

    /**
     * Which of the rows a file's name was found in have its address, however the link is written, by table name.
     *
     * @param string           $relative Its path in the uploads folder.
     * @param array<int,int[]> $hits     What file_pass() found for the name.
     * @return array<string,int[]>|null Null when a row couldn't be read.
     */
    private static function rows_naming_file(string $relative, array $hits): ?array
    {
        global $wpdb;

        $name = wp_basename($relative);
        $folder = $relative === $name ? '' : dirname($relative) . '/';
        self::$files = array('id' => 0, 'own' => array(strtolower($name) => $name), 'folder' => $folder, 'pattern' => '#(?<![\w-])' . preg_quote($folder !== '' ? $folder : wp_basename(self::uploads_basedir()) . '/', '#') . '(' . preg_quote($name, '#') . ')(?![a-z0-9])#i');
        self::$hint = '';
        $tables = self::content_tables();
        $found = array();
        foreach ($hits as $t => $ids) {
            foreach (array_chunk(array_map('intval', $ids), 100) as $chunk) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table and column names come from meta_tables(), a fixed list; the rest is whole numbers.
                $rows = $wpdb->get_results("SELECT {$tables[$t][1]} AS row_id, {$tables[$t][3]} AS row_value FROM {$tables[$t][0]} WHERE {$tables[$t][1]} IN (" . implode(',', $chunk) . ')');
                if ($wpdb->last_error !== '') {
                    return null;
                }
                foreach ($rows as $row) {
                    if (self::file_mentioned((string) $row->row_value)) {
                        $found[$tables[$t][0]][] = (int) $row->row_id;
                    }
                }
            }
        }

        return $found;
    }

    /**
     * Where links to a file that is about to go should point instead: the image's nearest size that is
     * staying and is at least as big, or the image itself. '' when the file has no image to fall back on.
     *
     * @param array<string,bool> $going File names of this image that the clean-up is removing.
     */
    private static function disk_clean_target(int $owner, string $name, array $going): string
    {
        $main = wp_basename((string) get_attached_file($owner));
        if (!$owner || $main === '' || $main === $name) {
            return '';
        }
        $meta = wp_get_attachment_metadata($owner);
        $width = 0;
        $height = 0;
        $sizes = array();
        foreach (is_array($meta) ? (array) ($meta['sizes'] ?? array()) : array() as $size_name => $size) {
            $file = empty($size['file']) ? '' : wp_basename((string) $size['file']);
            if ($file === $name) {
                $width = (int) ($size['width'] ?? 0);
                $height = (int) ($size['height'] ?? 0);
            } elseif ($file !== '' && !isset($going[$file])) {
                $sizes[$size_name] = $size;
            }
        }
        if (!$width && preg_match('/-(\d+)x(\d+)(?:@2x)?\.[a-z0-9]+$/i', $name, $m)) {
            $width = (int) $m[1];
            $height = (int) $m[2];
        }
        $nearest = $width && $height ? self::nearest_size_file(array('sizes' => $sizes), $width, $height) : '';

        return $nearest !== '' ? $nearest : $main;
    }

    /**
     * Deal with one file: repoint links to it, take it off its image's details if they list it, and move
     * it to quarantine. A file that something still links to afterwards is left exactly where it is.
     *
     * @param array{path:string,owner:int} $file
     * @param array<int,int[]>|false       $hits  The rows its name was found in (false: they can't all be looked at).
     * @param array<string,bool>           $going Other file names of the same image going in this batch.
     * @return array{0:string,1:int} moved | linked | failed, and the bytes moved.
     */
    private static function disk_clean_file(array &$job, array $file, $hits, array $going): array
    {
        global $wpdb;

        $base = self::uploads_basedir();
        $relative = (string) $file['path'];
        $path = $base . '/' . $relative;
        $name = wp_basename($relative);
        $owner = (int) $file['owner'];
        if ($base === '' || validate_file($relative) !== 0 || !is_file($path) || is_link($path)) {
            return array('failed', 0);
        }
        // It can be days since it was listed. Is it still a file that nothing has on record, or one that its image can do without?
        if ($job['kind'] === 'copy' || $job['kind'] === 'orphan') {
            $others = self::relatives(dirname($relative) === '.' ? '' : dirname($relative) . '/', array((string) preg_replace('/\.[^.]+$/', '', $name)));
            $still = $others !== null && self::not_on_record(array($path), $others);
        } else {
            $still = in_array($name, self::disk_clean_extras($owner, (string) $job['kind'], wp_get_registered_image_subsizes()), true);
        }
        if (!$still) {
            return array('failed', 0);
        }

        $rows = is_array($hits) ? self::rows_naming_file($relative, $hits) : null;
        $target = $rows ? self::disk_clean_target($owner, $name, $going) : '';
        if ($rows === null || ($rows && $target === '')) {
            return array('linked', 0);
        }

        // One log entry per image (or per file that has none), shared by its files in this batch.
        if (!$owner || ($job['entry'][0] ?? -1) !== $owner || !self::entry_open((int) $job['entry'][1])) {
            $label = $owner ? wp_basename((string) get_attached_file($owner)) : $name;
            $job['entry'] = array($owner, self::open_entry('disk', $owner, $label !== '' ? $label : $name));
        }
        $entry = (int) $job['entry'][1];
        if (!$entry) {
            return array('failed', 0);
        }
        self::$entry = $entry;
        self::$copy = $owner;
        $refs = 0;

        if ($rows) {
            $uploads = untrailingslashit((string) wp_get_upload_dir()['baseurl']);
            $dir = dirname($relative);
            $map = self::expand_url_pairs(array($uploads . '/' . $relative => $uploads . '/' . ($dir === '.' ? '' : $dir . '/') . $target));
            self::$only_rows = $rows;
            // No image's number changes, only the address.
            $refs += self::replace_in_posts(0, 0, $map);
            foreach (self::meta_tables() as $t) {
                $refs += self::replace_in_meta_table($t[0], $t[1], $t[2], $t[3], $t[4], 0, 0, $map);
            }
            self::$only_rows = null;
            self::flush_elementor_css();
        }

        $ok = !$rows || self::rows_naming_file($relative, $hits) === array();
        $why = $ok ? 'failed' : 'linked';
        if ($ok && $owner && ($job['kind'] === 'sizes' || $job['kind'] === 'originals')) {
            // Off the image's details, written as a logged change so that undo puts the line back exactly.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the one row holding this image's details, about to be rewritten.
            $row = $wpdb->get_row($wpdb->prepare("SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_wp_attachment_metadata' ORDER BY meta_id ASC LIMIT 1", $owner));
            $meta = $row ? maybe_unserialize($row->meta_value) : null;
            $ok = false;
            if (is_array($meta)) {
                $removed = array('sizes' => array(), 'original' => '');
                foreach ((array) ($meta['sizes'] ?? array()) as $size_name => $size) {
                    if (!empty($size['file']) && wp_basename((string) $size['file']) === $name) {
                        $removed['sizes'][$size_name] = $size;
                        unset($meta['sizes'][$size_name]);
                    }
                }
                if (!empty($meta['original_image']) && wp_basename((string) $meta['original_image']) === $name) {
                    $removed['original'] = (string) $meta['original_image'];
                    unset($meta['original_image']);
                }
                $stored = (string) maybe_serialize($meta);
                if ($stored !== (string) $row->meta_value && self::note_change('postmeta', (int) $row->meta_id, '_wp_attachment_metadata', $owner, (string) $row->meta_value, $stored, false, array('removed' => $removed))) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above; the cache is cleared on the next line, and the value is written, not searched for.
                    $wpdb->update($wpdb->postmeta, array('meta_value' => $stored), array('meta_id' => (int) $row->meta_id));
                    wp_cache_delete($owner, 'post_meta');
                    $ok = true;
                }
            }
        }
        self::$entry = 0;
        self::$copy = 0;

        $bytes = $ok ? self::quarantine_file($entry, $owner, $path) : -1;
        self::bump_entry($entry, 0, $bytes >= 0 ? 1 : 0, $refs, max(0, $bytes));
        if ($bytes < 0) {
            self::discard_if_empty($entry);
            $job['entry'] = array(-1, 0);
            return array($why, 0);
        }

        return array('moved', $bytes);
    }

    /**
     * One time-boxed slice of the disk clean-up: list a batch of files, read the site's content once for
     * their names, then deal with each. Everything it needs to carry on is in the job.
     */
    private static function disk_clean_step(array &$job, float $deadline): void
    {
        self::$run = (string) $job['run'];
        if (($job['version'] ?? '') !== self::VERSION) {
            // Files looked up by the version before an update are left for the next clean-up: this one may know of links it didn't.
            $job['batch'] = array();
            $job['version'] = self::VERSION;
        }
        do {
            if (empty($job['batch'])) {
                $job['batch'] = self::disk_clean_list($job);
                $job['index'] = 0;
                $job['entry'] = array(-1, 0);
                if (!$job['batch']) {
                    $job['finished'] = true;
                    break;
                }
                $job['pass'] = self::new_file_pass($job);
            }
            if (empty($job['pass']['done'])) {
                if (!self::file_pass($job['pass'], $deadline)) {
                    break;
                }
                $job['pass']['done'] = time();
            }

            $again = 0.0;
            $going = array();
            foreach ($job['batch'] as $file) {
                $going[(int) $file['owner']][wp_basename($file['path'])] = true;
            }
            for ($i = (int) $job['index']; $i < count($job['batch']); $i++) {
                $file = $job['batch'][$i];
                $started = microtime(true);
                if ($started >= $again) {
                    if (!self::file_pass_holds($job)) {
                        $job['pass'] = self::new_file_pass($job);
                        break;
                    }
                    $again = microtime(true) + 10 * (microtime(true) - $started);
                }
                $result = self::disk_clean_file($job, $file, $job['pass']['hits'][wp_basename($file['path'])] ?? array(), (int) $file['owner'] ? $going[(int) $file['owner']] : array());
                $job[$result[0]] = (int) ($job[$result[0]] ?? 0) + 1;
                $job['bytes'] = (int) ($job['bytes'] ?? 0) + $result[1];
                $job['index'] = $i + 1;
                if (microtime(true) >= $deadline) {
                    break;
                }
            }
            if ((int) $job['index'] >= count($job['batch'])) {
                $job['batch'] = array();
                $job['pass'] = null;
            }
        } while (microtime(true) < $deadline);
        self::$run = '';
        self::$files = null;

        if (!empty($job['finished'])) {
            self::note_cleanup((int) ($job['bytes'] ?? 0), 'disk', (int) ($job['moved'] ?? 0));
            // The figures on the tab describe the folder as it was: it needs checking again.
            delete_option(self::OPT_DISK_EXTRA);
            delete_transient('honeill_mdm_overview');
        }
        update_option(self::OPT_DISK_CLEAN, $job, false);
    }

    /**
     * Start a clean-up of the kind asked for, or carry on with the one in progress, for one slice.
     *
     * @return array{left:int,count:int,stalled:bool,type:string,text:string}|null null when there is nothing to do.
     */
    private static function disk_clean_run(string $kind, float $deadline): ?array
    {
        if (self::get_delete_mode() !== 'delete') {
            return null; // one already under way waits until Safe mode is off again
        }
        if (!self::take_quiet_turn()) {
            return array('left' => 1, 'count' => 0, 'stalled' => true, 'type' => 'warning', 'text' => self::turn_text());
        }
        try {
            $job = self::disk_clean_job(); // now that nobody else is at work on it: another tab can have carried it on
            if (!$job) {
                if (!isset(self::disk_clean_kinds()[$kind]) || !self::log_ready()) {
                    return null;
                }
                $found = self::disk_clean_found(self::folder_scan())[$kind];
                $job = array('kind' => $kind, 'run' => substr(md5(uniqid((string) wp_rand(), true)), 0, 16), 'total' => $found ? $found[0] : 0, 'cursor' => array(0, ''), 'batch' => array(), 'pass' => null, 'index' => 0, 'entry' => array(-1, 0), 'moved' => 0, 'linked' => 0, 'failed' => 0, 'bytes' => 0, 'finished' => false);
            }
            $before = (int) $job['moved'];
            self::disk_clean_step($job, $deadline);
        } finally {
            self::end_turn();
        }

        $moved = (int) $job['moved'];
        /* translators: 1: number of files, 2: the disk space they use. */
        $text = sprintf(_n('%1$s file moved to quarantine (%2$s).', '%1$s files moved to quarantine (%2$s).', $moved, 'honeill-media-duplicate-manager'), number_format_i18n($moved), size_format((int) $job['bytes'], 1) ?: '0 B');
        if ((int) $job['linked'] > 0) {
            /* translators: %s: number of files. */
            $text .= ' ' . sprintf(_n('%s was left where it is because something on the site still links to it.', '%s were left where they are because something on the site still links to them.', (int) $job['linked'], 'honeill-media-duplicate-manager'), number_format_i18n((int) $job['linked']));
        }
        if (!empty($job['shared'])) {
            $text .= ' ' . __('Files that another item in the media library has on record too were left where they are.', 'honeill-media-duplicate-manager');
        }
        if ((int) $job['failed'] > 0) {
            /* translators: %s: number of files. */
            $text .= ' ' . sprintf(_n('%s couldn\'t be moved, or had changed since it was listed, and was left alone.', '%s couldn\'t be moved, or had changed since they were listed, and were left alone.', (int) $job['failed'], 'honeill-media-duplicate-manager'), number_format_i18n((int) $job['failed']));
        }
        if (!empty($job['finished'])) {
            $text .= ' ' . ($moved > 0 ? self::quarantine_note() . ' ' : '') . __('Check the uploads folder again, and measure disk usage again on the Overview, to bring the figures up to date.', 'honeill-media-duplicate-manager');
        } else {
            $text .= ' ' . __('There is more to do: press the button again to carry on.', 'honeill-media-duplicate-manager');
        }

        $left = empty($job['finished']) ? max(1, (int) ($job['total'] ?? 0) - $moved - (int) $job['linked'] - (int) $job['failed']) : 0;

        return array('left' => $left, 'count' => $moved - $before, 'stalled' => false, 'type' => (int) $job['failed'] > 0 ? 'warning' : 'success', 'text' => $text);
    }

    public static function disk_clean_action(): void
    {
        self::verify_action('honeill_mdm_disk_clean');

        $result = self::disk_clean_run(self::post_key('kind'), microtime(true) + self::SCAN_TIME_BUDGET);
        if ($result) {
            self::flash($result['type'], $result['text']);
        }
        wp_safe_redirect(self::admin_url('disk', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    public static function ajax_disk_clean(): void
    {
        self::verify_ajax('honeill_mdm_disk_clean');

        $result = self::disk_clean_run(self::post_key('kind'), microtime(true) + self::MERGE_TIME_BUDGET);
        if (!$result) {
            wp_send_json_error(array('message' => __('Nothing to clean up. Safe mode may be on (Settings).', 'honeill-media-duplicate-manager')), 400);
        }
        wp_send_json_success(array('left' => $result['left'], 'count' => $result['count'], 'stalled' => $result['stalled'], 'type' => $result['type'], 'message' => $result['text']));
    }

    /**
     * How many files of each kind the last checks found, and their size: from the walk of the uploads
     * folder, and (null until it has run) from the disk measurement.
     *
     * @return array<string,array{0:int,1:int}|null>
     */
    private static function disk_clean_found(?array $walk): array
    {
        $found = array('copy' => array(0, 0), 'orphan' => array(0, 0), 'sizes' => null, 'originals' => null);
        foreach ((array) ($walk['dirs'] ?? array()) as $tally) {
            foreach (array('copy', 'orphan') as $kind) {
                $found[$kind][0] += (int) ($tally[$kind][0] ?? 0);
                $found[$kind][1] += (int) ($tally[$kind][1] ?? 0);
            }
        }
        $extra = self::disk_extra();
        if ($extra) {
            $found['originals'] = array((int) $extra['originals'][0], (int) $extra['originals'][1]);
            $found['sizes'] = array((int) array_sum(array_column($extra['sizes'], 0)), (int) array_sum(array_column($extra['sizes'], 1)));
        }
        return $found;
    }

    /** The clean-up panel on the Disk Usage tab: one button for each kind of file, with what it would remove. */
    private static function render_disk_clean(?array $walk): void
    {
        if (!$walk || empty($walk['finished'])) {
            return;
        }
        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Delete what was found', 'honeill-media-duplicate-manager') . '</h2>';
        if (self::get_delete_mode() !== 'delete') {
            echo '<p class="honeill-mdm-muted">' . esc_html__('Safe mode is on (Settings), so nothing can be deleted from here.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        echo '<p>' . esc_html__('Each file is looked up in the site\'s content first. A link to one of an image\'s leftover files is repointed to the nearest size the image still has; a file with no image behind it is left alone if anything links to it. The files then go to quarantine.', 'honeill-media-duplicate-manager') . ' ' . esc_html(self::quarantine_note()) . '</p>';
        echo '<p class="honeill-mdm-card__warning">' . esc_html__('Only the site\'s content is looked at. A theme file, a stylesheet, another website or an email can also use a file, and nothing here can see that: look for missing images afterwards.', 'honeill-media-duplicate-manager') . '</p>';

        $job = self::disk_clean_job();
        $kinds = self::disk_clean_kinds();
        if ($job) {
            /* translators: 1: what is being removed, 2: number of files moved so far. */
            echo '<p><strong>' . esc_html(sprintf(__('A clean-up is part-way through (%1$s): %2$s files moved so far.', 'honeill-media-duplicate-manager'), $kinds[$job['kind']] ?? '', number_format_i18n((int) $job['moved']))) . '</strong></p>';
            self::render_disk_clean_form((string) $job['kind'], __('Carry on with it', 'honeill-media-duplicate-manager'), '');
            echo '</section>';
            return;
        }

        $found = self::disk_clean_found($walk);
        $notes = array(
            'copy' => __('Resized, scaled or rotated copies of images in the library that the image\'s own details don\'t list: left behind by an old theme\'s image sizes, a regenerate or an import.', 'honeill-media-duplicate-manager'),
            'orphan' => __('Media files in the library\'s folders that no attachment has on record. They are not in the media library, so they can only be used by a link written by hand.', 'honeill-media-duplicate-manager'),
            'sizes' => __('Files of image sizes that neither the theme nor any plugin registers any more. They come off each image\'s details as well.', 'honeill-media-duplicate-manager'),
            'originals' => __('The full-size uploads WordPress kept when it made a smaller "scaled" version to use instead. Once they are gone, regenerating thumbnails works from the scaled image.', 'honeill-media-duplicate-manager'),
        );
        foreach ($kinds as $kind => $label) {
            echo '<h3>' . esc_html($label) . '</h3><p>' . esc_html($notes[$kind]) . '</p>';
            if ($found[$kind] === null) {
                echo '<p class="honeill-mdm-muted">' . wp_kses_post(sprintf(/* translators: %s: link to the Overview tab. */ __('Not counted yet: use "Measure disk usage again" on the %s.', 'honeill-media-duplicate-manager'), '<a href="' . esc_url(self::admin_url('overview')) . '">' . esc_html__('Overview tab', 'honeill-media-duplicate-manager') . '</a>')) . '</p>';
            } elseif ($found[$kind][0] === 0) {
                echo '<p class="honeill-mdm-muted">' . esc_html__('None found.', 'honeill-media-duplicate-manager') . '</p>';
            } else {
                /* translators: 1: what is being removed, 2: number of files and their size. */
                self::render_disk_clean_form($kind, sprintf(__('Delete: %s', 'honeill-media-duplicate-manager'), self::files_and_size($found[$kind][0], $found[$kind][1])), sprintf(__('Move these to quarantine: %1$s (%2$s)? Links to them in the site\'s content are checked first.', 'honeill-media-duplicate-manager'), $label, self::files_and_size($found[$kind][0], $found[$kind][1])));
            }
        }
        echo '</section>';
    }

    private static function render_disk_clean_form(string $kind, string $button, string $confirm): void
    {
        echo '<form class="honeill-mdm-step-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-ajax-action="honeill_mdm_disk_clean"' . ($confirm !== '' ? ' data-confirm="' . esc_attr($confirm) . '"' : '') . '>';
        self::nonce_field('honeill_mdm_disk_clean');
        echo '<input type="hidden" name="action" value="honeill_mdm_disk_clean"><input type="hidden" name="kind" value="' . esc_attr($kind) . '">';
        submit_button($button, 'secondary', 'submit', false, array('id' => ''));
        echo '<p class="honeill-mdm-scan-status" role="status"></p>';
        echo '</form>';
    }
}
