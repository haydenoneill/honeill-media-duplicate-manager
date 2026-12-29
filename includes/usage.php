<?php
/**
 * Working out where each image is used, in passes over the site's content, so nothing in use is deleted.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Usage
{
    /**
     * How many places may show each of these attachments: a cautious count of every place a merge would look,
     * including ones it can't rewrite (an ACF field while ACF is switched off, another plugin's settings, a third-party
     * block), with one read of every table. With $deep false, term and user meta are left out, as in the "Used in" figure.
     *
     * @param int[] $ids
     * @return array<int,int> attachment ID => places it is used
     */
    private static function count_usage_batch(array $ids, bool $deep = true): array
    {
        $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
        // For one, a search that finds a use is quicker. Finding none proves less than the full read: it passes over some lists of numbers.
        if (count($ids) === 1 && ($uses = self::replace_attachment_references($ids[0], 0, true, !$deep)) > 0) {
            return array($ids[0] => $uses);
        }
        $state = self::new_usage_pass($ids, $deep);
        self::run_usage_pass($state);
        return $state['counts'];
    }

    /**
     * @param int[] $ids
     * @param int[] $ids_only Attachments whose file is another one's (the master's): only their ID counts as a use, since a link to the file is a link to that other attachment too.
     */
    private static function new_usage_pass(array $ids, bool $deep, array $ids_only = array()): array
    {
        return array('ids' => array_values($ids), 'deep' => $deep, 'table' => 0, 'cursor' => 0, 'counts' => array_fill_keys($ids, 0), 'ids_only' => array_fill_keys(array_map('intval', $ids_only), true), 'where' => array()) + self::stored_now();
    }

    /** For a read of the site that begins now: what saved_since() needs to say later what has been saved since. @return array{since:string,last:int,last_field:int} */
    private static function stored_now(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- what is stored at this moment.
        return array('since' => self::log_time(time() - 2), 'last' => (int) $wpdb->get_var("SELECT MAX(ID) FROM {$wpdb->posts}"), 'last_field' => (int) $wpdb->get_var("SELECT MAX(meta_id) FROM {$wpdb->postmeta}"));
    }

    /**
     * The posts of every kind that were saved, or given a new field, since a read of the site began. By number too: a post
     * that an import adds with a date of its own says that it was saved then, and a featured image that is set by itself
     * is a new field of a post that nobody saved. A field that is changed by itself can't be asked for. So the two that
     * show an image by its number, WordPress's featured image and WooCommerce's product gallery, are looked at whenever
     * that was.
     *
     * @param array{since?:string,last?:int,last_field?:int} $pass
     * @param int[] $ids The images it is about, if any.
     * @return int[]|null Null when the database couldn't say.
     */
    private static function saved_since(array $pass, array $ids = array()): ?array
    {
        global $wpdb;

        $living = "post_type <> 'revision' AND NOT (post_type = 'attachment' AND post_status = 'trash')";
        $shown = '';
        if ($ids) {
            $ids = array_map('intval', $ids);
            $shown = " UNION SELECT ID FROM {$wpdb->posts} INNER JOIN {$wpdb->postmeta} ON post_id = ID WHERE {$living} AND ((meta_key = '_thumbnail_id' AND meta_value IN ('" . implode("','", $ids) . "')) OR (meta_key = '_product_image_gallery' AND CONCAT(',', meta_value, ',') REGEXP ',(" . implode('|', $ids) . "),'))";
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- what is stored at this moment; the words above and whole numbers are put in.
        $saved = $wpdb->get_col($wpdb->prepare("SELECT ID FROM {$wpdb->posts} WHERE (post_modified_gmt >= %s OR ID > %d) AND {$living} UNION SELECT ID FROM {$wpdb->posts} INNER JOIN {$wpdb->postmeta} ON post_id = ID WHERE meta_id > %d AND {$living}{$shown}", $pass['since'] ?? '', (int) ($pass['last'] ?? 0), (int) ($pass['last_field'] ?? PHP_INT_MAX)));

        return $wpdb->last_error !== '' ? null : array_map('intval', $saved);
    }

    /** For a read of some posts and their fields alone ("posts" in $pass): the SQL that says so, '' for no limit, null for a table that has nothing of theirs. */
    private static function only_posts(array $pass, string $table): ?string
    {
        global $wpdb;

        if (!isset($pass['posts'])) {
            return '';
        }
        $column = array($wpdb->posts => 'ID', $wpdb->postmeta => 'post_id')[$table] ?? '';

        return $column === '' ? null : " AND {$column} IN (" . implode(',', array_map('intval', $pass['posts'])) . ')';
    }

    /**
     * How many places use an image, asked right before it goes: what the finished check found or, if that was nothing,
     * what was saved since the check began. Other people go on working while a clean-up does, and on a big library the
     * check of a batch can be most of a minute old when its last copy goes. Only posts of every kind and their fields can
     * be asked for by when they were saved, and only by going through them all: so it is asked again as soon as ten times
     * as long has passed as the last time took, which is before every copy on most sites, and costs a big one a tenth more.
     *
     * @param array{counts:array<int,int>,where?:array<int,string[]>,ids_only?:array<int,bool>,since?:string,last?:int,last_field?:int} $check As run_usage_pass() left it.
     */
    private static function uses_now(array &$check, int $id): int
    {
        // Without a time, a version before 1.3.5 made the check.
        if (empty($check['counts'][$id]) && !empty($check['since'])) {
            if (!isset(self::$fresh['counts'][$id]) || microtime(true) >= self::$fresh['again']) {
                $started = microtime(true);
                $saved = self::saved_since($check, array_keys($check['counts']));
                $pass = self::new_usage_pass(array_keys($check['counts']), true, array_keys($check['ids_only'] ?? array()));
                if ($saved === null) {
                    $pass['counts'] = array_fill_keys($pass['ids'], 1); // it may be used by what can't be read
                } elseif ($saved) {
                    $pass['posts'] = $saved;
                    self::run_usage_pass($pass);
                }
                self::$fresh = array('counts' => $pass['counts'], 'where' => $pass['where'], 'again' => microtime(true) + 10 * (microtime(true) - $started));
            }
            $check['counts'][$id] = (int) (self::$fresh['counts'][$id] ?? 0);
            $check['where'][$id] = array_map('strval', self::$fresh['where'][$id] ?? array());
        }

        return $check['counts'][$id] ?? 0;
    }

    /**
     * One read of every table for a batch of attachments. A row can only refer to an attachment through its
     * ID (a bare number, wp-image-{ID}, a block attribute) or through one of its files, whose names all start
     * with the attachment's own file name; so each row is checked only against the attachments whose number
     * or file name appears in it. What a merge would repoint counts, and so does what only may be a use.
     * With a deadline the read stops between chunks and carries on from $state next time. With "posts" in
     * $state only those posts and their fields are read.
     *
     * @param array{ids:int[],deep:bool,table:int,cursor:int,counts:array<int,int>,posts?:int[]} $state
     * @return bool True once every table has been read.
     */
    private static function run_usage_pass(array &$state, float $deadline = 0.0): bool
    {
        global $wpdb;

        $ids = array_map('intval', (array) $state['ids']);
        if (!$ids) {
            return true;
        }
        update_meta_cache('post', $ids);
        _prime_post_caches($ids, false, false);

        $numbers = array_flip($ids);
        $ids_only = (array) ($state['ids_only'] ?? array());
        $stems = self::stem_keys(array_diff($ids, array_keys($ids_only)));
        $attached = array();
        foreach ($ids as $id) {
            $attached[(int) wp_get_post_parent_id($id)][] = $id;
        }
        $targets = array();
        $was = array(self::$counting, self::$seed, self::$files, self::$hint);
        self::$counting = true;

        $tables = self::content_tables();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is built from fixed fragments and the core table allowlist only, and run through $wpdb->prepare() with every value as a placeholder.
        for ($t = (int) $state['table']; $t < count($tables); $t++, $state['table'] = $t, $state['cursor'] = 0) {
            list($table, $id_column, $key_column, $value_column, $owner_column) = $tables[$t];
            if (!$state['deep'] && !in_array($table, array($wpdb->posts, $wpdb->postmeta, $wpdb->options), true)) {
                continue;
            }
            $only = self::only_posts($state, $table);
            if ($only === null) {
                continue;
            }
            if ($t === 0) {
                $sql = "SELECT ID AS row_id, '' AS row_key, post_content AS row_value, NULL AS owner_id FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_content <> ''{$only} ORDER BY ID ASC LIMIT %d";
                $limit = (int) (self::PASS_ROWS / 4);
            } else {
                $owner_select = $owner_column !== '' ? "{$owner_column} AS owner_id" : 'NULL AS owner_id';
                $skip_keys = $table === $wpdb->postmeta ? " AND {$key_column} NOT IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')" : '';
                if ($table === $wpdb->options) {
                    // The plugin's own settings and run state (which lists every ID in a batch) are never uses.
                    $skip_keys = " AND {$key_column} NOT LIKE '\\_transient\\_%' AND {$key_column} NOT LIKE '\\_site\\_transient\\_%' AND {$key_column} NOT LIKE 'honeill\\_mdm\\_%' AND {$key_column} NOT LIKE 'honeill\\_media\\_%'";
                }
                if ($table === $wpdb->comments) {
                    $skip_keys = " AND {$value_column} LIKE '%/%'"; // an address, which a shop's many order notes don't have
                }
                $skip_keys .= self::live_rows($table) . $only;
                $sql = "SELECT {$id_column} AS row_id, {$key_column} AS row_key, {$value_column} AS row_value, {$owner_select} FROM {$table} WHERE {$id_column} > %d AND {$key_column} NOT LIKE '\\_honeill\\_%'{$skip_keys} ORDER BY {$id_column} ASC LIMIT %d";
                $limit = self::PASS_ROWS;
            }

            do {
                $rows = $wpdb->get_results($wpdb->prepare($sql, (int) $state['cursor'], $limit));
                if ($wpdb->last_error !== '') {
                    // What can't be read may use any of them, so each is kept.
                    foreach ($ids as $id) {
                        $state['counts'][$id] = (int) ($state['counts'][$id] ?? 0) + 1;
                        $state['where'][$id][] = $table . ', which couldn\'t be read';
                    }
                }
                foreach ($rows as $row) {
                    $value = (string) $row->row_value;
                    $shown = $table === $wpdb->posts ? self::shown_by_gallery($value, (int) $row->row_id, $attached) : array();
                    foreach (array_unique(array_merge(self::row_candidates($value, $numbers, $stems), $shown)) as $id) {
                        if ($id === ($t === 0 ? (int) $row->row_id : ($table === $wpdb->postmeta || $table === $wpdb->posts ? (int) $row->owner_id : 0))) {
                            continue; // what an image says about itself isn't a use of it
                        }
                        $targets[$id] = $targets[$id] ?? self::image_target($id, isset($ids_only[$id]));
                        list(self::$seed, self::$files, self::$hint) = $targets[$id];
                        if (in_array($id, $shown, true)) {
                            $uses = true;
                        } elseif ($t === 0) {
                            $uses = self::stored_value_rewrite($value, array(), $id, 0) !== $value;
                        } else {
                            $uses = self::meta_row_rewrite($table, (string) $row->row_key, $row->owner_id !== null ? (int) $row->owner_id : null, $value, array(), $id, 0) !== null;
                        }
                        if ($uses) {
                            $state['counts'][$id] = (int) ($state['counts'][$id] ?? 0) + 1;
                            if (count($state['where'][$id] ?? array()) < 5) {
                                $state['where'][$id][] = self::usage_place($table, $row);
                            }
                        }
                    }
                    $state['cursor'] = (int) $row->row_id;
                    // Between rows, not chunks: a chunk of long posts or many matches can take longer than a step.
                    if ($deadline > 0 && microtime(true) >= $deadline) {
                        break 3;
                    }
                }
            } while (count($rows) === $limit);
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        list(self::$counting, self::$seed, self::$files, self::$hint) = $was;

        return (int) $state['table'] >= count($tables);
    }

    /**
     * The images that a [gallery] or [playlist] in a text shows without naming them: those attached to its post, or to
     * the one its id names, as galleries were made before WordPress 3.5.
     *
     * @param array<int,int[]> $attached The images asked about, by the post they are attached to.
     * @return int[]
     */
    private static function shown_by_gallery(string $text, int $post, array $attached): array
    {
        $shown = array();
        preg_match_all('/\[(?:gallery|playlist)(?![\w-])([^\]]*)\]/i', $text, $found);
        foreach ($found[1] ?? array() as $attributes) {
            if (!preg_match('/(?<![\w-])(?:ids|include)\s*=/i', $attributes)) {
                $of = preg_match('/(?<![\w-])id\s*=\s*\\\\*["\']?(\d+)/i', $attributes, $m) ? (int) $m[1] : $post;
                $shown = array_merge($shown, $attached[$of] ?? array());
            }
        }

        return $shown;
    }

    /** Where a use was found, for the log: "post 12", "post 12, excerpt", "post 12, field _thumbnail_id", "option site_logo". */
    private static function usage_place(string $table, object $row): string
    {
        global $wpdb;

        $key = (string) $row->row_key;
        $owner = $row->owner_id !== null ? (int) $row->owner_id : 0;
        $kinds = array($wpdb->postmeta => 'post', $wpdb->termmeta => 'term', $wpdb->usermeta => 'user', $wpdb->commentmeta => 'comment');
        if ($table === $wpdb->comments) {
            return 'comment ' . (int) $row->row_id;
        }
        if ($table === $wpdb->posts) {
            return 'post ' . (int) $row->row_id . ($key !== '' ? ', excerpt' : ''); // the kind of post comes with an excerpt alone
        }
        if ($table === $wpdb->term_taxonomy) {
            return 'term ' . $owner . ', description';
        }
        if ($table === $wpdb->links) {
            return 'link ' . $owner;
        }
        if (isset($kinds[$table])) {
            return $kinds[$table] . ' ' . $owner . ', field ' . $key;
        }

        return 'option ' . $key;
    }

    /** @param int[] $ids */
    private static function new_find_pass(array $ids): array
    {
        return array('ids' => array_values(array_map('intval', $ids)), 'table' => 0, 'cursor' => 0, 'rows' => array());
    }

    /**
     * Where each attachment in a batch might be referred to, for a merge: one read of every table a merge
     * searches, keeping the rows whose numbers or file names point at one of them (row_candidates(), the test
     * the usage count relies on). Every row a merge would change is among them, so a merge limited to them
     * changes exactly what a search of the whole site would. A copy with more than FIND_ROWS_MAX rows in a
     * table, or one more than FIND_ROWS_ALL for the batch, gets false there: its merge searches that table in
     * full. With a deadline the read stops between chunks and carries on from $state next time.
     *
     * @param array{ids:int[],table:int,cursor:int,rows:array<int,array<int[]|false>>,held?:int} $state
     * @return bool True once every table has been read.
     */
    private static function run_find_pass(array &$state, float $deadline = 0.0): bool
    {
        global $wpdb;

        $ids = array_map('intval', (array) $state['ids']);
        if (!$ids) {
            return true;
        }
        update_meta_cache('post', $ids);

        $numbers = array_flip($ids);
        $stems = self::stem_keys($ids);

        $tables = array_merge(array(array($wpdb->posts, 'ID', '', 'post_content')), self::meta_tables());
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table and column names come from meta_tables(), a fixed list; values are prepared.
        for ($t = (int) $state['table']; $t < count($tables); $t++, $state['table'] = $t, $state['cursor'] = 0) {
            list($table, $id_column, $key_column, $value_column) = $tables[$t];
            if ($t === 0) {
                $sql = "SELECT ID AS row_id, post_content AS row_value FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_content <> '' ORDER BY ID ASC LIMIT %d";
                $limit = (int) (self::PASS_ROWS / 4);
            } else {
                $own = $table === $wpdb->options ? " AND {$key_column} NOT LIKE 'honeill\\_mdm\\_%' AND {$key_column} NOT LIKE 'honeill\\_media\\_%'" : self::live_rows($table);
                $sql = "SELECT {$id_column} AS row_id, {$value_column} AS row_value FROM {$table} WHERE {$id_column} > %d AND {$key_column} NOT LIKE '\\_honeill\\_%'{$own} ORDER BY {$id_column} ASC LIMIT %d";
                $limit = self::PASS_ROWS;
            }

            do {
                $rows = $wpdb->get_results($wpdb->prepare($sql, (int) $state['cursor'], $limit));
                foreach ($rows as $row) {
                    foreach (self::row_candidates((string) $row->row_value, $numbers, $stems) as $id) {
                        $found = $state['rows'][$id][$table] ?? array();
                        if ($found === false) {
                            continue;
                        }
                        $found[] = (int) $row->row_id;
                        $state['held'] = (int) ($state['held'] ?? 0) + 1;
                        if (count($found) > self::FIND_ROWS_MAX || $state['held'] > self::FIND_ROWS_ALL) {
                            $state['held'] -= count($found);
                            $found = false;
                        }
                        $state['rows'][$id][$table] = $found;
                    }
                    $state['cursor'] = (int) $row->row_id;
                    // Between rows, not chunks: a chunk of long posts or many matches can take longer than a step.
                    if ($deadline > 0 && microtime(true) >= $deadline) {
                        break 3;
                    }
                }
            } while (count($rows) === $limit);
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return (int) $state['table'] >= count($tables);
    }
}
