<?php
/**
 * Counting and listing the media library's images.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Library
{
    /**
     * Image attachments that do not yet have $done_meta (and not $skip_meta).
     * Using NOT EXISTS makes scan progress monotonic — no offset drift or stalls.
     *
     * @return int[]
     */
    private static function get_unscanned_image_ids(string $done_meta, int $limit, string $skip_meta = ''): array
    {
        global $wpdb;

        $sql = "SELECT p.ID FROM {$wpdb->posts} p
            WHERE p.post_type = 'attachment'
                AND p.post_status = 'inherit'
                AND p.post_mime_type LIKE %s
                AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} md WHERE md.post_id = p.ID AND md.meta_key = %s
                )";
        $params = array('image/%', $done_meta);

        if ($skip_meta !== '') {
            $sql .= " AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->postmeta} ms WHERE ms.post_id = p.ID AND ms.meta_key = %s
                )";
            $params[] = $skip_meta;
        }

        $sql .= ' ORDER BY p.ID ASC LIMIT %d';
        $params[] = $limit;

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql is assembled from fixed string fragments only (no input) and executed through $wpdb->prepare() with $params.
        return array_map('absint', $wpdb->get_col($wpdb->prepare($sql, $params)));
    }

    private static function count_image_attachments(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Static COUNT for scan progress; no user input, value reflects live data each call.
        return (int) $wpdb->get_var(
            "SELECT COUNT(*) FROM {$wpdb->posts}
            WHERE post_type = 'attachment' AND post_status = 'inherit' AND post_mime_type LIKE 'image/%'"
        );
    }

    private static function count_meta_rows(string $meta_key): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- COUNT for scan progress; must reflect live data each call.
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = %s",
                $meta_key
            )
        );
    }
}
