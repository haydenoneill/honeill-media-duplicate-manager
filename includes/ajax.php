<?php
/**
 * The background (AJAX) versions of merge and dismiss, used by the group cards and the bulk bar.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Ajax
{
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
            wp_send_json_error(array('message' => __('Nothing was selected to remove.', 'honeill-media-duplicate-manager')));
        }
        self::start_run();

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

        self::start_run();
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
}
