<?php
/**
 * Logic checks for the parts of the plugin that don't need a WordPress install.
 * WordPress functions are replaced by small stand-ins below. Run: php tests/run.php
 */

define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

$GLOBALS['stub'] = array('meta' => array(), 'urls' => array(), 'files' => array(), 'metadata' => array(), 'attached_files' => array());

function add_action(...$a) {}
function register_deactivation_hook(...$a) {}
function __($s) { return $s; }
function _n($single, $plural, $n) { return $n === 1 ? $single : $plural; }
function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); }
function wp_basename($p) { return basename((string) $p); }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function set_url_scheme($u, $s) { return preg_replace('#^\w+://#', $s . '://', $u); }
function wp_make_link_relative($u) { return preg_replace('#^(https?:)?//[^/]+#', '', $u); }
function esc_url_raw($u) { return $u; }
function wp_get_upload_dir() { return array('baseurl' => 'https://example.test/wp-content/uploads'); }
function wp_get_attachment_url($id) { return $GLOBALS['stub']['urls'][$id] ?? false; }
function wp_get_attachment_metadata($id) { return $GLOBALS['stub']['metadata'][$id] ?? array(); }
function get_attached_file($id) { return $GLOBALS['stub']['files'][$id] ?? false; }
function get_post_meta($id, $key = '', $single = false) { return $GLOBALS['stub']['meta'][$id][$key] ?? ''; }

final class Stub_WPDB
{
    public $postmeta = 'wp_postmeta';
    public $termmeta = 'wp_termmeta';
    public $usermeta = 'wp_usermeta';
    public $options = 'wp_options';
    public function prepare($sql, ...$args) { return array($sql, $args); }
    public function get_var($query)
    {
        $relative = $query[1][0];
        return in_array($relative, $GLOBALS['stub']['attached_files'], true) ? 1 : null;
    }
}
$GLOBALS['wpdb'] = new Stub_WPDB();

final class Honeill_Media_Duplicate_Manager_Telemetry
{
    public static function boot(...$a) {}
}

// Load the class without its trailing boot calls.
$source = file_get_contents(__DIR__ . '/../honeill-media-duplicate-manager.php');
$source = substr($source, 0, strpos($source, "require_once __DIR__ . '/includes/telemetry.php';"));
eval('?>' . $source);

function call(string $method, ...$args)
{
    $m = new ReflectionMethod('Honeill_Media_Duplicate_Manager', $method);
    $m->setAccessible(true);
    return $m->invokeArgs(null, $args);
}

$failures = 0;
function check(string $name, $actual, $expected): void
{
    global $failures;
    if ($actual === $expected) {
        echo "ok   {$name}\n";
        return;
    }
    $failures++;
    echo "FAIL {$name}\n     expected: " . var_export($expected, true) . "\n     actual:   " . var_export($actual, true) . "\n";
}

// --- Similar grouping: compare to the anchor only, never chain; cap group size. ---------------
// A and B differ by 4 bits, B and C by 4, A and C by 8. With a limit of 6, C must not join A's group.
$hashes = array(0 => '0000000000000000', 1 => '000000000000000f', 2 => '00000000000000ff', 3 => 'ffffffffffffffff');
$members = array(0 => array(10), 1 => array(11), 2 => array(12), 3 => array(13));
check('anchor grouping does not chain A~B~C', call('cluster_by_anchor', $hashes, $members, 6, 12), array(array(10, 11)));
check('anchor grouping: C pairs with nothing left', count(call('cluster_by_anchor', $hashes, $members, 8, 12)), 1);
check('group size is capped', call('cluster_by_anchor', array('0000000000000000'), array(array(1, 2, 3, 4, 5)), 6, 3), array(array(1, 2, 3)));

// --- Skip reasons survive the redirect. -------------------------------------------------------
$encoded = call('encode_skipped', array('changed' => 2, 'notingroup' => 1));
check('skip reasons round-trip', call('decode_skipped', sanitize_key($encoded)), array('changed' => 2, 'notingroup' => 1));

// --- Merge notice wording. ---------------------------------------------------------------------
$zero = call('merge_result_message', 'delete', 0, 0, array('changed' => 1));
check('nothing merged is an error', $zero['type'], 'error');
check('nothing merged says why', strpos($zero['text'], 'no longer identical') !== false, true);
check('one duplicate is singular', call('merge_result_message', 'delete', 1, 3, array())['text'], '1 duplicate was merged and deleted. 3 references were updated.');
check('two duplicates are plural', strpos(call('merge_result_message', 'delete', 2, 1, array())['text'], '2 duplicates were merged') === 0, true);

// --- Repointing resized URLs that aren't listed in the old image's metadata. ------------------
$uploads = sys_get_temp_dir() . '/honeill-test-' . getmypid();
@mkdir($uploads . '/2021/02', 0777, true);
touch($uploads . '/2021/02/master-1440x945.jpg');

$GLOBALS['stub']['urls'] = array(
    5 => 'https://example.test/wp-content/uploads/2020/01/photo.jpg',
    9 => 'https://example.test/wp-content/uploads/2021/02/master.jpg',
);
$GLOBALS['stub']['files'] = array(9 => $uploads . '/2021/02/master.jpg');
$GLOBALS['stub']['attached_files'] = array('2020/01/photo-800x800.jpg'); // a real upload that happens to look like a size

$prop = new ReflectionProperty('Honeill_Media_Duplicate_Manager', 'resized');
$prop->setAccessible(true);
$prop->setValue(null, call('build_resized_context', 5, 9));

$content = '<img src="https://example.test/wp-content/uploads/2020/01/photo-1440x945.jpg">'
    . '<img src="/wp-content/uploads/2020/01/photo-410x270.jpg">'
    . '<img src="https://example.test/wp-content/uploads/2020/01/photo-1-300x200.jpg">'
    . '<img src="https://example.test/wp-content/uploads/2020/01/photo-800x800.jpg">'
    . '{"url":"https:\/\/example.test\/wp-content\/uploads\/2020\/01\/photo-410x270.jpg"}';
$expected = '<img src="https://example.test/wp-content/uploads/2021/02/master-1440x945.jpg">'
    . '<img src="/wp-content/uploads/2021/02/master.jpg">'
    . '<img src="https://example.test/wp-content/uploads/2020/01/photo-1-300x200.jpg">'
    . '<img src="https://example.test/wp-content/uploads/2020/01/photo-800x800.jpg">'
    . '{"url":"https:\/\/example.test\/wp-content\/uploads\/2021\/02\/master.jpg"}';
check('resized URLs move to the matching size, else the full master', call('replace_resized_urls', $content), $expected);

$prop->setValue(null, call('build_resized_context', 5, 0));
check('counting mode marks resized URLs as references', call('replace_resized_urls', 'x/wp-content/uploads/2020/01/photo-410x270.jpg') !== 'x/wp-content/uploads/2020/01/photo-410x270.jpg', true);
$prop->setValue(null, null);

// --- Yoast's stored image IDs are known attachment references. --------------------------------
check('Yoast og:image ID is an image reference', call('id_reference_mode', 'wp_postmeta', '_yoast_wpseo_opengraph-image-id', 1), 'id');
check('Unrelated numbers are not', call('id_reference_mode', 'wp_postmeta', 'price', 1), 'none');

unlink($uploads . '/2021/02/master-1440x945.jpg');

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
