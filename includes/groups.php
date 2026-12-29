<?php
/**
 * Finding the groups: exact duplicates by file hash, similar images by visual fingerprint, the order
 * copies are offered in, and how many places use each one.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Groups
{
    private static function build_group_items(array $ids): array
    {
        $items = array();
        $fingerprints = Honeill_MDM_Fingerprints::rows(array_map('intval', $ids));

        foreach ($ids as $id) {
            $id = (int) $id;
            $file = get_attached_file($id);
            $post = get_post($id);

            if (!$file || !$post) {
                continue;
            }

            $details = self::image_details($id);
            $items[] = array(
                'id' => $id,
                'filename' => wp_basename($file),
                'folder' => trim((string) dirname((string) get_post_meta($id, '_wp_attached_file', true)), './'),
                'missing' => !file_exists($file),
                'shared' => self::shares_file($id),
                'size' => is_readable($file) ? size_format((int) filesize($file)) : '—',
                'date' => get_the_date('', $id) ?: '',
                'timestamp' => (int) strtotime((string) $post->post_date_gmt),
                'usage' => self::count_attachment_usage($id),
                'width' => $details['width'],
                'height' => $details['height'],
                'dimensions' => $details['dimensions'],
                'type' => $details['type'],
                'hash' => (string) ($fingerprints[$id]->visual_hash ?? ''),
                'large' => (string) wp_get_attachment_image_url($id, 'large'),
            );
        }

        return $items;
    }

    public static function sort_items_by_keep_priority(array $a, array $b): int
    {
        // A record whose file is missing can never be the right copy to keep.
        if (!empty($a['missing']) !== !empty($b['missing'])) {
            return empty($a['missing']) ? -1 : 1;
        }
        // One that shares its file with another record can only be kept (without_twins()).
        if (!empty($a['shared']) !== !empty($b['shared'])) {
            return empty($a['shared']) ? 1 : -1;
        }
        // Then: the copy that's used on the site, the highest resolution, the oldest upload.
        if (($a['usage'] > 0) !== ($b['usage'] > 0)) {
            return $a['usage'] > 0 ? -1 : 1;
        }
        $pixels_a = ($a['width'] ?? 0) * ($a['height'] ?? 0);
        $pixels_b = ($b['width'] ?? 0) * ($b['height'] ?? 0);
        if ($pixels_a !== $pixels_b) {
            return $pixels_b <=> $pixels_a;
        }
        if ($a['timestamp'] !== $b['timestamp']) {
            return $a['timestamp'] <=> $b['timestamp'];
        }
        return $a['id'] <=> $b['id'];
    }

    /**
     * Work out the "Used in" figures for many attachments with one usage pass, so a page of groups doesn't
     * search the whole site once per image.
     *
     * @param int[] $ids
     */
    private static function prime_usage_counts(array $ids): void
    {
        $todo = array();
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if (isset(self::$usage_memo[$id])) {
                continue;
            }
            $cached = get_transient('honeill_mdm_usage_' . $id);
            if ($cached !== false) {
                self::$usage_memo[$id] = (int) $cached;
            } else {
                $todo[] = $id;
            }
        }
        if (count($todo) < 2) {
            return;
        }
        foreach (self::count_usage_batch($todo, self::is_deep_usage()) as $id => $usage) {
            self::$usage_memo[$id] = $usage;
            set_transient('honeill_mdm_usage_' . $id, $usage, HOUR_IN_SECONDS);
        }
    }

    private static function count_attachment_usage(int $attachment_id): int
    {
        if (isset(self::$usage_memo[$attachment_id])) {
            return self::$usage_memo[$attachment_id];
        }

        $cached = get_transient('honeill_mdm_usage_' . $attachment_id);
        if ($cached !== false) {
            self::$usage_memo[$attachment_id] = (int) $cached;
            return (int) $cached;
        }

        // Count exactly what a merge would repoint (a dry run of the same logic), so the
        // "Used in" figure and the recommended master never disagree with what gets rewritten.
        // Post content, post meta (featured images, ACF fields at any depth) and options (ACF
        // options pages, site logo) are always counted; term and user meta only with the deep scan.
        $usage = self::replace_attachment_references($attachment_id, 0, true, !self::is_deep_usage());

        set_transient('honeill_mdm_usage_' . $attachment_id, $usage, HOUR_IN_SECONDS);
        self::$usage_memo[$attachment_id] = $usage;

        return $usage;
    }

    /**
     * Attachments that share their file with another one, as WPML and Polylang make one for each language and some
     * imports make by mistake: each one's ID => the lowest ID on that file. Read once, and again when $fresh. Null when
     * the database couldn't be asked.
     *
     * @return array<int,int>|null
     */
    private static function file_twins(bool $fresh = false): ?array
    {
        global $wpdb;

        if (self::$twins === null || $fresh) {
            $wpdb->query('SET SESSION group_concat_max_len = 1000000'); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- as for the groups.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one read of the attachments' rows, kept for the request.
            $files = $wpdb->get_col("SELECT GROUP_CONCAT(post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value <> '' GROUP BY CAST(meta_value AS BINARY) HAVING COUNT(DISTINCT post_id) > 1");
            if ($wpdb->last_error !== '') {
                return self::$twins = null;
            }
            self::$twins = array();
            foreach ($files as $ids) {
                $ids = array_map('intval', explode(',', (string) $ids));
                self::$twins += array_fill_keys($ids, min($ids));
            }
        }

        return self::$twins;
    }

    /** Whether an attachment shares its file with another one. When the database can't say, it may. */
    private static function shares_file(int $id): bool
    {
        $twins = self::file_twins();

        return $twins === null || isset($twins[$id]);
    }

    /**
     * A group without the records that share their file with another one, but for the first of them: they aren't
     * duplicates of each other, so none is merged away, and one is enough to merge the others into.
     *
     * @param int[] $ids
     * @return int[]
     */
    private static function without_twins(array $ids): array
    {
        $twins = self::file_twins() ?? array();
        $found = false;

        return array_values(array_filter($ids, static function (int $id) use ($twins, &$found): bool {
            $extra = $found && isset($twins[$id]);
            $found = $found || isset($twins[$id]);

            return !$extra;
        }));
    }

    /**
     * A group as one for each language. On such a site a gallery can show only the images in its page's language, so a
     * copy that is merged into a record in another one goes missing there.
     *
     * @param int[] $ids
     * @return array<string,int[]>
     */
    private static function by_language(array $ids): array
    {
        // Most groups on such a site are one file with a record in each language: there is nothing to merge in those, and
        // asking for the language of every image in the library takes minutes on a big one.
        if (count(self::without_twins($ids)) < 2) {
            return array();
        }
        if (function_exists('pll_get_post_language')) {
            update_object_term_cache($ids, 'attachment'); // one query for the group, not one for each image
        }
        $groups = array();
        foreach ($ids as $id) {
            $groups[Honeill_MDM_Fingerprints::language($id)][] = $id;
        }

        return $groups;
    }

    private static function get_exact_duplicate_groups(): array
    {
        global $wpdb;

        if (!Honeill_MDM_Fingerprints::ready()) {
            return array();
        }
        $table = Honeill_MDM_Fingerprints::table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- aggregation for duplicate detection; the shared table is named from the site prefix and the exclusions are escaped in exclusion_sql().
        // Avoid GROUP_CONCAT truncation when an image has very many copies.
        $wpdb->query('SET SESSION group_concat_max_len = 1000000');

        // Rows are a cache shared with HONeill Media Duplicate Guard: only images in the library (not in the
        // bin or quarantine) and not excluded here can be in a group.
        $rows = $wpdb->get_results(
            "SELECT f.sha256 AS hash, GROUP_CONCAT(f.attachment_id ORDER BY f.attachment_id) AS ids, COUNT(*) AS total
            FROM {$table} f
            INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' AND p.post_status = 'inherit'
            WHERE f.sha256 <> '' AND f.stat <> ''" . self::exclusion_sql() . '
            GROUP BY f.sha256
            HAVING total > 1
            ORDER BY total DESC, MIN(f.attachment_id) ASC'
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $ignored = self::get_ignored_signatures();
        $dismissed = self::get_dismissed_sets();
        $groups = array();
        self::file_twins(true);

        foreach ($rows as $row) {
            foreach (self::by_language(array_map('absint', explode(',', $row->ids))) as $language => $ids) {
                $signature = 'sha:' . $row->hash;
                $ids = self::without_twins($ids);
                if (count($ids) < 2 || isset($ignored[$signature]) || self::is_dismissed($ids, $dismissed)) {
                    continue;
                }
                $signature .= $language === '' ? '' : ':' . $language;
                if (!isset($ignored[$signature])) {
                    $groups[$signature] = $ids;
                }
            }
        }

        return $groups;
    }

    private static function get_similar_groups(int $max_distance, bool &$capped = false): array
    {
        global $wpdb;

        if (!Honeill_MDM_Fingerprints::ready()) {
            return array();
        }
        $table = Honeill_MDM_Fingerprints::table();
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- aggregation for duplicate detection; the shared table is named from the site prefix, the exclusions are escaped in exclusion_sql() and the values are prepared.
        $wpdb->query('SET SESSION group_concat_max_len = 1000000');

        // Collapse identical visual hashes first — cheap, and handles exact-visual dupes.
        // Images made by WordPress's crop tool (site icon, custom header, cropped-*) are versions
        // of an original by design, so they are left out. Only images in the library (not in the bin or
        // quarantine) and not excluded here can be in a group.
        $sql = "SELECT f.visual_hash AS hash, GROUP_CONCAT(f.attachment_id ORDER BY f.attachment_id) AS ids, MIN(f.visual_info) AS info
                FROM {$table} f
                INNER JOIN {$wpdb->posts} p ON p.ID = f.attachment_id AND p.post_type = 'attachment' AND p.post_status = 'inherit'
                WHERE f.visual_hash <> ''
                    AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->postmeta} c WHERE c.post_id = f.attachment_id AND c.meta_key = '_wp_attachment_context'
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->postmeta} t WHERE t.post_id = f.attachment_id AND t.meta_key = %s AND t.meta_value <> 'none'
                    )" . str_replace('%', '%%', self::exclusion_sql()) . '
                GROUP BY f.visual_hash
                ORDER BY MIN(f.attachment_id) ASC
                LIMIT %d';
        $rows = $wpdb->get_results($wpdb->prepare($sql, self::VARIANT_META, self::MAX_DISTINCT_HASHES + 1));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $capped = count($rows) > self::MAX_DISTINCT_HASHES;
        if ($capped) {
            $rows = array_slice($rows, 0, self::MAX_DISTINCT_HASHES);
        }

        $hashes = array();
        $members = array();
        $infos = array();
        foreach ($rows as $i => $row) {
            $hashes[$i] = (string) $row->hash;
            $members[$i] = array_map('absint', explode(',', $row->ids));
            $infos[$i] = (string) $row->info;
        }

        $clusters = self::cluster_by_anchor($hashes, $members, $max_distance, self::MAX_GROUP_SIZE, $infos);

        $ignored = self::get_ignored_signatures();
        $dismissed = self::get_dismissed_sets();
        $groups = array();
        self::file_twins(true);

        foreach ($clusters as $cluster) {
            foreach (self::by_language(self::drop_cropped_files($cluster)) as $ids) {
                $ids = self::without_twins($ids);
                if (count($ids) < 2) {
                    continue;
                }
                $signature = self::similar_signature($ids);
                if (isset($ignored[$signature]) || self::is_dismissed($ids, $dismissed)) {
                    continue;
                }
                $groups[$signature] = $ids;
            }
        }

        return $groups;
    }

    /**
     * Group hashes around an anchor: each hash joins a group only if it is within $max_distance of
     * that group's first (anchor) hash, never by chaining through other members (A~B and B~C does
     * not put A and C together). Groups stop growing at $max_size images.
     *
     * @param array<int,string> $hashes  distinct hashes, in priority order
     * @param array<int,int[]>  $members attachment IDs sharing each hash
     * @param array<int,string> $infos   VISUAL_INFO_META per hash ('' when scanned by an older version)
     * @return int[][]
     */
    private static function cluster_by_anchor(array $hashes, array $members, int $max_distance, int $max_size, array $infos = array()): array
    {
        $nibbles = array();
        foreach ($hashes as $i => $hash) {
            $nibbles[$i] = self::hash_nibbles($hash);
        }

        $keys = array_keys($hashes);
        $position = array_flip($keys);
        $buckets = self::hash_buckets($hashes, $max_distance);

        $assigned = array();
        $clusters = array();

        foreach ($keys as $i) {
            if (isset($assigned[$i])) {
                continue;
            }
            $assigned[$i] = true;
            $ids = array_slice($members[$i], 0, $max_size);

            // Only hashes sharing at least one bucket with the anchor can be within $max_distance
            // of it, so those are the only ones compared. They're checked in their original order,
            // which keeps the result identical to comparing against every hash.
            $candidates = array();
            foreach (self::bucket_keys($hashes[$i], $max_distance) as $bucket) {
                foreach ($buckets[$bucket] ?? array() as $j) {
                    if (!isset($assigned[$j]) && $position[$j] > $position[$i]) {
                        $candidates[$position[$j]] = $j;
                    }
                }
            }
            ksort($candidates);

            foreach ($candidates as $j) {
                if (count($ids) >= $max_size) {
                    break;
                }
                $distance = self::nibble_distance($nibbles[$i], $nibbles[$j], $max_distance);
                if ($distance > $max_distance || !self::visually_compatible($infos[$i] ?? '', $infos[$j] ?? '', $distance, $max_distance)) {
                    continue;
                }
                $assigned[$j] = true;
                foreach ($members[$j] as $id) {
                    if (count($ids) >= $max_size) {
                        break;
                    }
                    $ids[] = $id;
                }
            }

            if (count($ids) > 1) {
                $clusters[] = array_values(array_unique($ids));
            }
        }

        return $clusters;
    }

    /**
     * Pigeonhole buckets for near-duplicate search. Split the 64-bit hash into $max_distance + 1
     * chunks: two hashes that differ in at most $max_distance bits can't differ in every chunk, so
     * they always share at least one chunk exactly. Each hash is filed under each of its chunks.
     *
     * @param array<int,string> $hashes
     * @return array<string,int[]> bucket key => hash indexes, in order
     */
    private static function hash_buckets(array $hashes, int $max_distance): array
    {
        $buckets = array();
        foreach ($hashes as $i => $hash) {
            foreach (self::bucket_keys($hash, $max_distance) as $bucket) {
                $buckets[$bucket][] = $i;
            }
        }
        return $buckets;
    }

    /** @return string[] the bucket keys for one hash ("chunk number:bits"). */
    private static function bucket_keys(string $hash, int $max_distance): array
    {
        $bits = '';
        foreach (str_split(str_pad(strtolower($hash), 16, '0', STR_PAD_LEFT)) as $nibble) {
            $bits .= str_pad(decbin((int) hexdec($nibble)), 4, '0', STR_PAD_LEFT);
        }

        $chunks = min(64, max(1, $max_distance + 1));
        $keys = array();
        for ($c = 0; $c < $chunks; $c++) {
            $from = intdiv($c * 64, $chunks);
            $to = intdiv(($c + 1) * 64, $chunks);
            $keys[] = $c . ':' . substr($bits, $from, $to - $from);
        }
        return $keys;
    }

    /** Whether two images within $distance bits are really alike (the shared fingerprint code decides). */
    private static function visually_compatible(string $info_a, string $info_b, int $distance, int $max_distance): bool
    {
        return Honeill_MDM_Fingerprints::compatible($info_a, $info_b, $distance, $max_distance);
    }

    /** @return array{detail:int,colour:string,ratio:int}|null */
    private static function parse_visual_info(string $info): ?array
    {
        return Honeill_MDM_Fingerprints::parse_info($info);
    }

    /**
     * Crop-tool images saved before WordPress recorded _wp_attachment_context are still named "cropped-…".
     *
     * @param int[] $ids
     * @return int[]
     */
    private static function drop_cropped_files(array $ids): array
    {
        return array_values(array_filter($ids, static function (int $id): bool {
            return strpos(wp_basename((string) get_post_meta($id, '_wp_attached_file', true)), 'cropped-') !== 0;
        }));
    }

    private static function similar_signature(array $ids): string
    {
        sort($ids, SORT_NUMERIC);
        return 'sim:' . md5(implode(',', $ids));
    }
}
