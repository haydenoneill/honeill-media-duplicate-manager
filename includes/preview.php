<?php
/**
 * Preview of a merge: every value it would change and every file it would move, worked out with the same
 * code a merge runs, without changing anything.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Preview
{
    /**
     * What merging $merge_ids into $keep_id would do, copy by copy, for as many copies as there is time for.
     *
     * @param int[] $merge_ids
     * @return array{error:string,keep:string,left:int,copies:array<int,array{id:int,file:string,outcome:string,changes:array<int,array{place:string,object:int,summary:string}>,files:array<int,array{0:string,1:int}>}>}
     *         outcome: quarantine | record (only the record goes) | repoint (Safe mode) | kept (something may still show it) | changed | shared | gone
     */
    private static function preview_merge(string $mode, int $keep_id, array $merge_ids, float $deadline): array
    {
        $result = array('error' => '', 'keep' => '', 'left' => 0, 'copies' => array());
        $merge_ids = array_values(array_diff(array_filter(array_unique(array_map('absint', $merge_ids))), array($keep_id)));

        $keep_file = $keep_id ? (string) get_attached_file($keep_id) : '';
        if (!self::is_usable($keep_id)) {
            $result['error'] = __('The master image or its file no longer exists. Pick another master.', 'honeill-media-duplicate-manager');
            return $result;
        }
        $result['keep'] = wp_basename($keep_file);

        $in_group = self::filter_same_group($mode, $keep_id, $merge_ids);
        if (!$in_group) {
            $result['error'] = __('Those copies no longer match the master. Run the scan again to refresh the groups.', 'honeill-media-duplicate-manager');
            return $result;
        }

        $delete = self::get_delete_mode() === 'delete';
        $keep_files = self::attachment_files($keep_id);

        foreach ($in_group as $index => $old_id) {
            if ($result['copies'] && microtime(true) >= $deadline) {
                $result['left'] = count($in_group) - $index;
                break;
            }
            $old_file = (string) get_attached_file($old_id);
            $copy = array('id' => $old_id, 'file' => $old_file !== '' ? wp_basename($old_file) : '#' . $old_id, 'outcome' => 'gone', 'changes' => array(), 'files' => array());
            if (get_post_type($old_id) !== 'attachment' || get_post_status($old_id) === 'trash') {
                $result['copies'][] = $copy;
                continue;
            }
            if (self::shares_file($old_id)) {
                $copy['outcome'] = 'shared';
                $result['copies'][] = $copy;
                continue;
            }
            $orphan = $old_file === '' || !file_exists($old_file);
            if (!$orphan && $mode !== 'similar' && !self::files_still_identical($keep_id, $keep_file, $old_id, $old_file)) {
                $copy['outcome'] = 'changed';
                $result['copies'][] = $copy;
                continue;
            }

            self::$preview = array();
            self::$copy = $old_id;
            self::carry_details($old_id, $keep_id, true);
            $rows = self::replace_attachment_references($old_id, $keep_id, true);
            self::update_yoast_indexables($old_id, $keep_id, true);
            $copy['changes'] = self::$preview;
            self::$preview = null;
            self::$copy = 0;

            $uses = self::new_usage_pass(array($old_id), true);
            if ($delete) {
                self::run_usage_pass($uses);
            }
            if (!$delete) {
                $copy['outcome'] = 'repoint';
            } elseif ($uses['counts'][$old_id] > $rows) {
                // More places may show it than a merge can rewrite: it would be kept, as a merge would keep it.
                $copy['outcome'] = 'kept';
            } else {
                $same_file = $old_file !== '' && wp_normalize_path($old_file) === wp_normalize_path($keep_file);
                $files = $orphan || $same_file ? array() : array_values(array_filter(array_diff(self::removable_files($old_id), $keep_files), 'is_file'));
                foreach ($files as $file) {
                    $copy['files'][] = array(wp_basename($file), (int) filesize($file));
                }
                $copy['outcome'] = $files ? 'quarantine' : 'record';
            }
            $result['copies'][] = $copy;
        }

        return $result;
    }

    /** The preview as a panel for the group's card. */
    private static function render_preview(array $preview): void
    {
        echo '<h3>' . esc_html__('What this would do', 'honeill-media-duplicate-manager') . '</h3>';
        if ($preview['error'] !== '') {
            echo '<p class="honeill-mdm-card__warning">' . esc_html($preview['error']) . '</p>';
            return;
        }
        echo '<p class="honeill-mdm-muted">' . esc_html__('Nothing has been changed. This is worked out from the site as it is now, with the same checks a merge makes; each copy is checked again when you go ahead.', 'honeill-media-duplicate-manager') . '</p>';

        $outcomes = array(
            'quarantine' => __('Its references would move to the master, then it would go to quarantine with the files listed below.', 'honeill-media-duplicate-manager'),
            'record' => __('Its references would move to the master, then its record alone would go to quarantine. No file would move: the file is missing, or another image uses it.', 'honeill-media-duplicate-manager'),
            'repoint' => __('Its references would move to the master. Safe mode is on, so the copy itself stays in the library.', 'honeill-media-duplicate-manager'),
            'kept' => __('The references below would move to the master, but the copy would be kept: something else may still show it that can\'t be moved automatically (for example a theme or plugin setting that only has its number, or an ACF field while ACF is switched off).', 'honeill-media-duplicate-manager'),
            'changed' => __('It would be skipped: its file is no longer identical to the master. Run the exact scan again.', 'honeill-media-duplicate-manager'),
            'shared' => __('It would be left alone: it shares its file with another item in the media library (its translation, for example), so it isn\'t a copy.', 'honeill-media-duplicate-manager'),
            'gone' => __('It would be skipped: it has already been removed.', 'honeill-media-duplicate-manager'),
        );

        foreach ($preview['copies'] as $copy) {
            /* translators: 1: file name, 2: attachment ID. */
            echo '<h4>' . esc_html(sprintf(__('%1$s (ID %2$d)', 'honeill-media-duplicate-manager'), $copy['file'], $copy['id'])) . '</h4>';
            echo '<p>' . esc_html($outcomes[$copy['outcome']] ?? '') . '</p>';
            if (in_array($copy['outcome'], array('changed', 'shared', 'gone'), true)) {
                continue;
            }

            if (!$copy['changes']) {
                echo '<p class="honeill-mdm-muted">' . esc_html__('Nothing on the site refers to this copy, so nothing would be changed.', 'honeill-media-duplicate-manager') . '</p>';
            } else {
                echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr(sprintf(/* translators: %s: file name. */ __('What would change for %s', 'honeill-media-duplicate-manager'), $copy['file'])) . '"><table class="widefat striped honeill-mdm-changes"><thead><tr>';
                echo '<th scope="col">' . esc_html__('Where', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('From, and to', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
                foreach (array_slice($copy['changes'], 0, 100) as $change) {
                    echo '<tr><th scope="row">' . esc_html(self::place_text((string) $change['place'], (int) $change['object'])) . '</th><td>';
                    self::render_lines((string) $change['summary']);
                    echo '</td></tr>';
                }
                echo '</tbody></table></div>';
                if (count($copy['changes']) > 100) {
                    /* translators: %s: number of places. */
                    echo '<p class="honeill-mdm-muted">' . esc_html(sprintf(__('The first 100 of %s places are shown.', 'honeill-media-duplicate-manager'), number_format_i18n(count($copy['changes'])))) . '</p>';
                }
            }

            if ($copy['files']) {
                $bytes = (int) array_sum(array_column($copy['files'], 1));
                /* translators: %s: number of files and their size. */
                echo '<p><strong>' . esc_html(sprintf(__('To quarantine: %s', 'honeill-media-duplicate-manager'), self::files_and_size(count($copy['files']), $bytes))) . '</strong></p><ul class="honeill-mdm-preview__files">';
                foreach ($copy['files'] as $file) {
                    echo '<li><code>' . esc_html($file[0]) . '</code> ' . esc_html(size_format($file[1], 1) ?: '0 B') . '</li>';
                }
                echo '</ul>';
            }
        }

        if ($preview['left'] > 0) {
            /* translators: %d: number of copies not worked out. */
            echo '<p class="honeill-mdm-card__warning">' . esc_html(sprintf(_n('%d more copy wasn\'t worked out in the time allowed. Tick fewer copies to preview the rest.', '%d more copies weren\'t worked out in the time allowed. Tick fewer copies to preview the rest.', $preview['left'], 'honeill-media-duplicate-manager'), $preview['left'])) . '</p>';
        }
    }

    /** The preview for one group's ticked copies, sent back as a panel for its card. */
    public static function ajax_preview(): void
    {
        self::verify_ajax('honeill_mdm_merge_duplicates');

        $merge_ids = self::post_int_array('merge_ids');
        if (empty($merge_ids)) {
            wp_send_json_error(array('message' => __('Tick at least one copy to preview.', 'honeill-media-duplicate-manager')));
        }
        $mode = self::post_key('mode', 'exact') === 'similar' ? 'similar' : 'exact';

        ob_start();
        self::render_preview(self::preview_merge($mode, self::post_int('keep_id'), $merge_ids, microtime(true) + self::MERGE_TIME_BUDGET));
        wp_send_json_success(array('html' => (string) ob_get_clean()));
    }
}
