<?php
/**
 * Plugin Name: Honeill Media Duplicate Manager
 * Description: Clean up a bloated media library in minutes. Finds exact (SHA-256) and visually similar duplicate images, lets you choose which copies to keep, and repoints every reference before deleting the rest.
 * Version: 0.13.0
 * Author: Hayden O'Neill
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: honeill-media-duplicate-manager
 * Requires at least: 5.6
 * Requires PHP: 7.4
 *
 * Media Duplicate Manager is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by the Free
 * Software Foundation, either version 2 of the License, or (at your option) any
 * later version. It is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR
 * A PARTICULAR PURPOSE. See the GNU General Public License for more details.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_Media_Duplicate_Manager
{
    public const VERSION = '0.13.0';

    private const SHA_META = '_honeill_mdm_sha256';
    /** The main file's size in bytes (0 = unreadable). Only files that share a size are hashed. */
    private const FSIZE_META = '_honeill_mdm_filesize';
    private const VISUAL_META = '_honeill_mdm_visual_hash';
    private const VISUAL_SKIP_META = '_honeill_mdm_visual_skipped';
    /** "{detail}|{colour}|{ratio}": greyscale entropy x100, colour signature (30 hex digits), width/height x1000. */
    private const VISUAL_INFO_META = '_honeill_mdm_visual_info';
    /** Imported thumbnails: the original's attachment ID, "file:{path}" if only its file exists, or "none". */
    private const VARIANT_META = '_honeill_mdm_variant_of';
    /** Bytes on disk used by an attachment's files. */
    private const BYTES_META = '_honeill_mdm_bytes';
    /** How many places the usage check found an attachment in. */
    private const USAGE_META = '_honeill_mdm_usage';

    private const OPT_DISTANCE = 'honeill_mdm_visual_distance';
    private const OPT_BATCH = 'honeill_mdm_batch_size';
    private const OPT_DEEP_USAGE = 'honeill_mdm_deep_usage';
    private const OPT_DELETE_MODE = 'honeill_mdm_delete_mode';
    private const OPT_IGNORED = 'honeill_mdm_ignored_signatures';
    /** Sets of attachment IDs marked "not duplicates of each other" (kept across re-scans). */
    private const OPT_DISMISSED = 'honeill_mdm_dismissed_sets';
    /** Running total of disk space freed, in bytes. */
    private const OPT_FREED = 'honeill_mdm_space_freed';
    /** The most recent clean-ups (merges, unused deletions, thumbnail clean-ups), newest first. */
    private const OPT_HISTORY = 'honeill_mdm_cleanup_history';
    private const HISTORY_SIZE = 100;
    /** The last merges, oldest first, with everything each one changed, so the newest can be undone. */
    private const OPT_UNDO = 'honeill_mdm_undo';
    private const UNDO_SIZE = 10;
    /** Largest undo journal kept, in bytes (serialised). */
    private const UNDO_MAX_BYTES = 4194304;
    private const OPT_VERSION = 'honeill_mdm_version';
    /** The usage check in progress: the attachments being counted, where the read has got to and the counts so far. */
    private const OPT_USAGE_PASS = 'honeill_mdm_usage_pass';
    /** Attachments counted by one usage pass (one read of every table). */
    private const USAGE_PASS_SIZE = 1000;
    /** Rows read per query by a usage pass. */
    private const PASS_ROWS = 2000;
    /** Seconds per merge request: well inside a 30-second PHP limit. A bigger group carries on in the next request. */
    private const MERGE_TIME_BUDGET = 10;
    /** Names used before 0.13, moved to the ones above on upgrade. */
    private const LEGACY_OPTIONS = array(
        'honeill_visual_distance' => self::OPT_DISTANCE,
        'honeill_batch_size' => self::OPT_BATCH,
        'honeill_deep_usage' => self::OPT_DEEP_USAGE,
        'honeill_delete_mode' => self::OPT_DELETE_MODE,
        'honeill_ignored_signatures' => self::OPT_IGNORED,
        'honeill_dismissed_sets' => self::OPT_DISMISSED,
        'honeill_space_freed' => self::OPT_FREED,
        'honeill_cleanup_history' => self::OPT_HISTORY,
    );
    private const LEGACY_META = array(
        '_honeill_sha256' => self::SHA_META,
        '_honeill_filesize' => self::FSIZE_META,
        '_honeill_visual_hash' => self::VISUAL_META,
        '_honeill_visual_skipped' => self::VISUAL_SKIP_META,
        '_honeill_visual_info' => self::VISUAL_INFO_META,
        '_honeill_variant_of' => self::VARIANT_META,
        '_honeill_bytes' => self::BYTES_META,
        '_honeill_usage' => self::USAGE_META,
    );

    private const DEFAULT_BATCH_SIZE = 75;
    private const DEFAULT_VISUAL_DISTANCE = 6;

    /** Hard cap on distinct visual hashes compared per render (keeps the O(n^2) pass bounded). */
    /** Safety limit on distinct fingerprints grouped in one pass (bucketing keeps this fast well beyond it). */
    private const MAX_DISTINCT_HASHES = 100000;
    private const TABS = array('overview', 'exact', 'similar', 'thumbnails', 'unused', 'settings', 'diagnostics');

    /** Groups shown per page. */
    private const GROUPS_PER_PAGE = 20;
    /** Most images a similar group can hold, so one bad match can't sweep up hundreds. */
    private const MAX_GROUP_SIZE = 12;
    /** Fingerprint distance at or below which two images of the same shape count as the same picture. */
    private const SAME_PICTURE_DISTANCE = 4;
    /** Detail score (greyscale entropy x100) below which an image counts as low-detail. */
    private const LOW_DETAIL = 200;
    /** Largest colour signature difference (summed over 15 channels of 0–255) accepted between two low-detail images. */
    private const MAX_COLOUR_DISTANCE = 90;
    /** Soft time budget (seconds) for a single scan request. */
    private const SCAN_TIME_BUDGET = 20;
    /** Seconds per background scan request: short enough for any host's timeout and a lively progress bar. */
    private const STEP_TIME_BUDGET = 5;
    /** Scans the background loop can drive, by their form action. */
    private const STEP_SCANS = array('honeill_mdm_scan_exact', 'honeill_mdm_scan_visual', 'honeill_mdm_scan_thumbnails', 'honeill_mdm_scan_bytes', 'honeill_mdm_scan_usage');

    /** @var array<int,int> Per-request usage memo. */
    private static $usage_memo = array();

    /** @var array<string,string>|null Resized-URL context for the merge in progress. */
    private static $resized = null;

    /**
     * True while counting usage (a dry run with no master). Counting is deliberately cautious: anything
     * that might be a reference to the image counts, so a copy is never deleted while something may still
     * show it. Rewriting only changes what is certainly a reference.
     */
    private static $counting = false;

    /** @var array<int,array>|null What the merge in progress changed (null when not recording). */
    private static $journal = null;

    /** Upload path (without extension) of the image being repointed or counted, for stored {id, url} image objects. */
    private static $seed = '';

    /** @var array<int,true> Posts whose Elementor data changed, so their generated CSS is rebuilt. */
    private static $elementor_posts = array();

    /** Meta keys whose bare-number values may be an image ID (custom fields from plugins other than ACF). */
    private const MAYBE_IMAGE_KEY = '/(image|img|photo|picture|logo|icon|thumb|banner|background|avatar|media|gallery|attachment|poster|cover|hero|slide)/i';

    public static function boot(): void
    {
        add_action('admin_menu', array(__CLASS__, 'register_menu'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue_assets'));
        add_action('admin_post_honeill_mdm_scan_exact', array(__CLASS__, 'scan_exact'));
        add_action('admin_post_honeill_mdm_scan_visual', array(__CLASS__, 'scan_visual'));
        add_action('admin_post_honeill_mdm_merge_duplicates', array(__CLASS__, 'merge_duplicates'));
        add_action('admin_post_honeill_mdm_dismiss_group', array(__CLASS__, 'dismiss_group'));
        add_action('admin_post_honeill_mdm_reset_ignored', array(__CLASS__, 'reset_ignored'));
        add_action('admin_post_honeill_mdm_save_settings', array(__CLASS__, 'save_settings'));
        add_action('admin_init', array(__CLASS__, 'privacy_policy_content'));
        add_action('admin_post_honeill_mdm_retry_skipped', array(__CLASS__, 'retry_skipped'));
        add_action('wp_ajax_honeill_mdm_merge', array(__CLASS__, 'ajax_merge'));
        add_action('wp_ajax_honeill_mdm_dismiss', array(__CLASS__, 'ajax_dismiss'));
        add_action('wp_ajax_honeill_mdm_merge_all', array(__CLASS__, 'ajax_merge_all'));
        add_action('admin_post_honeill_mdm_reset_visual', array(__CLASS__, 'reset_visual'));
        add_action('admin_post_honeill_mdm_scan_thumbnails', array(__CLASS__, 'scan_thumbnails'));
        add_action('admin_post_honeill_mdm_thumbnails', array(__CLASS__, 'thumbnails_action'));
        add_action('wp_ajax_honeill_mdm_thumbnails', array(__CLASS__, 'ajax_thumbnails'));
        add_action('wp_ajax_honeill_mdm_thumbnails_next', array(__CLASS__, 'ajax_thumbnails_next'));
        add_action('admin_post_honeill_mdm_scan_bytes', array(__CLASS__, 'scan_bytes'));
        add_action('admin_post_honeill_mdm_scan_usage', array(__CLASS__, 'scan_usage'));
        add_action('admin_post_honeill_mdm_reset_usage', array(__CLASS__, 'reset_usage'));
        add_action('admin_post_honeill_mdm_delete_unused', array(__CLASS__, 'delete_unused_action'));
        add_action('wp_ajax_honeill_mdm_delete_unused', array(__CLASS__, 'ajax_delete_unused'));
        add_action('admin_post_honeill_mdm_diagnostics', array(__CLASS__, 'save_diagnostics'));
        add_action('admin_post_honeill_mdm_undo_merge', array(__CLASS__, 'undo_merge'));
        add_action('admin_init', array(__CLASS__, 'maybe_upgrade'));
        add_action('trashed_post', array(__CLASS__, 'forget_trashed'));
        add_action('wp_ajax_honeill_mdm_scan_step', array(__CLASS__, 'ajax_scan_step'));
        add_filter('site_status_tests', array(__CLASS__, 'site_health_tests'));
        add_action('honeill_media_duplicate_manager_prune', array('Honeill_Media_Duplicate_Manager_Logger', 'prune'));
        add_action('admin_init', array(__CLASS__, 'schedule_prune'));
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('honeill-mdm', 'Honeill_Media_Duplicate_Manager_CLI');
        }
    }

    /** "Settings" on the Plugins screen. */
    public static function action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(self::admin_url('settings')) . '">' . esc_html__('Settings', 'honeill-media-duplicate-manager') . '</a>');
        return $links;
    }

    public static function register_menu(): void
    {
        add_media_page(
            __('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            __('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            'manage_options',
            'honeill-media-duplicate-manager',
            array(__CLASS__, 'render_page')
        );
    }

    public static function enqueue_assets(string $hook): void
    {
        if ($hook !== 'media_page_honeill-media-duplicate-manager') {
            return;
        }

        wp_enqueue_style(
            'honeill-media-duplicate-manager',
            plugin_dir_url(__FILE__) . 'assets/admin.css',
            array(),
            self::VERSION
        );

        wp_enqueue_script(
            'honeill-media-duplicate-manager',
            plugin_dir_url(__FILE__) . 'assets/admin.js',
            array('wp-a11y'),
            self::VERSION,
            true
        );

        $trash = self::uses_trash();
        wp_localize_script(
            'honeill-media-duplicate-manager',
            'honeillMdm',
            array(
                /* translators: %d: number of files selected for deletion. */
                'confirmDelete' => $trash
                    /* translators: %d: number of files selected. */
                    ? __('You are about to move %d file(s) to the bin. Their references will be repointed to the master first. You can undo this from the top of the page. Continue?', 'honeill-media-duplicate-manager')
                    /* translators: %d: number of files selected for deletion. */
                    : __('You are about to permanently delete %d file(s). Their references will be repointed to the master first. This cannot be undone. Continue?', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of files whose references will be repointed. */
                'confirmRepoint' => __('You are about to repoint references for %d file(s) to the master. Files will NOT be deleted, and you can undo this from the top of the page. Continue?', 'honeill-media-duplicate-manager'),
                'confirmDismiss' => __('Mark this group as "not duplicates" so it stops appearing?', 'honeill-media-duplicate-manager'),
                'nothingPicked' => __('Tick at least one copy to delete, or use "Keep all".', 'honeill-media-duplicate-manager'),
                'deleteMode' => self::get_delete_mode(),
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'masterText' => __('Master', 'honeill-media-duplicate-manager'),
                'copyText' => __('This copy', 'honeill-media-duplicate-manager'),
                'identicalText' => __('Identical file', 'honeill-media-duplicate-manager'),
                /* translators: %d: visual similarity to the master, as a percentage. */
                'similarText' => __('%d%% similar', 'honeill-media-duplicate-manager'),
                'dismissNotice' => __('Dismiss this notice.', 'honeill-media-duplicate-manager'),
                'copied' => __('Copied.', 'honeill-media-duplicate-manager'),
                'scanRunning' => __('Scanning in the background. You can leave this tab open; it reloads with the results when it finishes.', 'honeill-media-duplicate-manager'),
                'scanStop' => __('Stop', 'honeill-media-duplicate-manager'),
                'scanStopped' => __('Stopped. Progress so far is saved; carry on any time.', 'honeill-media-duplicate-manager'),
                'scanDone' => __('Finished. Loading the results…', 'honeill-media-duplicate-manager'),
                'requestFailed' => __('The request failed. Reload the page and try again.', 'honeill-media-duplicate-manager'),
                'selectGroups' => __('Select at least one group first.', 'honeill-media-duplicate-manager'),
                'selectUnused' => __('Tick at least one attachment first.', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of selected groups. */
                'confirmBulkMerge' => $trash
                    /* translators: %d: number of selected groups. */
                    ? __('Merge %d selected group(s)? In each one the suggested master is kept and every other copy is repointed to it and moved to the bin. Continue?', 'honeill-media-duplicate-manager')
                    /* translators: %d: number of selected groups. */
                    : __('Merge %d selected group(s)? In each one the suggested master is kept and every other copy is repointed to it and permanently deleted. This cannot be undone. Continue?', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of selected groups. */
                'confirmBulkRepoint' => __('Repoint every copy in %d selected group(s) to its suggested master? Files will NOT be deleted. Continue?', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of selected groups. */
                'confirmBulkDismiss' => __('Mark %d selected group(s) as "not duplicates" so they stop appearing?', 'honeill-media-duplicate-manager'),
                'confirmMergeAll' => $trash
                    ? __('Merge every exact duplicate group, on every page? In each one the suggested master is kept and every other copy is repointed to it and moved to the bin. Continue?', 'honeill-media-duplicate-manager')
                    : __('Merge every exact duplicate group, on every page? In each one the suggested master is kept and every other copy is repointed to it and permanently deleted. This cannot be undone, so make sure you have a backup. Continue?', 'honeill-media-duplicate-manager'),
                'confirmMergeAllRepoint' => __('Repoint every copy in every exact duplicate group to its suggested master? Files will NOT be deleted. Continue?', 'honeill-media-duplicate-manager'),
                /* translators: 1: group being processed, 2: number of groups. */
                'mergingGroup' => __('Merging group %1$d of %2$d…', 'honeill-media-duplicate-manager'),
                /* translators: 1: group being processed, 2: number of groups. */
                'keepingGroup' => __('Updating group %1$d of %2$d…', 'honeill-media-duplicate-manager'),
                /* translators: 1: groups merged, 2: groups that could not be merged. */
                'bulkMerged' => __('%1$d group(s) merged. %2$d could not be merged: their cards are still shown.', 'honeill-media-duplicate-manager'),
                /* translators: 1: groups updated, 2: groups that failed. */
                'bulkKept' => __('%1$d group(s) marked as "not duplicates". %2$d failed.', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of copies still to merge. */
                'mergingMore' => __('Merging… %d more to go. Keep this page open.', 'honeill-media-duplicate-manager'),
                /* translators: 1: groups handled so far, 2: groups still to go. */
                'mergeAllProgress' => __('%1$d group(s) handled, about %2$d to go… Keep this page open.', 'honeill-media-duplicate-manager'),
                /* translators: 1: copies merged, 2: groups with problems. */
                'confirmThumbsRegenerate' => __('Regenerate the image details and resized copies of every original that has none? This can take a while on a big library. Keep this page open.', 'honeill-media-duplicate-manager'),
                'confirmThumbsKeep' => __('Remove every imported thumbnail record? References are moved to the original first, and the files stay on disk.', 'honeill-media-duplicate-manager'),
                'confirmThumbsDelete' => __('Remove every imported thumbnail record and delete the files the originals don\'t need? References are moved to the originals first. This cannot be undone, so make sure you have a backup.', 'honeill-media-duplicate-manager'),
                /* translators: 1: originals handled so far, 2: originals still to go. */
                'thumbsProgress' => __('%1$d original(s) handled, about %2$d to go… Keep this page open.', 'honeill-media-duplicate-manager'),
                /* translators: %d: originals handled. */
                'thumbsDone' => __('Finished: %d original(s) handled. Reloading…', 'honeill-media-duplicate-manager'),
                /* translators: %d: number of attachments selected. */
                'confirmUnused' => $trash
                    /* translators: %d: number of attachments selected. */
                    ? __('Move %d selected attachment(s) to the bin? Each is checked for references again first. Continue?', 'honeill-media-duplicate-manager')
                    /* translators: %d: number of attachments selected. */
                    : __('Permanently delete %d selected attachment(s) and their files? Each is checked for references again first. This cannot be undone. Continue?', 'honeill-media-duplicate-manager'),
                /* translators: 1: copies merged, 2: groups with problems. */
                'mergeAllDone' => __('Finished: %1$d copies merged. %2$d group(s) need a look. Reloading…', 'honeill-media-duplicate-manager'),
            )
        );
    }

    /* ---------------------------------------------------------------------
     * Rendering
     * ------------------------------------------------------------------- */

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to access this page.', 'honeill-media-duplicate-manager'));
        }

        $tab = self::get_key('tab', 'overview');

        if (!in_array($tab, self::TABS, true)) {
            $tab = 'overview';
        }

        echo '<div class="wrap honeill-wrap">';
        echo '<h1>' . esc_html__('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager') . '</h1>';
        echo '<p class="honeill-muted">' . esc_html__('Always back up your database and uploads and double-check results before and after merging. Use entirely at your own risk — no liability is accepted for any data loss.', 'honeill-media-duplicate-manager') . '</p>';
        self::render_notices();
        if (in_array($tab, array('overview', 'exact', 'similar'), true)) {
            self::render_undo_panel();
        }
        self::render_tabs($tab);

        if ($tab === 'overview') {
            self::render_overview_tab();
        } elseif ($tab === 'similar') {
            self::render_similar_tab();
        } elseif ($tab === 'unused') {
            self::render_unused_tab();
        } elseif ($tab === 'thumbnails') {
            self::render_thumbnails_tab();
        } elseif ($tab === 'settings') {
            self::render_settings_tab();
        } elseif ($tab === 'diagnostics') {
            self::render_diagnostics_tab();
        } else {
            self::render_exact_tab();
        }

        echo '</div>';
    }

    private static function render_notices(): void
    {
        $notice = self::get_key('honeill_mdm_notice');

        if ($notice === '') {
            return;
        }

        if ($notice === 'message') {
            $message = get_transient('honeill_mdm_message_' . get_current_user_id());
            delete_transient('honeill_mdm_message_' . get_current_user_id());
            if (is_array($message) && isset($message['type'], $message['text'])) {
                $type = in_array($message['type'], array('success', 'warning', 'error'), true) ? $message['type'] : 'info';
                echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html((string) $message['text']) . '</p></div>';
            }
            return;
        }

        if ($notice === 'merged' || $notice === 'repointed') {
            $message = self::merge_result_message(
                $notice === 'merged' ? 'delete' : 'repoint',
                self::get_int('honeill_mdm_count'),
                self::get_int('honeill_mdm_refs'),
                self::decode_skipped(self::get_key('honeill_mdm_skipped')),
                self::get_int('honeill_mdm_freed')
            );
            echo '<div class="notice notice-' . esc_attr($message['type']) . ' is-dismissible"><p>' . esc_html($message['text']) . '</p></div>';
            return;
        }

        $messages = array(
            'exact_batch' => __('Exact duplicate scan batch complete.', 'honeill-media-duplicate-manager'),
            'visual_batch' => __('Similar image scan batch complete.', 'honeill-media-duplicate-manager'),
            'thumbs_batch' => __('Imported thumbnail check: batch complete.', 'honeill-media-duplicate-manager'),
            'survey_batch' => __('Batch complete.', 'honeill-media-duplicate-manager'),
            'usage_reset' => __('Stored usage counts cleared. Run the usage check to count them again.', 'honeill-media-duplicate-manager'),
            'scan_complete' => __('Scan complete — every image has been indexed.', 'honeill-media-duplicate-manager'),
            'settings_saved' => __('Settings saved.', 'honeill-media-duplicate-manager'),
            'nothing_selected' => __('Nothing was selected to delete.', 'honeill-media-duplicate-manager'),
            'group_dismissed' => __('Group marked as "not duplicates".', 'honeill-media-duplicate-manager'),
            'ignored_reset' => __('Dismissed groups have been cleared.', 'honeill-media-duplicate-manager'),
            'skips_cleared' => __('Skipped images will be tried again on the next scan.', 'honeill-media-duplicate-manager'),
            'visual_reset' => __('Visual fingerprints cleared. Run the similar image scan to fingerprint every image again.', 'honeill-media-duplicate-manager'),
        );

        if (!isset($messages[$notice])) {
            return;
        }

        $type = in_array($notice, array('nothing_selected'), true) ? 'warning' : 'success';
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($messages[$notice]) . '</p></div>';
    }

    /**
     * The outcome of a merge in plain words, including why any copies were skipped.
     *
     * @param array<string,int> $skipped
     * @return array{type:string,text:string}
     */
    private static function merge_result_message(string $delete_mode, int $done, int $refs, array $skipped, int $freed = 0): array
    {
        $parts = array();

        if ($done > 0) {
            if ($delete_mode === 'delete' && self::uses_trash()) {
                /* translators: %d: number of duplicates merged and moved to the bin. */
                $parts[] = sprintf(_n('%d duplicate was merged and moved to the bin.', '%d duplicates were merged and moved to the bin.', $done, 'honeill-media-duplicate-manager'), $done);
            } elseif ($delete_mode === 'delete') {
                /* translators: %d: number of duplicates merged and deleted. */
                $parts[] = sprintf(_n('%d duplicate was merged and deleted.', '%d duplicates were merged and deleted.', $done, 'honeill-media-duplicate-manager'), $done);
            } else {
                /* translators: %d: number of files whose references were repointed. */
                $parts[] = sprintf(_n('References for %d file were repointed to the master. Files were kept.', 'References for %d files were repointed to the master. Files were kept.', $done, 'honeill-media-duplicate-manager'), $done);
            }
            /* translators: %d: number of places (posts, meta or options rows) that were updated. */
            $parts[] = sprintf(_n('%d reference was updated.', '%d references were updated.', $refs, 'honeill-media-duplicate-manager'), $refs);
            if ($freed > 0) {
                /* translators: 1: disk space freed by this merge, 2: total freed so far. */
                $parts[] = sprintf(__('%1$s freed (%2$s in total).', 'honeill-media-duplicate-manager'), size_format($freed, 1), size_format((int) get_option(self::OPT_FREED, 0), 1));
            }
        } elseif (!empty($skipped['stillused']) && $refs > 0) {
            $parts[] = __('Nothing was deleted.', 'honeill-media-duplicate-manager');
        } else {
            $parts[] = __('Nothing was merged.', 'honeill-media-duplicate-manager');
        }

        foreach ($skipped as $reason => $n) {
            $text = self::skip_reason_text($reason, $n);
            if ($n > 0 && $text !== '') {
                $parts[] = $text;
            }
        }

        $type = $done > 0 || (!empty($skipped['stillused']) && $refs > 0) ? (empty($skipped) ? 'success' : 'warning') : 'error';

        return array('type' => $type, 'text' => implode(' ', $parts));
    }

    private static function skip_reason_text(string $reason, int $n): string
    {
        switch ($reason) {
            case 'changed':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was skipped because its file is no longer identical to the master (it changed after the scan). Re-run the exact scan to refresh the groups.', '%d copies were skipped because their files are no longer identical to the master (they changed after the scan). Re-run the exact scan to refresh the groups.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'notingroup':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was skipped because it no longer matches the master. Re-run the scan to refresh the groups.', '%d copies were skipped because they no longer match the master. Re-run the scan to refresh the groups.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'notattachment':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was skipped because it has already been deleted.', '%d copies were skipped because they have already been deleted.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'nomaster':
                /* translators: %d: number of copies skipped. */
                return sprintf(_n('%d copy was skipped because the master image or its file no longer exists. Pick another master.', '%d copies were skipped because the master image or its file no longer exists. Pick another master.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'later':
                /* translators: %d: number of copies not merged yet. */
                return sprintf(_n('%d copy wasn\'t reached before the server\'s time limit. Press the button again to carry on.', '%d copies weren\'t reached before the server\'s time limit. Press the button again to carry on.', $n, 'honeill-media-duplicate-manager'), $n);
            case 'stillused':
                /* translators: %d: number of copies kept. */
                return sprintf(_n('%d copy was kept because something may still show it that couldn\'t be moved to the master automatically (for example a custom field, or an ACF field while ACF is switched off). Its other references were moved.', '%d copies were kept because something may still show them that couldn\'t be moved to the master automatically (for example a custom field, or an ACF field while ACF is switched off). Their other references were moved.', $n, 'honeill-media-duplicate-manager'), $n);
        }
        return '';
    }

    private static function render_tabs(string $active): void
    {
        $tabs = array(
            'overview' => __('Overview', 'honeill-media-duplicate-manager'),
            'exact' => __('Exact Duplicates', 'honeill-media-duplicate-manager'),
            'similar' => __('Similar Images', 'honeill-media-duplicate-manager'),
            'thumbnails' => __('Imported Thumbnails', 'honeill-media-duplicate-manager'),
            'unused' => __('Unused Media', 'honeill-media-duplicate-manager'),
            'settings' => __('Settings', 'honeill-media-duplicate-manager'),
            'diagnostics' => __('Diagnostics', 'honeill-media-duplicate-manager'),
        );

        echo '<nav class="nav-tab-wrapper honeill-tabs" aria-label="' . esc_attr__('Secondary menu', 'honeill-media-duplicate-manager') . '">';

        foreach ($tabs as $slug => $label) {
            printf(
                '<a href="%s" class="nav-tab %s"%s>%s</a>',
                esc_url(self::admin_url($slug)),
                $active === $slug ? 'nav-tab-active' : '',
                $active === $slug ? ' aria-current="page"' : '',
                esc_html($label)
            );
        }

        echo '</nav>';
    }

    private static function render_exact_tab(): void
    {
        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Exact Duplicate Scan', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Exact duplicates are files with the same SHA-256 hash — byte-for-byte identical files. Their WordPress attachment IDs may still be used in different places, so references are repointed before deleting.', 'honeill-media-duplicate-manager') . '</p>';
        self::render_scan_form('honeill_mdm_scan_exact', self::SHA_META);
        echo '</section>';

        self::render_groups(self::get_exact_duplicate_groups(), 'exact');
    }

    private static function render_similar_tab(): void
    {
        $distance = self::get_visual_distance();

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Similar Image Scan', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Similar images are matched by visual hash distance. Always review these manually before deleting — different crops or edits can look alike.', 'honeill-media-duplicate-manager') . '</p>';
        self::render_scan_form('honeill_mdm_scan_visual', self::VISUAL_META, self::VISUAL_SKIP_META);

        echo '<form class="honeill-reset-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Clear every visual fingerprint and scan all images again? Duplicate groups will be empty until the scan has run.', 'honeill-media-duplicate-manager') . '">';
        self::nonce_field('honeill_mdm_reset_visual');
        echo '<input type="hidden" name="action" value="honeill_mdm_reset_visual">';
        echo '<p class="honeill-muted">' . esc_html__('Images scanned by version 0.5 or earlier have no detail or colour information, which helps keep logos and icons apart. Start again to fingerprint everything with the current method.', 'honeill-media-duplicate-manager') . ' ';
        submit_button(__('Start the similar scan again', 'honeill-media-duplicate-manager'), 'link', 'submit', false, array('id' => ''));
        echo '</p></form>';
        echo '</section>';

        $skipped_reason = self::get_key('skipped');
        if ($skipped_reason !== '') {
            self::render_skipped_list($skipped_reason);
            return;
        }

        $capped = false;
        $groups = self::get_similar_groups($distance, $capped);
        $kind = self::get_key('kind', 'all');
        self::render_kind_filter($groups, $kind);
        if ($kind !== 'all') {
            $groups = array_filter($groups, static function (array $ids) use ($kind): bool {
                return self::group_kind($ids) === $kind;
            });
        }
        self::render_groups($groups, 'similar');

        if ($capped) {
            /* translators: %d: maximum number of distinct image signatures compared per pass. */
            echo '<section class="honeill-empty"><p>' . esc_html(sprintf(__('Note: only the first %d distinct image signatures were compared this pass. Tighten "Visual match strictness" to narrow results on very large libraries.', 'honeill-media-duplicate-manager'), self::MAX_DISTINCT_HASHES)) . '</p></section>';
        }
    }

    private static function render_settings_tab(): void
    {
        $distance = self::get_visual_distance();
        $batch = self::get_batch_size();
        $deep = self::is_deep_usage();
        $delete_mode = self::get_delete_mode();
        $ignored = array_merge(array_keys(self::get_ignored_signatures()), self::get_dismissed_sets());

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Settings', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_save_settings');
        echo '<input type="hidden" name="action" value="honeill_mdm_save_settings">';
        echo '<table class="form-table" role="presentation">';

        echo '<tr><th scope="row"><label for="honeill-mdm-visual-distance">' . esc_html__('Visual match strictness', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<input id="honeill-mdm-visual-distance" type="number" min="1" max="20" name="visual_distance" value="' . esc_attr((string) $distance) . '">';
        echo '<p class="description">' . esc_html__('Lower is stricter. Start at 6. Increase only if too few similar images are found.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row"><label for="honeill-mdm-batch-size">' . esc_html__('Scan batch size', 'honeill-media-duplicate-manager') . '</label></th><td>';
        echo '<input id="honeill-mdm-batch-size" type="number" min="10" max="300" name="batch_size" value="' . esc_attr((string) $batch) . '">';
        echo '<p class="description">' . esc_html__('Images processed per request. Lower this if scans time out on large images or slow hosting.', 'honeill-media-duplicate-manager') . '</p>';
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('When deleting duplicates', 'honeill-media-duplicate-manager') . '</th><td>';
        echo '<fieldset><legend class="screen-reader-text">' . esc_html__('When deleting duplicates', 'honeill-media-duplicate-manager') . '</legend>';
        echo '<label><input type="radio" name="delete_mode" value="delete"' . checked($delete_mode, 'delete', false) . '> ' . esc_html(self::uses_trash() ? __('Repoint references, then move the duplicates to the bin (this site keeps a media bin).', 'honeill-media-duplicate-manager') : __('Repoint references, then permanently delete the duplicate files.', 'honeill-media-duplicate-manager')) . '</label><br>';
        echo '<label><input type="radio" name="delete_mode" value="repoint"' . checked($delete_mode, 'repoint', false) . '> ' . esc_html__('Safe mode: repoint references only and keep the files (delete them yourself later). The default for new installs.', 'honeill-media-duplicate-manager') . '</label>';
        echo '</fieldset>';
        echo '</td></tr>';

        echo '<tr><th scope="row">' . esc_html__('Deep usage scan', 'honeill-media-duplicate-manager') . '</th><td>';
        echo '<label><input type="checkbox" name="deep_usage" value="1"' . checked($deep, true, false) . '> ' . esc_html__('Also scan term meta and user meta when counting usage (for example category images and author fields). Post content, post meta and options, including ACF fields inside repeaters, flexible content and options pages, are always counted. Slower on big sites.', 'honeill-media-duplicate-manager') . '</label>';
        echo '</td></tr>';

        echo '</table>';
        submit_button(__('Save Settings', 'honeill-media-duplicate-manager'), 'primary', 'submit', true, array('id' => ''));
        echo '</form>';
        echo '</section>';

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Usage statistics', 'honeill-media-duplicate-manager') . '</h2>';
        Honeill_Media_Duplicate_Manager_Telemetry::render_setting();
        echo '</section>';

        if (!empty($ignored)) {
            echo '<section class="honeill-panel">';
            echo '<h2>' . esc_html__('Dismissed groups', 'honeill-media-duplicate-manager') . '</h2>';
            /* translators: %d: number of duplicate groups currently hidden. */
            echo '<p>' . esc_html(sprintf(_n('%d group is hidden as "not duplicates".', '%d groups are hidden as "not duplicates".', count($ignored), 'honeill-media-duplicate-manager'), count($ignored))) . '</p>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::nonce_field('honeill_mdm_reset_ignored');
            echo '<input type="hidden" name="action" value="honeill_mdm_reset_ignored">';
            submit_button(__('Show dismissed groups again', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
            echo '</form>';
            echo '</section>';
        }
    }

    private static function render_scan_form(string $action, string $done_meta, string $skip_meta = ''): void
    {
        $total = self::count_image_attachments();
        $done = self::count_meta_rows($done_meta);
        $skipped = $skip_meta ? self::count_meta_rows($skip_meta) : 0;
        $remaining = max(0, $total - $done - $skipped);
        $auto = self::get_flag('honeill_mdm_auto') && $remaining > 0;

        $pct = $total > 0 ? (int) floor((($done + $skipped) / $total) * 100) : 100;

        echo '<form class="honeill-scan-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-honeill-scan="' . esc_attr($action) . '"' . ($auto ? ' data-honeill-autosubmit="1"' : '') . '>';
        self::nonce_field($action);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        if ($auto) {
            echo '<input type="hidden" name="scan_all" value="1">';
        }

        echo '<div class="honeill-progress" aria-hidden="true"><span style="width:' . esc_attr((string) $pct) . '%"></span></div>';
        /* translators: 1: number of images indexed so far, 2: total number of images. */
        $label = __('Indexed %1$s of %2$s images', 'honeill-media-duplicate-manager');
        echo '<p><strong class="honeill-scan-count" data-label="' . esc_attr($label) . '">' . esc_html(sprintf($label, number_format_i18n(min($done + $skipped, $total)), number_format_i18n($total))) . '</strong>';
        echo '</p>';
        /* translators: %s: number of images still to be scanned. */
        $remaining_label = __('Remaining: %s', 'honeill-media-duplicate-manager');
        echo '<p class="honeill-scan-remaining" data-label="' . esc_attr($remaining_label) . '">' . esc_html(sprintf($remaining_label, number_format_i18n($remaining))) . '</p>';

        if ($remaining > 0) {
            submit_button(__('Scan next batch', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
            echo ' ';
            submit_button(__('Scan all remaining', 'honeill-media-duplicate-manager'), 'primary', 'scan_all', false, array('id' => ''));
        } else {
            echo '<p class="honeill-muted">' . esc_html__('Nothing left to scan. Re-run after uploading new images.', 'honeill-media-duplicate-manager') . '</p>';
        }
        echo '<p class="honeill-scan-status" role="status"></p>';
        echo '</form>';

        if ($skipped > 0) {
            self::render_skip_breakdown($skipped);
        }
    }

    /** @return array<string,string> */
    private static function skip_reason_labels(): array
    {
        return array(
            'missing' => __('File missing on disk', 'honeill-media-duplicate-manager'),
            'unsupported' => __('File type not supported (for example SVG)', 'honeill-media-duplicate-manager'),
            'toolarge' => __('Too large to open on this server', 'honeill-media-duplicate-manager'),
            'memory' => __('Ran out of memory or time while opening', 'honeill-media-duplicate-manager'),
            'corrupt' => __('Could not be read (damaged, or a format this server can\'t open)', 'honeill-media-duplicate-manager'),
            'unknown' => __('Skipped by an earlier version (reason not recorded)', 'honeill-media-duplicate-manager'),
        );
    }

    /** @return array<string,int> reason => count */
    private static function count_skip_reasons(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live tally for the scan panel.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT meta_value AS reason, COUNT(DISTINCT post_id) AS total FROM {$wpdb->postmeta} WHERE meta_key = %s GROUP BY meta_value", self::VISUAL_SKIP_META));

        $counts = array();
        $labels = self::skip_reason_labels();
        foreach ($rows as $row) {
            $reason = isset($labels[(string) $row->reason]) ? (string) $row->reason : 'unknown';
            $counts[$reason] = ($counts[$reason] ?? 0) + (int) $row->total;
        }
        arsort($counts);

        return $counts;
    }

    private static function render_skip_breakdown(int $skipped): void
    {
        $labels = self::skip_reason_labels();

        echo '<div class="honeill-skips">';
        /* translators: %d: number of images that could not be fingerprinted. */
        echo '<p><strong>' . esc_html(sprintf(_n('%d image could not be fingerprinted:', '%d images could not be fingerprinted:', $skipped, 'honeill-media-duplicate-manager'), $skipped)) . '</strong></p><ul>';
        foreach (self::count_skip_reasons() as $reason => $count) {
            $url = self::admin_url('similar', array('skipped' => $reason));
            echo '<li><a href="' . esc_url($url) . '">' . esc_html($labels[$reason]) . '</a>: ' . esc_html(number_format_i18n($count)) . '</li>';
        }
        echo '</ul>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_retry_skipped');
        echo '<input type="hidden" name="action" value="honeill_mdm_retry_skipped">';
        submit_button(__('Retry all skipped images', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
        echo '</form></div>';
    }

    /** The images skipped for one reason, so they can be checked by hand. */
    private static function render_skipped_list(string $reason): void
    {
        global $wpdb;

        $labels = self::skip_reason_labels();
        if (!isset($labels[$reason])) {
            return;
        }

        $per_page = 50;
        $page = max(1, self::get_int('paged') ?: 1);
        $known = array_diff(array_keys($labels), array('unknown'));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Admin listing; the IN() placeholders are generated from a fixed list.
        if ($reason === 'unknown') {
            $in = implode(',', array_fill(0, count($known), '%s'));
            $where = $wpdb->prepare("meta_key = %s AND meta_value NOT IN ($in)", array_merge(array(self::VISUAL_SKIP_META), $known));
        } else {
            $where = $wpdb->prepare('meta_key = %s AND meta_value = %s', self::VISUAL_SKIP_META, $reason);
        }
        $total = (int) $wpdb->get_var("SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE {$where}");
        $ids = array_map('absint', $wpdb->get_col($wpdb->prepare("SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE {$where} ORDER BY post_id ASC LIMIT %d OFFSET %d", $per_page, ($page - 1) * $per_page)));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        echo '<section class="honeill-panel">';
        echo '<p><a href="' . esc_url(self::admin_url('similar')) . '">&larr; ' . esc_html__('Back to similar images', 'honeill-media-duplicate-manager') . '</a></p>';
        /* translators: 1: reason images were skipped, 2: number of images. */
        echo '<h2>' . esc_html(sprintf(__('Skipped: %1$s (%2$s)', 'honeill-media-duplicate-manager'), $labels[$reason], number_format_i18n($total))) . '</h2>';

        echo '<table class="widefat striped"><thead><tr>';
        foreach (array(__('ID', 'honeill-media-duplicate-manager'), __('File', 'honeill-media-duplicate-manager'), __('Type', 'honeill-media-duplicate-manager'), __('Dimensions', 'honeill-media-duplicate-manager'), __('File size', 'honeill-media-duplicate-manager')) as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($ids as $id) {
            $file = (string) get_attached_file($id);
            $details = self::image_details($id);
            $edit = get_edit_post_link($id);
            echo '<tr><td>' . ($edit ? '<a href="' . esc_url($edit) . '">' . esc_html((string) $id) . '</a>' : esc_html((string) $id)) . '</td>';
            echo '<td><code>' . esc_html($file !== '' ? wp_basename($file) : '—') . '</code></td>';
            echo '<td>' . esc_html($details['type']) . '</td>';
            echo '<td>' . esc_html($details['dimensions']) . '</td>';
            echo '<td>' . esc_html($file !== '' && is_readable($file) ? size_format((int) filesize($file)) : '—') . '</td></tr>';
        }
        echo '</tbody></table>';

        $pages = (int) ceil($total / $per_page);
        if ($pages > 1) {
            $links = paginate_links(array(
                'base' => add_query_arg('paged', '%#%', self::admin_url('similar', array('skipped' => $reason))),
                'format' => '',
                'current' => $page,
                'total' => $pages,
            ));
            echo '<nav class="honeill-pagination">' . wp_kses_post((string) $links) . '</nav>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_retry_skipped');
        echo '<input type="hidden" name="action" value="honeill_mdm_retry_skipped">';
        echo '<input type="hidden" name="reason" value="' . esc_attr($reason) . '">';
        submit_button(__('Retry these images', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
        echo '</form></section>';
    }

    /** Type and pixel dimensions, from the attachment's metadata or, failing that, the file itself. */
    private static function image_details(int $id): array
    {
        $meta = wp_get_attachment_metadata($id);
        $width = isset($meta['width']) ? (int) $meta['width'] : 0;
        $height = isset($meta['height']) ? (int) $meta['height'] : 0;

        if (!$width || !$height) {
            $file = (string) get_attached_file($id);
            $dims = $file !== '' && is_readable($file) ? @getimagesize($file) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable files just show no dimensions
            if (is_array($dims)) {
                $width = (int) $dims[0];
                $height = (int) $dims[1];
            }
        }

        $mime = (string) get_post_mime_type($id);

        return array(
            'width' => $width,
            'height' => $height,
            'dimensions' => $width && $height ? $width . ' × ' . $height : '—',
            'type' => $mime !== '' ? strtoupper((string) preg_replace('#^image/#', '', $mime)) : '—',
        );
    }

    public static function retry_skipped(): void
    {
        self::verify_action('honeill_mdm_retry_skipped');
        global $wpdb;

        $reason = self::post_key('reason');
        if ($reason !== '' && isset(self::skip_reason_labels()[$reason])) {
            // Versions before 0.6 stored "1" instead of a reason.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Clearing this plugin's own bookkeeping meta.
            $wpdb->delete($wpdb->postmeta, array('meta_key' => self::VISUAL_SKIP_META, 'meta_value' => $reason === 'unknown' ? '1' : $reason));
        } else {
            delete_post_meta_by_key(self::VISUAL_SKIP_META);
        }

        wp_safe_redirect(self::admin_url('similar', array('honeill_mdm_notice' => 'skips_cleared')));
        exit;
    }

    /** Forget every visual fingerprint, so the similar scan starts again with the current method. */
    public static function reset_visual(): void
    {
        self::verify_action('honeill_mdm_reset_visual');

        delete_post_meta_by_key(self::VISUAL_META);
        delete_post_meta_by_key(self::VISUAL_INFO_META);
        delete_post_meta_by_key(self::VISUAL_SKIP_META);

        wp_safe_redirect(self::admin_url('similar', array('honeill_mdm_notice' => 'visual_reset')));
        exit;
    }

    private static function render_groups(array $groups, string $mode): void
    {
        if (empty($groups)) {
            echo '<section class="honeill-empty"><p>' . esc_html__('No duplicate groups found. Run the scan above, then come back here.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }

        $total = count($groups);
        $pages = (int) ceil($total / self::GROUPS_PER_PAGE);
        $page = max(1, min($pages, self::get_int('paged') ?: 1));
        $groups = array_slice($groups, ($page - 1) * self::GROUPS_PER_PAGE, self::GROUPS_PER_PAGE, true);

        $first = ($page - 1) * self::GROUPS_PER_PAGE + 1;
        $last = $first + count($groups) - 1;
        echo '<p class="honeill-summary"><strong>';
        /* translators: %d: total number of duplicate groups found. */
        echo esc_html(sprintf(_n('%d group found.', '%d groups found.', $total, 'honeill-media-duplicate-manager'), $total));
        echo '</strong> ';
        /* translators: 1: first group number shown, 2: last group number shown. */
        echo esc_html(sprintf(__('Showing %1$d–%2$d.', 'honeill-media-duplicate-manager'), $first, $last));
        echo '</p>';
        self::render_pagination($mode, $page, $pages);

        self::render_bulk_bar($mode, $total);

        $page_ids = array();
        foreach ($groups as $ids) {
            $page_ids = array_merge($page_ids, $ids);
        }
        update_meta_cache('post', $page_ids);
        _prime_post_caches($page_ids, false, false);
        self::prime_usage_counts($page_ids);

        foreach ($groups as $signature => $ids) {
            $items = self::build_group_items($ids);

            if (count($items) < 2) {
                continue;
            }

            usort($items, array(__CLASS__, 'sort_items_by_keep_priority'));
            $recommended_master = (int) $items[0]['id'];
            $group_ids = implode(',', wp_list_pluck($items, 'id'));
            $heading_id = 'honeill-mdm-group-' . md5((string) $signature);

            echo '<section class="honeill-group" aria-labelledby="' . esc_attr($heading_id) . '" data-signature="' . esc_attr((string) $signature) . '" data-ids="' . esc_attr($group_ids) . '" data-suggested="' . esc_attr((string) $recommended_master) . '">';
            echo '<div class="honeill-group__header"><div>';
            // Every group's heading and checkbox name its suggested master, so each one can be told apart.
            $name = (string) $items[0]['filename'];
            /* translators: %s: file name of the image suggested as master. */
            $heading = sprintf($mode === 'exact' ? __('Exact copies of %s', 'honeill-media-duplicate-manager') : __('Images similar to %s', 'honeill-media-duplicate-manager'), $name);
            /* translators: %s: file name of the image suggested as master. */
            echo '<label class="honeill-group__select"><input type="checkbox" class="honeill-bulk-select"> ' . esc_html__('Select', 'honeill-media-duplicate-manager') . '<span class="screen-reader-text"> ' . esc_html(sprintf(__('the group of %s', 'honeill-media-duplicate-manager'), $name)) . '</span></label>';
            echo '<h2 id="' . esc_attr($heading_id) . '">' . esc_html($heading) . '</h2>';
            echo '<p class="honeill-muted">' . esc_html__('Pick one master to keep. Tick only the copies you want deleted — leave the rest and they stay untouched.', 'honeill-media-duplicate-manager') . '</p>';
            echo '</div>';
            /* translators: %d: number of images in this duplicate group. */
            echo '<span class="honeill-badge">' . esc_html(sprintf(_n('%d image', '%d images', count($items), 'honeill-media-duplicate-manager'), count($items))) . '</span>';
            echo '</div>';

            // Merge form (sent in the background when JavaScript is available).
            echo '<form class="honeill-merge-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::nonce_field('honeill_mdm_merge_duplicates');
            echo '<input type="hidden" name="action" value="honeill_mdm_merge_duplicates">';
            echo '<input type="hidden" name="mode" value="' . esc_attr($mode) . '">';
            echo '<input type="hidden" name="signature" value="' . esc_attr((string) $signature) . '">';

            $master_hash = (string) $items[0]['hash'];
            echo '<div class="honeill-grid">';
            foreach ($items as $item) {
                $item['kind'] = $mode === 'similar' && $item['id'] !== $recommended_master ? self::pair_kind($item, $items[0]) : '';
                self::render_group_card($item, $recommended_master, $mode, $master_hash);
            }
            echo '</div>';

            echo '<div class="honeill-actions">';
            submit_button(self::get_delete_mode() === 'delete' ? __('Delete ticked copies', 'honeill-media-duplicate-manager') : __('Repoint ticked copies', 'honeill-media-duplicate-manager'), 'primary', 'submit', false, array('id' => ''));
            echo '<button type="button" class="button button-link honeill-select-others">' . esc_html__('Tick all other copies', 'honeill-media-duplicate-manager') . '</button>';
            echo '<button type="button" class="button button-link honeill-clear">' . esc_html__('Clear ticks', 'honeill-media-duplicate-manager') . '</button>';
            echo '<p class="honeill-merge-status" role="status"></p>';
            echo '</div>';
            echo '</form>';

            // Dismiss ("keep all") form — separate so it never carries delete selections.
            echo '<form class="honeill-dismiss-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            self::nonce_field('honeill_mdm_dismiss_group');
            echo '<input type="hidden" name="action" value="honeill_mdm_dismiss_group">';
            echo '<input type="hidden" name="mode" value="' . esc_attr($mode) . '">';
            echo '<input type="hidden" name="group_ids" value="' . esc_attr($group_ids) . '">';
            echo '<button type="submit" class="button button-link honeill-dismiss">' . esc_html__('Keep all — these are not duplicates', 'honeill-media-duplicate-manager') . '</button>';
            echo '</form>';

            echo '</section>';
        }

        self::render_pagination($mode, $page, $pages);
        self::render_compare_dialog();
    }

    private static function render_bulk_bar(string $mode, int $total): void
    {
        echo '<div class="honeill-bulk" data-mode="' . esc_attr($mode) . '" data-merge-all-nonce="' . esc_attr(wp_create_nonce('honeill_mdm_merge_all')) . '">';
        echo '<label><input type="checkbox" class="honeill-bulk-all"> ' . esc_html__('Select all groups on this page', 'honeill-media-duplicate-manager') . '</label>';
        if ($mode === 'exact') {
            echo '<button type="button" class="button honeill-bulk-merge">' . esc_html__('Merge selected using suggested masters', 'honeill-media-duplicate-manager') . '</button>';
        }
        echo '<button type="button" class="button honeill-bulk-dismiss">' . esc_html__('Keep all in selected groups', 'honeill-media-duplicate-manager') . '</button>';
        if ($mode === 'exact') {
            /* translators: %d: total number of exact duplicate groups on every page. */
            echo '<button type="button" class="button button-primary honeill-merge-all">' . esc_html(sprintf(_n('Merge all %d group using suggested masters', 'Merge all %d groups using suggested masters', $total, 'honeill-media-duplicate-manager'), $total)) . '</button>';
        }
        echo '<p class="honeill-bulk__status" role="status" aria-live="polite"></p>';
        echo '</div>';
    }

    /** One shared dialog for comparing a copy with the master at a larger size. */
    private static function render_compare_dialog(): void
    {
        echo '<dialog class="honeill-compare" aria-labelledby="honeill-mdm-compare-title">';
        echo '<div class="honeill-compare__header"><h2 id="honeill-mdm-compare-title">' . esc_html__('Compare with the master', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<button type="button" class="button honeill-compare__close">' . esc_html__('Close', 'honeill-media-duplicate-manager') . '</button></div>';
        echo '<div class="honeill-compare__modes" role="group" aria-label="' . esc_attr__('Comparison view', 'honeill-media-duplicate-manager') . '">';
        echo '<button type="button" class="button" data-view="side" aria-pressed="true">' . esc_html__('Side by side', 'honeill-media-duplicate-manager') . '</button>';
        echo '<button type="button" class="button" data-view="overlay" aria-pressed="false">' . esc_html__('Overlay', 'honeill-media-duplicate-manager') . '</button>';
        echo '<label class="honeill-compare__fade" hidden>' . esc_html__('Fade between them', 'honeill-media-duplicate-manager') . ' <input type="range" min="0" max="100" value="50"></label>';
        echo '</div>';
        echo '<div class="honeill-compare__stage" data-view="side">';
        echo '<figure><img class="honeill-compare__master" alt=""><figcaption>' . esc_html__('Master', 'honeill-media-duplicate-manager') . ': <span class="honeill-compare__master-info"></span></figcaption></figure>';
        echo '<figure><img class="honeill-compare__copy" alt=""><figcaption>' . esc_html__('This copy', 'honeill-media-duplicate-manager') . ': <span class="honeill-compare__copy-info"></span></figcaption></figure>';
        echo '</div></dialog>';
    }

    private static function render_pagination(string $tab, int $page, int $pages): void
    {
        if ($pages < 2) {
            return;
        }

        $extra = $tab === 'similar' && self::get_key('kind') !== '' ? array('kind' => self::get_key('kind')) : array();
        $links = paginate_links(array(
            'base' => add_query_arg('paged', '%#%', self::admin_url($tab, $extra)),
            'format' => '',
            'current' => $page,
            'total' => $pages,
            'type' => 'plain',
        ));

        if ($links) {
            echo '<nav class="honeill-pagination" aria-label="' . esc_attr__('Duplicate group pages', 'honeill-media-duplicate-manager') . '">' . wp_kses_post($links) . '</nav>';
        }
    }

    private static function render_group_card(array $item, int $recommended_master, string $mode, string $master_hash): void
    {
        $id = (int) $item['id'];
        $is_master = $id === $recommended_master;
        $info = $item['dimensions'] . ' · ' . $item['type'] . ' · ' . $item['size'];

        echo '<article class="honeill-card' . ($is_master ? ' is-master' : '') . '" data-id="' . esc_attr((string) $id) . '" data-hash="' . esc_attr($item['hash']) . '" data-large="' . esc_url($item['large']) . '" data-info="' . esc_attr($info) . '">';
        echo '<div class="honeill-card__image">' . wp_get_attachment_image($id, 'medium', false, array('loading' => 'lazy')) . '</div>';
        echo '<div class="honeill-card__body">';

        // Screen readers hear which file each control is for; every card's labels are otherwise the same.
        $which = '<span class="screen-reader-text">: ' . esc_html($item['filename']) . ' (' . esc_html__('ID', 'honeill-media-duplicate-manager') . ' ' . esc_html((string) $id) . ')</span>';
        $safe_mode = self::get_delete_mode() !== 'delete';

        // A record whose file is missing can't be the master: every page using it would break.
        echo '<label class="honeill-radio"><input type="radio" name="keep_id" value="' . esc_attr((string) $id) . '"' . checked($is_master, true, false) . disabled(!empty($item['missing']), true, false) . '> ';
        echo '<span class="honeill-radio__text" data-master-label="' . esc_attr__('Master', 'honeill-media-duplicate-manager') . '">' . esc_html__('Set as master', 'honeill-media-duplicate-manager') . '</span>' . $which . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $which is escaped above.

        if (!empty($item['missing'])) {
            $check_label = __('Remove this record (no files are deleted)', 'honeill-media-duplicate-manager');
        } elseif ($safe_mode) {
            $check_label = __('Repoint this copy to the master', 'honeill-media-duplicate-manager');
        } else {
            $check_label = __('Delete this copy', 'honeill-media-duplicate-manager');
        }
        echo '<label class="honeill-check"><input type="checkbox" name="merge_ids[]" value="' . esc_attr((string) $id) . '"' . disabled($is_master, true, false) . '> ';
        echo esc_html($check_label) . $which . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $which is escaped above.

        if (!empty($item['missing'])) {
            echo '<p class="honeill-card__warning">' . esc_html__('File missing on disk. This is a leftover database record: merging moves its references to the master and removes the record only, so no files are deleted.', 'honeill-media-duplicate-manager') . '</p>';
        }

        echo '<dl>';
        echo '<dt>' . esc_html__('ID', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html((string) $id) . '</dd>';
        echo '<dt>' . esc_html__('File', 'honeill-media-duplicate-manager') . '</dt><dd><code>' . esc_html($item['filename']) . '</code></dd>';
        echo '<dt>' . esc_html__('Dimensions', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($item['dimensions']) . '</dd>';
        echo '<dt>' . esc_html__('Type', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($item['type']) . '</dd>';
        echo '<dt>' . esc_html__('Size', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($item['size']) . '</dd>';
        echo '<dt>' . esc_html__('Uploaded', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($item['date']) . '</dd>';
        /* translators: %d: number of places this image is used. */
        $usage_text = sprintf(_n('%d place', '%d places', $item['usage'], 'honeill-media-duplicate-manager'), $item['usage']);
        echo '<dt>' . esc_html__('Used in', 'honeill-media-duplicate-manager') . '</dt><dd>' . esc_html($usage_text) . '</dd>';
        echo '<dt>' . esc_html__('Match', 'honeill-media-duplicate-manager') . '</dt><dd class="honeill-card__match">' . esc_html(self::match_label($mode, $is_master, $item['hash'], $master_hash)) . '</dd>';
        echo '</dl>';

        if (!empty($item['kind']) && $item['kind'] !== 'other') {
            echo '<p class="honeill-kind">' . esc_html($item['kind'] === 'format' ? __('Same image, different format', 'honeill-media-duplicate-manager') : __('Same image, different size', 'honeill-media-duplicate-manager')) . '</p>';
        }

        echo '<p class="honeill-card__links">';
        echo '<button type="button" class="button button-small honeill-compare-open"' . ($is_master ? ' hidden' : '') . '>' . esc_html__('Compare with master', 'honeill-media-duplicate-manager') . '</button> ';
        $edit = get_edit_post_link($id);
        if ($edit) {
            echo '<a href="' . esc_url($edit) . '" target="_blank" rel="noopener">' . esc_html__('Edit attachment', 'honeill-media-duplicate-manager') . '<span class="screen-reader-text"> ' . esc_html__('(opens in a new tab)', 'honeill-media-duplicate-manager') . '</span></a>';
        }
        echo '</p></div></article>';
    }

    private static function match_label(string $mode, bool $is_master, string $hash, string $master_hash): string
    {
        if ($is_master) {
            return __('Master', 'honeill-media-duplicate-manager');
        }
        if ($mode === 'exact') {
            return __('Identical file', 'honeill-media-duplicate-manager');
        }
        if ($hash === '' || $master_hash === '') {
            return '—';
        }
        /* translators: %d: visual similarity to the master, as a percentage. */
        return sprintf(__('%d%% similar', 'honeill-media-duplicate-manager'), self::similarity_percent($hash, $master_hash));
    }

    /**
     * How a copy relates to the master: the same picture saved in another format, the same picture at
     * another size, or just similar. "Same picture" means a near-identical fingerprint and the same shape.
     *
     * @param array{type:string,width:int,height:int,hash:string} $copy
     * @param array{type:string,width:int,height:int,hash:string} $master
     */
    private static function pair_kind(array $copy, array $master): string
    {
        if ($copy['hash'] === '' || $master['hash'] === '' || !$copy['height'] || !$master['height']) {
            return 'other';
        }
        $ratio_a = $copy['width'] / $copy['height'];
        $ratio_b = $master['width'] / $master['height'];
        if (self::hamming_distance($copy['hash'], $master['hash']) > self::SAME_PICTURE_DISTANCE || abs($ratio_a - $ratio_b) > max($ratio_a, $ratio_b) * 0.02) {
            return 'other';
        }
        if ($copy['type'] !== $master['type']) {
            return 'format';
        }
        if ($copy['width'] !== $master['width'] || $copy['height'] !== $master['height']) {
            return 'size';
        }
        return 'other';
    }

    /**
     * The kind of a whole group, judged against its first image: "format" or "size" when every other
     * image is that, otherwise "other".
     *
     * @param int[] $ids
     */
    private static function group_kind(array $ids): string
    {
        static $memo = array();
        $key = implode(',', $ids);
        if (isset($memo[$key])) {
            return $memo[$key];
        }

        $items = array();
        foreach ($ids as $id) {
            $details = self::image_details($id);
            $items[] = array('type' => $details['type'], 'width' => $details['width'], 'height' => $details['height'], 'hash' => (string) get_post_meta($id, self::VISUAL_META, true));
        }

        $kinds = array();
        for ($i = 1, $n = count($items); $i < $n; $i++) {
            $kinds[self::pair_kind($items[$i], $items[0])] = true;
        }

        return $memo[$key] = count($kinds) === 1 ? (string) key($kinds) : 'other';
    }

    /** @param array<string,int[]> $groups */
    private static function render_kind_filter(array $groups, string $active): void
    {
        if (empty($groups)) {
            return;
        }

        // One query loads the metadata of every image in every group.
        $all_ids = array();
        foreach ($groups as $ids) {
            $all_ids = array_merge($all_ids, $ids);
        }
        update_postmeta_cache(array_unique($all_ids));
        _prime_post_caches(array_unique($all_ids), false, false);

        $counts = array('all' => count($groups), 'format' => 0, 'size' => 0, 'other' => 0);
        foreach ($groups as $ids) {
            $counts[self::group_kind($ids)]++;
        }

        $labels = array(
            'all' => __('All', 'honeill-media-duplicate-manager'),
            'format' => __('Same image, different format', 'honeill-media-duplicate-manager'),
            'size' => __('Same image, different size', 'honeill-media-duplicate-manager'),
            'other' => __('Other similar images', 'honeill-media-duplicate-manager'),
        );

        echo '<ul class="subsubsub honeill-kinds">';
        $links = array();
        foreach ($labels as $kind => $label) {
            $url = $kind === 'all' ? self::admin_url('similar') : self::admin_url('similar', array('kind' => $kind));
            $links[] = '<li><a href="' . esc_url($url) . '"' . ($kind === $active ? ' class="current" aria-current="page"' : '') . '>' . esc_html($label) . ' <span class="count">(' . esc_html(number_format_i18n($counts[$kind])) . ')</span></a>';
        }
        echo wp_kses_post(implode(' |</li>', $links)) . '</li></ul><div class="clear"></div>';
    }

    /** Share of the 64 fingerprint bits two images have in common. */
    private static function similarity_percent(string $hash_a, string $hash_b): int
    {
        return (int) round((64 - min(64, self::hamming_distance($hash_a, $hash_b))) / 64 * 100);
    }

    /* ---------------------------------------------------------------------
     * Scanning
     * ------------------------------------------------------------------- */

    public static function scan_exact(): void
    {
        self::verify_action('honeill_mdm_scan_exact');
        self::exact_step(self::SCAN_TIME_BUDGET);
        self::redirect_after_scan('exact', self::SHA_META, '');
    }

    /**
     * One time-boxed slice of the exact scan. Reading every byte of every image is what makes exact
     * scans slow, and a file can only be a byte-for-byte copy of another file of exactly the same
     * size, so: record every file's size (a cheap stat), hash only files that share a size, and mark
     * the rest as checked. A file marked unique is hashed later if a same-sized file arrives.
     *
     * @return int Images finished in this slice.
     */
    private static function exact_step(float $budget): int
    {
        $deadline = microtime(true) + $budget;
        $finished = 0;
        $hashed = 0;

        while (microtime(true) < $deadline) {
            $ids = self::get_unscanned_image_ids(self::FSIZE_META, 500);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $file = (string) get_attached_file($id);
                update_post_meta($id, self::FSIZE_META, $file !== '' && is_readable($file) ? (int) filesize($file) : 0);
            }
        }

        while (microtime(true) < $deadline) {
            $ids = self::get_same_size_unhashed_ids(200);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $file = (string) get_attached_file($id);
                $hash = $file !== '' && is_readable($file) ? (string) hash_file('sha256', $file) : '';
                if ($hash === '') {
                    update_post_meta($id, self::FSIZE_META, 0); // unreadable: never picked again
                }
                update_post_meta($id, self::SHA_META, $hash);
                $hashed++;
                $finished++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }

        // Every size is known and every shared size hashed: what's left has a size no other file has.
        while (microtime(true) < $deadline && !self::get_unscanned_image_ids(self::FSIZE_META, 1) && !self::get_same_size_unhashed_ids(1)) {
            $ids = self::get_unscanned_image_ids(self::SHA_META, 500);
            if (!$ids) {
                break;
            }
            foreach ($ids as $id) {
                update_post_meta($id, self::SHA_META, '');
                $finished++;
            }
        }

        Honeill_Media_Duplicate_Manager_Logger::info('scan_exact', __('Exact-duplicate scan batch finished.', 'honeill-media-duplicate-manager'), array('finished' => $finished, 'hashed' => $hashed, 'seconds' => $budget));
        return $finished;
    }

    /**
     * Images whose file size matches another image's and that have no hash yet (or were marked
     * unique before the other file arrived).
     *
     * @return int[]
     */
    private static function get_same_size_unhashed_ids(int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live scan state; fixed SQL with prepared values.
        return array_map('absint', $wpdb->get_col($wpdb->prepare(
            "SELECT f.post_id FROM {$wpdb->postmeta} f
            INNER JOIN {$wpdb->posts} p ON p.ID = f.post_id AND p.post_type = 'attachment' AND p.post_status = 'inherit'
            INNER JOIN (
                SELECT meta_value FROM {$wpdb->postmeta}
                WHERE meta_key = %s AND meta_value NOT IN ('', '0')
                GROUP BY meta_value HAVING COUNT(*) > 1
            ) shared ON shared.meta_value = f.meta_value
            LEFT JOIN {$wpdb->postmeta} h ON h.post_id = f.post_id AND h.meta_key = %s
            WHERE f.meta_key = %s AND (h.meta_id IS NULL OR h.meta_value = '')
            ORDER BY f.post_id ASC LIMIT %d",
            self::FSIZE_META,
            self::SHA_META,
            self::FSIZE_META,
            $limit
        )));
    }

    public static function scan_visual(): void
    {
        self::verify_action('honeill_mdm_scan_visual');
        self::visual_step(self::SCAN_TIME_BUDGET);
        self::redirect_after_scan('similar', self::VISUAL_META, self::VISUAL_SKIP_META);
    }

    /** One time-boxed slice of the similar-image scan. @return int Images finished. */
    private static function visual_step(float $budget): int
    {
        $deadline = microtime(true) + $budget;
        $fingerprinted = 0;
        $skips = array();

        while (microtime(true) < $deadline) {
            $ids = self::get_unscanned_image_ids(self::VISUAL_META, self::get_batch_size(), self::VISUAL_SKIP_META);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $attachment_id) {
                // Mark skipped BEFORE decoding: if an oversized or corrupt image kills the request,
                // the next batch moves past it instead of retrying it forever (and it is reported as
                // having run out of memory).
                update_post_meta($attachment_id, self::VISUAL_SKIP_META, 'memory');

                $reason = '';
                $file = self::visual_source_file($attachment_id, $reason);
                $fingerprint = $file !== '' ? self::create_visual_fingerprint($file, $reason) : null;

                if ($fingerprint) {
                    update_post_meta($attachment_id, self::VISUAL_META, $fingerprint['hash']);
                    update_post_meta($attachment_id, self::VISUAL_INFO_META, $fingerprint['info']);
                    delete_post_meta($attachment_id, self::VISUAL_SKIP_META);
                    $fingerprinted++;
                } else {
                    $reason = $reason !== '' ? $reason : 'corrupt';
                    update_post_meta($attachment_id, self::VISUAL_SKIP_META, $reason);
                    $skips[$reason] = ($skips[$reason] ?? 0) + 1;
                    Honeill_Media_Duplicate_Manager_Logger::debug('visual_skip', 'An image couldn\'t be fingerprinted.', array('attachment' => $attachment_id, 'reason' => $reason));
                }

                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }

        $level = $skips ? Honeill_Media_Duplicate_Manager_Logger::WARNING : Honeill_Media_Duplicate_Manager_Logger::INFO;
        Honeill_Media_Duplicate_Manager_Logger::log($level, 'scan_similar', $skips ? __('Similar-image scan batch finished; some images were skipped (see the Similar Images tab for which and why).', 'honeill-media-duplicate-manager') : __('Similar-image scan batch finished.', 'honeill-media-duplicate-manager'), array('fingerprinted' => $fingerprinted, 'skipped' => $skips, 'seconds' => $budget));

        return $fingerprinted + array_sum($skips);
    }

    private static function redirect_after_scan(string $tab, string $done_meta, string $skip_meta): void
    {
        $total = self::count_image_attachments();
        $done = self::count_meta_rows($done_meta);
        $skipped = $skip_meta ? self::count_meta_rows($skip_meta) : 0;
        $remaining = max(0, $total - $done - $skipped);

        $auto = self::post_flag('scan_all');
        $args = array();

        if ($remaining <= 0) {
            $args['honeill_mdm_notice'] = 'scan_complete';
        } else {
            $args['honeill_mdm_notice'] = $tab === 'similar' ? 'visual_batch' : 'exact_batch';
            if ($auto) {
                $args['honeill_mdm_auto'] = 1;
            }
        }

        wp_safe_redirect(self::admin_url($tab, $args));
        exit;
    }

    /* ---------------------------------------------------------------------
     * Settings actions
     * ------------------------------------------------------------------- */

    public static function save_settings(): void
    {
        self::verify_action('honeill_mdm_save_settings');

        $distance = self::post_int('visual_distance', self::DEFAULT_VISUAL_DISTANCE);
        update_option(self::OPT_DISTANCE, max(1, min(20, $distance)));

        $batch = self::post_int('batch_size', self::DEFAULT_BATCH_SIZE);
        update_option(self::OPT_BATCH, max(10, min(300, $batch)));

        $delete_mode = self::post_key('delete_mode') === 'repoint' ? 'repoint' : 'delete';
        update_option(self::OPT_DELETE_MODE, $delete_mode);

        update_option(self::OPT_DEEP_USAGE, self::post_flag('deep_usage') ? 1 : 0);

        wp_safe_redirect(self::admin_url('settings', array('honeill_mdm_notice' => 'settings_saved')));
        exit;
    }

    public static function reset_ignored(): void
    {
        self::verify_action('honeill_mdm_reset_ignored');
        delete_option(self::OPT_IGNORED);
        delete_option(self::OPT_DISMISSED);
        wp_safe_redirect(self::admin_url('settings', array('honeill_mdm_notice' => 'ignored_reset')));
        exit;
    }

    public static function dismiss_group(): void
    {
        self::verify_action('honeill_mdm_dismiss_group');

        $tab = self::post_key('mode', 'exact') === 'similar' ? 'similar' : 'exact';
        self::dismiss_ids(self::parse_id_list(self::post_text('group_ids')));

        wp_safe_redirect(self::admin_url($tab, array('honeill_mdm_notice' => 'group_dismissed')));
        exit;
    }

    /**
     * Remember that these images are not duplicates of each other. The group stays hidden through
     * re-scans, and only comes back if a new image joins it.
     *
     * @param int[] $ids
     */
    private static function dismiss_ids(array $ids): bool
    {
        $ids = array_values(array_filter($ids, static function (int $id): bool {
            return get_post_type($id) === 'attachment';
        }));
        if (count($ids) < 2) {
            return false;
        }
        sort($ids, SORT_NUMERIC);

        $sets = self::get_dismissed_sets();
        $sets[] = $ids;
        update_option(self::OPT_DISMISSED, $sets, false);

        return true;
    }

    /** @return int[][] */
    private static function get_dismissed_sets(): array
    {
        $sets = get_option(self::OPT_DISMISSED, array());
        return is_array($sets) ? array_values(array_filter($sets, 'is_array')) : array();
    }

    /**
     * True when every image in the group was marked "not duplicates" together.
     *
     * @param int[] $ids
     * @param int[][] $sets
     */
    private static function is_dismissed(array $ids, array $sets): bool
    {
        foreach ($sets as $set) {
            if (!array_diff($ids, array_map('intval', $set))) {
                return true;
            }
        }
        return false;
    }

    /** @return int[] */
    private static function parse_id_list(string $list): array
    {
        return array_values(array_unique(array_filter(array_map('absint', explode(',', $list)))));
    }

    /* ---------------------------------------------------------------------
     * Background (AJAX) actions
     * ------------------------------------------------------------------- */

    private static function verify_ajax(string $action): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('You do not have permission to do this.', 'honeill-media-duplicate-manager')), 403);
        }
        if (!check_ajax_referer($action, '_wpnonce', false)) {
            wp_send_json_error(array('message' => __('This page has expired. Reload it and try again.', 'honeill-media-duplicate-manager')), 403);
        }
    }

    /** Merge one group without reloading the page. */
    public static function ajax_merge(): void
    {
        self::verify_ajax('honeill_mdm_merge_duplicates');

        $mode = self::post_key('mode', 'exact') === 'similar' ? 'similar' : 'exact';
        $merge_ids = self::post_int_array('merge_ids');
        if (empty($merge_ids)) {
            wp_send_json_error(array('message' => __('Nothing was selected to delete.', 'honeill-media-duplicate-manager')));
        }

        $result = self::with_so_far(self::merge_group($mode, self::post_int('keep_id'), $merge_ids, microtime(true) + self::MERGE_TIME_BUDGET, self::post_flag('continue')));
        $message = self::merge_result_message(self::get_delete_mode(), $result['done'], $result['refs'], $result['skipped'], $result['freed']);

        wp_send_json_success(array('result' => $result, 'remaining' => $result['remaining'], 'type' => $message['type'], 'message' => $message['text']));
    }

    /**
     * A merge that ran over several requests reports its totals once: add what the earlier requests did.
     *
     * @param array{done:int,refs:int,skipped:array<string,int>,freed:int,remaining:int[]} $result
     * @return array{done:int,refs:int,skipped:array<string,int>,freed:int,remaining:int[],skipped_code:string}
     */
    private static function with_so_far(array $result): array
    {
        $result['done'] += self::post_int('so_far_done');
        $result['refs'] += self::post_int('so_far_refs');
        $result['freed'] += self::post_int('so_far_freed');
        foreach (self::decode_skipped(self::post_key('so_far_skipped')) as $reason => $n) {
            $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + $n;
        }
        $result['skipped_code'] = self::encode_skipped($result['skipped']);
        return $result;
    }

    /** "Keep all" for one group without reloading the page. */
    public static function ajax_dismiss(): void
    {
        self::verify_ajax('honeill_mdm_dismiss_group');

        if (!self::dismiss_ids(self::parse_id_list(self::post_text('group_ids')))) {
            wp_send_json_error(array('message' => __('That group no longer exists. Reload the page.', 'honeill-media-duplicate-manager')));
        }
        wp_send_json_success(array('message' => __('Group marked as "not duplicates".', 'honeill-media-duplicate-manager')));
    }

    /**
     * Merge the next exact group using its suggested master, deleting every other copy. The page calls
     * this repeatedly until nothing is left, so each request stays short on big libraries. It sends back
     * every group it has already handled, so a group that couldn't be fully merged (or safe mode, where
     * the copies stay) is never picked twice.
     */
    public static function ajax_merge_all(): void
    {
        self::verify_ajax('honeill_mdm_merge_all');

        $skip = array_flip(array_map('sanitize_text_field', (array) self::post_text_array('skip')));
        $groups = array_diff_key(self::get_exact_duplicate_groups(), $skip);
        $deadline = microtime(true) + self::MERGE_TIME_BUDGET;

        // A big group that didn't finish in the last request carries on where it stopped.
        $resume_keep = self::post_int('resume_keep');
        $resume_ids = self::post_int_array('resume_ids');
        $resume_signature = self::post_text('resume_signature');
        if ($resume_keep && $resume_ids && $resume_signature !== '') {
            self::send_merge_all_step($resume_signature, $resume_keep, self::with_so_far(self::merge_group('exact', $resume_keep, $resume_ids, $deadline, true)), count($groups));
        }

        foreach ($groups as $signature => $ids) {
            update_meta_cache('post', $ids);
            self::prime_usage_counts($ids);
            $items = self::build_group_items($ids);
            if (count($items) < 2) {
                $skip[$signature] = true;
                continue;
            }
            usort($items, array(__CLASS__, 'sort_items_by_keep_priority'));
            $keep_id = (int) $items[0]['id'];
            $merge_ids = array_slice(wp_list_pluck($items, 'id'), 1);

            self::send_merge_all_step((string) $signature, $keep_id, self::with_so_far(self::merge_group('exact', $keep_id, $merge_ids, $deadline)), count($groups));
        }

        wp_send_json_success(array('finished' => true, 'remaining' => 0));
    }

    /** One "merge all" step's answer; "resume" asks the page to send the rest of an unfinished group back. */
    private static function send_merge_all_step(string $signature, int $keep_id, array $result, int $groups_left): void
    {
        $message = self::merge_result_message(self::get_delete_mode(), $result['done'], $result['refs'], $result['skipped'], $result['freed']);
        $resume = null;
        if (!empty($result['remaining'])) {
            $resume = array('signature' => $signature, 'keep' => $keep_id, 'ids' => $result['remaining']);
        }

        wp_send_json_success(array(
            'finished' => false,
            'signature' => $signature,
            'result' => $result,
            'resume' => $resume,
            'type' => $message['type'],
            'message' => $message['text'],
            'remaining' => max(0, $groups_left - ($resume ? 0 : 1)),
        ));
    }

    /* ---------------------------------------------------------------------
     * Merge / delete
     * ------------------------------------------------------------------- */

    public static function merge_duplicates(): void
    {
        self::verify_action('honeill_mdm_merge_duplicates');

        $mode = self::post_key('mode', 'exact');
        $tab = $mode === 'similar' ? 'similar' : 'exact';

        $keep_id = self::post_int('keep_id');
        $merge_ids = self::post_int_array('merge_ids');
        $merge_ids = array_values(array_filter(array_unique($merge_ids)));
        $merge_ids = array_values(array_diff($merge_ids, array($keep_id)));

        if (empty($merge_ids)) {
            wp_safe_redirect(self::admin_url($tab, array('honeill_mdm_notice' => 'nothing_selected')));
            exit;
        }

        $result = self::merge_group($mode, $keep_id, $merge_ids, microtime(true) + self::SCAN_TIME_BUDGET);
        if ($result['remaining']) {
            $result['skipped']['later'] = count($result['remaining']);
        }

        wp_safe_redirect(self::admin_url($tab, array(
            'honeill_mdm_notice' => self::get_delete_mode() === 'delete' ? 'merged' : 'repointed',
            'honeill_mdm_count' => $result['done'],
            'honeill_mdm_refs' => $result['refs'],
            'honeill_mdm_skipped' => self::encode_skipped($result['skipped']),
            'honeill_mdm_freed' => $result['freed'],
        )));
        exit;
    }

    /**
     * Merge $merge_ids into $keep_id: repoint every reference, then delete (or, in safe mode, keep) each copy.
     * Copies whose file is missing on disk are leftover database records: their references move to the
     * master and the record is removed without touching any file, because its paths may be the master's.
     *
     * With a deadline, copies not reached in time are returned in "remaining" so the next request can carry
     * on; $continuing adds that request's changes to the same undo record.
     *
     * @param int[] $merge_ids
     * @return array{done:int,refs:int,skipped:array<string,int>,freed:int,remaining:int[]}
     */
    private static function merge_group(string $mode, int $keep_id, array $merge_ids, float $deadline = 0.0, bool $continuing = false): array
    {
        $result = array('done' => 0, 'refs' => 0, 'skipped' => array(), 'freed' => 0, 'remaining' => array());
        $skip = static function (string $reason, int $n = 1) use (&$result): void {
            $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + $n;
        };

        $merge_ids = array_values(array_diff(array_filter(array_unique(array_map('absint', $merge_ids))), array($keep_id)));

        $keep_file = $keep_id ? (string) get_attached_file($keep_id) : '';
        if (!$keep_id || get_post_type($keep_id) !== 'attachment' || $keep_file === '' || !is_readable($keep_file)) {
            // Never move references to an image whose file is gone: every page using it would break.
            $skip('nomaster', count($merge_ids));
            return $result;
        }

        // Server-side validation: only touch attachments that really belong to this group.
        $in_group = self::filter_same_group($mode, $keep_id, $merge_ids);
        if (count($in_group) < count($merge_ids)) {
            $skip('notingroup', count($merge_ids) - count($in_group));
        }

        $delete_mode = self::get_delete_mode();
        $merged = array();
        $touched = array();
        self::$journal = array();

        foreach ($in_group as $index => $old_id) {
            if ($deadline > 0 && $touched && microtime(true) >= $deadline) {
                $result['remaining'] = array_values(array_slice($in_group, $index));
                break;
            }
            if (get_post_type($old_id) !== 'attachment') {
                $skip('notattachment');
                continue;
            }

            $old_file = (string) get_attached_file($old_id);
            $orphan = $old_file === '' || !file_exists($old_file);

            // Stored hashes can be stale (a file replaced since the scan). Exact groups are only
            // merged when the files on disk are still byte-for-byte identical right now.
            if (!$orphan && $mode !== 'similar' && !self::files_still_identical($keep_id, $keep_file, $old_id, $old_file)) {
                $skip('changed');
                continue;
            }

            $touched[] = $old_id;
            self::carry_details($old_id, $keep_id);
            $result['refs'] += self::replace_attachment_references($old_id, $keep_id);
            $result['refs'] += self::update_yoast_indexables($old_id, $keep_id);

            // Something the merge couldn't rewrite may still show this copy (for example an ACF field while
            // ACF is switched off, or another plugin's custom field). Keep it rather than break that page.
            $left = $delete_mode === 'delete' ? self::still_used($old_id) : 0;
            if ($left > 0) {
                update_post_meta($old_id, self::USAGE_META, $left);
                delete_transient('honeill_mdm_usage_' . $old_id);
                $skip('stillused');
                continue;
            }

            if ($delete_mode === 'delete') {
                // Two attachment records can point at the very same file (e.g. after an import), and an
                // orphan record's generated sizes may be the master's files. Detach the record first so
                // deleting it can never remove the master's file or its sizes.
                $same_file = $old_file !== '' && $keep_file !== '' && wp_normalize_path($old_file) === wp_normalize_path($keep_file);
                $files = array();
                if ($orphan || $same_file) {
                    self::detach_files($old_id);
                } else {
                    self::release_shared_files($old_id);
                    $files = self::attachment_files($old_id);
                }
                $before = self::bytes_of($files);
                self::remove_attachment($old_id);
                $result['freed'] += $before - self::bytes_of($files);
            }

            delete_transient('honeill_mdm_usage_' . $old_id);
            $result['done']++;
            $merged[] = $old_id;
        }

        self::save_undo($keep_id, $merged, $mode, $touched, $continuing);
        self::flush_elementor_css();

        // Kept image usage changed — drop its cached count.
        delete_transient('honeill_mdm_usage_' . $keep_id);
        delete_post_meta($keep_id, self::USAGE_META);
        if ($result['skipped']) {
            Honeill_Media_Duplicate_Manager_Logger::warning('merge_skipped', __('Some images in a group weren\'t merged. The reasons are below; re-scan and try again.', 'honeill-media-duplicate-manager'), array('kept' => $keep_id, 'skipped' => $result['skipped'], 'mode' => $mode));
        }
        if ($merged) {
            Honeill_Media_Duplicate_Manager_Logger::debug('merged', 'Group merged.', array('kept' => $keep_id, 'merged' => $merged, 'references' => $result['refs'], 'mode' => $mode, 'delete_mode' => $delete_mode));
            /**
             * Fires after duplicates are merged into $keep_id. $merged_ids no longer have their own
             * references (and are deleted when the delete mode is "delete").
             */
            do_action('honeill_media_duplicate_manager_merged', $keep_id, $merged, $result['refs']);
        }
        self::add_space_freed($result['freed'], $delete_mode === 'delete' ? 'merge' : 'repoint', $result['done'], $continuing);

        return $result;
    }

    /**
     * Keep the copy's alt text, caption and description when the master has none, so pages that showed
     * the copy don't lose them.
     */
    private static function carry_details(int $old_id, int $keep_id): void
    {
        global $wpdb;

        $old_alt = (string) get_post_meta($old_id, '_wp_attachment_image_alt', true);
        if ($old_alt !== '' && (string) get_post_meta($keep_id, '_wp_attachment_image_alt', true) === '') {
            if (is_array(self::$journal)) {
                self::$journal[] = array('alt', $keep_id);
            }
            update_post_meta($keep_id, '_wp_attachment_image_alt', $old_alt);
        }

        $old = get_post($old_id);
        $keep = get_post($keep_id);
        if (!$old || !$keep) {
            return;
        }
        $fields = array();
        foreach (array('post_excerpt', 'post_content') as $field) {
            if ((string) $keep->{$field} === '' && (string) $old->{$field} !== '') {
                $fields[$field] = (string) $old->{$field};
            }
        }
        if ($fields) {
            if (is_array(self::$journal)) {
                self::$journal[] = array('fields', $keep_id, array_keys($fields));
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the attachment's own caption/description; cache cleared below.
            $wpdb->update($wpdb->posts, $fields, array('ID' => $keep_id));
            clean_post_cache($keep_id);
        }
    }

    /**
     * Save what the merge just changed, so it can be undone. A merge that deleted files for good can't be.
     * A merge carried on over several requests ($continuing) stays one record, undone in one go.
     */
    private static function save_undo(int $keep_id, array $merged, string $mode, array $from = array(), bool $continuing = false): void
    {
        $journal = self::$journal;
        self::$journal = null;
        if (!is_array($journal) || !$journal) {
            return;
        }

        $records = get_option(self::OPT_UNDO, array());
        $records = is_array($records) ? $records : array();

        $deleted = array();
        foreach ($journal as $entry) {
            if ($entry[0] === 'deleted') {
                $deleted[] = (int) $entry[1];
            }
        }
        if ($deleted) {
            // Images deleted for good can't come back, so no earlier merge that moved them can be undone either.
            $records = array_values(array_filter($records, static function ($record) use ($deleted): bool {
                $ids = array_merge(array((int) ($record['keep'] ?? 0)), array_map('intval', (array) ($record['from'] ?? array())), array_map('intval', (array) ($record['merged'] ?? array())));
                return !array_intersect($ids, $deleted);
            }));
            update_option(self::OPT_UNDO, $records, false);
            return;
        }

        $from = array_values(array_map('intval', $from ?: $merged));
        $last = $records ? $records[count($records) - 1] : null;
        if ($continuing && is_array($last) && (int) ($last['keep'] ?? 0) === $keep_id && ($last['mode'] ?? '') === $mode) {
            $last['time'] = time();
            $last['merged'] = array_values(array_unique(array_merge(array_map('intval', (array) $last['merged']), $merged)));
            $last['from'] = array_values(array_unique(array_merge(array_map('intval', (array) ($last['from'] ?? array())), $from)));
            $last['entries'] = array_merge((array) $last['entries'], $journal);
            $records[count($records) - 1] = $last;
        } else {
            $records[] = array('time' => time(), 'user' => get_current_user_id(), 'keep' => $keep_id, 'merged' => $merged, 'from' => $from, 'mode' => $mode, 'entries' => $journal);
        }
        $records = array_slice($records, -self::UNDO_SIZE);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- measuring the stored size only.
        while ($records && strlen(serialize($records)) > self::UNDO_MAX_BYTES) {
            array_shift($records);
        }
        update_option(self::OPT_UNDO, $records, false);
    }

    /** @return array{time:int,keep:int,merged:int[]}|null The merge that "Undo" would reverse. */
    private static function last_undo(): ?array
    {
        $records = get_option(self::OPT_UNDO, array());
        return is_array($records) && $records ? end($records) : null;
    }

    /**
     * Undo the newest merge: put back every reference it moved (unless that place has been edited since),
     * restore the copies from the bin, and take back any alt text, caption or description it carried over.
     */
    public static function undo_merge(): void
    {
        self::verify_action('honeill_mdm_undo_merge');
        global $wpdb;

        $records = get_option(self::OPT_UNDO, array());
        $record = is_array($records) && $records ? array_pop($records) : null;
        update_option(self::OPT_UNDO, is_array($records) ? $records : array(), false);
        if (!is_array($record) || empty($record['entries'])) {
            self::flash('warning', __('There is no merge to undo.', 'honeill-media-duplicate-manager'));
            wp_safe_redirect(self::admin_url('overview', array('honeill_mdm_notice' => 'message')));
            exit;
        }
        // Every image involved must still exist (in the library or the bin), or putting references back would break pages.
        foreach (array_merge(array((int) $record['keep']), array_map('intval', (array) ($record['from'] ?? array(0)))) as $id) {
            if (get_post_type($id) !== 'attachment') {
                self::flash('error', __('That merge can\'t be undone because one of its images has since been deleted. Nothing was changed.', 'honeill-media-duplicate-manager'));
                wp_safe_redirect(self::admin_url('overview', array('honeill_mdm_notice' => 'message')));
                exit;
            }
        }

        $restored = 0;
        $changed_since = 0;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- tables and columns come from the plugin's own allowlist, re-checked below; values are prepared.
        foreach (array_reverse($record['entries']) as $e) {
            switch ($e[0]) {
                case 'post':
                    $now = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $e[1]));
                    if ($now !== null && md5((string) $now) === $e[3]) {
                        $wpdb->update($wpdb->posts, array('post_content' => $e[2]), array('ID' => $e[1]));
                        clean_post_cache($e[1]);
                        $restored++;
                    } else {
                        $changed_since++;
                    }
                    break;
                case 'meta':
                    list(, $table, $id_column, $value_column, $row_id, $owner_id, $key, $old, $new_hash) = $e;
                    $owner_column = '';
                    foreach (self::meta_tables() as $t) {
                        if ($t[0] === $table && $t[1] === $id_column && $t[3] === $value_column) {
                            $owner_column = $t[4];
                        }
                    }
                    if (!self::is_allowed_meta_table($table, $id_column, $table === $wpdb->options ? 'option_name' : 'meta_key', $value_column, $owner_column)) {
                        break;
                    }
                    $now = $wpdb->get_var($wpdb->prepare("SELECT {$value_column} FROM {$table} WHERE {$id_column} = %d", $row_id));
                    if ($now !== null && md5((string) $now) === $new_hash) {
                        $wpdb->update($table, array($value_column => $old), array($id_column => $row_id));
                        self::invalidate_meta_cache($table, $owner_id, (string) $key);
                        self::note_elementor_change($table, (string) $key, $owner_id ? (int) $owner_id : null);
                        $restored++;
                    } else {
                        $changed_since++;
                    }
                    break;
                case 'yoast':
                    $table = $wpdb->prefix . 'yoast_indexable';
                    $columns = array_intersect(array_keys((array) $e[2]), array('open_graph_image', 'open_graph_image_id', 'open_graph_image_meta', 'twitter_image', 'twitter_image_id'));
                    if ($columns) {
                        $wpdb->update($table, array_intersect_key((array) $e[2], array_flip($columns)), array('id' => (int) $e[1]));
                        $restored++;
                    }
                    break;
                case 'alt':
                    delete_post_meta($e[1], '_wp_attachment_image_alt');
                    break;
                case 'fields':
                    $wpdb->update($wpdb->posts, array_fill_keys(array_intersect((array) $e[2], array('post_excerpt', 'post_content')), ''), array('ID' => (int) $e[1]));
                    clean_post_cache((int) $e[1]);
                    break;
                case 'trash':
                    wp_untrash_post((int) $e[1]);
                    break;
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        self::flush_elementor_css();
        foreach (array_merge(array((int) $record['keep']), array_map('intval', (array) $record['merged'])) as $id) {
            delete_transient('honeill_mdm_usage_' . $id);
            delete_post_meta($id, self::USAGE_META);
        }
        Honeill_Media_Duplicate_Manager_Logger::info('merge_undone', 'Merge undone.', array('kept' => (int) $record['keep'], 'merged' => $record['merged'], 'restored' => $restored, 'changed_since' => $changed_since));

        /* translators: %d: number of places put back. */
        $text = sprintf(_n('Merge undone: %d place was put back.', 'Merge undone: %d places were put back.', $restored, 'honeill-media-duplicate-manager'), $restored);
        if ($changed_since > 0) {
            /* translators: %d: number of places left as they are. */
            $text .= ' ' . sprintf(_n('%d place was edited after the merge, so it was left as it is.', '%d places were edited after the merge, so they were left as they are.', $changed_since, 'honeill-media-duplicate-manager'), $changed_since);
        }
        $text .= ' ' . __('Run the scans again to see the restored copies in their groups.', 'honeill-media-duplicate-manager');
        self::flash($changed_since ? 'warning' : 'success', $text);
        wp_safe_redirect(self::admin_url('overview', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    /** A one-off message shown on the next page load. */
    private static function flash(string $type, string $text): void
    {
        set_transient('honeill_mdm_message_' . get_current_user_id(), array('type' => $type, 'text' => $text), MINUTE_IN_SECONDS * 5);
    }

    /** "Undo the last merge" button, shown while there is a merge that can be undone. */
    private static function render_undo_panel(): void
    {
        $last = self::last_undo();
        if (!$last) {
            return;
        }
        $file = wp_basename((string) get_attached_file((int) $last['keep']));
        echo '<div class="notice notice-info honeill-undo"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><p>';
        self::nonce_field('honeill_mdm_undo_merge');
        echo '<input type="hidden" name="action" value="honeill_mdm_undo_merge">';
        $name = $file !== '' ? $file : '#' . (int) $last['keep'];
        $copies = count((array) $last['merged']);
        if ($copies > 0) {
            /* translators: 1: number of copies, 2: file name of the image kept, 3: how long ago. */
            echo esc_html(sprintf(_n('Last merge: %1$d copy into %2$s, %3$s ago.', 'Last merge: %1$d copies into %2$s, %3$s ago.', $copies, 'honeill-media-duplicate-manager'), $copies, $name, human_time_diff((int) $last['time']))) . ' ';
        } else {
            /* translators: 1: file name of the image kept, 2: how long ago. */
            echo esc_html(sprintf(__('Last merge: references moved to %1$s, %2$s ago.', 'honeill-media-duplicate-manager'), $name, human_time_diff((int) $last['time']))) . ' ';
        }
        echo '<button type="submit" class="button">' . esc_html__('Undo the last merge', 'honeill-media-duplicate-manager') . '</button>';
        echo '</p></form></div>';
    }

    /**
     * Yoast SEO keeps its own copy of each page's social image (the "indexables" table), so after a merge
     * it would keep printing the deleted copy as og:image. Point those records at the master too.
     *
     * @return int Number of Yoast records updated.
     */
    private static function update_yoast_indexables(int $old_id, int $new_id): int
    {
        global $wpdb;

        $table = $wpdb->prefix . 'yoast_indexable';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Yoast's own table (fixed name from the site prefix, not input); values are prepared.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            return 0;
        }

        $path_seed = self::path_seed($old_id);
        $like = $path_seed !== '' ? '%' . $wpdb->esc_like($path_seed) . '%' : '\0never\0';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, open_graph_image, open_graph_image_id, open_graph_image_meta, twitter_image, twitter_image_id
            FROM {$table}
            WHERE open_graph_image_id = %d OR twitter_image_id = %d OR open_graph_image LIKE %s OR twitter_image LIKE %s",
            $old_id,
            $old_id,
            $like,
            $like
        ));

        if (empty($rows)) {
            return 0;
        }

        $url_map = self::build_url_map($old_id, $new_id);
        self::$resized = self::build_resized_context($old_id, $new_id);
        $count = 0;

        foreach ($rows as $row) {
            $data = array();

            foreach (array('open_graph_image', 'twitter_image') as $column) {
                if ($row->{$column} !== null && $row->{$column} !== '') {
                    $new = self::replace_in_string((string) $row->{$column}, $url_map, $old_id, $new_id);
                    if ($new !== $row->{$column}) {
                        $data[$column] = $new;
                    }
                }
            }
            if ((int) $row->twitter_image_id === $old_id) {
                $data['twitter_image_id'] = $new_id;
            }
            if ((int) $row->open_graph_image_id === $old_id) {
                $data['open_graph_image_id'] = $new_id;
                $data['open_graph_image_meta'] = self::yoast_image_meta($new_id);
            }

            if (!empty($data)) {
                if (is_array(self::$journal)) {
                    $before = array();
                    foreach (array_keys($data) as $column) {
                        $before[$column] = $row->{$column};
                    }
                    self::$journal[] = array('yoast', (int) $row->id, $before, md5(wp_json_encode($data)));
                }
                $wpdb->update($table, $data, array('id' => (int) $row->id));
                $count++;
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        self::$resized = null;

        return $count;
    }

    /** The image details Yoast stores alongside an indexable's social image. */
    private static function yoast_image_meta(int $attachment_id): ?string
    {
        $url = wp_get_attachment_url($attachment_id);
        $meta = wp_get_attachment_metadata($attachment_id);
        if (!$url) {
            return null;
        }

        $width = isset($meta['width']) ? (int) $meta['width'] : 0;
        $height = isset($meta['height']) ? (int) $meta['height'] : 0;

        return (string) wp_json_encode(array(
            'width' => $width,
            'height' => $height,
            'url' => $url,
            'path' => (string) get_attached_file($attachment_id),
            'size' => 'full',
            'id' => $attachment_id,
            'alt' => (string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true),
            'pixels' => $width * $height,
            'type' => (string) get_post_mime_type($attachment_id),
        ));
    }

    /**
     * Record a finished clean-up: the running total, the history shown on the Overview, the
     * diagnostics log and the `honeill_media_duplicate_manager_cleaned` action.
     *
     * @param string $type       merge | repoint (safe mode: references moved, nothing removed) | unused | thumbnails
     * @param int    $count      Attachment records removed or merged.
     * @param bool   $continuing The rest of a clean-up from the previous request: added to its history entry.
     */
    private static function add_space_freed(int $bytes, string $type = '', int $count = 0, bool $continuing = false): void
    {
        $bytes = max(0, $bytes);
        update_option(self::OPT_FREED, (int) get_option(self::OPT_FREED, 0) + $bytes, false);
        if ($type === '' || $count < 1) {
            return;
        }

        $history = get_option(self::OPT_HISTORY, array());
        $history = is_array($history) ? $history : array();
        if ($continuing && isset($history[0]['type']) && $history[0]['type'] === $type) {
            $history[0]['time'] = time();
            $history[0]['count'] = (int) $history[0]['count'] + $count;
            $history[0]['bytes'] = (int) $history[0]['bytes'] + $bytes;
        } else {
            array_unshift($history, array('time' => time(), 'type' => $type, 'count' => $count, 'bytes' => $bytes, 'user' => get_current_user_id()));
        }
        update_option(self::OPT_HISTORY, array_slice($history, 0, self::HISTORY_SIZE), false);

        Honeill_Media_Duplicate_Manager_Logger::info('cleaned_' . $type, __('Clean-up finished.', 'honeill-media-duplicate-manager'), array('type' => $type, 'count' => $count, 'bytes' => $bytes));

        /**
         * Fires after a clean-up: $type is merge, unused or thumbnails; $count records; $bytes freed.
         */
        do_action('honeill_media_duplicate_manager_cleaned', $type, $count, $bytes);
    }

    /** @return array<int,array{time:int,type:string,count:int,bytes:int,user:int}> newest first */
    public static function cleanup_history(): array
    {
        $history = get_option(self::OPT_HISTORY, array());
        return is_array($history) ? array_values(array_filter($history, 'is_array')) : array();
    }

    /** @return array{count:int,bytes:int,runs:int} totals for clean-ups since $since (a timestamp); count is records removed */
    public static function cleanup_totals(int $since = 0): array
    {
        $totals = array('count' => 0, 'bytes' => 0, 'runs' => 0);
        foreach (self::cleanup_history() as $entry) {
            if ((int) ($entry['time'] ?? 0) >= $since) {
                $totals['count'] += ($entry['type'] ?? '') === 'repoint' ? 0 : (int) ($entry['count'] ?? 0);
                $totals['bytes'] += (int) ($entry['bytes'] ?? 0);
                $totals['runs']++;
            }
        }
        return $totals;
    }

    /** Suggested privacy policy text: the plugin handles media files, not people. */
    public static function privacy_policy_content(): void
    {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $content = '<p class="privacy-policy-tutorial">' . esc_html__('Honeill Media Duplicate Manager compares the files in your media library to find duplicates. It collects no information about visitors, sets no cookies and sends nothing anywhere, apart from the optional, opt-in usage statistics described in its readme, which contain no personal data. For its clean-up history it stores the user ID of the administrator who ran each of the last 100 clean-ups; this is removed when the plugin is deleted. You don\'t normally need to add anything to your privacy policy for it.', 'honeill-media-duplicate-manager') . '</p>';
        wp_add_privacy_policy_content(__('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager'), wp_kses_post($content));
    }

    /** Remove an attachment record's links to files, so deleting the record deletes no files. */
    private static function detach_files(int $attachment_id): void
    {
        delete_post_meta($attachment_id, '_wp_attached_file');
        delete_post_meta($attachment_id, '_wp_attachment_metadata');
        delete_post_meta($attachment_id, '_wp_attachment_backup_sizes');
    }

    /** @param array<string,int> $skipped */
    private static function encode_skipped(array $skipped): string
    {
        $parts = array();
        foreach ($skipped as $reason => $n) {
            $parts[] = sanitize_key($reason) . '-' . (int) $n;
        }
        return implode('_', $parts);
    }

    /** @return array<string,int> */
    private static function decode_skipped(string $encoded): array
    {
        $skipped = array();
        foreach (array_filter(explode('_', $encoded)) as $part) {
            if (preg_match('/^([a-z]+)-(\d+)$/', $part, $m)) {
                $skipped[$m[1]] = (int) $m[2];
            }
        }
        return $skipped;
    }

    /** Re-hash both files now; refresh the stored hash of any file that has changed since the scan. */
    private static function files_still_identical(int $keep_id, string $keep_file, int $old_id, string $old_file): bool
    {
        if ($keep_file === '' || $old_file === '' || !is_readable($keep_file) || !is_readable($old_file)) {
            return false;
        }

        $keep_hash = (string) hash_file('sha256', $keep_file);
        $old_hash = (string) hash_file('sha256', $old_file);

        foreach (array($keep_id => $keep_hash, $old_id => $old_hash) as $id => $hash) {
            if ($hash !== '' && $hash !== (string) get_post_meta($id, self::SHA_META, true)) {
                update_post_meta($id, self::SHA_META, $hash);
            }
        }

        return $keep_hash !== '' && $keep_hash === $old_hash;
    }

    /**
     * Keep only IDs that genuinely share the group with $keep_id.
     *
     * @param int[] $candidate_ids
     * @return int[]
     */
    private static function filter_same_group(string $mode, int $keep_id, array $candidate_ids): array
    {
        if (!$keep_id || empty($candidate_ids)) {
            return array();
        }

        if ($mode === 'similar') {
            $keep_hash = (string) get_post_meta($keep_id, self::VISUAL_META, true);
            if ($keep_hash === '') {
                return array();
            }
            $max = self::get_visual_distance();

            return array_values(array_filter($candidate_ids, static function (int $id) use ($keep_hash, $max): bool {
                $hash = (string) get_post_meta($id, self::VISUAL_META, true);
                return $hash !== '' && self::hamming_distance($keep_hash, $hash) <= $max;
            }));
        }

        $keep_hash = (string) get_post_meta($keep_id, self::SHA_META, true);
        if ($keep_hash === '') {
            return array();
        }

        return array_values(array_filter($candidate_ids, static function (int $id) use ($keep_hash): bool {
            return (string) get_post_meta($id, self::SHA_META, true) === $keep_hash;
        }));
    }

    /**
     * Repoint (or, with $dry_run, just count) every reference to $old_id.
     * Pass $new_id = 0 with $dry_run to count references without a target.
     *
     * @return int Number of rows (posts and meta/option rows) that reference $old_id.
     */
    private static function replace_attachment_references(int $old_id, int $new_id, bool $dry_run = false, bool $skip_user_and_term_meta = false, bool $ids_only = false): int
    {
        global $wpdb;

        $was_counting = self::$counting;
        self::$counting = $dry_run && $new_id === 0;

        // $ids_only: the old file stays on disk, so its URLs keep working and only IDs need moving.
        $url_map = $ids_only ? array() : self::build_url_map($old_id, $new_id);
        $path_seed = $ids_only ? '' : self::path_seed($old_id);
        self::$resized = $ids_only ? null : self::build_resized_context($old_id, $new_id);
        $was_seed = self::$seed;
        self::$seed = self::path_seed($old_id);

        $count = self::replace_in_posts($old_id, $new_id, $url_map, $path_seed, $dry_run);

        foreach (self::meta_tables() as $t) {
            if ($skip_user_and_term_meta && ($t[0] === $wpdb->termmeta || $t[0] === $wpdb->usermeta)) {
                continue;
            }
            $count += self::replace_in_meta_table($t[0], $t[1], $t[2], $t[3], $t[4], $old_id, $new_id, $url_map, $path_seed, $dry_run);
        }

        self::$resized = null;
        self::$seed = $was_seed;
        self::$counting = $was_counting;

        return $count;
    }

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

    /** @param int[] $ids */
    private static function new_usage_pass(array $ids, bool $deep): array
    {
        return array('ids' => array_values($ids), 'deep' => $deep, 'table' => 0, 'cursor' => 0, 'counts' => array_fill_keys($ids, 0));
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
        $stems = array();
        foreach ($ids as $id) {
            foreach (self::file_stems($id) as $stem) {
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
                    $skip_keys = " AND {$key_column} NOT LIKE '\\_transient\\_%' AND {$key_column} NOT LIKE '\\_site\\_transient\\_%'";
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
                            self::$seed = self::path_seed($id);
                            $targets[$id] = array(self::build_url_map($id, 0), self::build_resized_context($id, 0), self::$seed);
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
                        }
                    }
                    $state['cursor'] = (int) $row->row_id;
                }
                if ($deadline > 0 && microtime(true) >= $deadline && count($rows) === $limit) {
                    break 2;
                }
            } while (count($rows) === $limit);
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        self::$resized = null;
        self::$seed = $was_seed;
        self::$counting = $was_counting;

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

    /**
     * Before an attachment is deleted, drop any of its generated sizes, original or backup files that are
     * another attachment's own file (common with imported thumbnails, or after regenerating), so WordPress
     * deletes only files that belong to this attachment alone.
     */
    private static function release_shared_files(int $id): void
    {
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        if ($relative === '') {
            return;
        }
        $dir = dirname($relative);
        $prefix = ($dir === '.' || $dir === '') ? '' : $dir . '/';
        $shared = static function (string $file) use ($prefix, $id): bool {
            return $file !== '' && self::attachment_id_for_file($prefix . wp_basename($file), $id) > 0;
        };

        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta)) {
            $changed = false;
            foreach ((array) ($meta['sizes'] ?? array()) as $name => $size) {
                if (is_array($size) && $shared((string) ($size['file'] ?? ''))) {
                    unset($meta['sizes'][$name]);
                    $changed = true;
                }
            }
            if (!empty($meta['original_image']) && $shared((string) $meta['original_image'])) {
                unset($meta['original_image']);
                $changed = true;
            }
            if ($changed) {
                wp_update_attachment_metadata($id, $meta);
            }
        }

        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        if (is_array($backups)) {
            $kept = array_filter($backups, static function ($backup) use ($shared): bool {
                return !(is_array($backup) && $shared((string) ($backup['file'] ?? '')));
            });
            if (count($kept) !== count($backups)) {
                update_post_meta($id, '_wp_attachment_backup_sizes', $kept);
            }
        }
    }

    /**
     * What's needed to repoint resized copies of the old image that its metadata doesn't list
     * (a size since removed from the theme, or one made by a plugin or an import), e.g. "photo-1440x945.jpg".
     *
     * @return array{old:string,ext:string,new_noext:string,new_ext:string,new_full:string,new_dir:string,new_meta:mixed,uploads:string}|null
     */
    private static function build_resized_context(int $old_id, int $new_id): ?array
    {
        $old_url = wp_get_attachment_url($old_id);
        $old_path = $old_url ? (string) wp_parse_url($old_url, PHP_URL_PATH) : '';
        if (!preg_match('/^(.+)\.([a-z0-9]+)$/i', $old_path, $old)) {
            return null;
        }

        $context = array(
            'old' => $old[1],
            'ext' => $old[2],
            'new_noext' => '',
            'new_ext' => '',
            'new_full' => "\0",
            'new_dir' => '',
            'new_meta' => array(),
            'uploads' => (string) wp_parse_url((string) wp_get_upload_dir()['baseurl'], PHP_URL_PATH),
        );

        if ($new_id) {
            $new_url = wp_get_attachment_url($new_id);
            $new_path = $new_url ? (string) wp_parse_url($new_url, PHP_URL_PATH) : '';
            if (!preg_match('/^(.+)\.([a-z0-9]+)$/i', $new_path, $new)) {
                return null;
            }
            $context['new_noext'] = $new[1];
            $context['new_ext'] = $new[2];
            $context['new_full'] = $new_path;
            $context['new_dir'] = dirname((string) get_attached_file($new_id));
            $context['new_meta'] = wp_get_attachment_metadata($new_id);
        }

        return $context;
    }

    /**
     * The master's generated size to show where a copy was shown at $width x $height and the master has no
     * file of that exact size: the smallest one at least that big with the same shape, else the smallest one
     * at least that big. '' means none is big enough, so the full image is used.
     *
     * @param mixed $meta The master's attachment metadata.
     */
    private static function nearest_size_file($meta, int $width, int $height): string
    {
        if (!is_array($meta) || empty($meta['sizes']) || !is_array($meta['sizes']) || $width < 1 || $height < 1) {
            return '';
        }

        $ratio = $width / $height;
        $best = array('', '');
        $best_width = array(PHP_INT_MAX, PHP_INT_MAX);
        foreach ($meta['sizes'] as $size) {
            $w = (int) ($size['width'] ?? 0);
            $h = (int) ($size['height'] ?? 0);
            if (empty($size['file']) || $w < $width || $h < $height) {
                continue;
            }
            $shape = abs($w / $h - $ratio) <= $ratio * 0.02 ? 0 : 1;
            if ($w < $best_width[$shape]) {
                $best_width[$shape] = $w;
                $best[$shape] = wp_basename((string) $size['file']);
            }
        }

        return $best[0] !== '' ? $best[0] : $best[1];
    }

    /**
     * Repoint "-{W}x{H}" URLs of the old image to the same size of the master when that file exists,
     * otherwise to its nearest size at least as big, otherwise to its full image. A match that is itself another attachment's own file is left alone.
     */
    private static function replace_resized_urls(string $value): string
    {
        $c = self::$resized;
        if ($c === null || strpos($value, wp_basename($c['old'])) === false) {
            return $value;
        }

        foreach (array(false, true) as $escaped) {
            $old = $escaped ? str_replace('/', '\\/', $c['old']) : $c['old'];
            $pattern = '#' . preg_quote($old, '#') . '-(\d+)x(\d+)\.' . preg_quote($c['ext'], '#') . '(?![\w-])#i';

            $value = (string) preg_replace_callback($pattern, static function (array $m) use ($c, $escaped): string {
                $relative = ltrim(substr($c['old'], strlen($c['uploads'])), '/') . '-' . $m[1] . 'x' . $m[2] . '.' . $c['ext'];
                if (self::is_attachment_file($relative)) {
                    return $m[0];
                }
                if ($c['new_dir'] === '') {
                    return "\0"; // counting only
                }
                $sized = wp_basename($c['new_noext']) . '-' . $m[1] . 'x' . $m[2] . '.' . $c['new_ext'];
                if (file_exists($c['new_dir'] . '/' . $sized)) {
                    $target = $c['new_noext'] . '-' . $m[1] . 'x' . $m[2] . '.' . $c['new_ext'];
                } else {
                    $nearest = self::nearest_size_file($c['new_meta'], (int) $m[1], (int) $m[2]);
                    $target = $nearest !== '' ? dirname($c['new_full']) . '/' . $nearest : $c['new_full'];
                }
                return $escaped ? str_replace('/', '\\/', $target) : $target;
            }, $value);
        }

        return $value;
    }

    /** Whether an upload path (relative to the uploads folder) is the main file of an attachment. */
    private static function is_attachment_file(string $relative): bool
    {
        static $memo = array();

        if (!isset($memo[$relative])) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed lookup per distinct resized URL during a merge; memoised per request.
            $memo[$relative] = (bool) $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative));
        }

        return $memo[$relative];
    }

    /**
     * Fixed allowlist of core tables this plugin rewrites, with their id/key/value columns
     * plus the "owner id" column (the post/term/user this row's cache is keyed on; empty
     * string for options, which cache by option name instead).
     * All dynamic identifiers used in SQL below originate ONLY from this list, never from input.
     *
     * @return array<int,array{0:string,1:string,2:string,3:string,4:string}>
     */
    private static function meta_tables(): array
    {
        global $wpdb;

        return array(
            array($wpdb->postmeta, 'meta_id', 'meta_key', 'meta_value', 'post_id'),
            array($wpdb->termmeta, 'meta_id', 'meta_key', 'meta_value', 'term_id'),
            array($wpdb->usermeta, 'umeta_id', 'meta_key', 'meta_value', 'user_id'),
            array($wpdb->options, 'option_id', 'option_name', 'option_value', ''),
        );
    }

    private static function is_allowed_meta_table(string $table, string $id_column, string $key_column, string $value_column, string $owner_column): bool
    {
        foreach (self::meta_tables() as $t) {
            if ($t[0] === $table && $t[1] === $id_column && $t[2] === $key_column && $t[3] === $value_column && $t[4] === $owner_column) {
                return true;
            }
        }
        return false;
    }

    /**
     * Direct SQL updates to meta tables bypass update_post_meta()/update_option() etc.,
     * so WordPress's object cache is never told the value changed. Without this, ACF's
     * get_field() (and similar cached reads) can keep returning the old, now-deleted
     * attachment ID after a merge until something else happens to clear the cache.
     */
    private static function invalidate_meta_cache(string $table, ?int $owner_id, string $row_key): void
    {
        global $wpdb;

        if ($table === $wpdb->postmeta) {
            if ($owner_id) {
                clean_post_cache($owner_id);
            }
        } elseif ($table === $wpdb->termmeta) {
            if ($owner_id) {
                wp_cache_delete($owner_id, 'term_meta');
            }
        } elseif ($table === $wpdb->usermeta) {
            if ($owner_id) {
                clean_user_cache($owner_id);
            }
        } elseif ($table === $wpdb->options) {
            wp_cache_delete($row_key, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    /** Remember a post whose Elementor data was rewritten (or put back). */
    private static function note_elementor_change(string $table, string $key, ?int $owner_id): void
    {
        global $wpdb;

        if ($table === $wpdb->postmeta && $owner_id && ($key === '_elementor_data' || $key === '_elementor_page_settings')) {
            self::$elementor_posts[$owner_id] = true;
        }
    }

    /**
     * Elementor writes image URLs into generated CSS files (background images) and caches rendered
     * elements, so after its data changes those are cleared and rebuilt on the next visit.
     */
    private static function flush_elementor_css(): void
    {
        if (!self::$elementor_posts) {
            return;
        }
        foreach (array_keys(self::$elementor_posts) as $post_id) {
            delete_post_meta($post_id, '_elementor_css');
            delete_post_meta($post_id, '_elementor_element_cache');
        }
        self::$elementor_posts = array();

        if (class_exists('\Elementor\Plugin') && isset(\Elementor\Plugin::$instance->files_manager) && method_exists(\Elementor\Plugin::$instance->files_manager, 'clear_cache')) {
            \Elementor\Plugin::$instance->files_manager->clear_cache();
        }
    }

    private static function replace_in_posts(int $old_id, int $new_id, array $url_map, string $path_seed, bool $dry_run = false): int
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk content rewrite during a one-off merge; values are prepared and post caches are cleared.
        $like_path = $path_seed !== '' ? '%' . $wpdb->esc_like($path_seed) . '%' : '\0never\0';
        $like_path_esc = $path_seed !== '' ? '%' . $wpdb->esc_like(str_replace('/', '\\/', $path_seed)) . '%' : '\0never\0';
        $like_class = '%' . $wpdb->esc_like('wp-image-' . $old_id) . '%';
        $like_caption = '%' . $wpdb->esc_like('attachment_' . $old_id) . '%';
        // In blocks and [gallery] shortcodes the ID can be anywhere in a list: "ids":[10,12], ids="10, 12".
        $in_list = array();
        foreach (array(':', ':"', '[', ',', ', ', '"', "'") as $before) {
            $in_list[] = '%' . $wpdb->esc_like($before . $old_id) . '%';
        }

        // Revisions are history, not live content — leave them untouched. Compared as bytes: paths, classes and
        // block markup are case-sensitive, and a byte comparison is many times faster than the column's collation.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_content FROM {$wpdb->posts}
                WHERE post_type <> 'revision'
                    AND (CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s
                        OR ((CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s)
                            AND (CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s OR CAST(post_content AS BINARY) LIKE %s)))",
                $like_path,
                $like_path_esc,
                $like_class,
                $like_caption,
                '%' . $wpdb->esc_like('<!-- wp:') . '%',
                '%' . $wpdb->esc_like('[gallery') . '%',
                $in_list[0],
                $in_list[1],
                $in_list[2],
                $in_list[3],
                $in_list[4],
                $in_list[5],
                $in_list[6]
            )
        );

        $count = 0;
        foreach ($rows as $row) {
            $content = self::replace_in_string((string) $row->post_content, $url_map, $old_id, $new_id);

            if ($content === $row->post_content) {
                continue;
            }

            $count++;
            if (!$dry_run) {
                if (is_array(self::$journal)) {
                    self::$journal[] = array('post', (int) $row->ID, (string) $row->post_content, md5($content));
                }
                $wpdb->update($wpdb->posts, array('post_content' => $content), array('ID' => (int) $row->ID));
                clean_post_cache((int) $row->ID);
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return $count;
    }

    private static function replace_in_meta_table(string $table, string $id_column, string $key_column, string $value_column, string $owner_column, int $old_id, int $new_id, array $url_map, string $path_seed, bool $dry_run = false): int
    {
        global $wpdb;

        // Defence in depth: only ever operate on the fixed allowlist of core tables/columns.
        if (!self::is_allowed_meta_table($table, $id_column, $key_column, $value_column, $owner_column)) {
            return 0;
        }

        $like_path = $path_seed !== '' ? '%' . $wpdb->esc_like($path_seed) . '%' : '\0never\0';
        $like_path_esc = $path_seed !== '' ? '%' . $wpdb->esc_like(str_replace('/', '\\/', $path_seed)) . '%' : '\0never\0';
        $owner_select = $owner_column !== '' ? "{$owner_column} AS owner_id" : 'NULL AS owner_id';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $table/$id_column/$key_column/$value_column/$owner_select come only from the is_allowed_meta_table() allowlist above (not user input); all values use prepared placeholders.
        // Candidate rows only: whether a bare ID is really an attachment reference is decided per row below.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT {$id_column} AS row_id, {$key_column} AS row_key, {$value_column} AS row_value, {$owner_select}
                FROM {$table}
                WHERE {$key_column} NOT LIKE %s
                    AND (
                        {$value_column} = %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR CAST({$value_column} AS BINARY) LIKE %s
                        OR ({$key_column} = '_product_image_gallery' AND {$value_column} LIKE %s)
                    )",
                $wpdb->esc_like('_honeill_') . '%',
                (string) $old_id,
                '%i:' . $old_id . ';%',
                '%:"' . $old_id . '";%',
                $like_path,
                $like_path_esc,
                '%' . $wpdb->esc_like('wp-image-' . $old_id) . '%',
                '%' . $wpdb->esc_like((string) $old_id) . '%'
            )
        );

        $count = 0;
        foreach ($rows as $row) {
            $key = (string) $row->row_key;
            $owner_id = $row->owner_id !== null ? (int) $row->owner_id : null;
            $original = (string) $row->row_value;
            $stored = self::meta_row_rewrite($table, $key, $owner_id, $original, $url_map, $old_id, $new_id);
            if ($stored === null) {
                continue;
            }

            $count++;
            if (!$dry_run) {
                if (is_array(self::$journal)) {
                    self::$journal[] = array('meta', $table, $id_column, $value_column, (int) $row->row_id, $owner_id, $key, $original, md5($stored));
                }
                $wpdb->update($table, array($value_column => $stored), array($id_column => (int) $row->row_id));
                self::invalidate_meta_cache($table, $owner_id, $key);
                self::note_elementor_change($table, $key, $owner_id);
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return $count;
    }

    /**
     * What one meta or option row would be rewritten to so it points at $new_id instead of $old_id, or null
     * when it doesn't refer to $old_id. With $new_id = 0 while counting, any change means "this row uses it".
     */
    private static function meta_row_rewrite(string $table, string $key, ?int $owner_id, string $original, array $url_map, int $old_id, int $new_id): ?string
    {
        global $wpdb;

        // Transients are disposable caches — rewriting them is pointless. The plugin's own records
        // (the undo journal holds old page content) are history, not uses of the image.
        if ($table === $wpdb->options && (strpos($key, '_transient_') === 0 || strpos($key, '_site_transient_') === 0 || in_array($key, array(self::OPT_UNDO, self::OPT_HISTORY, self::OPT_USAGE_PASS), true))) {
            return null;
        }

        $value = maybe_unserialize($original);
        $mode = self::id_reference_mode($table, $key, $owner_id);
        $new_value = self::replace_in_value($value, $url_map, $old_id, $new_id, $mode);

        // Compare the final stored form against the raw DB value. This is correct even
        // for object-valued meta, where replace_in_value mutates in place (=== would miss it).
        $stored = is_serialized($original) ? maybe_serialize($new_value) : (is_scalar($new_value) ? (string) $new_value : maybe_serialize($new_value));

        return $stored === $original ? null : $stored;
    }

    /**
     * Whether a meta/option row stores attachment IDs (and how). Bare numbers are only ever
     * rewritten for these known keys — anywhere else "42" may be a price, a count or a user ID.
     *
     * @return string 'none' | 'id' (single ID, or a list of IDs for ACF galleries) | 'csv' | 'theme_mods' | 'widget' | 'json'
     *                | 'maybe' (possibly an image ID: counted, so the image is never deleted, but not rewritten)
     */
    private static function id_reference_mode(string $table, string $key, ?int $owner_id): string
    {
        global $wpdb;

        if ($table === $wpdb->postmeta) {
            if ($key === '_thumbnail_id' || $key === '_yoast_wpseo_opengraph-image-id' || $key === '_yoast_wpseo_twitter-image-id') {
                return 'id';
            }
            if ($key === '_product_image_gallery') {
                return 'csv';
            }
            if ($key === '_elementor_data') {
                return 'json'; // Elementor's page data: image controls are {"url": ..., "id": ...} objects.
            }
            $reference = $owner_id ? get_post_meta($owner_id, '_' . $key, true) : '';
        } elseif ($table === $wpdb->termmeta) {
            if ($key === 'thumbnail_id') {
                return 'id'; // WooCommerce category images.
            }
            $reference = $owner_id ? get_term_meta($owner_id, '_' . $key, true) : '';
        } elseif ($table === $wpdb->usermeta) {
            $reference = $owner_id ? get_user_meta($owner_id, '_' . $key, true) : '';
        } elseif ($table === $wpdb->options) {
            if ($key === 'site_icon' || $key === 'site_logo') {
                return 'id';
            }
            if (strpos($key, 'theme_mods_') === 0) {
                return 'theme_mods';
            }
            if ($key === 'widget_media_image' || $key === 'widget_media_gallery') {
                return 'widget';
            }
            $reference = get_option('_' . $key, '');
        } else {
            return 'none';
        }

        if (self::is_acf_attachment_field($reference)) {
            return 'id';
        }
        if (is_string($reference) && strpos($reference, 'field_') === 0) {
            // An ACF field: with ACF running its type is known; without it, it may be an image.
            return function_exists('acf_get_field') ? 'none' : 'maybe';
        }

        return preg_match(self::MAYBE_IMAGE_KEY, $key) ? 'maybe' : 'none';
    }

    /** True when $reference is the key of an ACF image, gallery or file field (ACF stores it in the "_{name}" row). */
    private static function is_acf_attachment_field($reference): bool
    {
        static $memo = array();

        if (!is_string($reference) || strpos($reference, 'field_') !== 0 || !function_exists('acf_get_field')) {
            return false;
        }

        if (!isset($memo[$reference])) {
            $field = acf_get_field($reference);
            // Seamless clone fields store "field_{clone}_field_{original}"; the original decides the type.
            if (!is_array($field) && strrpos($reference, '_field_') !== false) {
                $field = acf_get_field(substr($reference, strrpos($reference, '_field_') + 1));
            }
            $memo[$reference] = is_array($field) && isset($field['type']) && in_array($field['type'], array('image', 'gallery', 'file'), true);
        }

        return $memo[$reference];
    }

    private static function replace_in_value($value, array $url_map, int $old_id, int $new_id, string $mode = 'none')
    {
        if ($mode === 'maybe' && self::$counting) {
            $mode = 'id';
        }
        if ($mode === 'id') {
            if (self::is_id($value, $old_id)) {
                return is_int($value) ? $new_id : (string) $new_id;
            }
            if (is_array($value) && self::is_id_list($value)) {
                $list = array();
                foreach ($value as $item) {
                    $item = self::is_id($item, $old_id) ? (is_int($item) ? $new_id : (string) $new_id) : $item;
                    if (!in_array($item, $list, false)) {
                        $list[] = $item; // a gallery holding both copies keeps the master once
                    }
                }
                return $list;
            }
        } elseif ($mode === 'csv' && is_string($value)) {
            return self::replace_csv_id_string($value, $old_id, $new_id);
        } elseif ($mode === 'json' && is_string($value)) {
            return self::replace_in_json($value, $url_map, $old_id, $new_id);
        } elseif ($mode === 'theme_mods' && is_array($value)) {
            if (isset($value['custom_logo']) && self::is_id($value['custom_logo'], $old_id)) {
                $value['custom_logo'] = is_int($value['custom_logo']) ? $new_id : (string) $new_id;
            }
            if (isset($value['header_image_data'])) {
                $header = $value['header_image_data'];
                if (is_object($header) && isset($header->attachment_id) && self::is_id($header->attachment_id, $old_id)) {
                    $header->attachment_id = $new_id;
                } elseif (is_array($header) && isset($header['attachment_id']) && self::is_id($header['attachment_id'], $old_id)) {
                    $value['header_image_data']['attachment_id'] = $new_id;
                }
            }
            // URLs inside theme mods (header image, background) are handled below.
        } elseif ($mode === 'widget' && is_array($value)) {
            // Image and Gallery widgets: each instance holds an attachment_id or a list of ids.
            foreach ($value as $n => $instance) {
                if (!is_array($instance)) {
                    continue;
                }
                if (isset($instance['attachment_id']) && self::is_id($instance['attachment_id'], $old_id)) {
                    $value[$n]['attachment_id'] = is_int($instance['attachment_id']) ? $new_id : (string) $new_id;
                }
                if (isset($instance['ids']) && is_array($instance['ids']) && self::is_id_list($instance['ids'])) {
                    $value[$n]['ids'] = self::replace_in_value($instance['ids'], array(), $old_id, $new_id, 'id');
                }
            }
        }

        return self::replace_urls_in_value($value, $url_map, $old_id, $new_id);
    }

    /** Recursively rewrite URLs and image markup in every string inside $value. Never touches bare numbers. */
    private static function replace_urls_in_value($value, array $url_map, int $old_id, int $new_id)
    {
        if (is_array($value)) {
            if (self::is_image_object($value, $old_id)) {
                $value['id'] = is_int($value['id']) ? $new_id : (string) $new_id;
            }
            foreach ($value as $key => $item) {
                $value[$key] = self::replace_urls_in_value($item, $url_map, $old_id, $new_id);
            }
            return $value;
        }

        if (is_object($value)) {
            if ($value instanceof __PHP_Incomplete_Class) {
                return $value; // class not loaded — leave it exactly as stored
            }
            if (self::is_image_object(get_object_vars($value), $old_id)) {
                $value->id = is_int($value->id) ? $new_id : (string) $new_id;
            }
            foreach (get_object_vars($value) as $key => $item) {
                $value->{$key} = self::replace_urls_in_value($item, $url_map, $old_id, $new_id);
            }
            return $value;
        }

        if (is_string($value)) {
            if (is_serialized($value)) {
                return self::replace_in_serialized_string($value, $url_map, $old_id, $new_id);
            }
            return self::replace_in_string($value, $url_map, $old_id, $new_id);
        }

        return $value;
    }

    /**
     * An image stored as {"id": 12, "url": ".../photo.jpg"} (Elementor image, gallery and background
     * controls, page settings, many other builders and fields). The URL must be this image's own file, so a
     * post or menu item that happens to share the ID is never touched.
     *
     * @param array<string|int,mixed> $value
     */
    private static function is_image_object(array $value, int $old_id): bool
    {
        return isset($value['id'], $value['url']) && self::$seed !== '' && self::is_id($value['id'], $old_id)
            && is_string($value['url']) && strpos(str_replace('\\/', '/', $value['url']), self::$seed) !== false;
    }

    /**
     * A JSON document such as Elementor's page data: repoint image objects and URLs inside it, and write it
     * back in the same form (wp_json_encode, as Elementor saves it) only if something changed.
     */
    private static function replace_in_json(string $json, array $url_map, int $old_id, int $new_id): string
    {
        $data = json_decode($json);
        if ($data === null || !(is_array($data) || is_object($data))) {
            return self::replace_in_string($json, $url_map, $old_id, $new_id);
        }
        $before = (string) wp_json_encode($data);
        $after = (string) wp_json_encode(self::replace_urls_in_value($data, $url_map, $old_id, $new_id));

        return $after === $before ? $json : $after;
    }

    /**
     * A string that is itself serialised (some sliders and builders serialise twice): rewrite inside it and
     * serialise it again, so string lengths stay right. Left alone if it can't be read back.
     */
    private static function replace_in_serialized_string(string $value, array $url_map, int $old_id, int $new_id): string
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged -- reading a value WordPress already stored (classes are never instantiated); a damaged value is skipped quietly.
        $inner = @unserialize(trim($value), array('allowed_classes' => false));
        if ($inner === false && trim($value) !== 'b:0;') {
            return $value;
        }
        $updated = self::replace_urls_in_value($inner, $url_map, $old_id, $new_id);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- written back in the same form it was stored in.
        return serialize($updated) === serialize($inner) ? $value : serialize($updated);
    }

    private static function is_id($value, int $id): bool
    {
        return (is_int($value) && $value === $id) || (is_string($value) && $value === (string) $id);
    }

    private static function is_id_list(array $value): bool
    {
        foreach ($value as $item) {
            if (!is_int($item) && !(is_string($item) && ctype_digit($item))) {
                return false;
            }
        }
        return $value !== array() && array_keys($value) === range(0, count($value) - 1);
    }

    private static function replace_in_string(string $value, array $url_map, int $old_id, int $new_id): string
    {
        if (!empty($url_map)) {
            $plain = array();
            $site_relative = array();
            foreach ($url_map as $from => $to) {
                if ($from[0] === "\x01") {
                    $site_relative[substr($from, 1)] = $to;
                } else {
                    $plain[$from] = $to;
                }
            }
            // strtr replaces longest keys first and never re-touches its own output,
            // so sized URLs (-WxH) are handled before the base URL.
            $value = strtr($value, $plain);
            // "/wp-content/uploads/..." links only count when they aren't part of a link to another site.
            foreach ($site_relative as $from => $to) {
                if (strpos($value, $from) !== false) {
                    $value = (string) preg_replace('#(?<![A-Za-z0-9.\-_~%:\]])' . preg_quote($from, '#') . '#', addcslashes($to, '\\$'), $value);
                }
            }
        }

        $value = self::replace_resized_urls($value);

        // Exact class only: "wp-image-12" must never match inside "wp-image-123".
        $value = (string) preg_replace('/\bwp-image-' . $old_id . '(?!\d)/', 'wp-image-' . $new_id, $value);

        // [caption id="attachment_12"] keeps its link to the image.
        $value = (string) preg_replace('/(\[caption\b[^\]]*\bid=(["\']))attachment_' . $old_id . '(?!\d)/i', '${1}attachment_' . $new_id, $value);

        // [gallery ids="..."] only — other shortcodes' "ids" (e.g. WooCommerce products) are not images.
        $value = (string) preg_replace_callback('/\[gallery\b[^\]]*\]/i', static function (array $m) use ($old_id, $new_id): string {
            return (string) preg_replace_callback('/\bids=(["\'])([^"\']*)\1/', self::replace_gallery_ids_callback($old_id, $new_id), $m[0]);
        }, $value);

        // Block editor attributes, so the block still validates against its new wp-image-{id} markup.
        $value = (string) preg_replace_callback('/<!--\s+wp:(?:core\/)?(image|cover|media-text|gallery)\s+(\{.*?\})\s+(\/)?-->/s', static function (array $m) use ($old_id, $new_id): string {
            $json = (string) preg_replace('/"(id|mediaId)":' . $old_id . '(?!\d)/', '"$1":' . $new_id, $m[2]);
            $json = (string) preg_replace_callback('/"ids":\[([0-9,\s]*)\]/', static function (array $ids) use ($old_id, $new_id): string {
                $list = array_map('trim', explode(',', $ids[1]));
                $list = array_map(static function (string $id) use ($old_id, $new_id): string {
                    return $id === (string) $old_id ? (string) $new_id : $id;
                }, $list);
                return '"ids":[' . implode(',', array_values(array_unique($list))) . ']';
            }, $json);
            return str_replace($m[2], $json, $m[0]);
        }, $value);

        // Other blocks: ACF blocks keep image fields as bare IDs in their "data"; anything else is only counted.
        $value = (string) preg_replace_callback('/<!--\s+wp:([a-z0-9-]+\/)?([a-z0-9-]+)\s+(\{.*?\})\s+(\/)?-->/s', static function (array $m) use ($old_id, $new_id): string {
            if ($m[1] === '' || $m[1] === 'core/') {
                if (in_array($m[2], array('image', 'cover', 'media-text', 'gallery'), true)) {
                    return $m[0];
                }
            }
            $json = $m[1] === 'acf/' ? self::replace_in_acf_block_json($m[3], $old_id, $new_id) : $m[3];
            if ($json === $m[3] && self::$counting && self::block_json_mentions_id($m[3], $old_id)) {
                $json .= "\0"; // counted as a reference; never written
            }
            return $json === $m[3] ? $m[0] : str_replace($m[3], $json, $m[0]);
        }, $value);

        return $value;
    }

    /**
     * ACF blocks store each field as "name": value next to "_name": "field_key". Image, gallery and file
     * fields hold bare attachment IDs; the field key says which fields those are. Without ACF running, a
     * field that holds the ID is still counted, but nothing is rewritten.
     */
    private static function replace_in_acf_block_json(string $json, int $old_id, int $new_id): string
    {
        if (!preg_match_all('/"_([^"\\\\]+)":"(field_[A-Za-z0-9_]+)"/', $json, $refs, PREG_SET_ORDER)) {
            return $json;
        }

        foreach ($refs as $ref) {
            $certain = self::is_acf_attachment_field($ref[2]);
            if (!$certain && !(self::$counting && !function_exists('acf_get_field'))) {
                continue;
            }
            $json = (string) preg_replace_callback('/("' . preg_quote($ref[1], '/') . '":)(\d+|"\d+"|\[[\d,\s"]*\])/', static function (array $v) use ($old_id, $new_id): string {
                $raw = $v[2];
                if ($raw[0] === '[') {
                    $items = array_map('trim', explode(',', trim($raw, '[]')));
                    $out = array();
                    foreach ($items as $item) {
                        $plain = trim($item, '"');
                        $item = $plain === (string) $old_id ? str_replace($plain, (string) $new_id, $item) : $item;
                        if ($item !== '' && !in_array($item, $out, true)) {
                            $out[] = $item;
                        }
                    }
                    return $v[1] . '[' . implode(',', $out) . ']';
                }
                return trim($raw, '"') === (string) $old_id ? $v[1] . str_replace((string) $old_id, (string) $new_id, $raw) : $v[0];
            }, $json);
        }

        return $json;
    }

    /** Whether a block's attributes may hold $id as an image (keys like id, mediaId, imageId, ids, image). */
    private static function block_json_mentions_id(string $json, int $id): bool
    {
        return (bool) preg_match('/"[A-Za-z0-9_]*(?:[Ii]ds?|[Ii]mage|[Mm]edia|[Pp]hoto|[Ll]ogo|[Ii]con|[Pp]oster|[Bb]ackground)[A-Za-z0-9_]*":\s*(?:"?' . $id . '"?(?![\d"])|\[[^\]]*?(?<![\d"])"?' . $id . '"?(?![\d"])[^\]]*\])/', $json);
    }

    private static function replace_csv_id_string(string $value, int $old_id, int $new_id): string
    {
        $ids = array_map('trim', explode(',', $value));
        $changed = false;

        foreach ($ids as $index => $id) {
            if ($id === (string) $old_id) {
                $ids[$index] = (string) $new_id;
                $changed = true;
            }
        }

        return $changed ? implode(',', array_values(array_unique($ids))) : $value;
    }

    private static function replace_gallery_ids_callback(int $old_id, int $new_id): callable
    {
        return static function (array $matches) use ($old_id, $new_id): string {
            $ids = array_map('trim', explode(',', $matches[2]));
            $ids = array_map(
                static function (string $id) use ($old_id, $new_id): string {
                    return $id === (string) $old_id ? (string) $new_id : $id;
                },
                $ids
            );

            return 'ids=' . $matches[1] . implode(',', array_values(array_unique($ids))) . $matches[1];
        };
    }

    /**
     * Build a strtr map covering every URL form WordPress and page builders store:
     * the full file plus all generated sizes (-WxH), in absolute, scheme-relative,
     * root-relative and JSON escaped-slash variants.
     *
     * @return array<string,string>
     */
    private static function build_url_map(int $old_id, int $new_id): array
    {
        $old_full = wp_get_attachment_url($old_id);
        // Counting only (no target yet): map every old URL to a sentinel so a change is detectable.
        $new_full = $new_id ? wp_get_attachment_url($new_id) : "\0";

        if (!$old_full || !$new_full) {
            return array();
        }

        $pairs = array();
        $pairs[$old_full] = $new_full;

        $old_meta = wp_get_attachment_metadata($old_id);
        $new_meta = $new_id ? wp_get_attachment_metadata($new_id) : array();
        $old_dir = self::url_dirname($old_full);
        $new_dir = $new_id ? self::url_dirname($new_full) : '';

        if (!empty($old_meta['sizes']) && is_array($old_meta['sizes'])) {
            foreach ($old_meta['sizes'] as $size_name => $size_data) {
                if (empty($size_data['file'])) {
                    continue;
                }
                $old_size_url = $old_dir . '/' . $size_data['file'];

                // The master's size of the same name, else the nearest size at least as big, else its full file.
                if ($new_id && !empty($new_meta['sizes'][$size_name]['file'])) {
                    $new_size_url = $new_dir . '/' . $new_meta['sizes'][$size_name]['file'];
                } elseif ($new_id) {
                    $nearest = self::nearest_size_file($new_meta, (int) ($size_data['width'] ?? 0), (int) ($size_data['height'] ?? 0));
                    $new_size_url = $nearest !== '' ? $new_dir . '/' . $nearest : $new_full;
                } else {
                    $new_size_url = $new_full;
                }

                $pairs[$old_size_url] = $new_size_url;
            }
        }

        // Large uploads are stored as "-scaled" copies; the untouched original is deleted with
        // the attachment too, so links to it must move as well.
        if (!empty($old_meta['original_image']) && is_string($old_meta['original_image'])) {
            $old_original = $old_dir . '/' . $old_meta['original_image'];
            if (!isset($pairs[$old_original])) {
                $new_original = ($new_id && !empty($new_meta['original_image']) && is_string($new_meta['original_image'])) ? $new_dir . '/' . $new_meta['original_image'] : $new_full;
                $pairs[$old_original] = $new_original;
            }
        }

        // Expand each old=>new pair into all stored variants.
        $map = array();
        foreach ($pairs as $old_url => $new_url) {
            if ($old_url === $new_url) {
                continue;
            }
            foreach (self::url_variants($old_url) as $variant => $old_variant) {
                $new_variant = $new_id ? self::url_variant($new_url, $variant) : "\0";
                if ($old_variant === '' || $new_variant === '' || $old_variant === $new_variant) {
                    continue;
                }
                // Site-relative paths are marked so they're only replaced where they aren't part of another site's URL.
                $map[($variant === 'root_relative' ? "\x01" : '') . $old_variant] = $new_variant;
            }
        }

        // Longest keys first so sized URLs win over the base URL.
        uksort($map, static function (string $a, string $b): int {
            return strlen($b) <=> strlen($a);
        });

        return $map;
    }

    /** @return array<string,string> variant-name => url */
    private static function url_variants(string $url): array
    {
        $variants = array();
        foreach (array('as_is', 'http', 'https', 'scheme_relative', 'root_relative', 'escaped', 'esc_url') as $name) {
            $v = self::url_variant($url, $name);
            if ($v !== '') {
                $variants[$name] = $v;
            }
        }
        return $variants;
    }

    private static function url_variant(string $url, string $variant): string
    {
        switch ($variant) {
            case 'as_is':
                return $url;
            case 'http':
                return set_url_scheme($url, 'http');
            case 'https':
                return set_url_scheme($url, 'https');
            case 'scheme_relative':
                return (string) preg_replace('#^https?://#i', '//', $url);
            case 'root_relative':
                return (string) wp_make_link_relative($url);
            case 'escaped':
                return str_replace('/', '\\/', $url);
            case 'esc_url':
                return esc_url_raw($url);
        }
        return '';
    }

    private static function url_dirname(string $url): string
    {
        $pos = strrpos($url, '/');
        return $pos === false ? $url : substr($url, 0, $pos);
    }

    /** Upload path without extension — matches the file and all of its sizes. */
    private static function path_seed(int $attachment_id): string
    {
        $url = wp_get_attachment_url($attachment_id);
        if (!$url) {
            return '';
        }
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        if ($path === '') {
            return '';
        }
        return (string) preg_replace('/\.[^.\/]+$/', '', $path);
    }

    /* ---------------------------------------------------------------------
     * Group building / usage
     * ------------------------------------------------------------------- */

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

    /* ---------------------------------------------------------------------
     * Imported thumbnails
     *
     * Some imports and migrations register every generated size of an image as an attachment of its
     * own ("photo-300x200.jpg" next to "photo.jpg"). They have no metadata of their own and aren't
     * duplicates in the usual sense: they are part of one family under the original.
     * ------------------------------------------------------------------- */

    /** Filename ending "-{W}x{H}.{ext}" (MySQL REGEXP form, for the candidate query). */
    private const SIZE_SUFFIX_REGEXP = '-[0-9]+x[0-9]+[.][A-Za-z0-9]+$';

    /**
     * Image attachments that look like a generated size by name and haven't been checked yet.
     *
     * @return int[]
     */
    private static function get_unchecked_variant_candidates(int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched scan query; progress must reflect live data.
        return array_map('absint', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
            WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND f.meta_value REGEXP %s
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} v WHERE v.post_id = p.ID AND v.meta_key = %s)
            ORDER BY p.ID ASC LIMIT %d",
            'image/%',
            self::SIZE_SUFFIX_REGEXP,
            self::VARIANT_META,
            $limit
        )));
    }

    private static function count_variant_candidates(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for scan progress.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} f ON f.post_id = p.ID AND f.meta_key = '_wp_attached_file'
            WHERE p.post_type = 'attachment' AND p.post_mime_type LIKE %s AND f.meta_value REGEXP %s",
            'image/%',
            self::SIZE_SUFFIX_REGEXP
        ));
    }

    public static function scan_thumbnails(): void
    {
        self::verify_action('honeill_mdm_scan_thumbnails');
        self::thumbnails_step(self::SCAN_TIME_BUDGET);

        $remaining = self::count_variant_candidates() - self::count_meta_rows(self::VARIANT_META);
        $args = array('honeill_mdm_notice' => $remaining > 0 ? 'thumbs_batch' : 'scan_complete');
        if ($remaining > 0 && self::post_flag('scan_all')) {
            $args['honeill_mdm_auto'] = 1;
        }
        wp_safe_redirect(self::admin_url('thumbnails', $args));
        exit;
    }

    /** One time-boxed slice of the imported-thumbnail check. @return int Attachments finished. */
    private static function thumbnails_step(float $budget): int
    {
        $deadline = microtime(true) + $budget;
        $finished = 0;
        while (microtime(true) < $deadline) {
            $ids = self::get_unchecked_variant_candidates(self::get_batch_size() * 4);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                $parent = self::find_variant_parent($id);
                update_post_meta($id, self::VARIANT_META, $parent);
                if ($parent !== 'none') {
                    $file = (string) get_attached_file($id);
                    update_post_meta($id, self::BYTES_META, $file !== '' && is_readable($file) ? (int) filesize($file) : 0);
                }
                $finished++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }
        return $finished;
    }

    /**
     * Whether an attachment is an imported thumbnail: its file is named "-{W}x{H}" (or "-1-{W}x{H}"),
     * it has no metadata of its own, and the original (the same name without the size, in the same
     * folder) exists. Returns the original's attachment ID, "file:{path}" when only the original file
     * exists, or "none".
     */
    private static function find_variant_parent(int $id): string
    {
        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        $base_names = self::variant_base_names(wp_basename($relative));
        if (!$base_names) {
            return 'none';
        }

        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta) && !empty($meta['width'])) {
            return 'none'; // it has metadata: a real upload that happens to be named like a size
        }

        $dir = dirname($relative);
        $dir = $dir === '.' ? '' : $dir . '/';
        $uploads = wp_get_upload_dir();

        foreach ($base_names as $base) {
            $parent = self::attachment_id_for_file($dir . $base, $id);
            if ($parent) {
                return (string) $parent;
            }
        }
        foreach ($base_names as $base) {
            if (file_exists(trailingslashit($uploads['basedir']) . $dir . $base)) {
                return 'file:' . $dir . $base;
            }
        }

        return 'none';
    }

    /**
     * Possible originals for a size-suffixed filename, most likely first:
     * "photo-1-300x200.jpg" → photo-1.jpg, photo-1-scaled.jpg, photo.jpg, photo-scaled.jpg.
     *
     * @return string[]
     */
    private static function variant_base_names(string $basename): array
    {
        if (!preg_match('/^(.+)-(\d+)x(\d+)\.([a-z0-9]+)$/i', $basename, $m)) {
            return array();
        }

        $stems = array($m[1]);
        if (preg_match('/^(.+)-\d{1,3}$/', $m[1], $n)) { // WordPress's "-1", "-2" for repeated names, not years
            $stems[] = $n[1];
        }

        $names = array();
        foreach ($stems as $stem) {
            $names[] = $stem . '.' . $m[4];
            $names[] = $stem . '-scaled.' . $m[4];
        }
        return $names;
    }

    private static function attachment_id_for_file(string $relative, int $not_id = 0): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Indexed lookup during a batched scan.
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s AND post_id <> %d ORDER BY post_id ASC LIMIT 1",
            $relative,
            $not_id
        ));
    }

    /**
     * Families of imported thumbnails, keyed by parent: an attachment ID, or "file:{path}".
     *
     * @return array<string,int[]>
     */
    private static function get_variant_families(): array
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregation over this plugin's scan results.
        $wpdb->query('SET SESSION group_concat_max_len = 1000000');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_value AS parent, GROUP_CONCAT(post_id ORDER BY post_id) AS ids, COUNT(*) AS total
            FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> 'none'
            GROUP BY meta_value ORDER BY total DESC, MIN(post_id) ASC",
            self::VARIANT_META
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $families = array();
        foreach ($rows as $row) {
            $families[(string) $row->parent] = array_map('absint', explode(',', $row->ids));
        }
        return $families;
    }

    /** @return array{count:int,bytes:int} */
    private static function variant_totals(): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Summary over this plugin's scan results.
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CAST(b.meta_value AS UNSIGNED)), 0) AS bytes
            FROM {$wpdb->postmeta} v
            LEFT JOIN {$wpdb->postmeta} b ON b.post_id = v.post_id AND b.meta_key = %s
            WHERE v.meta_key = %s AND v.meta_value <> 'none'",
            self::BYTES_META,
            self::VARIANT_META
        ));

        return array('count' => $row ? (int) $row->total : 0, 'bytes' => $row ? (int) $row->bytes : 0);
    }

    private static function render_thumbnails_tab(): void
    {
        $total = self::count_variant_candidates();
        $done = self::count_meta_rows(self::VARIANT_META);
        $remaining = max(0, $total - $done);
        $auto = self::get_flag('honeill_mdm_auto') && $remaining > 0;
        $pct = $total > 0 ? (int) floor(min($done, $total) / $total * 100) : 100;

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Imported thumbnails', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Some imports and migrations add every resized copy of an image to the media library as an attachment of its own (for example photo-300x200.jpg next to photo.jpg). They have no image details of their own, so they clutter the library and are skipped by the other scans. Here they are grouped under their original.', 'honeill-media-duplicate-manager') . '</p>';

        echo '<form class="honeill-scan-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-honeill-scan="honeill_mdm_scan_thumbnails"' . ($auto ? ' data-honeill-autosubmit="1"' : '') . '>';
        self::nonce_field('honeill_mdm_scan_thumbnails');
        echo '<input type="hidden" name="action" value="honeill_mdm_scan_thumbnails">';
        if ($auto) {
            echo '<input type="hidden" name="scan_all" value="1">';
        }
        echo '<div class="honeill-progress" aria-hidden="true"><span style="width:' . esc_attr((string) $pct) . '%"></span></div>';
        /* translators: 1: attachments checked so far, 2: attachments named like a resized copy. */
        $label = __('Checked %1$s of %2$s attachments named like a resized copy', 'honeill-media-duplicate-manager');
        echo '<p><strong class="honeill-scan-count" data-label="' . esc_attr($label) . '">' . esc_html(sprintf($label, number_format_i18n(min($done, $total)), number_format_i18n($total))) . '</strong></p>';
        if ($remaining > 0) {
            submit_button(__('Check next batch', 'honeill-media-duplicate-manager'), 'secondary', 'submit', false, array('id' => ''));
            echo ' ';
            submit_button(__('Check all remaining', 'honeill-media-duplicate-manager'), 'primary', 'scan_all', false, array('id' => ''));
        }
        echo '<p class="honeill-scan-status" role="status"></p>';
        echo '</form>';

        $totals = self::variant_totals();
        if ($totals['count'] > 0) {
            /* translators: 1: number of attachments, 2: disk space they use (e.g. "2.1 GB"). */
            echo '<p class="honeill-scale"><strong>' . esc_html(sprintf(_n('%1$s attachment looks like an imported thumbnail, using %2$s.', '%1$s attachments look like imported thumbnails, using %2$s.', $totals['count'], 'honeill-media-duplicate-manager'), number_format_i18n($totals['count']), size_format($totals['bytes'], 1) ?: '0 B')) . '</strong></p>';
        }
        echo '</section>';

        $families = self::get_variant_families();
        if (empty($families)) {
            echo '<section class="honeill-empty"><p>' . esc_html($done > 0 ? __('No imported thumbnails found.', 'honeill-media-duplicate-manager') : __('Run the check above to look for imported thumbnails.', 'honeill-media-duplicate-manager')) . '</p></section>';
            return;
        }

        self::render_thumbnails_bulk_bar(count($families));

        $count = count($families);
        $pages = (int) ceil($count / self::GROUPS_PER_PAGE);
        $page = max(1, min($pages, self::get_int('paged') ?: 1));
        self::render_pagination('thumbnails', $page, $pages);

        foreach (array_slice($families, ($page - 1) * self::GROUPS_PER_PAGE, self::GROUPS_PER_PAGE, true) as $parent => $ids) {
            self::render_variant_family((string) $parent, $ids);
        }

        self::render_pagination('thumbnails', $page, $pages);
    }

    private static function render_thumbnails_bulk_bar(int $families): void
    {
        echo '<div class="honeill-bulk honeill-thumbs-bulk" data-nonce="' . esc_attr(wp_create_nonce('honeill_mdm_thumbnails')) . '">';
        /* translators: %d: number of families of imported thumbnails. */
        echo '<p class="honeill-bulk__intro">' . esc_html(sprintf(_n('%d original with imported thumbnails.', '%d originals with imported thumbnails.', $families, 'honeill-media-duplicate-manager'), $families)) . ' ' . esc_html__('Regenerate missing image details first, then remove the thumbnail records.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<button type="button" class="button honeill-thumbs-all" data-task="regenerate">' . esc_html__('Regenerate missing image details for every original', 'honeill-media-duplicate-manager') . '</button>';
        echo '<button type="button" class="button honeill-thumbs-all" data-task="keep">' . esc_html__('Remove every thumbnail record, keep the files', 'honeill-media-duplicate-manager') . '</button>';
        if (self::get_delete_mode() === 'delete') {
            echo '<button type="button" class="button honeill-thumbs-all" data-task="delete">' . esc_html__('Remove every thumbnail record and delete unneeded files', 'honeill-media-duplicate-manager') . '</button>';
        }
        echo '<p class="honeill-bulk__status" role="status" aria-live="polite"></p>';
        echo '</div>';
    }

    /** @param int[] $ids */
    private static function render_variant_family(string $parent, array $ids): void
    {
        $parent_id = ctype_digit($parent) ? (int) $parent : 0;
        $parent_file = $parent_id ? (string) get_attached_file($parent_id) : '';
        $parent_meta = $parent_id ? wp_get_attachment_metadata($parent_id) : array();
        $needs_meta = $parent_id && (!is_array($parent_meta) || empty($parent_meta['width']));
        $heading_id = 'honeill-mdm-family-' . md5($parent);
        $bytes = 0;
        foreach ($ids as $id) {
            $bytes += (int) get_post_meta($id, self::BYTES_META, true);
        }

        echo '<section class="honeill-group honeill-family" aria-labelledby="' . esc_attr($heading_id) . '" data-parent="' . esc_attr($parent) . '">';
        echo '<div class="honeill-group__header"><div>';
        if ($parent_id) {
            /* translators: %s: file name of the original image. */
            echo '<h2 id="' . esc_attr($heading_id) . '">' . esc_html(sprintf(__('Original: %s', 'honeill-media-duplicate-manager'), wp_basename($parent_file))) . '</h2>';
        } else {
            /* translators: %s: file name of the original image. */
            echo '<h2 id="' . esc_attr($heading_id) . '">' . esc_html(sprintf(__('Original file (not in the media library): %s', 'honeill-media-duplicate-manager'), wp_basename(substr($parent, 5)))) . '</h2>';
        }
        /* translators: 1: number of thumbnail records, 2: disk space they use. */
        echo '<p class="honeill-muted">' . esc_html(sprintf(_n('%1$d thumbnail record, using %2$s.', '%1$d thumbnail records, using %2$s.', count($ids), 'honeill-media-duplicate-manager'), count($ids), size_format($bytes, 1) ?: '0 B')) . '</p>';
        echo '</div>';
        /* translators: %d: number of images in this family. */
        echo '<span class="honeill-badge">' . esc_html(sprintf(_n('%d record', '%d records', count($ids), 'honeill-media-duplicate-manager'), count($ids))) . '</span>';
        echo '</div>';

        echo '<div class="honeill-family__body">';
        if ($parent_id) {
            echo '<div class="honeill-family__parent">' . wp_get_attachment_image($parent_id, 'thumbnail', false, array('loading' => 'lazy')) . '</div>';
        }
        echo '<ul class="honeill-family__list">';
        foreach (array_slice($ids, 0, 30) as $id) {
            $file = (string) get_attached_file($id);
            echo '<li><code>' . esc_html(wp_basename($file)) . '</code> <span class="honeill-muted">#' . esc_html((string) $id) . '</span></li>';
        }
        if (count($ids) > 30) {
            /* translators: %d: number of further records not listed. */
            echo '<li class="honeill-muted">' . esc_html(sprintf(__('…and %d more', 'honeill-media-duplicate-manager'), count($ids) - 30)) . '</li>';
        }
        echo '</ul></div>';

        if ($needs_meta) {
            echo '<p class="honeill-card__warning">' . esc_html__('The original has no image details (metadata), so WordPress can\'t make or list its resized copies. Regenerate them before removing these records.', 'honeill-media-duplicate-manager') . '</p>';
        }

        echo '<div class="honeill-actions">';
        if ($needs_meta) {
            self::render_family_action($parent, 'regenerate', __('Regenerate the original\'s image details', 'honeill-media-duplicate-manager'), 'secondary');
        }
        if ($parent_id) {
            self::render_family_action($parent, 'keep', __('Remove these records, keep the files', 'honeill-media-duplicate-manager'), 'primary');
            if (self::get_delete_mode() === 'delete') {
                self::render_family_action($parent, 'delete', __('Remove these records and delete unneeded files', 'honeill-media-duplicate-manager'), 'secondary');
            }
        } else {
            self::render_family_action($parent, 'keep', __('Remove the records that aren\'t used anywhere, keep the files', 'honeill-media-duplicate-manager'), 'secondary');
        }
        echo '</div></section>';
    }

    private static function render_family_action(string $parent, string $task, string $label, string $style): void
    {
        $confirm = array(
            'regenerate' => __('Regenerate the image details and resized copies of this original?', 'honeill-media-duplicate-manager'),
            'keep' => __('Remove these attachment records? References to them are moved to the original first, and their files stay on disk.', 'honeill-media-duplicate-manager'),
            'delete' => __('Remove these attachment records and delete their files? References are moved to the original first. Files that the original still uses as its own resized copies are kept. This cannot be undone.', 'honeill-media-duplicate-manager'),
        );

        echo '<form class="honeill-ajax-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-ajax-action="honeill_mdm_thumbnails" data-confirm="' . esc_attr($confirm[$task]) . '">';
        self::nonce_field('honeill_mdm_thumbnails');
        echo '<input type="hidden" name="action" value="honeill_mdm_thumbnails">';
        echo '<input type="hidden" name="parent" value="' . esc_attr($parent) . '">';
        echo '<input type="hidden" name="task" value="' . esc_attr($task) . '">';
        submit_button($label, $style, 'submit', false, array('id' => ''));
        echo '</form>';
    }

    /**
     * Act on one family: regenerate the original's metadata, or remove the thumbnail records
     * (repointing their references to the original first), keeping or deleting their files.
     *
     * With a deadline it stops once time is up and reports "more", so the next request carries on.
     *
     * @return array{type:string,message:string,remove:bool,freed:int,more:bool}
     */
    private static function run_family_task(string $parent, string $task, float $deadline = 0.0): array
    {
        $families = self::get_variant_families();
        if (!isset($families[$parent])) {
            return array('type' => 'error', 'message' => __('Those records have already been dealt with. Reload the page.', 'honeill-media-duplicate-manager'), 'remove' => true, 'freed' => 0, 'more' => false);
        }
        $ids = $families[$parent];
        $parent_id = ctype_digit($parent) ? (int) $parent : 0;

        if ($task === 'regenerate') {
            $ok = $parent_id && self::regenerate_metadata($parent_id);
            return array(
                'type' => $ok ? 'success' : 'error',
                'message' => $ok ? __('The original\'s image details and resized copies were regenerated.', 'honeill-media-duplicate-manager') : __('The original\'s image details could not be regenerated. Its file may be missing or damaged.', 'honeill-media-duplicate-manager'),
                'remove' => false,
                'freed' => 0,
                'more' => false,
            );
        }

        $delete_files = $task === 'delete' && self::get_delete_mode() === 'delete' && $parent_id;
        $removed = 0;
        $deleted_files = 0;
        $kept_used = 0;
        $freed = 0;
        $refs = 0;
        $more = false;

        foreach ($ids as $id) {
            if ($deadline > 0 && $removed > 0 && microtime(true) >= $deadline) {
                $more = true;
                break;
            }
            if ((string) get_post_meta($id, self::VARIANT_META, true) !== $parent || get_post_type($id) !== 'attachment') {
                continue;
            }

            if (!$parent_id) {
                // No original in the library to move references to: only unused records can go.
                if (self::still_used($id, true) > 0) {
                    $kept_used++;
                    continue;
                }
                self::detach_files($id);
                wp_delete_attachment($id, true);
                $removed++;
                continue;
            }

            $file = (string) get_attached_file($id);
            $can_delete_file = $delete_files && $file !== '' && file_exists($file) && self::variant_file_is_unneeded($id, $parent_id, $file);

            // Keeping the file keeps its URL working, so only attachment IDs need moving.
            $refs += self::replace_attachment_references($id, $parent_id, false, false, !$can_delete_file);
            $refs += self::update_yoast_indexables($id, $parent_id);

            // Anything that couldn't be moved to the original keeps this record. When the file stays, links
            // to it keep working, so only references to the record itself count.
            if (self::still_used($id, !$can_delete_file) > 0) {
                delete_transient('honeill_mdm_usage_' . $id);
                $kept_used++;
                continue;
            }

            if ($can_delete_file) {
                $size = (int) filesize($file);
                self::release_shared_files($id);
                wp_delete_attachment($id, true);
                if (!file_exists($file)) {
                    $freed += $size;
                    $deleted_files++;
                }
            } else {
                self::detach_files($id);
                wp_delete_attachment($id, true);
            }
            delete_transient('honeill_mdm_usage_' . $id);
            $removed++;
        }
        delete_transient('honeill_mdm_usage_' . $parent_id);
        self::flush_elementor_css();

        /* translators: %d: number of attachment records removed. */
        $parts = array(sprintf(_n('%d thumbnail record was removed.', '%d thumbnail records were removed.', $removed, 'honeill-media-duplicate-manager'), $removed));
        if ($delete_files) {
            /* translators: 1: number of files deleted, 2: disk space freed. */
            $parts[] = sprintf(_n('%1$d file was deleted, freeing %2$s.', '%1$d files were deleted, freeing %2$s.', $deleted_files, 'honeill-media-duplicate-manager'), $deleted_files, size_format($freed, 1) ?: '0 B');
        }
        if ($refs > 0) {
            /* translators: %d: number of references moved to the original. */
            $parts[] = sprintf(_n('%d reference was moved to the original.', '%d references were moved to the original.', $refs, 'honeill-media-duplicate-manager'), $refs);
        }
        if ($kept_used > 0) {
            /* translators: %d: number of records kept. */
            $parts[] = sprintf(_n('%d record was kept because something still uses it that couldn\'t be moved to the original.', '%d records were kept because something still uses them that couldn\'t be moved to the original.', $kept_used, 'honeill-media-duplicate-manager'), $kept_used);
        }

        if ($more) {
            $parts[] = __('There are more to do: carrying on.', 'honeill-media-duplicate-manager');
        }

        self::add_space_freed($freed, 'thumbnails', $removed);

        return array('type' => $kept_used ? 'warning' : 'success', 'message' => implode(' ', $parts), 'remove' => $kept_used === 0 && !$more, 'freed' => $freed, 'more' => $more);
    }

    /**
     * A thumbnail's file can only be deleted if nothing else needs it: not the original's own file or
     * one of its generated sizes (after regenerating, "photo-300x200.jpg" may be both), and not the file
     * of any other attachment.
     */
    private static function variant_file_is_unneeded(int $id, int $parent_id, string $file): bool
    {
        $file = wp_normalize_path($file);
        $parent_file = wp_normalize_path((string) get_attached_file($parent_id));
        if ($file === $parent_file) {
            return false;
        }

        $meta = wp_get_attachment_metadata($parent_id);
        $dir = dirname($parent_file);
        if (is_array($meta)) {
            foreach ((array) ($meta['sizes'] ?? array()) as $size) {
                if (!empty($size['file']) && wp_normalize_path($dir . '/' . $size['file']) === $file) {
                    return false;
                }
            }
            if (!empty($meta['original_image']) && wp_normalize_path($dir . '/' . $meta['original_image']) === $file) {
                return false;
            }
        }

        $relative = (string) get_post_meta($id, '_wp_attached_file', true);
        return self::attachment_id_for_file($relative, $id) === 0;
    }

    private static function regenerate_metadata(int $attachment_id): bool
    {
        $file = (string) get_attached_file($attachment_id);
        if ($file === '' || !is_readable($file)) {
            return false;
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        $meta = wp_generate_attachment_metadata($attachment_id, $file);
        if (!is_array($meta) || empty($meta['width'])) {
            return false;
        }

        wp_update_attachment_metadata($attachment_id, $meta);
        delete_post_meta($attachment_id, self::VISUAL_SKIP_META); // worth fingerprinting again now
        return true;
    }

    /** Family actions without JavaScript. */
    public static function thumbnails_action(): void
    {
        self::verify_action('honeill_mdm_thumbnails');

        $result = self::run_family_task(self::post_text('parent'), self::post_key('task'), microtime(true) + self::SCAN_TIME_BUDGET);
        if ($result['more']) {
            $result['message'] = str_replace(__('There are more to do: carrying on.', 'honeill-media-duplicate-manager'), __('There are more to do: press the button again to carry on.', 'honeill-media-duplicate-manager'), $result['message']);
        }
        set_transient('honeill_mdm_message_' . get_current_user_id(), array('type' => $result['type'], 'text' => $result['message']), MINUTE_IN_SECONDS);

        wp_safe_redirect(self::admin_url('thumbnails', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    /** Family actions in the background. */
    public static function ajax_thumbnails(): void
    {
        self::verify_ajax('honeill_mdm_thumbnails');

        $result = self::run_family_task(self::post_text('parent'), self::post_key('task'), microtime(true) + self::MERGE_TIME_BUDGET);
        if ($result['type'] === 'error') {
            wp_send_json_error($result);
        }
        wp_send_json_success($result);
    }

    /**
     * The next family for a bulk action, run in the background until none are left. The page sends back
     * the families it has already handled so none is done twice.
     */
    public static function ajax_thumbnails_next(): void
    {
        self::verify_ajax('honeill_mdm_thumbnails');

        $task = self::post_key('task');
        if (!in_array($task, array('regenerate', 'keep', 'delete'), true)) {
            wp_send_json_error(array('message' => __('Unknown action.', 'honeill-media-duplicate-manager')));
        }

        $skip = array_flip(self::post_text_array('skip'));
        $families = array_diff_key(self::get_variant_families(), $skip);

        foreach (array_keys($families) as $parent) {
            $parent = (string) $parent;
            if ($task === 'regenerate') {
                $meta = ctype_digit($parent) ? wp_get_attachment_metadata((int) $parent) : null;
                if (!ctype_digit($parent) || (is_array($meta) && !empty($meta['width']))) {
                    continue; // nothing to regenerate
                }
            }
            if ($task === 'delete' && !ctype_digit($parent)) {
                continue;
            }

            $result = self::run_family_task($parent, $task, microtime(true) + self::MERGE_TIME_BUDGET);
            wp_send_json_success(array('finished' => false, 'parent' => $parent, 'remaining' => count($families) - 1) + $result);
        }

        wp_send_json_success(array('finished' => true));
    }

    /* ---------------------------------------------------------------------
     * Disk space, overview and unused media
     * ------------------------------------------------------------------- */

    /**
     * Every file on disk that belongs to an attachment: the main file, its generated sizes, the original
     * of a "scaled" upload and any backups from image edits.
     *
     * @return string[]
     */
    private static function attachment_files(int $id): array
    {
        $file = (string) get_attached_file($id);
        if ($file === '') {
            return array();
        }

        $dir = dirname($file);
        $files = array($file);
        $meta = wp_get_attachment_metadata($id);
        if (is_array($meta)) {
            foreach ((array) ($meta['sizes'] ?? array()) as $size) {
                if (!empty($size['file'])) {
                    $files[] = $dir . '/' . wp_basename($size['file']);
                }
            }
            if (!empty($meta['original_image'])) {
                $files[] = $dir . '/' . wp_basename((string) $meta['original_image']);
            }
        }
        $backups = get_post_meta($id, '_wp_attachment_backup_sizes', true);
        if (is_array($backups)) {
            foreach ($backups as $backup) {
                if (!empty($backup['file'])) {
                    $files[] = $dir . '/' . wp_basename($backup['file']);
                }
            }
        }

        return array_values(array_unique(array_map('wp_normalize_path', $files)));
    }

    /** @param string[] $files */
    private static function bytes_of(array $files): int
    {
        $bytes = 0;
        foreach ($files as $file) {
            if (is_file($file)) {
                $bytes += (int) filesize($file);
            }
        }
        return $bytes;
    }

    private static function attachment_bytes(int $id): int
    {
        return self::bytes_of(self::attachment_files($id));
    }

    /** Disk usage of an attachment, from the last measurement if there is one. */
    private static function stored_bytes(int $id): int
    {
        $stored = get_post_meta($id, self::BYTES_META, true);
        return $stored !== '' ? (int) $stored : self::attachment_bytes($id);
    }

    /** Attachments of every type (not just images) that haven't got $meta_key yet. */
    private static function get_attachments_without(string $meta_key, int $limit): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Batched scan query; progress must reflect live data.
        return array_map('absint', $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
            WHERE p.post_type = 'attachment'
                AND NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s)
            ORDER BY p.ID ASC LIMIT %d",
            $meta_key,
            $limit
        )));
    }

    private static function count_attachments(): int
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Live count for the overview.
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'attachment'");
    }

    /** Measure the disk space of every attachment (fast: file sizes only). */
    public static function scan_bytes(): void
    {
        self::verify_action('honeill_mdm_scan_bytes');
        self::survey_step(self::BYTES_META, self::SCAN_TIME_BUDGET);
        self::redirect_after_survey('overview', self::BYTES_META);
    }

    /**
     * Count where every attachment is used, with the same checks a merge uses to repoint references
     * (post content, all post meta including ACF fields, options, term and user meta). Slow on big sites,
     * so it runs in batches and the results are kept.
     */
    public static function scan_usage(): void
    {
        self::verify_action('honeill_mdm_scan_usage');
        self::survey_step(self::USAGE_META, self::SCAN_TIME_BUDGET);
        self::redirect_after_survey('unused', self::USAGE_META);
    }

    /** One time-boxed slice of a survey: disk usage (BYTES_META) or where attachments are used (USAGE_META). */
    private static function survey_step(string $meta_key, float $budget): int
    {
        $deadline = microtime(true) + $budget;
        if ($meta_key === self::USAGE_META) {
            return self::usage_survey_step($deadline);
        }
        $finished = 0;
        $chunk = $meta_key === self::BYTES_META ? 500 : self::get_batch_size();
        while (microtime(true) < $deadline) {
            $ids = self::get_attachments_without($meta_key, $chunk);
            if (!$ids) {
                break;
            }
            update_meta_cache('post', $ids);
            foreach ($ids as $id) {
                update_post_meta($id, $meta_key, self::attachment_bytes($id));
                $finished++;
                if (microtime(true) >= $deadline) {
                    break 2;
                }
            }
        }
        return $finished;
    }

    /**
     * One time-boxed slice of the usage check: a usage pass over the next batch of unchecked attachments,
     * carried on from where the last request stopped. Counts are saved when the pass has read everything.
     *
     * @return int Attachments finished.
     */
    private static function usage_survey_step(float $deadline): int
    {
        $state = get_option(self::OPT_USAGE_PASS, null);
        if (!is_array($state) || empty($state['ids']) || !isset($state['table'], $state['cursor'], $state['counts'])) {
            $ids = self::get_attachments_without(self::USAGE_META, self::USAGE_PASS_SIZE);
            if (!$ids) {
                delete_option(self::OPT_USAGE_PASS);
                return 0;
            }
            $state = self::new_usage_pass($ids, true);
        }

        if (!self::run_usage_pass($state, $deadline)) {
            update_option(self::OPT_USAGE_PASS, $state, false);
            return 0;
        }
        delete_option(self::OPT_USAGE_PASS);

        $finished = 0;
        foreach ($state['ids'] as $id) {
            if (get_post_type((int) $id) === 'attachment') {
                update_post_meta((int) $id, self::USAGE_META, (int) ($state['counts'][$id] ?? 0));
                $finished++;
            }
        }
        return $finished;
    }

    /**
     * Background "Scan all": one time-boxed slice of the named scan, then the progress the page
     * shows. Same capability and nonce as the scan's own form.
     */
    public static function ajax_scan_step(): void
    {
        $scan = self::post_key('scan');
        if (!in_array($scan, self::STEP_SCANS, true)) {
            wp_send_json_error(array('message' => __('Unknown scan.', 'honeill-media-duplicate-manager')), 400);
        }
        self::verify_ajax($scan);

        $budget = (float) self::STEP_TIME_BUDGET;
        switch ($scan) {
            case 'honeill_mdm_scan_exact':
                self::exact_step($budget);
                $total = self::count_image_attachments();
                $done = min($total, self::count_meta_rows(self::SHA_META));
                break;
            case 'honeill_mdm_scan_visual':
                self::visual_step($budget);
                $total = self::count_image_attachments();
                $done = min($total, self::count_meta_rows(self::VISUAL_META) + self::count_meta_rows(self::VISUAL_SKIP_META));
                break;
            case 'honeill_mdm_scan_thumbnails':
                self::thumbnails_step($budget);
                $total = self::count_variant_candidates();
                $done = min($total, self::count_meta_rows(self::VARIANT_META));
                break;
            default:
                $meta = $scan === 'honeill_mdm_scan_bytes' ? self::BYTES_META : self::USAGE_META;
                self::survey_step($meta, $budget);
                $total = self::count_attachments();
                $done = min($total, self::count_meta_rows($meta));
        }

        wp_send_json_success(array('done' => $done, 'total' => $total, 'remaining' => max(0, $total - $done)));
    }

    private static function redirect_after_survey(string $tab, string $meta_key): void
    {
        $remaining = self::count_attachments() - self::count_meta_rows($meta_key);
        $args = array('honeill_mdm_notice' => $remaining > 0 ? 'survey_batch' : 'scan_complete');
        if ($remaining > 0 && self::post_flag('scan_all')) {
            $args['honeill_mdm_auto'] = 1;
        }
        wp_safe_redirect(self::admin_url($tab, $args));
        exit;
    }

    /** Forget stored usage counts, so the usage check starts again. */
    public static function reset_usage(): void
    {
        self::verify_action('honeill_mdm_reset_usage');
        delete_post_meta_by_key(self::USAGE_META);
        delete_option(self::OPT_USAGE_PASS);
        wp_safe_redirect(self::admin_url('unused', array('honeill_mdm_notice' => 'usage_reset')));
        exit;
    }

    /** A survey's progress bar and buttons (shared by disk usage and usage checks). */
    private static function render_survey_form(string $action, string $meta_key, string $label_done, string $button_next, string $button_all): bool
    {
        $total = self::count_attachments();
        $done = min($total, self::count_meta_rows($meta_key));
        $remaining = max(0, $total - $done);
        $auto = self::get_flag('honeill_mdm_auto') && $remaining > 0;
        $pct = $total > 0 ? (int) floor($done / $total * 100) : 100;

        echo '<form class="honeill-scan-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-honeill-scan="' . esc_attr($action) . '"' . ($auto ? ' data-honeill-autosubmit="1"' : '') . '>';
        self::nonce_field($action);
        echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
        if ($auto) {
            echo '<input type="hidden" name="scan_all" value="1">';
        }
        echo '<div class="honeill-progress" aria-hidden="true"><span style="width:' . esc_attr((string) $pct) . '%"></span></div>';
        echo '<p><strong class="honeill-scan-count" data-label="' . esc_attr($label_done) . '">' . esc_html(sprintf($label_done, number_format_i18n($done), number_format_i18n($total))) . '</strong></p>';
        if ($remaining > 0) {
            submit_button($button_next, 'secondary', 'submit', false, array('id' => ''));
            echo ' ';
            submit_button($button_all, 'primary', 'scan_all', false, array('id' => ''));
        }
        echo '<p class="honeill-scan-status" role="status"></p>';
        echo '</form>';

        return $remaining === 0;
    }

    private static function render_overview_tab(): void
    {
        global $wpdb;

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Overview', 'honeill-media-duplicate-manager') . '</h2>';
        /* translators: 1: attachments measured, 2: total attachments. */
        $measured = self::render_survey_form('honeill_mdm_scan_bytes', self::BYTES_META, __('Disk usage measured for %1$s of %2$s attachments', 'honeill-media-duplicate-manager'), __('Measure next batch', 'honeill-media-duplicate-manager'), __('Measure all', 'honeill-media-duplicate-manager'));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Summary figures for the overview.
        $total_bytes = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(CAST(meta_value AS UNSIGNED)), 0) FROM {$wpdb->postmeta} WHERE meta_key = %s", self::BYTES_META));
        $unused = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CAST(b.meta_value AS UNSIGNED)), 0) AS bytes
            FROM {$wpdb->postmeta} u LEFT JOIN {$wpdb->postmeta} b ON b.post_id = u.post_id AND b.meta_key = %s
            WHERE u.meta_key = %s AND u.meta_value = '0'",
            self::BYTES_META,
            self::USAGE_META
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        echo '<div class="honeill-stats">';
        self::render_stat(__('Attachments', 'honeill-media-duplicate-manager'), number_format_i18n(self::count_attachments()), '');
        self::render_stat(__('Disk used by attachments', 'honeill-media-duplicate-manager'), size_format($total_bytes, 1) ?: '0 B', $measured ? '' : __('so far — measuring isn\'t finished', 'honeill-media-duplicate-manager'));
        self::render_stat(__('Freed by this plugin', 'honeill-media-duplicate-manager'), size_format((int) get_option(self::OPT_FREED, 0), 1) ?: '0 B', __('running total', 'honeill-media-duplicate-manager'));
        echo '</div></section>';

        // Grouping a big library takes a few seconds, so the estimates are kept until something changes.
        $state = md5(implode('|', array(self::count_meta_rows(self::SHA_META), self::count_meta_rows(self::VISUAL_META), count(self::get_dismissed_sets()), (int) get_option(self::OPT_FREED, 0), self::count_attachments(), self::get_visual_distance())));
        $savings = get_transient('honeill_mdm_overview');
        if (!is_array($savings) || ($savings['state'] ?? '') !== $state) {
            $capped = false;
            $savings = array(
                'state' => $state,
                'exact' => self::potential_savings(self::get_exact_duplicate_groups()),
                'similar' => self::potential_savings(self::get_similar_groups(self::get_visual_distance(), $capped)),
            );
            set_transient('honeill_mdm_overview', $savings, DAY_IN_SECONDS);
        }

        $categories = array(
            'exact' => array(__('Exact duplicates', 'honeill-media-duplicate-manager'), $savings['exact'], __('Byte-for-byte copies. Safe to merge.', 'honeill-media-duplicate-manager')),
            'similar' => array(__('Similar images', 'honeill-media-duplicate-manager'), $savings['similar'], __('Review each group by eye before merging.', 'honeill-media-duplicate-manager')),
        );
        $thumbs = self::variant_totals();
        $categories['thumbnails'] = array(__('Imported thumbnails', 'honeill-media-duplicate-manager'), array('count' => $thumbs['count'], 'bytes' => $thumbs['bytes']), __('Up to this much, if the files are deleted too.', 'honeill-media-duplicate-manager'));
        $categories['unused'] = array(__('Unused media', 'honeill-media-duplicate-manager'), array('count' => $unused ? (int) $unused->total : 0, 'bytes' => $unused ? (int) $unused->bytes : 0), __('Attachments with no references found. Check before deleting.', 'honeill-media-duplicate-manager'));

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('What could be freed', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p class="honeill-muted">' . esc_html__('Estimates from the latest scans. An image can be in more than one category, so the figures can overlap. Run a scan on its tab to fill in a category.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<table class="widefat striped honeill-overview"><thead><tr>';
        echo '<th scope="col">' . esc_html__('Category', 'honeill-media-duplicate-manager') . '</th>';
        echo '<th scope="col">' . esc_html__('Attachments that could go', 'honeill-media-duplicate-manager') . '</th>';
        echo '<th scope="col">' . esc_html__('Space', 'honeill-media-duplicate-manager') . '</th>';
        echo '<th scope="col">' . esc_html__('Notes', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
        foreach ($categories as $tab => $row) {
            echo '<tr><th scope="row"><a href="' . esc_url(self::admin_url($tab)) . '">' . esc_html($row[0]) . '</a></th>';
            echo '<td>' . esc_html(number_format_i18n($row[1]['count'])) . '</td>';
            echo '<td>' . esc_html(size_format($row[1]['bytes'], 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html($row[2]) . '</td></tr>';
        }
        echo '</tbody></table></section>';

        self::render_history_panel();
    }

    /** What has been cleaned up and when: totals for 30 days and all time, and the latest runs. */
    private static function render_history_panel(): void
    {
        $history = self::cleanup_history();
        $month = self::cleanup_totals(time() - 30 * DAY_IN_SECONDS);
        $labels = array(
            'merge' => __('Duplicates merged', 'honeill-media-duplicate-manager'),
            'repoint' => __('Duplicates repointed (files kept)', 'honeill-media-duplicate-manager'),
            'unused' => __('Unused media deleted', 'honeill-media-duplicate-manager'),
            'thumbnails' => __('Imported thumbnails cleaned up', 'honeill-media-duplicate-manager'),
        );

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Clean-up history', 'honeill-media-duplicate-manager') . '</h2>';
        if (!$history) {
            echo '<p class="honeill-muted">' . esc_html__('Nothing cleaned up yet. Each merge, unused-media deletion and thumbnail clean-up will be listed here with the space it freed.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        echo '<div class="honeill-stats">';
        /* translators: %s: number of clean-ups. */
        self::render_stat(__('Freed in the last 30 days', 'honeill-media-duplicate-manager'), size_format($month['bytes'], 1) ?: '0 B', sprintf(_n('%s clean-up', '%s clean-ups', $month['runs'], 'honeill-media-duplicate-manager'), number_format_i18n($month['runs'])));
        self::render_stat(__('Records removed in the last 30 days', 'honeill-media-duplicate-manager'), number_format_i18n($month['count']), '');
        echo '</div>';
        echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Latest clean-ups, newest first', 'honeill-media-duplicate-manager') . '</caption><thead><tr>';
        echo '<th scope="col">' . esc_html__('When', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('What', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Records', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Space freed', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('By', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
        foreach (array_slice($history, 0, 10) as $entry) {
            $user = !empty($entry['user']) ? get_userdata((int) $entry['user']) : false;
            echo '<tr><td>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $entry['time'])) . '</td>';
            echo '<td>' . esc_html($labels[$entry['type']] ?? $entry['type']) . '</td>';
            echo '<td>' . esc_html(number_format_i18n((int) $entry['count'])) . '</td>';
            echo '<td>' . esc_html(size_format((int) $entry['bytes'], 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html($user ? $user->display_name : '—') . '</td></tr>';
        }
        echo '</tbody></table></section>';
    }

    /* ---------------------------------------------------------------------
     * Diagnostics: the plugin's own activity and error log
     * ------------------------------------------------------------------- */

    public static function schedule_prune(): void
    {
        if (!wp_next_scheduled('honeill_media_duplicate_manager_prune')) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'honeill_media_duplicate_manager_prune');
        }
    }

    private static function render_diagnostics_tab(): void
    {
        $L = 'Honeill_Media_Duplicate_Manager_Logger';
        $level = $L::level();
        $setting = get_option('honeill_media_duplicate_manager_log_level', array());
        $names = array(1 => __('Error', 'honeill-media-duplicate-manager'), 2 => __('Warning', 'honeill-media-duplicate-manager'), 3 => __('Info', 'honeill-media-duplicate-manager'), 4 => __('Debug', 'honeill-media-duplicate-manager'));

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Diagnostics', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p class="honeill-muted">' . esc_html__('What the plugin has been doing and anything that went wrong: scan batches, images that couldn\'t be read, merges that skipped images, deletions WordPress refused.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('honeill_mdm_diagnostics', '_honeill_mdm_level_nonce');
        echo '<input type="hidden" name="action" value="honeill_mdm_diagnostics">';
        echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="honeill-mdm-log-level">' . esc_html__('What to record', 'honeill-media-duplicate-manager') . '</label></th><td><select id="honeill-mdm-log-level" name="level">';
        foreach ($L::levels() as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '"' . selected($level, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        if ($level === $L::DEBUG && !empty($setting['until'])) {
            /* translators: %s: date and time. */
            echo '<p class="description">' . esc_html(sprintf(__('Debug logging switches itself off at %s.', 'honeill-media-duplicate-manager'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $setting['until']))) . '</p>';
        } else {
            echo '<p class="description">' . esc_html__('Entries are kept for 30 days (at most 1,000). "Errors, warnings and activity" also records every scan batch and clean-up.', 'honeill-media-duplicate-manager') . '</p>';
        }
        echo '</td></tr></table>';
        submit_button(__('Save', 'honeill-media-duplicate-manager'), 'primary', 'submit', false, array('id' => 'honeill-mdm-log-save'));
        echo '</form></section>';

        $entries = $L::entries($L::DEBUG, 200);
        echo '<section class="honeill-panel"><h2>' . esc_html__('Recent entries', 'honeill-media-duplicate-manager') . '</h2>';
        if (!$entries) {
            echo '<p>' . esc_html__('Nothing recorded yet. Problems with scans, merges and deletions will appear here.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Diagnostic entries, newest first', 'honeill-media-duplicate-manager') . '</caption><thead><tr><th scope="col">' . esc_html__('Time', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Level', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Message', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
        foreach ($entries as $row) {
            $time = strtotime($row->logged_at . ' UTC');
            echo '<tr><td>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time ? $time : 0)) . '</td><td>' . esc_html($names[(int) $row->level] ?? '') . '</td><td>' . esc_html($row->message) . ' <code>' . esc_html($row->code) . '</code>';
            if ($row->context !== '[]' && $row->context !== '') {
                echo '<details><summary>' . esc_html__('Details', 'honeill-media-duplicate-manager') . '</summary><pre style="white-space:pre-wrap">' . esc_html((string) wp_json_encode(json_decode($row->context, true), JSON_PRETTY_PRINT)) . '</pre></details>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<h3>' . esc_html__('Copy for support', 'honeill-media-duplicate-manager') . '</h3>';
        echo '<p><label for="honeill-mdm-log-export">' . esc_html__('The diagnostics as plain text.', 'honeill-media-duplicate-manager') . '</label></p>';
        echo '<textarea id="honeill-mdm-log-export" class="large-text code" rows="8" readonly>' . esc_textarea('Honeill Media Duplicate Manager ' . self::VERSION . ', WordPress ' . get_bloginfo('version') . ', PHP ' . PHP_VERSION . ', image library: ' . self::image_library() . "\n" . $L::export()) . '</textarea>';
        echo '<div class="honeill-diag-actions" style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:8px 0 0"><button type="button" class="button" data-honeill-copy="honeill-mdm-log-export">' . esc_html__('Copy to clipboard', 'honeill-media-duplicate-manager') . '</button><span role="status" class="honeill-copied"></span>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Delete every diagnostic entry? Your media and scan results aren\'t affected.', 'honeill-media-duplicate-manager') . '">';
        wp_nonce_field('honeill_mdm_diagnostics', '_honeill_mdm_clear_nonce');
        echo '<input type="hidden" name="action" value="honeill_mdm_diagnostics"><input type="hidden" name="clear" value="1">';
        submit_button(__('Clear diagnostics', 'honeill-media-duplicate-manager'), 'delete', 'submit', false, array('id' => 'honeill-mdm-log-clear'));
        echo '</form></div></section>';
    }

    public static function save_diagnostics(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'honeill-media-duplicate-manager'));
        }
        check_admin_referer('honeill_mdm_diagnostics', isset($_POST['_honeill_mdm_clear_nonce']) ? '_honeill_mdm_clear_nonce' : '_honeill_mdm_level_nonce');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
        if (isset($_POST['clear'])) {
            Honeill_Media_Duplicate_Manager_Logger::clear();
        } else {
            Honeill_Media_Duplicate_Manager_Logger::set_level(isset($_POST['level']) ? absint($_POST['level']) : Honeill_Media_Duplicate_Manager_Logger::WARNING);
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        wp_safe_redirect(self::admin_url('diagnostics'));
        exit;
    }

    /** "Imagick", "GD" or "none": what similar-image scans can use. */
    public static function image_library(): string
    {
        if (extension_loaded('imagick') && class_exists('Imagick')) {
            return 'Imagick';
        }
        return function_exists('imagecreatefromstring') ? 'GD' : 'none';
    }

    public static function site_health_tests(array $tests): array
    {
        $tests['direct']['honeill_media_duplicate_manager'] = array(
            'label' => __('Honeill Media Duplicate Manager', 'honeill-media-duplicate-manager'),
            'test' => array(__CLASS__, 'site_health'),
        );
        return $tests;
    }

    /** @return array<string,mixed> */
    public static function site_health(): array
    {
        $result = array(
            'label' => __('Honeill Media Duplicate Manager can scan your media library', 'honeill-media-duplicate-manager'),
            'status' => 'good',
            'badge' => array('label' => __('Media', 'honeill-media-duplicate-manager'), 'color' => 'blue'),
            /* translators: %s: Imagick or GD. */
            'description' => '<p>' . esc_html(sprintf(__('Exact and similar-image scans both work. Similar images are compared with %s.', 'honeill-media-duplicate-manager'), self::image_library())) . '</p>',
            'actions' => '<p><a href="' . esc_url(self::admin_url('overview')) . '">' . esc_html__('Open Media Duplicate Manager', 'honeill-media-duplicate-manager') . '</a></p>',
            'test' => 'honeill_media_duplicate_manager',
        );
        $errors = Honeill_Media_Duplicate_Manager_Logger::count_since(Honeill_Media_Duplicate_Manager_Logger::ERROR, time() - DAY_IN_SECONDS);
        if (self::image_library() === 'none') {
            $result['status'] = 'recommended';
            $result['label'] = __('Honeill Media Duplicate Manager can\'t find similar images on this server', 'honeill-media-duplicate-manager');
            $result['description'] = '<p>' . esc_html__('Neither the GD nor the Imagick PHP extension is available, so similar-image scans skip every image. Exact-duplicate scans still work. Ask your host to enable GD or Imagick.', 'honeill-media-duplicate-manager') . '</p>';
        } elseif ($errors > 0) {
            $result['status'] = 'recommended';
            /* translators: %d: number of errors. */
            $result['label'] = sprintf(_n('Media Duplicate Manager hit %d problem in the last 24 hours', 'Media Duplicate Manager hit %d problems in the last 24 hours', $errors, 'honeill-media-duplicate-manager'), $errors);
            $result['description'] = '<p>' . esc_html__('The Diagnostics tab explains what happened and what to do.', 'honeill-media-duplicate-manager') . '</p>';
            $result['actions'] = '<p><a href="' . esc_url(self::admin_url('diagnostics')) . '">' . esc_html__('Open Diagnostics', 'honeill-media-duplicate-manager') . '</a></p>';
        }
        return $result;
    }

    /**
     * The feature counts sent with usage statistics, only when the site agreed to share them. Totals
     * only: never file names, image addresses or who ran a clean-up.
     *
     * @param array<string,mixed> $metrics
     * @return array<string,mixed>
     */
    public static function telemetry_metrics($metrics): array
    {
        $month = self::cleanup_totals(time() - 30 * DAY_IN_SECONDS);
        $library = self::image_library();

        return array_merge((array) $metrics, array(
            'images_indexed' => self::count_meta_rows(self::SHA_META),
            'cleanups_30d' => $month['runs'],
            'records_removed_30d' => $month['count'],
            'bytes_freed_30d' => $month['bytes'],
            'bytes_freed_total' => (int) get_option(self::OPT_FREED, 0),
            'delete_mode' => self::get_delete_mode(),
            'image_library' => $library,
        ));
    }

    /** @return array<string,mixed> figures for WP-CLI and integrations */
    public static function stats(): array
    {
        $all = self::cleanup_totals(0);
        $month = self::cleanup_totals(time() - 30 * DAY_IN_SECONDS);
        return array(
            'attachments' => self::count_attachments(),
            'freed_total_bytes' => (int) get_option(self::OPT_FREED, 0),
            'freed_30_days_bytes' => $month['bytes'],
            'cleanups_30_days' => $month['runs'],
            'records_removed_recorded' => $all['count'],
            'image_library' => self::image_library(),
        );
    }

    private static function render_stat(string $label, string $value, string $note): void
    {
        echo '<div class="honeill-stat"><span class="honeill-stat__label">' . esc_html($label) . '</span><span class="honeill-stat__value">' . esc_html($value) . '</span>';
        if ($note !== '') {
            echo '<span class="honeill-stat__note">' . esc_html($note) . '</span>';
        }
        echo '</div>';
    }

    /**
     * What merging every group would free: every image except the one kept (the largest is assumed
     * kept, so the estimate errs low).
     *
     * @param array<string,int[]> $groups
     * @return array{count:int,bytes:int}
     */
    private static function potential_savings(array $groups): array
    {
        $count = 0;
        $bytes = 0;
        foreach ($groups as $ids) {
            $sizes = array_map(array(__CLASS__, 'stored_bytes'), $ids);
            rsort($sizes);
            array_shift($sizes);
            $count += count($sizes);
            $bytes += array_sum($sizes);
        }
        return array('count' => $count, 'bytes' => $bytes);
    }

    private static function render_unused_tab(): void
    {
        global $wpdb;

        echo '<section class="honeill-panel">';
        echo '<h2>' . esc_html__('Unused media', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p>' . esc_html__('Attachments that no post, page, field or setting refers to, found with the same checks a merge uses to repoint references: post content (including resized copies), all post meta (including ACF fields in repeaters, flexible content and options pages), options, and term and user meta.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<p class="honeill-card__warning">' . esc_html__('"Unused" means no reference was found, not that it is safe to delete. Images can also be used by theme files, CSS, custom database tables, other websites or emails, and some page builders store images in ways that can\'t be checked. Look through the list before deleting anything, and keep a backup.', 'honeill-media-duplicate-manager') . '</p>';
        /* translators: 1: attachments checked, 2: total attachments. */
        $complete = self::render_survey_form('honeill_mdm_scan_usage', self::USAGE_META, __('Usage checked for %1$s of %2$s attachments', 'honeill-media-duplicate-manager'), __('Check next batch', 'honeill-media-duplicate-manager'), __('Check all remaining', 'honeill-media-duplicate-manager'));

        echo '<form class="honeill-reset-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Forget every stored usage count and check all attachments again?', 'honeill-media-duplicate-manager') . '">';
        self::nonce_field('honeill_mdm_reset_usage');
        echo '<input type="hidden" name="action" value="honeill_mdm_reset_usage">';
        echo '<p class="honeill-muted">' . esc_html__('Usage counts are kept until you check again, and refreshed for images you merge or delete here. After editing a lot of content, start again.', 'honeill-media-duplicate-manager') . ' ';
        submit_button(__('Check usage again from the start', 'honeill-media-duplicate-manager'), 'link', 'submit', false, array('id' => ''));
        echo '</p></form>';
        echo '</section>';

        $per_page = 50;
        $page = max(1, self::get_int('paged') ?: 1);

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin listing over this plugin's scan results.
        $summary = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(CAST(b.meta_value AS UNSIGNED)), 0) AS bytes
            FROM {$wpdb->postmeta} u LEFT JOIN {$wpdb->postmeta} b ON b.post_id = u.post_id AND b.meta_key = %s
            WHERE u.meta_key = %s AND u.meta_value = '0'",
            self::BYTES_META,
            self::USAGE_META
        ));
        $ids = array_map('absint', $wpdb->get_col($wpdb->prepare(
            "SELECT u.post_id FROM {$wpdb->postmeta} u
            LEFT JOIN {$wpdb->postmeta} b ON b.post_id = u.post_id AND b.meta_key = %s
            WHERE u.meta_key = %s AND u.meta_value = '0'
            ORDER BY CAST(b.meta_value AS UNSIGNED) DESC, u.post_id ASC LIMIT %d OFFSET %d",
            self::BYTES_META,
            self::USAGE_META,
            $per_page,
            ($page - 1) * $per_page
        )));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        $total = $summary ? (int) $summary->total : 0;
        if ($total === 0) {
            echo '<section class="honeill-empty"><p>' . esc_html($complete ? __('No unused attachments found.', 'honeill-media-duplicate-manager') : __('Run the usage check above to find unused attachments.', 'honeill-media-duplicate-manager')) . '</p></section>';
            return;
        }

        echo '<section class="honeill-panel">';
        /* translators: 1: number of attachments, 2: disk space they use. */
        echo '<h2>' . esc_html(sprintf(_n('%1$s unused attachment, using %2$s', '%1$s unused attachments, using %2$s', $total, 'honeill-media-duplicate-manager'), number_format_i18n($total), size_format((int) $summary->bytes, 1) ?: '0 B')) . '</h2>';
        if (!$complete) {
            echo '<p class="honeill-muted">' . esc_html__('The usage check hasn\'t finished, so there may be more.', 'honeill-media-duplicate-manager') . '</p>';
        }

        $can_delete = self::get_delete_mode() === 'delete';
        echo '<form class="honeill-unused-form" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-ajax-action="honeill_mdm_delete_unused">';
        self::nonce_field('honeill_mdm_delete_unused');
        echo '<input type="hidden" name="action" value="honeill_mdm_delete_unused">';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<td class="check-column">' . ($can_delete ? '<input type="checkbox" class="honeill-unused-all" aria-label="' . esc_attr__('Select all on this page', 'honeill-media-duplicate-manager') . '">' : '') . '</td>';
        foreach (array(__('Image', 'honeill-media-duplicate-manager'), __('File', 'honeill-media-duplicate-manager'), __('Space', 'honeill-media-duplicate-manager'), __('Uploaded', 'honeill-media-duplicate-manager'), __('Uploaded to', 'honeill-media-duplicate-manager')) as $heading) {
            echo '<th scope="col">' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($ids as $id) {
            $file = (string) get_attached_file($id);
            $parent = (int) wp_get_post_parent_id($id);
            $edit = get_edit_post_link($id);
            echo '<tr data-id="' . esc_attr((string) $id) . '">';
            echo '<th scope="row" class="check-column">' . ($can_delete ? '<input type="checkbox" name="ids[]" value="' . esc_attr((string) $id) . '" aria-label="' . esc_attr(sprintf(/* translators: %s: file name. */ __('Select %s', 'honeill-media-duplicate-manager'), wp_basename($file))) . '">' : '') . '</th>';
            echo '<td class="honeill-unused__thumb">' . wp_get_attachment_image($id, array(60, 60), true, array('loading' => 'lazy')) . '</td>';
            echo '<td>' . ($edit ? '<a href="' . esc_url($edit) . '">' . esc_html(wp_basename($file)) . '</a>' : esc_html(wp_basename($file))) . '</td>';
            echo '<td>' . esc_html(size_format(self::stored_bytes($id), 1) ?: '0 B') . '</td>';
            echo '<td>' . esc_html((string) get_the_date('', $id)) . '</td>';
            echo '<td>' . ($parent ? '<a href="' . esc_url((string) get_edit_post_link($parent)) . '">' . esc_html(get_the_title($parent) ?: '#' . $parent) . '</a>' : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';

        if ($can_delete) {
            echo '<p class="honeill-actions">';
            submit_button(self::uses_trash() ? __('Move selected to the bin', 'honeill-media-duplicate-manager') : __('Delete selected permanently', 'honeill-media-duplicate-manager'), 'delete', 'submit', false, array('id' => ''));
            echo ' <span class="honeill-muted">' . esc_html__('Each one is checked again just before it is deleted, and skipped if a reference has appeared.', 'honeill-media-duplicate-manager') . '</span></p>';
        } else {
            echo '<p class="honeill-muted">' . esc_html__('Safe mode is on (Settings), so nothing can be deleted from here.', 'honeill-media-duplicate-manager') . '</p>';
        }
        echo '</form>';

        $pages = (int) ceil($total / $per_page);
        self::render_pagination('unused', $page, $pages);
        echo '</section>';
    }

    /**
     * Delete attachments the usage check found unused, after checking each one again right now.
     *
     * @param int[] $ids
     * @return array{deleted:int[],kept:int,freed:int}
     */
    private static function delete_unused(array $ids): array
    {
        $result = array('deleted' => array(), 'kept' => 0, 'freed' => 0);
        if (self::get_delete_mode() !== 'delete') {
            return $result;
        }

        $ids = array_values(array_filter(array_unique(array_map('absint', $ids)), static function (int $id): bool {
            return get_post_type($id) === 'attachment' && (string) get_post_meta($id, self::USAGE_META, true) === '0';
        }));
        // Checked again right now, all in one read of the site.
        $now = self::count_usage_batch($ids);

        foreach ($ids as $id) {
            $usage = (int) ($now[$id] ?? 0);
            if ($usage > 0) {
                update_post_meta($id, self::USAGE_META, $usage);
                $result['kept']++;
                continue;
            }

            // If another attachment points at the same file, remove only this record.
            $relative = (string) get_post_meta($id, '_wp_attached_file', true);
            $files = array();
            if ($relative !== '' && self::attachment_id_for_file($relative, $id)) {
                self::detach_files($id);
            } else {
                self::release_shared_files($id);
                $files = self::attachment_files($id);
            }
            $before = self::bytes_of($files);
            if (self::remove_attachment($id)) {
                $result['freed'] += $before - self::bytes_of($files);
                $result['deleted'][] = $id;
            } else {
                Honeill_Media_Duplicate_Manager_Logger::error('delete_failed', __('WordPress couldn\'t delete an unused attachment. Another plugin may be blocking deletion, or the database refused it.', 'honeill-media-duplicate-manager'), array('attachment' => $id));
            }
        }

        self::add_space_freed($result['freed'], 'unused', count($result['deleted']));
        return $result;
    }

    /** @param array{deleted:int[],kept:int,freed:int} $result */
    private static function delete_unused_message(array $result): string
    {
        $n = count($result['deleted']);
        /* translators: 1: number of attachments deleted, 2: disk space freed. */
        $text = sprintf(_n('%1$d unused attachment was deleted, freeing %2$s.', '%1$d unused attachments were deleted, freeing %2$s.', $n, 'honeill-media-duplicate-manager'), $n, size_format($result['freed'], 1) ?: '0 B');
        if ($result['kept'] > 0) {
            /* translators: %d: number of attachments kept. */
            $text .= ' ' . sprintf(_n('%d was kept because a reference to it was found.', '%d were kept because references to them were found.', $result['kept'], 'honeill-media-duplicate-manager'), $result['kept']);
        }
        return $text;
    }

    public static function delete_unused_action(): void
    {
        self::verify_action('honeill_mdm_delete_unused');

        $result = self::delete_unused(self::post_int_array('ids'));
        set_transient('honeill_mdm_message_' . get_current_user_id(), array('type' => $result['kept'] ? 'warning' : 'success', 'text' => self::delete_unused_message($result)), MINUTE_IN_SECONDS);

        wp_safe_redirect(self::admin_url('unused', array('honeill_mdm_notice' => 'message')));
        exit;
    }

    public static function ajax_delete_unused(): void
    {
        self::verify_ajax('honeill_mdm_delete_unused');

        $result = self::delete_unused(self::post_int_array('ids'));
        wp_send_json_success(array('deleted' => $result['deleted'], 'type' => $result['kept'] ? 'warning' : 'success', 'message' => self::delete_unused_message($result)));
    }

    /* ---------------------------------------------------------------------
     * Visual hashing (dHash) + distance
     * ------------------------------------------------------------------- */

    /** Pixel ceiling for decoding an image in memory (a 50 MP truecolor image needs ~200 MB in GD). */
    private const MAX_VISUAL_PIXELS = 50000000;

    /**
     * The file to fingerprint: the smallest generated size with the original's aspect ratio
     * (never a cropped thumbnail, which would hash a different picture), else the full file.
     */
    private static function visual_source_file(int $attachment_id, string &$reason = ''): string
    {
        $file = (string) get_attached_file($attachment_id);
        if ($file === '' || !is_readable($file)) {
            $reason = 'missing';
            return '';
        }

        $meta = wp_get_attachment_metadata($attachment_id);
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

        // No usable generated size (often no metadata at all): hash the file itself. Imagick can
        // shrink very large images while decoding, so only GD-only servers have to skip them.
        $dims = @getimagesize($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable/unsupported files simply aren't hashed
        if (is_array($dims) && ((int) $dims[0] * (int) $dims[1]) > self::MAX_VISUAL_PIXELS && !class_exists('Imagick')) {
            $reason = 'toolarge';
            return '';
        }

        return $file;
    }

    /**
     * A visual fingerprint: the dHash (64 bits as hex), plus how much detail the image has and its
     * rough colours, so flat logos and icons that hash alike can be told apart.
     *
     * @return array{hash:string,info:string}|null
     */
    private static function create_visual_fingerprint(string $file, string &$reason = ''): ?array
    {
        $grids = self::read_pixel_grids($file, $reason);
        if ($grids === null) {
            return null;
        }

        return array(
            'hash' => self::dhash_from_grid($grids['dhash']),
            'info' => self::detail_score($grids['stats']) . '|' . self::colour_signature($grids['stats']) . '|' . $grids['ratio'],
        );
    }

    /**
     * Decode the image once, with GD where it can, otherwise Imagick, and return two small RGB grids:
     * 9x8 for the dHash and 16x16 for the detail and colour measures.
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

        $dims = @getimagesize($file); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable/unsupported files simply aren't hashed
        $pixels = is_array($dims) ? (int) $dims[0] * (int) $dims[1] : 0;

        if ($pixels <= self::MAX_VISUAL_PIXELS) {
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
                $reason = $pixels > self::MAX_VISUAL_PIXELS ? 'toolarge' : 'corrupt';
                return null;
            }
        }

        if ($pixels > self::MAX_VISUAL_PIXELS) {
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
        return self::binary_string_to_hex($bits);
    }

    /** @param int[] $rgb */
    private static function brightness(array $rgb): int
    {
        return (int) round(($rgb[0] * 0.299) + ($rgb[1] * 0.587) + ($rgb[2] * 0.114));
    }

    /**
     * Shannon entropy of the greyscale histogram (16 bins), x100. Photos score around 300–400;
     * a logo on a plain background, an icon or a flat illustration scores well under 200.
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
     * Rough colours: the average colour of each quarter of the image, plus the average colour of its
     * foreground (pixels that stand out from the background, judged by the corners). The foreground
     * matters for logos and icons, where a small shape on white barely changes the quarter averages.
     * 15 colour channels, 2 hex digits each.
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
    private static function colour_distance(string $a, string $b): int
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

    private static function binary_string_to_hex(string $bits): string
    {
        $hex = '';
        foreach (str_split($bits, 4) as $chunk) {
            $hex .= dechex(bindec(str_pad($chunk, 4, '0')));
        }
        return $hex;
    }

    /** @return int[] */
    private static function hash_nibbles(string $hash): array
    {
        $nibbles = array();
        $len = strlen($hash);
        for ($i = 0; $i < $len; $i++) {
            $nibbles[] = hexdec($hash[$i]);
        }
        return $nibbles;
    }

    /** Hamming distance over precomputed nibble arrays, with early exit past the threshold. */
    private static function nibble_distance(array $a, array $b, int $ceiling): int
    {
        static $lookup = array(0, 1, 1, 2, 1, 2, 2, 3, 1, 2, 2, 3, 2, 3, 3, 4);

        $len_a = count($a);
        $len_b = count($b);
        $len = min($len_a, $len_b);
        $distance = abs($len_a - $len_b) * 4;

        for ($i = 0; $i < $len; $i++) {
            $distance += $lookup[$a[$i] ^ $b[$i]];
            if ($distance > $ceiling) {
                return $distance;
            }
        }

        return $distance;
    }

    private static function hamming_distance(string $hash_a, string $hash_b): int
    {
        return self::nibble_distance(self::hash_nibbles($hash_a), self::hash_nibbles($hash_b), PHP_INT_MAX);
    }

    /* ---------------------------------------------------------------------
     * Attachment queries / counts
     * ------------------------------------------------------------------- */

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

    /* ---------------------------------------------------------------------
     * Options / helpers
     * ------------------------------------------------------------------- */

    private static function get_visual_distance(): int
    {
        return (int) get_option(self::OPT_DISTANCE, self::DEFAULT_VISUAL_DISTANCE);
    }

    private static function get_batch_size(): int
    {
        return max(10, min(300, (int) get_option(self::OPT_BATCH, self::DEFAULT_BATCH_SIZE)));
    }

    private static function is_deep_usage(): bool
    {
        return (bool) get_option(self::OPT_DEEP_USAGE, 0);
    }

    private static function get_delete_mode(): string
    {
        // Safe mode unless the site has chosen deletion (sites that used the plugin before 0.12 keep deleting).
        return get_option(self::OPT_DELETE_MODE, 'repoint') === 'delete' ? 'delete' : 'repoint';
    }

    /** Whether deleted copies go to the bin (the site has turned on MEDIA_TRASH) rather than being deleted for good. */
    private static function uses_trash(): bool
    {
        return defined('MEDIA_TRASH') && MEDIA_TRASH;
    }

    /**
     * New installs start in safe mode. A site that already used the plugin and never chose a mode keeps
     * the old default (delete), so nothing changes for it.
     */
    public static function maybe_upgrade(): void
    {
        $stored = (string) get_option(self::OPT_VERSION, '');
        if ($stored === self::VERSION) {
            return;
        }
        if ($stored === '' || version_compare($stored, '0.13.0', '<')) {
            self::migrate_legacy_names();
        }
        if (get_option(self::OPT_DELETE_MODE, null) === null) {
            update_option(self::OPT_DELETE_MODE, self::has_been_used() ? 'delete' : 'repoint');
        }
        update_option(self::OPT_VERSION, self::VERSION);
    }

    /**
     * Versions before 0.13 used generic honeill_ names that another Honeill plugin could also use. Move
     * every setting and scan result to the plugin's own names; nothing is lost and nothing is re-scanned.
     */
    private static function migrate_legacy_names(): void
    {
        global $wpdb;

        $autoloaded = array(self::OPT_DISTANCE, self::OPT_BATCH, self::OPT_DEEP_USAGE, self::OPT_DELETE_MODE);
        foreach (self::LEGACY_OPTIONS as $old => $new) {
            $value = get_option($old, null);
            if ($value === null) {
                continue;
            }
            if (get_option($new, null) === null) {
                add_option($new, $value, '', in_array($new, $autoloaded, true) ? 'yes' : 'no');
            }
            delete_option($old);
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off rename of this plugin's own meta keys (indexed column).
        $renamed = 0;
        foreach (self::LEGACY_META as $old => $new) {
            // An attachment that already has the new key keeps it; its old row goes.
            $wpdb->query($wpdb->prepare("DELETE o FROM {$wpdb->postmeta} o INNER JOIN {$wpdb->postmeta} n ON n.post_id = o.post_id AND n.meta_key = %s WHERE o.meta_key = %s", $new, $old));
            $renamed += (int) $wpdb->update($wpdb->postmeta, array('meta_key' => $new), array('meta_key' => $old));
        }
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_honeill\\_usage\\_%' OR option_name LIKE '\\_transient\\_timeout\\_honeill\\_usage\\_%' OR option_name LIKE '\\_transient\\_honeill\\_message\\_%' OR option_name LIKE '\\_transient\\_timeout\\_honeill\\_message\\_%'");
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key
        delete_transient('honeill_overview');

        // A persistent object cache still holds each attachment's meta under the old keys.
        if ($renamed > 0 && wp_using_ext_object_cache()) {
            foreach (self::LEGACY_META as $new) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off, right after the rename above.
                foreach ($wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s", $new)) as $post_id) {
                    wp_cache_delete((int) $post_id, 'post_meta');
                }
            }
        }
    }

    private static function has_been_used(): bool
    {
        global $wpdb;

        if (get_option(self::OPT_HISTORY, null) !== null || get_option(self::OPT_FREED, null) !== null) {
            return true;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed lookup, once per upgrade.
        return (bool) $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->postmeta} WHERE meta_key IN (%s, %s, %s) LIMIT 1", self::SHA_META, self::VISUAL_META, self::USAGE_META));
    }

    /** A binned image leaves the duplicate and unused lists until it is restored and scanned again. */
    public static function forget_trashed($post_id): void
    {
        if (get_post_type((int) $post_id) !== 'attachment') {
            return;
        }
        foreach (array(self::SHA_META, self::FSIZE_META, self::VISUAL_META, self::VISUAL_INFO_META, self::VISUAL_SKIP_META, self::USAGE_META, self::BYTES_META, self::VARIANT_META) as $key) {
            delete_post_meta((int) $post_id, $key);
        }
        delete_transient('honeill_mdm_usage_' . (int) $post_id);
    }

    /** Delete an attachment (to the bin when the site uses one). */
    private static function remove_attachment(int $id): bool
    {
        if (self::uses_trash()) {
            $ok = (bool) wp_trash_post($id);
            if ($ok && is_array(self::$journal)) {
                self::$journal[] = array('trash', $id);
            }
            return $ok;
        }
        if (is_array(self::$journal)) {
            self::$journal[] = array('deleted', $id);
        }
        return (bool) wp_delete_attachment($id, true);
    }

    /** @return array<string,int> */
    private static function get_ignored_signatures(): array
    {
        $ignored = get_option(self::OPT_IGNORED, array());
        return is_array($ignored) ? $ignored : array();
    }

    /** A form's nonce without the id wp_nonce_field() gives it: a page holds many forms, and an id must be unique. */
    private static function nonce_field(string $action): void
    {
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '">';
    }

    private static function admin_url(string $tab, array $args = array()): string
    {
        if (!in_array($tab, self::TABS, true)) {
            $tab = 'exact';
        }

        return add_query_arg(
            array_merge(array('page' => 'honeill-media-duplicate-manager', 'tab' => $tab), $args),
            admin_url('upload.php')
        );
    }

    private static function verify_action(string $action): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'honeill-media-duplicate-manager'));
        }
        check_admin_referer($action);
    }

    /*
     * Centralised superglobal access. All admin-post handlers call verify_action()
     * (capability + check_admin_referer) before reading any POST value, and GET values
     * are only used for read-only UI routing/display. The phpcs:ignore annotations live
     * here so the justification is stated once instead of at every call site.
     */

    private static function get_key(string $key, string $default = ''): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only UI routing/display value; not state-changing.
        return isset($_GET[$key]) ? sanitize_key(wp_unslash($_GET[$key])) : $default;
    }

    private static function get_int(string $key): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only UI display value; not state-changing.
        return isset($_GET[$key]) ? absint($_GET[$key]) : 0;
    }

    private static function get_flag(string $key): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only UI flag; not state-changing.
        return !empty($_GET[$key]);
    }

    private static function post_key(string $key, string $default = ''): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return isset($_POST[$key]) ? sanitize_key(wp_unslash($_POST[$key])) : $default;
    }

    private static function post_int(string $key, int $default = 0): int
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return isset($_POST[$key]) ? absint($_POST[$key]) : $default;
    }

    private static function post_text(string $key, string $default = ''): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : $default;
    }

    private static function post_flag(string $key): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by verify_action()/check_admin_referer() before this runs.
        return !empty($_POST[$key]);
    }

    /** @return string[] */
    private static function post_text_array(string $key): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified via verify_ajax(); every element is sanitized on the next line.
        $raw = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : array();
        return array_map('sanitize_text_field', array_map('strval', (array) $raw));
    }

    /** @return int[] */
    private static function post_int_array(string $key): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce verified via verify_action(); every element is sanitized with absint() on the next line.
        $raw = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : array();
        return array_map('absint', (array) $raw);
    }
}

require_once __DIR__ . '/includes/telemetry.php';
add_filter('plugin_action_links_' . plugin_basename(__FILE__), array('Honeill_Media_Duplicate_Manager', 'action_links'));
Honeill_Media_Duplicate_Manager_Telemetry::boot(__FILE__, Honeill_Media_Duplicate_Manager::VERSION, array('media_page_honeill-media-duplicate-manager'), static function () {
    return __('how many images were scanned, how many clean-ups ran, how many media items were removed and how much space was freed, plus the delete mode and the image library', 'honeill-media-duplicate-manager');
});
add_filter('honeill_media_duplicate_manager_telemetry_metrics', array('Honeill_Media_Duplicate_Manager', 'telemetry_metrics'));
require_once __DIR__ . '/includes/logger.php';
Honeill_Media_Duplicate_Manager_Logger::boot();

if (defined('WP_CLI') && WP_CLI) {
    /**
     * Media Duplicate Manager from the command line.
     */
    final class Honeill_Media_Duplicate_Manager_CLI
    {
        /**
         * Show library and clean-up figures.
         *
         * ## OPTIONS
         *
         * [--format=<format>]
         * : table, json or yaml. Default table.
         *
         * @param array<int,string>    $args
         * @param array<string,string> $assoc
         */
        public function stats($args, $assoc): void
        {
            $rows = array();
            foreach (Honeill_Media_Duplicate_Manager::stats() as $key => $value) {
                $rows[] = array('item' => $key, 'value' => (string) $value);
            }
            WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('item', 'value'));
        }

        /**
         * Show the plugin's diagnostics, or empty them.
         *
         * ## OPTIONS
         *
         * [<action>]
         * : "clear" empties the diagnostics.
         *
         * [--limit=<limit>]
         * : How many entries. Default 50.
         *
         * [--format=<format>]
         * : table, json or csv. Default table.
         *
         * @param array<int,string>    $args
         * @param array<string,string> $assoc
         */
        public function diagnostics($args, $assoc): void
        {
            if (($args[0] ?? '') === 'clear') {
                Honeill_Media_Duplicate_Manager_Logger::clear();
                WP_CLI::success('Diagnostics cleared.');
                return;
            }
            $names = array(1 => 'error', 2 => 'warning', 3 => 'info', 4 => 'debug');
            $rows = array();
            foreach (Honeill_Media_Duplicate_Manager_Logger::entries(Honeill_Media_Duplicate_Manager_Logger::DEBUG, max(1, (int) ($assoc['limit'] ?? 50))) as $row) {
                $rows[] = array('time' => $row->logged_at, 'level' => $names[(int) $row->level] ?? '', 'code' => $row->code, 'message' => $row->message, 'context' => $row->context);
            }
            WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('time', 'level', 'code', 'message', 'context'));
        }
    }
}

Honeill_Media_Duplicate_Manager::boot();
