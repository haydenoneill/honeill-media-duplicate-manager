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

/**
 * Notes that something on the site used one of these names today, so the old names are only removed
 * once nobody relies on them. The date only — never which name, what used it or how often — and only
 * when the site agreed to share this feature count. Both options it reads load with the others, so a
 * site that shares nothing pays no database query. Nothing here touches how the old names are answered.
 */
function honeill_mdm_note_old_name() {
    $today = gmdate('Ymd');
    if (get_option('honeill_mdm_old_names_day', '') !== $today && Honeill_MDM_Telemetry::shares_list(2)) {
        update_option('honeill_mdm_old_names_day', $today, true);
    }
}

// The old hooks callbacks are still attached to: WordPress announces each use. The class's earlier name
// can't be seen this way (an alias leaves no trace), so the count says nothing about it.
add_action('deprecated_hook_run', static function ($name) {
    if (strpos((string) $name, 'honeill_media_duplicate_manager_') === 0) {
        honeill_mdm_note_old_name();
    }
});

// The feature count itself: yes or no for the last 30 days.
add_filter('honeill_mdm_telemetry_metrics', static function ($metrics) {
    if (!Honeill_MDM_Telemetry::shares_list(2)) {
        return $metrics;
    }
    return array_merge((array) $metrics, array('old_names' => (string) get_option('honeill_mdm_old_names_day', '') > gmdate('Ymd', time() - 30 * DAY_IN_SECONDS)));
});
