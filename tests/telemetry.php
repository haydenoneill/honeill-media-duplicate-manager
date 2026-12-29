<?php
/**
 * Checks for the consent steps in includes/telemetry.php, with their own WordPress stand-ins: what is
 * shared after each answer, and that counts a plugin adds later wait for their own yes.
 * The same file in every HONeill plugin apart from the prefix. Run on its own or through tests/run.php.
 */

define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);

final class Redirected extends Exception {}

$GLOBALS['screen'] = 'settings_page_honeill-media-duplicate-manager';
$GLOBALS['scripts'] = array();
$GLOBALS['home'] = 'https://www.whose-site.co.uk/blog';
$GLOBALS['environment'] = 'production';

$GLOBALS['options'] = array();
$GLOBALS['posts'] = array();
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['options']) ? $GLOBALS['options'][$k] : $d; }
function update_option($k, $v, $autoload = null) { $GLOBALS['options'][$k] = $v; return true; }
function delete_option($k) { unset($GLOBALS['options'][$k]); return true; }
function add_action(...$a) {}
function add_filter($hook, $callback) { $GLOBALS['filters'][$hook] = $callback; }
function register_deactivation_hook(...$a) {}
function current_user_can($cap) { return true; }
function check_admin_referer($action) { return 1; }
function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
function wp_unslash($s) { return $s; }
function wp_generate_uuid4() { return '11111111-2222-4333-8444-555555555555'; }
function wp_next_scheduled($hook) { return false; }
function wp_schedule_event(...$a) { return true; }
function wp_schedule_single_event(...$a) { return true; }
function wp_clear_scheduled_hook($hook) { return 0; }
function wp_get_referer() { return 'https://example.test/wp-admin/'; }
function add_query_arg($name, $value, $url) { return $url . '?' . $name . '=' . $value; }
function wp_safe_redirect($url) { throw new Redirected($url); } // handle() ends with exit: stop just before it
function wp_register_script(...$a) {}
function wp_enqueue_script($handle) { $GLOBALS['scripts'][] = $handle; }
function wp_add_inline_script(...$a) {}
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function wp_create_nonce($action) { return 'nonce'; }
function wp_json_encode($v) { return json_encode($v); }
function wp_safe_remote_post($url, $args) { $GLOBALS['posts'][] = $url; $GLOBALS['sent'] = $args; return array('code' => 204); }
function wp_remote_retrieve_response_code($r) { return $r['code']; }
function is_wp_error($v) { return false; }
function __($s) { return $s; }
function esc_html__($s) { return $s; }
function esc_html($s) { return $s; }
function esc_attr($s) { return $s; }
function esc_url($s) { return $s; }
function get_current_user_id() { return 1; }
function get_user_meta($user, $key, $single = false) { return ''; }
function get_current_screen() { return (object) array('id' => $GLOBALS['screen']); }
function wp_count_posts($type) { return (object) array('publish' => 2, 'inherit' => 3); }
function is_multisite() { return false; }
function sanitize_text_field($s) { return $s; }
function home_url($path = '') { return $GLOBALS['home'] . $path; }
function wp_parse_url($url, $part) { return parse_url($url, $part); }
function wp_get_environment_type() { return $GLOBALS['environment']; }
function get_bloginfo($show) { return $show === 'version' ? '7.2' : 'whose-site'; }
function get_locale() { return 'en_GB'; }
function apply_filters($hook, $value) { return array('a_count' => 1); }

require dirname(__DIR__) . '/includes/telemetry.php';

$failures = 0;
function check($label, $ok) {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

$T = 'Honeill_MDM_Telemetry';
$answer = static function ($choice) use ($T) {
    $_POST['choice'] = $choice;
    try {
        $T::handle();
    } catch (Redirected $e) {
        return $e->getMessage();
    }
};
// What the page says when it opens again after a choice.
$said = static function () use ($T) {
    $_GET = array('honeill_mdm_telemetry_said' => '1');
    ob_start();
    $T::said();
    $_GET = array();
    return strip_tags((string) ob_get_clean());
};
$setting = static function () use ($T) {
    ob_start();
    $T::render_setting();
    return (string) ob_get_clean();
};
$question = static function () use ($T) {
    unset($GLOBALS['honeill_plugins_telemetry_question_shown']);
    ob_start();
    $T::notice_own();
    return (string) ob_get_clean();
};
// Which question the plugin's own screen is showing, read from its buttons: 'statistics', 'counts', 'more' or ''.
$open = static function () use ($question) {
    $shown = $question();
    foreach (array('more' => 'more', 'counts' => 'counts', 'yes' => 'statistics') as $choice => $name) {
        if (strpos($shown, 'name="choice" value="' . $choice . '"') !== false) {
            return $name;
        }
    }
    return '';
};
$list = 'honeill_mdm_telemetry_counts_list';

// A plugin that first offered "first counts" and has since added "added count".
$T::boot(__FILE__, '9.9.9', array('settings_page_honeill-media-duplicate-manager'), array(1 => 'first counts', 2 => static function () { return 'added count'; }));
$names = $GLOBALS['filters']['removable_query_args'];
check('the names WordPress takes out of the address are added to whatever another plugin left of the list', array($names(null), $names(array('updated'))) === array(array('honeill_mdm_telemetry_said'), array('updated', 'honeill_mdm_telemetry_said')));

check('consent: nothing is shared before anyone answers', !$T::opted_in() && !$T::shares_counts() && !$T::shares_list(1) && $open() === 'statistics');
foreach (array('question' => $question(), 'setting' => $setting()) as $where => $text) {
    check('consent: the ' . $where . ' says who is asking, and that a random ID is sent and the address isn\'t', strpos($text, 'author, Hayden O\'Neill') !== false && strpos($text, 'a random ID') !== false && preg_match('/Never its address|site\'s address, its content and anything about its users or visitors are left out/', $text) === 1);
}
$answer('yes');
check('consent: Allow turns on basic statistics only, and feature counts become the next question', $T::opted_in() && !$T::shares_counts() && $open() === 'counts' && get_option($list) === 0);
$answer('counts');
check('consent: a yes to feature counts covers every count named in that question', $T::shares_counts() && $T::shares_list(1) && $T::shares_list(2) && $open() === '');
$answer('nocounts');
check('consent: stopping feature counts stops all of them', !$T::shares_counts() && !$T::shares_list(1) && get_option($list) === 0 && $open() === '');

// --- After a choice the page opens at the top: it has to say there what holds now.
$url = $answer('counts');
check('after a choice: the page that opens is told to say so', strpos($url, '?honeill_mdm_telemetry_said=1') !== false);
check('after a choice: it says what is sent, the counts included', $said() === 'Usage statistics: on. A technical report without your site\'s address is sent once a week. Feature counts: shared (first counts; added count).');
$answer('yes');
check('after a choice: while the counts are still being asked about, only the statistics', $open() === 'counts' && $said() === 'Usage statistics: on. A technical report without your site\'s address is sent once a week.');
$answer('no');
check('after a choice: off is said as plainly', $said() === 'Usage statistics: off. Nothing is sent.');
check('after a choice: the focus is put on it', in_array('honeill-mdm-telemetry-said', $GLOBALS['scripts'], true));
$GLOBALS['screen'] = 'plugins';
check('after a choice: on the plugin\'s own screens only', $said() === '');
ob_start();
$T::said();
check('after a choice: and only then', (string) ob_get_clean() === '');

// The question's X is remembered on every screen that shows the question, a list of posts included ("edit.php" to WordPress).
$T::boot(__FILE__, '9.9.9', array('edit-a_type'), '');
$GLOBALS['options'] = array();
$GLOBALS['scripts'] = array();
$GLOBALS['screen'] = 'edit-a_type';
$T::enqueue('edit.php');
check('dismissing: the script for it is on a list screen too', $GLOBALS['scripts'] === array('honeill-mdm-telemetry'));
$GLOBALS['screen'] = 'settings_page_honeill-media-duplicate-manager';
$T::boot(__FILE__, '9.9.9', array('settings_page_honeill-media-duplicate-manager'), array(1 => 'first counts', 2 => static function () { return 'added count'; }));

// A site that agreed before the plugin added a count (the upgrade records such a yes as list 1).
$GLOBALS['options'] = array('honeill_mdm_telemetry' => 'yes', 'honeill_mdm_install_id' => wp_generate_uuid4(), 'honeill_mdm_telemetry_counts' => 'yes', $list => 1);
check('consent: a site that agreed earlier keeps sharing what it agreed to, not the added count', $T::shares_counts() && $T::shares_list(1) && !$T::shares_list(2));
check('consent: and is asked once more about the added count', $open() === 'more');
$asked = $question();
check('consent: the question names the added count only, and offers a yes and a no', strpos($asked, 'This version can also send: added count.') !== false && strpos($asked, 'first counts') === false && strpos($asked, 'value="more"') !== false && strpos($asked, 'value="nomore"') !== false);
$shown = $setting();
check('consent: its settings say what is shared and what was added since', strpos($shown, 'Feature counts: shared (first counts).') !== false && strpos($shown, 'Added since you agreed, and not shared: added count.') !== false);
$answer('nomore');
check('consent: "Keep what I share now" ends the question and adds nothing', $open() === '' && $question() === '' && !$T::shares_list(2) && $T::shares_list(1) && $T::shares_counts());
$answer('more');
check('consent: it can still say yes later, from the settings', $T::shares_list(2) && $open() === '');
check('consent: then the settings list everything, with nothing left to add', strpos($setting(), 'Feature counts: shared (first counts; added count).') !== false && strpos($setting(), 'Added since you agreed') === false);

$GLOBALS['options'][$list] = 1;
unset($GLOBALS['options']['honeill_mdm_telemetry_counts_asked']);
$answer('more');
check('consent: "Share this too" on the question adds the new count straight away', $T::shares_list(2) && $open() === '');

// A yes from before the list number existed at all still counts as the first list only.
unset($GLOBALS['options'][$list], $GLOBALS['options']['honeill_mdm_telemetry_counts_asked']);
check('consent: an old yes with no list number recorded is never read as covering an added count', $T::shares_counts() && !$T::shares_list(2) && $open() === 'more');

$GLOBALS['options']['honeill_mdm_telemetry_counts'] = 'no';
$GLOBALS['options'][$list] = 0;
$answer('more');
check('consent: a site that shares no counts can\'t be moved onto the added one', !$T::shares_counts() && !$T::shares_list(2) && get_option($list) === 0);

$GLOBALS['options']['honeill_mdm_telemetry_counts'] = 'yes';
$GLOBALS['options'][$list] = 2;
$GLOBALS['posts'] = array();
$answer('no');
check('consent: turning statistics off stops everything and asks the service to erase the site', !$T::opted_in() && !$T::shares_counts() && !$T::shares_list(1) && count($GLOBALS['posts']) === 1 && substr($GLOBALS['posts'][0], -7) === '/forget');
check('consent: the list number stays, at 0, so reading it never costs a query', array_key_exists($list, $GLOBALS['options']) && $GLOBALS['options'][$list] === 0);

// Opening the privacy page must not tell it which site the reader came from: they may not have agreed to anything yet.
$GLOBALS['options'] = array();
$screens = $question() . $setting();
check('consent: the links to the privacy page don\'t say which site they were opened from', substr_count($screens, '/privacy?') === 2 && substr_count($screens, 'rel="noopener noreferrer"') === 2);
$help = (string) file_get_contents(dirname(__DIR__) . '/includes/help.php');
check('consent: nor does the one on the Help tab', substr_count($help, 'PRIVACY_URL') === substr_count($help, 'PRIVACY_URL) . \'" rel="noreferrer">\''));

// What a report holds is published in readme.txt and on the privacy page: a field is named there before it is added here.
$GLOBALS['wpdb'] = new stdClass();
$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.25.3 (Ubuntu)';
$GLOBALS['options'] = array('honeill_mdm_telemetry' => 'yes', 'honeill_mdm_install_id' => wp_generate_uuid4());
$report = $T::payload();
check('report: it holds the published fields and nothing else', array_keys($report) === array('install_id', 'plugin', 'plugin_version', 'wp_version', 'php_version', 'mysql_version', 'locale', 'multisite', 'test_site', 'posts', 'media', 'server_software', 'memory_limit', 'metrics'));
check('report: no feature counts without the second yes, and the web server without its version', $report['metrics'] === null && $report['server_software'] === 'nginx');

// Neither a report nor a request to erase says whose site it comes from, in the body or in the headers.
foreach (array('send', 'forget') as $request) {
    $GLOBALS['sent'] = array();
    $T::$request();
    check("report: \"$request\" doesn't say which site it is", strpos((string) json_encode($GLOBALS['sent']), 'whose-site') === false && ($GLOBALS['sent']['user-agent'] ?? '') === $T::SLUG . '/9.9.9' && strpos($GLOBALS['sent']['body'], $report['install_id']) !== false);
}
$kinds = array(
    'https://www.whose-site.co.uk/blog' => false, 'https://contest.com' => false, 'https://development-news.org' => false, 'https://test.com' => true, 'https://dev2.whose-site.co.uk' => true,
    'https://staging.whose-site.co.uk' => true, 'http://whose-site.local' => true, 'http://localhost:8080' => true, 'http://127.0.0.1:8890' => true, 'http://[::1]:8890' => true, 'https://name.kinsta.cloud' => true,
);
foreach ($kinds as $GLOBALS['home'] => $test) {
    check('report: ' . $GLOBALS['home'] . ($test ? ' counts as a test site' : ' counts as a live site'), $T::payload()['test_site'] === $test);
}
$GLOBALS['home'] = 'https://www.whose-site.co.uk';
$GLOBALS['environment'] = 'staging';
check('report: so does a site that says itself that it is one', $T::payload()['test_site'] === true);

// A plugin whose counts haven't changed since they were first offered: nobody is asked again.
$T::boot(__FILE__, '9.9.9', array('settings_page_honeill-media-duplicate-manager'), 'the only counts');
$GLOBALS['options'] = array('honeill_mdm_telemetry' => 'yes', 'honeill_mdm_install_id' => wp_generate_uuid4(), 'honeill_mdm_telemetry_counts' => 'yes', $list => 1);
check('consent: a plugin with one list of counts asks nothing more of a site that agreed', $T::shares_counts() && $open() === '' && $question() === '' && strpos($setting(), 'Added since you agreed') === false);

// A plugin that sends no feature counts.
$T::boot(__FILE__, '9.9.9', array('settings_page_honeill-media-duplicate-manager'), '');
$GLOBALS['options'] = array();
$answer('yes');
check('consent: a plugin with no feature counts never asks about them', $T::opted_in() && !$T::shares_counts() && !$T::shares_list(1) && $open() === '');

exit($failures ? 1 : 0);
