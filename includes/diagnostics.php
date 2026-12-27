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
        echo '<section class="honeill-mdm-panel">';
        Honeill_MDM_Logger::screen(array(
            'action' => 'honeill_mdm_diagnostics',
            'about' => __('What the plugin has been doing and anything that went wrong: scan batches, images that couldn\'t be read, merges that skipped images, deletions WordPress refused.', 'honeill-media-duplicate-manager'),
            'help' => honeill_mdm_help_url('troubleshooting'),
            'system' => ', image library: ' . self::image_library(),
        ));
        echo '</section>';
    }

    public static function save_diagnostics(): void
    {
        self::verify_action('honeill_mdm_diagnostics');
        self::flash('success', Honeill_MDM_Logger::save());
        wp_safe_redirect(self::admin_url('diagnostics', array('honeill_mdm_notice' => 'message')));
        exit;
    }
}
