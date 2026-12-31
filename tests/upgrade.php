<?php
/**
 * Checks for the one-time upgrade in includes/upgrade.php, with their own WordPress stand-ins.
 * The same file in every HONeill plugin apart from the prefix. Run on its own or through tests/run.php.
 */

define('ABSPATH', __DIR__ . '/');
define('HONEILL_MDM_VERSION', '9.9.9');

$GLOBALS['options'] = array();
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['options']) ? $GLOBALS['options'][$k] : $d; }
$GLOBALS['upgrade_autoload'] = array();
$GLOBALS['upgrade_user_meta'] = array(); // no stand-ins for WordPress's user functions: they don't work yet when the upgrade runs
$GLOBALS['upgrade_cron'] = array();
$GLOBALS['upgrade_tables'] = array();
$GLOBALS['upgrade_rename_fails'] = false;
$GLOBALS['upgrade_multisite'] = false;
$GLOBALS['upgrade_site_options'] = array();
function add_option($k, $v, $d = '', $autoload = true) { if (array_key_exists($k, $GLOBALS['options'])) { return false; } $GLOBALS['options'][$k] = $v; $GLOBALS['upgrade_autoload'][$k] = (bool) $autoload; return true; }
function update_option($k, $v, $autoload = null) { $GLOBALS['options'][$k] = $v; if ($autoload !== null) { $GLOBALS['upgrade_autoload'][$k] = (bool) $autoload; } return true; }
function delete_option($k) { unset($GLOBALS['options'][$k], $GLOBALS['upgrade_autoload'][$k]); return true; }
function wp_load_alloptions() { return array_intersect_key($GLOBALS['options'], array_filter($GLOBALS['upgrade_autoload'])); }
function is_multisite() { return $GLOBALS['upgrade_multisite']; }
function get_site_option($k, $d = false) { return array_key_exists($k, $GLOBALS['upgrade_site_options']) ? $GLOBALS['upgrade_site_options'][$k] : $d; }
function add_site_option($k, $v) { if (array_key_exists($k, $GLOBALS['upgrade_site_options'])) { return false; } $GLOBALS['upgrade_site_options'][$k] = $v; return true; }
function delete_site_option($k) { unset($GLOBALS['upgrade_site_options'][$k]); return true; }
function _get_cron_array() { return $GLOBALS['upgrade_cron']; }
function wp_unschedule_hook($hook) { foreach ($GLOBALS['upgrade_cron'] as $time => $hooks) { unset($GLOBALS['upgrade_cron'][$time][$hook]); } return true; }
function wp_next_scheduled($hook, $args = array()) { foreach ($GLOBALS['upgrade_cron'] as $time => $hooks) { if (isset($hooks[$hook][md5(serialize($args))])) { return $time; } } return false; }
function wp_schedule_event($time, $schedule, $hook, $args = array()) { $GLOBALS['upgrade_cron'][$time][$hook][md5(serialize($args))] = array('schedule' => $schedule, 'args' => $args); return true; }
function wp_schedule_single_event($time, $hook, $args = array()) { return wp_schedule_event($time, false, $hook, $args); }
function wp_unschedule_event($time, $hook, $args = array()) { unset($GLOBALS['upgrade_cron'][$time][$hook][md5(serialize($args))]); return true; }
$GLOBALS['wpdb'] = new class {
    public $prefix = 'WP_';
    public $usermeta = 'wp_usermeta';
    public function esc_like($s) { return $s; }
    public function prepare($sql, ...$args) { return vsprintf(str_replace('%s', "'%s'", $sql), $args); }
    public function get_var($sql) { return preg_match("/LIKE '([^']+)'/", $sql, $m) && in_array($m[1], $GLOBALS['upgrade_tables'], true) ? strtolower($m[1]) : null; } // as a Windows server answers
    public function update($table, $data, $where) {
        foreach ($table === $this->usermeta ? $GLOBALS['upgrade_user_meta'] : array() as $id => $meta) {
            if (isset($meta[$where['meta_key']])) {
                $GLOBALS['upgrade_user_meta'][$id][$data['meta_key']] = $meta[$where['meta_key']];
                unset($GLOBALS['upgrade_user_meta'][$id][$where['meta_key']]);
            }
        }
        return true;
    }
    public function suppress_errors($suppress = true) { return false; }
    public function query($sql) {
        if (!$GLOBALS['upgrade_rename_fails'] && preg_match('/ALTER TABLE `([^`]+)` RENAME TO `([^`]+)`/', $sql, $m)) {
            $GLOBALS['upgrade_tables'] = array_merge(array_diff($GLOBALS['upgrade_tables'], array($m[1])), array($m[2]));
        }
        return true;
    }
};

$failures = 0;
function check($label, $ok) {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

require dirname(__DIR__) . '/includes/upgrade.php';

$renamed = honeill_mdm_renamed();
$old_options = array_keys($renamed['options']);
$kept = $renamed['options'][$old_options[1]];
$seed = static function () use ($renamed, $old_options, $kept) {
    $GLOBALS['options'] = array_diff_key($GLOBALS['options'], array_flip($renamed['options']), array('honeill_mdm_upgraded' => 1));
    foreach ($old_options as $i => $old) {
        $GLOBALS['options'][$old] = 'was ' . $old;
        $GLOBALS['upgrade_autoload'][$old] = $i % 2 === 0;
    }
    $GLOBALS['options'][$kept] = 'already new';
    $GLOBALS['upgrade_user_meta'] = array(7 => array_fill_keys(array_keys($renamed['user_meta']), 123));
    $GLOBALS['upgrade_cron'] = array();
    foreach (array_keys($renamed['cron']) as $i => $old) {
        wp_schedule_event(1000 + $i, $i ? 'daily' : false, $old, array($i));
    }
    $GLOBALS['upgrade_tables'] = array();
    foreach (array_keys($renamed['tables']) as $old) {
        $GLOBALS['upgrade_tables'][] = 'WP_' . $old;
    }
};
$seed();
honeill_mdm_upgrade();
$moved = true;
$loads = true;
foreach ($old_options as $i => $old) {
    $new = $renamed['options'][$old];
    $moved = $moved && !isset($GLOBALS['options'][$old]) && ($GLOBALS['options'][$new] ?? null) === ($new === $kept ? 'already new' : 'was ' . $old);
    $loads = $loads && ($new === $kept || $new === 'honeill_mdm_log_level' || ($GLOBALS['upgrade_autoload'][$new] ?? null) === ($i % 2 === 0));
}
check('upgrade: every old option moves to its new name, and never over a value already saved there', $moved);
check('upgrade: moved options keep their autoload setting; the log level always loads with the page', $loads && ($GLOBALS['upgrade_autoload']['honeill_mdm_log_level'] ?? false) === true);
check('upgrade: user meta moves', array_keys($GLOBALS['upgrade_user_meta'][7]) === array_values($renamed['user_meta']));
$events_moved = true;
foreach (array_keys($renamed['cron']) as $i => $old) {
    $events_moved = $events_moved && wp_next_scheduled($old, array($i)) === false && wp_next_scheduled($renamed['cron'][$old], array($i)) === 1000 + $i
        && $GLOBALS['upgrade_cron'][1000 + $i][$renamed['cron'][$old]][md5(serialize(array($i)))]['schedule'] === ($i ? 'daily' : false);
}
check('upgrade: scheduled events move with their time, schedule and arguments', $events_moved);
$new_tables = array();
foreach ($renamed['tables'] as $to) {
    $new_tables[] = 'WP_' . $to[0];
}
sort($new_tables);
sort($GLOBALS['upgrade_tables']);
check('upgrade: tables are renamed', $GLOBALS['upgrade_tables'] === $new_tables);
check('upgrade: the running version is recorded', get_option('honeill_mdm_upgraded') === HONEILL_MDM_VERSION);
$snapshot = array($GLOBALS['options'], $GLOBALS['upgrade_user_meta'], $GLOBALS['upgrade_cron'], $GLOBALS['upgrade_tables']);
unset($GLOBALS['options']['honeill_mdm_upgraded']);
honeill_mdm_upgrade();
check('upgrade: a second run changes nothing', $snapshot === array($GLOBALS['options'], $GLOBALS['upgrade_user_meta'], $GLOBALS['upgrade_cron'], $GLOBALS['upgrade_tables']));
$seed();
$GLOBALS['upgrade_rename_fails'] = true;
honeill_mdm_upgrade();
$reinstall = true;
foreach ($renamed['tables'] as $to) {
    $reinstall = $reinstall && !isset($GLOBALS['options'][$to[1]]);
}
check('upgrade: a table that can\'t be renamed is flagged for the installer to make again', $reinstall);
$GLOBALS['upgrade_rename_fails'] = false;

if (!empty($renamed['site_options'])) {
    $seed();
    $GLOBALS['upgrade_multisite'] = true;
    $GLOBALS['upgrade_site_options'] = array();
    foreach (array_keys($renamed['site_options']) as $old) {
        $GLOBALS['upgrade_site_options'][$old] = 'network ' . $old;
    }
    honeill_mdm_upgrade();
    $network = true;
    foreach ($renamed['site_options'] as $old => $new) {
        $network = $network && !isset($GLOBALS['upgrade_site_options'][$old]) && ($GLOBALS['upgrade_site_options'][$new] ?? null) === 'network ' . $old;
    }
    check('upgrade: a network\'s shared settings move too', $network);
    $GLOBALS['upgrade_multisite'] = false;
}
$GLOBALS['options'] = array('honeill_mdm_telemetry_counts' => 'yes');
honeill_mdm_upgrade();
check('upgrade: a site already sharing feature counts is recorded as having agreed to the first list', get_option('honeill_mdm_telemetry_counts_list') === 1 && !empty($GLOBALS['upgrade_autoload']['honeill_mdm_telemetry_counts_list']));
$GLOBALS['options'] = array();
honeill_mdm_upgrade();
check('upgrade: a site sharing nothing gets list 0, so the option always exists', get_option('honeill_mdm_telemetry_counts_list') === 0);
$GLOBALS['options'] = array('honeill_mdm_telemetry_counts' => 'yes', 'honeill_mdm_telemetry_counts_list' => 2);
honeill_mdm_upgrade();
check('upgrade: a later yes to added counts is never wound back', get_option('honeill_mdm_telemetry_counts_list') === 2);
$old_counts = array_search('honeill_mdm_telemetry_counts', $renamed['options'], true);
if ($old_counts !== false) {
    $GLOBALS['options'] = array($old_counts => 'yes');
    honeill_mdm_upgrade();
    check('upgrade: a yes saved under the old name is moved first, then recorded as the first list', get_option('honeill_mdm_telemetry_counts') === 'yes' && get_option('honeill_mdm_telemetry_counts_list') === 1);
}
$GLOBALS['options'] = array('honeill_mdm_upgraded' => '0.17.0');
$GLOBALS['upgrade_autoload'] = array();
honeill_mdm_upgrade();
$loaded = wp_load_alloptions();
check('upgrade: the day an old name was last used exists, is empty and loads with the others', isset($loaded['honeill_mdm_old_names_day'], $loaded['honeill_mdm_telemetry_counts_list']) && $loaded['honeill_mdm_old_names_day'] === '');
$GLOBALS['options'] = array('honeill_mdm_upgraded' => '0.17.0', 'honeill_mdm_old_names_day' => '20261201');
honeill_mdm_upgrade();
check('upgrade: a day already noted is kept', get_option('honeill_mdm_old_names_day') === '20261201');

exit($failures ? 1 : 0);
