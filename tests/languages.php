<?php
/**
 * Checks for a library in several languages, as Polylang keeps one: an image has a record in each, all on one file, and
 * whatever WordPress's own functions do to one record's file details is repeated on the others. With real files and
 * SQLite for the database (harness.php). Run: php tests/languages.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';

call('install_log');
Honeill_MDM_Fingerprints::install();
update_option('honeill_mdm_fingerprints_moved', array('done' => time()));
update_option('honeill_mdm_delete_mode', 'delete');

function pll_is_translated_post_type(string $type): bool { return $type === 'attachment'; }
/** @return string|false */
function pll_get_post_language(int $id) { return $GLOBALS['languages'][$id] ?? false; }
function update_object_term_cache(array $ids, string $type): void {}

/** An image with a record in each of these languages. @return int[] */
function spoken(string $name, string $content, array $languages = array('en', 'de')): array
{
    global $wpdb;
    $ids = array(make_attachment("2024/05/{$name}.jpg", $content));
    foreach (array_slice($languages, 1) as $ignored) {
        $wpdb->insert('wp_posts', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => $name));
        $ids[] = (int) $wpdb->insert_id;
        foreach (array('_wp_attached_file', '_wp_attachment_metadata') as $key) {
            update_post_meta(end($ids), $key, wp_slash(get_post_meta($ids[0], $key, true)));
        }
    }
    $wpdb->insert('wp_term_taxonomy', array('term_id' => $ids[0], 'taxonomy' => 'post_translations'));
    $together = (int) $wpdb->insert_id;
    foreach ($ids as $n => $id) {
        $wpdb->insert('wp_term_relationships', array('object_id' => $id, 'term_taxonomy_id' => $together));
        $GLOBALS['languages'][$id] = $languages[$n];
        fp_set($id, array('sha256' => hash('sha256', $content)));
    }
    $GLOBALS['stub']['in_step'][] = $ids;
    call('file_twins', true);
    return $ids;
}
/** Take one away as unused. @return int Its entry in the log. */
function unused(int $id): int
{
    call('file_twins', true);
    update_post_meta($id, '_honeill_mdm_usage', '0');
    call('delete_unused', array($id));
    return newest();
}
function shows(int $id): string { $file = (string) get_attached_file($id); return get_post_status($id) === 'inherit' && is_file($file) ? (string) file_get_contents($file) : ''; }
function details(int $id): array { return array(get_post_meta($id, '_wp_attached_file', true), get_post_meta($id, '_wp_attachment_metadata', true)); }
function undone(int $entry): bool { return call('undo_entry', $entry)['done']; }
function refusal(int $entry): string { $undo = call('undo_entry', $entry); return $undo['done'] ? 'done' : $undo['text']; }
/** Deletes for good what an entry holds. @return int Bytes freed. */
function purged(int $entry): int { age_entry($entry, 300); return call('purge_entries', (string) $entry, microtime(true) + 5)['freed']; }
/** @return int[] What the log says that an entry holds: files and bytes. */
function holds(int $entry): array { return array((int) entry_row($entry)->files, (int) entry_row($entry)->bytes); }
/** Crops an image as WordPress does: another file, with the one it had among its older sizes. */
function crop(int $id, string $name): void
{
    file_put_contents($GLOBALS['uploads'] . "/2024/05/{$name}-e1700000000001.jpg", "{$name}, cropped");
    update_post_meta($id, '_wp_attached_file', "2024/05/{$name}-e1700000000001.jpg");
    update_post_meta($id, '_wp_attachment_backup_sizes', array('full-orig' => array('file' => $name . '.jpg')));
}
/** @return string[] */
function on_disk(string $name): array { return array_map('basename', (array) glob($GLOBALS['uploads'] . "/2024/05/{$name}*")); }

// --- One record goes, and the others keep what they had --------------------------------------------------------------------
list($en, $de) = spoken('sea', 'the sea');
$was = details($en);
$entry = unused($de);
check('taking away an image\'s record in one language leaves the record in another as it was', array(get_post_status($de), details($de), shows($en), details($en) === $was), array('trash', array('', ''), 'the sea', true));
check('and undo gives that one everything back', array(undone($entry), shows($de), details($de) === $was, details($en) === $was), array(true, 'the sea', true, true));
unused($de);
update_post_meta($en, '_wp_attached_file', '2024/05/sea-e1700000000001.jpg');
file_put_contents($uploads . '/2024/05/sea-e1700000000001.jpg', 'the sea, cropped');
check('one that was cropped in the meantime comes back cropped', array(undone(newest()), shows($de), shows($en)), array(true, 'the sea, cropped', 'the sea, cropped'));

// --- The file leaves with the last of them -----------------------------------------------------------------------------------
list($en, $de) = spoken('hill', 'a hill');
$first = unused($en);
$there = is_file($uploads . '/2024/05/hill.jpg');
$second = unused($de);
check('the file stays while one record is left, and goes with the last', array($there, is_file($uploads . '/2024/05/hill.jpg'), is_file($uploads . '/2024/05/hill-300x200.jpg')), array(true, false, false));
check('whichever is put back first brings the file back', array(undone($first), shows($en), is_file($uploads . '/2024/05/hill-300x200.jpg'), get_post_status($de)), array(true, 'a hill', true, 'trash'));
check('and the other can still follow', array(undone($second), shows($de), shows($en)), array(true, 'a hill', 'a hill'));

$first = unused($en);
$second = unused($de);
age_entry($second, 300);
$freed = call('purge_entries', (string) $second, microtime(true) + 5);
check('deleting for good the one that the file went with keeps the file for the one that can still be put back', array($freed['closed'], $freed['freed'], get_post($de), undone($first), shows($en)), array(1, 0, null, true, 'a hill'));
$first = unused($en);
$token = call('part_data', part_rows($first)[0])['token'];
age_entry($first, 300);
$freed = call('purge_entries', (string) $first, microtime(true) + 5);
check('and with the last one the file goes for good', array($freed['closed'], $freed['freed'] > 0, is_dir(call('quarantine_dir') . '/' . $token), is_file($uploads . '/2024/05/hill.jpg')), array(1, true, false, false));

list($en, $de) = spoken('lake', 'a lake');
$first = unused($en);
unused($de);
$later = make_attachment('2024/05/lake.jpg', 'another lake, under the same name');
$third = unused($later);
age_entry($third, 300);
check('an image uploaded since under the same name is another image', array(undone($first), shows($en)), array(true, 'a lake'));
check('which can\'t come back while its place is taken, and is then deleted for good by itself', array(undone($third), call('purge_entries', (string) $third, microtime(true) + 5)['closed'], shows($en)), array(false, 1, 'a lake'));

list($en, $de) = spoken('moor', 'a moor');
$entries = array(unused($en), unused($de));
$later = make_attachment('2024/05/moor.jpg', 'another moor, which stays');
$texts = array_map('refusal', $entries);
check('while such an image is in the library, neither record comes back showing it', array(strpos($texts[0], 'one of its names') !== false, strpos($texts[1], 'one of its names') !== false, get_post_status($en), shows($later)), array(true, true, 'trash', 'another moor, which stays'));
wp_delete_attachment($later, true);
check('and once it has gone, both do', array(undone($entries[0]), undone($entries[1]), shows($en), shows($de)), array(true, true, 'a moor', 'a moor'));

list($en, $de) = spoken('pond', 'a pond');
$first = unused($en);
wp_delete_attachment($de, true); // by somebody, in WordPress
check('a file that one in quarantine still needs isn\'t deleted with the last record that used it', array(get_post($de), undone($first), shows($en), is_file($uploads . '/2024/05/pond-300x200.jpg')), array(null, true, 'a pond', true));
list($en, $de, $fr) = spoken('tarn', 'a tarn', array('en', 'de', 'fr'));
$entries = array(unused($en), unused($fr));
wp_delete_attachment($de, true);
check('with two of them in quarantine it is there for both', array(purged($entries[0]), undone($entries[1]), shows($fr)), array(0, true, 'a tarn'));
list($en, $de) = spoken('beck', 'a beck');
$first = unused($en);
unlink($uploads . '/2024/05/beck.jpg'); // over FTP
check('a record isn\'t put back when its file has gone since: the page would show nothing', array(strpos(refusal($first), 'has gone') !== false, get_post_status($en)), array(true, 'trash'));

list($en, $de) = spoken('ford', 'a ford');
$entries = array(unused($en), unused($de));
$size = holds($entries[1]);
check('the log counts the files with the record that they went with', array(holds($entries[0]), $size[0], $size[1] > 0), array(array(0, 0), 2, true));
check('and with the one they are kept for, once that is deleted for good', array(purged($entries[1]), holds($entries[0]), holds($entries[1])), array(0, $size, array(0, 0)));
check('which comes back with them', array(undone($entries[0]), shows($en)), array(true, 'a ford'));

// --- Cropped in one language while the record in another is in quarantine ------------------------------------------------------
list($en, $de) = spoken('cliff', 'a cliff');
$first = unused($en);
crop($de, 'cliff');
check('a record that was given the crop in the bin is deleted for good with its clean-up, and the crop stays', array(purged($first), get_post($en), shows($de), count(on_disk('cliff'))), array(0, null, 'cliff, cropped', 3));
check('and once the last record goes for good, nothing stays on disk', array(purged(unused($de)) > 0, get_post($de), on_disk('cliff')), array(true, null, array()));

list($en, $de) = spoken('crag', 'a crag');
$first = unused($en);
crop($de, 'crag');
$second = unused($de);
check('with both in quarantine, either comes back with the crop when the other is deleted for good', array(purged($first), get_post($en), undone($second), shows($de)), array(0, null, true, 'crag, cropped'));
check('and then too the last takes everything along', array(purged(unused($de)) > 0, on_disk('crag')), array(true, array()));

list($en, $de) = spoken('fell', 'a fell');
$first = unused($en);
$in_step = $GLOBALS['stub']['in_step'];
$GLOBALS['stub']['in_step'] = array(); // a translation plugin that doesn't repeat a crop
crop($de, 'fell');
$second = unused($de);
check('where the crop isn\'t repeated, the first file has gone with the later record, and undo says whose turn it is', strpos(refusal($first), 'a later clean-up (fell-e1700000000001.jpg) put its file') !== false, true);
check('or comes back when that one is deleted for good', array(purged($second), undone($first), shows($en)), array(0, true, 'a fell'));

/** What an image's details list, and whether it is on disk. */
$whole = static function (int $id) use ($uploads): bool {
    foreach (call('attachment_files', $id) as $file) {
        if (!is_file($file)) {
            return false;
        }
    }
    return shows($id) !== '';
};
list($en, $de) = spoken('tor', 'a tor');
$GLOBALS['stub']['in_step'] = array();
crop($de, 'tor');
unused($en);
check('a record that was cropped keeps every file it still lists when the other one goes', array(get_post_status($en), $whole($de), count(on_disk('tor'))), array('trash', true, 3));
$GLOBALS['stub']['in_step'] = $in_step;

list($en, $de) = spoken('scar', 'a scar');
$first = unused($en);
crop($de, 'scar');
$GLOBALS['stub']['in_step'] = array();
file_put_contents($uploads . '/2024/05/scar-e1700000000002.jpg', 'scar, cropped again');
update_post_meta($de, '_wp_attached_file', '2024/05/scar-e1700000000002.jpg');
$GLOBALS['stub']['in_step'] = $in_step;
purged($first);
check('also when that one had been given an earlier crop in the bin, and is deleted for good', array(get_post($en), $whole($de), is_file($uploads . '/2024/05/scar.jpg')), array(null, true, true));

list($en, $de) = spoken('dale', 'a dale');
$first = unused($en);
$meta = get_post_meta($de, '_wp_attachment_metadata', true);
$meta['sizes'] = array('medium' => array('file' => 'dale-400x250.jpg', 'width' => 400, 'height' => 250)); // a new theme, and its sizes made
rename($uploads . '/2024/05/dale-300x200.jpg', $uploads . '/2024/05/dale-400x250.jpg');
update_post_meta($de, '_wp_attachment_metadata', wp_slash($meta));
check('a record whose sizes were made again while it was in quarantine comes back with those', array(undone($first), $whole($en), details($en) === details($de)), array(true, true, true));

// --- What 1.3.4 did to the records in other languages ---------------------------------------------------------------------------------
list($en, $de, $fr) = spoken('path', 'a path', array('en', 'de', 'fr'));
$was = details($en);
$entries = array(unused($en), unused($fr));
$wpdb->update('wp_honeill_mdm_cleanup_parts', array('place' => '', 'data' => call('pack_data', array('meta' => array()) + call('part_data', part_rows($entries[1])[0]))), array('cleanup_id' => $entries[1])); // it had none left when it went
delete_post_meta($de, '_wp_attached_file');
delete_post_meta($de, '_wp_attachment_metadata');
$healthy = spoken('fine', 'nothing wrong with it');
unused($healthy[0]);
/** What 1.3.4 left of a record when the one in another language went. */
$bare = static function (int $id): void { delete_post_meta($id, '_wp_attached_file'); delete_post_meta($id, '_wp_attachment_metadata'); };
$in_step = $GLOBALS['stub']['in_step'];
$GLOBALS['stub']['in_step'] = array();
list($one, $lost) = spoken('lane', 'a lane'); // then a disk clean-up took its file, which no record named any more
unused($one);
$bare($lost);
$disk = call('open_entry', 'disk', 0, '2024/05');
foreach (array('lane.jpg', 'lane-300x200.jpg') as $file) {
    call('bump_entry', $disk, 0, 1, 0, call('quarantine_file', $disk, 0, $uploads . '/2024/05/' . $file));
}
list($one, $binned) = spoken('gate', 'a gate'); // this one is in WordPress's own bin
unused($one);
$bare($binned);
$wpdb->update('wp_posts', array('post_status' => 'trash'), array('ID' => $binned));
list($one, $left) = spoken('wall', 'a wall'); // and here the other has been deleted for good since
$wpdb->update('wp_posts', array('guid' => 'http://example.test/wp-content/uploads/2024/05/wall.jpg'), array('ID' => $left)); // before the site had https
purged(unused($one));
$bare($left);
$elsewhere = make_attachment('2024/05/remote.jpg', 'a picture that another site shows');
$wpdb->update('wp_posts', array('guid' => 'https://pictures.test/wp-content/uploads/2024/05/wall.jpg'), array('ID' => $elsewhere));
$bare($elsewhere);
$lost_for_good = make_attachment('2024/05/ruin.jpg', 'a ruin');
$wpdb->update('wp_posts', array('guid' => 'https://example.test/wp-content/uploads/2024/05/ruin.jpg'), array('ID' => $lost_for_good));
$bare($lost_for_good);
purged(unused(make_attachment('2024/05/ruin.jpg', 'a ruin'))); // the file went with this one
$GLOBALS['stub']['in_step'] = $in_step;
update_option('honeill_mdm_version', '1.3.4');
Honeill_MDM::maybe_upgrade();
check('the update gives a record in another language its file details back', array(shows($de), details($de) === $was, get_option('honeill_mdm_version'), in_array('translations_mended', $GLOBALS['stub']['logged'], true), shows($healthy[1])), array('a path', true, HONEILL_MDM_VERSION, true, 'nothing wrong with it'));
check('its file comes back from the disk clean-up that took it, one in WordPress\'s bin gets its details too, and so does one whose other record has gone for good', array(shows($lost), holds($disk), details($binned)[0], shows($left)), array('a lane', array(0, 0), '2024/05/gate.jpg', 'a wall'));
check('but none that shows a picture from another site, or whose file has gone too', array(details($elsewhere), details($lost_for_good)), array(array('', ''), array('', '')));
check('and the ones in quarantine come back whole', array(undone($entries[1]), shows($fr), details($fr) === $was, undone($entries[0]), shows($en)), array(true, 'a path', true, true, 'a path'));

// --- A record that goes while its file is to stay -------------------------------------------------------------------------------------
list($parent, $small) = imported('dune');
list($other, $tiny) = imported('reef');
$GLOBALS['languages'] += array($parent => 'en', $small => 'en', $other => 'en', $tiny => 'en');
update_post_meta($small, '_wp_attached_file', $uploads . '/2024/05/dune-150x150.jpg'); // an old import, or a site that was moved
call('run_family_task', (string) $parent, 'keep');
check('one with a full path in its details comes back like any other', array(undone(newest()), stands($small)), array(true, true));
call('run_family_task', (string) $other, 'keep');
$first = newest();
$second = call('open_entry', 'disk', 0, '2024/05');
call('quarantine_file', $second, 0, $uploads . '/2024/05/reef-150x150.jpg');
check('when a later clean-up has its file, undo says which to undo first', array(strpos(refusal($first), 'a later clean-up (2024/05) put its file') !== false, undone($second), undone($first), stands($tiny)), array(true, true, true, true));

$original = make_attachment('2024/05/weir.jpg', 'a weir', array('small' => array('file' => 'weir-150x150.jpg', 'width' => 150, 'height' => 150)));
$small = make_attachment('2024/05/weir-150x150.jpg', 'a weir, small');
delete_post_meta($small, '_wp_attachment_metadata');
update_post_meta($small, '_honeill_mdm_variant_of', (string) $original);
$GLOBALS['languages'] += array($original => 'en', $small => 'en');
call('run_family_task', (string) $original, 'keep');
wp_delete_attachment($original, true);
check('an original that is deleted for good in WordPress takes all of its sizes along', array(is_file($uploads . '/2024/05/weir.jpg'), is_file($uploads . '/2024/05/weir-150x150.jpg'), strpos(refusal(newest()), 'has gone') !== false), array(false, false, true));

// --- Imported thumbnails ----------------------------------------------------------------------------------------------------------------
$small = static function (string $name, string $language): int {
    $id = make_attachment("2024/05/{$name}-150x150.jpg", "{$name}, small");
    delete_post_meta($id, '_wp_attachment_metadata');
    $GLOBALS['languages'][$id] = $language;
    return $id;
};
list($en, $de) = spoken('barn', 'a barn');
$german = $small('barn', 'de');
check('the original of a thumbnail is the record in its own language', array($de !== $en, call('find_variant_parent', $german)), array(true, (string) $de));
list($small_en, $small_de) = spoken('barn-150x150', 'a barn, small');
foreach (array($small_en => $en, $small_de => $de, $german => $de) as $id => $original) {
    $wpdb->delete('wp_postmeta', array('post_id' => $id, 'meta_key' => '_wp_attachment_metadata'));
    update_post_meta($id, '_honeill_mdm_variant_of', (string) $original);
}
wp_delete_attachment($german, true);
file_put_contents($uploads . '/2024/05/barn-150x150.jpg', 'a barn, small');
$page = array(add_page('[gallery ids="' . $small_en . '"]'), add_page('[gallery ids="' . $small_de . '"]'));
$entries = array();
foreach (array($en, $de) as $original) {
    call('file_twins', true);
    call('run_family_task', (string) $original, 'delete');
    $entries[] = newest();
}
check('thumbnails go language by language, and their file with the last', array(array_map('page', $page), is_file($uploads . '/2024/05/barn-150x150.jpg')), array(array("[gallery ids=\"{$en}\"]", "[gallery ids=\"{$de}\"]"), false));
check('undoing the first clean-up alone leaves no page without its picture', array(undone($entries[0]), shows($small_en), page($page[0])), array(true, 'a barn, small', "[gallery ids=\"{$small_en}\"]"));
check('and with the second undone all is as it was', array(undone($entries[1]), shows($small_de), page($page[1])), array(true, 'a barn, small', "[gallery ids=\"{$small_de}\"]"));

$english_only = make_attachment('2024/05/mill.jpg', 'a mill');
$GLOBALS['languages'][$english_only] = 'en';
call('file_twins', true);
$german = $small('mill', 'de');
$page = add_page('[gallery ids="' . $german . '"]');
check('one that has no original in its language isn\'t an imported thumbnail', call('find_variant_parent', $german), 'none');
update_post_meta($german, '_honeill_mdm_variant_of', (string) $english_only);
call('run_family_task', (string) $english_only, 'delete');
check('and stays where 1.3.4 had listed it as one: it is checked again', array(shows($german), page($page), get_post_meta($german, '_honeill_mdm_variant_of', true)), array('mill, small', '[gallery ids="' . $german . '"]', ''));

// --- The database doesn't answer --------------------------------------------------------------------------------------------------------------
$failing = static function (string $reads, callable $do) {
    $GLOBALS['wpdb']->fail_reads_of = $reads;
    $result = $do();
    $GLOBALS['wpdb']->fail_reads_of = '';
    return $result;
};
$who_needs_it = 'AND bytes = 0 AND object_id <>';
list($en, $de, $fr) = spoken('fog', 'a fog', array('en', 'de', 'fr'));
$first = unused($en);
$second = unused($de);
wp_delete_attachment($fr, true); // the English one has the file from here on
$failing($who_needs_it, static function () use ($first): void { purged($first); });
check('a file goes with the last record of it when the database says that nobody else needs it, not when it can\'t say', array(shows($en), get_post_status($en), entry_row($first)->state, on_disk('fog') !== array()), array('', 'trash', 'active', true));
purged($first);
check('and the next day it is there for the one that can still come back', array(entry_row($first)->state, undone($second), shows($de)), array('final', true, 'a fog'));
list($en, $de) = spoken('haze', 'a haze');
$entry = unused($en);
$failing($who_needs_it, static function () use ($de): void { wp_delete_attachment($de, true); });
check('nor when WordPress deletes that one', array(get_post($de), undone($entry), shows($en)), array(null, true, 'a haze'));
list($en, $de) = spoken('mist', 'a mist');
$first = unused($en);
$second = unused($de);
$failing("AND state = 'held' AND id < ", static function () use ($second): void { purged($second); });
$said = $failing("AND state = 'held' AND id > ", static function () use ($first): string { return refusal($first); });
check('one in quarantine keeps its file too, and undo that can\'t find out where that is says so', array(entry_row($second)->state, strpos($said, 'the database didn\'t answer') !== false, undone($first), shows($en)), array('active', true, true, 'a mist'));
list($en, $de) = spoken('rain', 'some rain');
$first = unused($en);
$second = unused($de);
$GLOBALS['wpdb']->fail_queries_matching = 'SET bytes = CASE';
purged($second);
$GLOBALS['wpdb']->fail_queries_matching = '';
check('and when the file can\'t be put down to the other one', array(entry_row($second)->state, undone($first), shows($en)), array('active', true, 'some rain'));

list($en, $de, $fr) = spoken('sleet', 'some sleet', array('en', 'de', 'fr'));
$first = unused($en);
$second = unused($de);
wp_delete_attachment($fr, true); // the English one has the file from here on, and the German one needs it kept
$failing("AND state = 'held' AND id > ", static function () use ($first): void { purged($first); });
check('and when it can\'t say whether that one went with a file of its own', array(entry_row($first)->state, on_disk('sleet') !== array(), purged($first), undone($second), shows($de)), array('active', true, 0, true, 'some sleet'));

list($en) = spoken('dew', 'some dew', array('en'));
$entry = unused($en);
$wpdb->update('wp_posts', array('post_status' => 'inherit'), array('ID' => $en)); // out of the bin, by something that knows nothing of its files
$said = array();
foreach (array("SELECT * FROM wp_posts WHERE ID = {$en}", 'AND summary LIKE') as $question) {
    $GLOBALS['wpdb']->fail_reads_of = $question;
    $part = part_rows($entry)[0];
    $said[] = $question === 'AND summary LIKE' ? call('missing_or_later', $uploads . '/2024/05/dew.jpg', $part) : call('restore_problem', $part);
    $GLOBALS['wpdb']->fail_reads_of = '';
}
check('one that something took out of the bin waits for its files until the database can say that it is there', array($said, purged($entry), shows($en), entry_row($entry)->state), array(array('unanswered', 'unanswered'), 0, 'some dew', 'final'));

list($en, $de, $fr) = spoken('hail', 'some hail', array('en', 'de', 'fr'));
$first = unused($en);
$second = unused($de);
wp_delete_attachment($fr, true);
$GLOBALS['stub']['broken_neighbour'] = true;
$freed = array(purged($first), purged($second));
list($en) = spoken('rime', 'some rime', array('en'));
$entry = unused($en);
$gone = array(get_post_status($en), on_disk('rime'));
$back = undone($entry);
unset($GLOBALS['stub']['broken_neighbour']);
check('but a query of another plugin\'s that fails whenever details are read is no reason to wait', array(entry_row($first)->state, entry_row($second)->state, max($freed) > 0, on_disk('hail')), array('final', 'final', true, array()));
check('nor to leave an image where it is that is to go, or to keep one that is to come back', array($gone, $back, shows($en)), array(array('trash', array()), true, 'some rime'));

// --- A later upload under a name that was free ------------------------------------------------------------------------------------------------
list($one, $twin) = spoken('wold', 'a wold');
$GLOBALS['stub']['in_step'] = array();
crop($one, 'wold');
$first = unused($one); // without the first picture, which the other one has
wp_delete_attachment($twin, true);
$later = make_attachment('2024/05/wold.jpg', 'another wold');
$wpdb->update('wp_posts', array('post_date_gmt' => gmdate('Y-m-d H:i:s', time() + 60)), array('ID' => $later));
$second = unused($later);
$held = holds($second);
check('an image that comes back doesn\'t bring home the picture that has had the name since', array(undone($first), shows($one), holds($second) === $held, on_disk('wold'), undone($second), shows($later)), array(true, 'wold, cropped', true, array('wold-e1700000000001.jpg'), true, 'another wold'));

// --- The plugin is deleted -----------------------------------------------------------------------------------------------------------------
list($alone, $gone) = spoken('oak', 'an oak');
unused($alone);
wp_delete_attachment($gone, true); // its record in quarantine has the file now
list($binned, $cropped) = spoken('elm', 'an elm');
unused($binned);
crop($cropped, 'elm'); // and this one has the crop that the one in the library shows
list($once, $twice) = spoken('yew', 'a yew');
unused($once);
crop($twice, 'yew'); // repeated on the one in the bin
$GLOBALS['stub']['in_step'] = array();
file_put_contents($uploads . '/2024/05/yew-e1700000000002.jpg', 'yew, cropped again');
update_post_meta($twice, '_wp_attached_file', '2024/05/yew-e1700000000002.jpg'); // and this isn't
update_post_meta($twice, '_wp_attachment_backup_sizes', array('full-orig' => array('file' => 'yew.jpg'), 'full-1700000000002' => array('file' => 'yew-e1700000000001.jpg')));
$ash = make_attachment('2024/05/ash.jpg', 'an ash', array('square' => array('file' => 'ash-square.jpg', 'width' => 200, 'height' => 200)));
$items = array();
foreach (array('ash-300x200.jpg', 'ash-square.jpg') as $file) { // each an item of the library twice: an import that ran two times
    foreach (array(0, 1) as $time) {
        $wpdb->insert('wp_posts', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => $file));
        $items[$file][] = (int) $wpdb->insert_id;
        update_post_meta((int) $wpdb->insert_id, '_wp_attached_file', '2024/05/' . $file);
    }
    unused($items[$file][0]);
    wp_delete_attachment($items[$file][1], true); // so the first one is the last of the two, with the file on record
}
$again = array(details($items['ash-300x200.jpg'][0])[0], details($items['ash-square.jpg'][0])[0]);
define('WP_UNINSTALL_PLUGIN', 'honeill-media-duplicate-manager/honeill-media-duplicate-manager.php');
define('WP_PLUGIN_DIR', $uploads);
function is_multisite(): bool { return false; }
function wp_unschedule_hook(string $hook): void {}
function delete_metadata(...$a): bool { return true; }
require dirname(__DIR__) . '/uninstall.php';
check('deleting the plugin leaves none of its records in the bin: one takes its files along, unless another record has any of them', array(get_post($alone), on_disk('oak'), get_post($binned), $whole($cropped), get_post($once), $whole($twice)), array(null, array(), null, true, null, true));

check('nor does it take a size from the image that shows it, which an item had on record too', array($again, get_post($items['ash-300x200.jpg'][0]), get_post($items['ash-square.jpg'][0]), $whole($ash)), array(array('2024/05/ash-300x200.jpg', '2024/05/ash-square.jpg'), null, null, true));

echo $failures ? "\n{$failures} check(s) of a library in several languages failed.\n" : "\nAll checks of a library in several languages passed.\n";
exit($failures ? 1 : 0);
