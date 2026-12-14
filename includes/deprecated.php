<?php
/**
 * Names from before 0.14.0, kept working so code written for them doesn't break. Each one hands
 * straight over to its honeill_mdm_ / Honeill_MDM replacement. They are removed in a later major
 * release, once every known site has moved to the new names.
 */

if (!defined('ABSPATH')) {
    exit;
}

// The main class under its earlier name: Honeill_Media_Duplicate_Manager::stats(), ::cleanup_history(), ::cleanup_totals().
class_alias('Honeill_MDM', 'Honeill_Media_Duplicate_Manager');

// Filters the plugin asks: callbacks still attached to an old name are run, with WordPress's deprecation notice for developers.
foreach (array('log_days', 'log_max_rows', 'telemetry_metrics') as $honeill_mdm_name) {
    add_filter('honeill_mdm_' . $honeill_mdm_name, static function ($value) use ($honeill_mdm_name) {
        return apply_filters_deprecated('honeill_media_duplicate_manager_' . $honeill_mdm_name, array($value), '0.14.0', 'honeill_mdm_' . $honeill_mdm_name);
    });
}

// The actions fired after a merge and after any clean-up.
foreach (array('merged', 'cleaned') as $honeill_mdm_name) {
    add_action('honeill_mdm_' . $honeill_mdm_name, static function (...$values) use ($honeill_mdm_name) {
        do_action_deprecated('honeill_media_duplicate_manager_' . $honeill_mdm_name, $values, '0.14.0', 'honeill_mdm_' . $honeill_mdm_name);
    }, 10, 3);
}
unset($honeill_mdm_name);
