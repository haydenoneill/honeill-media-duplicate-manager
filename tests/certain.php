<?php
/**
 * Checks for the rule behind 1.3.4: when the plugin can't be certain, the image stays, and nothing that a person
 * wrote is changed. Each part does what somebody, or bad luck, could do to a merge, an undo or a clean-up, with real
 * files and SQLite for the database (harness.php). Run: php tests/certain.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';

$wpdb->db->exec("ALTER TABLE wp_posts ADD post_date_gmt TEXT DEFAULT '2024-05-01 00:00:00'");
call('install_log');
Honeill_MDM_Fingerprints::install();
update_option('honeill_mdm_fingerprints_moved', array('done' => time()));
update_option('honeill_mdm_delete_mode', 'delete');

/** Merge a copy that only $use mentions: is the copy kept, and is what mentions it as it was, or as $then? */
function kept_by(callable $use, ?callable $then = null): array
{
    static $n = 0;
    list($keep, $copy) = pair('used' . ++$n);
    list($read, $was) = $use($copy, "used{$n}-copy1");
    $result = merge($keep, array($copy));
    return array($result['skipped'], stands($copy), $read() === ($then ? $then($was, $copy, $keep, $n) : $was));
}
const KEPT = array(array('stillused' => 1), true, true);
const MOVED = array(array(), false, true);
/** For kept_by(): a page, a field or a setting with this in it. {id} is the copy's number, {name} its file's name without the ending. */
function in_page(string $text): callable
{
    return static function (int $copy, string $name) use ($text): array {
        $text = strtr($text, array('{id}' => (string) $copy, '{name}' => $name));
        $page = add_page($text);
        return array(static function () use ($page) { return page($page); }, $text);
    };
}
function in_setting(string $name, callable $value): callable
{
    return static function (int $copy, string $file) use ($name, $value): array {
        $was = $value($copy, $file);
        setting($name, $was);
        return array(static function () use ($name) { return stored($name); }, $was);
    };
}

// --- a. Undo takes back an alt text, caption or description only while it is what the merge wrote -----------------
list($keep, $copy) = pair('alt');
update_post_meta($copy, '_wp_attachment_image_alt', wp_slash('A path: C:\\pictures "one"'));
$wpdb->update('wp_posts', array('post_excerpt' => 'The caption', 'post_content' => 'The description'), array('ID' => $copy));
$took = static function () use ($keep): array { return array(get_post_meta($keep, '_wp_attachment_image_alt', true), get_post($keep)->post_excerpt, get_post($keep)->post_content); };
merge($keep, array($copy));
check('a: the kept image takes over what it has none of, to the letter', $took(), array('A path: C:\\pictures "one"', 'The caption', 'The description'));
$result = call('undo_entry', newest());
check('a: undo takes it off again', array($took(), $result['type'], stands($copy)), array(array('', '', ''), 'success', true));
merge($keep, array($copy));
update_post_meta($keep, '_wp_attachment_image_alt', 'Written by a person');
$wpdb->update('wp_posts', array('post_excerpt' => 'So is this'), array('ID' => $keep));
$result = call('undo_entry', newest());
check('a: but what somebody has written there since stays, and undo says so', array($took(), $result['type'], strpos($result['text'], '2 places have been changed since') !== false, array_count_values(array_column(part_rows(newest()), 'state'))['edited']), array(array('Written by a person', 'So is this', ''), 'warning', true, 2));
delete_post_meta($keep, '_wp_attachment_image_alt');
$older = call('open_entry', 'merge', $keep, 'alt.jpg');
prop('entry', $older);
call('note_other', 'alt', $keep, 'From an earlier version \\ path', array());
prop('entry', 0);
update_post_meta($keep, '_wp_attachment_image_alt', 'From an earlier version \\ path'); // which takes the backslash off, as that version's merge did
check('a: an entry from before 1.3.4 has no hash, so its own note of the text decides', array(call('undo_entry', $older)['type'], get_post_meta($keep, '_wp_attachment_image_alt', true)), array('success', ''));

$wpdb->db->exec('CREATE TABLE wp_yoast_indexable (id INTEGER PRIMARY KEY, open_graph_image TEXT, open_graph_image_id TEXT, open_graph_image_meta TEXT, twitter_image TEXT, twitter_image_id TEXT)');
list($keep, $copy) = pair('social');
foreach (array(1, 2) as $row) {
    $wpdb->insert('wp_yoast_indexable', array('id' => $row, 'open_graph_image' => UPLOADS . '2024/05/social-copy1.jpg', 'open_graph_image_id' => $copy, 'open_graph_image_meta' => '{}'));
}
$social = static function () use ($wpdb): array { return $wpdb->get_col('SELECT open_graph_image_id FROM wp_yoast_indexable ORDER BY id'); };
merge($keep, array($copy));
$moved = $social();
$wpdb->update('wp_yoast_indexable', array('open_graph_image' => 'https://example.test/chosen.jpg', 'open_graph_image_id' => '77'), array('id' => 2));
call('undo_entry', newest());
check('a: a page\'s social image, as Yoast keeps it, goes back too, unless another has been chosen since', array($moved, $social()), array(array((string) $keep, (string) $keep), array((string) $copy, '77')));
$wpdb->db->exec('DROP TABLE wp_yoast_indexable');

// --- b. The kept image has gone: undo still works, and the copy isn't deleted for good by itself -------------------
foreach (array('deleted for good' => static function (int $id): void { wp_delete_attachment($id, true); }, 'put in the bin' => 'wp_trash_post', 'left without its file' => static function (int $id): void { unlink(get_attached_file($id)); }) as $how => $lose) {
    $name = 'gone' . strlen($how);
    list($keep, $copy) = pair($name);
    $page = add_page('<img class="wp-image-' . $copy . '" src="' . UPLOADS . '2024/05/' . $name . '-copy1.jpg">');
    $was = page($page);
    merge($keep, array($copy));
    $entry = newest();
    $dated = call('quarantine_totals')['next'];
    $lose($keep);
    check("b: with the kept image {$how} there is no date for the next deletion, as this copy isn't deleted by itself", array($dated > time(), call('quarantine_totals')['next']), array(true, 0));
    age_entry($entry, 40 * DAY_IN_SECONDS, true);
    $expired = call('purge_entries', 'expired', microtime(true) + 5);
    $all = call('purge_entries', 'all', microtime(true) + 5);
    $ticked = call('purge_entries', (string) $entry, microtime(true) + 5, true);
    check("b: with the kept image {$how}, the daily job, \"delete everything\" and a ticked entry all leave the copy, and count it", array($expired['closed'], $expired['kept'], $all['closed'], $all['kept'], $ticked['closed'], $ticked['kept'], count(call('held_parts_of', $copy))), array(0, 1, 0, 1, 0, 1, 1));
    check('b: the log and the message say why, and it isn\'t called late', array(strpos(call('log_state_text', entry_row($entry)), 'no longer exists') !== false, strpos(call('purge_message', $all)['text'], 'may be the last of it') !== false, call('quarantine_totals')['overdue']), array(true, true, 0));
    $result = call('undo_entry', $entry);
    check("b: undo brings back the copy, its files and the page (kept image {$how}), and says that the other has gone", array($result['done'], strpos($result['text'], 'The image that was kept no longer exists.') !== false, stands($copy), page($page) === $was), array(true, true, true, true));
}
list($keep, $copy) = pair('single');
merge($keep, array($copy));
wp_delete_attachment($keep, true);
age_entry(newest(), 120);
check('b: asked for by itself, it is deleted for good', array(call('purge_entries', (string) newest(), microtime(true) + 5)['closed'], get_post($copy)), array(1, null));
list($first, $second, $third) = pair('chain', 2);
merge($second, array($third));
$entry = newest();
merge($first, array($second));
age_entry($entry, 40 * DAY_IN_SECONDS, true);
check('b: an image that was itself merged into another hasn\'t gone: the older clean-up ends as usual', array(call('purge_entries', 'expired', microtime(true) + 5)['closed'], stands($first)), array(1, true));

// --- c. The kept image goes, or changes, while a merge is under way --------------------------------------------------
/** Two groups in one batch, with a page that shows both, stopped just before the copies go. */
function stopped_run(string $phase): array
{
    static $n = 0;
    ++$n;
    $wpdb = $GLOBALS['wpdb'];
    $wpdb->db->exec('DELETE FROM wp_honeill_media_fingerprints');
    list($a, $a1, $a2) = pair("one{$n}", 2);
    list($b, $b1) = pair("two{$n}");
    $text = '<!-- wp:gallery {"ids":[' . "{$a1},{$b1}, {$a2}, {$b1}" . ']} --><img src="' . UPLOADS . "2024/05/one{$n}-copy1.jpg\"><img src=\"" . UPLOADS . "2024/05/two{$n}-copy1.jpg\"><!-- /wp:gallery -->";
    $page = add_page($text);
    $row = field($page, '_thumbnail_id', (string) $a1);
    foreach (array($a, $b) as $used) { // so that these are the ones kept
        add_page('<img class="wp-image-' . $used . '">');
    }
    prop('usage_memo', array());
    prop('run', 'run-' . $n);
    $state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null);
    for ($i = 0; $i < 3000 && ($state['batch']['phase'] ?? '') !== $phase; $i++) {
        call_ref('merge_all_step', $state, microtime(true));
    }
    return compact('a', 'a1', 'a2', 'b', 'b1', 'page', 'text', 'row', 'state');
}
function finish_run(array &$state): array
{
    $skipped = array();
    $done = 0;
    for ($i = 0; $i < 3000; $i++) {
        $step = call_ref('merge_all_step', $state, microtime(true));
        $done += $step['result']['done'];
        foreach ($step['result']['skipped'] as $reason => $x) {
            $skipped[$reason] = ($skipped[$reason] ?? 0) + $x;
        }
        if ($step['finished']) {
            break;
        }
    }
    prop('run', '');
    return array($done, $skipped);
}
foreach (array('repoint', 'check', 'finish') as $phase) {
    foreach (array('record' => static function (int $id): void { wp_delete_attachment($id, true); }, 'file' => static function (int $id): void { unlink(get_attached_file($id)); }) as $what => $lose) {
        $s = stopped_run($phase);
        $lose($s['a']);
        list(, $skipped) = finish_run($s['state']);
        check("c: the kept image's {$what} goes just before the \"{$phase}\" phase: its copies stay, and every reference is back where it was", array(stands($s['a1']), stands($s['a2']), raw_field($s['row']), strpos(page($s['page']), "[{$s['a1']},") !== false, strpos(page($s['page']), ", {$s['a2']}, ") !== false, $skipped['nomaster'] ?? 0), array(true, true, (string) $s['a1'], true, true, 2));
    }
}
$s = stopped_run('finish');
call_ref('merge_finish', $s['state']['batch']['groups'][array_keys($s['state']['batch']['groups'])[0]], $s['state']['batch']['left'], microtime(true));
wp_delete_attachment($s['a'], true);
list(, $skipped) = finish_run($s['state']);
check('c: after one of two copies has gone, both are back', array(stands($s['a1']), stands($s['a2']), raw_field($s['row']), $skipped['nomaster'] ?? 0), array(true, true, (string) $s['a1'], 2));
$s = stopped_run('finish');
file_put_contents(get_attached_file($s['a']), 'a different picture altogether');
list(, $skipped) = finish_run($s['state']);
check('c: nor does a copy go when the kept image has been replaced by another picture since they were compared', array(stands($s['a1']), stands($s['a2']), raw_field($s['row']), $skipped['changed'] ?? 0), array(true, true, (string) $s['a1'], 2));

// What people save while a clean-up is at work: each image is asked about again right before it goes.
function saved(string $content, array $fields = array()): int
{
    global $wpdb;
    $page = add_page($content);
    foreach ($fields as $name => $value) {
        field($page, $name, $value);
    }
    $wpdb->update('wp_posts', array('post_modified_gmt' => gmdate('Y-m-d H:i:s')), array('ID' => $page));
    prop('fresh', array('counts' => array(), 'where' => array(), 'again' => 0.0)); // as if a moment had gone by
    return $page;
}
$s = stopped_run('finish');
saved('<img class="wp-image-' . $s['a2'] . '">');
saved('a page', array('_thumbnail_id' => (string) $s['b1']));
list(, $skipped) = finish_run($s['state']);
$s2 = stopped_run('finish');
add_page('<img class="wp-image-' . $s2['a1'] . '">'); // as an import adds it, with a date of its own
prop('fresh', array('counts' => array(), 'where' => array(), 'again' => 0.0));
finish_run($s2['state']);
check('c: also a page that says it was saved long ago', array(stands($s2['a1']), stands($s2['a2'])), array(true, false));
check('c: a copy that a page, or a field of one, started to show after its batch was checked stays, and the others go', array(stands($s['a1']), stands($s['a2']), stands($s['b1']), $skipped['stillused'] ?? 0), array(false, true, true, 2));
list($keep, $first, $second) = pair('meanwhile', 2);
$GLOBALS['stub']['meanwhile'] = static function (int $id) use ($first, $second): void { $id === $first ? saved('[gallery ids="' . $second . '"]') : null; };
$merged = merge($keep, array($first, $second));
check('c: in a merge by hand too, from one copy to the next', array($merged['done'], stands($first), stands($second), $merged['skipped']['stillused'] ?? 0), array(1, false, true, 1));
$idle = array(make_attachment('2024/05/idle-1.jpg', 'IDLE 1'), make_attachment('2024/05/idle-2.jpg', 'IDLE 2'));
foreach ($idle as $id) {
    update_post_meta($id, '_honeill_mdm_usage', '0');
}
$GLOBALS['stub']['meanwhile'] = static function (int $id) use ($idle): void { $id === $idle[0] ? saved('<img class="wp-image-' . $idle[1] . '">') : null; };
$gone = call('delete_unused', $idle);
check('c: and among images that nothing used a moment ago', array($gone['deleted'], $gone['kept'], stands($idle[1])), array(array($idle[0]), 1, true));
unset($GLOBALS['stub']['meanwhile']);
$look = static function (array $check, float $again) use ($idle): int {
    prop('fresh', array('counts' => array($idle[1] => 0), 'where' => array(), 'again' => microtime(true) + $again));
    return call_ref('uses_now', $check, $idle[1]);
};
$check = call('new_usage_pass', array($idle[1]), true);
$soon = $look($check, 60);
$later = $look($check, -1);
$old = $look(array('counts' => array($idle[1] => 0), 'where' => array()), -1); // a run that 1.3.4 left part-way
$wpdb->fail_reads_of = 'post_modified_gmt';
$check['since'] = '9999-01-01 00:00:00';
$unread = $look($check, -1);
$wpdb->fail_reads_of = '';
check('c: it isn\'t asked again too soon, or without knowing since when; and what can\'t be read counts as a use', array($soon, $later, $old, $unread), array(0, 1, 0, 1));

$s = stopped_run('finish');
list($done, $skipped) = finish_run($s['state']);
check('c: with nothing in the way they all go', array($done, $skipped, stands($s['a1']), page($s['page'])), array(3, array(), false, strtr($s['text'], array("{$s['a1']},{$s['b1']}, {$s['a2']}, {$s['b1']}" => "{$s['a']},{$s['b']}, {$s['a']}, {$s['b']}", '-copy1.jpg' => '.jpg'))));

// --- d. Undo gives file details back byte for byte, damaged ones and ones stored twice too ---------------------------
list($keep, $copy) = pair('damaged');
$damaged = 'a:2:{s:5:"width";i:1200;s:4:"file";s:99:"2024/05/damaged-copy1.jpg";}';
$wpdb->update('wp_postmeta', array('meta_value' => $damaged), array('post_id' => $copy, 'meta_key' => '_wp_attachment_metadata'));
field($copy, '_wp_attached_file', '2024/05/damaged-copy1.jpg');
$rows = static function () use ($copy, $wpdb): array { return array_map(static function ($r) { return $r->meta_key . '=' . $r->meta_value; }, $wpdb->get_results("SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = {$copy} AND meta_key LIKE '_wp_attach%' ORDER BY meta_key, meta_value")); };
$was = $rows();
merge($keep, array($copy));
$gone = $rows();
call('undo_entry', newest());
check('d: damaged details, and a detail stored twice, come back exactly as they were', array($gone, $rows()), array(array(), $was));

// --- e. A list changes only where the copy is in it, and then only that number ---------------------------------------
$swap = static function (string $was, int $copy, int $keep): string { return str_replace((string) $copy, (string) $keep, $was); };
foreach (array('[gallery columns="2" ids="7,7, 9 ,7" link="file"] [gallery ids=\'{id}, 9,9\']', '[gallery include={id} exclude="9, {id}"]', '<!-- wp:gallery {"ids":[9, 9,{id},9]} --><!-- /wp:gallery --><!-- wp:gallery {"ids":[7,7]} --><!-- /wp:gallery -->') as $text) {
    check('e: order, spaces, repeats and quotes stay: ' . $text, kept_by(in_page($text), $swap), MOVED);
}
list($keep, $copy) = pair('list');
$product = add_page('a product');
$row = field($product, '_product_image_gallery', "9,{$copy},9,{$keep}");
$other = add_page('[gallery ids="7,7,9"]');
merge($keep, array($copy));
check('e: so does a product\'s gallery, and a gallery without the copy is left alone', array(raw_field($row), page($other)), array("9,{$keep},9,{$keep}", '[gallery ids="7,7,9"]'));

// --- f. Every way of writing an address: moved where that is exact, else the copy stays ------------------------------
$moves = array(
    'with a query string' => array('<img src="https://example.test/wp-content/uploads/2024/05/{name}.jpg?w=300&amp;h=200">', null),
    'without a scheme, in CSS' => array('<div style="background:url(//example.test/wp-content/uploads/2024/05/{name}.jpg)">', null),
    'without a host, in a srcset' => array('<img srcset="/wp-content/uploads/2024/05/{name}-300x200.jpg 300w,/wp-content/uploads/2024/05/{name}.jpg 1200w">', null),
    'escaped, without a host' => array('{"image":"\/wp-content\/uploads\/2024\/05\/{name}.jpg","n":1.50}', null),
    'inside another address, in capitals' => array('<a href="https://share.test/?u=https%3A%2F%2Fexample.test%2Fwp-content%2Fuploads%2F2024%2F05%2F{name}.jpg&amp;t=1">', null),
    'inside another address, in small letters' => array('<a href="https://share.test/?u=https%3a%2f%2fexample.test%2fwp-content%2fuploads%2f2024%2f05%2f{name}.jpg">', null),
    'a size its details don\'t list' => array('<img src="https://example.test/wp-content/uploads/2024/05/{name}-640x480.jpg">', '{keep}.jpg'),
);
foreach ($moves as $how => list($text, $size)) {
    check("f: an address {$how} moves", kept_by(in_page($text), static function (string $was, int $copy, int $keep, int $n) use ($size): string { return $size ? str_replace("used{$n}-copy1-640x480.jpg", "used{$n}.jpg", $was) : str_replace("used{$n}-copy1", "used{$n}", $was); }), MOVED);
}
foreach (array(
    'on another host' => '<img src="https://staging.example.net/wp-content/uploads/2024/05/{name}.jpg">',
    'on another host, in a size not listed' => '<img src="https://staging.example.net/wp-content/uploads/2024/05/{name}-640x480.jpg">',
    'with "www." in front' => '<img src="https://www.example.test/wp-content/uploads/2024/05/{name}.jpg">',
    'encoded twice' => '<a href="https://a.test/?u=https%253A%252F%252Fexample.test%252Fwp-content%252Fuploads%252F2024%252F05%252F{name}.jpg">',
    'encoded, in a size not listed' => '<a href="https://a.test/?u=https%3A%2F%2Fexample.test%2Fwp-content%2Fuploads%2F2024%2F05%2F{name}-640x480.jpg">',
    'without a host, encoded' => '<a href="/go?to=%2Fwp-content%2Fuploads%2F2024%2F05%2F{name}.jpg">',
    'through an image service' => '<img src="https://i0.wp.com/example.test/wp-content/uploads/2024/05/{name}.jpg?resize=300">',
    'of the WebP copy beside it' => '<img src="https://example.test/wp-content/uploads/2024/05/{name}.jpg.webp">',
    'as a path on the server' => 'readfile /var/www/html/wp-content/uploads/2024/05/{name}.jpg',
    'as a path on a Windows server' => 'C:\\\\inetpub\\\\wp-content\\\\uploads\\\\2024\\\\05\\\\{name}.jpg',
    'in capitals' => '<img src="https://example.test/wp-content/uploads/2024/05/{name}.JPG">',
    'in WPBakery\'s raw HTML' => null,
) as $how => $text) {
    $use = $text !== null ? in_page($text) : static function (int $copy, string $name): array {
        $text = '[vc_raw_html]' . base64_encode(rawurlencode('<img src="' . UPLOADS . '2024/05/' . $name . '.jpg">')) . '[/vc_raw_html]';
        $page = add_page($text);
        return array(static function () use ($page) { return page($page); }, $text);
    };
    check("f: an address {$how} keeps the copy, and stays as it is", kept_by($use), KEPT);
}
list($keep, $copy) = pair('edited');
update_post_meta($copy, '_wp_attachment_backup_sizes', array('full-orig' => array('file' => 'before-the-edit.jpg')));
file_put_contents($uploads . '/2024/05/before-the-edit.jpg', 'as it was uploaded');
$page = add_page('<img src="' . UPLOADS . '2024/05/before-the-edit.jpg">');
check('f: a link to what an image was called before it was edited keeps it', array(merge($keep, array($copy))['skipped'], stands($copy), is_file($uploads . '/2024/05/before-the-edit.jpg')), array(array('stillused' => 1), true, true));
foreach (array('mon café (1)' => array('mon%20caf%C3%A9%20(1)', 'mon%20caf%c3%a9%20%281%29', 'mon café (1)', 'mon caf&eacute; (1)'), 'фото' => array('%D1%84%D0%BE%D1%82%D0%BE')) as $name => $spellings) {
    foreach ($spellings as $spelt) {
        $GLOBALS['wpdb']->db->exec('DELETE FROM wp_honeill_media_fingerprints');
        $keep = make_attachment('2024/05/plain.jpg', 'an accent');
        $copy = make_attachment("2024/05/{$name}.jpg", 'an accent');
        fp_set($keep, array('sha256' => 'x'));
        fp_set($copy, array('sha256' => 'x'));
        $page = add_page('<img src="' . UPLOADS . "2024/05/{$spelt}.jpg\">");
        $result = merge($keep, array($copy));
        check("f: a name with a space or an accent, written {$spelt}: moved, or the copy stays", stands($copy) ? $result['skipped'] : page($page), stands($copy) ? array('stillused' => 1) : '<img src="' . UPLOADS . '2024/05/plain.jpg">');
        wp_delete_attachment($copy, true);
        wp_delete_attachment($keep, true);
    }
}
list($keep, $copy) = pair('names');
@mkdir($uploads . '/2023/01', 0777, true);
$elsewhere = make_attachment('2023/01/names-copy1.jpg', 'another picture');
$sized = make_attachment('2024/05/names-copy1-640x480.jpg', 'an import registered this');
$text = '<img src="' . UPLOADS . '2023/01/names-copy1.jpg"><img src="' . UPLOADS . '2024/05/names-copy1-640x480.jpg"><img src="' . UPLOADS . '2024/05/names-copy10.jpg">';
$page = add_page($text);
check('f: another folder\'s image, another attachment\'s own file and a longer name are not this copy', array(merge($keep, array($copy))['skipped'], stands($copy), page($page) === $text), array(array(), false, true));

// --- g. An object that can't be made: the copy stays, its value as it was, and the merge goes on ----------------------
final class Throws_When_Read
{
    public $image = 0;
    public function __wakeup() { throw new RuntimeException('made'); }
    public function __serialize(): array { return array('image' => 1); }
    public function __unserialize(array $data): void { throw new RuntimeException('made'); }
}
foreach (array(
    'a class that isn\'t there' => 'O:9:"Not_Known":1:{s:5:"image";i:{id};}',
    'one that throws' => 'O:16:"Throws_When_Read":1:{s:5:"image";i:{id};}',
    'an enum beside its number' => 'a:2:{i:0;E:11:"Suit:Hearts";s:1:"n";i:{id};}',
    'one with numbered parts, which PHP can\'t write back as it was' => 'O:11:"ArrayObject":4:{i:0;i:0;i:1;a:1:{s:5:"image";i:{id};}i:2;a:0:{}i:3;N;}',
    'damaged data' => 'a:1:{s:9:"image";s:4:"link";i:{id};}',
) as $what => $value) {
    $GLOBALS['stub']['logged'] = array();
    check("g: {$what} is a value that can't be read", kept_by(in_setting('acme_data', static function (int $copy) use ($value): string { return str_replace('{id}', (string) $copy, $value); })), KEPT);
    check('g: and the log says that a copy was kept', in_array('merge_skipped', $GLOBALS['stub']['logged'], true), true);
}
setting('acme_data', '');
$beside = static function (string $url): string { return serialize(array('logo' => $url, 'x' => new DateTimeZone('UTC'), 'n' => 1.1, 'big' => PHP_INT_MAX)); };
check('g: what is beside such an object is still moved', kept_by(in_setting('acme_more', static function (int $copy, string $name) use ($beside): string { return $beside(UPLOADS . "2024/05/{$name}.jpg"); }), static function (string $was, int $copy, int $keep, int $n) use ($beside): string { return $beside(UPLOADS . "2024/05/used{$n}.jpg"); }), MOVED);

// Asked of the functions themselves: SQLite cuts a value at its null byte.
$id = make_attachment('2024/05/cast.jpg', 'cast');
$url = UPLOADS . '2024/05/cast.jpg';
$cast = 'O:8:"stdClass":1:{s:6:"' . "\0*\0" . 'img";s:' . strlen($url) . ':"' . $url . '";}';
$left = call('stored_value_rewrite', $cast, array($url => UPLOADS . '2024/05/other.jpg'), $id, 2) === $cast;
prop('counting', true);
list($seed, $files, $hint) = call('image_target', $id, false);
prop('seed', $seed);
prop('files', $files);
prop('hint', $hint);
$counted = call('stored_value_rewrite', $cast, array(), $id, 0) !== $cast;
prop('counting', false);
prop('files', null);
check('g: nor does a plain object with a name PHP can\'t write to: it stays as it is, and counts', array($left, $counted), array(true, true));

// --- h. Records that share a file aren't copies of each other ----------------------------------------------------------
$wpdb->db->exec('DELETE FROM wp_honeill_media_fingerprints');
list($first, $german, $copy) = pair('shared', 2);
unlink(get_attached_file($german));
update_post_meta($german, '_wp_attached_file', '2024/05/shared.jpg');
$groups = array_values(call('get_exact_duplicate_groups'));
check('h: a translation\'s record on the same file isn\'t in the group, or in the space to be saved', array($groups, call('potential_savings', array($groups[0]))['count']), array(array(array($first, $copy)), 1));
check('h: and is refused when it is asked for by its ID, whichever is kept', array(merge($first, array($german))['skipped'], merge($copy, array($first, $german))['skipped'], get_post_status($first), get_post_status($german)), array(array('shared' => 1), array('shared' => 2), 'inherit', 'inherit'));
$items = array_column(call('build_group_items', array($copy, $first)), null, 'id');
$items[$copy]['usage'] = 9;
usort($items, array('Honeill_MDM', 'sort_items_by_keep_priority'));
check('h: the one that shares its file is the one suggested to keep, however little it is used', $items[0]['id'], $first);
check('h: a real copy still goes', array(merge($first, array($copy))['done'], stands($first), is_file($uploads . '/2024/05/shared.jpg')), array(1, true, true));
list($first, $second) = pair('alone');
update_post_meta($second, '_wp_attached_file', '2024/05/alone.jpg');
check('h: two records on one file are no group at all', array_filter(call('get_exact_duplicate_groups'), static function (array $ids) use ($first): bool { return in_array($first, $ids, true); }), array());

list($keep, $copy) = pair('unsaid');
$wpdb->fail_reads_of = 'GROUP BY CAST(meta_value AS BINARY)';
$result = merge($keep, array($copy));
$wpdb->fail_reads_of = '';
check('h: when the database can\'t say which records share a file, none goes', array($result['skipped'], stands($copy)), array(array('shared' => 1), true));

// Where media are translated, a gallery shows only the images in its page's language.
function pll_is_translated_post_type(string $type): bool { return $type === 'attachment' && !empty($GLOBALS['languages']); }
/** @return string|false */
function pll_get_post_language(int $id) { $GLOBALS['asked'] = ($GLOBALS['asked'] ?? 0) + 1; return $GLOBALS['languages'][$id] ?? false; }
function update_object_term_cache(array $ids, string $type): void {}
$of = static function (array $ids): array { return array_values(array_filter(call('get_exact_duplicate_groups'), static function (array $group) use ($ids): bool { return (bool) array_intersect($group, $ids); })); };
$alike = static function (array $ids): array { return array_values(array_filter(call('get_similar_groups', 10), static function (array $group) use ($ids): bool { return (bool) array_intersect($group, $ids); })); };
$ids = pair('spoken', 4);
list($english, $german, $english_copy, $german_copy, $unsaid) = $ids;
unlink(get_attached_file($german));
update_post_meta($german, '_wp_attached_file', '2024/05/spoken.jpg');
foreach ($ids as $id) {
    fp_set($id, array('visual_hash' => 'f0f0f0f0f0f0f0f0', 'visual_info' => ''));
}
check('h: with one language they are one group', array($of($ids), $alike($ids)), array(array(array($english, $english_copy, $german_copy, $unsaid)), array(array($english, $english_copy, $german_copy, $unsaid))));
$GLOBALS['languages'] = array($english => 'en', $german => 'de', $english_copy => 'en', $german_copy => 'de');
$apart = array(array($english, $english_copy), array($german, $german_copy));
check('h: with more, each language has its own, around its own record of the file, and one without a language is in none', array($of($ids), $alike($ids)), array($apart, $apart));
check('h: a copy in another language is refused when it is asked for by its ID', array(merge($english, array($german_copy))['skipped'], merge($english, array($german_copy), 'similar')['skipped'], merge($english, array($unsaid))['skipped'], stands($german_copy), stands($unsaid)), array(array('notingroup' => 1), array('notingroup' => 1), array('notingroup' => 1), true, true));
$names = array_keys(array_filter(call('get_exact_duplicate_groups'), static function (array $group) use ($ids): bool { return (bool) array_intersect($group, $ids); }));
update_option('honeill_mdm_ignored_signatures', array($names[1] => 1));
$one = $of($ids);
update_option('honeill_mdm_ignored_signatures', array('sha:' . hash('sha256', 'the spoken picture') => 1));
check('h: one language\'s group can be ignored alone, and one ignored before they were apart stays ignored', array($one, $of($ids)), array(array($apart[0]), array()));
update_option('honeill_mdm_ignored_signatures', array());
$asks = static function (): int { $GLOBALS['asked'] = 0; call('get_exact_duplicate_groups'); call('get_similar_groups', 10); return $GLOBALS['asked']; };
$before = $asks();
foreach (array('quiet', 'silent') as $name) {
    list($first, $second) = pair($name);
    update_post_meta($second, '_wp_attached_file', "2024/05/{$name}.jpg");
    foreach (array($first, $second) as $id) {
        fp_set($id, array('visual_hash' => $name === 'quiet' ? '0f0f0f0f0f0f0f0f' : 'ffff0000ffff0000', 'visual_info' => ''));
    }
}
check('h: an image that only has a record in each language costs no question about languages', array($before > 0, $asks()), array(true, $before));
check('h: a copy goes into its own language\'s record', array(merge($german, array($german_copy))['done'], merge($english, array($english_copy))['done'], stands($english), stands($german)), array(1, 1, true, true));
unset($GLOBALS['languages']);

// --- i. Imported thumbnails and disk clean-ups ask the same question as a merge -----------------------------------------
foreach (array(
    'a field that lists its number' => static function (int $id): void { field(add_page('a page'), 'slider_images', "7,{$id}"); },
    'a gallery in a field' => static function (int $id): void { field(add_page('a page'), 'text', "Look: [gallery ids=\"7,{$id}\"]"); },
    'a theme\'s setting' => static function (int $id): void { setting('theme_mods_acme', serialize(array('footer_logo' => $id))); },
) as $what => $use) {
    list($parent, $child) = imported('thumb' . strlen($what));
    $use($child);
    $result = call('run_family_task', (string) $parent, 'delete');
    check("i: an imported thumbnail that {$what} uses stays", array($result['type'], stands($child)), array('warning', true));
}
list($parent, $child) = imported('unread');
$wpdb->fail_reads_of = 'FROM wp_usermeta';
$result = call('run_family_task', (string) $parent, 'delete');
$wpdb->fail_reads_of = '';
check('i: and so does one while a table can\'t be read', array($result['type'], stands($child)), array('warning', true));
unlink(get_attached_file($parent));
check('i: nothing goes when the original\'s file is missing: these may be all that is left', array(call('run_family_task', (string) $parent, 'delete')['type'], stands($child)), array('error', true));
list($parent, $child) = imported('going');
$page = add_page('<img class="wp-image-' . $child . '" src="' . UPLOADS . '2024/05/going-150x150.jpg">');
$text = page($page);
$wpdb->after_log = static function () use ($parent): void { unlink((string) get_attached_file($parent)); };
$result = call('run_family_task', (string) $parent, 'delete');
check('i: the original goes while its thumbnails are being removed: they stay, and what was changed goes back', array($result['type'], stands($child), page($page)), array('error', true, $text));
list($parent, $child) = imported('fileless');
unlink((string) get_attached_file($child));
setting('theme_mods_acme', serialize(array('footer_logo' => $child)));
$page = add_page('<img class="wp-image-' . $child . '" src="' . UPLOADS . '2024/05/fileless.jpg">');
$text = page($page);
$result = call('run_family_task', (string) $parent, 'delete');
check('i: a record that is in use though its file was already missing stays, and undo works', array($result['type'], page($page) === $text, call('undo_entry', newest())['type'], page($page) === $text, get_post_status($child)), array('warning', false, 'success', true, 'inherit'));
file_put_contents($uploads . '/2024/05/left over (1).jpg', 'no attachment');
file_put_contents($uploads . '/2024/05/left-behind.jpg', 'no attachment');
$page = add_page('<a href="https://a.test/?u=https%3A%2F%2Fexample.test%2Fwp-content%2Fuploads%2F2024%2F05%2Fleft%20over%20%281%29.jpg">');
update_option('honeill_mdm_folders', array('stack' => array(), 'top' => array(), 'finished' => time(), 'media' => array(), 'dirs' => array('2024/05' => array('copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(2, 34)))));
for ($i = 0; $i < 20 && (call('disk_clean_run', 'orphan', microtime(true) + 5)['left'] ?? 0) > 0; $i++);
check('i: a file that is only linked in code goes nowhere, and one that nothing links to does', array(is_file($uploads . '/2024/05/left over (1).jpg'), is_file($uploads . '/2024/05/left-behind.jpg')), array(true, false));

// --- j, k, l. While a run is still working on it, nobody undoes, deletes or merges what it has in hand -------------------
$s = stopped_run('finish');
$entry = newest();
$job = array('kind' => 'merge', 'state' => 'running', 'run' => (string) entry_row($entry)->run, 'user' => 7);
update_option('honeill_mdm_job', $job);
age_entry($entry, 300);
list($keep, $copy) = pair('byhand');
$undo = call('undo_entry', $entry);
check('j: undo is refused with a sentence, and changes nothing', array($undo['done'], strpos($undo['text'], 'hasn\'t finished') !== false, entry_row($entry)->state), array(false, true, 'active'));
check('k: so is "delete for good now"', array(call('purge_entries', (string) $entry, microtime(true) + 5)['closed'], entry_row($entry)->state), array(0, 'active'));
check('l: and so is a merge by hand', array(merge($keep, array($copy))['skipped'], stands($copy), strpos(call('skip_reason_text', 'running', 1), 'hasn\'t finished') !== false), array(array('running' => 1), true, true));
check('l: or one with WP-CLI', call('cli_merge_plan')['busy'], true);
update_option('honeill_mdm_job', array('state' => 'cancelled') + $job);
setting('honeill_mdm_job_lock', time() . ':another-request');
check('j: nor while the last step of a cancelled run is still under way', call('undo_entry', $entry)['done'], false);
$wpdb->delete('wp_options', array('option_name' => 'honeill_mdm_job_lock'));
check('j: once it has ended, undo works', call('undo_entry', $entry)['done'], true);
list(, $skipped) = finish_run($s['state']);
check('j: a run whose clean-up was undone all the same leaves that group\'s copies where they are', array($skipped['undone'] ?? 0, stands($s['b1']), strpos(page($s['page']), "{$s['b1']}") !== false), array(1, true, true));
delete_option('honeill_mdm_job');
$s = stopped_run('finish');
merge($s['a1'], array($s['a']));
list(, $skipped) = finish_run($s['state']);
check('l: a group merged the other way round meanwhile: neither image goes, and the references are where they were', array(stands($s['a1']), stands($s['a']), raw_field($s['row']), strpos(page($s['page']), "[{$s['a1']},") !== false), array(true, true, (string) $s['a1'], true));

// --- m. A page saved by somebody between the merge's read and its write --------------------------------------------------
foreach (array('saved' => false, 'saved-in-latin1' => true) as $name => $wpdb->not_utf8) {
    list($keep, $copy) = pair($name);
    $page = add_page('<img class="wp-image-' . $copy . '"> Before');
    $row = field($page, '_thumbnail_id', (string) $copy);
    $wpdb->after_log = static function () use ($wpdb, $page, $copy): void { $wpdb->update('wp_posts', array('post_content' => 'Written meanwhile, <img class="wp-image-' . $copy . '">'), array('ID' => $page)); };
    $result = merge($keep, array($copy));
    check("m: what they wrote stays, and the reference in it moves ({$name})", array(page($page), raw_field($row), $result['done']), array('Written meanwhile, <img class="wp-image-' . $keep . '">', (string) $keep, 1));
    call('undo_entry', newest());
    check("m: undo puts back what they wrote, not what was there before ({$name})", array(page($page), raw_field($row)), array('Written meanwhile, <img class="wp-image-' . $copy . '">', (string) $copy));
}
$wpdb->not_utf8 = false;
$wpdb->after_log = static function () use ($wpdb, $row): void { $wpdb->update('wp_postmeta', array('meta_value' => '7'), array('meta_id' => $row)); };
prop('entry', $entry = call('open_entry', 'merge', $keep, 'x'));
$wpdb->update('wp_posts', array('post_content' => 'nothing'), array('ID' => $page));
$moved = call('replace_attachment_references', $copy, $keep);
prop('entry', 0);
check('m: a field that somebody pointed at another image meanwhile stays theirs, and isn\'t in the log', array($moved, raw_field($row), part_rows($entry)), array(0, '7', array()));

// --- n. "Delete for good" cut short -----------------------------------------------------------------------------------------
list($keep, $copy) = pair('cut');
$page = add_page('<img class="wp-image-' . $copy . '">');
merge($keep, array($copy));
$entry = newest();
$data = call('part_data', call('copy_part', $entry, $copy));
array_map('unlink', glob($uploads . '/' . $data['dir'] . '/' . $data['token'] . '/*'));
$undo = call('undo_entry', $entry);
check('n: once its files have gone undo is refused, and the page keeps the picture it has', array($undo['done'], page($page), get_post_status($copy)), array(false, '<img class="wp-image-' . $keep . '">', 'trash'));
age_entry($entry, 120);
call('purge_entries', (string) $entry, microtime(true) + 5);
check('n: the next attempt finishes the job', array(get_post($copy), call('copy_part', $entry, $copy)->state, entry_row($entry)->state), array(null, 'deleted', 'final'));
list($keep, $copy) = pair('cut2');
$page = add_page('<img class="wp-image-' . $copy . '">');
merge($keep, array($copy));
call('set_part', (int) call('copy_part', newest(), $copy)->id, 'deleted'); // as 1.3.3 left it when it was cut short: down as deleted, its record still in the bin
check('n: nor can one that is down as deleted be undone', array(call('undo_entry', newest())['done'], page($page)), array(false, '<img class="wp-image-' . $keep . '">'));


// The request dies once a copy's files have moved and before its record is in the bin.
$dies = static function (callable $clean_up): int {
    $GLOBALS['stub']['dies'] = true;
    try {
        $clean_up();
    } catch (RuntimeException $e) {
        $GLOBALS['stub']['dies'] = false;
    }
    foreach (array('entry', 'handling', 'turns') as $name) {
        prop($name, 0); // which end with the request
    }
    return newest();
};
$totals = static function (int $entry): array { $row = entry_row($entry); return array_map('intval', array($row->copies, $row->files, $row->refs, $row->bytes)); };
list($keep, $copy) = pair('dies');
$page = add_page('<img class="wp-image-' . $copy . '">');
$entry = $dies(static function () use ($keep, $copy): void { merge($keep, array($copy)); });
$half = array(get_post_status($copy), stands($copy), $totals($entry));
call('mend_cut_short');
$soon = stands($copy);
age_entry($entry, 20 * MINUTE_IN_SECONDS);
$wpdb->locked_by_other = true;
call('mend_cut_short');
$locked = stands($copy);
$wpdb->locked_by_other = false;
call('mend_cut_short');
check('n: a merge that dies half-way leaves a broken image, which goes back once nobody can be at work on it', array($half, $soon, $locked, stands($copy), page($page), entry_row($entry)->state, $totals($entry)), array(array('inherit', false, array(0, 0, 0, 0)), false, false, true, '<img class="wp-image-' . $keep . '">', 'active', array(0, 0, 1, 0)));
check('n: and the merge can still be undone', array(call('undo_entry', $entry)['done'], page($page), stands($copy)), array(true, '<img class="wp-image-' . $copy . '">', true));
$alone = make_attachment('2024/05/alone.jpg', 'the only one');
update_post_meta($alone, '_honeill_mdm_usage', '0');
$entry = $dies(static function () use ($alone): void { call('delete_unused', array($alone)); });
$half = array(entry_row($entry)->type, stands($alone));
age_entry($entry, 20 * MINUTE_IN_SECONDS);
call('purge_expired');
check('n: the daily job does the same, and an entry that has nothing left to undo goes', array($half, stands($alone), entry_row($entry)), array(array('unused', false), true, null));
list($keep, $first, $second) = pair('counts', 2);
add_page('<img class="wp-image-' . $first . '"><img class="wp-image-' . $second . '">');
merge($keep, array($first, $second));
$right = $totals(newest());
$wpdb->db->exec('UPDATE wp_honeill_mdm_cleanups SET copies = 1, files = 0, refs = 0, bytes = 3 WHERE id = ' . newest()); // as if it had died before the second was counted
age_entry(newest(), 23 * HOUR_IN_SECONDS);
call('mend_cut_short');
call('purge_expired');
$soon = $totals(newest());
age_entry(newest(), 25 * HOUR_IN_SECONDS);
call('purge_expired');
check('n: totals that were cut short are worked out again from the parts, a day later, when nobody can still be adding to them', array($right[0], $right[2], $soon, $totals(newest())), array(2, 2, array(1, 0, 0, 3), $right));

// --- o. A number in a theme's or a plugin's own settings ----------------------------------------------------------------------
foreach (array(
    'a theme\'s own image setting' => array('theme_mods_acme', static function (int $id): array { return array('custom_logo' => 7, 'footer_logo' => $id); }),
    'a plugin\'s settings, further in' => array('acme_settings', static function (int $id): array { return array('header' => array('logo_id' => (string) $id, 'n' => 3)); }),
    'another plugin\'s widget' => array('widget_acme', static function (int $id): array { return array(2 => array('title' => 'x', 'image' => $id), '_multiwidget' => 1); }),
    'a list under an image\'s name' => array('acme_slides', static function (int $id): array { return array('slides' => array(array('text' => 'x', 'src' => $id))); }),
) as $what => list($name, $value)) {
    check("o: {$what} keeps the copy, and its number isn't changed", kept_by(in_setting($name, static function (int $copy) use ($value): string { return serialize($value($copy)); })), KEPT);
    delete_option($name);
}
check('o: in JSON too', kept_by(in_setting('acme_json', static function (int $copy): string { return '{"hero":{"attachment":' . $copy . '}}'; })), KEPT);
delete_option('acme_json');
check('o: and in a page builder\'s encoded list', kept_by(in_page('[vc_row values="%5B%7B%22image%22%3A%22{id}%22%7D%5D"]')), KEPT);
check('o: and in the plain id of a slide, as Enfold writes it, but not of a form', array(kept_by(in_page("[av_slideshow][av_slide slide_type='image' id='{id}']x[/av_slide][/av_slideshow]")), kept_by(in_page('[contact-form-7 id="{id}" title="Contact"]'))), array(KEPT, MOVED));
foreach (array('full_width_image', 'size_chart_image', '_column_image_id', 'image_full_width', 'per_page_banner') as $name) {
    check("o: a field called {$name} is one for an image, whatever else its name says, and so is a value of that name inside a setting", array(
        kept_by(static function (int $copy) use ($name): array { $row = field(add_page('a page'), $name, (string) $copy); return array(static function () use ($row): string { return raw_field($row); }, (string) $copy); }),
        kept_by(in_setting('acme_names', static function (int $copy) use ($name): string { return serialize(array($name => $copy)); })),
    ), array(KEPT, KEPT));
}
delete_option('acme_names');
check('o: a number under a name that says nothing about images, or that is a measurement, doesn\'t', kept_by(in_setting('acme_counts', static function (int $copy): string { return serialize(array('visits' => $copy, 'image_width' => $copy, 'logo' => array('height' => $copy))); })), MOVED);
check('o: a list of numbers written as text counts in a block too', kept_by(in_page('<!-- wp:acme/slider {"images":"7, {id}"} /-->')), KEPT);
check('o: the name of a page builder\'s element that only begins with the number doesn\'t', kept_by(static function (int $copy): array { $was = '[{"id":"' . $copy . 'a5f1","elType":"widget","settings":{"_element_id":"' . $copy . 'e","ids":["' . $copy . 'b2","x' . $copy . '"]}}]'; $row = field(add_page('a page'), '_elementor_data', $was); return array(static function () use ($row): string { return raw_field($row); }, $was); }), MOVED);
check('o: the screen says why a copy was kept, and where to look', array(strpos(call('skip_reason_text', 'stillused', 1), 'setting that only has its number') !== false, strpos(call('skip_reason_text', 'stillused', 1), 'Diagnostics') !== false), array(true, true));

// --- An update in the middle of a run: what the version before had checked is checked again ------------------------------------
$s = stopped_run('finish');
setting('acme_late', serialize(array('logo' => $s['a1']))); // which the check, as it stands, doesn't know of
call('start_job', 'merge_all');
$job = array('batch' => $s['state']['batch'], 'last_step' => time(), 'version' => '1.3.3') + call('get_job');
update_option('honeill_mdm_job', $job);
for ($i = 0; $i < 50 && call('job_run', 5.0); $i++);
check('a run that an earlier version left in its last phase goes by this version\'s rules', array(call('get_job')['state'], stands($s['a1']), stands($s['a2']), stands($s['b1'])), array('done', true, false, false));
delete_option('honeill_mdm_job');
delete_option('acme_late');
$job = array('kind' => 'orphan', 'run' => 'x', 'total' => 1, 'cursor' => array(9, ''), 'batch' => array(array('path' => '2024/05/left over (1).jpg', 'owner' => 0)), 'pass' => array('names' => array(), 'hits' => array(), 'table' => 0, 'cursor' => 0, 'done' => true), 'index' => 0, 'entry' => array(-1, 0), 'moved' => 0, 'linked' => 0, 'failed' => 0, 'bytes' => 0, 'finished' => false);
update_option('honeill_mdm_disk_clean', $job);
call('disk_clean_run', 'orphan', microtime(true) + 5);
check('and so does a disk clean-up', is_file($uploads . '/2024/05/left over (1).jpg'), true);

// --- p. Comments, and what is kept with them ------------------------------------------------------------------------------------
list($keep, $copy) = pair('comment');
list($reviewed, $review) = pair('review');
$wpdb->insert('wp_comments', array('comment_type' => 'comment', 'comment_content' => 'Like <a href="' . UPLOADS . '2024/05/comment-copy1.jpg">this one</a>'));
$wpdb->insert('wp_commentmeta', array('comment_id' => 1, 'meta_key' => 'reviews-images', 'meta_value' => serialize(array($review))));
check('p: a picture that a comment links to stays, and so does a photo sent with a review', array(merge($keep, array($copy))['skipped'], stands($copy), merge($reviewed, array($review))['skipped'], stands($review)), array(array('stillused' => 1), true, array('stillused' => 1), true));

list($keep, $button) = pair('button');
list($shown, $leaflet) = pair('leaflet');
$asked = static function (): bool { return in_array('wp_links', array_column(call('content_tables'), 0), true); };
$none = $asked();
$wpdb->insert('wp_links', array('link_url' => 'https://example.org/', 'link_image' => UPLOADS . '2024/05/button-copy1.jpg'));
$wpdb->insert('wp_links', array('link_url' => UPLOADS . '2024/05/leaflet-copy1.jpg'));
check('p: WordPress\'s old links are only asked on a site that has any', array($none, $asked()), array(false, true));
check('p: there the image of a link stays, and so does an image that one leads to, though the screen for links is switched off', array(merge($keep, array($button))['skipped'], stands($button), merge($shown, array($leaflet))['skipped'], stands($leaflet)), array(array('stillused' => 1), true, array('stillused' => 1), true));

// --- q. Excerpts (a product's short description) and terms' descriptions, which WordPress keeps in columns of their own ----------
function excerpt(string $text, string $type = 'product'): int { global $wpdb; $wpdb->insert('wp_posts', array('post_type' => $type, 'post_title' => 'A product', 'post_excerpt' => $text)); return (int) $wpdb->insert_id; }
function described(string $text): int { global $wpdb; $wpdb->insert('wp_term_taxonomy', array('term_id' => 40, 'taxonomy' => 'product_cat', 'description' => $text)); return (int) $wpdb->insert_id; }
function excerpt_of(int $id): string { global $wpdb; return (string) $wpdb->get_var("SELECT post_excerpt FROM wp_posts WHERE ID = {$id}"); }
function description_of(int $row): string { global $wpdb; return (string) $wpdb->get_var("SELECT description FROM wp_term_taxonomy WHERE term_taxonomy_id = {$row}"); }
function in_excerpt(string $text): callable { return static function (int $copy, string $name) use ($text): array { $text = strtr($text, array('{id}' => (string) $copy, '{name}' => $name)); $id = excerpt($text); return array(static function () use ($id): string { return excerpt_of($id); }, $text); }; }
function in_description(string $text): callable { return static function (int $copy, string $name) use ($text): array { $text = strtr($text, array('{id}' => (string) $copy, '{name}' => $name)); $row = described($text); return array(static function () use ($row): string { return description_of($row); }, $text); }; }

list($keep, $copy) = pair('texts');
$image = static function (int $id, string $name): string { return "Soft. <img class=\"wp-image-{$id}\" src=\"" . UPLOADS . "2024/05/{$name}-300x200.jpg\"> 100%"; };
$short = excerpt($image($copy, 'texts-copy1'));
$edited = excerpt($image($copy, 'texts-copy1'), 'page');
$revision = excerpt($image($copy, 'texts-copy1'), 'revision');
$row = described($image($copy, 'texts-copy1'));
$texts = static function () use ($short, $edited, $revision, $row): array { return array(excerpt_of($short), excerpt_of($edited), excerpt_of($revision), description_of($row)); };
$before = $texts();
$preview = call('preview_merge', 'exact', $keep, array($copy), microtime(true) + 5);
$result = merge($keep, array($copy));
$there = $image($keep, 'texts');
check('q: a merge moves the images in excerpts and descriptions, but not in a revision\'s', array($result['done'], $result['refs'], $texts()), array(1, 3, array($there, $there, $before[2], $there)));
check('q: the preview says so beforehand', array($preview['copies'][0]['outcome'], array_column($preview['copies'][0]['changes'], 'place')), array('quarantine', array('excerpt:product', 'excerpt:page', 'description:product_cat')));
check('q: and the log says where, in words', array(call('place_text', 'excerpt:product', $short), call('place_text', 'description:product_cat', 40)), array('Excerpt or short description of "A product" (ID ' . $short . ')', 'Description of term 40'));
$wpdb->update('wp_posts', array('post_excerpt' => 'Written since'), array('ID' => $edited));
$undo = call('undo_entry', newest());
check('q: undo puts them back to the letter, but for one that somebody has rewritten', array($undo['done'], $undo['type'], $texts(), stands($copy)), array(true, 'warning', array($before[0], 'Written since', $before[2], $before[3]), true));

list($keep, $copy) = pair('own');
$own = '<a href="' . UPLOADS . '2024/05/own-copy1.jpg">Larger</a>';
$wpdb->update('wp_posts', array('post_excerpt' => $own), array('ID' => $copy));
$captions = static function () use ($keep, $copy): array { return array(excerpt_of($keep), excerpt_of($copy)); };
$result = merge($keep, array($copy));
$took = $captions();
$undo = call('undo_entry', newest());
check('q: a caption with a link to its own image is no use of it; the kept image takes it over with the link moved, and undo takes it off', array($result['done'], $took, $undo['type'], $captions()), array(1, array(str_replace('own-copy1', 'own', $own), $own), 'success', array('', $own)));

check('q: one that can\'t be moved keeps the copy', array(kept_by(in_excerpt('<img src="https://www.example.test/wp-content/uploads/2024/05/{name}.jpg">')), kept_by(in_description('<img src="https://www.example.test/wp-content/uploads/2024/05/{name}.jpg">'))), array(KEPT, KEPT));
check('q: so does an excerpt that the longer address would make too long for its column', kept_by(static function (int $copy, string $name): array { $text = str_repeat('x', 65530 - strlen(UPLOADS . "2024/05/{$name}.jpg")) . ' ' . UPLOADS . "2024/05/{$name}.jpg"; $id = excerpt($text); global $wpdb; $wpdb->update('wp_postmeta', array('meta_value' => str_replace('.jpg', '-under-a-longer-name.jpg', (string) get_post_meta($copy - 1, '_wp_attached_file', true))), array('post_id' => $copy - 1, 'meta_key' => '_wp_attached_file')); copy((string) get_attached_file($copy), (string) get_attached_file($copy - 1)); return array(static function () use ($id): string { return excerpt_of($id); }, $text); }), KEPT);
foreach (array('an excerpt' => 'excerpt', 'a description' => 'described') as $what => $use) {
    $id = make_attachment('2024/05/only-' . strlen($what) . '.jpg', 'only ' . $what);
    $use('<img src="' . UPLOADS . '2024/05/only-' . strlen($what) . '.jpg">');
    update_post_meta($id, '_honeill_mdm_usage', '0');
    check("q: an image that only {$what} shows isn't unused", array(call('delete_unused', array($id))['kept'], stands($id)), array(1, true));
    list($parent, $child) = imported('small' . strlen($what));
    $use('<img src="https://www.example.test/wp-content/uploads/2024/05/small' . strlen($what) . '-150x150.jpg">');
    check("q: nor does an imported thumbnail that {$what} shows go", array(call('run_family_task', (string) $parent, 'delete')['type'], stands($child)), array('warning', true));
    $file = 'loose-' . strlen($what) . '.jpg';
    file_put_contents("{$uploads}/2024/05/{$file}", 'no attachment');
    $use('<a href="' . UPLOADS . "2024/05/{$file}\">");
    delete_option('honeill_mdm_disk_clean');
    for ($i = 0; $i < 20 && (call('disk_clean_run', 'orphan', microtime(true) + 5)['left'] ?? 0) > 0; $i++);
    check("q: nor a file that {$what} links to", is_file("{$uploads}/2024/05/{$file}"), true);
}

// --- r. Serialised data inside other text: moving an address in it would leave its length wrong ------------------------------------
$inside = static function (string $name): string { return serialize(array('src' => UPLOADS . "2024/05/{$name}.jpg")); };
check('r: in a text of any kind it stays as it is, and keeps the copy', array(
    kept_by(in_setting('acme_text', static function (int $copy, string $name) use ($inside): string { return 'data=' . $inside($name); })),
    kept_by(in_setting('acme_text', static function (int $copy, string $name) use ($inside): string { return (string) json_encode(array('a' => $inside($name)), JSON_PRETTY_PRINT); })),
    kept_by(static function (int $copy, string $name) use ($inside): array { return in_page('<i data-x="' . htmlspecialchars($inside($name)) . '"></i>')($copy, $name); }),
    kept_by(static function (int $copy, string $name) use ($inside): array { return in_page('<!-- wp:acme/box {"data":"' . str_replace('"', '\\u0022', $inside($name)) . '"} /-->')($copy, $name); }),
    kept_by(static function (int $copy, string $name) use ($inside): array { return in_page('<a href="/?data=' . rawurlencode($inside($name)) . '">')($copy, $name); }),
), array(KEPT, KEPT, KEPT, KEPT, KEPT));
delete_option('acme_text');

// --- s. What only looks like one of the copy's addresses, or like a gallery of images -------------------------------------------------
foreach (array(
    'a file with a longer name' => '<a href="' . UPLOADS . '2024/05/{name}.jpg.zip">',
    'the same without a host' => '<a href="/wp-content/uploads/2024/05/{name}.jpg.tar.gz">',
    'a size\'s, that the details don\'t list' => '<a href="' . UPLOADS . '2024/05/{name}-120x80.jpg.zip">',
    'a page in a web archive' => '<a href="https://web.archive.org/web/2019/' . UPLOADS . '2024/05/{name}.jpg">',
    'a size in a web archive' => '<a href="https://web.archive.org/web/2019/' . UPLOADS . '2024/05/{name}-120x80.jpg">',
    'a share link to a web archive' => '<a href="https://a.test/?u=https%3A%2F%2Fweb.archive.org%2Fweb%2F2019%2Fhttps%3A%2F%2Fexample.test%2Fwp-content%2Fuploads%2F2024%2F05%2F{name}.jpg">',
    'another plugin\'s shortcode' => '[gallery-products ids="7,{id}"]',
) as $what => $text) {
    check("s: {$what} isn't changed, and keeps the copy", kept_by(in_page($text)), KEPT);
}
check('s: the end of a sentence is no longer name', kept_by(in_page('See ' . UPLOADS . '2024/05/{name}.jpg. Then'), static function (string $was, int $copy, int $keep, int $n): string { return str_replace("used{$n}-copy1", "used{$n}", $was); }), MOVED);

// --- t. One at a time: nobody undoes, deletes or merges while something else is at work, whoever started it ----------------------------
list($keep, $copy) = pair('turn');
$page = add_page('<img class="wp-image-' . $copy . '">');
merge($keep, array($copy));
$entry = newest();
age_entry($entry, 300);
list($keep2, $copy2) = pair('turn2');
$wpdb->locked_by_other = true;
$undo = call('undo_entry', $entry);
$state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null);
$step = call_ref('merge_all_in_turn', $state, microtime(true) + 5);
check('t: while another request has the turn, undo changes nothing and says why', array($undo['done'], strpos($undo['text'], 'at work') !== false, page($page), get_post_status($copy)), array(false, true, '<img class="wp-image-' . $keep . '">', 'trash'));
check('t: "delete for good now" leaves the clean-up alone', array(call('purge_entries', (string) $entry, microtime(true) + 5)['closed'], entry_row($entry)->state, call('part_data', call('copy_part', $entry, $copy)) !== array()), array(0, 'active', true));
check('t: a merge by hand takes nothing, and a run tries again with its next step', array(merge($keep2, array($copy2))['skipped'], stands($copy2), $step['finished'], $step['result']['groups'], $state['batch']), array(array('running' => 1), true, false, 0, null));
$unused = make_attachment('2024/05/turn-unused.jpg', 'nobody shows it');
update_post_meta($unused, '_honeill_mdm_usage', '0');
list($parent, $child) = imported('turnthumb');
file_put_contents("{$uploads}/2024/05/turn-loose.jpg", 'no attachment');
delete_option('honeill_mdm_disk_clean');
$family = call('run_family_task', (string) $parent, 'delete');
$disk = call('disk_clean_run', 'orphan', microtime(true) + 5);
check('t: nor do unused media, imported thumbnails or loose files go', array(call('delete_unused', array($unused))['failed'], stands($unused), $family['type'], stands($child), $disk['left'] > 0, is_file("{$uploads}/2024/05/turn-loose.jpg")), array(1, true, 'error', true, true, true));
$wpdb->locked_by_other = false;
check('t: the disk clean-up carries on where it was', array(call('disk_clean_run', 'orphan', microtime(true) + 5)['left'], is_file("{$uploads}/2024/05/turn-loose.jpg")), array(0, false));
check('t: when that has ended, or died, it all works', array(call('undo_entry', $entry)['done'], page($page), merge($keep2, array($copy2))['done']), array(true, '<img class="wp-image-' . $copy . '">', 1));
list($keep, $copy) = pair('late');
$wpdb->after_log = static function () use ($wpdb): void { $wpdb->update('wp_honeill_mdm_cleanups', array('state' => 'undone'), array('id' => newest())); };
$result = merge($keep, array($copy));
check('t: a clean-up that is undone just after a copy was marked to go doesn\'t take it', array($result['done'], $result['skipped'], stands($copy), call('copy_part', newest(), $copy)), array(0, array('undone' => 1), true, null));

// --- u. The search for one image reads what it finds a little at a time -------------------------------------------------------------------
$id = make_attachment('2024/05/image-3.jpg', 'a pasted picture');
for ($i = 0; $i < 230; $i++) {
    add_page("An image, number {$i}");
}
$wpdb->queries = array();
call('replace_attachment_references', $id, 0, true);
$whole = array_filter($wpdb->queries, static function (string $sql): bool { return preg_match('/SELECT [^()]*(?:post_content|row_value)/', $sql) === 1; });
$most = array_map(static function (string $sql): int { return preg_match('/ IN \(([\d,]+)\)$/', $sql, $m) ? substr_count($m[1], ',') + 1 : PHP_INT_MAX; }, $whole);
$wpdb->queries = null;
check('u: however common its name is, never more than a hundred texts at once', array(count($whole) > 2, max($most) <= 100), array(true, true));

// --- v. A gallery that names no images shows those attached to its post --------------------------------------------------------------------
$attached = static function (string $shortcode, bool $elsewhere = false): callable {
    return static function (int $copy) use ($shortcode, $elsewhere): array {
        global $wpdb;
        $page = add_page($elsewhere ? 'Their own page' : $shortcode);
        $wpdb->update('wp_posts', array('post_parent' => $page), array('ID' => $copy));
        $shows = $elsewhere ? add_page(sprintf($shortcode, $page)) : $page;
        $was = page($shows);
        return array(static function () use ($shows): string { return page($shows); }, $was);
    };
};
check('v: the copy stays while one does, on its own page or by the page\'s number', array(kept_by($attached('[gallery columns="2" exclude="7"]')), kept_by($attached('See [gallery id="%d" link=\'file\']', true))), array(KEPT, KEPT));
check('v: but not for one that names its images, or for no gallery at all', array(kept_by($attached('[gallery ids="7,8"]')), kept_by($attached('The word gallery'))), array(MOVED, MOVED));

// --- w. With ACF running, the kinds of field that may hold an image (last: ACF can't be switched off again) --------------------------------
if (!function_exists('acf_get_field')) {
    function acf_get_field($key) { $kinds = array('field_photos' => 'photo_gallery', 'field_icon' => 'icon_picker', 'field_text' => 'text', 'field_rows' => 'repeater'); return isset($kinds[$key]) ? array('type' => $kinds[$key]) : false; }
}
$acf = static function (string $name, string $key, callable $value): callable {
    return static function (int $copy) use ($name, $key, $value): array {
        $page = add_page('a page');
        $was = $value($copy);
        $row = field($page, $name, $was);
        field($page, '_' . $name, $key);
        return array(static function () use ($row): string { return raw_field($row); }, $was);
    };
};
$alone = static function (int $copy): string { return (string) $copy; };
check('w: one that another plugin adds, an icon from the library and one that ACF no longer knows keep the copy', array(
    kept_by($acf('holiday', 'field_photos', static function (int $copy): string { return "7,{$copy}"; })),
    kept_by($acf('symbol', 'field_icon', static function (int $copy): string { return serialize(array('type' => 'media_library', 'value' => $copy)); })),
    kept_by($acf('old', 'field_removed', $alone)),
), array(KEPT, KEPT, KEPT));
check('w: a number in a text, or how many rows there are, doesn\'t', array(kept_by($acf('photo_credit', 'field_text', $alone)), kept_by($acf('slides', 'field_rows', $alone))), array(MOVED, MOVED));

echo $failures ? "\n{$failures} check(s) of the rule failed.\n" : "\nAll checks of the rule passed.\n";
exit($failures ? 1 : 0);
