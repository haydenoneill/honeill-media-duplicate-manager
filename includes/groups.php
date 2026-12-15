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
                'size' => is_readable($file) ? size_format((int) filesize($file)) : '—',
                'date' => get_the_date('', $id) ?: '',
                'timestamp' => (int) strtotime((string) $post->post_date_gmt),
                'usage' => self::count_attachment_usage($id),
                'width' => $details['width'],
                'height' => $details['height'],
                'dimensions' => $details['dimensions'],
                'type' => $details['type'],
                'hash' => (string) get_post_meta($id, self::VISUAL_META, true),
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

    private static function get_exact_duplicate_groups(): array
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregation across postmeta for duplicate detection; cannot be served by object cache.
        // Avoid GROUP_CONCAT truncation when an image has very many copies.
        $wpdb->query('SET SESSION group_concat_max_len = 1000000');

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_value AS hash, GROUP_CONCAT(post_id) AS ids, COUNT(*) AS total
                FROM {$wpdb->postmeta}
                WHERE meta_key = %s AND meta_value != ''
                GROUP BY meta_value
                HAVING total > 1
                ORDER BY total DESC, MIN(post_id) ASC",
                self::SHA_META
            )
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $ignored = self::get_ignored_signatures();
        $dismissed = self::get_dismissed_sets();
        $groups = array();

        foreach ($rows as $row) {
            $signature = 'sha:' . $row->hash;
            $ids = array_map('absint', explode(',', $row->ids));
            if (isset($ignored[$signature]) || self::is_dismissed($ids, $dismissed)) {
                continue;
            }
            $groups[$signature] = $ids;
        }

        return $groups;
    }

    private static function get_similar_groups(int $max_distance, bool &$capped = false): array
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregation across postmeta for duplicate detection; cannot be served by object cache.
        $wpdb->query('SET SESSION group_concat_max_len = 1000000');

        // Collapse identical visual hashes first — cheap, and handles exact-visual dupes.
        // Images made by WordPress's crop tool (site icon, custom header, cropped-*) are versions
        // of an original by design, so they are left out.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT m.meta_value AS hash, GROUP_CONCAT(m.post_id) AS ids, MIN(i.meta_value) AS info
                FROM {$wpdb->postmeta} m
                LEFT JOIN {$wpdb->postmeta} i ON i.post_id = m.post_id AND i.meta_key = %s
                WHERE m.meta_key = %s AND m.meta_value != ''
                    AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->postmeta} c WHERE c.post_id = m.post_id AND c.meta_key = '_wp_attachment_context'
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->postmeta} t WHERE t.post_id = m.post_id AND t.meta_key = %s AND t.meta_value <> 'none'
                    )
                GROUP BY m.meta_value
                ORDER BY MIN(m.post_id) ASC
                LIMIT %d",
                self::VISUAL_INFO_META,
                self::VISUAL_META,
                self::VARIANT_META,
                self::MAX_DISTINCT_HASHES + 1
            )
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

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

        foreach ($clusters as $ids) {
            $ids = self::drop_cropped_files($ids);
            if (count($ids) < 2) {
                continue;
            }
            $signature = self::similar_signature($ids);
            if (isset($ignored[$signature]) || self::is_dismissed($ids, $dismissed)) {
                continue;
            }
            $groups[$signature] = $ids;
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

    /**
     * Extra checks on top of the dHash distance. Low-detail images (logos on white, icons, flat
     * illustrations) produce near-identical hashes even when they are different pictures, so they
     * must also match in colour and much more closely in shape. Different shapes (aspect ratios)
     * are only accepted when the match is very close.
     */
    private static function visually_compatible(string $info_a, string $info_b, int $distance, int $max_distance): bool
    {
        $a = self::parse_visual_info($info_a);
        $b = self::parse_visual_info($info_b);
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

    /** @return array{detail:int,colour:string,ratio:int}|null */
    private static function parse_visual_info(string $info): ?array
    {
        $parts = explode('|', $info);
        if (count($parts) !== 3) {
            return null;
        }
        return array('detail' => (int) $parts[0], 'colour' => $parts[1], 'ratio' => (int) $parts[2]);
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
