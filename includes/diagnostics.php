<?php
/**
 * The Diagnostics tab: the plugin's own activity and error log, its level, and clearing it.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Diagnostics
{
    public static function schedule_prune(): void
    {
        if (!wp_next_scheduled('honeill_mdm_prune')) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'honeill_mdm_prune');
        }
    }

    private static function render_diagnostics_tab(): void
    {
        $logger = 'Honeill_MDM_Logger';
        $level = $logger::level();
        $setting = get_option('honeill_mdm_log_level', array());
        $names = array(1 => __('Error', 'honeill-media-duplicate-manager'), 2 => __('Warning', 'honeill-media-duplicate-manager'), 3 => __('Info', 'honeill-media-duplicate-manager'), 4 => __('Debug', 'honeill-media-duplicate-manager'));

        echo '<section class="honeill-mdm-panel">';
        echo '<h2>' . esc_html__('Diagnostics', 'honeill-media-duplicate-manager') . '</h2>';
        echo '<p class="honeill-mdm-muted">' . esc_html__('What the plugin has been doing and anything that went wrong: scan batches, images that couldn\'t be read, merges that skipped images, deletions WordPress refused.', 'honeill-media-duplicate-manager') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        self::nonce_field('honeill_mdm_diagnostics');
        echo '<input type="hidden" name="action" value="honeill_mdm_diagnostics">';
        echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="honeill-mdm-log-level">' . esc_html__('What to record', 'honeill-media-duplicate-manager') . '</label></th><td><select id="honeill-mdm-log-level" name="level">';
        foreach ($logger::levels() as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '"' . selected($level, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
        if ($level === $logger::DEBUG && !empty($setting['until'])) {
            /* translators: %s: date and time. */
            echo '<p class="description">' . esc_html(sprintf(__('Debug logging switches itself off at %s.', 'honeill-media-duplicate-manager'), wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $setting['until']))) . '</p>';
        } else {
            echo '<p class="description">' . esc_html__('Entries are kept for 30 days (at most 1,000). "Errors, warnings and activity" also records every scan batch and clean-up.', 'honeill-media-duplicate-manager') . '</p>';
        }
        echo '</td></tr></table>';
        submit_button(__('Save', 'honeill-media-duplicate-manager'), 'primary', 'submit', false, array('id' => 'honeill-mdm-log-save'));
        echo '</form></section>';

        $entries = $logger::entries($logger::DEBUG, 200);
        echo '<section class="honeill-mdm-panel"><h2>' . esc_html__('Recent entries', 'honeill-media-duplicate-manager') . '</h2>';
        if (!$entries) {
            echo '<p>' . esc_html__('Nothing recorded yet. Problems with scans, merges and deletions will appear here.', 'honeill-media-duplicate-manager') . '</p></section>';
            return;
        }
        echo '<table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Diagnostic entries, newest first', 'honeill-media-duplicate-manager') . '</caption><thead><tr><th scope="col">' . esc_html__('Time', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Level', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Message', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
        foreach ($entries as $row) {
            $time = strtotime($row->logged_at . ' UTC');
            echo '<tr><td>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time ? $time : 0)) . '</td><td>' . esc_html($names[(int) $row->level] ?? '') . '</td><td>' . esc_html($row->message) . ' <code>' . esc_html($row->code) . '</code>';
            if ($row->context !== '[]' && $row->context !== '') {
                echo '<details><summary>' . esc_html__('Details', 'honeill-media-duplicate-manager') . '</summary><pre class="honeill-mdm-log-context">' . esc_html((string) wp_json_encode(json_decode($row->context, true), JSON_PRETTY_PRINT)) . '</pre></details>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<h3>' . esc_html__('Copy for support', 'honeill-media-duplicate-manager') . '</h3>';
        echo '<p><label for="honeill-mdm-log-export">' . esc_html__('The diagnostics as plain text.', 'honeill-media-duplicate-manager') . '</label></p>';
        echo '<textarea id="honeill-mdm-log-export" class="large-text code" rows="8" readonly>' . esc_textarea('Honeill Media Duplicate Manager ' . self::VERSION . ', WordPress ' . get_bloginfo('version') . ', PHP ' . PHP_VERSION . ', image library: ' . self::image_library() . "\n" . $logger::export()) . '</textarea>';
        echo '<div class="honeill-mdm-diag-actions"><button type="button" class="button" data-honeill-mdm-copy="honeill-mdm-log-export">' . esc_html__('Copy to clipboard', 'honeill-media-duplicate-manager') . '</button><span role="status" class="honeill-mdm-copied"></span>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-confirm="' . esc_attr__('Delete every diagnostic entry? Your media and scan results aren\'t affected.', 'honeill-media-duplicate-manager') . '">';
        self::nonce_field('honeill_mdm_diagnostics');
        echo '<input type="hidden" name="action" value="honeill_mdm_diagnostics"><input type="hidden" name="clear" value="1">';
        submit_button(__('Clear diagnostics', 'honeill-media-duplicate-manager'), 'delete', 'submit', false, array('id' => 'honeill-mdm-log-clear'));
        echo '</form></div></section>';
    }

    public static function save_diagnostics(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to perform this action.', 'honeill-media-duplicate-manager'));
        }
        check_admin_referer('honeill_mdm_diagnostics');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above
        if (isset($_POST['clear'])) {
            Honeill_MDM_Logger::clear();
            self::flash('success', __('Diagnostics cleared.', 'honeill-media-duplicate-manager'));
        } else {
            Honeill_MDM_Logger::set_level(isset($_POST['level']) ? absint($_POST['level']) : Honeill_MDM_Logger::WARNING);
            self::flash('success', __('Logging level saved.', 'honeill-media-duplicate-manager'));
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        wp_safe_redirect(self::admin_url('diagnostics', array('honeill_mdm_notice' => 'message')));
        exit;
    }
}
