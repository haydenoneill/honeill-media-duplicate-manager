<?php
/**
 * Checks for the quarantine, the clean-up log, undo and the disk clean-up. These need real files and a
 * real database: harness.php stands in for WordPress, with SQLite for its tables, so the plugin's own SQL
 * runs as written. Run: php tests/quarantine.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';

// --- The log's tables ------------------------------------------------------------------------------------
check('nothing can be logged before the tables exist', call('open_entry', 'merge', 1, 'a.jpg'), 0);
$wpdb->prefix = 'WP_'; // capitals, and a server that answers in lower case, as one on Windows does
call('install_log');
$wpdb->prefix = 'wp_';
check('the tables are created and the version recorded', array(call('log_ready'), (bool) $wpdb->get_var("SELECT name FROM sqlite_master WHERE name = 'WP_honeill_mdm_cleanup_parts'")), array(true, true));

// --- What a rewrite replaced with what ---------------------------------------------------------------------
prop('copy', 12);
check('a changed address and class are reported, the old beside the new', call('changed_pieces', '<img class="wp-image-12" src="https://x.test/u/2024/05/photo-1.jpg">', '<img class="wp-image-10" src="https://x.test/u/2024/05/photo.jpg">', 12), array(array('wp-image-12', 'wp-image-10'), array('https://x.test/u/2024/05/photo-1.jpg', 'https://x.test/u/2024/05/photo.jpg')));
check('an ID in a block comment or a list', array(call('changed_pieces', '<!-- wp:image {"id":12,"sizeSlug":"large"} -->', '<!-- wp:image {"id":10,"sizeSlug":"large"} -->', 12), call('changed_pieces', 'ids="3,12,14"', 'ids="3,10,14"', 12)), array(array(array('12', '10')), array(array('12', '10'))));
check('a string length that moved inside serialised data is not reported', call('changed_pieces', 'a:1:{s:3:"url";s:29:"https://x.test/u/photo-1.jpg";}', 'a:1:{s:3:"url";s:27:"https://x.test/u/photo.jpg";}', 12), array(array('https://x.test/u/photo-1.jpg', 'https://x.test/u/photo.jpg')));
check('a value that changed shape shows the stretch that differs', call('changed_pieces', 'ids="10,12"', 'ids="10"', 12), array(array('10,12', '10')));
check('the summary is one line for each piece, slashes unescaped', call('summarise', '{"url":"https:\/\/x.test\/a-1.jpg","id":12}', '{"url":"https:\/\/x.test\/a.jpg","id":10}'), "https://x.test/a-1.jpg → https://x.test/a.jpg\n12 → 10");
prop('copy', 0);

// --- Packing what undo needs ---------------------------------------------------------------------------------
$binary = array('old' => "caf\xC3\xA9 \xFF\xFE\x00 " . str_repeat('lorem ipsum ', 400), 'meta' => array('sizes' => array('a' => array('file' => "it's.jpg"))));
$packed = call('pack_data', $binary);
check('packed data is plain ASCII, smaller than it was, and comes back exactly', array((bool) preg_match('/^[\x20-\x7E]+$/', $packed), strlen($packed) < strlen(serialize($binary)), call('part_data', (object) array('data' => $packed))), array(true, true, $binary));
check('damaged or empty data reads as nothing', array(call('part_data', (object) array('data' => 'zNOT-BASE64!')), call('part_data', (object) array('data' => null))), array(array(), array()));

// --- Quarantine: an attachment out, and back exactly as it was ---------------------------------------------
$keep = make_attachment('2024/05/photo.jpg', 'KEEP');
$copy = make_attachment('2024/05/photo-1.jpg', 'COPY');
$meta_before = get_post_meta($copy, '_wp_attachment_metadata', true);
$entry = call('open_entry', 'merge', $keep, 'photo.jpg');
$files = call('removable_files', $copy);
check('an attachment\'s own files are its main file and its sizes', array_map('basename', $files), array('photo-1.jpg', 'photo-1-300x200.jpg'));
$bytes = call('quarantine_attachment', $entry, $copy, $files);
$dir = call('quarantine_dir', false);
$part = part_rows($entry)[0];
$data = call('part_data', $part);
check('quarantine moves the files and reports their size', array($bytes, file_exists($uploads . '/2024/05/photo-1.jpg'), file_exists($uploads . '/2024/05/photo-1-300x200.jpg'), files_in($dir . '/' . $data['token'])), array(4 + 12, false, false, array('photo-1-300x200.jpg', 'photo-1.jpg')));
check('the folder has a name that can\'t be guessed and files that keep browsers out', array((bool) preg_match('/^honeill-mdm-quarantine-[a-z0-9]{24}$/', basename($dir)), is_file($dir . '/.htaccess'), is_file($dir . '/index.html'), (bool) preg_match('/^[a-z0-9]{20}$/', $data['token'])), array(true, true, true, true));
check('the record is in the bin with its file details off, and off WordPress\'s own emptying of the bin', array(get_post_status($copy), metadata_exists('post', $copy, '_wp_attached_file'), metadata_exists('post', $copy, '_wp_attachment_metadata'), metadata_exists('post', $copy, '_wp_trash_meta_time'), get_post_meta($copy, '_wp_trash_meta_status', true)), array('trash', false, false, false, 'inherit'));
check('the kept image is untouched', array(file_exists($uploads . '/2024/05/photo.jpg'), file_exists($uploads . '/2024/05/photo-300x200.jpg'), get_post_status($keep)), array(true, true, 'inherit'));
check('the log has the part, held, with the files in words', array($part->kind, $part->state, (int) $part->object_id, $part->place, (int) $part->bytes, $part->summary), array('attachment', 'held', $copy, '2024/05/photo-1.jpg', 16, "photo-1.jpg (0 KB)\nphoto-1-300x200.jpg (0 KB)"));

check('it can be put back', call('restore_problem', $part), '');
check('putting it back', call('restore_item', $part), '');
check('the files are home, the folder made for them is gone', array(file_get_contents($uploads . '/2024/05/photo-1.jpg'), file_exists($uploads . '/2024/05/photo-1-300x200.jpg'), is_dir($dir . '/' . $data['token'])), array('COPY', true, false));
check('the record is back in the library with its details exactly as they were', array(get_post_status($copy), get_post_meta($copy, '_wp_attached_file', true), get_post_meta($copy, '_wp_attachment_metadata', true) === $meta_before, get_post_meta($copy, '_wp_attachment_image_alt', true)), array('inherit', '2024/05/photo-1.jpg', true, 'Alt of photo-1'));
check('the part says so and holds nothing more', array(part_rows($entry)[0]->state, part_rows($entry)[0]->data), array('restored', null));

// --- A name taken while the copy was away -------------------------------------------------------------------
$entry = call('open_entry', 'unused', 0, 'photo-1.jpg');
call('quarantine_attachment', $entry, $copy, call('removable_files', $copy));
file_put_contents($uploads . '/2024/05/photo-1.jpg', 'A NEW UPLOAD');
$part = part_rows($entry)[0];
check('it can\'t go back over a new file of the same name, and nothing moves', array(call('restore_problem', $part), call('restore_item', $part), file_get_contents($uploads . '/2024/05/photo-1.jpg'), get_post_status($copy)), array('taken', 'taken', 'A NEW UPLOAD', 'trash'));
check('undo says why and changes nothing', array(call('undo_entry', $entry)['done'], entry_row($entry)->state), array(false, 'active'));
age_entry($entry, 120);
$result = call('purge_entries', (string) $entry, microtime(true) + 5);
check('deleting it for good removes the quarantined files and the record, and leaves the new file alone', array($result['closed'], $result['freed'], get_post($copy), file_get_contents($uploads . '/2024/05/photo-1.jpg'), files_in($dir), entry_row($entry)->state, part_rows($entry)[0]->state), array(1, 16, null, 'A NEW UPLOAD', array('.htaccess', 'index.html'), 'final', 'deleted'));
check('the space is counted as freed only now', (int) get_option('honeill_mdm_space_freed', 0), 16);
unlink($uploads . '/2024/05/photo-1.jpg');

// --- Failures leave everything where it was -------------------------------------------------------------------
$copy = make_attachment('2024/05/photo-2.jpg', 'COPY2');
$entry = call('open_entry', 'merge', $keep, 'photo.jpg');
$GLOBALS['stub']['trash_blocked'] = true;
check('if the record can\'t go to the bin, the files come back and the details stay on', array(call('quarantine_attachment', $entry, $copy, call('removable_files', $copy)), file_exists($uploads . '/2024/05/photo-2.jpg'), get_post_meta($copy, '_wp_attached_file', true), get_post_status($copy), part_rows($entry)), array(-1, true, '2024/05/photo-2.jpg', 'inherit', array()));
$GLOBALS['stub']['trash_blocked'] = false;
$wpdb->fail_inserts_into = 'wp_honeill_mdm_cleanup_parts';
check('if the log can\'t be written, nothing moves', array(call('quarantine_attachment', $entry, $copy, call('removable_files', $copy)), file_exists($uploads . '/2024/05/photo-2.jpg'), get_post_status($copy)), array(-1, true, 'inherit'));
$wpdb->fail_inserts_into = '';
symlink($uploads . '/2024/05/photo.jpg', $uploads . '/2024/05/link.jpg');
check('a link is too unusual to move: the copy is left alone', call('quarantine_attachment', $entry, $copy, array($uploads . '/2024/05/link.jpg')), -1);
unlink($uploads . '/2024/05/link.jpg');
check('a file outside the uploads folder is never moved', array(call('quarantine_attachment', $entry, $copy, array(__FILE__)), is_file(__FILE__)), array(-1, true));
mkdir($root . '/beside');
$beside = make_attachment('../beside/photo-9.jpg', 'KEPT BESIDE UPLOADS');
check('nor is one that its record reaches through "..": undo couldn\'t put it back', array(call('quarantine_attachment', $entry, $beside, call('removable_files', $beside)), files_in($root . '/beside'), get_post_status($beside), get_post_meta($beside, '_wp_attached_file', true), part_rows($entry)), array(-1, array('photo-9-300x200.jpg', 'photo-9.jpg'), 'inherit', '../beside/photo-9.jpg', array()));
$wpdb->delete('wp_posts', array('ID' => $beside));
$wpdb->delete('wp_postmeta', array('post_id' => $beside));
check('a path in the log that climbs out of the uploads folder is refused', call('restore_problem', (object) array('kind' => 'file', 'object_id' => 0, 'data' => call('pack_data', array('dir' => basename($dir), 'token' => str_repeat('a', 20), 'files' => array(array('from' => '../../etc/passwd', 'name' => 'passwd', 'bytes' => 1)))))), 'unreadable');
call('discard_if_empty', $entry);
check('an entry that recorded nothing is dropped', entry_row($entry), null);

// --- Two records, one file: only the record goes ---------------------------------------------------------------
$wpdb->insert('wp_posts', array('post_type' => 'attachment', 'post_status' => 'inherit'));
$twin = (int) $wpdb->insert_id;
update_post_meta($twin, '_wp_attached_file', '2024/05/photo-2.jpg');
update_post_meta($twin, '_wp_attachment_metadata', wp_slash(get_post_meta($copy, '_wp_attachment_metadata', true)));
check('a record that shares its file with another has no files of its own to move', call('removable_files', $twin), array());
$entry = call('open_entry', 'unused', 0, 'photo-2.jpg');
check('so only the record is quarantined, and the file stays for the other', array(call('quarantine_attachment', $entry, $twin, array()), get_post_status($twin), file_exists($uploads . '/2024/05/photo-2.jpg'), part_rows($entry)[0]->summary), array(0, 'trash', true, ''));

// --- The media bin's own buttons -------------------------------------------------------------------------------
$entry = call('open_entry', 'unused', 0, 'photo-2.jpg');
call('quarantine_attachment', $entry, $copy, call('removable_files', $copy));
check('"Restore" in WordPress\'s bin gives a quarantined copy its files and details back first', array((bool) wp_untrash_post($copy), get_post_status($copy), file_exists($uploads . '/2024/05/photo-2.jpg'), get_post_meta($copy, '_wp_attached_file', true), part_rows($entry)[0]->state), array(true, 'inherit', true, '2024/05/photo-2.jpg', 'restored'));
$entry = call('open_entry', 'unused', 0, 'photo-2.jpg');
call('quarantine_attachment', $entry, $copy, call('removable_files', $copy));
file_put_contents($uploads . '/2024/05/photo-2.jpg', 'TAKEN');
check('and is refused when they can\'t go back', array(wp_untrash_post($copy), get_post_status($copy)), array(false, 'trash'));
unlink($uploads . '/2024/05/photo-2.jpg');
$token = call('part_data', part_rows($entry)[0])['token'];
wp_delete_attachment($copy, true);
check('"Delete permanently" there leaves the quarantined files to the other record of the file, which can still be put back', array(is_dir($dir . '/' . $token), part_rows($entry)[0]->state, get_post($copy)), array(true, 'deleted', null));
wp_delete_attachment($twin, true);
check('and takes them with the last one', is_dir($dir . '/' . $token), false);
check('after that the clean-up can\'t be undone', call('undo_entry', $entry)['done'], false);

// --- Undo: references back, unless edited since ------------------------------------------------------------------
$copy = make_attachment('2024/05/logo-1.jpg', 'LOGO');
$url_copy = 'https://example.test/wp-content/uploads/2024/05/logo-1.jpg';
$page_a = add_page('<img class="wp-image-' . $copy . '" src="' . $url_copy . '"> and <img src="https://example.test/wp-content/uploads/2024/05/logo-1-300x200.jpg">');
$page_b = add_page('<!-- wp:image {"id":' . $copy . '} --><img src="' . $url_copy . '" class="wp-image-' . $copy . '"/><!-- /wp:image -->');
$wpdb->insert('wp_postmeta', array('post_id' => $page_a, 'meta_key' => '_thumbnail_id', 'meta_value' => (string) $copy));
$thumb_row = (int) $wpdb->insert_id;
$wpdb->insert('wp_options', array('option_name' => 'theme_settings', 'option_value' => serialize(array('header_logo' => $url_copy))));
$before_a = get_post($page_a)->post_content;
$before_b = get_post($page_b)->post_content;

$entry = call('open_entry', 'merge', $keep, 'photo.jpg');
prop('entry', $entry);
prop('copy', $copy);
call('carry_details', $copy, $keep);
$refs = call('replace_attachment_references', $copy, $keep);
prop('entry', 0);
prop('copy', 0);
check('a merge rewrites the pages, the featured image and the setting, each written to the log first', array($refs, strpos(get_post($page_a)->post_content, 'logo-1') === false, get_post_meta($page_a, '_thumbnail_id', true), get_option('theme_settings')['header_logo']), array(4, true, (string) $keep, 'https://example.test/wp-content/uploads/2024/05/photo.jpg'));
check('nothing is rewritten when there is no entry to write it to', array(call('replace_attachment_references', $keep, $copy), get_post_meta($page_a, '_thumbnail_id', true)), array(0, (string) $keep));
$changes = array_values(array_filter(part_rows($entry), static function ($p) { return $p->kind === 'change'; }));
check('each change says where and what', array(array_column($changes, 'place'), $changes[0]->summary), array(array('posts', 'posts', 'postmeta:_thumbnail_id', 'options:theme_settings'), "wp-image-{$copy} → wp-image-{$keep}\n{$url_copy} → https://example.test/wp-content/uploads/2024/05/photo.jpg\nhttps://example.test/wp-content/uploads/2024/05/logo-1-300x200.jpg → https://example.test/wp-content/uploads/2024/05/photo-300x200.jpg"));
call('quarantine_attachment', $entry, $copy, call('removable_files', $copy));
$wpdb->update('wp_posts', array('post_content' => get_post($page_b)->post_content . ' edited by hand'), array('ID' => $page_b));
$result = call('undo_entry', $entry);
check('undo brings the copy back, then puts back each place that hasn\'t been edited since', array($result['done'], $result['type'], get_post_status($copy), file_exists($uploads . '/2024/05/logo-1.jpg'), get_post($page_a)->post_content === $before_a, get_post_meta($page_a, '_thumbnail_id', true), get_option('theme_settings')['header_logo'], substr(get_post($page_b)->post_content, -14)), array(true, 'warning', 'inherit', true, true, (string) $copy, $url_copy, 'edited by hand'));
check('undoing a merge doesn\'t ask for a rescan: the copy keeps its fingerprint', strpos($result['text'], 'again') === false, true);
$spare = make_attachment('2024/05/spare.jpg', 'an unused image');
$unused_entry = call('open_entry', 'unused', 0, 'spare.jpg');
call('quarantine_attachment', $unused_entry, $spare, call('removable_files', $spare));
check('undoing an unused-media clean-up says to check usage again', strpos(call('undo_entry', $unused_entry)['text'], 'Check usage again on the Unused Media tab') !== false, true);
check('the log says which was which, and can\'t be undone twice', array(array_column(array_values(array_filter(part_rows($entry), static function ($p) { return $p->kind === 'change'; })), 'state'), entry_row($entry)->state, call('undo_entry', $entry)['done']), array(array('undone', 'edited', 'undone', 'undone'), 'undone', false));

// Merges before 1.3.4 could save an empty value over a page or a field. Undo is then the only way back.
foreach (array('posts' => 'post_content', 'postmeta' => 'meta_value') as $place => $column) {
    $was = '<!-- wp:example/map {"points":[1,2,3]} /--><img class="wp-image-' . $copy . '">';
    $row = add_page($place === 'posts' ? $was : 'A page');
    if ($place === 'postmeta') {
        $wpdb->insert('wp_postmeta', array('post_id' => $row, 'meta_key' => 'saved_layout', 'meta_value' => $was));
        $row = (int) $wpdb->insert_id;
    }
    $emptied = call('open_entry', 'merge', $keep, 'photo.jpg');
    prop('entry', $emptied);
    call('note_change', $place, $row, $place === 'posts' ? '' : 'saved_layout', null, $was, '', false);
    prop('entry', 0);
    $id_column = $place === 'posts' ? 'ID' : 'meta_id';
    $wpdb->update("wp_{$place}", array($column => ''), array($id_column => $row));
    $value = static function () use ($wpdb, $place, $column, $id_column, $row): string { return (string) $wpdb->get_row("SELECT {$column} AS v FROM wp_{$place} WHERE {$id_column} = {$row}")->v; };
    $wpdb->fail_updates_to = "wp_{$place}";
    $refused = call('undo_entry', $emptied);
    $wpdb->fail_updates_to = '';
    check("a value the database won't take back stays in the log, and the clean-up can be undone again ({$place})", array($refused['done'], $refused['type'], entry_row($emptied)->state, part_rows($emptied)[0]->state, call('part_data', part_rows($emptied)[0])['old'] ?? ''), array(false, 'error', 'active', 'done', $was));
    $result = call('undo_entry', $emptied);
    check("undo puts back a value that an earlier merge emptied ({$place})", array($value(), $result['type'], part_rows($emptied)[0]->state), array($was, 'success', 'undone'));
}

// A read that fails is not "nothing there": what undo needs, and what holds it, stay until the database answers.
$parts = 'wp_honeill_mdm_cleanup_parts';
/** An image in quarantine with a page rewritten in the same entry. @return array{0:int,1:int,2:int} entry, image, page */
$cleaned = static function (string $name) use ($keep): array {
    global $uploads;
    $id = make_attachment("2024/05/{$name}.jpg", strtoupper($name));
    $page = add_page("before {$name}");
    $entry = call('open_entry', 'merge', $keep, 'photo.jpg');
    prop('entry', $entry);
    call('note_change', 'posts', $page, '', null, "before {$name}", "after {$name}", false);
    prop('entry', 0);
    $GLOBALS['wpdb']->update('wp_posts', array('post_content' => "after {$name}"), array('ID' => $page));
    call('quarantine_attachment', $entry, $id, call('removable_files', $id));
    return array($entry, $id, $page);
};
$failing = static function (string $reads, callable $do) use ($wpdb) {
    $wpdb->fail_reads_of = $reads;
    $result = $do();
    $wpdb->fail_reads_of = '';
    return $result;
};
$whole = static function (array $made, string $name) use ($uploads): array {
    return array(entry_row($made[0])->state ?? 'gone', get_post($made[2])->post_content, get_post_status($made[1]), get_post_meta($made[1], '_wp_attached_file', true), file_exists($uploads . "/2024/05/{$name}.jpg"));
};
foreach (array('the value it is putting back' => 'SELECT post_content AS row_value', 'its own log' => "SELECT * FROM {$parts} WHERE cleanup_id") as $what => $reads) {
    $name = 'read-' . strlen($what);
    $made = $cleaned($name);
    $first = $failing($reads, static function () use ($made) { return call('undo_entry', $made[0]); });
    $then = call('undo_entry', $made[0]);
    check("undo that can't read {$what} says so and can be tried again", array($first['done'], $first['type'], $then['done'], $whole($made, $name)), array(false, 'error', true, array('undone', "before {$name}", 'inherit', "2024/05/{$name}.jpg", true)));
}
foreach (array('its log' => "SELECT * FROM {$parts} WHERE cleanup_id", 'whether the image is still in the bin' => 'SELECT * FROM wp_posts WHERE ID') as $what => $reads) {
    $name = 'kept-' . strlen($what);
    $made = $cleaned($name);
    age_entry($made[0], 300);
    $GLOBALS['wpdb']->update('wp_posts', array('post_status' => 'inherit'), array('ID' => $made[1])); // taken out of the bin by something else
    $closed = $failing($reads, static function () use ($made) { return call('purge_entries', (string) $made[0], microtime(true) + 5)['closed']; });
    $still = entry_row($made[0])->state;
    call('purge_entries', (string) $made[0], microtime(true) + 5);
    check("a clean-up isn't closed while {$what} can't be read, and the image then gets its files back", array($closed, $still, entry_row($made[0])->state, get_post_meta($made[1], '_wp_attached_file', true), file_exists($uploads . "/2024/05/{$name}.jpg")), array(0, 'active', 'final', "2024/05/{$name}.jpg", true));
}
$made = $cleaned('counted');
$failing('SELECT COUNT(*) FROM ' . $parts, static function () use ($made): void { call('discard_if_empty', $made[0]); });
check('an entry is only dropped as empty when it is known to be', array(entry_row($made[0])->state ?? 'gone', count(part_rows($made[0]))), array('active', 2));
call('undo_entry', $made[0]);

$id = make_attachment('2024/05/details.jpg', 'DETAILS');
$entry = call('open_entry', 'unused', 0, 'details.jpg');
$files = call('removable_files', $id);
$moved = $failing("SELECT meta_value FROM wp_postmeta WHERE post_id = {$id}", static function () use ($entry, $id, $files): int { return call('quarantine_attachment', $entry, $id, $files); });
check('an image whose file details can\'t be read stays where it is, details and all', array($moved, get_post_status($id), get_post_meta($id, '_wp_attached_file', true), file_exists($uploads . '/2024/05/details.jpg')), array(-1, 'inherit', '2024/05/details.jpg', true));
call('discard_if_empty', $entry);
check('a file is only an image\'s alone when that is known', array($failing('SELECT post_id, meta_value FROM wp_postmeta', static function () use ($id): array { return call('removable_files', $id); }), count(call('removable_files', $id))), array(array(), 2));

$made = $cleaned('refused');
$wpdb->fail_inserts_into = 'wp_postmeta';
$first = call('undo_entry', $made[0]);
$wpdb->fail_inserts_into = '';
$then = call('undo_entry', $made[0]);
check('file details the database won\'t take back stay in the log too', array($first['done'], $then['done'], $whole($made, 'refused')), array(false, true, array('undone', 'before refused', 'inherit', '2024/05/refused.jpg', true)));

$made = $cleaned('refused-again');
age_entry($made[0], 300);
$wpdb->update('wp_posts', array('post_status' => 'inherit'), array('ID' => $made[1])); // taken out of the bin by something else
$wpdb->fail_inserts_into = 'wp_postmeta';
call('purge_entries', (string) $made[0], microtime(true) + 5);
$wpdb->fail_inserts_into = '';
$first = entry_row($made[0])->state;
call('purge_entries', (string) $made[0], microtime(true) + 5);
check('and closing its clean-up waits until the database takes them', array($first, entry_row($made[0])->state, get_post_meta($made[1], '_wp_attached_file', true), file_exists($uploads . '/2024/05/refused-again.jpg')), array('active', 'final', '2024/05/refused-again.jpg', true));

$made = $cleaned('details-kept');
age_entry($made[0], 300);
update_post_meta($made[1], '_wp_attached_file', '2024/05/details.jpg'); // something else gave the record a file again
$failing("SELECT 1 FROM wp_postmeta", static function () use ($made): void { call('purge_entries', (string) $made[0], microtime(true) + 5); });
check('a record in the bin that may have files again isn\'t deleted with them', array(get_post_status($made[1]), file_exists($uploads . '/2024/05/details.jpg'), entry_row($made[0])->state), array('trash', true, 'active'));
call('purge_entries', (string) $made[0], microtime(true) + 5);
check('and goes by itself once the database says that they are another image\'s', array(get_post_status($made[1]), file_exists($uploads . '/2024/05/details.jpg'), entry_row($made[0])->state), array(false, true, 'final'));

$keeps = make_attachment('2024/05/alt-kept.jpg', 'ALT');
$gives = make_attachment('2024/05/alt-given.jpg', 'ALT');
$entry = call('open_entry', 'merge', $keeps, 'alt-kept.jpg');
prop('entry', $entry);
$failing("SELECT meta_value FROM wp_postmeta WHERE post_id = {$keeps} AND meta_key = '_wp_attachment_image_alt'", static function () use ($gives, $keeps): void { call('carry_details', $gives, $keeps); });
prop('entry', 0);
check('alt text that can\'t be read isn\'t taken for none and written over', get_post_meta($keeps, '_wp_attachment_image_alt', true), 'Alt of alt-kept');

// --- Expiry, and a whole run ----------------------------------------------------------------------------------------
prop('run', 'run1');
$run_entries = array();
foreach (array('a', 'b', 'c') as $letter) {
    $id = make_attachment("2024/05/run-{$letter}.jpg", "RUN{$letter}");
    $e = call('open_entry', 'unused', 0, "run-{$letter}.jpg");
    call('quarantine_attachment', $e, $id, call('removable_files', $id));
    $run_entries[$letter] = array($e, $id);
}
prop('run', '');
check('a clean-up made in the last minute is never closed', call('purge_entries', 'all', microtime(true) + 5)['closed'], 0);
age_entry($run_entries['a'][0], 40 * DAY_IN_SECONDS, true);
age_entry($run_entries['b'][0], 300);
age_entry($run_entries['c'][0], 300);
Honeill_MDM::purge_expired();
check('the daily job deletes only what is past its date', array(get_post($run_entries['a'][1]), entry_row($run_entries['a'][0])->state, get_post_status($run_entries['b'][1]), entry_row($run_entries['b'][0])->state), array(null, 'final', 'trash', 'active'));
$step = call('undo_run_step', 'run1', microtime(true) + 5);
check('undoing a run undoes what can still be undone, newest first', array($step['undone'], $step['left'], get_post_status($run_entries['b'][1]), get_post_status($run_entries['c'][1]), file_exists($uploads . '/2024/05/run-c.jpg')), array(2, 0, 'inherit', 'inherit', true));
$before = call('quarantine_totals');
$id = make_attachment('2024/05/held.jpg', 'HELD');
$e = call('open_entry', 'unused', 0, 'held.jpg');
call('bump_entry', $e, 1, 2, 0, call('quarantine_attachment', $e, $id, call('removable_files', $id)));
$totals = call('quarantine_totals');
check('what is in quarantine is counted from the entries still holding something', array($totals['entries'] - $before['entries'], $totals['files'] - $before['files'], $totals['bytes'] - $before['bytes'], $totals['next'] > time()), array(1, 2, 16, true));

// --- Merges kept for undo by earlier versions ----------------------------------------------------------------------
$binned = make_attachment('2024/05/old-1.jpg', 'OLD');
wp_trash_post($binned);
$page_c = add_page('uses ' . $keep);
update_option('honeill_mdm_undo', array(array('time' => time() - 3600, 'user' => 9, 'keep' => $keep, 'merged' => array($binned), 'from' => array($binned), 'mode' => 'exact', 'entries' => array(
    array('post', $page_c, 'uses ' . $binned, md5('uses ' . $keep)),
    array('meta', 'wp_postmeta', 'meta_id', 'meta_value', $thumb_row, $page_a, '_thumbnail_id', 'was-before', md5((string) $copy)),
    array('alt', $keep),
    array('trash', $binned),
))));
call('migrate_undo_records');
$migrated = (int) $wpdb->get_var('SELECT MAX(id) FROM wp_honeill_mdm_cleanups');
check('an earlier version\'s undo record becomes a log entry, and the option goes', array(get_option('honeill_mdm_undo', null), entry_row($migrated)->type, (int) entry_row($migrated)->user_id, (int) entry_row($migrated)->refs, array_column(part_rows($migrated), 'state')), array(null, 'merge', 9, 2, array('binned', 'done', 'done', 'done')));
age_entry($migrated, 300, true);
Honeill_MDM::purge_expired();
check('its copy is in WordPress\'s own bin and is left to WordPress', array(get_post_status($binned), file_exists($uploads . '/2024/05/old-1.jpg'), entry_row($migrated)->state), array('trash', true, 'final'));

// --- A year after a clean-up ---------------------------------------------------------------------------------------
$held = $e; // still in quarantine, so it can be undone however old it is
$wpdb->update('wp_honeill_mdm_cleanups', array('user_id' => 9), array('id' => $held));
$wpdb->query("UPDATE wp_honeill_mdm_cleanup_parts SET summary = 'from this\nto that' WHERE kind = 'change' AND cleanup_id = {$migrated}");
update_option('honeill_mdm_cleanup_history', array(array('time' => time() - DAY_IN_SECONDS, 'type' => 'merge', 'user' => 9), array('time' => time() - 370 * DAY_IN_SECONDS, 'type' => 'merge', 'user' => 9)));
$personal = static function () use ($held, $migrated): array {
    $changes = array_filter(part_rows($migrated), static function ($part): bool { return $part->kind === 'change'; });
    return array((int) entry_row($held)->user_id, (int) entry_row($migrated)->user_id, array_unique(array_column($changes, 'summary')), array_column(get_option('honeill_mdm_cleanup_history'), 'user'), get_option('honeill_mdm_job')['user']);
};
$listed = static function () use ($migrated): array { $row = (array) entry_row($migrated); unset($row['user_id'], $row['created']); return array($row, array_column(part_rows($migrated), 'place')); };
$was = $listed();
update_option('honeill_mdm_job', array('kind' => 'merge', 'state' => 'running', 'user' => 9));
age_entry($held, 370 * DAY_IN_SECONDS);
age_entry($migrated, 360 * DAY_IN_SECONDS);
call('forget_old');
check('who ran a clean-up and the text it changed are kept for a year, and longer while it can be undone; a run at work keeps its person', $personal(), array(9, 9, array("from this\nto that"), array(9, 0), 9));
update_option('honeill_mdm_job', array('kind' => 'merge', 'state' => 'done', 'user' => 9));
age_entry($migrated, 370 * DAY_IN_SECONDS);
Honeill_MDM::purge_expired();
check('then the daily job forgets both, and the person of a run that has finished', $personal(), array(9, 0, array(''), array(9, 0), 0));
check('what was kept, removed and changed where stays in the log', $listed(), $was);
delete_option('honeill_mdm_job');
delete_option('honeill_mdm_cleanup_history');
age_entry($held, 300);

// --- Disk clean-up -------------------------------------------------------------------------------------------------
update_option('honeill_mdm_delete_mode', 'delete');
$hero = make_attachment('2024/05/hero.jpg', 'HERO', array('old-theme' => array('file' => 'hero-800x600.jpg', 'width' => 800, 'height' => 600), 'large' => array('file' => 'hero-1024x683.jpg', 'width' => 1024, 'height' => 683)), 'hero-original.jpg');
file_put_contents($uploads . '/2024/05/hero-640x480.jpg', 'a size nothing lists');
file_put_contents($uploads . '/2024/05/stray.jpg', 'no attachment');
file_put_contents($uploads . '/2024/05/stray-linked.jpg', 'no attachment, linked');
$page_d = add_page('<img src="https://example.test/wp-content/uploads/2024/05/hero-640x480.jpg"> <a href="https:\/\/example.test\/wp-content\/uploads\/2024\/05\/stray-linked.jpg">x</a> <img src="/wp-content/uploads/2024/05/hero-800x600.jpg">');
check('files of this image that a clean-up of sizes or originals would remove', array(call('disk_clean_extras', $hero, 'sizes', wp_get_registered_image_subsizes()), call('disk_clean_extras', $hero, 'originals', wp_get_registered_image_subsizes())), array(array('hero-800x600.jpg'), array('hero-original.jpg')));
$pass = array('names' => array('hero-640x480.jpg' => true, 'stray.jpg' => true, 'stray-linked.jpg' => true), 'hits' => array(), 'table' => 0, 'cursor' => 0);
check('one read of the content finds which file names appear at all', array(call_ref('file_pass', $pass, microtime(true) + 5), array_keys($pass['hits'])), array(true, array('hero-640x480.jpg', 'stray-linked.jpg')));
foreach (array('posts' => 'FROM wp_posts', 'fields' => 'FROM wp_postmeta') as $what => $reads) {
    $pass = array('names' => array('stray.jpg' => true), 'hits' => array(), 'table' => 0, 'cursor' => 0);
    $wpdb->fail_reads_of = $reads;
    call_ref('file_pass', $pass, microtime(true) + 5);
    $rows = call('rows_naming_file', '2024/05/stray.jpg', array($what === 'posts' ? array(1) : array(), $what === 'posts' ? array() : array(1)));
    $wpdb->fail_reads_of = '';
    $job = array('kind' => 'orphan', 'entry' => array(-1, 0));
    $fate = call_ref('disk_clean_file', $job, array('path' => '2024/05/stray.jpg', 'owner' => 0), $pass['hits']['stray.jpg'], array());
    check("a file counts as linked to while the {$what} can't be read, and stays", array($pass['hits'], $rows, $fate[0], file_exists($uploads . '/2024/05/stray.jpg')), array(array('stray.jpg' => false), null, 'linked', true));
}
check('a path is looked for however the link is written', array(call('rows_naming_file', '2024/05/stray-linked.jpg', array(array($page_d))), call('rows_naming_file', '2024/05/stray.jpg', array(array($page_d))), call('rows_naming_file', '2024/05/hero-640x480.jpg', array(array($page_d)))), array(array('wp_posts' => array($page_d)), array(), array('wp_posts' => array($page_d))));
check('links to a leftover size go to the nearest size the image keeps, at least as big', array(call('disk_clean_target', $hero, 'hero-640x480.jpg', array()), call('disk_clean_target', $hero, 'hero-800x600.jpg', array('hero-800x600.jpg' => true)), call('disk_clean_target', 0, 'stray.jpg', array())), array('hero-800x600.jpg', 'hero-1024x683.jpg', ''));

update_option('honeill_mdm_folders', array('stack' => array(), 'top' => array(), 'finished' => time(), 'media' => array(), 'dirs' => array('2024/05' => array('copy' => array(1, 20), 'sidecar' => array(0, 0), 'orphan' => array(2, 34)))));
function run_clean(string $kind): array
{
    for ($i = 0; $i < 20; $i++) {
        $result = call('disk_clean_run', $kind, microtime(true) + 5);
        if (!$result || $result['left'] === 0) {
            return (array) $result;
        }
    }
    return array('left' => -1);
}
$result = run_clean('orphan');
$job = get_option('honeill_mdm_disk_clean');
check('a file nothing has on record goes to quarantine, unless something links to it', array($job['moved'], $job['linked'], $job['failed'], file_exists($uploads . '/2024/05/stray.jpg'), file_exists($uploads . '/2024/05/stray-linked.jpg'), $result['left']), array(1, 1, 0, false, true, 0));
$result = run_clean('copy');
$job = get_option('honeill_mdm_disk_clean');
check('a resized copy not on record goes too, and the page that used it now uses a size that is staying', array($job['moved'], $job['linked'], file_exists($uploads . '/2024/05/hero-640x480.jpg'), strpos(get_post($page_d)->post_content, 'uploads/2024/05/hero-800x600.jpg">') !== false, strpos(get_post($page_d)->post_content, 'hero-640x480') === false), array(1, 0, false, true, true));
$copy_entry = (int) $wpdb->get_var("SELECT MAX(id) FROM wp_honeill_mdm_cleanups WHERE type = 'disk'");
check('it is logged as a file of its image, with the change, in a run of its own', array((int) entry_row($copy_entry)->keep_id, (int) entry_row($copy_entry)->files, (int) entry_row($copy_entry)->refs, entry_row($copy_entry)->run !== '', array_column(part_rows($copy_entry), 'kind')), array($hero, 1, 1, true, array('change', 'file')));
$result = run_clean('sizes');
$job = get_option('honeill_mdm_disk_clean');
$meta = wp_get_attachment_metadata($hero);
check('a size no longer registered leaves the disk and the image\'s details, and its link moves to the next size up', array($job['moved'], file_exists($uploads . '/2024/05/hero-800x600.jpg'), isset($meta['sizes']['old-theme']), isset($meta['sizes']['large'], $meta['sizes']['medium']), substr_count(get_post($page_d)->post_content, 'hero-1024x683.jpg')), array(1, false, false, true, 2));
$result = run_clean('originals');
$meta = wp_get_attachment_metadata($hero);
check('an original kept beside a scaled copy goes the same way', array(get_option('honeill_mdm_disk_clean')['moved'], file_exists($uploads . '/2024/05/hero-original.jpg'), isset($meta['original_image']), file_exists($uploads . '/2024/05/hero.jpg')), array(1, false, false, true));
check('the registered sizes and the main file never move', array(file_exists($uploads . '/2024/05/hero-300x200.jpg'), file_exists($uploads . '/2024/05/hero-1024x683.jpg')), array(true, true));

$sizes_entry = (int) $wpdb->get_var("SELECT id FROM wp_honeill_mdm_cleanups WHERE type = 'disk' AND keep_id = {$hero} ORDER BY id DESC LIMIT 1 OFFSET 1");
check('undoing the sizes clean-up puts the file, the image\'s details and the link back', array(($sizes_undo = call('undo_entry', $sizes_entry))['done'], file_exists($uploads . '/2024/05/hero-800x600.jpg'), isset(wp_get_attachment_metadata($hero)['sizes']['old-theme']), strpos(get_post($page_d)->post_content, '/wp-content/uploads/2024/05/hero-800x600.jpg">') !== false), array(true, true, true, true));
check('and the message speaks of a file, not of an attachment or of scans', array(strpos($sizes_undo['text'], 'back where') !== false, strpos($sizes_undo['text'], 'attachment') === false, strpos($sizes_undo['text'], 'scans') === false), array(true, true, true));
foreach (array('one', 'two', 'three') as $loose) {
    file_put_contents($uploads . "/2024/05/loose-{$loose}.jpg", 'nothing has this on record');
}
$left = static function () use ($uploads): int { return count(glob($uploads . '/2024/05/loose-*.jpg')); };
call('disk_clean_run', 'orphan', microtime(true) - 1);
while ($left() === 3) {
    call('disk_clean_run', 'orphan', microtime(true) - 1);
}
$moved = 3 - $left();
update_option('honeill_mdm_delete_mode', 'repoint');
$stopped = call('disk_clean_run', 'orphan', microtime(true) + 5);
$then = 3 - $left();
update_option('honeill_mdm_delete_mode', 'delete');
call('disk_clean_run', 'orphan', microtime(true) + 5);
check('a clean-up under way stops when Safe mode is switched on, and carries on once it is off', array($moved, $stopped, $then, $left()), array(1, null, 1, 0));
check('with Safe mode on, nothing can be cleaned up', array(update_option('honeill_mdm_delete_mode', 'repoint'), call('disk_clean_run', 'orphan', microtime(true) + 5)), array(true, null));

// --- The CSV ----------------------------------------------------------------------------------------------------------
check('a cell a spreadsheet would run as a formula is made harmless, and line breaks are flattened', array(call('csv_cell', '=HYPERLINK("x")'), call('csv_cell', '+1'), call('csv_cell', "a\nb"), call('csv_cell', 'photo.jpg'), call('csv_cell', 12)), array('\'=HYPERLINK("x")', "'+1", 'a | b', 'photo.jpg', '12'));

$csv = fopen('php://memory', 'w+');
$cells = array('12', 'a "quoted" title, with a comma', 'C:\\photos\\"best", first', 'kept');
call('csv_line', $csv, $cells);
rewind($csv);
check('a line reads back as the cells it was made from, whatever quotes and backslashes they hold', fgetcsv($csv, 0, ',', '"', ''), $cells);
fclose($csv);

// --- 0.17.0: what the scans leave out ---------------------------------------------------------------------------
$wpdb->query("ALTER TABLE wp_posts ADD COLUMN post_mime_type TEXT DEFAULT ''");
update_option('honeill_mdm_delete_mode', 'delete');
$in = make_attachment('2024/05/in.jpg', 'in');
$out = make_attachment('2024/05/out.gif', 'out');
$wpdb->update('wp_posts', array('post_mime_type' => 'image/jpeg'), array('ID' => $in));
$wpdb->update('wp_posts', array('post_mime_type' => 'image/gif'), array('ID' => $out));
Honeill_MDM_Fingerprints::install();
update_option('honeill_mdm_fingerprints_moved', array('done' => time()));
foreach (array($in, $out) as $id) {
    $wpdb->insert('wp_honeill_media_fingerprints', array('attachment_id' => $id, 'file_size' => 2, 'sha256' => 'abc', 'stat' => call('file_stat', get_attached_file($id))));
}
$unscanned = static function (): array { return call('get_unscanned_image_ids', '_honeill_mdm_nothing', 5000); };
check('(two images with the same hash make a group)', array_values(call('get_exact_duplicate_groups')), array(array($in, $out)));
$before = call('count_image_attachments');
update_option('honeill_mdm_exclude', array('folders' => array(), 'types' => array('gif'), 'ids' => array()));
prop('exclusions', null);
check('a file type that is left out is not counted or scanned, and the rest still are', array(call('count_image_attachments'), in_array($out, $unscanned(), true), in_array($in, $unscanned(), true), call('is_excluded', $out), call('is_excluded', $in)), array($before - 1, false, true, true, false));
call('forget_excluded');
check('what is newly left out leaves the groups, but keeps its fingerprint (the Guard may use it)', array(call('get_exact_duplicate_groups'), Honeill_MDM_Fingerprints::row($out)->sha256, get_post_meta($in, '_wp_attached_file', true)), array(array(), 'abc', '2024/05/in.jpg'));
update_option('honeill_mdm_exclude', array('folders' => array('2024/05'), 'types' => array(), 'ids' => array()));
prop('exclusions', null);
check('a folder that is left out takes everything in it', array(call('is_excluded', $in), in_array($in, $unscanned(), true)), array(true, false));
update_option('honeill_mdm_exclude', array('folders' => array(), 'types' => array(), 'ids' => array($in)));
prop('exclusions', null);
check('and so does a single attachment', array(call('is_excluded', $in), call('is_excluded', $out), in_array($in, $unscanned(), true)), array(true, false, false));
update_option('honeill_mdm_exclude', array());
prop('exclusions', null);
check('what Settings accepts as folders, types and other addresses', array(call('clean_folders', "2019/03/\n../etc\n\\woo commerce\\\n<b>\n/a/../b"), call('clean_types', '.GIF, svg jpg!'), call('clean_hosts', "https://Old.Example.com/path\nexample.test\nbad_host!\nstaging.example.com:8080")), array(array('2019/03', 'woo commerce'), array('gif', 'svg', 'jpg'), array('old.example.com', 'staging.example.com:8080')));

// --- Files that have changed since they were scanned ----------------------------------------------------------------
$fresh = make_attachment('2024/05/fresh.jpg', 'fresh');
$stale = make_attachment('2024/05/stale.jpg', 'stale');
$older = make_attachment('2024/05/older.jpg', 'older');
foreach (array($fresh, $stale, $older) as $id) {
    $wpdb->insert('wp_honeill_media_fingerprints', array('attachment_id' => $id, 'file_size' => filesize(get_attached_file($id)), 'sha256' => 'h' . $id, 'visual_hash' => 'v' . $id, 'stat' => $id === $older ? '' : call('file_stat', get_attached_file($id))));
}
file_put_contents(get_attached_file($stale), 'stale, and edited since');
call('start_freshness_pass');
check('the pass over scanned files finishes', call('freshness_step', microtime(true) + 5), true);
$row = Honeill_MDM_Fingerprints::row($stale);
check('a file that has changed since it was scanned is read again: its hash and visual fingerprint go, its new size is kept', array($row->sha256, $row->visual_hash, $row->stat, (int) $row->file_size), array('', '', call('file_stat', get_attached_file($stale)), (int) filesize(get_attached_file($stale))));
check('one that has not keeps its results', array(Honeill_MDM_Fingerprints::row($fresh)->sha256, Honeill_MDM_Fingerprints::row($fresh)->visual_hash), array('h' . $fresh, 'v' . $fresh));
check('one waiting to be read again (moved from an earlier version without a time) is left for the scan', Honeill_MDM_Fingerprints::row($older)->stat, '');
check('no new pass starts straight after one', array(call('freshness_active'), call('freshness_step', microtime(true) + 5)), array(false, true));

delete_option('honeill_mdm_scanned_on');
call('mark_scanned_here');
check('results made here are this site\'s', call('results_from_elsewhere'), null);
update_option('honeill_mdm_scanned_on', array('url' => 'live.example', 'dir' => '/var/www/live/uploads'));
check('results that came with a copy of another site are noticed', call('results_from_elsewhere')['url'], 'live.example');
delete_option('honeill_mdm_scanned_on');

// --- WebP and AVIF copies other plugins made --------------------------------------------------------------------------
$pic = make_attachment('2024/05/pic.jpg', 'pic');
foreach (array('pic.jpg.webp', 'pic.webp', 'pic-300x200.jpg.avif') as $name) {
    file_put_contents($uploads . '/2024/05/' . $name, 'made by another plugin');
}
$names = array_map('basename', call('removable_files', $pic));
sort($names);
check('they go with the image and its sizes', $names, array('pic-300x200.jpg', 'pic-300x200.jpg.avif', 'pic.jpg', 'pic.jpg.webp', 'pic.webp'));
make_attachment('2024/05/pic.webp', 'an upload of its own');
check('but never a name that is another attachment\'s own file', in_array('pic.webp', array_map('basename', call('removable_files', $pic)), true), false);

// --- Imported thumbnails ----------------------------------------------------------------------------------------------
$wall = make_attachment('2024/05/wall.jpg', 'wall');
$thumb = make_attachment('2024/05/wall-150x150.jpg', 'a thumbnail of wall');
update_post_meta($thumb, '_honeill_mdm_variant_of', (string) $wall);
$result = call('run_family_task', (string) $wall, 'tidy');
check('an action the Imported Thumbnails tab doesn\'t have does nothing', array($result['type'], $result['remove'], get_post_status($thumb)), array('error', false, 'inherit'));
$result = call('run_family_task', (string) $wall, 'keep');
check('one it has takes the record out and leaves its file', array($result['type'], get_post_status($thumb), file_exists($uploads . '/2024/05/wall-150x150.jpg')), array('success', 'trash', true));

// --- Other addresses this site has had --------------------------------------------------------------------------------
update_option('honeill_mdm_other_hosts', array('old.example'));
$map = call('expand_url_pairs', array('https://example.test/wp-content/uploads/2024/05/a.jpg' => 'https://example.test/wp-content/uploads/2024/05/b.jpg'));
check('a link on another address the site has had is repointed, keeping that address', strtr('http://old.example/wp-content/uploads/2024/05/a.jpg', array_filter($map, static function ($from) { return $from[0] !== "\x01"; }, ARRAY_FILTER_USE_KEY)), 'http://old.example/wp-content/uploads/2024/05/b.jpg');
check('an address that was never the site\'s is not in the map', count(array_filter(array_keys($map), static function ($from) { return strpos((string) $from, 'elsewhere.example') !== false; })), 0);
delete_option('honeill_mdm_other_hosts');
check('with no other address, only this site\'s links are', count(array_filter(array_keys(call('expand_url_pairs', array('https://example.test/wp-content/uploads/a.jpg' => 'https://example.test/wp-content/uploads/b.jpg'))), static function ($url) { return strpos((string) $url, 'old.example') !== false; })), 0);

// --- Background runs ----------------------------------------------------------------------------------------------------
check('a background run starts, and a second one is refused while it runs', array(call('start_job', 'honeill_mdm_scan_exact'), call('start_job', 'merge_all'), call('get_job')['state']), array(true, false, 'running'));
check('only one request at a time can run a step', array(call('job_lock'), call('job_lock')), array(true, false));
call('job_died');
$job = call('get_job');
check('a step PHP stops part-way unlocks the run at once, halves the batch and says why', array(call('job_lock'), $job['state'], $job['failed'], $job['size'], $job['error'] !== ''), array(true, 'running', 1, 50, true));
call('job_unlock');
call('job_lock');
$wpdb->update('wp_options', array('option_value' => time() . ':someoneelse'), array('option_name' => 'honeill_mdm_job_lock'));
call('job_unlock');
check('a step whose lock was taken over leaves the new lock alone when it ends', array(call('job_lock'), (string) $wpdb->get_var("SELECT option_value FROM wp_options WHERE option_name = 'honeill_mdm_job_lock'")), array(false, time() . ':someoneelse'));
$wpdb->db->exec("DELETE FROM wp_options WHERE option_name = 'honeill_mdm_job_lock'");
check('it can be paused, carried on with and cancelled', array(call('job_control', 'pause')['state'], call('job_control', 'resume')['state'], call('job_control', 'cancel')['state']), array('paused', 'running', 'cancelled'));
check('the page is told what it needs', array(array_keys(call('job_view', call('get_job'))), call('job_view', call('get_job'))['can']), array(array('state', 'label', 'text', 'percent', 'can', 'ran'), array('dismiss')));
check('once over it can be hidden', array(call('job_control', 'dismiss'), call('get_job')), array(null, null));
check('only a scan or "merge all" can be started', call('start_job', 'wp_delete_everything'), false);
$wpdb->delete('wp_honeill_media_fingerprints', array('attachment_id' => $in));
call('start_job', 'honeill_mdm_scan_exact');
$steps = 0;
do {
    $more = call('job_run', 2.0);
} while ($more && ++$steps < 40);
$job = call('get_job');
$timings = get_option('honeill_mdm_timings');
check('a background scan runs to the end, step by step', array($job['state'], $job['remaining'], $job['failed'], $job['done'] === $job['total'] && $job['total'] > 0), array('done', 0, 0, true));
check('and how long it took is kept', !empty($timings['honeill_mdm_scan_exact']['finished']), true);
check('a file scanned by it has its size and time noted', Honeill_MDM_Fingerprints::row($in)->stat, call('file_stat', get_attached_file($in)));
call('job_control', 'dismiss');

// --- WP-Cron's turn, and the command line ---------------------------------------------------------------------------
$late = make_attachment('2024/05/late.jpg', 'uploaded after the scan');
$wpdb->update('wp_posts', array('post_mime_type' => 'image/jpeg'), array('ID' => $late));
call('start_job', 'honeill_mdm_scan_exact');
$GLOBALS['stub']['acting_as'] = array(0);
Honeill_MDM::job_cron();
$job = call('get_job');
check('WP-Cron runs a background scan to the end, as the person who started it', array($job['state'], $job['remaining'], $GLOBALS['stub']['acting_as'][1] ?? 0, (string) (Honeill_MDM_Fingerprints::row($late)->stat ?? '') !== ''), array('done', 0, 7, true));
check('and then hands the request back to whoever it had, for the other scheduled tasks in it', get_current_user_id(), 0);
$GLOBALS['stub']['acting_as'] = array(7);
$job['state'] = 'running';
$job['user'] = 99;
update_option('honeill_mdm_job', $job);
Honeill_MDM::job_cron();
check('but not for someone who can no longer manage the site', call('get_job')['state'], 'stalled');
call('job_control', 'dismiss');

require __DIR__ . '/wp-cli-stubs.php';
require dirname(__DIR__) . '/includes/cli.php';
update_option('honeill_mdm_version', HONEILL_MDM_VERSION);
$cli = new Honeill_MDM_CLI();
$GLOBALS['stub']['cli'] = array();
$cli->scan(array(), array('exact' => true));
check('wp honeill-mdm scan --exact runs the scan and says so', end($GLOBALS['stub']['cli']), array('success', 'The exact scan is finished.'));
$asked = '';
try {
    $cli->merge(array(), array());
} catch (RuntimeException $e) {
    $asked = $e->getMessage();
}
check('wp honeill-mdm merge refuses without --exact', strpos($asked, '--exact') !== false, true);

// --- Deleting the plugin ----------------------------------------------------------------------------------------------
function wp_unschedule_hook($hook) { return 0; }
function delete_metadata($type, $id, $key, $value = '', $all = false) { return true; }
function is_multisite() { return false; }
define('WP_PLUGIN_DIR', $root . '/plugins');
define('WP_UNINSTALL_PLUGIN', true);

update_option('honeill_mdm_delete_mode', 'delete');
$staying = make_attachment('2024/05/staying.jpg', 'staying');
$going = make_attachment('2024/05/going.jpg', 'going');
$entry = call('open_entry', 'unused', 0, 'going.jpg');
call('quarantine_attachment', $entry, $going, call('removable_files', $going));
$dir = $uploads . '/' . get_option('honeill_mdm_quarantine_dir');
$outside = $root . '/outside';
mkdir($outside);
file_put_contents($outside . '/keep.txt', 'not the plugin\'s');
symlink($outside, $dir . '/way-out');
$lookalike = $uploads . '/honeill-mdm-quarantine-notthisone';
mkdir($lookalike);
file_put_contents($lookalike . '/keep.txt', 'someone else\'s');
$had = array(is_dir($dir), get_post_status($going), file_exists($uploads . '/2024/05/going.jpg'));
set_transient('honeill_media_fingerprints_db_failed', 1);

$wpdb->prefix = 'WP_';
require dirname(__DIR__) . '/uninstall.php';

check('before the plugin is deleted, the copy is in quarantine', $had, array(true, 'trash', false));
check('deleting the plugin deletes the quarantine folder, and the record it had put in the bin', array(is_dir($dir), get_post($going)), array(false, null));
check('a link out of the quarantine folder is not followed, and a folder that only looks like it is left', array(file_exists($outside . '/keep.txt'), file_exists($lookalike . '/keep.txt')), array(true, true));
check('media that was never removed is untouched', array(get_post_status($staying), file_exists($uploads . '/2024/05/staying.jpg')), array('inherit', true));
check('so is the note that the shared table couldn\'t be made, with that table', array(get_transient('honeill_media_fingerprints_db_failed'), $wpdb->get_var("SHOW TABLES LIKE 'wp_honeill_media_fingerprints'")), array(false, null));
check('the log tables and the new settings are gone', array($wpdb->get_var("SHOW TABLES LIKE 'wp_honeill_mdm_cleanups'"), $wpdb->get_var("SHOW TABLES LIKE 'wp_honeill_mdm_cleanup_parts'"), get_option('honeill_mdm_quarantine_dir', 'gone'), get_option('honeill_mdm_quarantine_days', 'gone'), get_option('honeill_mdm_cleanup_db', 'gone'), get_option('honeill_mdm_disk_clean', 'gone')), array(null, null, 'gone', 'gone', 'gone', 'gone'));

echo $failures ? "\n{$failures} quarantine check(s) failed.\n" : "\nAll quarantine checks passed.\n";
exit($failures ? 1 : 0);
