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
        return (string) get_option(self::OPT_LOG_DB, '') !== '';
    }

    /** Said on every tab and by Site Health while log_ready() says no: no scan runs either then, see maybe_upgrade(). */
    private static function no_tables_text(): string
    {
        return __('The plugin\'s database tables don\'t exist, so nothing can be scanned, merged or removed. They are created when an admin page loads; if this message stays, the site\'s database user may not be allowed to create tables: ask your host.', 'honeill-media-duplicate-manager');
    }

    /**
     * One row per clean-up, and one row for each thing it removed or changed. A part's `data` is what undo
     * needs and is emptied once undo is no longer possible; its `summary` says the same in words and stays.
     */
    private static function install_log(): void
    {
        if (get_option(self::OPT_LOG_DB) === self::LOG_DB_VERSION) {
            return;
        }
        global $wpdb;
        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        $collate = $wpdb->get_charset_collate();
        $shown = $wpdb->hide_errors(); // a refusal goes in the log, not on the page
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
  KEY object (kind,object_id),
  KEY place (place)
) {$collate};",
        ));
        $wpdb->show_errors($shown);

        foreach (array(self::log_table(), self::parts_table()) as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checking that the plugin's own table was created.
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
            if (!$found) { // not compared: a Windows server answers in lower case
                Honeill_MDM_Logger::error('log_tables', __('The clean-up log\'s database tables couldn\'t be created, so nothing can be merged or removed until they exist. The site\'s database user may not be allowed to create tables: ask your host.', 'honeill-media-duplicate-manager'), array('table' => $table));
                return;
            }
        }
        update_option(self::OPT_LOG_DB, self::LOG_DB_VERSION);
    }

    /** Tables that have gone although the options say that they are there (a partial restore can do that) are made again, empty. */
    private static function find_tables(): void
    {
        global $wpdb;

        $lost = Honeill_MDM_Fingerprints::lost() && Honeill_MDM_Fingerprints::install();
        foreach (self::log_ready() ? array(self::log_table(), self::parts_table()) : array() as $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- whether the plugin's own table is there now.
            if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) && $wpdb->last_error === '') {
                delete_option(self::OPT_LOG_DB);
                self::install_log();
                $lost = true;
                // Its numbers go on from those that the other table still knows, or a new clean-up would get the parts of an old one.
                $last = (int) $wpdb->get_var('SELECT MAX(cleanup_id) FROM ' . self::parts_table()); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- the plugin's own table; no input.
                if ($last > 0 && !self::get_entry($last)) {
                    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above: a row that takes the number, and goes again.
                    $wpdb->insert(self::log_table(), array('id' => $last, 'created' => self::log_time(time()), 'expires' => self::log_time(time())));
                    $wpdb->delete(self::log_table(), array('id' => $last));
                    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                }
            }
        }
        if ($lost) {
            Honeill_MDM_Logger::warning('tables_lost', __('A database table of the plugin\'s was gone, so it was made again, empty. Scan the library again. If it was the Clean-up Log\'s, what was in quarantine can no longer be put back from here.', 'honeill-media-duplicate-manager'));
        }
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

    /** Whether an entry can still be added to: nobody has undone or closed it. */
    private static function entry_open(int $entry): bool
    {
        $row = self::get_entry($entry);

        return $row !== null && $row->state === 'active';
    }

    /**
     * Taking images away, bringing them back and deleting them for good happen one at a time, whoever asks. A named lock
     * of the database's sees to that: it ends with the request that has it, however that ends, so none is ever left
     * behind. Where the database has no such locks each goes ahead, and hold_files() still looks at the entry.
     *
     * @param int $wait Seconds to wait for whoever has it.
     * @return bool False when somebody else had it all that time: nothing may be changed then.
     */
    private static function take_turn(int $wait = 10): bool
    {
        global $wpdb;

        if (self::$turns === 0) {
            $quiet = $wpdb->suppress_errors(true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock has to be asked of the database itself.
            $given = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::turn_name(), $wait));
            $wpdb->suppress_errors($quiet);
            $wpdb->last_error = '';
            if ((string) $given === '0') {
                return false;
            }
        }
        self::$turns++;

        return true;
    }

    /**
     * The turn, for what moves references or needs them to stay where they were looked up: not while a "Merge all" run is
     * between two steps either, as the next one goes by what it has counted. Whoever has the turn already has asked.
     */
    private static function take_quiet_turn(): bool
    {
        $inside = self::$turns > 0;
        if (!self::take_turn()) {
            return false;
        }
        if (!$inside && self::merge_run_busy()) {
            self::end_turn();
            return false;
        }

        return true;
    }

    /** Let the next one in. Nothing happens when the turn wasn't given. */
    private static function end_turn(): void
    {
        global $wpdb;

        if (self::$turns > 0 && --self::$turns === 0) {
            $quiet = $wpdb->suppress_errors(true);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as above.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::turn_name()));
            $wpdb->suppress_errors($quiet);
            $wpdb->last_error = '';
        }
    }

    /** The lock's name: a server's are shared by every site on it, and can't be longer than 64 characters. */
    private static function turn_name(): string
    {
        return 'honeill_mdm_' . md5((defined('DB_NAME') ? constant('DB_NAME') : '') . self::log_table());
    }

    /** What is said when the turn wasn't given. */
    private static function turn_text(): string
    {
        return self::merge_run_busy()
            ? __('A "Merge all" run hasn\'t finished. Wait for it or cancel it, then try again. Nothing was changed.', 'honeill-media-duplicate-manager')
            : __('A merge or another clean-up is at work at the moment. Wait until it has finished, then try again. Nothing was changed.', 'honeill-media-duplicate-manager');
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

    /**
     * Add to an entry's totals as each copy is finished, so they are right even if the request is cut short. Files that have
     * left the entry again are taken off, but never more of them than it had counted.
     */
    private static function bump_entry(int $entry, int $copies, int $files, int $refs, int $bytes): void
    {
        global $wpdb;

        $table = self::log_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET copies = copies + %d, files = GREATEST(CAST(files AS SIGNED) + %d, 0), refs = refs + %d, bytes = GREATEST(CAST(bytes AS SIGNED) + %d, 0) WHERE id = %d", $copies, $files, $refs, $bytes, $entry));
    }

    /**
     * Raise entries' totals to what their parts add up to. A part is written before anything moves, so where a request was
     * cut short, the parts know of more than had been counted by then. A held part's summary has a line for each file, and
     * neither an image's details (its text, or the list of its sizes) nor what a merge left in the library was counted.
     *
     * @param string $which SQL that says which entries, made by the caller and never from input.
     */
    private static function count_parts(string $which): void
    {
        global $wpdb;

        $table = self::log_table();
        $of = 'FROM ' . self::parts_table() . " p WHERE p.cleanup_id = {$table}.id";
        $gone = "{$of} AND p.kind IN ('attachment', 'file') AND p.state IN ('held', 'deleted')";
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; no input.
        $wpdb->query("UPDATE {$table} SET
            copies = GREATEST(copies, (SELECT COUNT(*) {$of} AND p.kind = 'attachment' AND ((type = 'repoint' AND p.state = 'kept') OR (type <> 'repoint' AND p.state IN ('held', 'deleted'))))),
            files = GREATEST(files, (SELECT COALESCE(SUM(1 + LENGTH(p.summary) - LENGTH(REPLACE(p.summary, CHAR(10), ''))), 0) {$gone} AND p.summary <> '')),
            refs = GREATEST(refs, (SELECT COUNT(*) {$of} AND p.kind = 'change' AND p.place NOT IN ('alt', 'fields', 'postmeta:_wp_attachment_metadata'))),
            bytes = GREATEST(bytes, (SELECT COALESCE(SUM(p.bytes), 0) {$gone}))
            WHERE {$which}");
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * Put right what a request that died part-way left behind: a copy whose files had moved while its record was still in
     * the library, where it shows as a broken image, goes back as it was; one that had just reached the bin comes off
     * WordPress's own emptying of it (bin_attachment()); and the totals are worked out again. Only what is a quarter of an
     * hour old, so that nobody can still be at work on it; a run that hasn't finished sees to its own.
     *
     * @param bool $all Every entry that can still be undone, with the totals of the last week's (the daily job), or the
     *                  newest 20, with the totals of what was mended (each time the screen opens).
     */
    private static function mend_cut_short(bool $all = false): void
    {
        global $wpdb;

        if (!self::log_ready() || self::merge_run_busy() || !self::take_turn(0)) {
            return;
        }
        $table = self::log_table();
        $parts = self::parts_table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from the site prefix; values are prepared.
        $which = $wpdb->prepare("state = 'active' AND created < %s AND id > %d", self::log_time(time() - 15 * MINUTE_IN_SECONDS), $all ? 0 : (int) $wpdb->get_var("SELECT MAX(id) FROM {$table}") - 20);
        $half = (array) $wpdb->get_results("SELECT p.* FROM {$parts} p INNER JOIN {$wpdb->posts} o ON o.ID = p.object_id WHERE p.kind = 'attachment' AND p.state = 'held' AND o.post_status <> 'trash' AND p.cleanup_id IN (SELECT id FROM {$table} WHERE {$which}) ORDER BY p.id ASC LIMIT 50");
        $wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_wp_trash_meta_time' AND post_id IN (SELECT object_id FROM {$parts} WHERE kind = 'attachment' AND state = 'held')");
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $mended = array();
        foreach ($half as $part) {
            $id = (int) $part->object_id;
            if (self::restore_item($part, false) === '') {
                self::drop_part((int) $part->id);
                self::add_part((int) $part->cleanup_id, 'attachment', 'kept', $id, (string) $part->place, 0, '', array('orphan' => !file_exists((string) get_attached_file($id))));
                self::discard_if_empty((int) $part->cleanup_id);
                $mended[$id] = (int) $part->cleanup_id;
            }
        }
        if ($all) {
            self::count_parts($wpdb->prepare("state = 'active' AND created BETWEEN %s AND %s", self::log_time(time() - WEEK_IN_SECONDS), self::log_time(time() - DAY_IN_SECONDS)));
        }
        if ($mended) {
            self::count_parts('id IN (' . implode(',', $mended) . ')');
        }
        self::end_turn();
        if ($mended) {
            Honeill_MDM_Logger::warning('mended', __('A clean-up was stopped part-way, with copies half-way into quarantine. They have been put back in the library.', 'honeill-media-duplicate-manager'), array('attachments' => array_keys($mended)));
        }
    }

    /** An entry with nothing to undo (copies left in the library with no reference moved) isn't worth keeping. */
    private static function discard_if_empty(int $entry): void
    {
        global $wpdb;

        $parts = self::parts_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        $left = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$parts} WHERE cleanup_id = %d AND NOT (kind = 'attachment' AND state = 'kept')", $entry));
        if ($left !== null && (int) $left === 0) { // null: it couldn't be counted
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

        $names = array($wpdb->postmeta => 'postmeta', $wpdb->termmeta => 'termmeta', $wpdb->usermeta => 'usermeta', $wpdb->options => 'options', $wpdb->posts => 'excerpt', $wpdb->term_taxonomy => 'description');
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
     * is written to the entry in progress with the value as it was, and its part's ID returned; 0 means that couldn't
     * be done, and the caller must then leave the value alone. A dry run only notes it, when a preview is being made.
     *
     * @param string   $place posts | postmeta | termmeta | usermeta | options | excerpt | description
     * @param int      $row   The row's ID in that table.
     * @param int|null $owner The post, term or user the row belongs to.
     * @param array    $extra Anything more undo should have ("removed": lines taken off an image's details).
     */
    private static function note_change(string $place, int $row, string $key, ?int $owner, string $old, string $new, bool $dry_run, array $extra = array()): int
    {
        $where = $place === 'posts' ? $place : $place . ':' . $key;
        $object = $place === 'posts' ? $row : (int) $owner;

        if ($dry_run) {
            if (is_array(self::$preview)) {
                self::$preview[] = array('place' => $where, 'object' => $object, 'summary' => self::summarise($old, $new));
            }
            return 1;
        }
        if (!self::$entry || $place === '') {
            return 0;
        }

        return self::add_part(self::$entry, 'change', 'done', $object, $where, 0, self::summarise($old, $new), $extra + array(
            'row' => $row,
            'key' => $key,
            'copy' => self::$copy,
            'old' => $old,
            'hash' => md5($new),
        ));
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

    /** Undo one clean-up, once whatever is at work on it has finished (put_back()). @return array{type:string,text:string,done:bool} */
    private static function undo_entry(int $id): array
    {
        if (!self::take_quiet_turn()) {
            return array('type' => 'warning', 'text' => self::turn_text(), 'done' => false);
        }
        try {
            self::forget_file_pass();
            return self::put_back($id);
        } finally {
            self::end_turn();
        }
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
    private static function put_back(int $id): array
    {
        global $wpdb;

        $entry = self::get_entry($id);
        if (!$entry || $entry->state !== 'active') {
            return array('type' => 'warning', 'text' => __('That clean-up can no longer be undone.', 'honeill-media-duplicate-manager'), 'done' => false);
        }
        if ((string) $entry->run !== '' && self::merge_run_busy((string) $entry->run)) {
            return array('type' => 'warning', 'text' => self::turn_text(), 'done' => false);
        }

        $parts = self::get_parts($id);
        if (!$parts && $wpdb->last_error !== '') {
            return array('type' => 'error', 'text' => __('The Clean-up Log couldn\'t be read, so nothing was changed. Try again.', 'honeill-media-duplicate-manager'), 'done' => false);
        }

        $held = array();
        $binned = array();
        $changes = array();
        $images = array();
        foreach ($parts as $part) {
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
                self::read_afresh((int) $part->object_id);
            }

            // Every image a reference would point at again must still be there, or putting references back would break
            // pages: its record, and its file unless that was missing already. The one that was kept may have gone.
            $there = !(int) $part->object_id || get_post_type((int) $part->object_id) === 'attachment';
            if ($there && $part->kind === 'attachment' && $part->state !== 'held') {
                $there = $part->state !== 'deleted' && (!empty(self::part_data($part)['orphan']) || file_exists((string) get_attached_file((int) $part->object_id)));
            }
            if (!$there) {
                $other = self::get_entry((int) (self::held_parts_of((int) $part->object_id)[0]->cleanup_id ?? 0));
                /* translators: %s: the name of an image. */
                $later = $other && (int) $other->id !== $id ? sprintf(__('That clean-up can\'t be undone yet, because a later one (%s) put one of its images in quarantine. Undo that one first. Nothing was changed.', 'honeill-media-duplicate-manager'), (string) $other->label) : '';
                return array('type' => 'error', 'text' => $later ?: __('That clean-up can\'t be undone because one of its images, or its file, has since been deleted for good. Nothing was changed.', 'honeill-media-duplicate-manager'), 'done' => false);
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
        $refused = 0;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tables and columns come from the plugin's own fixed list (table_of_place()); values are prepared.
        foreach (array_reverse($changes) as $part) {
            $data = self::part_data($part);
            $place = (string) strtok((string) $part->place, ':');
            $done = false;

            if ($place === 'alt' || $place === 'fields') {
                $done = self::take_back_details($part, $data);
            } elseif ($place === 'yoast') {
                $before = array_intersect_key((array) ($data['before'] ?? array()), array_flip(array('open_graph_image', 'open_graph_image_id', 'open_graph_image_meta', 'twitter_image', 'twitter_image_id')));
                if ($before) {
                    // While the row holds what the merge wrote (entries from before 1.3.4 don't say what that was).
                    $done = (bool) $wpdb->update($wpdb->prefix . 'yoast_indexable', $before, array('id' => (int) $part->object_id) + array_intersect_key((array) ($data['after'] ?? array()), $before));
                }
            } else {
                $old = isset($data['old']) && is_string($data['old']) ? $data['old'] : null;
                $row = (int) ($data['row'] ?? 0);
                $t = $place === 'posts' ? array($wpdb->posts, 'ID', '', 'post_content', '') : self::table_of_place($place);
                if ($t && $old !== null && $row) {
                    // Not get_var(): it says null for an empty value too, and an empty value may be what undo has to put right.
                    $found = $wpdb->get_row($wpdb->prepare("SELECT {$t[3]} AS row_value FROM {$t[0]} WHERE {$t[1]} = %d", $row));
                    if (!$found && $wpdb->last_error !== '') {
                        $refused++; // couldn't be read, which isn't the same as gone
                        continue;
                    }
                    $now = $found ? (string) $found->row_value : null;
                    if ($now !== null && md5($now) === (string) ($data['hash'] ?? '')) {
                        if (!self::swap_value($t, $row, $now, $old)) {
                            $refused++; // the log may hold the only copy of the old value, so it stays there
                            continue;
                        }
                        if ($place === 'posts') {
                            clean_post_cache($row);
                        } else {
                            self::invalidate_meta_cache($t[0], (int) $part->object_id ?: null, (string) ($data['key'] ?? ''));
                            self::note_elementor_change($t[0], (string) ($data['key'] ?? ''), (int) $part->object_id ?: null);
                        }
                        $done = true;
                    } elseif ($now !== null && !empty($data['removed']) && is_array($data['removed'])) {
                        // An image's details that a later clean-up has changed again: put back just the lines this one took off.
                        $meta = maybe_unserialize($now);
                        if (is_array($meta)) {
                            foreach ((array) ($data['removed']['sizes'] ?? array()) as $size_name => $size) {
                                if (!isset($meta['sizes'][$size_name])) {
                                    $meta['sizes'][$size_name] = $size;
                                }
                            }
                            if (!empty($data['removed']['original']) && empty($meta['original_image'])) {
                                $meta['original_image'] = $data['removed']['original'];
                            }
                            if (!self::swap_value($t, $row, $now, (string) maybe_serialize($meta))) {
                                $refused++;
                                continue;
                            }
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
        foreach (array_unique(array_merge($images, array((int) $entry->keep_id))) as $image) {
            delete_transient('honeill_mdm_usage_' . $image);
            delete_post_meta($image, self::USAGE_META);
        }
        if ($refused > 0) {
            Honeill_MDM_Logger::error('undo_refused', __('The database refused to put some values back as they were. They are still in the Clean-up Log, so the undo can be tried again.', 'honeill-media-duplicate-manager'), array('entry' => $id, 'places' => $refused));
            /* translators: %d: number of places not put back. */
            return array('type' => 'error', 'text' => sprintf(_n('The database refused to put %d place back as it was. Everything else is back. Press Undo again to try it once more.', 'The database refused to put %d places back as they were. Everything else is back. Press Undo again to try them once more.', $refused, 'honeill-media-duplicate-manager'), $refused), 'done' => false);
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
            $text[] = sprintf(_n('%d place has been changed since (by somebody, or by a later clean-up), so it was left as it is.', '%d places have been changed since (by somebody, or by a later clean-up), so they were left as they are.', $edited, 'honeill-media-duplicate-manager'), $edited);
        }
        if (self::kept_image_gone($entry)) {
            $text[] = __('The image that was kept no longer exists.', 'honeill-media-duplicate-manager');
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
     * Undo a clean-up that can't be left as it is (a merge whose kept image has just gone), after any later ones that
     * changed the same places: a value goes back only when nothing has changed it since.
     */
    private static function undo_with_later(int $id): void
    {
        global $wpdb;

        $table = self::parts_table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table, named from the site prefix; values are prepared.
        $later = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT q.cleanup_id FROM {$table} p INNER JOIN {$table} q ON q.kind = 'change' AND q.object_id = p.object_id AND q.place = p.place AND q.state = 'done' AND q.id > p.id AND q.cleanup_id > p.cleanup_id WHERE p.cleanup_id = %d AND p.kind = 'change' AND p.state = 'done' ORDER BY q.cleanup_id DESC", $id));
        foreach ($later as $other) {
            self::undo_with_later((int) $other);
        }
        self::undo_entry($id);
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
