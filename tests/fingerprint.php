<?php
/**
 * Checks for fingerprints (1.2.0, in the shared table since 1.3.0): moving earlier versions' post meta into
 * the table, uploads fingerprinted at once, lookups of exact copies (also of the original WordPress keeps
 * beside a scaled-down image) and similar pictures, catching up with the library, and groups that only ever
 * take images in the library and not excluded. Run: php tests/fingerprint.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';

function wp_attachment_is_image($id) { return get_post_type($id) === 'attachment'; }
function path_join($base, $path) { return rtrim($base, '/') . '/' . ltrim($path, '/'); }
function wp_doing_ajax() { return false; }
$wpdb->db->exec("ALTER TABLE wp_posts ADD post_mime_type TEXT DEFAULT 'image/jpeg'");

$file = static function (int $id): string { return $GLOBALS['uploads'] . '/' . get_post_meta($id, '_wp_attached_file', true); };
$about = static function (string $path): array { return array((int) filesize($path), hash_file('sha256', $path)); };
$row = static function (int $id) { return Honeill_MDM_Fingerprints::row($id); };
$meta_left = static function (): int {
    global $wpdb;
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_postmeta WHERE meta_key IN ('_honeill_mdm_filesize', '_honeill_mdm_stat', '_honeill_mdm_sha256', '_honeill_mdm_original_size', '_honeill_mdm_original_sha256', '_honeill_mdm_visual_hash', '_honeill_mdm_visual_info', '_honeill_mdm_visual_skipped')");
};

// --- Moving 1.2.0's post meta into the table (1.3.0) ---
$full = make_attachment('2024/05/full.jpg', 'scanned by 1.2.0');
update_post_meta($full, '_honeill_mdm_filesize', filesize($file($full)));
update_post_meta($full, '_honeill_mdm_stat', Honeill_MDM_Fingerprints::stat($file($full)));
update_post_meta($full, '_honeill_mdm_sha256', 'aa' . str_repeat('0', 62));
update_post_meta($full, '_honeill_mdm_visual_hash', '0123456789abcdef');
update_post_meta($full, '_honeill_mdm_visual_info', '300|' . str_repeat('ab', 15) . '|1500');
$untimed = make_attachment('2024/05/untimed.jpg', 'scanned before sizes and times were kept');
update_post_meta($untimed, '_honeill_mdm_filesize', filesize($file($untimed)));
update_post_meta($untimed, '_honeill_mdm_sha256', 'bb' . str_repeat('0', 62));
$skipped = make_attachment('2024/05/skipped.jpg', 'the similar scan skipped this');
update_post_meta($skipped, '_honeill_mdm_visual_skipped', 'corrupt');
$raced = make_attachment('2024/05/raced.jpg', 'uploaded while the move ran');
update_post_meta($raced, '_honeill_mdm_sha256', 'cc' . str_repeat('0', 62));
$wpdb->insert('wp_posts', array('post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'a page with meta of its own'));
$page = (int) $wpdb->insert_id;
update_post_meta($page, 'unrelated', 'kept');

check('(the table is created)', Honeill_MDM_Fingerprints::install(), true);
$wpdb->insert('wp_honeill_media_fingerprints', array('attachment_id' => $raced, 'file_size' => 9, 'sha256' => 'dd' . str_repeat('0', 62), 'stat' => '9:9'));
check('(nothing is looked up before the move has finished)', Honeill_MDM::find_duplicates(9, 'dd' . str_repeat('0', 62)), array());
update_post_meta($full + 4500, '_honeill_mdm_filesize', 77);
update_post_meta($full + 4500, '_honeill_mdm_stat', '77:1');
delete_option('honeill_mdm_version');
check('the move waits for an admin page to have run the upgrade (and its 0.13 rename)', array(call('move_fingerprints', 5.0), $meta_left()), array(false, 11));
update_option('honeill_mdm_version', Honeill_MDM::VERSION);
$wpdb->fail_queries_matching = 'INSERT IGNORE INTO wp_honeill_media_fingerprints';
check('a copy that fails deletes nothing and isn\'t counted as moved', array(call('move_fingerprints', 5.0), $meta_left(), (int) ($wpdb->get_var('SELECT COUNT(*) FROM wp_honeill_media_fingerprints') ?? 0), call('fingerprints_moved')), array(false, 11, 1, false));
$wpdb->fail_queries_matching = '';
check('the move runs to the end', call('move_fingerprints', 5.0), true);
check('across more than one range of IDs', (int) $row($full + 4500)->file_size, 77);
check('every copied value lands in its column', array((int) $row($full)->file_size, $row($full)->sha256, $row($full)->visual_hash, $row($full)->stat), array(filesize($file($full)), 'aa' . str_repeat('0', 62), '0123456789abcdef', Honeill_MDM_Fingerprints::stat($file($full))));
check('a size kept without the time it was read is read again, and its hash dropped', array($row($untimed)->stat, $row($untimed)->sha256), array('', ''));
check('a skip reason moves too', $row($skipped)->visual_skipped, 'corrupt');
check('a row an upload wrote during the move is not overwritten', $row($raced)->sha256, 'dd' . str_repeat('0', 62));
check('the post meta goes in the same step, so going back to 1.2 means a rescan, never stale results', array($meta_left(), get_post_meta($page, 'unrelated', true)), array(0, 'kept'));
check('and the move is not done twice', array(call('fingerprints_moved'), call('move_fingerprints', 5.0)), array(true, true));
update_option('honeill_mdm_fingerprints_moved', array('cursor' => $full + 6000));
update_post_meta($full + 5000, '_honeill_mdm_filesize', 55);
update_post_meta($full + 7000, '_honeill_mdm_filesize', 66);
call('move_fingerprints', 5.0);
check('a move carries on from where it stopped', array($row($full + 5000), (int) $row($full + 7000)->file_size), array(null, 66));
delete_post_meta($full + 5000, '_honeill_mdm_filesize');
update_post_meta($full, '_honeill_mdm_filesize', 123);
update_option('honeill_mdm_fingerprints_moved', array('cursor' => $full + 8000, 'done' => 1));
call('fingerprints_back_from_earlier');
check('back from an earlier version, what it wrote replaces the table\'s row', array(call('move_fingerprints', 5.0), (int) $row($full)->file_size, $row($full)->stat, $meta_left()), array(true, 123, '', 0));
$wpdb->query('DELETE FROM wp_honeill_media_fingerprints WHERE attachment_id > ' . ($full + 4000));

// --- Uploads ---
$file_of = static function (string $name) use ($file): string { return $GLOBALS['uploads'] . '/2024/05/' . $name; };
$old = make_attachment('2024/05/old-photo.jpg', 'a photo of the sea');
$big = make_attachment('2024/05/huge-scaled.jpg', 'a huge photo, scaled down', array(), 'huge.jpg');
$step = Honeill_MDM::fingerprint_step(5.0);
check('catching up sizes every image and its original, then makes visual fingerprints, until nothing is left', array($step['done'] >= 2, $step['left'], (int) $row($old)->file_size, (int) $row($big)->original_size, Honeill_MDM::fingerprint_step(5.0)['left']), array(true, 0, filesize($file($old)), filesize($file_of('huge.jpg')), 0));

list($bytes, $sha) = $about($file($old));
check('a file already in the library is found, hashed only when asked', array($row($old)->sha256, Honeill_MDM::find_duplicates($bytes, $sha), $row($old)->sha256), array('', array($old), $sha));
check('a different file of the same size is not a duplicate', Honeill_MDM::find_duplicates($bytes, str_repeat('a', 64)), array());
check('nonsense is never a duplicate', array(Honeill_MDM::find_duplicates(0, $sha), Honeill_MDM::find_duplicates($bytes, 'not-a-hash')), array(array(), array()));
list($obytes, $osha) = $about($file_of('huge.jpg'));
check('the original WordPress kept beside a scaled-down image counts: uploading it again is a duplicate', Honeill_MDM::find_duplicates($obytes, strtoupper($osha)), array($big));

$new = make_attachment('2024/05/new-photo.jpg', 'a photo of the sea');
$meta = wp_get_attachment_metadata($new);
check('the metadata passes through unchanged', Honeill_MDM_Fingerprints::on_upload($meta, $new), $meta);
check('an upload is sized and hashed at once', array((int) $row($new)->file_size, $row($new)->sha256, (int) $row($new)->original_size), array($bytes, $sha, 0));
check('so the next copy of it finds both', Honeill_MDM::find_duplicates($bytes, $sha), array($old, $new));
$wpdb->query("UPDATE wp_honeill_media_fingerprints SET stat = '', sha256 = ''");
check('after "Start again" (every row to be read again) a copy is still found', Honeill_MDM::find_duplicates($bytes, $sha), array($old, $new));
$wpdb->query("UPDATE wp_honeill_media_fingerprints SET sha256 = '" . str_repeat('e', 64) . "' WHERE attachment_id = {$new}");
Honeill_MDM_Fingerprints::confirm_hash($new, $sha);
check('a wrong stored hash is put right when a merge hashes the file', $row($new)->sha256, $sha);
$updated = $row($new)->updated;
$wpdb->update('wp_honeill_media_fingerprints', array('updated' => '2000-01-01 00:00:00'), array('attachment_id' => $new));
Honeill_MDM_Fingerprints::on_upload($meta, $new);
check('an image fingerprinted as it is now isn\'t fingerprinted again (the other plugin, or regenerated sizes)', $row($new)->updated, '2000-01-01 00:00:00');

$scaled = make_attachment('2024/05/panorama-scaled.jpg', 'a panorama, scaled down', array(), 'panorama.jpg');
Honeill_MDM_Fingerprints::on_upload(wp_get_attachment_metadata($scaled), $scaled);
list($pbytes, $psha) = $about($file_of('panorama.jpg'));
check('a scaled-down upload keeps its original\'s fingerprint', array((int) $row($scaled)->original_size, $row($scaled)->original_sha256), array($pbytes, $psha));

$lonely = make_attachment('2024/05/lonely.jpg', 'a lonely lighthouse');
Honeill_MDM_Fingerprints::size($lonely);
check('(a scanned image of a size no other has is not hashed)', $row($lonely)->sha256, '');
$twin = make_attachment('2024/05/lonely-again.jpg', 'a lonely lighthouse');
Honeill_MDM_Fingerprints::on_upload(wp_get_attachment_metadata($twin), $twin);
check('an image that was one of a kind is hashed when its twin arrives, so they show as a group', array($row($lonely)->sha256, call('get_exact_duplicate_groups')['sha:' . $row($twin)->sha256] ?? array()), array($row($twin)->sha256, array($lonely, $twin)));

wp_trash_post($old);
check('an image in the bin or in quarantine is not offered, and keeps its row for an undo', array(Honeill_MDM::find_duplicates($bytes, $sha), $row($old)->sha256), array(array($new), $sha));
file_put_contents($file($new), 'changed since');
check('a file that changed since it was read is read again, not taken for the old one', array(Honeill_MDM::find_duplicates($bytes, $sha), $row($new)->sha256, (int) $row($new)->file_size), array(array(), hash('sha256', 'changed since'), 13));
Honeill_MDM_Fingerprints::forget($new);
check('an image deleted for good loses its row', $row($new), null);

// --- Groups only ever take images in the library that aren't excluded ---
$same = array();
foreach (array('a', 'b', 'c', 'd') as $n) {
    $same[$n] = make_attachment("2024/05/same-{$n}.jpg", 'the same picture, four times');
    Honeill_MDM_Fingerprints::on_upload(wp_get_attachment_metadata($same[$n]), $same[$n]);
}
$signature = 'sha:' . $row($same['a'])->sha256;
check('(four copies make one group)', call('get_exact_duplicate_groups')[$signature] ?? array(), array_values($same));
wp_trash_post($same['b']);
update_option('honeill_mdm_exclude', array('folders' => array(), 'types' => array(), 'ids' => array($same['c'])));
prop('exclusions', null);
check('a copy in the bin and an excluded one leave the group, though both keep their rows', array(call('get_exact_duplicate_groups')[$signature] ?? array(), (bool) $row($same['b']), (bool) $row($same['c'])), array(array($same['a'], $same['d']), true, true));
update_option('honeill_mdm_exclude', array('folders' => array(), 'types' => array(), 'ids' => array($same['c'], $same['d'])));
prop('exclusions', null);
check('one image on its own is no group', isset(call('get_exact_duplicate_groups')[$signature]), false);
update_option('honeill_mdm_exclude', array());
prop('exclusions', null);
$GLOBALS['stub']['filters']['wpml_element_language_code'] = static function ($code, array $of) use ($same) { return $of['element_type'] === 'attachment' && in_array($of['element_id'], array($same['a'], $same['c']), true) ? 'en' : null; };
$groups = call('get_exact_duplicate_groups');
check('WPML is asked for the language of each, and a language has a group of its own (tests/certain.php has Polylang)', array(isset($groups[$signature]), $groups[$signature . ':en'] ?? array()), array(false, array($same['a'], $same['c'])));
unset($GLOBALS['stub']['filters']);

// --- Similar pictures: the same picture resized or re-saved ---
$picture = static function (string $path, int $width, int $height, int $seed, int $quality = 90): void {
    $image = imagecreatetruecolor(600, 400);
    for ($x = 0; $x < 600; $x += 20) {
        for ($y = 0; $y < 400; $y += 20) {
            imagefilledrectangle($image, $x, $y, $x + 19, $y + 19, imagecolorallocate($image, ($x * $seed + $y) % 256, ($y * 3 + $seed * 40) % 256, ($x + $y * $seed) % 256));
        }
    }
    $out = imagecreatetruecolor($width, $height);
    imagecopyresampled($out, $image, 0, 0, 0, 0, $width, $height, 600, 400);
    imagejpeg($out, $path, $quality);
};
$real = static function (string $name, int $seed) use ($picture): int {
    global $wpdb, $uploads;
    $picture($uploads . '/2024/05/' . $name, 600, 400, $seed);
    $wpdb->insert('wp_posts', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => $name));
    $id = (int) $wpdb->insert_id;
    update_post_meta($id, '_wp_attached_file', '2024/05/' . $name);
    $meta = array('width' => 600, 'height' => 400, 'file' => '2024/05/' . $name, 'sizes' => array());
    update_post_meta($id, '_wp_attachment_metadata', $meta);
    Honeill_MDM_Fingerprints::on_upload($meta, $id);
    return $id;
};
$sea = $real('sea.jpg', 3);
$hills = $real('hills.jpg', 7);
check('an upload gets its visual fingerprint at once', strlen($row($sea)->visual_hash), 16);
$small = sys_get_temp_dir() . '/honeill-mdm-sea-small.jpg';
$picture($small, 240, 160, 3, 40);
$similar = Honeill_MDM_Fingerprints::find_similar($small, 6);
check('the same picture smaller and re-saved is found, and the other one isn\'t', array(array_keys($similar), $similar[$sea] <= 6), array(array($sea), true));
$picture($small, 240, 160, 7, 40);
check('so is the other picture, when that is the one uploaded', array_keys(Honeill_MDM_Fingerprints::find_similar($small, 6)), array($hills));
check('a file that isn\'t a picture is never similar', array(Honeill_MDM_Fingerprints::find_similar(__FILE__, 6), Honeill_MDM_Fingerprints::find_similar('', 6)), array(array(), array()));
wp_trash_post($hills);
check('a picture in the bin or in quarantine is not offered', Honeill_MDM_Fingerprints::find_similar($small, 6), array());
unlink($small);
check('the distance is the number of bits that differ', array(Honeill_MDM_Fingerprints::distance('0000000000000000', 'ffffffffffffffff'), Honeill_MDM_Fingerprints::distance('8000000000000001', '0000000000000000'), Honeill_MDM_Fingerprints::distance('x', '0000000000000000')), array(64, 2, 64));

// --- Start again ---
call('forget_scan', 'honeill_mdm_scan_visual');
check('starting the similar scan again clears the visual fingerprints only', array($row($sea)->visual_hash, $row($sea)->stat !== ''), array('', true));
call('forget_scan', 'honeill_mdm_scan_exact');
check('starting the exact scan again has every file read again, and keeps the rows', array($row($sea)->stat, $row($sea)->sha256, (bool) $row($sea)), array('', '', true));

foreach (array('find_duplicates' => array('int $bytes', 'string $sha256'), 'fingerprint_step' => array('float $seconds = 5.0')) as $name => $params) {
    $method = new ReflectionMethod('Honeill_MDM', $name);
    check("{$name}() is public and static, with the same parameters (Public API)", array($method->isPublic(), $method->isStatic(), array_map(static function ($p) { return $p->getType() . ' $' . $p->getName() . ($p->isOptional() ? ' = ' . var_export($p->getDefaultValue(), true) : ''); }, $method->getParameters())), array(true, true, $params));
}

echo $failures ? "\n{$failures} fingerprint check(s) failed.\n" : "\nAll fingerprint checks passed.\n";
exit($failures ? 1 : 0);
