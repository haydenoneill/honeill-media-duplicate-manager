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
            wp_send_json_error(array('message' => __('Nothing was selected.', 'honeill-media-duplicate-manager')));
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
        wp_send_json_success(array('message' => __('Group ignored: it is marked "not duplicates" and won\'t be shown again.', 'honeill-media-duplicate-manager')));
    }
}
