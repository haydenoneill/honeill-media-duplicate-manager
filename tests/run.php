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
function update_post_meta($id, $key, $value) { $GLOBALS['stub']['meta'][$id][$key] = $value; return true; }
function wp_update_attachment_metadata($id, $meta) { $GLOBALS['stub']['metadata'][$id] = $meta; return true; }
function is_serialized($data)
{
    if (!is_string($data)) {
        return false;
    }
    $data = trim($data);
    return $data === 'N;' || (bool) preg_match('/^([adObis]):/', $data) && @unserialize($data) !== false || $data === 'b:0;';
}
function wp_json_encode($data, $options = 0, $depth = 512) { return json_encode($data, $options, $depth); }
function wp_normalize_path($p) { return str_replace('\\', '/', (string) $p); }
function wp_check_filetype($file)
{
    $types = array('jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml');
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return array('ext' => $ext, 'type' => $types[$ext] ?? false);
}

final class Stub_WPDB
{
    public $postmeta = 'wp_postmeta';
    public $termmeta = 'wp_termmeta';
    public $usermeta = 'wp_usermeta';
    public $options = 'wp_options';
    public $updates = array();
    public $queries = array();
    public function prepare($sql, ...$args) { return array($sql, $args); }
    public function update($table, $data, $where) { $this->updates[] = array($table, $data, $where); return 1; }
    public function query($sql) { $this->queries[] = $sql; return 0; }
    public function get_var($query)
    {
        $relative = $query[1][0];
        return in_array($relative, $GLOBALS['stub']['attached_files'], true) ? 1 : null;
    }
}
$GLOBALS['wpdb'] = new Stub_WPDB();

final class Honeill_MDM_Telemetry
{
    public static function boot(...$a) {}
}

$GLOBALS['stub']['options'] = array();
$GLOBALS['stub']['actions'] = array();
$GLOBALS['stub']['logged'] = array();
function get_option($k, $d = false) { return $GLOBALS['stub']['options'][$k] ?? $d; }
function update_option($k, $v, $autoload = null) { $GLOBALS['stub']['options'][$k] = $v; return true; }
function add_option($k, $v, $deprecated = '', $autoload = null) { if (!isset($GLOBALS['stub']['options'][$k])) { $GLOBALS['stub']['options'][$k] = $v; } return true; }
function delete_option($k) { unset($GLOBALS['stub']['options'][$k]); return true; }
function delete_transient($k) { return true; }
function wp_using_ext_object_cache() { return false; }
function do_action($hook, ...$args) { $GLOBALS['stub']['actions'][] = array_merge(array($hook), $args); }
function get_current_user_id() { return 7; }

final class Honeill_MDM_Logger
{
    public const ERROR = 1;
    public const WARNING = 2;
    public const INFO = 3;
    public const DEBUG = 4;
    public static function info($code, $message, $context = array()) { $GLOBALS['stub']['logged'][] = array('info', $code, $context); }
    public static function __callStatic($name, $args) { $GLOBALS['stub']['logged'][] = array_merge(array($name), $args); }
}

// Load the class (its traits first) without booting it.
$main = dirname(__DIR__) . '/honeill-media-duplicate-manager.php';
define('HONEILL_MDM_VERSION', preg_match('/^ \* Version: (\S+)$/m', (string) file_get_contents($main), $m) ? $m[1] : '');
define('HONEILL_MDM_FILE', $main);
preg_match_all("#^require_once __DIR__ \\. '(/includes/[a-z-]+\\.php)';#m", (string) file_get_contents($main), $m);
foreach ($m[1] as $honeill_mdm_file) {
    if (!in_array($honeill_mdm_file, array('/includes/upgrade.php', '/includes/telemetry.php', '/includes/logger.php', '/includes/deprecated.php', '/includes/help.php', '/includes/cli.php'), true)) {
        require dirname(__DIR__) . $honeill_mdm_file;
    }
}

function call(string $method, ...$args)
{
    $m = new ReflectionMethod('Honeill_MDM', $method);
    $m->setAccessible(true);
    return $m->invokeArgs(null, $args);
}

/** Fingerprint a file; returns [fingerprint, skip reason]. */
function fingerprint(string $file): array
{
    $m = new ReflectionMethod('Honeill_MDM', 'create_visual_fingerprint');
    $m->setAccessible(true);
    $reason = '';
    $args = array($file, &$reason);
    $result = $m->invokeArgs(null, $args);
    return array($result, $reason);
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

// --- Bucketed grouping gives exactly the same groups as comparing every pair. ----------------------
function brute_force_groups(array $hashes, array $members, int $max, int $size): array
{
    $keys = array_keys($hashes);
    $assigned = array();
    $clusters = array();
    foreach ($keys as $pos => $i) {
        if (isset($assigned[$i])) {
            continue;
        }
        $assigned[$i] = true;
        $ids = array_slice($members[$i], 0, $size);
        for ($k = $pos + 1; $k < count($keys) && count($ids) < $size; $k++) {
            $j = $keys[$k];
            if (!isset($assigned[$j]) && call('hamming_distance', $hashes[$i], $hashes[$j]) <= $max) {
                $assigned[$j] = true;
                foreach ($members[$j] as $id) {
                    if (count($ids) < $size) {
                        $ids[] = $id;
                    }
                }
            }
        }
        if (count($ids) > 1) {
            $clusters[] = array_values(array_unique($ids));
        }
    }
    return $clusters;
}
mt_srand(42);
$hashes = array();
$members = array();
for ($n = 0; $n < 400; $n++) {
    // Families of near-identical hashes, so plenty of real matches at every distance.
    $base = $n % 40 === 0 || !$hashes ? sprintf('%08x%08x', mt_rand(), mt_rand()) : $hashes[mt_rand(0, count($hashes) - 1)];
    $bin = str_pad(base_convert(substr($base, 0, 8), 16, 2), 32, '0', STR_PAD_LEFT) . str_pad(base_convert(substr($base, 8), 16, 2), 32, '0', STR_PAD_LEFT);
    for ($f = mt_rand(0, 5); $f > 0; $f--) {
        $b = mt_rand(0, 63);
        $bin[$b] = $bin[$b] === '1' ? '0' : '1';
    }
    $hashes[$n] = sprintf('%08s%08s', base_convert(substr($bin, 0, 32), 2, 16), base_convert(substr($bin, 32), 2, 16));
    $members[$n] = array($n + 1000);
}
foreach (array(2, 6, 10, 20) as $max) {
    check("bucketed grouping matches brute force at distance {$max}", call('cluster_by_anchor', $hashes, $members, $max, 12), brute_force_groups($hashes, $members, $max, 12));
}

$big = array();
$big_members = array();
for ($n = 0; $n < 25000; $n++) {
    $big[$n] = sprintf('%08x%08x', mt_rand(), mt_rand());
    $big_members[$n] = array($n);
}
$t = microtime(true);
call('cluster_by_anchor', $big, $big_members, 6, 12);
$seconds = microtime(true) - $t;
echo '     (25,000 distinct fingerprints grouped in ' . round($seconds, 2) . "s)\n";
check('25,000 distinct fingerprints group in under 10 seconds', $seconds < 10, true);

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

$prop = new ReflectionProperty('Honeill_MDM', 'resized');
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

// --- Thumbnails keep their size when repointed (issue #21). -----------------------------------------
$GLOBALS['stub']['urls'] = array(
    50 => 'https://example.test/wp-content/uploads/2020/01/copy.jpg',
    51 => 'https://example.test/wp-content/uploads/2021/02/master.jpg',
);
$GLOBALS['stub']['files'][51] = $uploads . '/2021/02/master.jpg';
$GLOBALS['stub']['metadata'][50] = array('width' => 1500, 'height' => 1000, 'sizes' => array(
    'medium' => array('file' => 'copy-300x200.jpg', 'width' => 300, 'height' => 200),
    'medium_large' => array('file' => 'copy-768x512.jpg', 'width' => 768, 'height' => 512),
    'thumbnail' => array('file' => 'copy-150x150.jpg', 'width' => 150, 'height' => 150),
));
$GLOBALS['stub']['metadata'][51] = array('width' => 1500, 'height' => 1000, 'sizes' => array(
    'medium' => array('file' => 'master-300x200.jpg', 'width' => 300, 'height' => 200),
    'banner' => array('file' => 'master-1200x400.jpg', 'width' => 1200, 'height' => 400),
    'large' => array('file' => 'master-1024x683.jpg', 'width' => 1024, 'height' => 683),
    'square' => array('file' => 'master-200x200.jpg', 'width' => 200, 'height' => 200),
));
$GLOBALS['stub']['attached_files'] = array();
$map = call('build_url_map', 50, 51);
$prop = new ReflectionProperty('Honeill_MDM', 'resized');
$prop->setAccessible(true);
$prop->setValue(null, call('build_resized_context', 50, 51));
$post = '<img src="https://example.test/wp-content/uploads/2020/01/copy-300x200.jpg" srcset="https://example.test/wp-content/uploads/2020/01/copy-768x512.jpg 768w, https://example.test/wp-content/uploads/2020/01/copy-150x150.jpg 150w" class="wp-image-50">'
    . '<img src="https://example.test/wp-content/uploads/2020/01/copy-600x400.jpg">';
check('thumbnail URLs of a merged copy move to the master\'s same size, else the nearest larger one', call('replace_in_string', $post, $map, 50, 51),
    '<img src="https://example.test/wp-content/uploads/2021/02/master-300x200.jpg" srcset="https://example.test/wp-content/uploads/2021/02/master-1024x683.jpg 768w, https://example.test/wp-content/uploads/2021/02/master-200x200.jpg 150w" class="wp-image-51">'
    . '<img src="https://example.test/wp-content/uploads/2021/02/master-1024x683.jpg">');
check('the nearest larger size prefers the same shape', call('nearest_size_file', $GLOBALS['stub']['metadata'][51], 768, 512), 'master-1024x683.jpg');
check('a wider size is used when no same-shaped one is big enough', call('nearest_size_file', $GLOBALS['stub']['metadata'][51], 1100, 300), 'master-1200x400.jpg');
check('nothing big enough means the full image', call('nearest_size_file', $GLOBALS['stub']['metadata'][51], 2000, 1000), '');
$prop->setValue(null, null);

// --- Elementor and other {id, url} image objects (issue #22). ------------------------------------
$seed = new ReflectionProperty('Honeill_MDM', 'seed');
$seed->setAccessible(true);
$seed->setValue(null, '/wp-content/uploads/2020/01/copy');
$map = call('build_url_map', 50, 51);
$elementor = json_encode(array(
    array('id' => '5f3e2a1', 'elType' => 'section', 'settings' => array('background_image' => array('url' => 'https://example.test/wp-content/uploads/2020/01/copy.jpg', 'id' => 50, 'size' => '', 'alt' => '', 'source' => 'library')), 'elements' => array(
        array('id' => '50', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => array('image' => array('url' => 'https://example.test/wp-content/uploads/2020/01/copy-300x200.jpg', 'id' => 50, 'size' => 'medium', 'alt' => 'A copy', 'source' => 'library'), 'title' => 'Café 50'), 'elements' => array()),
        array('id' => 'a1b2c3d', 'elType' => 'widget', 'widgetType' => 'image-gallery', 'settings' => array('wp_gallery' => array(array('id' => 50, 'url' => 'https://example.test/wp-content/uploads/2020/01/copy.jpg'), array('id' => 7, 'url' => 'https://example.test/wp-content/uploads/2019/05/other.jpg'))), 'elements' => array()),
        array('id' => 'e9f8a7b', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => array('link' => array('id' => 50, 'url' => 'https://example.test/about/')), 'elements' => array()),
        array('id' => 'c0ffee1', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => array('editor' => '<img class="wp-image-50" src="https://example.test/wp-content/uploads/2020/01/copy-300x200.jpg">', 'empty' => new stdClass()), 'elements' => array()),
    )),
));
check('Elementor data is read as JSON', call('id_reference_mode', 'wp_postmeta', '_elementor_data', 1), 'json');
$out = call('replace_in_value', $elementor, $map, 50, 51, 'json');
$doc = json_decode($out, true);
check('Elementor background image moves to the master', $doc[0]['settings']['background_image'], array('url' => 'https://example.test/wp-content/uploads/2021/02/master.jpg', 'id' => 51, 'size' => '', 'alt' => '', 'source' => 'library'));
check('Elementor image widget keeps its size and moves to the master', array($doc[0]['elements'][0]['settings']['image']['id'], $doc[0]['elements'][0]['settings']['image']['url']), array(51, 'https://example.test/wp-content/uploads/2021/02/master-300x200.jpg'));
check('Elementor gallery: only the copy moves', $doc[0]['elements'][1]['settings']['wp_gallery'], array(array('id' => 51, 'url' => 'https://example.test/wp-content/uploads/2021/02/master.jpg'), array('id' => 7, 'url' => 'https://example.test/wp-content/uploads/2019/05/other.jpg')));
check('an element or link that only shares the number is untouched', array($doc[0]['elements'][0]['id'], $doc[0]['elements'][2]['settings']['link']['id']), array('50', 50));
check('HTML inside Elementor widgets is repointed', $doc[0]['elements'][3]['settings']['editor'], '<img class="wp-image-51" src="https://example.test/wp-content/uploads/2021/02/master-300x200.jpg">');
check('Elementor data is written back the way Elementor saves it', strpos($out, '"empty":{}') !== false && strpos($out, '\/wp-content\/') !== false && strpos($out, 'Caf' . '\\u00e9') !== false, true);
check('Elementor data that doesn\'t use the image is left byte for byte', call('replace_in_value', json_encode(array(array('id' => 'x', 'settings' => array('image' => array('id' => 7, 'url' => 'https://example.test/wp-content/uploads/2019/05/other.jpg'))))), $map, 50, 51, 'json'), json_encode(array(array('id' => 'x', 'settings' => array('image' => array('id' => 7, 'url' => 'https://example.test/wp-content/uploads/2019/05/other.jpg'))))));
$counting = new ReflectionProperty('Honeill_MDM', 'counting');
$counting->setAccessible(true);
$counting->setValue(null, true);
$idonly = json_encode(array(array('settings' => array('image' => array('id' => 50, 'url' => 'https://example.test/wp-content/uploads/2020/01/copy.jpg')))));
check('an Elementor image counts as a use', call('replace_in_value', $idonly, call('build_url_map', 50, 0), 50, 0, 'json') !== $idonly, true);
$counting->setValue(null, false);
$settings = array('background_image' => array('url' => 'https://example.test/wp-content/uploads/2020/01/copy.jpg', 'id' => '50'), 'menu' => array('id' => 50, 'url' => 'https://example.test/contact/'));
check('image objects in serialised settings move too', call('replace_in_value', $settings, $map, 50, 51, 'none'), array('background_image' => array('url' => 'https://example.test/wp-content/uploads/2021/02/master.jpg', 'id' => '51'), 'menu' => array('id' => 50, 'url' => 'https://example.test/contact/')));
$seed->setValue(null, '');

// --- Yoast's stored image IDs are known attachment references. --------------------------------
check('Yoast og:image ID is an image reference', call('id_reference_mode', 'wp_postmeta', '_yoast_wpseo_opengraph-image-id', 1), 'id');
check('Unrelated numbers are not', call('id_reference_mode', 'wp_postmeta', 'price', 1), 'none');

// --- Suggested master: used on the site, then highest resolution, then oldest. ----------------
$items = array(
    array('id' => 1, 'usage' => 0, 'width' => 4000, 'height' => 3000, 'timestamp' => 100),
    array('id' => 2, 'usage' => 3, 'width' => 800, 'height' => 600, 'timestamp' => 300),
    array('id' => 3, 'usage' => 1, 'width' => 1600, 'height' => 1200, 'timestamp' => 200),
    array('id' => 4, 'usage' => 1, 'width' => 1600, 'height' => 1200, 'timestamp' => 50),
    array('id' => 5, 'usage' => 9, 'width' => 9000, 'height' => 9000, 'timestamp' => 1, 'missing' => true),
);
usort($items, array('Honeill_MDM', 'sort_items_by_keep_priority'));
check('master order: used, resolution, oldest; missing files last', array_column($items, 'id'), array(4, 3, 2, 1, 5));

// --- "Keep all" sets: hidden until a new image joins the group. --------------------------------
$sets = array(array(3, 7, 9));
check('a dismissed group stays hidden', call('is_dismissed', array(9, 3), $sets), true);
check('a group with a new image comes back', call('is_dismissed', array(3, 7, 12), $sets), false);

// --- Low-detail and shape checks. -------------------------------------------------------------
check('two photos: hash distance decides', call('visually_compatible', '350|' . str_repeat('88', 15) . '|1500', '340|' . str_repeat('99', 15) . '|1500', 6, 6), true);
check('two low-detail images with different colours never match', call('visually_compatible', '120|' . str_repeat('ff', 12) . 'dc1e1e|1000', '110|' . str_repeat('ff', 12) . '1e1edc|1000', 2, 6), false);
check('two low-detail images need a much closer hash', call('visually_compatible', '120|' . str_repeat('ff', 15) . '|1000', '110|' . str_repeat('ff', 15) . '|1000', 5, 6), false);
check('same low-detail image matches', call('visually_compatible', '120|' . str_repeat('ff', 15) . '|1000', '118|' . str_repeat('ff', 15) . '|1000', 1, 6), true);
check('different shapes need a close match', call('visually_compatible', '350|' . str_repeat('88', 15) . '|1500', '350|' . str_repeat('88', 15) . '|1000', 5, 6), false);
check('hashes from older versions use distance only', call('visually_compatible', '', '120|' . str_repeat('ff', 15) . '|1000', 6, 6), true);

// --- Real fingerprints from generated images (GD, plus Imagick where installed). --------------
$dir = $uploads . '/images';
@mkdir($dir, 0777, true);
mt_srand(7);
$photo = imagecreatetruecolor(400, 300);
for ($y = 0; $y < 300; $y += 10) {
    for ($x = 0; $x < 400; $x += 10) {
        $c = imagecolorallocate($photo, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
        imagefilledrectangle($photo, $x, $y, $x + 9, $y + 9, $c);
    }
}
imagejpeg($photo, $dir . '/photo.jpg', 90);
$small = imagecreatetruecolor(200, 150);
imagecopyresampled($small, $photo, 0, 0, 0, 0, 200, 150, 400, 300);
imagepng($small, $dir . '/photo-small.png');

$logo = function (string $file, array $rgb) {
    $im = imagecreatetruecolor(300, 300);
    imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
    imagefilledellipse($im, 150, 150, 120, 120, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
    imagepng($im, $file);
};
$logo($dir . '/logo-red.png', array(220, 30, 30));
$logo($dir . '/logo-blue.png', array(30, 30, 220));

$fp_photo = fingerprint($dir . '/photo.jpg')[0];
$fp_small = fingerprint($dir . '/photo-small.png')[0];
$fp_red = fingerprint($dir . '/logo-red.png')[0];
$fp_blue = fingerprint($dir . '/logo-blue.png')[0];
$d = call('hamming_distance', $fp_photo['hash'], $fp_small['hash']);
check('a resized, re-encoded copy hashes within 6 bits', $d <= 6, true);
check('a photo is not low-detail', call('parse_visual_info', $fp_photo['info'])['detail'] >= 200, true);
check('a logo on white is low-detail', call('parse_visual_info', $fp_red['info'])['detail'] < 200, true);
check('red and blue logos are kept apart', call('visually_compatible', $fp_red['info'], $fp_blue['info'], call('hamming_distance', $fp_red['hash'], $fp_blue['hash']), 6), false);

file_put_contents($dir . '/icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
check('SVG is skipped as unsupported', fingerprint($dir . '/icon.svg'), array(null, 'unsupported'));
file_put_contents($dir . '/broken.jpg', 'not an image');
check('a damaged file is skipped as corrupt', fingerprint($dir . '/broken.jpg'), array(null, 'corrupt'));

if (class_exists('Imagick')) {
    $im = new Imagick($dir . '/photo.jpg');
    $hash_imagick = call('dhash_from_grid', call('imagick_grid', $im, 9, 8));
    check('Imagick fallback hashes the same picture within 6 bits', call('hamming_distance', $hash_imagick, $fp_photo['hash']) <= 6, true);
} else {
    echo "skip Imagick not installed\n";
}

// --- Imported thumbnails. ------------------------------------------------------------------------
check('originals for a size-suffixed name', call('variant_base_names', 'photo-1-300x200.jpg'), array('photo-1.jpg', 'photo-1-scaled.jpg', 'photo.jpg', 'photo-scaled.jpg'));
check('a normal filename is not a variant', call('variant_base_names', 'holiday-2024.jpg'), array());
check('a year is not a repeat number', call('variant_base_names', 'event-2024-300x200.jpg'), array('event-2024.jpg', 'event-2024-scaled.jpg'));

$GLOBALS['stub']['files'][20] = '/up/2020/01/photo.jpg';
$GLOBALS['stub']['metadata'][20] = array('width' => 1200, 'height' => 800, 'sizes' => array('medium' => array('file' => 'photo-300x200.jpg')));
$GLOBALS['stub']['meta'][21]['_wp_attached_file'] = '2020/01/photo-300x200.jpg';
$GLOBALS['stub']['meta'][22]['_wp_attached_file'] = '2020/01/photo-410x270.jpg';
$GLOBALS['stub']['attached_files'] = array();
check('a thumbnail file the original still uses is kept', call('variant_file_is_unneeded', 21, 20, '/up/2020/01/photo-300x200.jpg'), false);
check('a thumbnail file nothing else uses can go', call('variant_file_is_unneeded', 22, 20, '/up/2020/01/photo-410x270.jpg'), true);
$GLOBALS['stub']['attached_files'] = array('2020/01/photo-410x270.jpg');
check('a file another attachment uses is kept', call('variant_file_is_unneeded', 22, 20, '/up/2020/01/photo-410x270.jpg'), false);

// --- Same image, different format or size. ------------------------------------------------------
$master = array('type' => 'JPEG', 'width' => 1920, 'height' => 1260, 'hash' => 'aaaaaaaaaaaaaaaa');
check('webp copy of the same picture', call('pair_kind', array('type' => 'WEBP', 'width' => 1920, 'height' => 1260, 'hash' => 'aaaaaaaaaaaaaaab'), $master), 'format');
check('smaller export of the same picture', call('pair_kind', array('type' => 'JPEG', 'width' => 410, 'height' => 269, 'hash' => 'aaaaaaaaaaaaaaaa'), $master), 'size');
check('a crop is just similar', call('pair_kind', array('type' => 'JPEG', 'width' => 1000, 'height' => 1000, 'hash' => 'aaaaaaaaaaaaaaaa'), $master), 'other');
check('a looser match is just similar', call('pair_kind', array('type' => 'WEBP', 'width' => 1920, 'height' => 1260, 'hash' => 'aaaaaaaaaaaa5555'), $master), 'other');

// --- Disk space. --------------------------------------------------------------------------------
file_put_contents($dir . '/big.jpg', str_repeat('x', 1000));
file_put_contents($dir . '/big-300x200.jpg', str_repeat('x', 100));
file_put_contents($dir . '/big-orig.jpg', str_repeat('x', 5000));
$GLOBALS['stub']['files'][30] = $dir . '/big.jpg';
$GLOBALS['stub']['metadata'][30] = array('width' => 10, 'height' => 10, 'original_image' => 'big-orig.jpg', 'sizes' => array('medium' => array('file' => 'big-300x200.jpg'), 'gone' => array('file' => 'big-1x1.jpg')));
check('an attachment\'s bytes include its sizes and original (missing files count as 0)', call('attachment_bytes', 30), 6100);
$GLOBALS['stub']['files'][31] = $dir . '/big-300x200.jpg';
check('savings keep the largest image of each group', call('potential_savings', array('g' => array(30, 31))), array('count' => 1, 'bytes' => 100));

// --- Clean-up history (Public API: honeill_mdm_cleaned). ----------------------
call('add_space_freed', 500);
check('a bare byte count only adds to the total', array((int) get_option('honeill_mdm_space_freed'), Honeill_MDM::cleanup_history(), $GLOBALS['stub']['actions']), array(500, array(), array()));
call('add_space_freed', 2048, 'merge', 3);
call('add_space_freed', 0, 'unused', 0);
$history = Honeill_MDM::cleanup_history();
check('a clean-up is recorded with its type, count, bytes and user', array(count($history), $history[0]['type'], $history[0]['count'], $history[0]['bytes'], $history[0]['user']), array(1, 'merge', 3, 2048, 7));
check('nothing removed records nothing', count($GLOBALS['stub']['actions']), 1);
check('the cleaned action carries type, count and bytes', $GLOBALS['stub']['actions'][0], array('honeill_mdm_cleaned', 'merge', 3, 2048));
check('the clean-up is logged at info level', array($GLOBALS['stub']['logged'][0][0], $GLOBALS['stub']['logged'][0][1]), array('info', 'cleaned_merge'));
check('the running total includes it', (int) get_option('honeill_mdm_space_freed'), 2548);
for ($i = 0; $i < 120; $i++) {
    call('add_space_freed', 1, 'thumbnails', 1);
}
check('history keeps the newest 100', array(count(Honeill_MDM::cleanup_history()), Honeill_MDM::cleanup_history()[0]['type']), array(100, 'thumbnails'));
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'] = array(
    array('time' => time(), 'type' => 'merge', 'count' => 2, 'bytes' => 100, 'user' => 1),
    array('time' => time() - 40 * DAY_IN_SECONDS, 'type' => 'unused', 'count' => 5, 'bytes' => 900, 'user' => 1),
    'junk',
);
check('totals count only clean-ups since the cut-off', Honeill_MDM::cleanup_totals(time() - 30 * DAY_IN_SECONDS), array('count' => 2, 'bytes' => 100, 'runs' => 1));
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'] = array(array('time' => time(), 'type' => 'repoint', 'count' => 9, 'bytes' => 0, 'user' => 1));
call('add_space_freed', 0, 'repoint', 4, true);
check('a merge carried on over several requests is one history entry', array(count(Honeill_MDM::cleanup_history()), Honeill_MDM::cleanup_history()[0]['count']), array(1, 13));
check('safe-mode merges remove no records', Honeill_MDM::cleanup_totals(0), array('count' => 0, 'bytes' => 0, 'runs' => 1));
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'] = array(
    array('time' => time(), 'type' => 'merge', 'count' => 2, 'bytes' => 100, 'user' => 1),
    array('time' => time() - 40 * DAY_IN_SECONDS, 'type' => 'unused', 'count' => 5, 'bytes' => 900, 'user' => 1),
    'junk',
);
check('totals since 0 cover everything and ignore junk', Honeill_MDM::cleanup_totals(0), array('count' => 7, 'bytes' => 1000, 'runs' => 2));
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'] = 'corrupted';
check('a corrupted history reads as empty', Honeill_MDM::cleanup_history(), array());
check('the image library is reported', in_array(Honeill_MDM::image_library(), array('Imagick', 'GD', 'none'), true), true);

// --- Feature counts: exactly the keys the telemetry server accepts, nothing else. ----------------
$m = Honeill_MDM::telemetry_metrics(array());
check('feature counts send only the agreed keys', array_keys($m), array('images_indexed', 'cleanups_30d', 'records_removed_30d', 'bytes_freed_30d', 'bytes_freed_total', 'delete_mode', 'image_library'));
check('delete mode is one of the fixed values', in_array($m['delete_mode'], array('delete', 'repoint'), true), true);

array_map('unlink', glob($dir . '/*'));
rmdir($dir);
unlink($uploads . '/2021/02/master-1440x945.jpg');

// --- Data safety (12 Dec 2026 audit). ------------------------------------------------------------------
$prop->setValue(null, null);
$counting = new ReflectionProperty('Honeill_MDM', 'counting');
$counting->setAccessible(true);
$acf_block = '<!-- wp:acf/hero {"name":"acf/hero","data":{"image":12,"_image":"field_img","count":12,"_count":"field_num","gallery":["12","13"],"_gallery":"field_gal","rows_0_photo":"12","_rows_0_photo":"field_img"},"mode":"edit"} /-->';

// Without ACF running, an ACF block's image field still counts as a use, but nothing is rewritten.
$counting->setValue(null, true);
check('ACF block image counts as a use while ACF is off', call('replace_in_string', $acf_block, array(), 12, 0) !== $acf_block, true);
$counting->setValue(null, false);
check('ACF block is never rewritten while ACF is off', call('replace_in_string', $acf_block, array(), 12, 99), $acf_block);
$GLOBALS['stub']['options']['_options_badge'] = 'field_img';
check('an ACF field is "maybe" while ACF is off', call('id_reference_mode', 'wp_options', 'options_badge', null), 'maybe');
check('a plain option is not an image', call('id_reference_mode', 'wp_options', 'blogname', null), 'none');

// With ACF: image, gallery and repeater fields move; a number field holding the same value doesn't.
// Declared at run time: a top-level function would exist from the start and hide the "ACF off" checks above.
eval('function acf_get_field($key) { $types = array("field_img" => "image", "field_gal" => "gallery", "field_num" => "number"); return isset($types[$key]) ? array("type" => $types[$key]) : false; }');
check('ACF block: image, gallery and repeater image fields are repointed, numbers are not', call('replace_in_string', $acf_block, array(), 12, 99), '<!-- wp:acf/hero {"name":"acf/hero","data":{"image":99,"_image":"field_img","count":12,"_count":"field_num","gallery":["99","13"],"_gallery":"field_gal","rows_0_photo":"99","_rows_0_photo":"field_img"},"mode":"edit"} /-->');
check('ACF gallery holding both copies keeps the master once', call('replace_in_string', '<!-- wp:acf/g {"data":{"g":[12,99],"_g":"field_gal"}} /-->', array(), 12, 99), '<!-- wp:acf/g {"data":{"g":[99],"_g":"field_gal"}} /-->');

// Third-party blocks: counted when an image-like attribute holds the ID, never rewritten.
$counting->setValue(null, true);
check('a third-party block\'s imageId counts as a use', call('replace_in_string', '<!-- wp:kadence/image {"imageId":12} /-->', array(), 12, 0) !== '<!-- wp:kadence/image {"imageId":12} /-->', true);
check('a third-party block\'s unrelated number does not', call('replace_in_string', '<!-- wp:kadence/rowlayout {"columns":12,"uniqueID":"_12a"} /-->', array(), 12, 0), '<!-- wp:kadence/rowlayout {"columns":12,"uniqueID":"_12a"} /-->');
check('an ID inside a longer number does not count', call('replace_in_string', '<!-- wp:x/gallery {"ids":[120,312]} /-->', array(), 12, 0), '<!-- wp:x/gallery {"ids":[120,312]} /-->');
$counting->setValue(null, false);
check('a third-party block is never rewritten', call('replace_in_string', '<!-- wp:kadence/image {"imageId":12} /-->', array(), 12, 99), '<!-- wp:kadence/image {"imageId":12} /-->');

// Custom fields from other plugins: an image-like key holding the ID counts, but isn't rewritten.
check('a custom image field may be an ID', call('id_reference_mode', 'wp_postmeta', 'hero_image', 1), 'maybe');
check('a price never is', call('id_reference_mode', 'wp_postmeta', 'price', 1), 'none');
$counting->setValue(null, true);
check('"maybe" counts while counting', call('replace_in_value', '12', array(), 12, 0, 'maybe'), '0');
$counting->setValue(null, false);
check('"maybe" is left alone when merging', call('replace_in_value', '12', array(), 12, 99, 'maybe'), '12');

// Image and Gallery widgets.
check('widgets are image references', call('id_reference_mode', 'wp_options', 'widget_media_gallery', null), 'widget');
check('Gallery and Image widgets are repointed', call('replace_in_value', array(2 => array('ids' => array(12, 13)), 3 => array('attachment_id' => 12, 'url' => 'x'), '_multiwidget' => 1), array(), 12, 99, 'widget'), array(2 => array('ids' => array(99, 13)), 3 => array('attachment_id' => 99, 'url' => 'x'), '_multiwidget' => 1));

// [caption id="attachment_12"].
check('caption shortcodes follow the image', call('replace_in_string', '[caption id="attachment_12" align="alignnone"]x[/caption][caption id="attachment_123"]y[/caption]', array(), 12, 99), '[caption id="attachment_99" align="alignnone"]x[/caption][caption id="attachment_123"]y[/caption]');

// Double-serialised values stay readable.
$map = array('https://example.test/wp-content/uploads/a/photo-1.jpg' => 'https://example.test/wp-content/uploads/b/photo.jpg');
$double = serialize(serialize(array('img' => 'https://example.test/wp-content/uploads/a/photo-1.jpg')));
$out = call('replace_urls_in_value', unserialize($double), $map, 12, 99);
check('a double-serialised URL is rewritten', unserialize($out), array('img' => 'https://example.test/wp-content/uploads/b/photo.jpg'));
check('an unreadable serialised string is left alone', call('replace_urls_in_value', 'a:1:{s:3:"bad', $map, 12, 99), 'a:1:{s:3:"bad');

// Site-relative paths change only on this site, never inside another site's link.
$GLOBALS['stub']['urls'] = array(12 => 'https://example.test/wp-content/uploads/a/photo-1.jpg', 99 => 'https://example.test/wp-content/uploads/b/photo.jpg');
$GLOBALS['stub']['metadata'] = array();
$url_map = call('build_url_map', 12, 99);
check('a site-relative link is repointed', call('replace_in_string', '<img src="/wp-content/uploads/a/photo-1.jpg">', $url_map, 12, 99), '<img src="/wp-content/uploads/b/photo.jpg">');
check('another site\'s link is untouched', call('replace_in_string', '<a href="https://staging.example.com/wp-content/uploads/a/photo-1.jpg">', $url_map, 12, 99), '<a href="https://staging.example.com/wp-content/uploads/a/photo-1.jpg">');

// Deleting an attachment never takes another attachment's file with it.
$GLOBALS['stub']['meta'][40] = array('_wp_attached_file' => '2020/01/photo.jpg', '_wp_attachment_backup_sizes' => array('full-orig' => array('file' => 'photo-150x150.jpg'), 'x' => array('file' => 'photo-e1.jpg')));
$GLOBALS['stub']['metadata'][40] = array('file' => '2020/01/photo.jpg', 'sizes' => array('medium' => array('file' => 'photo-300x200.jpg'), 'thumbnail' => array('file' => 'photo-150x150.jpg')), 'original_image' => 'photo-orig.jpg');
$GLOBALS['stub']['attached_files'] = array('2020/01/photo-300x200.jpg', '2020/01/photo-150x150.jpg');
call('release_shared_files', 40);
check('sizes that are other attachments\' files are released', array_keys($GLOBALS['stub']['metadata'][40]['sizes']), array());
check('the original stays when it isn\'t shared', $GLOBALS['stub']['metadata'][40]['original_image'], 'photo-orig.jpg');
check('shared backup files are released too', array_keys($GLOBALS['stub']['meta'][40]['_wp_attachment_backup_sizes']), array('x'));

// Skip reasons survive the redirect.
check('"still used" survives the redirect', call('decode_skipped', call('encode_skipped', array('stillused' => 2))), array('stillused' => 2));

// --- Safe mode for new installs; existing sites keep deleting. -----------------------------------------
define('MINUTE_IN_SECONDS', 60);
$GLOBALS['stub']['options'] = array();
check('with no choice saved, the mode is safe mode', call('get_delete_mode'), 'repoint');
Honeill_MDM::maybe_upgrade();
check('a new install starts in safe mode', get_option('honeill_mdm_delete_mode'), 'repoint');
$GLOBALS['stub']['options'] = array('honeill_mdm_cleanup_history' => array());
Honeill_MDM::maybe_upgrade();
check('a site that already used the plugin keeps deleting', get_option('honeill_mdm_delete_mode'), 'delete');
$GLOBALS['stub']['options'] = array('honeill_mdm_cleanup_history' => array(), 'honeill_mdm_delete_mode' => 'repoint');
Honeill_MDM::maybe_upgrade();
check('a saved choice is never changed', get_option('honeill_mdm_delete_mode'), 'repoint');
Honeill_MDM::maybe_upgrade();
check('the upgrade runs once per version', get_option('honeill_mdm_version'), Honeill_MDM::VERSION);

// --- 0.13 moves the generic honeill_ names to the plugin's own (issue #20). --------------------------
$GLOBALS['stub']['options'] = array('honeill_mdm_version' => '0.12.0', 'honeill_delete_mode' => 'delete', 'honeill_space_freed' => 4096, 'honeill_dismissed_sets' => array(array(1, 2)), 'honeill_visual_distance' => 8, 'honeill_mdm_visual_distance' => 5);
$GLOBALS['wpdb']->updates = array();
Honeill_MDM::maybe_upgrade();
$o = $GLOBALS['stub']['options'];
check('old settings move to the new names', array($o['honeill_mdm_delete_mode'] ?? null, $o['honeill_mdm_space_freed'] ?? null, $o['honeill_mdm_dismissed_sets'] ?? null), array('delete', 4096, array(array(1, 2))));
check('a value already under the new name wins', $o['honeill_mdm_visual_distance'], 5);
check('old option names are removed', array_values(array_intersect(array_keys($o), array('honeill_delete_mode', 'honeill_space_freed', 'honeill_dismissed_sets', 'honeill_visual_distance'))), array());
check('every old scan meta key is renamed', array_map(function ($u) { return $u[2]['meta_key'] . '>' . $u[1]['meta_key']; }, $GLOBALS['wpdb']->updates), array('_honeill_sha256>_honeill_mdm_sha256', '_honeill_filesize>_honeill_mdm_filesize', '_honeill_visual_hash>_honeill_mdm_visual_hash', '_honeill_visual_skipped>_honeill_mdm_visual_skipped', '_honeill_visual_info>_honeill_mdm_visual_info', '_honeill_variant_of>_honeill_mdm_variant_of', '_honeill_bytes>_honeill_mdm_bytes', '_honeill_usage>_honeill_mdm_usage'));
$GLOBALS['wpdb']->updates = array();
Honeill_MDM::maybe_upgrade();
check('the move runs once', $GLOBALS['wpdb']->updates, array());

// --- Undo journal. ----------------------------------------------------------------------------------
$journal = new ReflectionProperty('Honeill_MDM', 'journal');
$journal->setAccessible(true);
$journal->setValue(null, array(array('post', 3, 'old', md5('new')), array('trash', 12)));
call('save_undo', 9, array(12), 'exact');
check('a merge that kept or binned its copies can be undone', array(count(get_option('honeill_mdm_undo')), get_option('honeill_mdm_undo')[0]['keep']), array(1, 9));
check('recording stops after the merge', $journal->getValue(), null);
$journal->setValue(null, array(array('post', 3, 'old', md5('new')), array('deleted', 13)));
call('save_undo', 9, array(13), 'exact');
check('a merge that deleted files for good is not offered for undo', count(get_option('honeill_mdm_undo')), 1);
$journal->setValue(null, array(array('meta', 'wp_postmeta', 'meta_id', 'meta_value', 1, 1, 'k', 'o', 'n')));
call('save_undo', 9, array(), 'exact', array(14));
$journal->setValue(null, array(array('deleted', 14)));
call('save_undo', 9, array(14), 'exact', array(14));
check('deleting a copy for good drops earlier merges that moved it', count(get_option('honeill_mdm_undo')), 1);
check('a partial merge is described as nothing deleted', strpos(call('merge_result_message', 'delete', 0, 2, array('stillused' => 1))['text'], 'Nothing was deleted.') === 0, true);
for ($i = 0; $i < 15; $i++) {
    $journal->setValue(null, array(array('post', $i, 'old', 'x')));
    call('save_undo', 100 + $i, array(200 + $i), 'exact');
}
check('only the last 10 merges are kept', array(count(get_option('honeill_mdm_undo')), call('last_undo')['keep']), array(10, 114));

// --- Every action a form or the page's script sends has a handler. -----------------------------------
$php = implode('', array_map('file_get_contents', glob(dirname(__DIR__) . '/includes/*.php')));
$js = file_get_contents(__DIR__ . '/../assets/admin.js');
preg_match_all("/add_action\('admin_post_([a-z0-9_]+)'/", $php, $m);
$posted = $m[1];
preg_match_all("/add_action\('wp_ajax_([a-z0-9_]+)'/", $php, $m);
$ajax = $m[1];
preg_match_all('/name="action" value="(honeill_[a-z0-9_]+)"/', $php, $m);
$forms = array_unique($m[1]);
preg_match_all("/(?:render_scan_form|render_survey_form|data-ajax-action=\"|post\()\(?'?\"?(honeill_[a-z0-9_]+)/", $php . $js, $m);
$sent = array_unique($m[1]);
check('every form action has an admin-post handler', array_values(array_diff($forms, $posted)), array());
check('every background request has an AJAX handler', array_values(array_diff($sent, $ajax, $posted)), array());
// "Start again" covers every scan the background loop can drive, and nothing is left posting to a handler that has gone.
$class = new ReflectionClass('Honeill_MDM');
$rescans = $class->getConstant('RESCANS');
check('every scan can be started again', array_keys($rescans), $class->getConstant('STEP_SCANS'));
check('each one lands on a real tab and clears only the plugin\'s own scan results', array_values(array_filter($rescans, function ($r) use ($class) {
    return !in_array($r[0], $class->getConstant('TABS'), true) || !$r[1] || array_filter($r[1], function ($key) { return strpos($key, '_honeill_mdm_') !== 0; });
})), array());
check('the two earlier "clear only" handlers are gone from the forms and the hooks', preg_match('/honeill_mdm_reset_(visual|usage)/', $php), 0);
check('"start again" lands with the scan already running', (bool) preg_match("/'honeill_mdm_notice' => 'rescan', 'honeill_mdm_auto' => 1/", $php) && strpos($js, 'runBackgroundScan(form, all);') !== false, true);
check('every handler uses the plugin\'s own prefix', array_values(array_filter(array_merge($posted, $ajax), function ($a) { return strpos($a, 'honeill_mdm_') !== 0; })), array());

// --- Privacy tools: the clean-up history names who ran each one. ------------------------------------
function get_user_by($field, $value) { return $value === 'sam@example.com' ? (object) array('ID' => 7) : false; }
if (!function_exists('wp_date')) { function wp_date($format, $time = null) { return gmdate('Y-m-d H:i', (int) $time); } }
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'] = array(array('time' => 1000, 'type' => 'merge', 'count' => 3, 'bytes' => 10, 'user' => 7), array('time' => 2000, 'type' => 'unused', 'count' => 1, 'bytes' => 5, 'user' => 9));
$GLOBALS['stub']['options']['honeill_mdm_undo'] = array(array('time' => 1000, 'user' => 7, 'keep' => 1));
$export = Honeill_MDM::export_personal_data('sam@example.com');
check('export lists only the clean-ups that person ran', array(count($export['data']), $export['data'][0]['data'][1]['value'], $export['done']), array(1, 'merge', true));
check('export for someone without an account is empty', Honeill_MDM::export_personal_data('nobody@example.com')['data'], array());
$erased = Honeill_MDM::erase_personal_data('sam@example.com');
check('erasing takes their ID off the history and undo records, and keeps the records', array($erased['items_removed'], array_column(get_option('honeill_mdm_cleanup_history'), 'user'), get_option('honeill_mdm_undo')[0]['user'], count(get_option('honeill_mdm_cleanup_history'))), array(2, array(0, 9), 0, 2));

// --- Names from before 0.14.0 (includes/deprecated.php) keep working. ---------------------------------
function apply_filters_deprecated($hook, $args, $version, $replacement = '') { return $args[0]; }
function do_action_deprecated($hook, $args, $version, $replacement = '') { $GLOBALS['stub']['old_actions'][] = array_merge(array($hook), $args); }
$GLOBALS['stub']['bridges'] = array();
function add_filter($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['stub']['bridges'][$hook] = $callback; }
require dirname(__DIR__) . '/includes/deprecated.php';
check('the class\'s earlier name still reaches its public methods', array(method_exists('Honeill_Media_Duplicate_Manager', 'stats'), method_exists('Honeill_Media_Duplicate_Manager', 'cleanup_history'), method_exists('Honeill_Media_Duplicate_Manager', 'cleanup_totals'), Honeill_Media_Duplicate_Manager::VERSION), array(true, true, true, Honeill_MDM::VERSION));
check('filters asked under new names still hear callbacks on the old ones', array_keys($GLOBALS['stub']['bridges']), array('honeill_mdm_log_days', 'honeill_mdm_log_max_rows', 'honeill_mdm_telemetry_metrics'));
check('the readme\'s Stable tag and the plugin header agree', preg_match('/^Stable tag: (\S+)$/m', (string) file_get_contents(dirname(__DIR__) . '/readme.txt'), $m) === 1 ? $m[1] : '', HONEILL_MDM_VERSION);

// The one-time upgrade has its own stand-ins, so it runs in its own process
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/upgrade.php'), $upgrade_failed);
$failures += $upgrade_failed ? 1 : 0;
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/telemetry.php'), $telemetry_failed);
$failures += $telemetry_failed ? 1 : 0;

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
