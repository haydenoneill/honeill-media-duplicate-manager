<?php
/**
 * Checks for fingerprints (1.2.0): an upload is sized and hashed at once, find_duplicates() finds a file
 * already in the library (also as the original WordPress kept beside a scaled-down image), and
 * fingerprint_step() catches up images uploaded before. Run: php tests/fingerprint.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';

function wp_attachment_is_image($id) { return get_post_type($id) === 'attachment'; }
function path_join($base, $path) { return rtrim($base, '/') . '/' . ltrim($path, '/'); }
$wpdb->db->exec("ALTER TABLE wp_posts ADD post_mime_type TEXT DEFAULT 'image/jpeg'");

$file = static function (int $id): string { return $GLOBALS['uploads'] . '/' . get_post_meta($id, '_wp_attached_file', true); };
$about = static function (string $path): array { return array((int) filesize($path), hash_file('sha256', $path)); };

// An image uploaded before 1.2.0: no fingerprint at all.
$old = make_attachment('2024/05/old-photo.jpg', 'a photo of the sea');
$big = make_attachment('2024/05/huge-scaled.jpg', 'a huge photo, scaled down', array(), 'huge.jpg');
check('(images from before have no fingerprint)', array(get_post_meta($old, '_honeill_mdm_filesize', true), get_post_meta($big, '_honeill_mdm_original_size', true)), array('', ''));
$step = Honeill_MDM::fingerprint_step(5.0);
check('catching up sizes every image and its original, and then nothing is left', array($step, (int) get_post_meta($old, '_honeill_mdm_filesize', true), (int) get_post_meta($big, '_honeill_mdm_original_size', true), Honeill_MDM::fingerprint_step(5.0)), array(array('done' => 2, 'left' => 0), filesize($file($old)), filesize(dirname($file($big)) . '/huge.jpg'), array('done' => 0, 'left' => 0)));

list($bytes, $sha) = $about($file($old));
check('a file already in the library is found, hashed only when asked', array(get_post_meta($old, '_honeill_mdm_sha256', true), Honeill_MDM::find_duplicates($bytes, $sha), get_post_meta($old, '_honeill_mdm_sha256', true)), array('', array($old), $sha));
check('a different file of the same size is not a duplicate', Honeill_MDM::find_duplicates($bytes, str_repeat('a', 64)), array());
check('nonsense is never a duplicate', array(Honeill_MDM::find_duplicates(0, $sha), Honeill_MDM::find_duplicates($bytes, 'not-a-hash')), array(array(), array()));
list($obytes, $osha) = $about(dirname($file($big)) . '/huge.jpg');
check('the original WordPress kept beside a scaled-down image counts: uploading it again is a duplicate', Honeill_MDM::find_duplicates($obytes, strtoupper($osha)), array($big));

// A new upload: fingerprinted as WordPress makes its sizes.
$new = make_attachment('2024/05/new-photo.jpg', 'a photo of the sea');
$meta = wp_get_attachment_metadata($new);
check('the metadata passes through unchanged', Honeill_MDM::fingerprint_upload($meta, $new), $meta);
check('an upload is sized and hashed at once', array((int) get_post_meta($new, '_honeill_mdm_filesize', true), get_post_meta($new, '_honeill_mdm_sha256', true), get_post_meta($new, '_honeill_mdm_original_size', true)), array($bytes, $sha, '0'));
check('so the next copy of it finds both', Honeill_MDM::find_duplicates($bytes, $sha), array($old, $new));

$scaled = make_attachment('2024/05/panorama-scaled.jpg', 'a panorama, scaled down', array(), 'panorama.jpg');
Honeill_MDM::fingerprint_upload(wp_get_attachment_metadata($scaled), $scaled);
list($pbytes, $psha) = $about(dirname($file($scaled)) . '/panorama.jpg');
check('a scaled-down upload keeps its original\'s fingerprint', array((int) get_post_meta($scaled, '_honeill_mdm_original_size', true), get_post_meta($scaled, '_honeill_mdm_original_sha256', true)), array($pbytes, $psha));

// One of a kind until now: a scan marked it unique without hashing it.
$lonely = make_attachment('2024/05/lonely.jpg', 'a lonely lighthouse');
update_post_meta($lonely, '_honeill_mdm_filesize', filesize($file($lonely)));
update_post_meta($lonely, '_honeill_mdm_sha256', '');
update_post_meta($lonely, '_honeill_mdm_original_size', 0);
$twin = make_attachment('2024/05/lonely-again.jpg', 'a lonely lighthouse');
Honeill_MDM::fingerprint_upload(wp_get_attachment_metadata($twin), $twin);
check('an image that was one of a kind is hashed when its twin arrives, so they show as a group', get_post_meta($lonely, '_honeill_mdm_sha256', true), get_post_meta($twin, '_honeill_mdm_sha256', true));

wp_trash_post($old);
check('an image in the bin or in quarantine is not offered', Honeill_MDM::find_duplicates($bytes, $sha), array($new));
file_put_contents($file($new), 'changed since');
delete_post_meta($new, '_honeill_mdm_sha256');
check('a file that changed since it was sized is not taken for the old one', Honeill_MDM::find_duplicates($bytes, $sha), array());

foreach (array('find_duplicates' => array('int $bytes', 'string $sha256'), 'fingerprint_step' => array('float $seconds = 5.0')) as $name => $params) {
    $method = new ReflectionMethod('Honeill_MDM', $name);
    check("{$name}() is public and static, with the same parameters (Public API)", array($method->isPublic(), $method->isStatic(), array_map(static function ($p) { return $p->getType() . ' $' . $p->getName() . ($p->isOptional() ? ' = ' . var_export($p->getDefaultValue(), true) : ''); }, $method->getParameters())), array(true, true, $params));
}

echo $failures ? "\n{$failures} fingerprint check(s) failed.\n" : "\nAll fingerprint checks passed.\n";
exit($failures ? 1 : 0);
