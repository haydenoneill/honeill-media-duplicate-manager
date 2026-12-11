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

$GLOBALS['stub']['options'] = array();
$GLOBALS['stub']['actions'] = array();
$GLOBALS['stub']['logged'] = array();
function get_option($k, $d = false) { return $GLOBALS['stub']['options'][$k] ?? $d; }
function update_option($k, $v, $autoload = null) { $GLOBALS['stub']['options'][$k] = $v; return true; }
function do_action($hook, ...$args) { $GLOBALS['stub']['actions'][] = array_merge(array($hook), $args); }
function get_current_user_id() { return 7; }

final class Honeill_Media_Duplicate_Manager_Logger
{
    public const ERROR = 1;
    public const WARNING = 2;
    public const INFO = 3;
    public const DEBUG = 4;
    public static function info($code, $message, $context = array()) { $GLOBALS['stub']['logged'][] = array('info', $code, $context); }
    public static function __callStatic($name, $args) { $GLOBALS['stub']['logged'][] = array_merge(array($name), $args); }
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

/** Fingerprint a file; returns [fingerprint, skip reason]. */
function fingerprint(string $file): array
{
    $m = new ReflectionMethod('Honeill_Media_Duplicate_Manager', 'create_visual_fingerprint');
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

// --- Suggested master: used on the site, then highest resolution, then oldest. ----------------
$items = array(
    array('id' => 1, 'usage' => 0, 'width' => 4000, 'height' => 3000, 'timestamp' => 100),
    array('id' => 2, 'usage' => 3, 'width' => 800, 'height' => 600, 'timestamp' => 300),
    array('id' => 3, 'usage' => 1, 'width' => 1600, 'height' => 1200, 'timestamp' => 200),
    array('id' => 4, 'usage' => 1, 'width' => 1600, 'height' => 1200, 'timestamp' => 50),
    array('id' => 5, 'usage' => 9, 'width' => 9000, 'height' => 9000, 'timestamp' => 1, 'missing' => true),
);
usort($items, array('Honeill_Media_Duplicate_Manager', 'sort_items_by_keep_priority'));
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

// --- Clean-up history (Public API: honeill_media_duplicate_manager_cleaned). ----------------------
call('add_space_freed', 500);
check('a bare byte count only adds to the total', array((int) get_option('honeill_space_freed'), Honeill_Media_Duplicate_Manager::cleanup_history(), $GLOBALS['stub']['actions']), array(500, array(), array()));
call('add_space_freed', 2048, 'merge', 3);
call('add_space_freed', 0, 'unused', 0);
$history = Honeill_Media_Duplicate_Manager::cleanup_history();
check('a clean-up is recorded with its type, count, bytes and user', array(count($history), $history[0]['type'], $history[0]['count'], $history[0]['bytes'], $history[0]['user']), array(1, 'merge', 3, 2048, 7));
check('nothing removed records nothing', count($GLOBALS['stub']['actions']), 1);
check('the cleaned action carries type, count and bytes', $GLOBALS['stub']['actions'][0], array('honeill_media_duplicate_manager_cleaned', 'merge', 3, 2048));
check('the clean-up is logged at info level', array($GLOBALS['stub']['logged'][0][0], $GLOBALS['stub']['logged'][0][1]), array('info', 'cleaned_merge'));
check('the running total includes it', (int) get_option('honeill_space_freed'), 2548);
for ($i = 0; $i < 120; $i++) {
    call('add_space_freed', 1, 'thumbnails', 1);
}
check('history keeps the newest 100', array(count(Honeill_Media_Duplicate_Manager::cleanup_history()), Honeill_Media_Duplicate_Manager::cleanup_history()[0]['type']), array(100, 'thumbnails'));
$GLOBALS['stub']['options']['honeill_cleanup_history'] = array(
    array('time' => time(), 'type' => 'merge', 'count' => 2, 'bytes' => 100, 'user' => 1),
    array('time' => time() - 40 * DAY_IN_SECONDS, 'type' => 'unused', 'count' => 5, 'bytes' => 900, 'user' => 1),
    'junk',
);
check('totals count only clean-ups since the cut-off', Honeill_Media_Duplicate_Manager::cleanup_totals(time() - 30 * DAY_IN_SECONDS), array('count' => 2, 'bytes' => 100, 'runs' => 1));
check('totals since 0 cover everything and ignore junk', Honeill_Media_Duplicate_Manager::cleanup_totals(0), array('count' => 7, 'bytes' => 1000, 'runs' => 2));
$GLOBALS['stub']['options']['honeill_cleanup_history'] = 'corrupted';
check('a corrupted history reads as empty', Honeill_Media_Duplicate_Manager::cleanup_history(), array());
check('the image library is reported', in_array(Honeill_Media_Duplicate_Manager::image_library(), array('Imagick', 'GD', 'none'), true), true);

// --- Feature counts: exactly the keys the telemetry server accepts, nothing else. ----------------
$m = Honeill_Media_Duplicate_Manager::telemetry_metrics(array());
check('feature counts send only the agreed keys', array_keys($m), array('images_indexed', 'cleanups_30d', 'records_removed_30d', 'bytes_freed_30d', 'bytes_freed_total', 'delete_mode', 'image_library'));
check('delete mode is one of the fixed values', in_array($m['delete_mode'], array('delete', 'repoint'), true), true);

array_map('unlink', glob($dir . '/*'));
rmdir($dir);
unlink($uploads . '/2021/02/master-1440x945.jpg');

echo $failures ? "\n{$failures} check(s) failed.\n" : "\nAll checks passed.\n";
exit($failures ? 1 : 0);
