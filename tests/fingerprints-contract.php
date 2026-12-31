<?php
/**
 * The contract between the two plugins that share the fingerprint table (HONeill Media Duplicate Manager and
 * HONeill Media Duplicate Guard): the same images must give the same rows, column for column. This file and
 * tests/fixtures/fingerprints/ are the same in both plugins apart from the class name below; a change that
 * makes this fail changes what a column means, which is never allowed (a new method gets a new column).
 * Run: php tests/fingerprints-contract.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';

$class = 'Honeill_MDM_Fingerprints';

if (!function_exists('wp_attachment_is_image')) {
    function wp_attachment_is_image($id) { return get_post_type($id) === 'attachment'; }
}
if (!function_exists('path_join')) {
    function path_join($base, $path) { return rtrim($base, '/') . '/' . ltrim($path, '/'); }
}

$fixtures = __DIR__ . '/fixtures/fingerprints';
$expected = json_decode((string) file_get_contents($fixtures . '/expected.json'), true);
$wpdb->prefix = 'WP_'; // capitals, and a server that answers in lower case: the table counts as made all the same
check('the table is made', $class::install(), true);
$got = array();
foreach (array('photo.png', 'logo.png', 'wide.png') as $name) {
    copy($fixtures . '/' . $name, $uploads . '/2024/05/' . $name);
    $wpdb->insert('wp_posts', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => $name));
    $id = (int) $wpdb->insert_id;
    update_post_meta($id, '_wp_attached_file', '2024/05/' . $name);
    $class::on_upload(array('sizes' => array()), $id);
    $row = (array) $class::row($id);
    $got[$name] = array_intersect_key($row, array_flip(array('file_size', 'sha256', 'original_size', 'original_sha256', 'visual_hash', 'visual_info', 'visual_skipped')));
}
if (in_array('--write', $argv, true)) {
    file_put_contents($fixtures . '/expected.json', json_encode($got, JSON_PRETTY_PRINT) . "\n");
    echo "Wrote the expected rows.\n";
    exit(0);
}
foreach ($expected as $name => $columns) {
    check("{$name} gives the agreed row", $got[$name] ?? null, $columns);
}
$reason = '';
check('an image that makes PHP throw is skipped, and never ends the upload it came with', array($class::fingerprint_file("a\0b.jpg", $reason), $reason), array(null, 'corrupt'));
check('the table has the agreed columns', array_keys((array) $class::row($id)), array('attachment_id', 'file_size', 'sha256', 'original_size', 'original_sha256', 'visual_hash', 'visual_info', 'visual_skipped', 'stat', 'updated'));

echo $failures ? "\n{$failures} fingerprint contract check(s) failed.\n" : "\nAll fingerprint contract checks passed.\n";
exit($failures ? 1 : 0);
