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
     * Whether anything may still show $id: a cautious count of every place a merge would look, including
     * ones it can't rewrite (an ACF field while ACF is switched off, a custom field from another plugin,
     * a third-party block). Run after repointing and before anything is deleted. With $ids_only, links to its
     * file don't count, because the file stays where it is.
     */
    private static function still_used(int $id, bool $ids_only = false): int
    {
        return self::replace_attachment_references($id, 0, true, false, $ids_only);
    }

    /**
     * Usage counts for many attachments at once (what still_used() or, with $deep false, the "Used in"
     * figure gives for each one), with one read of every table instead of one search per attachment.
     *
     * @param int[] $ids
     * @return array<int,int> attachment ID => places it is used
     */
    private static function count_usage_batch(array $ids, bool $deep = true): array
    {
        $ids = array_values(array_unique(array_filter(array_map('absint', $ids))));
        if (count($ids) === 1) {
            return array($ids[0] => self::replace_attachment_references($ids[0], 0, true, !$deep));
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
        return array('ids' => array_values($ids), 'deep' => $deep, 'table' => 0, 'cursor' => 0, 'counts' => array_fill_keys($ids, 0), 'ids_only' => array_fill_keys(array_map('intval', $ids_only), true), 'where' => array());
    }

    /**
     * One read of every table for a batch of attachments. A row can only refer to an attachment through its
     * ID (a bare number, wp-image-{ID}, a block attribute) or through one of its files, whose names all start
     * with the attachment's own file name; so each row is checked only against the attachments whose number
     * or file name appears in it, with exactly the rules a merge uses. The counts therefore match what a merge
     * would repoint. With a deadline the read stops between chunks and carries on from $state next time.
     *
     * @param array{ids:int[],deep:bool,table:int,cursor:int,counts:array<int,int>} $state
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
        $stems = array();
        foreach ($ids as $id) {
            foreach (isset($ids_only[$id]) ? array() : self::file_stems($id) as $stem) {
                $stems[$stem][] = $id;
            }
        }
        $targets = array();
        $was_counting = self::$counting;
        $was_seed = self::$seed;
        self::$counting = true;

        $tables = array_merge(array(array($wpdb->posts, 'ID', '', 'post_content', '')), self::meta_tables());
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is built from fixed fragments and the core table allowlist only, and run through $wpdb->prepare() with every value as a placeholder.
        for ($t = (int) $state['table']; $t < count($tables); $t++, $state['table'] = $t, $state['cursor'] = 0) {
            list($table, $id_column, $key_column, $value_column, $owner_column) = $tables[$t];
            if (!$state['deep'] && ($table === $wpdb->termmeta || $table === $wpdb->usermeta)) {
                continue;
            }
            if ($t === 0) {
                $sql = "SELECT ID AS row_id, '' AS row_key, post_content AS row_value, NULL AS owner_id FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_content <> '' ORDER BY ID ASC LIMIT %d";
                $limit = (int) (self::PASS_ROWS / 4);
            } else {
                $owner_select = $owner_column !== '' ? "{$owner_column} AS owner_id" : 'NULL AS owner_id';
                $skip_keys = $table === $wpdb->postmeta ? " AND {$key_column} NOT IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')" : '';
                if ($table === $wpdb->options) {
                    // The plugin's own settings and run state (which lists every ID in a batch) are never uses.
                    $skip_keys = " AND {$key_column} NOT LIKE '\\_transient\\_%' AND {$key_column} NOT LIKE '\\_site\\_transient\\_%' AND {$key_column} NOT LIKE 'honeill\\_mdm\\_%' AND {$key_column} NOT LIKE 'honeill\\_media\\_%'";
                }
                $sql = "SELECT {$id_column} AS row_id, {$key_column} AS row_key, {$value_column} AS row_value, {$owner_select} FROM {$table} WHERE {$id_column} > %d AND {$key_column} NOT LIKE '\\_honeill\\_%'{$skip_keys} ORDER BY {$id_column} ASC LIMIT %d";
                $limit = self::PASS_ROWS;
            }

            do {
                $rows = $wpdb->get_results($wpdb->prepare($sql, (int) $state['cursor'], $limit));
                foreach ($rows as $row) {
                    $value = (string) $row->row_value;
                    foreach (self::row_candidates($value, $numbers, $stems) as $id) {
                        if (!isset($targets[$id])) {
                            $only = isset($ids_only[$id]);
                            self::$seed = $only ? '' : self::path_seed($id);
                            $targets[$id] = array($only ? array() : self::build_url_map($id, 0), $only ? null : self::build_resized_context($id, 0), self::$seed);
                        }
                        $url_map = $targets[$id][0];
                        self::$resized = $targets[$id][1];
                        self::$seed = $targets[$id][2];
                        if ($t === 0) {
                            $uses = self::replace_in_string($value, $url_map, $id, 0) !== $value;
                        } else {
                            $uses = self::meta_row_rewrite($table, (string) $row->row_key, $row->owner_id !== null ? (int) $row->owner_id : null, $value, $url_map, $id, 0) !== null;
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

        self::$resized = null;
        self::$seed = $was_seed;
        self::$counting = $was_counting;

        return (int) $state['table'] >= count($tables);
    }

    /** Where a use was found, for the log: "post 12", "post 12, field _thumbnail_id", "option site_logo". */
    private static function usage_place(string $table, object $row): string
    {
        global $wpdb;

        $key = (string) $row->row_key;
        $owner = $row->owner_id !== null ? (int) $row->owner_id : 0;
        $kinds = array($wpdb->postmeta => 'post', $wpdb->termmeta => 'term', $wpdb->usermeta => 'user');
        if ($table === $wpdb->posts) {
            return 'post ' . (int) $row->row_id;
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
     * table gets false there: its merge searches that table in full. With a deadline the read stops between
     * chunks and carries on from $state next time.
     *
     * @param array{ids:int[],table:int,cursor:int,rows:array<int,array<string,int[]|false>>} $state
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
        $stems = array();
        foreach ($ids as $id) {
            foreach (self::file_stems($id) as $stem) {
                $stems[$stem][] = $id;
            }
        }

        $tables = array_merge(array(array($wpdb->posts, 'ID', '', 'post_content')), self::meta_tables());
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table and column names come from meta_tables(), a fixed list; values are prepared.
        for ($t = (int) $state['table']; $t < count($tables); $t++, $state['table'] = $t, $state['cursor'] = 0) {
            list($table, $id_column, $key_column, $value_column) = $tables[$t];
            if ($t === 0) {
                $sql = "SELECT ID AS row_id, post_content AS row_value FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_content <> '' ORDER BY ID ASC LIMIT %d";
                $limit = (int) (self::PASS_ROWS / 4);
            } else {
                $own = $table === $wpdb->options ? " AND {$key_column} NOT LIKE 'honeill\\_mdm\\_%' AND {$key_column} NOT LIKE 'honeill\\_media\\_%'" : '';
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
                        $state['rows'][$id][$table] = count($found) > self::FIND_ROWS_MAX ? false : $found;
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

    /**
     * The attachments in a batch that a stored value might refer to: those whose ID appears in it as a
     * whole number, and those whose file name starts a file name in it (sizes, "-scaled" and edited copies
     * all add "-something" to the original name).
     *
     * @param array<int|string,int>  $numbers attachment ID => anything
     * @param array<string,int[]>    $stems   file name without extension => attachment IDs
     * @return int[]
     */
    private static function row_candidates(string $value, array $numbers, array $stems): array
    {
        $found = array();
        if (preg_match_all('/\d+/', $value, $m)) {
            foreach (array_unique($m[0]) as $n) {
                if (isset($numbers[$n])) {
                    $found[(int) $n] = true;
                }
            }
        }
        if ($stems && preg_match_all('#([^/\\\\\s"\'<>()=,;:?&|*]+)\.[A-Za-z0-9]{2,5}(?![A-Za-z0-9])#', $value, $m)) {
            foreach (array_unique($m[1]) as $stem) {
                for ($i = 0; $i < 4; $i++) {
                    foreach ($stems[$stem] ?? array() as $id) {
                        $found[$id] = true;
                    }
                    $cut = strrpos($stem, '-');
                    if ($cut === false || $cut === 0) {
                        break;
                    }
                    $stem = substr($stem, 0, $cut);
                }
            }
        }
        return array_keys($found);
    }

    /**
     * File names (without extension) an attachment's files start with: its own file, the same without
     * "-scaled", and its original image.
     *
     * @return string[]
     */
    private static function file_stems(int $id): array
    {
        $stems = array();
        $file = (string) get_post_meta($id, '_wp_attached_file', true);
        if ($file !== '') {
            $stem = (string) preg_replace('/\.[^.]+$/', '', wp_basename($file));
            $stems[] = $stem;
            if (substr($stem, -7) === '-scaled') {
                $stems[] = substr($stem, 0, -7);
            }
        }
        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta) && !empty($meta['original_image']) && is_string($meta['original_image'])) {
            $stems[] = (string) preg_replace('/\.[^.]+$/', '', wp_basename($meta['original_image']));
        }
        return array_values(array_unique(array_filter($stems)));
    }
}
