<?php
/**
 * Media fingerprints: what each image in the library is, kept in one table that HONeill Media Duplicate
 * Manager and HONeill Media Duplicate Guard share. Each plugin carries its own copy of this file, the same
 * apart from the class name's prefix (like the shared logger and telemetry files): change it in both
 * together. The contract is the table and what its columns mean, which never changes: a new way of
 * fingerprinting gets a new column. tests/fingerprints-contract.php, the same in both plugins, checks that
 * the same images give the same rows.
 *
 * A row's states: no row, never seen; `stat` '' , not read yet (or read again on request); otherwise
 * `file_size` and `original_size` describe the file as `stat` saw it, `sha256` '' means not hashed yet
 * (only files that share a size can be copies, so most never need it), and `visual_hash` and
 * `visual_skipped` both '' mean no visual fingerprint yet. Rows are a cache: whoever acts on them reads the
 * files again first (Media Duplicate Manager hashes both files just before it removes a copy).
 *
 * @package Honeill_Media_Duplicate_Manager
 */

defined('ABSPATH') || exit;

final class Honeill_MDM_Fingerprints
{
    /** The table's layout. Shared: whichever plugin carries the higher number upgrades the table. Only ever goes up. */
    public const SCHEMA = 1;
    /** Shared by both plugins, so not prefixed: the layout the table has now. */
    public const OPTION = 'honeill_media_fingerprints_db';
    /** The most bits two visual fingerprints may differ by and still be called similar. */
    public const MAX_DISTANCE = 20;
    /** Pixel ceiling for decoding an image in memory (a 50 MP truecolor image needs ~200 MB in GD). */
    private const MAX_PIXELS = 50000000;
    /** Detail score (greyscale entropy x100) below which an image counts as low-detail. */
    private const LOW_DETAIL = 200;
    /** Largest colour signature difference (summed over 15 channels of 0–255) accepted between two low-detail images. */
    private const MAX_COLOUR_DISTANCE = 90;

    /** Worked out on every call, so it follows switch_to_blog() on multisite. */
    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'honeill_media_fingerprints';
    }

    public static function ready(): bool
    {
        return (int) get_option(self::OPTION, 0) >= 1;
    }

    /** Create or upgrade the table when this copy's layout is newer than the table's. @return bool Whether the table is there. */
    public static function install(): bool
    {
        global $wpdb;

        $current = (int) get_option(self::OPTION, 0);
        if ($current >= self::SCHEMA) {
            return true;
        }
        // A database that refused CREATE isn't asked again on every request.
        if (get_transient(self::OPTION . '_failed')) {
            return false;
        }
        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        $shown = $wpdb->hide_errors(); // a refusal goes in the log, not on the page
        dbDelta('CREATE TABLE ' . self::table() . " (
  attachment_id bigint(20) unsigned NOT NULL,
  file_size bigint(20) unsigned NOT NULL DEFAULT 0,
  sha256 char(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  original_size bigint(20) unsigned NOT NULL DEFAULT 0,
  original_sha256 char(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  visual_hash char(16) CHARACTER SET ascii NOT NULL DEFAULT '',
  visual_info varchar(64) CHARACTER SET ascii NOT NULL DEFAULT '',
  visual_skipped varchar(20) CHARACTER SET ascii NOT NULL DEFAULT '',
  stat varchar(40) CHARACTER SET ascii NOT NULL DEFAULT '',
  updated datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  PRIMARY KEY  (attachment_id),
  KEY file_size (file_size),
  KEY original_size (original_size),
  KEY sha256 (sha256),
  KEY original_sha256 (original_sha256)
) " . $wpdb->get_charset_collate() . ';');
        $wpdb->show_errors($shown);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- checking that the table was created.
        if (!$wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(self::table())))) { // not compared: a Windows server answers in lower case
            set_transient(self::OPTION . '_failed', 1, HOUR_IN_SECONDS);
            return false;
        }
        if ((int) get_option(self::OPTION, 0) < self::SCHEMA) {
            update_option(self::OPTION, self::SCHEMA, true);
        }

        return true;
    }

    /**
     * Whether the table has gone although the option says that it is there: a partial restore or a clean-up tool can take
     * the one and leave the other. The option goes too then, so that install() makes the table again.
     */
    public static function lost(): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- whether the table is there now
        if (!self::ready() || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(self::table()))) || $wpdb->last_error !== '') {
            return false;
        }
        delete_option(self::OPTION);

        return true;
    }

    /** Drop the table, when no plugin that uses it is left (the uninstaller decides). */
    public static function uninstall(): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- removing the shared table on uninstall; the name comes from the site prefix.
        $wpdb->query('DROP TABLE IF EXISTS ' . self::table());
        delete_option(self::OPTION);
    }

    public static function row(int $id): ?object
    {
        global $wpdb;

        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared table, named from the site prefix; values are prepared.
        $row = $id > 0 && self::ready() ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE attachment_id = %d", $id)) : null;

        return $row ?: null;
    }

    /**
     * @param int[] $ids
     * @return array<int,object> Rows by attachment ID.
     */
    public static function rows(array $ids): array
    {
        global $wpdb;

        $ids = array_values(array_filter(array_map('absint', $ids)));
        if (!$ids || !self::ready()) {
            return array();
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared table, named from the site prefix; the IDs are integers.
        $rows = (array) $wpdb->get_results("SELECT * FROM {$table} WHERE attachment_id IN (" . implode(',', $ids) . ')');
        $found = array();
        foreach ($rows as $row) {
            $found[(int) $row->attachment_id] = $row;
        }

        return $found;
    }

    /** A file's size and modified time as one value: "0:0" when it can't be read. */
    public static function stat(string $file): string
    {
        if ($file === '' || !is_readable($file)) {
            return '0:0';
        }
        clearstatcache(true, $file);

        return (int) filesize($file) . ':' . (int) filemtime($file);
    }

    /** The full-size original WordPress kept beside a scaled-down image, or '' when there isn't one. */
    public static function original_file(string $file, array $meta): string
    {
        $name = isset($meta['original_image']) ? wp_basename((string) $meta['original_image']) : '';

        return $name !== '' && $file !== '' ? path_join(dirname($file), $name) : '';
    }

    /**
     * Read an image's size, and its original's, unless its row already describes the file as it is now. A
     * file that changed loses its hashes and visual fingerprint; a row read again on request keeps them.
     */
    public static function size(int $id, ?array $meta = null): ?object
    {
        global $wpdb;

        if ($id < 1 || !self::ready()) {
            return null;
        }
        $file = (string) get_attached_file($id);
        $stat = self::stat($file);
        $row = self::row($id);
        if ($row && $row->stat === $stat) {
            return $row;
        }
        $meta = $meta ?? (array) wp_get_attachment_metadata($id);
        $original = self::original_file($file, $meta);
        $data = array(
            'file_size' => $stat === '0:0' ? 0 : (int) filesize($file),
            'original_size' => $original !== '' && is_readable($original) ? (int) filesize($original) : 0,
            'sha256' => '',
            'original_sha256' => '',
            'stat' => $stat,
            'updated' => gmdate('Y-m-d H:i:s'),
        );
        if (!$row) {
            $table = self::table();
            // INSERT IGNORE: another request (the other plugin, a scan) may have written the row since it was read.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared table, named from the site prefix; values are prepared.
            $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$table} (attachment_id, file_size, original_size, stat, updated) VALUES (%d, %d, %d, %s, %s)", $id, $data['file_size'], $data['original_size'], $stat, $data['updated']));
        } else {
            if ($row->stat !== '') {
                // The file changed: what was made from it no longer describes it.
                $data += array('visual_hash' => '', 'visual_info' => '', 'visual_skipped' => '');
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the shared table. Only if no other request changed the row since it was read.
            $wpdb->update(self::table(), $data, array('attachment_id' => $id, 'stat' => $row->stat));
        }

        return self::row($id);
    }

    /** The SHA-256 of an image's file, or of its original: kept once worked out. '' when there is nothing to hash. */
    public static function hash(int $id, bool $original = false, ?array $meta = null): string
    {
        global $wpdb;

        $row = self::size($id);
        if (!$row) {
            return '';
        }
        $column = $original ? 'original_sha256' : 'sha256';
        if ((string) $row->$column !== '') {
            return (string) $row->$column;
        }
        $bytes = (int) ($original ? $row->original_size : $row->file_size);
        $file = (string) get_attached_file($id);
        if ($original) {
            $file = self::original_file($file, $meta ?? (array) wp_get_attachment_metadata($id));
        }
        clearstatcache(true, $file);
        if ($bytes < 1 || $file === '' || !is_readable($file) || (int) filesize($file) !== $bytes) {
            return '';
        }
        $hash = (string) hash_file('sha256', $file);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the shared table. Only if the row still describes the file that was hashed.
        $wpdb->update(self::table(), array($column => $hash, 'updated' => gmdate('Y-m-d H:i:s')), array('attachment_id' => $id, 'stat' => $row->stat));

        return $hash;
    }

    /** A file just hashed: if the row still describes it but holds another hash, the row was wrong. */
    public static function confirm_hash(int $id, string $hash): void
    {
        global $wpdb;

        $row = self::size($id);
        if ($row && $hash !== '' && (string) $row->sha256 !== '' && (string) $row->sha256 !== $hash) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the shared table. Only if the row still describes the file that was hashed.
            $wpdb->update(self::table(), array('sha256' => $hash, 'updated' => gmdate('Y-m-d H:i:s')), array('attachment_id' => $id, 'stat' => $row->stat));
        }
    }

    /**
     * Make an image's visual fingerprint, from its smallest generated size with the same shape (never a
     * cropped one). $meta can be passed in while WordPress is still making the sizes.
     *
     * @return string '' when made, otherwise why not (kept, so it isn't tried again until asked).
     */
    public static function visual(int $id, ?array $meta = null): string
    {
        global $wpdb;

        $row = self::size($id, $meta);
        if (!$row) {
            return 'missing';
        }
        // Noted before decoding: if an oversized or corrupt image ends the request, the next pass moves on.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the shared table.
        $wpdb->update(self::table(), array('visual_skipped' => 'memory'), array('attachment_id' => $id, 'stat' => $row->stat));

        $reason = '';
        $file = self::source_file($id, $reason, $meta);
        $fingerprint = $file !== '' ? self::fingerprint_file($file, $reason) : null;
        if ($fingerprint) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the shared table.
            $wpdb->update(self::table(), array('visual_hash' => $fingerprint['hash'], 'visual_info' => $fingerprint['info'], 'visual_skipped' => '', 'updated' => gmdate('Y-m-d H:i:s')), array('attachment_id' => $id, 'stat' => $row->stat));
            return '';
        }

        $reason = $reason !== '' ? $reason : 'corrupt';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the shared table.
        $wpdb->update(self::table(), array('visual_skipped' => $reason, 'updated' => gmdate('Y-m-d H:i:s')), array('attachment_id' => $id, 'stat' => $row->stat));

        return $reason;
    }

    /**
     * Everything about a new or regenerated image: size, hash, the original's, the visual fingerprint. An
     * image the other plugin has already fingerprinted as it is now costs one read. An image the same size
     * that was never hashed is hashed now, so the pair can be found as copies.
     */
    public static function record(int $id, ?array $meta = null): void
    {
        $before = self::row($id);
        $row = self::size($id, $meta);
        if (!$row) {
            return;
        }
        $visual_done = $row->visual_hash !== '' || $row->visual_skipped !== '';
        if ($before && $before->stat === $row->stat && $row->sha256 !== '' && $visual_done) {
            return;
        }
        self::hash($id);
        if ((int) $row->original_size > 0) {
            self::hash($id, true, $meta);
        }
        if (!$visual_done) {
            self::visual($id, $meta);
        }
        if ((int) $row->file_size > 0) {
            foreach (self::size_matches((int) $row->file_size, $id) as $match) {
                if (!$match->original && $match->sha256 === '') {
                    self::hash($match->id);
                }
            }
        }
    }

    /**
     * wp_generate_attachment_metadata: fingerprint a new or regenerated image.
     *
     * @param mixed $metadata
     * @param mixed $id
     * @return mixed The metadata, unchanged.
     */
    public static function on_upload($metadata, $id)
    {
        $id = (int) $id;
        if ($id > 0 && wp_attachment_is_image($id) && self::install()) {
            self::record($id, is_array($metadata) ? $metadata : array());
        }

        return $metadata;
    }

    /** delete_attachment: an image deleted for good has nothing left to describe. */
    public static function forget(int $id): void
    {
        global $wpdb;

        if (self::ready()) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the shared table.
            $wpdb->delete(self::table(), array('attachment_id' => (int) $id));
        }
    }

    /**
     * Images in the library (not in the bin or quarantine) whose file or original is this size.
     *
     * @return object[] Each with id, original (bool) and the matching hash ('' if not worked out yet).
     */
    private static function size_matches(int $bytes, int $not_id = 0): array
    {
        global $wpdb;

        $table = self::table();
        $found = array();
        foreach (array('file_size' => 'sha256', 'original_size' => 'original_sha256') as $size => $hash) {
            // No ORDER BY: on post meta, sorting made MySQL walk a whole index; here it would only cost a sort.
            // ponytail: at most 200 images of one size; a size shared by more than that is almost never a photo.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared table, named from the site prefix; values are prepared.
            $rows = (array) $wpdb->get_results($wpdb->prepare("SELECT f.attachment_id AS id, f.{$hash} AS sha256 FROM {$table} f INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' AND p.post_status = 'inherit' WHERE f.{$size} = %d AND f.attachment_id <> %d LIMIT 200", $bytes, $not_id));
            foreach ($rows as $row) {
                $found[] = (object) array('id' => (int) $row->id, 'original' => $size === 'original_size', 'sha256' => (string) $row->sha256);
            }
        }

        return $found;
    }

    /**
     * Images in the library whose file, or whose original, is exactly the file described.
     *
     * @return int[] Attachment IDs, lowest first.
     */
    public static function find_exact(int $bytes, string $sha256): array
    {
        $sha256 = strtolower($sha256);
        if ($bytes < 1 || !preg_match('/^[a-f0-9]{64}$/', $sha256) || !self::ready()) {
            return array();
        }
        $found = array();
        foreach (self::size_matches($bytes) as $match) {
            // Through hash(), which reads the file's size and time first: a file changed since its row was made
            // is read again, never taken for what it was.
            $hash = self::hash($match->id, $match->original);
            if ($hash !== '' && hash_equals($hash, $sha256)) {
                $found[$match->id] = $match->id;
            }
        }
        ksort($found);

        return array_values($found);
    }

    /**
     * The language of an image's record, on a site that has its media in several (Polylang asked through its functions,
     * WPML through its filter), and '' everywhere else. On such a site a gallery can show only the images in its page's
     * language, so one image can't stand in for its twin in another. For the page itself, $type is its post type.
     */
    public static function language(int $id, string $type = 'attachment'): string
    {
        if (function_exists('pll_get_post_language') && function_exists('pll_is_translated_post_type')) {
            return pll_is_translated_post_type('attachment') ? (string) pll_get_post_language($id) : '';
        }

        return (string) apply_filters('wpml_element_language_code', '', array('element_id' => $id, 'element_type' => $type)); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter, the way to ask it.
    }

    /**
     * Images in the library that look like the picture in $file: the same picture resized, re-saved or
     * converted. $file can be a small copy (a few hundred pixels wide): stored fingerprints come from small
     * copies too.
     *
     * @return array<int,int> Attachment ID => how many of 64 bits differ, closest first, at most 10.
     */
    public static function find_similar(string $file, int $max_distance): array
    {
        global $wpdb;

        $max_distance = max(1, min(self::MAX_DISTANCE, $max_distance));
        $reason = '';
        $fingerprint = $file !== '' && is_readable($file) && self::ready() ? self::fingerprint_file($file, $reason) : null;
        if (!$fingerprint) {
            return array();
        }

        $table = self::table();
        // ponytail: every fingerprint compared in PHP, a few hundredths of a second for 25,000; BIT_COUNT over two INT columns in SQL if libraries grow past ~100,000.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the shared table, named from the site prefix; no input.
        $rows = (array) $wpdb->get_results("SELECT f.attachment_id AS id, f.visual_hash AS hash, f.visual_info AS info FROM {$table} f INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' AND p.post_status = 'inherit' WHERE f.visual_hash <> ''");

        $found = array();
        foreach ($rows as $row) {
            $distance = self::distance($fingerprint['hash'], (string) $row->hash);
            if ($distance <= $max_distance && self::compatible($fingerprint['info'], (string) $row->info, $distance, $max_distance)) {
                $found[(int) $row->id] = $distance;
            }
        }
        asort($found);

        return array_slice($found, 0, 10, true);
    }

    /**
     * Catch up with images already in the library: sizes first, then visual fingerprints. Hashes are worked
     * out when something needs them.
     *
     * @return array{done:int,left:int} Images worked on in this step, and images still to do.
     */
    public static function catch_up(float $seconds = 5.0): array
    {
        $deadline = microtime(true) + max(0.5, $seconds);
        $done = 0;
        foreach (array('size', 'visual') as $what) {
            while (microtime(true) < $deadline) {
                $ids = self::waiting($what, 100);
                if (!$ids) {
                    break;
                }
                foreach ($ids as $id) {
                    if ($what === 'size') {
                        self::size($id);
                    } else {
                        self::visual($id);
                    }
                    $done++;
                    if (microtime(true) >= $deadline) {
                        break 3;
                    }
                }
            }
        }

        return array('done' => $done, 'left' => self::count_waiting('size') + self::count_waiting('visual'));
    }

    /** @return int[] Images in the library still to be sized ('size') or visually fingerprinted ('visual'). */
    private static function waiting(string $what, int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- live state; the SQL is built from fixed fragments and prepared.
        return array_map('absint', (array) $wpdb->get_col($wpdb->prepare(self::waiting_sql($what, 'p.ID') . ' ORDER BY p.ID ASC LIMIT %d', $limit)));
    }

    private static function count_waiting(string $what): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- live state; the SQL is built from fixed fragments only.
        return (int) $wpdb->get_var(self::waiting_sql($what, 'COUNT(*)'));
    }

    private static function waiting_sql(string $what, string $select): string
    {
        global $wpdb;

        $table = self::table();
        $missing = $what === 'size' ? "(f.attachment_id IS NULL OR f.stat = '')" : "(f.attachment_id IS NULL OR (f.visual_hash = '' AND f.visual_skipped = ''))";

        return "SELECT {$select} FROM {$wpdb->posts} p LEFT JOIN {$table} f ON f.attachment_id = p.ID WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type LIKE 'image/%%' AND {$missing}";
    }

    // --- Visual fingerprints: a difference hash plus how much detail and what colours, so flat logos and icons that hash alike can be told apart. Never change what these make: a new method gets a new column.

    /** The file to fingerprint: the smallest generated size with the original's shape, else the file itself. */
    public static function source_file(int $id, string &$reason = '', ?array $meta = null): string
    {
        $file = (string) get_attached_file($id);
        if ($file === '' || !is_readable($file)) {
            $reason = 'missing';
            return '';
        }

        $meta = $meta ?? wp_get_attachment_metadata($id);
        if (!empty($meta['width']) && !empty($meta['height']) && !empty($meta['sizes']) && is_array($meta['sizes'])) {
            $ratio = $meta['width'] / $meta['height'];
            $best = null;
            foreach ($meta['sizes'] as $size) {
                if (empty($size['file']) || empty($size['width']) || empty($size['height']) || $size['width'] < 64) {
                    continue;
                }
                if (abs(($size['width'] / $size['height']) - $ratio) > $ratio * 0.02) {
                    continue;
                }
                if ($best === null || $size['width'] < $best['width']) {
                    $best = $size;
                }
            }
            if ($best !== null) {
                $candidate = path_join(dirname($file), wp_basename($best['file']));
                if (is_readable($candidate)) {
                    return $candidate;
                }
            }
        }

        // No usable generated size: the file itself. Imagick can shrink very large images while decoding,
        // so only GD-only servers have to skip them.
        $dims = @getimagesize($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable/unsupported files simply aren't fingerprinted
        if (is_array($dims) && ((int) $dims[0] * (int) $dims[1]) > self::MAX_PIXELS && !class_exists('Imagick')) {
            $reason = 'toolarge';
            return '';
        }

        return $file;
    }

    /** @return array{hash:string,info:string}|null The dHash (64 bits as hex) and "detail|colour|ratio". */
    public static function fingerprint_file(string $file, string &$reason = ''): ?array
    {
        try {
            $grids = self::read_pixel_grids($file, $reason);
            if ($grids === null) {
                return null;
            }

            return array(
                'hash' => self::dhash_from_grid($grids['dhash']),
                'info' => self::detail_score($grids['stats']) . '|' . self::colour_signature($grids['stats']) . '|' . $grids['ratio'],
            );
        } catch (Throwable $e) {
            $reason = 'corrupt'; // skipped, like any image that can't be read: it must never stop the upload it came with
            return null;
        }
    }

    /**
     * Decode the image once, with GD where it can, otherwise Imagick: a 9x8 RGB grid for the dHash and a
     * 16x16 one for the detail and colour measures.
     *
     * @return array{dhash:array<int,array<int,int[]>>,stats:array<int,array<int,int[]>>,ratio:int}|null
     */
    private static function read_pixel_grids(string $file, string &$reason = ''): ?array
    {
        $type = wp_check_filetype($file);
        $mime = isset($type['type']) ? (string) $type['type'] : '';
        if ($mime === '' || strpos($mime, 'image/') !== 0 || $mime === 'image/svg+xml') {
            $reason = 'unsupported';
            return null;
        }

        $dims = @getimagesize($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable/unsupported files simply aren't fingerprinted
        $pixels = is_array($dims) ? (int) $dims[0] * (int) $dims[1] : 0;

        if ($pixels <= self::MAX_PIXELS) {
            $source = self::create_image_resource($file, $mime);
            if ($source) {
                return array('dhash' => self::gd_grid($source, 9, 8), 'stats' => self::gd_grid($source, 16, 16), 'ratio' => self::ratio(imagesx($source), imagesy($source)));
            }
        }

        if (class_exists('Imagick')) {
            try {
                $image = new Imagick();
                $image->setOption('jpeg:size', '256x256'); // let libjpeg decode at a fraction of the size
                $image->readImage($file . '[0]');
                $image->setImageColorspace(Imagick::COLORSPACE_SRGB);
                $grids = array('dhash' => self::imagick_grid($image, 9, 8), 'stats' => self::imagick_grid($image, 16, 16), 'ratio' => self::ratio($image->getImageWidth(), $image->getImageHeight()));
                $image->clear();
                return $grids;
            } catch (Exception $e) {
                $reason = $pixels > self::MAX_PIXELS ? 'toolarge' : 'corrupt';
                return null;
            }
        }

        if ($pixels > self::MAX_PIXELS) {
            $reason = 'toolarge';
        } elseif (!function_exists('imagecreatetruecolor') || !self::gd_supports($mime)) {
            $reason = 'unsupported';
        } else {
            $reason = 'corrupt';
        }
        return null;
    }

    /** Width / height x1000. */
    private static function ratio(int $width, int $height): int
    {
        return $height > 0 ? (int) round($width / $height * 1000) : 0;
    }

    private static function gd_supports(string $mime): bool
    {
        $readers = array(
            'image/jpeg' => 'imagecreatefromjpeg',
            'image/png' => 'imagecreatefrompng',
            'image/gif' => 'imagecreatefromgif',
            'image/webp' => 'imagecreatefromwebp',
            'image/avif' => 'imagecreatefromavif',
            'image/bmp' => 'imagecreatefrombmp',
        );
        return isset($readers[$mime]) && function_exists($readers[$mime]);
    }

    private static function create_image_resource(string $file, string $mime)
    {
        if (!function_exists('imagecreatetruecolor') || !self::gd_supports($mime)) {
            return null;
        }

        // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- corrupt/unsupported files return false; GD's warning adds nothing.
        switch ($mime) {
            case 'image/jpeg':
                return @imagecreatefromjpeg($file);
            case 'image/png':
                return @imagecreatefrompng($file);
            case 'image/gif':
                return @imagecreatefromgif($file);
            case 'image/webp':
                return @imagecreatefromwebp($file);
            case 'image/avif':
                return @imagecreatefromavif($file);
            case 'image/bmp':
                return @imagecreatefrombmp($file);
        }
        // phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged

        return null;
    }

    /** @return array<int,array<int,int[]>> rows of [r, g, b] */
    private static function gd_grid($source, int $width, int $height): array
    {
        $small = imagecreatetruecolor($width, $height);
        // Transparent areas count as white, the way most images with transparency are shown.
        imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

        $grid = array();
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $grid[$y][$x] = array(($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF);
            }
        }

        return $grid;
    }

    /** @return array<int,array<int,int[]>> rows of [r, g, b] */
    private static function imagick_grid(Imagick $image, int $width, int $height): array
    {
        $copy = clone $image;
        $copy->setImageBackgroundColor('white');
        $copy = $copy->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
        $copy->resizeImage($width, $height, Imagick::FILTER_BOX, 1, false); // box averaging, like GD's resample
        $flat = $copy->exportImagePixels(0, 0, $width, $height, 'RGB', Imagick::PIXEL_CHAR);
        $copy->clear();

        $grid = array();
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $i = ($y * $width + $x) * 3;
                $grid[$y][$x] = array((int) $flat[$i], (int) $flat[$i + 1], (int) $flat[$i + 2]);
            }
        }

        return $grid;
    }

    /** @param array<int,array<int,int[]>> $grid 9x8 */
    private static function dhash_from_grid(array $grid): string
    {
        $bits = '';
        foreach ($grid as $row) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= self::brightness($row[$x]) > self::brightness($row[$x + 1]) ? '1' : '0';
            }
        }
        $hex = '';
        foreach (str_split($bits, 4) as $chunk) {
            $hex .= dechex(bindec(str_pad($chunk, 4, '0')));
        }
        return $hex;
    }

    /** @param int[] $rgb */
    private static function brightness(array $rgb): int
    {
        return (int) round(($rgb[0] * 0.299) + ($rgb[1] * 0.587) + ($rgb[2] * 0.114));
    }

    /**
     * Shannon entropy of the greyscale histogram (16 bins), x100. Photos score around 300–400; a logo on a
     * plain background, an icon or a flat illustration scores well under 200.
     *
     * @param array<int,array<int,int[]>> $grid
     */
    private static function detail_score(array $grid): int
    {
        $bins = array_fill(0, 16, 0);
        $total = 0;
        foreach ($grid as $row) {
            foreach ($row as $rgb) {
                $bins[min(15, intdiv(self::brightness($rgb), 16))]++;
                $total++;
            }
        }

        $entropy = 0.0;
        foreach ($bins as $count) {
            if ($count > 0) {
                $p = $count / $total;
                $entropy -= $p * log($p, 2);
            }
        }

        return (int) round($entropy * 100);
    }

    /**
     * Rough colours: the average colour of each quarter, plus the average colour of the foreground (pixels
     * that stand out from the background, judged by the corners), which matters for logos and icons. 15
     * colour channels, 2 hex digits each.
     *
     * @param array<int,array<int,int[]>> $grid
     */
    private static function colour_signature(array $grid): string
    {
        $height = count($grid);
        $width = count($grid[0]);
        $channels = array();

        foreach (array(array(0, 0), array(1, 0), array(0, 1), array(1, 1)) as $quarter) {
            $pixels = array();
            for ($y = $quarter[1] * intdiv($height, 2), $ye = $y + intdiv($height, 2); $y < $ye; $y++) {
                for ($x = $quarter[0] * intdiv($width, 2), $xe = $x + intdiv($width, 2); $x < $xe; $x++) {
                    $pixels[] = $grid[$y][$x];
                }
            }
            $channels = array_merge($channels, self::average_colour($pixels));
        }

        $corners = array($grid[0][0], $grid[0][$width - 1], $grid[$height - 1][0], $grid[$height - 1][$width - 1]);
        $background = self::brightness(self::average_colour($corners));
        $foreground = array();
        foreach ($grid as $row) {
            foreach ($row as $rgb) {
                if (abs(self::brightness($rgb) - $background) > 32) {
                    $foreground[] = $rgb;
                }
            }
        }
        $channels = array_merge($channels, $foreground ? self::average_colour($foreground) : self::average_colour($corners));

        $signature = '';
        foreach ($channels as $channel) {
            $signature .= sprintf('%02x', $channel);
        }
        return $signature;
    }

    /**
     * @param int[][] $pixels
     * @return int[]
     */
    private static function average_colour(array $pixels): array
    {
        $sum = array(0, 0, 0);
        foreach ($pixels as $rgb) {
            $sum[0] += $rgb[0];
            $sum[1] += $rgb[1];
            $sum[2] += $rgb[2];
        }
        $n = max(1, count($pixels));
        return array((int) round($sum[0] / $n), (int) round($sum[1] / $n), (int) round($sum[2] / $n));
    }

    /** Sum of per-channel differences between two colour signatures (0 = same colours). */
    public static function colour_distance(string $a, string $b): int
    {
        if (strlen($a) !== 30 || strlen($b) !== 30) {
            return 0;
        }
        $distance = 0;
        for ($i = 0; $i < 30; $i += 2) {
            $distance += abs(hexdec(substr($a, $i, 2)) - hexdec(substr($b, $i, 2)));
        }
        return $distance;
    }

    /** How many of the bits of two visual hashes differ (64 when either isn't a hash). */
    public static function distance(string $a, string $b): int
    {
        if (strlen($a) !== 16 || strlen($b) !== 16) {
            return 64;
        }

        return self::bit_count((int) hexdec(substr($a, 0, 8)) ^ (int) hexdec(substr($b, 0, 8))) + self::bit_count((int) hexdec(substr($a, 8, 8)) ^ (int) hexdec(substr($b, 8, 8)));
    }

    /** How many bits are set in a 32-bit number. */
    private static function bit_count(int $bits): int
    {
        $bits -= ($bits >> 1) & 0x55555555;
        $bits = ($bits & 0x33333333) + (($bits >> 2) & 0x33333333);
        $bits = ($bits + ($bits >> 4)) & 0x0f0f0f0f;

        return (($bits * 0x01010101) & 0xffffffff) >> 24;
    }

    /** @return array{detail:int,colour:string,ratio:int}|null */
    public static function parse_info(string $info): ?array
    {
        $parts = explode('|', $info);
        if (count($parts) !== 3) {
            return null;
        }
        return array('detail' => (int) $parts[0], 'colour' => $parts[1], 'ratio' => (int) $parts[2]);
    }

    /**
     * Whether two images within $distance bits are really alike: low-detail images (logos, icons) must be
     * closer and the same colours, and images of different shapes must be closer.
     */
    public static function compatible(string $info_a, string $info_b, int $distance, int $max_distance): bool
    {
        $a = self::parse_info($info_a);
        $b = self::parse_info($info_b);
        if ($a === null || $b === null) {
            return true; // fingerprinted by an older version: hash distance only
        }

        $strict = max(1, intdiv($max_distance, 2));

        if ($a['detail'] < self::LOW_DETAIL || $b['detail'] < self::LOW_DETAIL) {
            if ($distance > $strict || self::colour_distance($a['colour'], $b['colour']) > self::MAX_COLOUR_DISTANCE) {
                return false;
            }
        }

        if ($a['ratio'] > 0 && $b['ratio'] > 0 && abs($a['ratio'] - $b['ratio']) > max($a['ratio'], $b['ratio']) * 0.05) {
            return $distance <= $strict;
        }

        return true;
    }
}
