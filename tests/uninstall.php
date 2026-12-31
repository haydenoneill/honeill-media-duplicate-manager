<?php
/**
 * Checks for includes/uninstall.php, with their own WordPress stand-ins: everything includes/logger.php and
 * includes/telemetry.php store is removed, the site's statistics are asked to be erased, what all HONeill plugins
 * share goes with the last one only, and on a network every site is cleaned.
 * The same file in every HONeill plugin apart from the prefix. Run on its own or through tests/run.php.
 */

define('ABSPATH', __DIR__ . '/');
define('WP_UNINSTALL_PLUGIN', 'x');
define('WP_PLUGIN_DIR', sys_get_temp_dir() . '/honeill-mdm-uninstall-' . getmypid());

$GLOBALS['site'] = 1;
$GLOBALS['sites'] = array();
$GLOBALS['options'] = array();
$GLOBALS['gone'] = array();
$GLOBALS['posts'] = array();
function get_option($k, $d = false) { return $GLOBALS['options'][$GLOBALS['site']][$k] ?? $d; }
function delete_option($k) { unset($GLOBALS['options'][$GLOBALS['site']][$k]); return true; }
function delete_transient($k) { return delete_option($k); }
function delete_metadata($type, $id, $key, $value, $all) { $GLOBALS['gone'][] = $type . ' meta ' . $key; }
function wp_unschedule_hook($hook) { $GLOBALS['gone'][] = 'task ' . $hook; }
function wp_json_encode($v) { return json_encode($v); }
function wp_safe_remote_post($url, $args) { $GLOBALS['posts'][] = array(substr($url, -7), json_decode($args['body'], true)['install_id']); $GLOBALS['agent'] = $args['user-agent'] ?? 'WordPress/7.2; https://example.test'; }
function is_multisite() { return $GLOBALS['sites'] !== array(); }
function get_sites($args) { return $GLOBALS['sites']; }
function switch_to_blog($id) { $GLOBALS['site'] = $id; }
function restore_current_blog() { $GLOBALS['site'] = 1; }
$GLOBALS['wpdb'] = new class() {
    public $prefix = 'wp_';
    public function query($sql) { $GLOBALS['gone'][] = $sql; }
};

require dirname(__DIR__) . '/includes/uninstall.php';

$failures = 0;
function check($label, $ok) {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

mkdir(WP_PLUGIN_DIR . '/honeill-media-duplicate-manager', 0777, true);
mkdir(WP_PLUGIN_DIR . '/honeill-another');
mkdir(WP_PLUGIN_DIR . '/unrelated');
register_shutdown_function(static function () {
    array_map('rmdir', (array) glob(WP_PLUGIN_DIR . '/*'));
    rmdir(WP_PLUGIN_DIR);
});

// Every name the two shared files write out, so that one added there has to be removed here as well.
preg_match_all("/const [A-Z_]+ = 'honeill_mdm_([a-z_]+)'/", (string) file_get_contents(dirname(__DIR__) . '/includes/telemetry.php'), $statistics);
preg_match_all("/self::PREFIX \\. '_([a-z_]+)'/", (string) file_get_contents(dirname(__DIR__) . '/includes/logger.php'), $log);
$names = array_unique(array_merge($statistics[1], $log[1]));
check('uninstall: the names to look for were found', count($names) >= 11);

$fill = static function ($prefix) use ($names) {
    return array_combine(array_map(static function ($name) use ($prefix) { return $prefix . '_' . $name; }, $names), array_fill(0, count($names), 'x'));
};
$GLOBALS['options'][1] = $fill('honeill_mdm') + $fill('honeill_before') + array('honeill_plugins_telemetry_declined' => '1', 'another_option' => '1');
honeill_mdm_uninstall(array('honeill_mdm', 'honeill_before'), static function () {});
$gone = $GLOBALS['gone'];
$left = array_filter($names, static function ($name) use ($gone) {
    foreach (array('honeill_mdm_', 'honeill_before_') as $prefix) {
        // The names of tasks, user meta and the table are options in this test too, so each has to be gone one way or the other.
        if (isset($GLOBALS['options'][1][$prefix . $name]) && !array_intersect(array('task ' . $prefix . $name, 'user meta ' . $prefix . $name, 'DROP TABLE IF EXISTS wp_' . $prefix . $name), $gone)) {
            return true;
        }
    }
    return false;
});
check('uninstall: nothing the log or the statistics store is left, under this prefix or an earlier one' . ($left ? ': ' . implode(', ', $left) : ''), !$left);
check('uninstall: another plugin\'s option is left alone', get_option('another_option') === '1');
check('uninstall: while another HONeill plugin is there, the shared "No thanks" stays', get_option('honeill_plugins_telemetry_declined') === '1' && !in_array('user meta honeill_plugins_telemetry_later', $gone, true));

$GLOBALS['options'][1] = array('honeill_mdm_telemetry' => 'yes', 'honeill_mdm_install_id' => 'first', 'honeill_mdm_telemetry_forget' => array('id' => 'waiting', 'tries' => 3));
honeill_mdm_uninstall(array('honeill_mdm'), static function () {});
check('uninstall: a site that shares statistics asks for them to be erased, and repeats a request still waiting', $GLOBALS['posts'] === array(array('/forget', 'first'), array('/forget', 'waiting')));
check('uninstall: without saying which site it is', $GLOBALS['agent'] === 'honeill-media-duplicate-manager');
$GLOBALS['posts'] = array();
$GLOBALS['options'][1] = array('honeill_mdm_telemetry' => 'no', 'honeill_mdm_install_id' => 'first');
honeill_mdm_uninstall(array('honeill_mdm'), static function () {});
check('uninstall: a site that said no sends nothing', $GLOBALS['posts'] === array());

rmdir(WP_PLUGIN_DIR . '/honeill-another');
$GLOBALS['options'][1] = array('honeill_plugins_telemetry_declined' => '1');
honeill_mdm_uninstall(array('honeill_mdm'), static function () {});
check('uninstall: the last HONeill plugin takes the shared "No thanks" with it', get_option('honeill_plugins_telemetry_declined') === false && in_array('user meta honeill_plugins_telemetry_later', $GLOBALS['gone'], true));

$log = 'DROP TABLE IF EXISTS wp_honeill_mdm_log';
$GLOBALS['gone'] = array();
$early = null;
honeill_mdm_uninstall(array('honeill_mdm'), static function () use (&$early, $log) { $early = in_array($log, $GLOBALS['gone'], true); });
check('uninstall: the log goes last, with anything written to it while the plugin\'s own data went', $early === false && in_array($log, $GLOBALS['gone'], true));

$GLOBALS['sites'] = array(1, 2, 3);
$GLOBALS['options'] = array_fill(1, 3, array('honeill_mdm_log_level' => 'x'));
$own = array();
honeill_mdm_uninstall(array('honeill_mdm'), static function () use (&$own) { $own[] = $GLOBALS['site']; });
check('uninstall: on a network, every site is cleaned, by the shared part and by the plugin\'s own', $own === array(1, 2, 3) && array_filter($GLOBALS['options']) === array() && $GLOBALS['site'] === 1);

exit($failures ? 1 : 0);
