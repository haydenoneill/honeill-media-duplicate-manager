<?php
/**
 * Checks for the old-names feature count in includes/deprecated.php. The hooks here behave as WordPress's
 * do: a deprecated action or filter is announced, and run, only when something is still attached to it.
 * Run on its own or through tests/run.php.
 */

define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);

$GLOBALS['hooks'] = array();
$GLOBALS['options'] = array();
$GLOBALS['heard'] = array();
$GLOBALS['list'] = 0;

function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['hooks'][$hook][] = array($callback, $args); return true; }
function add_action($hook, $callback, $priority = 10, $args = 1) { return add_filter($hook, $callback, $priority, $args); }
function has_filter($hook) { return !empty($GLOBALS['hooks'][$hook]); }
function apply_filters($hook, $value, ...$more) { foreach ($GLOBALS['hooks'][$hook] ?? array() as $h) { $value = $h[0](...array_slice(array_merge(array($value), $more), 0, $h[1])); } return $value; }
function do_action($hook, ...$values) { foreach ($GLOBALS['hooks'][$hook] ?? array() as $h) { $h[0](...array_slice($values, 0, $h[1])); } }
function apply_filters_deprecated($hook, $values, $version, $replacement = '') { if (!has_filter($hook)) { return $values[0]; } do_action('deprecated_hook_run', $hook, $replacement, $version, ''); return apply_filters($hook, ...$values); }
function do_action_deprecated($hook, $values, $version, $replacement = '') { if (!has_filter($hook)) { return; } do_action('deprecated_hook_run', $hook, $replacement, $version, ''); do_action($hook, ...$values); }
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['options']) ? $GLOBALS['options'][$k] : $d; }
function update_option($k, $v, $autoload = null) { $GLOBALS['options'][$k] = $v; return true; }

final class Honeill_MDM {}
final class Honeill_MDM_Telemetry
{
    public static function shares_list($list) { return $GLOBALS['list'] >= $list; }
}

require dirname(__DIR__) . '/includes/deprecated.php';

$failures = 0;
function check($label, $actual, $expected) {
    global $failures;
    if ($actual === $expected) {
        echo 'ok   ' . $label . "\n";
        return;
    }
    $failures++;
    echo 'FAIL ' . $label . "\n     expected: " . var_export($expected, true) . "\n     actual:   " . var_export($actual, true) . "\n";
}

$day = 'honeill_mdm_old_names_day';
$today = gmdate('Ymd');
$report = static function () {
    return apply_filters('honeill_mdm_telemetry_metrics', array('images_indexed' => 3));
};

// Code written for the old names is still on the site.
add_action('honeill_media_duplicate_manager_merged', static function (...$values) { $GLOBALS['heard'][] = $values; }, 10, 3);
add_filter('honeill_media_duplicate_manager_log_days', static function ($days) { return $days + 1; });

$GLOBALS['list'] = 1;
do_action('honeill_mdm_merged', 5, array(6, 7), 2);
check('old names: the old action is still run, with what the new one was given', $GLOBALS['heard'], array(array(5, array(6, 7), 2)));
check('old names: the old filter still has its say', apply_filters('honeill_mdm_log_days', 30), 31);
check('old names: a site that agreed only to the first counts notes nothing', get_option($day, 'none'), 'none');
check('old names: and sends nothing about them', $report(), array('images_indexed' => 3));

$GLOBALS['list'] = 2;
check('old names: once it agrees, the count is sent, and says no while nothing has used one', $report(), array('images_indexed' => 3, 'old_names' => false));
do_action('honeill_mdm_cleaned', 'merge', 1, 100);
apply_filters('honeill_mdm_log_max_rows', 1000);
check('old names: an old name nothing is attached to notes nothing', get_option($day, 'none'), 'none');
do_action('deprecated_hook_run', 'some_other_plugins_hook', '', '1.0', '');
check('old names: nor does another plugin\'s deprecated hook', get_option($day, 'none'), 'none');
do_action('honeill_mdm_merged', 5, array(6, 7), 2);
check('old names: an old action something is attached to notes the day, and only the day', get_option($day), $today);
check('old names: then the count says yes', $report()['old_names'], true);
unset($GLOBALS['options'][$day]);
apply_filters('honeill_mdm_log_days', 30);
check('old names: so does an old filter', get_option($day, 'none'), $today);
$GLOBALS['options'][$day] = gmdate('Ymd', time() - 31 * DAY_IN_SECONDS);
check('old names: a use more than 30 days ago no longer counts', $report()['old_names'], false);
unset($GLOBALS['options'][$day]);
add_filter('honeill_media_duplicate_manager_telemetry_metrics', static function ($metrics) { return $metrics; });
check('old names: a callback on the old counts filter is a use too, seen by the report it runs in', $report(), array('images_indexed' => 3, 'old_names' => true));
check('old names: the class\'s earlier name is still an alias', class_exists('Honeill_Media_Duplicate_Manager') && is_a('Honeill_Media_Duplicate_Manager', 'Honeill_MDM', true), true);

exit($failures ? 1 : 0);
