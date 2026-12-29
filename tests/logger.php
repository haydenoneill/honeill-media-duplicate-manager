<?php
/**
 * Checks for includes/logger.php, with their own WordPress stand-ins: what is recorded and what never is, the
 * Diagnostics tab and its two forms, the WP-CLI listing and the line in Site Health.
 * The same file in every HONeill plugin apart from the prefix. Run on its own or through tests/run.php.
 */

namespace WP_CLI\Utils {
    function format_items($format, $items, $fields) { $GLOBALS['listed'] = array($format, $items, $fields); }
}

namespace {
define('ABSPATH', __DIR__ . '/');
define('DAY_IN_SECONDS', 86400);
define('HONEILL_MDM_VERSION', '9.9.9');

$GLOBALS['options'] = array('honeill_mdm_log_db' => '1', 'date_format' => 'Y-m-d', 'time_format' => 'H:i');
$GLOBALS['script'] = '';
function get_option($k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function update_option($k, $v, $autoload = null) { $GLOBALS['options'][$k] = $v; return true; }
function add_action(...$a) {}
function apply_filters($hook, $value) { return $value; }
function __($s) { return $s; }
function _n($one, $many, $n) { return $n === 1 ? $one : $many; }
function esc_sql($s) { return $s; }
function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
function esc_attr($s) { return esc_html($s); }
function esc_url($s) { return esc_html($s); }
function esc_textarea($s) { return esc_html($s); }
function esc_html__($s) { return esc_html($s); }
function esc_attr__($s) { return esc_html($s); }
function sanitize_key($s) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $s)); }
function absint($n) { return abs((int) $n); }
function wp_unslash($s) { return $s; }
function wp_json_encode($v, $flags = 0) { return json_encode($v, $flags); }
function wp_date($format, $time) { return gmdate($format, $time); }
function get_bloginfo($show) { return '7.2'; }
function admin_url($path = '') { return 'https://example.test/wp-admin/' . $path; }
function is_network_admin() { return false; }
function wp_create_nonce($action) { return 'nonce-for-' . $action; }
function wp_get_referer() { return false; }
function wp_die($page) { throw new RuntimeException($page); }
function selected($a, $b) { return (string) $a === (string) $b ? ' selected' : ''; }
function submit_button($text, $type, $name, $wrap, $other = array()) { echo '<input type="submit" value="' . esc_attr($text) . '">'; }
function wp_register_script(...$a) {}
function wp_enqueue_script(...$a) {}
function wp_add_inline_script($handle, $script) { $GLOBALS['script'] = $script; }
final class WP_CLI { public static function success($s) { $GLOBALS['said'] = $s; } }

/** The log's table as an array, newest last. */
$GLOBALS['wpdb'] = new class() {
    public $prefix = 'wp_';
    public $rows = array();
    public function insert($table, $row) { $this->rows[] = (object) (array('id' => count($this->rows) + 1) + $row); }
    public function prepare($sql, ...$args) { return vsprintf(str_replace('%s', "'%s'", $sql), $args); }
    private function matching($sql) {
        preg_match('/level <= (\d+)/', $sql, $level);
        return array_filter($this->rows, static function ($row) use ($level) { return $row->level <= (int) $level[1]; });
    }
    public function get_results($sql) { preg_match('/LIMIT (\d+)/', $sql, $limit); return array_slice(array_reverse($this->matching($sql)), 0, (int) $limit[1]); }
    public function get_var($sql) { return count($this->matching($sql)); }
    public function query($sql) { if (strpos($sql, 'TRUNCATE') === 0) { $this->rows = array(); } }
};

require dirname(__DIR__) . '/includes/logger.php';

$failures = 0;
function check($label, $ok) {
    global $failures;
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) {
        $failures++;
    }
}

$L = 'Honeill_MDM_Logger';
$tab = static function (array $more = array()) use ($L) {
    ob_start();
    $L::screen($more + array('action' => 'an_action', 'about' => 'What it notes.', 'never' => 'Names are never noted.', 'help' => 'https://example.test/help', 'system' => ', image library: GD'));
    return (string) ob_get_clean();
};
$rows = static function () { return $GLOBALS['wpdb']->rows; };

// --- What is recorded
$L::boot(static function () { return array('s3cret/key', ''); });
$L::info('ignored', 'Below the level.');
check('log: errors and warnings by default, and a call below the level writes nothing', $L::level() === $L::WARNING && $rows() === array());
$html = $tab();
check('Diagnostics: an empty log says so, and has nothing to filter or clear', strpos($html, 'Nothing recorded yet.') !== false && strpos($html, 'Filter') === false && strpos($html, 'Clear diagnostics') === false);
check('Diagnostics: the text the Help tab asks for is there all the same, with the versions', strpos($html, 'readonly>HONeill Media Duplicate Manager 9.9.9, WordPress 7.2, PHP ' . PHP_VERSION . ", image library: GD\nNothing recorded.</textarea>") !== false && strpos($html, 'id="honeill-mdm-log-copy"') !== false);
$L::error('honeill_mdm_failed', 'Could not open https://example.test/s3cret/key or s3cret%2Fkey', array('licence_key' => 'abc', 'address' => '192.0.2.7', 'reply' => array('cookie' => 'x', 'url' => '/s3cret/key'), 'tries' => 2));
$last = $rows()[0];
check('log: secrets, credentials and IP addresses never reach the table', $last->message === 'Could not open https://example.test/[redacted] or [redacted]' && json_decode($last->context, true) === array('licence_key' => '[redacted]', 'address' => '[IP address]', 'reply' => array('cookie' => '[redacted]', 'url' => '/[redacted]'), 'tries' => 2));
check('log: a code is stored without the plugin\'s prefix', $last->code === 'failed');
$L::set_level($L::DEBUG);
$L::debug('step', 'A <b>step</b>.');
check('log: "Everything" records everything', count($rows()) === 2 && $L::level() === $L::DEBUG);

// --- The Diagnostics tab
$html = $tab();
check('Diagnostics: says when "Everything" switches itself off', strpos($html, 'Debug logging switches itself off at ' . gmdate('Y-m-d H:i', $GLOBALS['options']['honeill_mdm_log_level']['until'])) !== false);
$GLOBALS['options']['honeill_mdm_log_level']['until'] = time() - 1;
check('log: "Everything" goes back to the level before it after 24 hours', $L::level() === $L::WARNING);
$html = $tab();
check('Diagnostics: otherwise how long entries are kept, and what is never noted', strpos($html, 'Entries are kept for 30 days (at most 1,000). Names are never noted.') !== false);
check('Diagnostics: the entries, newest first, with their markup made harmless', strpos($html, 'A &lt;b&gt;step&lt;/b&gt;.') !== false && strpos($html, '<b>') === false && strpos($html, 'step') < strpos($html, 'Could not open'));
check('Diagnostics: the text for support names the versions and holds every entry', strpos($html, 'readonly>HONeill Media Duplicate Manager 9.9.9, WordPress 7.2, PHP ' . PHP_VERSION . ", image library: GD\n") !== false && substr_count($html, ' UTC  ') === 2 && strpos($html, '  ERROR  failed  ') !== false);
check('Diagnostics: a button copies it, and the page has the script for that', strpos($html, 'id="honeill-mdm-log-copy"') !== false && strpos($GLOBALS['script'], "getElementById('honeill-mdm-log-copy')") !== false);
check('Diagnostics: both forms go to the plugin\'s own action with its nonce, and clearing asks first', substr_count($html, 'name="action" value="an_action"') === 2 && substr_count($html, 'value="nonce-for-an_action"') === 2 && substr_count($html, 'data-confirm="Delete every diagnostic entry?') === 1);
preg_match_all('/ id="([^"]+)"/', $html, $ids);
check('Diagnostics: no id twice', count($ids[1]) === count(array_unique($ids[1])) && count($ids[1]) >= 4);
$html = $tab(array('manage' => false, 'below' => true));
check('Diagnostics: someone who may only look gets no form that changes anything', strpos($html, 'method="post"') === false && strpos($html, 'Could not open') !== false && strpos($html, 'Copy to clipboard') !== false);
check('Diagnostics: an add-on\'s log has headings one level lower', strpos($html, '<h3>') !== false && strpos($html, '<h2>') === false);
$_GET = array('level' => '1', 'page' => 'the-page', 'tab' => 'the-tab');
$html = $tab();
check('Diagnostics: the entries can be narrowed to a level, on the same tab', substr_count($html, '<tr><td>') === 1 && strpos($html, 'name="page" value="the-page"') !== false && strpos($html, 'name="tab" value="the-tab"') !== false && strpos($html, '<option value="1" selected>Errors</option>') !== false);

// --- The forms behind it
$_POST = array('level' => '3');
check('Diagnostics: the level is saved', $L::save() === 'Logging level saved.' && $L::level() === $L::INFO);
$_POST = array('level' => '99');
$L::save();
check('Diagnostics: and never outside the list', $L::level() === $L::DEBUG);

// --- WP-CLI
$L::cli(array(), array('limit' => '1', 'format' => 'json'));
check('WP-CLI: lists the newest entries', $GLOBALS['listed'][0] === 'json' && array_column($GLOBALS['listed'][1], 'level') === array('debug') && $GLOBALS['listed'][2] === array('time', 'level', 'code', 'message', 'context'));

// --- Site Health
$good = array('status' => 'good', 'label' => 'All well', 'description' => '', 'actions' => '');
$health = $L::health($good, 'https://example.test/diagnostics');
check('Site Health: an error in the last 24 hours is worth a look, with a link to Diagnostics', $health['status'] === 'recommended' && $health['label'] === 'HONeill Media Duplicate Manager had 1 problem in the last 24 hours' && strpos($health['actions'], 'https://example.test/diagnostics') !== false);
check('Site Health: what the plugin itself has to say comes first', $L::health(array('status' => 'critical') + $good, '') === array('status' => 'critical') + $good);

// --- Clearing
$_POST = array('action' => 'an_action', 'clear' => '1', 'ticked' => array('3', '"4"'));
try { $L::save(); $html = ''; } catch (RuntimeException $page) { $html = $page->getMessage(); }
check('Diagnostics: where the page\'s script hasn\'t asked, the server does, and has everything sent again with the answer', strpos($html, 'Delete every diagnostic entry?') !== false && strpos($html, 'name="action" value="an_action"') !== false && strpos($html, 'name="ticked[]" value="3"><input type="hidden" name="ticked[]" value="&quot;4&quot;"') !== false && strpos($html, 'name="asked" value="1"') !== false && $rows() !== array());
$_POST = array('clear' => '1', 'asked' => '1');
check('Diagnostics: clearing empties the log', $L::save() === 'Diagnostics cleared.' && $rows() === array());
check('Site Health: with no errors nothing changes', $L::health($good, '') === $good);
$L::error('again', 'Again.');
$L::cli(array('clear'), array());
check('WP-CLI: "clear" empties the log', $GLOBALS['said'] === 'Diagnostics cleared.' && $rows() === array());
unset($GLOBALS['options']['honeill_mdm_log_db']);
$GLOBALS['wpdb'] = null;
check('Site Health: a site whose log has never been made is not asked about it', $L::health($good, '') === $good);

exit($failures ? 1 : 0);
}
