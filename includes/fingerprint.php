<?php
/**
 * Fingerprints: each image's size, and its SHA-256 hash, recorded as it is uploaded, so the exact scan has
 * nothing left to do for it; and a way for another plugin (Honeill Media Duplicate Guard) to ask whether a
 * file is already in the library before it is uploaded.
 *
 * A file can only be a copy of one the same size, so a lookup reads the sizes and hashes only the images
 * that match (and keeps the hash). WordPress keeps a smaller "-scaled" copy of big images as the attached
 * file, so the original's size and hash are kept too: uploading that original again is a duplicate.
 *
 * @package Honeill_Media_Duplicate_Manager
 */

defined('ABSPATH') || exit;

trait Honeill_MDM_Fingerprint
{
    /**
     * wp_generate_attachment_metadata: a new or regenerated image is fingerprinted straight away.
     *
     * @param mixed $metadata
     * @param mixed $id
     * @return mixed The metadata, unchanged.
     */
    public static function fingerprint_upload($metadata, $id)
    {
        $id = (int) $id;
        if ($id > 0 && wp_attachment_is_image($id) && !self::is_excluded($id)) {
            self::fingerprint($id, is_array($metadata) ? $metadata : array());
        }

        return $metadata;
    }

    /** Record an image's size and hash, and its original's when WordPress scaled it down. */
    private static function fingerprint(int $id, array $metadata): void
    {
        $file = (string) get_attached_file($id);
        $size = $file !== '' && is_readable($file) ? (int) filesize($file) : 0;
        update_post_meta($id, self::FSIZE_META, $size);
        update_post_meta($id, self::STAT_META, self::file_stat($file));
        update_post_meta($id, self::SHA_META, $size > 0 ? (string) hash_file('sha256', $file) : '');

        $original = self::original_file($file, $metadata);
        $original_size = $original !== '' && is_readable($original) ? (int) filesize($original) : 0;
        update_post_meta($id, self::ORIGINAL_SIZE_META, $original_size);
        update_post_meta($id, self::ORIGINAL_SHA_META, $original_size > 0 ? (string) hash_file('sha256', $original) : '');

        // An image this size that a scan marked as one of a kind isn't any more: hash it, so the pair shows as a
        // group on the Exact Duplicates tab without scanning again.
        if ($size > 0) {
            foreach (self::size_matches($size, $id) as $match) {
                if ($match->meta_key === self::FSIZE_META && (string) get_post_meta((int) $match->post_id, self::SHA_META, true) === '') {
                    self::hash_on_demand((int) $match->post_id, false, $size);
                }
            }
        }
    }

    /** The full-size original WordPress kept beside a scaled-down image, or '' when there isn't one. */
    private static function original_file(string $file, array $metadata): string
    {
        $name = isset($metadata['original_image']) ? wp_basename((string) $metadata['original_image']) : '';

        return $name !== '' && $file !== '' ? path_join(dirname($file), $name) : '';
    }

    /**
     * Images in the library whose file, or whose original, is exactly the file described: the same size
     * and SHA-256 hash. Images in the bin or in quarantine aren't counted. Public API for Honeill Media
     * Duplicate Guard.
     *
     * @return int[] Attachment IDs, lowest first.
     */
    public static function find_duplicates(int $bytes, string $sha256): array
    {
        $sha256 = strtolower($sha256);
        if ($bytes < 1 || !preg_match('/^[a-f0-9]{64}$/', $sha256)) {
            return array();
        }

        $found = array();
        foreach (self::size_matches($bytes) as $match) {
            $id = (int) $match->post_id;
            $original = $match->meta_key === self::ORIGINAL_SIZE_META;
            $hash = (string) get_post_meta($id, $original ? self::ORIGINAL_SHA_META : self::SHA_META, true);
            if ($hash === '') {
                $hash = self::hash_on_demand($id, $original, $bytes);
            }
            if ($hash !== '' && hash_equals($hash, $sha256)) {
                $found[$id] = $id;
            }
        }
        ksort($found);

        return array_values($found);
    }

    /**
     * Images in the library whose file or original is this size.
     *
     * @return object[] Rows of post_id and meta_key.
     */
    private static function size_matches(int $bytes, int $not_id = 0): array
    {
        global $wpdb;

        // No ORDER BY: sorting makes MySQL walk the post_id index over the whole table (attachment_id_for_file()).
        // ponytail: at most 200 images of one size; a size shared by more than that is almost never a photo.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live lookup at upload time; fixed SQL with prepared values.
        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT m.post_id, m.meta_key FROM {$wpdb->postmeta} m
            INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment' AND p.post_status = 'inherit'
            WHERE m.meta_key IN (%s, %s) AND m.meta_value = %s AND m.post_id <> %d
            LIMIT 200",
            self::FSIZE_META,
            self::ORIGINAL_SIZE_META,
            (string) $bytes,
            $not_id
        ));
    }

    /** Hash an image's file (or its original) now and keep the hash; '' if the file isn't the size on record. */
    private static function hash_on_demand(int $id, bool $original, int $bytes): string
    {
        $file = (string) get_attached_file($id);
        if ($original) {
            $file = self::original_file($file, (array) wp_get_attachment_metadata($id));
        }
        clearstatcache(true, $file);
        if ($file === '' || !is_readable($file) || (int) filesize($file) !== $bytes) {
            return '';
        }
        $hash = (string) hash_file('sha256', $file);
        update_post_meta($id, $original ? self::ORIGINAL_SHA_META : self::SHA_META, $hash);

        return $hash;
    }

    /**
     * Fingerprint images uploaded before this version: their sizes, and their originals' sizes (hashes are
     * worked out when a lookup needs them). Public API for Honeill Media Duplicate Guard, which runs it in
     * steps until nothing is left.
     *
     * @return array{done:int,left:int} Images finished in this step, and images still to do.
     */
    public static function fingerprint_step(float $seconds = 5.0): array
    {
        $deadline = microtime(true) + max(0.5, $seconds);
        $done = 0;
        while (microtime(true) < $deadline) {
            $ids = self::get_unscanned_image_ids(self::ORIGINAL_SIZE_META, 200);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $file = (string) get_attached_file($id);
                if (get_post_meta($id, self::FSIZE_META, true) === '') {
                    update_post_meta($id, self::FSIZE_META, $file !== '' && is_readable($file) ? (int) filesize($file) : 0);
                    update_post_meta($id, self::STAT_META, self::file_stat($file));
                }
                $original = self::original_file($file, (array) wp_get_attachment_metadata($id));
                update_post_meta($id, self::ORIGINAL_SIZE_META, $original !== '' && is_readable($original) ? (int) filesize($original) : 0);
                $done++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }

        return array('done' => $done, 'left' => self::count_unfingerprinted());
    }

    /** Images in the library with no fingerprint yet: what fingerprint_step() has left. */
    private static function count_unfingerprinted(): int
    {
        global $wpdb;

        $sql = $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE p.post_type = 'attachment' AND p.post_status = 'inherit' AND p.post_mime_type LIKE %s
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s)",
            'image/%',
            self::ORIGINAL_SIZE_META
        ) . self::exclusion_sql();

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- prepared above; the exclusions are cut down when saved and escaped in exclusion_sql().
        return (int) $wpdb->get_var($sql);
    }
}
