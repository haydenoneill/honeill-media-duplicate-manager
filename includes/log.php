<?php
/**
 * The clean-up log: every merge and deletion is written to two tables of the plugin's own as it happens,
 * with what is needed to undo it while its files are still in quarantine.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Log
{
    private static function log_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'honeill_mdm_cleanups';
    }

    private static function parts_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'honeill_mdm_cleanup_parts';
    }

    private static function log_ready(): bool
    {
        return get_option(self::OPT_LOG_DB) === self::LOG_DB_VERSION;
    }

    /**
     * One row per clean-up, and one row for each thing it removed or changed. A part's `data` is what undo
     * needs and is emptied once undo is no longer possible; its `summary` says the same in words and stays.
     */
    private static function install_log(): void
    {
        if (self::log_ready()) {
            return;
        }
        global $wpdb;
        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        $collate = $wpdb->get_charset_collate();
        dbDelta(array(
            'CREATE TABLE ' . self::log_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  created datetime NOT NULL,
  expires datetime NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  type varchar(20) NOT NULL DEFAULT '',
  state varchar(20) NOT NULL DEFAULT '',
  run varchar(32) NOT NULL DEFAULT '',
  keep_id bigint(20) unsigned NOT NULL DEFAULT 0,
  label varchar(255) NOT NULL DEFAULT '',
  copies int(10) unsigned NOT NULL DEFAULT 0,
  files int(10) unsigned NOT NULL DEFAULT 0,
  refs int(10) unsigned NOT NULL DEFAULT 0,
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY state_expires (state,expires),
  KEY run (run)
) {$collate};",
            'CREATE TABLE ' . self::parts_table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  cleanup_id bigint(20) unsigned NOT NULL DEFAULT 0,
  kind varchar(12) NOT NULL DEFAULT '',
  state varchar(12) NOT NULL DEFAULT '',
  object_id bigint(20) unsigned NOT NULL DEFAULT 0,
  place varchar(191) NOT NULL DEFAULT '',
  bytes bigint(20) unsigned NOT NULL DEFAULT 0,
  summary text NOT NULL,
  data longtext,
  PRIMARY KEY  (id),
  KEY cleanup_id (cleanup_id),
  KEY object (kind,object_id)
) {$collate};",
        ));

        foreach (array(self::log_table(), self::parts_table()) as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checking that the plugin's own table was created.
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if ($found !== $table) {
                Honeill_MDM_Logger::error('log_tables', __('The clean-up log\'s database tables couldn\'t be created, so nothing can be merged or removed until they exist. The site\'s database user may not be allowed to create tables: ask your host.', 'honeill-media-duplicate-manager'), array('table' => $table));
                return;
            }
        }
        update_option(self::OPT_LOG_DB, self::LOG_DB_VERSION);
    }

    /** A time as the log stores it: UTC. */
    private static function log_time(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }

    /**
     * Start a log entry. 0 means it couldn't be written, and the clean-up must then change nothing.
     *
     * @param string $type merge | repoint (Safe mode: references moved, copies kept) | unused | thumbnails
     */
    private static function open_entry(string $type, int $keep_id, string $label): int
    {
        global $wpdb;

        if (!self::log_ready()) {
            return 0;
        }
        $now = time();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table.
        $ok = $wpdb->insert(self::log_table(), array(
            'created' => self::log_time($now),
            'expires' => self::log_time($now + self::get_quarantine_days() * DAY_IN_SECONDS),
            'user_id' => get_current_user_id(),
            'type' => $type,
            'state' => 'active',
            'run' => self::$run,
            'keep_id' => $keep_id,
            'label' => mb_substr($label, 0, 255),
        ));

        return $ok ? (int) $wpdb->insert_id : 0;
    }

    /**
     * Entries made by this request share a run, so a bulk action can be undone as one: the run the page
     * sent with it, or (with $make) a new one.
     */
    private static function start_run(bool $make = false): void
    {
        $run = substr(self::post_key('run'), 0, 32);
        self::$run = $run !== '' || !$make ? $run : substr(md5(uniqid((string) wp_rand(), true)), 0, 16);
    }

    /**
     * The entry that the rest of a clean-up, carried on from this person's last request, is added to. With
     * $unfinished, only one no copy has been added to yet: left by a step that was cut short.
     */
    private static function continuing_entry(string $type, int $keep_id, bool $unfinished = false): int
    {
        global $wpdb;

        if (!self::log_ready()) {
            return 0;
        }
        $table = self::log_table();
        $parts = self::parts_table();
        $where = $unfinished ? " AND NOT EXISTS (SELECT 1 FROM {$parts} p WHERE p.cleanup_id = c.id AND p.kind = 'attachment')" : '';
        if ($unfinished && self::$run === '') {
            return 0;
        }
        // A run's steps can run as whoever has the page open, so an unfinished entry is found by its run.
        $who = $unfinished ? $wpdb->prepare('c.run = %s', self::$run) : $wpdb->prepare('c.user_id = %d', get_current_user_id());
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; values are prepared.
        return (int) $wpdb->get_var($wpdb->prepare("SELECT c.id FROM {$table} c WHERE c.type = %s AND c.keep_id = %d AND {$who} AND c.state = 'active' AND c.created >= %s{$where} ORDER BY c.id DESC LIMIT 1", $type, $keep_id, self::log_time(time() - 10 * MINUTE_IN_SECONDS)));
    }

    /**
     * Add a row to an entry and return its ID (0 when it couldn't be written).
     *
     * @param string $kind   attachment (a copy the clean-up dealt with) | change (a stored value it rewrote)
     * @param string $state  attachment: held (in quarantine) | kept (left in the library) | binned (in WordPress's
     *                       own bin, from before 0.16.0) | restored | deleted. change: done | undone | edited.
     * @param int    $object The attachment, or the post, term or user whose value changed.
     * @param string $place  attachment: its file. change: "posts", or the table and key, as in "postmeta:_thumbnail_id".
     */
    private static function add_part(int $entry, string $kind, string $state, int $object, string $place, int $bytes, string $summary, array $data): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own table.
        $ok = $wpdb->insert(self::parts_table(), array(
            'cleanup_id' => $entry,
            'kind' => $kind,
            'state' => $state,
            'object_id' => $object,
            'place' => mb_substr($place, 0, 191),
            'bytes' => $bytes,
            'summary' => $summary,
            'data' => self::pack_data($data),
        ));

        return $ok ? (int) $wpdb->insert_id : 0;
    }

    /** Move a part on to a new state. What undo needed goes with it unless $keep_data. */
    private static function set_part(int $part, string $state, bool $keep_data = false): void
    {
        global $wpdb;

        $fields = array('state' => $state);
        if (!$keep_data) {
            $fields['data'] = null;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
        $wpdb->update(self::parts_table(), $fields, array('id' => $part));
    }

    private static function drop_part(int $part): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
        $wpdb->delete(self::parts_table(), array('id' => $part));
    }

    private static function set_entry_state(int $entry, string $state): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
        $wpdb->update(self::log_table(), array('state' => $state), array('id' => $entry));
    }

    /** The newest row this entry has about a copy, or null: a step cut short may have got that far. */
    private static function copy_part(int $entry, int $id): ?object
    {
        global $wpdb;

        $table = self::parts_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        $part = $entry ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE cleanup_id = %d AND kind = 'attachment' AND object_id = %d ORDER BY id DESC LIMIT 1", $entry, $id)) : null;

        return $part ?: null;
    }

    /** Add to an entry's totals as each copy is finished, so they are right even if the request is cut short. */
    private static function bump_entry(int $entry, int $copies, int $files, int $refs, int $bytes): void
    {
        global $wpdb;

        $table = self::log_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET copies = copies + %d, files = files + %d, refs = refs + %d, bytes = bytes + %d WHERE id = %d", $copies, $files, $refs, $bytes, $entry));
    }

    /** Whether an entry counts fewer copies than it holds: a step was cut short between holding a copy and counting it. */
    private static function entry_short(int $entry): bool
    {
        global $wpdb;

        $table = self::log_table();
        $parts = self::parts_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; values are prepared.
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$table} c WHERE c.id = %d AND c.copies < (SELECT COUNT(*) FROM {$parts} p WHERE p.cleanup_id = c.id AND p.kind = 'attachment' AND p.state = 'held')", $entry));
    }

    /** An entry with nothing to undo (copies left in the library with no reference moved) isn't worth keeping. */
    private static function discard_if_empty(int $entry): void
    {
        global $wpdb;

        $parts = self::parts_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        if ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$parts} WHERE cleanup_id = %d AND NOT (kind = 'attachment' AND state = 'kept')", $entry)) === 0) {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own tables.
            $wpdb->delete($parts, array('cleanup_id' => $entry));
            $wpdb->delete(self::log_table(), array('id' => $entry));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    private static function get_entry(int $id): ?object
    {
        global $wpdb;

        if (!$id || !self::log_ready()) {
            return null;
        }
        $table = self::log_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        $entry = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        return is_object($entry) ? $entry : null;
    }

    /**
     * An entry's parts, oldest first.
     *
     * @return object[]
     */
    private static function get_parts(int $entry, string $kind = ''): array
    {
        global $wpdb;

        $table = self::parts_table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        if ($kind !== '') {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE cleanup_id = %d AND kind = %s ORDER BY id ASC", $entry, $kind));
        } else {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE cleanup_id = %d ORDER BY id ASC", $entry));
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return is_array($rows) ? $rows : array();
    }

    /**
     * What undo needs, packed for the `data` column: compressed where the server can, and always plain
     * ASCII, because WordPress refuses to store text that isn't valid in the table's character set and an
     * old page or an image's details can hold anything.
     * ponytail: a rewritten value is kept whole, not as a patch against the new one. A patch would be far
     * smaller if a site ever fills its database with these; nothing so far suggests one does.
     */
    private static function pack_data(array $data): string
    {
        $raw = (string) maybe_serialize($data);
        // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- bytes made safe for a text column, not obfuscation.
        if (function_exists('gzdeflate')) {
            $packed = gzdeflate($raw, 6);
            if (is_string($packed)) {
                return 'z' . base64_encode($packed);
            }
        }
        return 'b' . base64_encode($raw);
        // phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    }

    /** @return array<string,mixed> What undo needs for a part ([] once it has been emptied, or if it can't be read). */
    private static function part_data(object $part): array
    {
        $packed = isset($part->data) && is_string($part->data) ? $part->data : '';
        if (strlen($packed) < 2) {
            return array();
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reading back what pack_data() stored.
        $raw = base64_decode(substr($packed, 1), true);
        if ($packed[0] === 'z') {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged value reads as nothing.
            $raw = is_string($raw) && function_exists('gzinflate') ? @gzinflate($raw) : false;
        } elseif ($packed[0] !== 'b') {
            return array();
        }
        $data = is_string($raw) ? maybe_unserialize($raw) : array();
        return is_array($data) ? $data : array();
    }

    /**
     * What a rewrite replaced with what: the pieces of a stored value that differ, each old one beside the
     * new. Worked out from the two values alone, so it shows what changed however the change was made.
     * A number that only moved because a string inside serialised data changed length is left out.
     *
     * @param int $id The attachment ID being replaced: a changed number is only reported when it is this one.
     * @return array<int,array{0:string,1:string}>
     */
    private static function changed_pieces(string $old, string $new, int $id = 0, int $limit = 6): array
    {
        $split = '/(?:[\s"\'<>(){}\[\],;=]+|:(?=[\d"]))/';
        $a = preg_split($split, $old);
        $b = preg_split($split, $new);
        $pairs = array();

        if (is_array($a) && is_array($b) && count($a) === count($b)) {
            foreach ($a as $i => $piece) {
                if ($piece === $b[$i] || (ctype_digit($piece) && ctype_digit($b[$i]) && (int) $piece !== $id)) {
                    continue;
                }
                $pairs[$piece . "\0" . $b[$i]] = array($piece, $b[$i]);
                if (count($pairs) >= $limit) {
                    break;
                }
            }
        }

        if (!$pairs && $old !== $new) {
            // Not the same shape (an ID dropped from a list, say): show the stretch that differs, out to the nearest breaks.
            $breaks = " \t\r\n\"'<>(){}[];=";
            $max = min(strlen($old), strlen($new));
            $start = 0;
            while ($start < $max && $old[$start] === $new[$start]) {
                $start++;
            }
            $end = 0;
            while ($end < $max - $start && $old[strlen($old) - 1 - $end] === $new[strlen($new) - 1 - $end]) {
                $end++;
            }
            for ($n = 0; $n < 120 && $start > 0 && strpos($breaks, $old[$start - 1]) === false; $n++) {
                $start--;
            }
            for ($n = 0; $n < 120 && $end > 0 && strpos($breaks, $old[strlen($old) - $end]) === false; $n++) {
                $end--;
            }
            $pairs[] = array((string) substr($old, $start, strlen($old) - $start - $end), (string) substr($new, $start, strlen($new) - $start - $end));
        }

        return array_values($pairs);
    }

    /** Those pieces as lines of text, "old → new", for the log, the CSV and the preview. */
    private static function summarise(string $old, string $new): string
    {
        $lines = array();
        foreach (self::changed_pieces($old, $new, self::$copy) as $pair) {
            $sides = array();
            foreach ($pair as $side) {
                $side = str_replace('\\/', '/', $side);
                $sides[] = mb_strlen($side) > 200 ? mb_substr($side, 0, 90) . ' … ' . mb_substr($side, -90) : $side;
            }
            $lines[] = $sides[0] . ' → ' . ($sides[1] === '' ? __('(removed)', 'honeill-media-duplicate-manager') : $sides[1]);
        }
        return wp_check_invalid_utf8(implode("\n", $lines), true);
    }

    /** The logged name of one of the tables a merge rewrites ('' for any other). */
    private static function place_of_table(string $table): string
    {
        global $wpdb;

        $names = array($wpdb->postmeta => 'postmeta', $wpdb->termmeta => 'termmeta', $wpdb->usermeta => 'usermeta', $wpdb->options => 'options');
        return $names[$table] ?? '';
    }

    /**
     * The table and columns that a logged name means on this site, from the same fixed list a merge uses.
     *
     * @return array{0:string,1:string,2:string,3:string,4:string}|null
     */
    private static function table_of_place(string $place): ?array
    {
        foreach (self::meta_tables() as $t) {
            if ($place !== '' && self::place_of_table($t[0]) === $place) {
                return $t;
            }
        }
        return null;
    }

    /**
     * Every stored value a clean-up rewrites comes through here just before it is changed. A real change
     * is written to the entry in progress with the value as it was; false means that couldn't be done, and
     * the caller must then leave the value alone. A dry run only notes it, when a preview is being made.
     *
     * @param string   $place posts | postmeta | termmeta | usermeta | options
     * @param int      $row   The row's ID in that table.
     * @param int|null $owner The post, term or user the row belongs to.
     * @param array    $extra Anything more undo should have ("removed": lines taken off an image's details).
     */
    private static function note_change(string $place, int $row, string $key, ?int $owner, string $old, string $new, bool $dry_run, array $extra = array()): bool
    {
        $where = $place === 'posts' ? $place : $place . ':' . $key;
        $object = $place === 'posts' ? $row : (int) $owner;

        if ($dry_run) {
            if (is_array(self::$preview)) {
                self::$preview[] = array('place' => $where, 'object' => $object, 'summary' => self::summarise($old, $new));
            }
            return true;
        }
        if (!self::$entry || $place === '') {
            return false;
        }

        return self::add_part(self::$entry, 'change', 'done', $object, $where, 0, self::summarise($old, $new), $extra + array(
            'row' => $row,
            'key' => $key,
            'copy' => self::$copy,
            'old' => $old,
            'hash' => md5($new),
        )) > 0;
    }

    /**
     * The same for a change that isn't one stored value: alt text or a caption copied to the kept image
     * (place "alt" or "fields"), or one of Yoast SEO's records (place "yoast").
     */
    private static function note_other(string $place, int $object, string $summary, array $data, bool $dry_run = false): bool
    {
        if ($dry_run) {
            if (is_array(self::$preview)) {
                self::$preview[] = array('place' => $place, 'object' => $object, 'summary' => $summary);
            }
            return true;
        }
        if (!self::$entry) {
            return false;
        }
        return self::add_part(self::$entry, 'change', 'done', $object, $place, 0, wp_check_invalid_utf8($summary, true), $data + array('copy' => self::$copy)) > 0;
    }

    /**
     * Undo one clean-up. Everything it put in quarantine comes back first: all of it, or nothing is
     * touched. Then each value it rewrote is put back as it was, unless that value has been edited since,
     * and any alt text, caption or description it copied to the kept image is taken off again.
     * ponytail: one request, however big the entry. An entry is one group; if a single group ever holds
     * so many references that this times out, undo needs the same time-boxed steps a merge has.
     *
     * @return array{type:string,text:string,done:bool}
     */
    private static function undo_entry(int $id): array
    {
        global $wpdb;

        $entry = self::get_entry($id);
        if (!$entry || $entry->state !== 'active') {
            return array('type' => 'warning', 'text' => __('That clean-up can no longer be undone.', 'honeill-media-duplicate-manager'), 'done' => false);
        }

        $held = array();
        $binned = array();
        $changes = array();
        $images = (int) $entry->keep_id ? array((int) $entry->keep_id) : array();
        foreach (self::get_parts($id) as $part) {
            if ($part->kind === 'change') {
                if ($part->state === 'done') {
                    $changes[] = $part;
                }
                continue;
            }
            if ($part->state === 'held') {
                $held[] = $part;
            } elseif ($part->state === 'binned') {
                $binned[] = $part;
            }
            if ((int) $part->object_id) {
                $images[] = (int) $part->object_id;
            }
        }

        // Every image a reference would point at again must still exist, or putting references back would break pages.
        foreach (array_unique($images) as $image) {
            if (get_post_type($image) !== 'attachment') {
                return array('type' => 'error', 'text' => __('That clean-up can\'t be undone because one of its images has since been deleted for good. Nothing was changed.', 'honeill-media-duplicate-manager'), 'done' => false);
            }
        }
        foreach ($held as $part) {
            $problem = self::restore_problem($part);
            if ($problem !== '') {
                return array('type' => 'error', 'text' => self::restore_problem_text($problem, (string) $part->place) . ' ' . __('Nothing was changed.', 'honeill-media-duplicate-manager'), 'done' => false);
            }
        }

        $back = 0;
        $files_back = 0;
        foreach ($held as $part) {
            $problem = self::restore_item($part);
            if ($problem !== '') {
                return array('type' => 'error', 'text' => self::restore_problem_text($problem, (string) $part->place) . ' ' . __('What had already been put back stays back; the references were not touched. Try again once that is sorted out.', 'honeill-media-duplicate-manager'), 'done' => false);
            }
            if ((string) $part->kind === 'file') {
                $files_back++;
            } else {
                $back++;
            }
        }
        foreach ($binned as $part) {
            if (get_post_status((int) $part->object_id) === 'trash') {
                wp_untrash_post((int) $part->object_id);
                $back++;
            }
            self::set_part((int) $part->id, 'restored');
        }

        $restored = 0;
        $edited = 0;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tables and columns come from the plugin's own fixed list (table_of_place()); values are prepared.
        foreach (array_reverse($changes) as $part) {
            $data = self::part_data($part);
            $place = (string) strtok((string) $part->place, ':');
            $done = false;

            if ($place === 'alt') {
                delete_post_meta((int) $part->object_id, '_wp_attachment_image_alt');
                $done = true;
            } elseif ($place === 'fields') {
                $fields = array_intersect((array) ($data['fields'] ?? array()), array('post_excerpt', 'post_content'));
                if ($fields) {
                    $wpdb->update($wpdb->posts, array_fill_keys($fields, ''), array('ID' => (int) $part->object_id));
                    clean_post_cache((int) $part->object_id);
                }
                $done = true;
            } elseif ($place === 'yoast') {
                $before = array_intersect_key((array) ($data['before'] ?? array()), array_flip(array('open_graph_image', 'open_graph_image_id', 'open_graph_image_meta', 'twitter_image', 'twitter_image_id')));
                if ($before) {
                    $done = false !== $wpdb->update($wpdb->prefix . 'yoast_indexable', $before, array('id' => (int) $part->object_id));
                }
            } else {
                $old = isset($data['old']) && is_string($data['old']) ? $data['old'] : null;
                $row = (int) ($data['row'] ?? 0);
                $t = $place === 'posts' ? array($wpdb->posts, 'ID', '', 'post_content', '') : self::table_of_place($place);
                if ($t && $old !== null && $row) {
                    $now = $wpdb->get_var($wpdb->prepare("SELECT {$t[3]} FROM {$t[0]} WHERE {$t[1]} = %d", $row));
                    if ($now !== null && md5((string) $now) === (string) ($data['hash'] ?? '')) {
                        $wpdb->update($t[0], array($t[3] => $old), array($t[1] => $row));
                        if ($place === 'posts') {
                            clean_post_cache($row);
                        } else {
                            self::invalidate_meta_cache($t[0], (int) $part->object_id ?: null, (string) ($data['key'] ?? ''));
                            self::note_elementor_change($t[0], (string) ($data['key'] ?? ''), (int) $part->object_id ?: null);
                        }
                        $done = true;
                    } elseif ($now !== null && !empty($data['removed']) && is_array($data['removed'])) {
                        // An image's details that a later clean-up has changed again: put back just the lines this one took off.
                        $meta = maybe_unserialize((string) $now);
                        if (is_array($meta)) {
                            foreach ((array) ($data['removed']['sizes'] ?? array()) as $size_name => $size) {
                                if (!isset($meta['sizes'][$size_name])) {
                                    $meta['sizes'][$size_name] = $size;
                                }
                            }
                            if (!empty($data['removed']['original']) && empty($meta['original_image'])) {
                                $meta['original_image'] = $data['removed']['original'];
                            }
                            $wpdb->update($t[0], array($t[3] => maybe_serialize($meta)), array($t[1] => $row));
                            self::invalidate_meta_cache($t[0], (int) $part->object_id ?: null, (string) ($data['key'] ?? ''));
                            $done = true;
                        }
                    }
                }
            }

            if ($done) {
                $restored += in_array($place, array('alt', 'fields'), true) ? 0 : 1;
                self::set_part((int) $part->id, 'undone');
            } else {
                $edited++;
                self::set_part((int) $part->id, 'edited');
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        self::flush_elementor_css();
        foreach (array_unique($images) as $image) {
            delete_transient('honeill_mdm_usage_' . $image);
            delete_post_meta($image, self::USAGE_META);
        }
        self::set_entry_state($id, 'undone');
        Honeill_MDM_Logger::info('cleanup_undone', 'Clean-up undone.', array('entry' => $id, 'type' => (string) $entry->type, 'kept' => (int) $entry->keep_id, 'back' => $back, 'files' => $files_back, 'restored' => $restored, 'edited' => $edited));

        $text = array(__('Undone.', 'honeill-media-duplicate-manager'));
        if ($back > 0) {
            /* translators: %d: number of attachments put back in the media library. */
            $text[] = sprintf(_n('%d attachment is back in the media library with its files.', '%d attachments are back in the media library with their files.', $back, 'honeill-media-duplicate-manager'), $back);
        }
        if ($files_back > 0) {
            /* translators: %d: number of files moved back out of quarantine. */
            $text[] = sprintf(_n('%d file is back where it was.', '%d files are back where they were.', $files_back, 'honeill-media-duplicate-manager'), $files_back);
        }
        if ($restored > 0) {
            /* translators: %d: number of places put back. */
            $text[] = sprintf(_n('%d place was put back as it was.', '%d places were put back as they were.', $restored, 'honeill-media-duplicate-manager'), $restored);
        }
        if ($edited > 0) {
            /* translators: %d: number of places left as they are. */
            $text[] = sprintf(_n('%d place has been edited since, so it was left as it is.', '%d places have been edited since, so they were left as they are.', $edited, 'honeill-media-duplicate-manager'), $edited);
        }
        // A restored image keeps its fingerprint, so it is back in its exact and similar groups at once; what
        // the other scans noted about it went when it was removed.
        if ($back > 0 && (string) $entry->type === 'thumbnails') {
            $text[] = __('Scan for imported thumbnails again to see them listed.', 'honeill-media-duplicate-manager');
        } elseif ($back > 0 && (string) $entry->type === 'unused') {
            $text[] = __('Check usage again on the Unused Media tab to see them listed.', 'honeill-media-duplicate-manager');
        }

        return array('type' => $edited ? 'warning' : 'success', 'text' => implode(' ', $text), 'done' => true);
    }

    /**
     * Merges recorded for undo by versions before 0.16.0 move into the log, so they can still be undone.
     * Their copies, if any were removed, are in WordPress's own bin and stay under its rules.
     */
    private static function migrate_undo_records(): void
    {
        $records = get_option(self::OPT_UNDO, null);
        if (!is_array($records) || !self::log_ready()) {
            return;
        }

        foreach ($records as $record) {
            if (!is_array($record) || empty($record['entries']) || !is_array($record['entries'])) {
                continue;
            }
            $binned = array();
            foreach ($record['entries'] as $e) {
                if (is_array($e) && ($e[0] ?? '') === 'trash') {
                    $binned[] = (int) $e[1];
                }
            }
            $keep = (int) ($record['keep'] ?? 0);
            $entry = self::open_entry($binned ? 'merge' : 'repoint', $keep, wp_basename((string) get_attached_file($keep)));
            if (!$entry) {
                return;
            }

            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own table.
            $wpdb->update(self::log_table(), array('created' => self::log_time((int) ($record['time'] ?? time())), 'user_id' => (int) ($record['user'] ?? 0)), array('id' => $entry));

            $copies = array_unique(array_map('intval', array_merge((array) ($record['from'] ?? array()), (array) ($record['merged'] ?? array()))));
            foreach ($copies as $copy) {
                self::add_part($entry, 'attachment', in_array($copy, $binned, true) ? 'binned' : 'kept', $copy, (string) get_post_meta($copy, '_wp_attached_file', true), 0, '', array());
            }

            $refs = 0;
            self::$entry = $entry;
            foreach ($record['entries'] as $e) {
                if (!is_array($e)) {
                    continue;
                }
                switch ($e[0] ?? '') {
                    case 'post':
                        $refs += (int) self::add_part($entry, 'change', 'done', (int) $e[1], 'posts', 0, '', array('row' => (int) $e[1], 'key' => '', 'copy' => 0, 'old' => (string) $e[2], 'hash' => (string) $e[3])) > 0;
                        break;
                    case 'meta':
                        $place = self::place_of_table((string) $e[1]);
                        if ($place !== '') {
                            $refs += (int) self::add_part($entry, 'change', 'done', (int) $e[5], $place . ':' . $e[6], 0, '', array('row' => (int) $e[4], 'key' => (string) $e[6], 'copy' => 0, 'old' => (string) $e[7], 'hash' => (string) $e[8])) > 0;
                        }
                        break;
                    case 'yoast':
                        $refs += (int) self::note_other('yoast', (int) $e[1], '', array('before' => (array) $e[2]));
                        break;
                    case 'alt':
                        self::note_other('alt', (int) $e[1], '', array());
                        break;
                    case 'fields':
                        self::note_other('fields', (int) $e[1], '', array('fields' => (array) $e[2]));
                        break;
                }
            }
            self::$entry = 0;
            self::bump_entry($entry, count((array) ($record['merged'] ?? array())), 0, $refs, 0);
        }

        delete_option(self::OPT_UNDO);
    }
}
