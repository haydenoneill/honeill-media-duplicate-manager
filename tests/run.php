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
function wp_get_upload_dir() { return array('baseurl' => 'https://example.test/wp-content/uploads', 'basedir' => $GLOBALS['stub']['basedir'] ?? '/nowhere'); }
function untrailingslashit($s) { return rtrim((string) $s, '/'); }
function absint($n) { return abs((int) $n); }
function update_meta_cache(...$a) { return true; }
function wp_cache_delete(...$a) { return true; }
function wp_get_registered_image_subsizes() { return array('thumbnail' => array(), 'medium' => array(), 'large' => array()); }
function wp_get_attachment_url($id) { return $GLOBALS['stub']['urls'][$id] ?? false; }
function wp_get_attachment_metadata($id) { return $GLOBALS['stub']['metadata'][$id] ?? array(); }
function get_attached_file($id) { return $GLOBALS['stub']['files'][$id] ?? false; }
function get_post_meta($id, $key = '', $single = false) { return $GLOBALS['stub']['meta'][$id][$key] ?? ''; }
function update_post_meta($id, $key, $value) { $GLOBALS['stub']['meta'][$id][$key] = $value; return true; }
function wp_update_attachment_metadata($id, $meta) { $GLOBALS['stub']['metadata'][$id] = $meta; return true; }
require __DIR__ . '/wp-functions.php';
function wp_json_encode($data, $options = 0, $depth = 512) { return json_encode($data, $options, $depth); }
function size_format($bytes, $decimals = 0) { return $bytes > 0 ? round($bytes / 1024, $decimals) . ' KB' : false; }
function wp_normalize_path($p) { return str_replace('\\', '/', (string) $p); }
function wp_check_filetype($file)
{
    $types = array('jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'avif' => 'image/avif', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf');
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    return array('ext' => $ext, 'type' => $types[$ext] ?? false);
}

final class Stub_WPDB
{
    public $last_error = '';
    public $postmeta = 'wp_postmeta';
    public $posts = 'wp_posts';
    public $termmeta = 'wp_termmeta';
    public $usermeta = 'wp_usermeta';
    public $options = 'wp_options';
    public $prefix = 'wp_';
    public $term_taxonomy = 'wp_term_taxonomy';
    public $term_relationships = 'wp_term_relationships';
    public $updates = array();
    public $queries = array();
    public function prepare($sql, ...$args) { return array($sql, $args); }
    /** A setting is only changed while it still has the value that $where names, as the database does it. */
    public function update($table, $data, $where)
    {
        $this->updates[] = array($table, $data, $where);
        if ($table === $this->options) {
            $name = $where['option_name'];
            if (serialize($GLOBALS['stub']['options'][$name] ?? null) !== $where['option_value']) {
                return 0;
            }
            $GLOBALS['stub']['options'][$name] = unserialize($data['option_value']);
        }
        return 1;
    }
    public function query($sql) { $this->queries[] = $sql; return 0; }
    public function suppress_errors($on = true) { return false; }
    public function get_var($query)
    {
        if (is_array($query) && strpos($query[0], '_LOCK(') !== false) {
            return $GLOBALS['stub']['turn'] ?? '1';
        }
        $relative = $query[1][0];
        return in_array($relative, $GLOBALS['stub']['attached_files'], true) ? 1 : null;
    }
    public function esc_like($text) { return addcslashes($text, '_%\\'); }
    public function get_results($query) { return array(); }
    /** The library as the disk report reads it: $GLOBALS['stub']['library'] is attachment ID => its file, relative to uploads. */
    public function get_col($query)
    {
        $library = $GLOBALS['stub']['library'] ?? array();
        if (is_string($query)) { // the folders attachments are in
            return array_values(array_unique(array_map('dirname', array_filter($library, function ($relative) { return strpos($relative, '/') !== false; }))));
        }
        $prefix = stripslashes(substr($query[1][0], 0, -1)); // the folder and a slash, or nothing for the uploads folder itself
        $ids = array();
        foreach ($library as $id => $relative) {
            if (strncmp($relative, $prefix, strlen($prefix)) === 0 && strpos(substr($relative, strlen($prefix)), '/') === false) {
                $ids[] = $id;
            }
        }
        sort($ids);
        return $ids;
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
// The clean-up log's tables are taken as made here: tests/quarantine.php is where they really are.
function get_option($k, $d = false) { return $k === 'honeill_mdm_cleanup_db' && empty($GLOBALS['stub']['no_log']) ? (new ReflectionClassConstant('Honeill_MDM', 'LOG_DB_VERSION'))->getValue() : ($GLOBALS['stub']['options'][$k] ?? $d); }
function update_option($k, $v, $autoload = null) { $GLOBALS['stub']['options'][$k] = $v; return true; }
function add_option($k, $v, $deprecated = '', $autoload = null) { if (!isset($GLOBALS['stub']['options'][$k])) { $GLOBALS['stub']['options'][$k] = $v; } return true; }
function delete_option($k) { unset($GLOBALS['stub']['options'][$k]); return true; }
function delete_transient($k) { return true; }
function wp_using_ext_object_cache() { return false; }
function do_action($hook, ...$args) { $GLOBALS['stub']['actions'][] = array_merge(array($hook), $args); }
function apply_filters($hook, $value, ...$args) { return $value; }
function get_current_user_id() { return 7; }

final class Honeill_MDM_Logger
{
    public const ERROR = 1;
    public const WARNING = 2;
    public const INFO = 3;
    public const DEBUG = 4;
    public static function info($code, $message, $context = array()) { $GLOBALS['stub']['logged'][] = array('info', $code, $context); }
    public static function health($result) { return $result; }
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
    $reason = '';
    $result = Honeill_MDM_Fingerprints::fingerprint_file($file, $reason);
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
// Processor time, not the clock: a busy machine makes this wait, which says nothing about the grouping.
$t = getrusage();
call('cluster_by_anchor', $big, $big_members, 6, 12);
$now = getrusage();
$seconds = $now['ru_utime.tv_sec'] - $t['ru_utime.tv_sec'] + ($now['ru_utime.tv_usec'] - $t['ru_utime.tv_usec']) / 1000000;
echo '     (25,000 distinct fingerprints grouped in ' . round($seconds, 2) . "s of processor time)\n";
check('25,000 distinct fingerprints group in under 10 seconds of processor time', $seconds < 10, true);

// --- Skip reasons survive the redirect. -------------------------------------------------------
$encoded = call('encode_skipped', array('changed' => 2, 'notingroup' => 1));
check('skip reasons round-trip', call('decode_skipped', sanitize_key($encoded)), array('changed' => 2, 'notingroup' => 1));

// --- Merge notice wording. ---------------------------------------------------------------------
$zero = call('merge_result_message', 'delete', 0, 0, array('changed' => 1));
check('nothing merged is an error', $zero['type'], 'error');
check('nothing merged says why', strpos($zero['text'], 'no longer identical') !== false, true);
check('one duplicate is singular, and says where it went and for how long', call('merge_result_message', 'delete', 1, 3, array(), 2048)['text'], '1 duplicate was merged and moved to quarantine. 3 references were updated. Space this will free: 2 KB. What goes to quarantine is deleted for good after 30 days. Until then it can be undone from the Clean-up Log.');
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

$prop->setValue(null, null);
/** Whether a text uses an image, as the usage check asks it. */
$uses_image = static function (string $text, int $id): bool {
    foreach (array_combine(array('seed', 'files', 'hint', 'counting'), array_merge(call('image_target', $id), array(true))) as $name => $value) {
        $p = new ReflectionProperty('Honeill_MDM', $name);
        $p->setAccessible(true);
        $was[$name] = $p->getValue();
        $p->setValue(null, $value);
    }
    $used = call('replace_in_string', $text, array(), $id, 0) !== $text;
    foreach ($was as $name => $value) {
        $p = new ReflectionProperty('Honeill_MDM', $name);
        $p->setAccessible(true);
        $p->setValue(null, $value);
    }
    return $used;
};
$GLOBALS['stub']['meta'][5]['_wp_attached_file'] = '2020/01/photo.jpg';
check('a resized URL that the image\'s details don\'t list counts as a use', array($uses_image('x/wp-content/uploads/2020/01/photo-410x270.jpg', 5), $uses_image('x/wp-content/uploads/2020/01/photo-1-410x270.jpg', 5)), array(true, false));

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
    $shared = static function (string $method, ...$args) {
        $m = new ReflectionMethod('Honeill_MDM_Fingerprints', $method);
        $m->setAccessible(true);
        return $m->invokeArgs(null, $args);
    };
    $hash_imagick = $shared('dhash_from_grid', $shared('imagick_grid', $im, 9, 8));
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

// --- Disk Usage: what each file in a media folder is. ------------------------------------------------
$owned = array('photo.jpg' => 60, 'photo-300x200.jpg' => 60, 'big-scaled.jpg' => 61, 'big.jpg' => 61, 'banner.webp' => 62, 'logo.png' => 63, 'edit-e1612345678901.jpg' => 64);
$kinds = array();
foreach (array(
    'photo.jpg', 'photo-300x200.jpg', 'banner.webp',                           // on record
    'photo-1024x683.jpg', 'photo-300x200@2x.jpg', 'big-768x512.jpg', 'logo-scaled.png', 'photo-rotated.jpg', 'edit-e1612345678901-150x150.jpg', // copies of images on record
    'photo.jpg.webp', 'photo-300x200.jpg.webp', 'photo-1024x683.jpg.avif', 'logo.webp', 'big-768x512.webp', // another plugin's copies
    'gone.jpg', 'gone-300x200.jpg', 'clip.mp4', 'gone.jpg.webp', 'brochure.pdf',  // media nothing has on record
    'index.php', 'error_log', '.htaccess',                                      // not media
) as $name) {
    $kinds[call('file_kind', $name, $owned)[0]][] = $name;
}
check('a file an attachment has on record is "owned"', $kinds['owned'], array('photo.jpg', 'photo-300x200.jpg', 'banner.webp'));
check('resized, retina, scaled and rotated copies the details don\'t list are "copy"', $kinds['copy'], array('photo-1024x683.jpg', 'photo-300x200@2x.jpg', 'big-768x512.jpg', 'logo-scaled.png', 'photo-rotated.jpg', 'edit-e1612345678901-150x150.jpg'));
check('WebP and AVIF copies of either are "sidecar", whichever way they are named', $kinds['sidecar'], array('photo.jpg.webp', 'photo-300x200.jpg.webp', 'photo-1024x683.jpg.avif', 'logo.webp', 'big-768x512.webp'));
check('media with nothing on record is "orphan", even when named like a copy', $kinds['orphan'], array('gone.jpg', 'gone-300x200.jpg', 'clip.mp4', 'gone.jpg.webp', 'brochure.pdf'));
check('anything that isn\'t media is "other"', $kinds['other'], array('index.php', 'error_log', '.htaccess'));
check('a copy knows the attachment it was made from', array(call('file_kind', 'big-768x512.jpg', $owned)[1], call('file_kind', 'logo.webp', $owned)[1], call('file_kind', 'gone.jpg', $owned)[1]), array(61, 63, 0));
$sorted = array('a', 'b', 'd', 'e');
check('the walk carries on after the last name it dealt with', array_map(function ($after) use ($sorted) { return call('position_after', $sorted, $after); }, array('', 'a', 'c', 'e', 'z')), array(0, 1, 2, 4, 4));

// --- Disk Usage: the walk through the uploads folder, on real files. ---------------------------------
$up = sys_get_temp_dir() . '/honeill-mdm-uploads-' . getmypid();
$tree = array(
    'index.php' => 20, 'stray.jpg' => 300,
    '2024/03/photo.jpg' => 1000, '2024/03/photo-300x200.jpg' => 100, '2024/03/photo-1024x683.jpg' => 400, '2024/03/photo.jpg.webp' => 50, '2024/03/photo-300x200.jpg.webp' => 10, '2024/03/photo-1024x683.jpg.webp' => 40,
    '2024/03/big-scaled.jpg' => 2000, '2024/03/big.jpg' => 9000, '2024/03/big-150x150.jpg' => 30, '2024/03/big-768x512.jpg' => 600,
    '2024/03/banner.webp' => 700, '2024/03/logo.png' => 80, '2024/03/logo.webp' => 8, '2024/03/gone.jpg' => 500, '2024/03/gone-300x200.jpg' => 60, '2024/03/error_log' => 5,
    '2023/11/old.jpg' => 250, 'elementor/css/post-1.css' => 15, 'elementor/thumbs/a.jpg' => 25, 'products/item.jpg' => 800, 'products/item-leftover.jpg' => 90,
);
foreach ($tree as $relative => $bytes) {
    @mkdir(dirname($up . '/' . $relative), 0777, true);
    file_put_contents($up . '/' . $relative, str_repeat('x', $bytes));
}
mkdir($up . '/2024/04');
symlink(sys_get_temp_dir(), $up . '/a-link');
$GLOBALS['stub']['basedir'] = $up;
$GLOBALS['stub']['library'] = array(60 => '2024/03/photo.jpg', 61 => '2024/03/big-scaled.jpg', 62 => '2024/03/banner.webp', 63 => '2024/03/logo.png', 64 => 'products/item.jpg');
foreach ($GLOBALS['stub']['library'] as $id => $relative) {
    $GLOBALS['stub']['files'][$id] = $up . '/' . $relative;
}
$GLOBALS['stub']['metadata'][60] = array('width' => 1200, 'height' => 800, 'sizes' => array('medium' => array('file' => 'photo-300x200.jpg')));
$GLOBALS['stub']['metadata'][61] = array('width' => 2560, 'height' => 1707, 'original_image' => 'big.jpg', 'sizes' => array('thumbnail' => array('file' => 'big-150x150.jpg')));
unset($GLOBALS['stub']['options']['honeill_mdm_folders']);
call('folders_step', 30.0);
$walk = get_option('honeill_mdm_folders');
check('the walk finishes, and counts the top-level folders without following a link', array($walk['finished'] > 0, $walk['stack'], $walk['folders'], $walk['done'], $walk['skipped']), array(true, array(), 4, 4, array()));
check('every file is counted once, and the total is the folder\'s real size', array_sum(array_map(function ($tally) { return array_sum(array_column($tally, 1)); }, $walk['top'])), array_sum($tree));
check('a month folder: on record, copies, another plugin\'s copies, orphans and the rest', $walk['top']['2024'], array('owned' => array(7, 12910), 'copy' => array(2, 1000), 'sidecar' => array(4, 108), 'orphan' => array(2, 560), 'other' => array(1, 5)));
check('files directly in uploads', $walk['top'][''], array('owned' => array(0, 0), 'copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(1, 300), 'other' => array(1, 20)));
check('a month folder no attachment is in is still a media folder', $walk['top']['2023']['orphan'], array(1, 250));
check('another plugin\'s folder is totalled, never judged file by file', $walk['top']['elementor'], array('owned' => array(0, 0), 'copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(0, 0), 'other' => array(2, 40)));
check('a folder outside year/month that holds an attachment is a media folder', array($walk['top']['products']['owned'], $walk['top']['products']['orphan']), array(array(1, 800), array(1, 90)));
ksort($walk['dirs']);
check('folders with files not on record are remembered, for the lists', $walk['dirs'], array(
    '' => array('copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(1, 300)),
    '2023/11' => array('copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(1, 250)),
    '2024/03' => array('copy' => array(2, 1000), 'sidecar' => array(4, 108), 'orphan' => array(2, 560)),
    'products' => array('copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(1, 90)),
));
check('progress is in top-level folders, and is complete at the end', call('folder_progress', $walk), array('done' => 4, 'total' => 4, 'remaining' => 0));
call('folders_step', 30.0);
check('a finished walk is left alone until it is started again', get_option('honeill_mdm_folders')['finished'], $walk['finished']);

// Stopped after every single name and carried on: the same answer, however many slices it takes.
$slice = new ReflectionProperty('Honeill_MDM', 'folder_slice');
$slice->setAccessible(true);
$slice->setValue(null, 1);
unset($GLOBALS['stub']['options']['honeill_mdm_folders']);
check('before the first slice, progress is nought of the top-level folders', call('folder_progress', null), array('done' => 0, 'total' => 4, 'remaining' => 4));
$slices = 0;
$midway = array();
do {
    call('folders_step', 0.0);
    $resumed = get_option('honeill_mdm_folders');
    $midway[] = call('folder_progress', $resumed)['remaining'];
} while (!$resumed['finished'] && ++$slices < 500);
$slice->setValue(null, 200);
ksort($resumed['dirs']);
check('a walk stopped after every name gives the same figures', array($resumed['top'], $resumed['dirs'], $resumed['folders'], $resumed['done']), array($walk['top'], $walk['dirs'], 4, 4));
check('and it took many slices, never claiming to be finished early', array($slices > 30, min(array_slice($midway, 0, -1)) >= 1, end($midway)), array(true, true, 0));

// Sizes the site no longer registers, and originals beside a scaled copy (noted while disk usage is measured).
file_put_contents($up . '/2024/03/photo-640x480.jpg', str_repeat('x', 222));
$GLOBALS['stub']['metadata'][60]['sizes'] += array('old-hero' => array('file' => 'photo-640x480.jpg'), 'old-card' => array('file' => 'photo-640x480.jpg'), 'old-same-as-medium' => array('file' => 'photo-300x200.jpg'), 'old-missing' => array('file' => 'photo-9x9.jpg'));
$extra = array('originals' => array(0, 0), 'sizes' => array());
$measure = new ReflectionMethod('Honeill_MDM', 'measure_extras');
$measure->setAccessible(true);
foreach (array(60, 61, 62) as $id) {
    $measure->invokeArgs(null, array($id, &$extra));
}
check('a size no longer registered is counted once per file, never when a registered size shares the file or the file is missing', $extra['sizes'], array('old-hero' => array(1, 222)));
check('the original kept beside a scaled copy is noted', $extra['originals'], array(1, 9000));

// ponytail: 20,000 files and 2,000 attachments in one folder here; a 100,000-file folder was timed by hand for 0.15.0 (see docs/architecture.md).
$bulk = $up . '/2022/06';
mkdir($bulk, 0777, true);
for ($i = 0; $i < 2000; $i++) {
    $GLOBALS['stub']['library'][1000 + $i] = "2022/06/img-{$i}.jpg";
    $GLOBALS['stub']['files'][1000 + $i] = "{$bulk}/img-{$i}.jpg";
    $GLOBALS['stub']['metadata'][1000 + $i] = array('width' => 10, 'height' => 10, 'sizes' => array('medium' => array('file' => "img-{$i}-300x200.jpg"), 'large' => array('file' => "img-{$i}-1024x683.jpg")));
    foreach (array('', '-300x200', '-1024x683', '-150x150', '-768x512', '-1536x1024', '-2048x1365', '-600x400', '-900x600') as $suffix) {
        touch("{$bulk}/img-{$i}{$suffix}.jpg");
    }
    touch("{$bulk}/img-{$i}.jpg.webp");
}
unset($GLOBALS['stub']['options']['honeill_mdm_folders']);
$started = microtime(true);
call('folders_step', 60.0);
$took = microtime(true) - $started;
$big = get_option('honeill_mdm_folders');
check('20,000 files in one folder are sorted into kinds in one go', array($big['finished'] > 0, $big['top']['2022']['owned'][0], $big['top']['2022']['copy'][0], $big['top']['2022']['sidecar'][0]), array(true, 6000, 12000, 2000));
echo '     (20,000 files in one folder walked in ' . round($took, 2) . 's, peak memory ' . round(memory_get_peak_usage(true) / 1048576) . " MB)\n";
check('and quickly enough to stay inside a request', $took < 20, true);
exec('rm -rf ' . escapeshellarg($up));
$GLOBALS['stub']['logged'] = array();

// --- Clean-up history (Public API: honeill_mdm_cleaned). ----------------------
call('note_cleanup', 500, '', 0);
check('nothing removed records nothing, and space is not counted as freed until the quarantine lets go', array((int) get_option('honeill_mdm_space_freed'), Honeill_MDM::cleanup_history(), $GLOBALS['stub']['actions']), array(0, array(), array()));
call('note_cleanup', 2048, 'merge', 3);
call('note_cleanup', 0, 'unused', 0);
$history = Honeill_MDM::cleanup_history();
check('a clean-up is recorded with its type, count, bytes and user', array(count($history), $history[0]['type'], $history[0]['count'], $history[0]['bytes'], $history[0]['user']), array(1, 'merge', 3, 2048, 7));
check('one clean-up, one action', count($GLOBALS['stub']['actions']), 1);
check('the cleaned action carries type, count and bytes', $GLOBALS['stub']['actions'][0], array('honeill_mdm_cleaned', 'merge', 3, 2048));
check('the clean-up is logged at info level', array($GLOBALS['stub']['logged'][0][0], $GLOBALS['stub']['logged'][0][1]), array('info', 'cleaned_merge'));
check('the running total of space freed is untouched by it', (int) get_option('honeill_mdm_space_freed'), 0);
for ($i = 0; $i < 120; $i++) {
    call('note_cleanup', 1, 'thumbnails', 1);
}
check('history keeps the newest 100', array(count(Honeill_MDM::cleanup_history()), Honeill_MDM::cleanup_history()[0]['type']), array(100, 'thumbnails'));
// Without the Clean-up Log's tables (not created yet), totals come from the history.
$GLOBALS['stub']['no_log'] = true;
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'] = array(
    array('time' => time(), 'type' => 'merge', 'count' => 2, 'bytes' => 100, 'user' => 1),
    array('time' => time() - 40 * DAY_IN_SECONDS, 'type' => 'unused', 'count' => 5, 'bytes' => 900, 'user' => 1),
    'junk',
);
check('totals count only clean-ups since the cut-off', Honeill_MDM::cleanup_totals(time() - 30 * DAY_IN_SECONDS), array('count' => 2, 'bytes' => 100, 'runs' => 1));
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'] = array(array('time' => time(), 'type' => 'repoint', 'count' => 9, 'bytes' => 0, 'user' => 1));
call('note_cleanup', 0, 'repoint', 4, true);
check('a merge carried on over several requests is one history entry', array(count(Honeill_MDM::cleanup_history()), Honeill_MDM::cleanup_history()[0]['count']), array(1, 13));
check('safe-mode merges remove no records', Honeill_MDM::cleanup_totals(0), array('count' => 0, 'bytes' => 0, 'runs' => 1));
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'] = array(array('time' => time(), 'type' => 'disk', 'count' => 40, 'bytes' => 700, 'user' => 1));
check('a disk clean-up counts its space but no records: it moves files, not attachments', Honeill_MDM::cleanup_totals(0), array('count' => 0, 'bytes' => 700, 'runs' => 1));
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
$health = Honeill_MDM::site_health();
check('Site Health says that nothing works while the database refuses the tables', array($health['status'], strpos($health['description'], 'don\'t exist') !== false), array('critical', true));
$GLOBALS['stub']['no_log'] = false;
check('and nothing of it once they are there', strpos(Honeill_MDM::site_health()['description'], 'don\'t exist'), false);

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
check('ACF gallery holding both copies keeps its length and order: only the copy\'s number changes', call('replace_in_string', '<!-- wp:acf/g {"data":{"g":[7, 12,99,7],"_g":"field_gal"}} /-->', array(), 12, 99), '<!-- wp:acf/g {"data":{"g":[7, 99,99,7],"_g":"field_gal"}} /-->');

// Third-party blocks: counted when an image-like attribute holds the ID, never rewritten.
$counting->setValue(null, true);
check('a third-party block\'s imageId counts as a use', call('replace_in_string', '<!-- wp:kadence/image {"imageId":12} /-->', array(), 12, 0) !== '<!-- wp:kadence/image {"imageId":12} /-->', true);
check('a third-party block\'s unrelated number does not', call('replace_in_string', '<!-- wp:kadence/rowlayout {"columns":12,"uniqueID":"_12a"} /-->', array(), 12, 0), '<!-- wp:kadence/rowlayout {"columns":12,"uniqueID":"_12a"} /-->');
check('an ID inside a longer number does not count', call('replace_in_string', '<!-- wp:x/gallery {"ids":[120,312]} /-->', array(), 12, 0), '<!-- wp:x/gallery {"ids":[120,312]} /-->');
// Page builders' shortcodes that hold only an image's number: the same.
$uses = static function (string $text): bool { return call('replace_in_string', $text, array(), 12, 0) !== $text; };
check('a shortcode that holds only the image\'s number counts as a use, alone or in a list', array_map($uses, array('[vc_row][vc_single_image image="12" img_size="full"][/vc_row]', '[vc_gallery type="grid" images="7, 12"]', "[av_image src='' attachment='12' /]", '[et_pb_gallery gallery_ids="7,12"]', '[playlist ids="12"]', '[fusion_gallery image_ids="7,12"]', '{"html":"[vc_single_image image=\\"12\\"]"}')), array_fill(0, 7, true));
check('a size, another number, a link\'s own ID and an HTML attribute do not, nor does Avada\'s, which keeps the address too', array_map($uses, array('[vc_row image_width="12" icon_size="12"]', '[vc_gallery images="120,312"]', '[row columns="12"]', '[row css=".a{background-image: url(/x.jpg?id=12)}"]', '[b]x[/b] <img data-id="12" width="12">', '[fusion_imageframe image_id="12|full"]/x.jpg[/fusion_imageframe]')), array_fill(0, 6, false));
$counting->setValue(null, false);
check('that shortcode is never rewritten', call('replace_in_string', '[vc_single_image image="12"]', array(), 12, 99), '[vc_single_image image="12"]');
check('a third-party block is never rewritten', call('replace_in_string', '<!-- wp:kadence/image {"imageId":12} /-->', array(), 12, 99), '<!-- wp:kadence/image {"imageId":12} /-->');

// Custom fields from other plugins: an image-like key holding the ID counts, but isn't rewritten.
check('a custom image field may be an ID', call('id_reference_mode', 'wp_postmeta', 'hero_image', 1), 'maybe');
check('a price never is', call('id_reference_mode', 'wp_postmeta', 'price', 1), 'none');
$counting->setValue(null, true);
check('"maybe" counts while counting', call('replace_in_value', '12', array(), 12, 0, 'maybe'), '0');
$list = static function (string $value): bool { return call('replace_in_value', $value, array(), 12, 0, 'maybe') !== $value; };
check('so does a list of numbers with it in, but not a longer number, or a number in some text', array($list('7,12'), $list('["12","7"]'), $list('112,120'), $list('Room 12, floor 7')), array(true, true, false, false));
$counting->setValue(null, false);
check('"maybe" is left alone when merging', call('replace_in_value', '12', array(), 12, 99, 'maybe'), '12');

// Image and Gallery widgets.
check('widgets are image references', call('id_reference_mode', 'wp_options', 'widget_media_gallery', null), 'widget');
check('Gallery and Image widgets are repointed', call('replace_in_value', array(2 => array('ids' => array(12, 13)), 3 => array('attachment_id' => 12, 'url' => 'x'), '_multiwidget' => 1), array(), 12, 99, 'widget'), array(2 => array('ids' => array(99, 13)), 3 => array('attachment_id' => 99, 'url' => 'x'), '_multiwidget' => 1));

// [caption id="attachment_12"].
check('caption shortcodes follow the image', call('replace_in_string', '[caption id="attachment_12" align="alignnone"]x[/caption][caption id="attachment_123"]y[/caption]', array(), 12, 99), '[caption id="attachment_99" align="alignnone"]x[/caption][caption id="attachment_123"]y[/caption]');

// A list of images is one whatever its keys are, and only the copy's number in it changes.
check('an image field\'s list keeps its keys, order and repeats', call('replace_in_value', array(3 => '7', 5 => '12', 9 => '7', 'x' => 12), array(), 12, 99, 'id'), array(3 => '7', 5 => '99', 9 => '7', 'x' => 99));

// Where another plugin serves the uploads from an address of its own, content can hold that one or this site's.
$GLOBALS['stub']['urls'] = array(12 => 'https://cdn.test/media/a/photo-1.jpg', 99 => 'https://cdn.test/media/b/photo.jpg');
$GLOBALS['stub']['meta'][12]['_wp_attached_file'] = 'a/photo-1.jpg';
$GLOBALS['stub']['meta'][99]['_wp_attached_file'] = 'b/photo.jpg';
$here = wp_get_upload_dir()['baseurl'];
check('both the address an image is served from and its own on this site are moved', call('replace_in_string', '<img src="https://cdn.test/media/a/photo-1.jpg"><img src="' . $here . '/a/photo-1.jpg">', call('build_url_map', 12, 99), 12, 99), '<img src="https://cdn.test/media/b/photo.jpg"><img src="' . $here . '/b/photo.jpg">');

// Double-serialised values stay readable.
$map = array('https://example.test/wp-content/uploads/a/photo-1.jpg' => 'https://example.test/wp-content/uploads/b/photo.jpg');
$double = serialize(serialize(array('img' => 'https://example.test/wp-content/uploads/a/photo-1.jpg')));
$out = call('replace_urls_in_value', unserialize($double), $map, 12, 99);
check('a double-serialised URL is rewritten', unserialize($out), array('img' => 'https://example.test/wp-content/uploads/b/photo.jpg'));
check('an unreadable serialised string is left alone', call('replace_urls_in_value', 'a:1:{s:3:"bad', $map, 12, 99), 'a:1:{s:3:"bad');

// The file names in a stored value, and which attachments they and its numbers point at.
check('file names are found however they are written, sizes and doubled endings included', call('file_names_in', '<img src="/2024/05/photo-300x200.jpg" srcset="a/photo.min.jpg 2x"> url(bg.jpg.webp) {"u":"https:\/\/x.test\/logo.png"} old.jpg-copy one.jpg-b.unknown .htaccess v1.2 end.'), array('photo-300x200.jpg', 'photo.min.jpg', 'bg.jpg.webp', 'x.test', 'logo.png', 'old.jpg', 'one.jpg'));
$stems = array('brochure' => array(7), 'other' => array(8));
$link = ' https://example.test/wp-content/uploads/2024/05/brochure-300x200.jpg';
check('a link is found after a very long stretch of text with no break in it', call('row_candidates', str_repeat('abcdefghij', 110000) . $link, array(7 => 0, 8 => 1), $stems), array(7));
$limit = ini_set('pcre.backtrack_limit', '0');
$unread = call('row_candidates', $link, array(7 => 0, 8 => 1), $stems);
ini_set('pcre.backtrack_limit', $limit);
check('a value that can\'t be read may refer to any of them', array($unread, call('row_candidates', $link, array(7 => 0, 8 => 1), $stems)), array(array(7, 8), array(7)));

// Site-relative paths change only on this site, never inside another site's link.
$GLOBALS['stub']['urls'] = array(12 => 'https://example.test/wp-content/uploads/a/photo-1.jpg', 99 => 'https://example.test/wp-content/uploads/b/photo.jpg');
$GLOBALS['stub']['metadata'] = array();
$url_map = call('build_url_map', 12, 99);
check('a site-relative link is repointed', call('replace_in_string', '<img src="/wp-content/uploads/a/photo-1.jpg">', $url_map, 12, 99), '<img src="/wp-content/uploads/b/photo.jpg">');
check('a link escaped for JSON is repointed whichever scheme it has, and another site\'s isn\'t', call('replace_in_string', '["https:\/\/example.test\/wp-content\/uploads\/a\/photo-1.jpg","http:\/\/example.test\/wp-content\/uploads\/a\/photo-1.jpg","\/\/example.test\/wp-content\/uploads\/a\/photo-1.jpg","http:\/\/other.test\/wp-content\/uploads\/a\/photo-1.jpg"]', $url_map, 12, 99), '["https:\/\/example.test\/wp-content\/uploads\/b\/photo.jpg","http:\/\/example.test\/wp-content\/uploads\/b\/photo.jpg","\/\/example.test\/wp-content\/uploads\/b\/photo.jpg","http:\/\/other.test\/wp-content\/uploads\/a\/photo-1.jpg"]');
check('another site\'s link is untouched', call('replace_in_string', '<a href="https://staging.example.com/wp-content/uploads/a/photo-1.jpg">', $url_map, 12, 99), '<a href="https://staging.example.com/wp-content/uploads/a/photo-1.jpg">');

// What an object keeps to itself can be read as text, so it counts; it is never rewritten.
final class Test_Slide
{
    protected $image;
    private $title;
    public function __construct(string $image, string $title) { $this->image = $image; $this->title = $title; }
}
$GLOBALS['stub']['meta'][12]['_wp_attached_file'] = 'a/photo-1.jpg';
$row = static function (string $image): string { return serialize(array('slide' => new Test_Slide($image, 'One'))); };
$hidden = static function (string $image) use ($row): bool {
    foreach (array_combine(array('seed', 'files', 'hint', 'counting'), array_merge(call('image_target', 12), array(true))) as $name => $value) {
        $p = new ReflectionProperty('Honeill_MDM', $name);
        $p->setAccessible(true);
        $was[$name] = $p->getValue();
        $p->setValue(null, $value);
    }
    $used = call('meta_row_rewrite', 'wp_options', 'slider', null, $row($image), array(), 12, 0) !== null;
    foreach ($was as $name => $value) {
        $p = new ReflectionProperty('Honeill_MDM', $name);
        $p->setAccessible(true);
        $p->setValue(null, $value);
    }
    return $used;
};
check('a link in an object\'s protected property counts as a use, and another image\'s doesn\'t', array($hidden('https://example.test/wp-content/uploads/a/photo-1.jpg'), $hidden('https://example.test/wp-content/uploads/a/photo-19.jpg')), array(true, false));
check('but isn\'t rewritten', call('meta_row_rewrite', 'wp_options', 'slider', null, $row('https://example.test/wp-content/uploads/a/photo-1.jpg'), $url_map, 12, 99), null);

// Skip reasons survive the redirect.
check('"still used" survives the redirect', call('decode_skipped', call('encode_skipped', array('stillused' => 2))), array('stillused' => 2));

// --- Safe mode for new installs; existing sites keep deleting. -----------------------------------------
define('MINUTE_IN_SECONDS', 60);
$GLOBALS['stub']['options'] = array();
check('with no choice saved, the mode is safe mode', call('get_delete_mode'), 'repoint');
$GLOBALS['stub']['turn'] = '0';
Honeill_MDM::maybe_upgrade();
unset($GLOBALS['stub']['turn']);
check('the upgrade runs in one tab at a time: another leaves it alone', get_option('honeill_mdm_version', 'none'), 'none');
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

// --- Saving Settings. ----------------------------------------------------------------------------------
function current_user_can($capability) { return true; }
function check_admin_referer($action) { return 1; }
function wp_unslash($value) { return $value; }
function sanitize_text_field($text) { return (string) $text; }
function sanitize_textarea_field($text) { return (string) $text; }
function home_url() { return 'https://example.test'; }
function admin_url($path = '') { return $path; }
function esc_html($s) { return $s; }
function esc_html__($s) { return $s; }
function esc_url($s) { return $s; }
function add_query_arg($args, $url) { return $url; }
function wp_safe_redirect($url) { throw new RuntimeException('redirected'); } // save_settings() exits after it
$saved = static function (array $post): string {
    $_POST = $post;
    try {
        Honeill_MDM::save_settings();
    } catch (RuntimeException $e) {
        $_POST = array();
    }
    return (string) get_option('honeill_mdm_delete_mode');
};
check('copies only go to quarantine when Settings says so: a save without that choice means Safe mode', array($saved(array('delete_mode' => 'delete')), $saved(array('delete_mode' => 'repoint')), $saved(array('delete_mode' => 'delete')), $saved(array('batch_size' => '50'))), array('delete', 'repoint', 'delete', 'repoint'));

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

// --- Undo is the clean-up log's job since 0.16.0 (tests/quarantine.php). Here: the pieces that need no database. ---
check('a partial merge is described as nothing removed', strpos(call('merge_result_message', 'delete', 0, 2, array('stillused' => 1))['text'], 'Nothing was removed.') === 0, true);
check('the new reasons a copy can be left have their own words', array(call('skip_reason_text', 'nolog', 1) !== '', call('skip_reason_text', 'noquarantine', 2) !== ''), array(true, true));
check('a safe-mode merge says how long it can be undone for', substr(call('merge_result_message', 'repoint', 2, 3, array())['text'], -53), 'This can be undone from the Clean-up Log for 30 days.');
check('quarantine keeps things between 1 and 365 days, 30 unless set', array(call('get_quarantine_days'), (function () { $GLOBALS['stub']['options']['honeill_mdm_quarantine_days'] = 9999; $d = call('get_quarantine_days'); $GLOBALS['stub']['options']['honeill_mdm_quarantine_days'] = 0; return array($d, call('get_quarantine_days')); })()), array(30, array(365, 1)));
unset($GLOBALS['stub']['options']['honeill_mdm_quarantine_days']);
check('only a name the plugin made is ever treated as the quarantine folder', array(call('is_quarantine_name', 'honeill-mdm-quarantine-' . str_repeat('a1', 12)), call('is_quarantine_name', 'honeill-mdm-quarantine-../../x'), call('is_quarantine_name', '2024'), call('is_quarantine_name', '')), array(true, false, false, false));
$class = new ReflectionClass('Honeill_MDM');
check('nothing is left of the old undo journal or the direct delete', array($class->hasMethod('save_undo'), $class->hasMethod('remove_attachment'), $class->hasMethod('uses_trash'), $class->hasProperty('journal')), array(false, false, false, false));
$direct = array();
foreach (glob(dirname(__DIR__) . '/includes/*.php') as $file) {
    if (preg_match('/wp_delete_attachment\(/', (string) file_get_contents($file))) {
        $direct[] = basename($file);
    }
}
check('only the quarantine ever deletes an attachment for good', $direct, array('quarantine.php'));

// --- Every action a form or the page's script sends has a handler. -----------------------------------
$php = implode('', array_map('file_get_contents', glob(dirname(__DIR__) . '/includes/*.php')));
$cli = (string) file_get_contents(__DIR__ . '/../includes/cli.php');
check('WP-CLI: wp honeill-mdm has stats, diagnostics, scan, merge and report (Public API)', array_map(static function ($command) use ($cli) { return (bool) preg_match('/public function ' . $command . '\(\$args, \$assoc\): void/', $cli); }, array('stats', 'diagnostics', 'scan', 'merge', 'report')), array(true, true, true, true, true));
check('WP-CLI: no command declares a flag as required, because WP-CLI then refuses the flag itself', preg_match_all('/^\s*\* --[a-z-]+\s*$/m', $cli), 0);
check('WP-CLI: a merge needs --exact, and asks unless --yes', array(strpos($cli, "isset(\$assoc['exact'])") !== false, strpos($cli, "WP_CLI::confirm('Merge them?', \$assoc)") !== false), array(true, true));
check('the browser\'s own pop-ups are only the fallback of the one dialog', array(substr_count((string) file_get_contents(__DIR__ . '/../assets/admin.js') . (string) file_get_contents(__DIR__ . '/../assets/admin-runs.js'), 'window.confirm('), substr_count((string) file_get_contents(__DIR__ . '/../assets/admin.js') . (string) file_get_contents(__DIR__ . '/../assets/admin-runs.js'), 'window.alert(')), array(1, 1));
check('a merged copy\'s title is noted in the log, and never treated as a change to undo', array(strpos((string) file_get_contents(__DIR__ . '/../includes/merge.php'), "self::add_part(\$entry, 'note', 'kept', \$old_id, 'title'") !== false, strpos((string) file_get_contents(__DIR__ . '/../includes/log.php'), "'note'") === false), array(true, true));
check('no link has a name that leaves out the words it shows (WCAG 2.5.3)', preg_match_all('/<a [^>]*aria-label=/', $php), 0);
check('the two links of a row in the Clean-up Log are each 24px high (WCAG 2.5.8)', preg_match('/\.honeill-mdm-log th a \{\s+display: inline-block;\s+padding: 4px 0;\s+\}/', (string) file_get_contents(__DIR__ . '/../assets/admin.css')), 1);
$js = file_get_contents(__DIR__ . '/../assets/admin.js') . file_get_contents(__DIR__ . '/../assets/admin-runs.js');
preg_match_all("/add_action\('admin_post_([a-z0-9_]+)'/", $php, $m);
$posted = $m[1];
preg_match_all("/add_action\('wp_ajax_([a-z0-9_]+)'/", $php, $m);
$ajax = $m[1];
preg_match_all('/name="action" value="(honeill_[a-z0-9_]+)"/', $php, $m);
$forms = array_unique($m[1]);
preg_match_all("/(?:render_scan_form|render_survey_form|render_progress_form|data-ajax-action=\"|post\()\(?\s*'?\"?(honeill_[a-z0-9_]+)/", $php . $js, $m);
$sent = array_unique($m[1]);
check('every form action has an admin-post handler', array_values(array_diff($forms, $posted)), array());
check('every background request has an AJAX handler', array_values(array_diff($sent, $ajax, $posted)), array());
// "Start again" covers every scan the background loop can drive, and nothing is left posting to a handler that has gone.
$class = new ReflectionClass('Honeill_MDM');
$rescans = $class->getConstant('RESCANS');
check('every scan can be started again', array_keys($rescans), $class->getConstant('STEP_SCANS'));
check('each one lands on a real tab and clears only the plugin\'s own scan results', array_values(array_filter($rescans, function ($r) use ($class) {
    // The exact and similar scans' results are in the shared fingerprint table (forget_scan() clears their columns).
    return !in_array($r[0], $class->getConstant('TABS'), true) || (!array_merge($r[1], $r[2]) && !in_array($r[0], array('exact', 'similar'), true))
        || array_filter($r[1], function ($key) { return strpos($key, '_honeill_mdm_') !== 0; })
        || array_filter($r[2], function ($option) { return strpos($option, 'honeill_mdm_') !== 0; });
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
$GLOBALS['stub']['options']['honeill_mdm_job'] = array('kind' => 'merge', 'state' => 'running', 'user' => 7, 'merged' => 4);
$running = Honeill_MDM::erase_personal_data('sam@example.com');
check('a run that is still going keeps their ID, which it works under, and the answer says so', array($running['items_retained'], count($running['messages']), get_option('honeill_mdm_job')['user']), array(true, 1, 7));
$GLOBALS['stub']['options']['honeill_mdm_cleanup_history'][0]['user'] = 7;
$GLOBALS['stub']['options']['honeill_mdm_undo'][0]['user'] = 7;
$GLOBALS['stub']['options']['honeill_mdm_job']['state'] = 'done';
$erased = Honeill_MDM::erase_personal_data('sam@example.com');
check('and one that has finished doesn\'t', array($erased['items_retained'], get_option('honeill_mdm_job')), array(false, array('kind' => 'merge', 'state' => 'done', 'user' => 0, 'merged' => 4)));
check('erasing takes their ID off the history, the log and any old undo records, and keeps the records', array($erased['items_removed'], array_column(get_option('honeill_mdm_cleanup_history'), 'user'), get_option('honeill_mdm_undo')[0]['user'], count(get_option('honeill_mdm_cleanup_history'))), array(4, array(0, 9), 0, 2));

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
// So have the checks of what every HONeill plugin shares
foreach (array('telemetry', 'logger', 'uninstall') as $shared) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $shared . '.php'), $shared_failed);
    $failures += $shared_failed ? 1 : 0;
}
// The old-names feature count needs hooks that behave as WordPress's do, so it has its own stand-ins as well
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/old-names.php'), $old_names_failed);
$failures += $old_names_failed ? 1 : 0;
// The quarantine, the clean-up log and the disk clean-up need real files and a database (SQLite stands in)
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/quarantine.php'), $quarantine_failed);
$failures += $quarantine_failed ? 1 : 0;
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/batch-merge.php'), $batch_failed);
$failures += $batch_failed ? 1 : 0;
foreach (array('certain', 'languages', 'meanwhile') as $rule) {
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . "/{$rule}.php"), $rule_failed);
    $failures += $rule_failed ? 1 : 0;
}
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fingerprint.php'), $fingerprint_failed);
$failures += $fingerprint_failed ? 1 : 0;
passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/fingerprints-contract.php'), $contract_failed);
$failures += $contract_failed ? 1 : 0;

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
