<?php
/**
 * Checks for what somebody else does while the plugin is at work: another person, another tab, a background run, or the
 * request simply ending. Each fault here was seen on a real site with two people at once. With real files and SQLite for
 * the database (harness.php). Run: php tests/meanwhile.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';
require __DIR__ . '/wp-cli-stubs.php';
require dirname(__DIR__) . '/includes/cli.php';

// --- Nobody has opened an admin page yet ------------------------------------------------------------------------------
update_option('honeill_mdm_version', '1.3.4');
update_option('honeill_mdm_delete_mode', 'delete');
new Honeill_MDM_CLI();
Honeill_MDM_Fingerprints::install();
update_option('honeill_mdm_fingerprints_moved', array('done' => time()));
list($keep, $copy) = pair('early');
check('a merge asked for by WP-CLI works before any admin page has been opened', array(merge($keep, array($copy))['done'], call('undo_entry', newest())['done'], stands($copy)), array(1, true, true));

// --- A person and a merge want the same image ---------------------------------------------------------------------------
list($keep, $copy) = pair('wanted');
$page = add_page('<img class="wp-image-' . $copy . '" src="' . UPLOADS . '2024/05/wanted-copy1.jpg">');
update_post_meta($keep, '_honeill_mdm_usage', '0');
$wpdb->before_turn = static function () use ($keep, $copy): void { merge($keep, array($copy)); };
$result = call('delete_unused', array($keep));
check('an image that a merge moves references to while its deletion waits for its turn stays', array($result['deleted'], stands($keep), strpos(page($page), "wp-image-{$keep}") !== false), array(array(), true, true));
$wpdb->locked_by_other = true;
update_post_meta($keep, '_honeill_mdm_usage', '0');
$result = call('delete_unused', array($keep));
$wpdb->locked_by_other = false;
check('one whose turn doesn\'t come is left alone, and the screen says why', array($result['failed'], stands($keep), strpos(call('delete_unused_message', $result), 'at work') !== false), array(1, true, true));

// --- Between two steps of a "Merge all" run ---------------------------------------------------------------------------------
list($parent, $child) = imported('between');
$page = add_page('<img class="wp-image-' . $child . '" src="' . UPLOADS . '2024/05/between-150x150.jpg">');
$text = page($page);
list($keep, $copy) = pair('earlier');
update_option('honeill_mdm_delete_mode', 'repoint');
$shown = add_page('<img class="wp-image-' . $copy . '">');
merge($keep, array($copy));
$safe = newest();
update_option('honeill_mdm_delete_mode', 'delete');
file_put_contents($uploads . '/2024/05/between-loose.jpg', 'no attachment');
update_option('honeill_mdm_folders', array('stack' => array(), 'top' => array(), 'finished' => time(), 'media' => array(), 'dirs' => array('2024/05' => array('copy' => array(0, 0), 'sidecar' => array(0, 0), 'orphan' => array(1, 13)))));
foreach (array('running', 'paused') as $state) {
    update_option('honeill_mdm_job', array('kind' => 'merge', 'state' => $state, 'run' => 'a run', 'user' => 7));
    $family = call('run_family_task', (string) $parent, 'delete');
    $undo = call('undo_entry', $safe);
    $disk = call('disk_clean_run', 'orphan', microtime(true) + 5);
    check("while a run is {$state}, nothing else moves references or counts on them: not a clean-up of thumbnails, an undo or the disk clean-up", array($family['type'], page($page) === $text, stands($child), $undo['done'], page($shown), $disk['stalled'], is_file($uploads . '/2024/05/between-loose.jpg')), array('error', true, true, false, '<img class="wp-image-' . $keep . '">', true, true));
    check('and each says what it is waiting for', array(strpos($family['message'], '"Merge all"') !== false, strpos($undo['text'], '"Merge all"') !== false, strpos($disk['text'], '"Merge all"') !== false), array(true, true, true));
}
delete_option('honeill_mdm_job');
call('run_family_task', (string) $parent, 'delete');
check('afterwards they do what they were asked', array(page($page), call('undo_entry', $safe)['done'], page($shown), call('disk_clean_run', 'orphan', microtime(true) + 5)['left'], is_file($uploads . '/2024/05/between-loose.jpg')), array('<img class="wp-image-' . $parent . '" src="' . UPLOADS . '2024/05/between.jpg">', true, '<img class="wp-image-' . $copy . '">', 0, false));

list($keep, $copy) = pair('by-command');
$turns = new ReflectionProperty('Honeill_MDM', 'turns');
$turns->setAccessible(true);
$state = array();
$during = array();
do {
    $args = array(&$state, 0.0);
    $step = (new ReflectionMethod('Honeill_MDM', 'cli_merge_step'))->invokeArgs(null, $args);
    $during[] = array(!empty($state['batch']), $turns->getValue());
} while (!$step['finished'] && count($during) < 500);
check('a run by WP-CLI keeps its turn from step to step while a batch is under way, and not after', array(in_array(array(true, 1), $during, true), array_filter($during, static function (array $now): bool { return $now[1] !== (int) $now[0]; }), get_post_status($copy)), array(true, array(), 'trash'));

$wpdb->locked_by_other = true;
$state = array();
$args = array(&$state);
$step = (new ReflectionMethod('Honeill_MDM', 'cli_merge_step'))->invokeArgs(null, $args);
$wpdb->locked_by_other = false;
check('and starts nothing while something else has it', array($step['finished'], $step['result'], $state), array(false, null, array()));

// --- Two clean-ups of the same image -------------------------------------------------------------------------------------------
list($keep, $copy) = pair('both');
merge($keep, array($copy));
$entry = newest();
age_entry($entry, 300);
$wpdb->before_turn = static function () use ($entry): void { call('undo_entry', $entry); };
$result = call('purge_entries', (string) $entry, microtime(true) + 5);
check('"Delete for good now" finds the clean-up undone when its turn comes, and leaves it at that', array($result['closed'], entry_row($entry)->state, stands($copy)), array(0, 'undone', true));

list($first, $middle, $last) = pair('chain', 2);
add_page('<img class="wp-image-' . $middle . '">');
setting('acme_shows', serialize(array('logo' => $middle)));
merge($first, array($middle));
$one = newest();
delete_option('acme_shows');
merge($last, array($middle));
$two = newest();
$undo = call('undo_entry', $one);
check('a clean-up whose image a later one put in quarantine says which to undo first', array($one === $two, $undo['done'], strpos($undo['text'], '(chain-copy2.jpg)') !== false, call('undo_entry', $two)['done'], call('undo_entry', $one)['done']), array(false, false, true, true, true));

// --- A file that starts to be used after it was looked up -----------------------------------------------------------------------------
/** A clean-up of four loose files that has looked them all up and moved the first. @return callable Which of them are still there. */
function part_way(string $name): callable
{
    global $uploads;
    delete_option('honeill_mdm_disk_clean');
    array_map('unlink', glob($uploads . '/2024/05/*-[1-4].jpg'));
    foreach (range(1, 4) as $n) {
        file_put_contents($uploads . "/2024/05/{$name}-{$n}.jpg", 'no attachment');
    }
    $left = static function () use ($uploads, $name): array { return array_values(array_filter(range(1, 4), static function (int $n) use ($uploads, $name): bool { return is_file($uploads . "/2024/05/{$name}-{$n}.jpg"); })); };
    for ($i = 0; $i < 50 && count($left()) === 4; $i++) {
        call('disk_clean_run', 'orphan', microtime(true) - 1);
    }
    return $left;
}
function carry_on(): array { for ($i = 0; $i < 20 && (call('disk_clean_run', 'orphan', microtime(true) + 5)['left'] ?? 0) > 0; $i++); return get_option('honeill_mdm_disk_clean'); }
function link_to(string $file): string { return '<a href="' . UPLOADS . "2024/05/{$file}\">"; }
$left = part_way('saved');
$was = $left();
add_page(link_to('saved-2.jpg'));
field(add_page('a page'), 'brochure', UPLOADS . '2024/05/saved-3.jpg');
$job = carry_on();
check('files that a page or a field started to link to while a disk clean-up was under way stay, and the rest go', array($was, $left(), $job['moved'], $job['linked']), array(array(2, 3, 4), array(2, 3), 2, 2));
$left = part_way('waited');
setting('acme_brochure', UPLOADS . '2024/05/waited-2.jpg');
$job = get_option('honeill_mdm_disk_clean');
$job['pass']['done'] -= 10 * MINUTE_IN_SECONDS;
update_option('honeill_mdm_disk_clean', $job);
$job = carry_on();
check('one that is carried on later looks everything up again', array($left(), $job['moved'], $job['linked']), array(array(2), 3, 1));
$left = part_way('undone');
list($keep, $copy) = pair('linked');
setting('acme_brochure', UPLOADS . '2024/05/undone-2.jpg');
$row = $wpdb->get_row("SELECT * FROM wp_options WHERE option_name = 'acme_brochure'");
$entry = call('open_entry', 'merge', 0, 'by somebody else, long ago');
prop('entry', $entry);
call('note_change', 'options', (int) $row->option_id, 'acme_brochure', null, $row->option_value, 'nothing', false);
prop('entry', 0);
$wpdb->update('wp_options', array('option_value' => 'nothing'), array('option_name' => 'acme_brochure'));
$job = get_option('honeill_mdm_disk_clean');
$job['pass'] = call('new_file_pass', $job);
call_ref('file_pass', $job['pass'], 0.0);
$job['pass']['done'] = time();
update_option('honeill_mdm_disk_clean', $job);
$undo = call('undo_entry', $entry);
$job = carry_on();
check('and one during which an undo has put a link back', array($undo['done'], $left(), $job['moved'], $job['linked']), array(true, array(2), 3, 1));
delete_option('acme_brochure');
$left = part_way('merged');
setting('acme_brochure', UPLOADS . '2024/05/merged-2.jpg');
$entry = call('open_entry', 'merge', 0, 'by somebody else');
call('add_part', $entry, 'change', 'done', 0, 'options:acme_brochure', 0, '', array());
$job = carry_on();
check('and so does one that another clean-up has moved links during', array($left(), $job['moved'], $job['linked']), array(array(2), 3, 1));
delete_option('acme_brochure');

list($keep, $first, $second) = pair('featured', 2);
$page = add_page('a page that somebody saved long ago');
$GLOBALS['stub']['meanwhile'] = static function (int $id) use ($page, $first, $second): void {
    if ($id === $first) {
        field($page, '_thumbnail_id', (string) $second); // set by itself, without the page being saved
        prop('fresh', array('counts' => array(), 'where' => array(), 'again' => 0.0)); // as if a moment had gone by
    }
};
$result = merge($keep, array($first, $second));
unset($GLOBALS['stub']['meanwhile']);
check('a copy that becomes a page\'s featured image while the one before it goes stays', array($result['done'], $result['skipped'], stands($second)), array(1, array('stillused' => 1), true));

list($keep, $first, $second) = pair('gallery', 2);
$pages = array(add_page('a page'), add_page('a product'));
field($pages[0], '_thumbnail_id', (string) $keep);
field($pages[1], '_product_image_gallery', (string) $keep);
foreach (array('_thumbnail_id' => (string) $second, '_product_image_gallery' => $keep . ',' . $second) as $field => $value) {
    $GLOBALS['stub']['meanwhile'] = static function (int $id) use ($first, $field, $value): void {
        if ($id === $first) {
            $GLOBALS['wpdb']->update('wp_postmeta', array('meta_value' => $value), array('meta_key' => $field)); // the row stays the same one
            prop('fresh', array('counts' => array(), 'where' => array(), 'again' => 0.0));
        }
    };
    $result = merge($keep, array($first, $second));
    unset($GLOBALS['stub']['meanwhile']);
    check("nor does one that {$field} is changed to, in a page that isn\'t saved", array($result['done'], $result['skipped'], stands($second)), array(1, array('stillused' => 1), true));
    call('undo_entry', newest());
    $wpdb->update('wp_postmeta', array('meta_value' => (string) $keep), array('meta_key' => $field));
}

// --- A file that another image has on record, though no page names it ---------------------------------------------------------------------
$size = static function (string $file, int $width = 400): array { return array('file' => $file, 'width' => $width, 'height' => (int) ($width * 0.75)); };
/** An item in the library made of a file that is there already, as an import makes them. */
$item = static function (string $file) use ($wpdb): int {
    $wpdb->insert('wp_posts', array('post_type' => 'attachment', 'post_status' => 'inherit', 'post_title' => $file));
    $id = (int) $wpdb->insert_id;
    update_post_meta($id, '_wp_attached_file', '2024/05/' . $file);
    fp_set($id, array('sha256' => hash('sha256', $file)));
    return $id;
};
/** Which files that an image has on record aren't there. @return string[] */
$missing = static function (int $id): array { return array_values(array_map('basename', array_filter(call('attachment_files', $id), static function (string $file): bool { return !is_file($file); }))); };
$shore = make_attachment('2024/05/shore-scaled.jpg', 'a shore', array('card' => $size('shore-400x300.jpg'), 'square' => $size('shore-square.jpg')), 'shore.jpg');
foreach (array('shore-400x300.jpg', 'shore-square.jpg', 'shore.jpg') as $file) {
    $id = $item($file);
    update_post_meta($id, '_honeill_mdm_usage', '0');
    $gone = call('delete_unused', array($id))['deleted'];
    $unused = array($gone === array($id), get_post_status($id), $missing($shore), call('undo_entry', newest())['done'], stands($id));
    $bytes = (string) file_get_contents($uploads . '/2024/05/' . $file);
    $other = make_attachment('2024/05/other-' . $file, $bytes);
    foreach (array($id, $other) as $twin) {
        fp_set($twin, array('sha256' => hash('sha256', $bytes)));
    }
    check("an item that an import made of {$file} goes, as unused or into a copy of it, and the image keeps that file", array($unused, merge($other, array($id))['done'], get_post_status($id), $missing($shore)), array(array(true, 'trash', array(), true, true), 1, 'trash', array()));
}
$id = $item('shore-400x300.jpg');
update_post_meta($shore, '_honeill_mdm_usage', '0');
call('delete_unused', array($shore));
check('and the item keeps it when the image goes, with all its other files', array(stands($id), files_in($uploads . '/2024/05') === array_values(array_filter(files_in($uploads . '/2024/05'), static function (string $file): bool { return !preg_match('/^shore/', $file) || $file === 'shore-400x300.jpg'; }))), array(true, true));

$bay = make_attachment('2024/05/bay.jpg', 'a bay');
$id = $item('bay-300x200.jpg');
$entries = array();
foreach (array($bay, $id) as $goes) { // the image first, so its size goes with the item
    update_post_meta($goes, '_honeill_mdm_usage', '0');
    call('delete_unused', array($goes));
    $entries[] = newest();
}
$undo = call('undo_entry', $entries[0]);
check('an image that comes back alone brings the size along that the item had taken, and the item can still come back', array($undo['done'], $missing($bay), (int) entry_row($entries[1])->files, call('undo_entry', $entries[1])['done'], stands($id)), array(true, array(), 0, true, true));

wp_delete_attachment($id, true);
file_put_contents($uploads . '/2024/05/bay-300x200.jpg', 'a bay, small');
$ids = array($item('bay-300x200.jpg'), $bay);
foreach ($ids as $goes) {
    update_post_meta($goes, '_honeill_mdm_usage', '0');
}
call('delete_unused', $ids);
$entries = array(newest() - 1, newest());
check('the two of them taken away together, the item first, come back whichever is undone first', array(call('undo_entry', $entries[1])['done'], $missing($bay), call('undo_entry', $entries[0])['done'], stands($ids[0])), array(true, array(), true, true));

/** Taken away as until 1.3.4: with these files, whoever else had them on record. @return int The entry in the log. */
$took = static function (int $id, array $files) use ($uploads): int {
    $entry = call('open_entry', 'unused', 0, $files[0]);
    $bytes = call('quarantine_attachment', $entry, $id, array_map(static function (string $file) use ($uploads): string { return $uploads . '/2024/05/' . $file; }, $files));
    call('bump_entry', $entry, 1, count($files), 0, $bytes);
    return $entry;
};
$holds = static function (int $entry): int { return (int) entry_row($entry)->files; };
$cove = make_attachment('2024/05/cove-scaled.jpg', 'a cove', array('square' => $size('cove-square.jpg')), 'cove.jpg');
$items = array($item('cove-square.jpg'), $item('cove.jpg'));
$entries = array($took($items[0], array('cove-square.jpg')), $took($items[1], array('cove.jpg')), call('open_entry', 'disk', 0, '2024/05'));
call('bump_entry', $entries[2], 0, 1, 0, call('quarantine_file', $entries[2], 0, $uploads . '/2024/05/cove-scaled-300x200.jpg')); // made again after the clean-up had listed it
list($keep, $copy) = pair('pier');
merge($keep, array($copy));
$entries[] = newest();
$old = $item('quay-300x200.jpg');
file_put_contents($uploads . '/2024/05/quay-300x200.jpg', 'a size of a quay that is no longer there');
$entries[] = $took($old, array('quay-300x200.jpg'));
$quay = make_attachment('2024/05/quay.jpg', 'another quay, uploaded since');
$wpdb->update('wp_posts', array('post_date_gmt' => gmdate('Y-m-d H:i:s', time() + 60)), array('ID' => $quay));
unlink($uploads . '/2024/05/quay-300x200.jpg');
$was = array(count($missing($cove)), array_map($holds, $entries));
update_option('honeill_mdm_version', '1.3.4');
age_entry($entries[0], 300, true);
$wpdb->locked_by_other = true;
call('purge_expired');
$waited = array(entry_row($entries[0])->state, get_option('honeill_mdm_version'));
$wpdb->locked_by_other = false;
call('purge_expired');
check('an image that 1.3.4 took files from has them on the day of the update, before anything is deleted for good, whoever comes first', array($was, $waited, $missing($cove), entry_row($entries[0])->state, in_array('sizes_mended', $GLOBALS['stub']['logged'], true)), array(array(3, array(1, 1, 1, 2, 1)), array('active', '1.3.4'), array(), 'final', true));
check('a clean-up that nothing needs keeps what it holds, and so does one from before an image under the same name was uploaded', array(array_map($holds, array_slice($entries, 1)), $missing($quay), call('undo_entry', $entries[1])['done'], stands($items[1]), $missing($cove)), array(array(0, 0, 2, 1), array('quay-300x200.jpg'), true, true, array()));

$bight = array(make_attachment('2024/05/bight.jpg', 'a bight'), make_attachment('2024/05/bight2.jpg', 'another bight'), make_attachment('2024/05/bight3.jpg', 'a third'));
$entries = array();
foreach (array('bight', 'bight2', 'bight3') as $name) {
    $entries[] = $took($item($name . '-300x200.jpg'), array($name . '-300x200.jpg'));
}
$folder = $uploads . '/' . get_option('honeill_mdm_quarantine_dir') . '/' . call('part_data', part_rows($entries[1])[0])['token'];
rename($folder, $folder . '-not-copied-yet'); // the database of a moved site can be there before its files
$GLOBALS['stub']['thrower'] = $bight[2];
$GLOBALS['stub']['logged'] = array();
update_option('honeill_mdm_version', '1.3.4');
Honeill_MDM::maybe_upgrade();
unset($GLOBALS['stub']['thrower']);
rename($folder . '-not-copied-yet', $folder);
check('another plugin that can\'t cope with an image doesn\'t close the admin, and the log says that the repair was cut short', array(get_option('honeill_mdm_version'), $missing($bight[0]), in_array('mend_stopped', $GLOBALS['stub']['logged'], true)), array(HONEILL_MDM_VERSION, array(), true));
check('a file that isn\'t in its quarantine folder on the day of the update is still down as held', array($holds($entries[1]), $missing($bight[1]), call('undo_entry', $entries[1])['done'], $missing($bight[1])), array(1, array('bight2-300x200.jpg'), true, array()));
foreach (array_merge(array($cove, $quay, $items[1]), $bight) as $id) {
    wp_delete_attachment($id, true);
}

if (!is_file($uploads . '/2024/05/BAY.JPG')) { // not where the disk takes capitals for small letters
    foreach (array('BAY.JPG', 'BAY-300X200.JPG') as $file) {
        file_put_contents($uploads . '/2024/05/' . $file, 'by FTP');
    }
    $wpdb->db->exec('PRAGMA case_sensitive_like = OFF'); // as MySQL usually is
    foreach (array('copy', 'orphan') as $kind) {
        delete_option('honeill_mdm_disk_clean');
        for ($i = 0; $i < 20 && (call('disk_clean_run', $kind, microtime(true) + 5)['left'] ?? 0) > 0; $i++);
    }
    $wpdb->db->exec('PRAGMA case_sensitive_like = ON');
    check('a file whose name differs by capitals only is another file, and goes', array(is_file($uploads . '/2024/05/BAY.JPG'), is_file($uploads . '/2024/05/BAY-300X200.JPG'), $missing($bay)), array(false, false, array()));
}

list($keep, $copy) = pair('cliff');
$twin = $item('cliff-copy1.jpg');
update_post_meta($copy, '_wp_attachment_metadata', $details = array('file' => '2024/05/cliff-copy1.jpg', 'sizes' => array('medium' => $size('cliff-copy1-300x200.jpg', 300), 'old-theme' => $size('cliff-copy1-400x300.jpg'))));
file_put_contents($uploads . '/2024/05/cliff-copy1-400x300.jpg', 'a size of the old theme');
file_put_contents($uploads . '/2024/05/cliff-copy1-e1700000000001.jpg', 'a cliff, cropped');
update_post_meta($twin, '_wp_attached_file', '2024/05/cliff-copy1-e1700000000001.jpg');
update_post_meta($twin, '_wp_attachment_metadata', $details);
update_post_meta($twin, '_wp_attachment_backup_sizes', array('full-orig' => array('file' => 'cliff-copy1.jpg')));
$old = call('disk_clean_extras', $copy, 'sizes', wp_get_registered_image_subsizes());
delete_option('honeill_mdm_disk_clean');
for ($i = 0; $i < 20 && ($clean = call('disk_clean_run', 'sizes', microtime(true) + 5))['left'] > 0; $i++);
check('a clean-up of old sizes says that it leaves some for another item', array(strpos($clean['text'], '0 files moved') === 0, strpos($clean['text'], 'Files that another item in the media library has on record too were left') !== false), array(true, true));
check('a second record of an image that has been cropped keeps the sizes and the original it still lists', array($old, merge($keep, array($copy))['done'], get_post_status($copy), $missing($twin)), array(array(), 1, 'trash', array()));

foreach (array('copy' => 'made again', 'sizes' => 'registered again') as $kind => $what) {
    $ids = array();
    foreach (range(1, 4) as $n) {
        $ids[$n] = make_attachment("2024/05/{$kind}{$n}.jpg", "{$kind} {$n}", $kind === 'sizes' ? array('theme' => $size("{$kind}{$n}-400x300.jpg")) : array());
        file_put_contents($uploads . "/2024/05/{$kind}{$n}-400x300.jpg", 'a size of the old theme');
    }
    $left = static function () use ($uploads, $kind): int { return count(glob($uploads . "/2024/05/{$kind}[1-4]-400x300.jpg")); };
    delete_option('honeill_mdm_disk_clean');
    for ($i = 0; $i < 200 && $left() === 4; $i++) {
        call('disk_clean_run', $kind, microtime(true) - 1);
    }
    $was = $left();
    if ($kind === 'sizes') {
        $GLOBALS['stub']['sizes'] = array('theme' => array());
    } else {
        foreach ($ids as $n => $id) {
            $details = wp_get_attachment_metadata($id);
            $details['sizes']['theme'] = $size("{$kind}{$n}-400x300.jpg");
            update_post_meta($id, '_wp_attachment_metadata', wp_slash($details));
        }
    }
    for ($i = 0; $i < 20 && (call('disk_clean_run', $kind, microtime(true) + 5)['left'] ?? 0) > 0; $i++);
    unset($GLOBALS['stub']['sizes']);
    $sizes = array_filter($ids, static function (int $id): bool { return isset(wp_get_attachment_metadata($id)['sizes']['theme']); });
    check("sizes that are {$what} while a disk clean-up waits to be carried on stay, in the image's details too", array($was, $left(), count($sizes)), array(3, 3, $kind === 'sizes' ? 3 : 4));
}

// --- The daily job and a run that starts just then ----------------------------------------------------------------------------------------
$new = array('kind' => 'merge', 'state' => 'running', 'run' => 'new', 'user' => 8);
foreach (array('daily job' => static function (): void { call('forget_old'); }, 'eraser' => static function (): void { call('forget_runner', 7); }) as $what => $forgets) {
    update_option('honeill_mdm_job', array('kind' => 'merge', 'state' => 'done', 'run' => 'old', 'user' => 7));
    $GLOBALS['stub']['after_read']['honeill_mdm_job'] = static function () use ($new): void { update_option('honeill_mdm_job', $new); };
    $forgets();
    check("a run that starts while the {$what} forgets who ran the last one goes on", get_option('honeill_mdm_job'), $new);
}
delete_option('honeill_mdm_job');

// --- A request that ends half-way ------------------------------------------------------------------------------------------------------------
list($keep, $copy) = pair('halfway');
merge($keep, array($copy));
update_post_meta($copy, '_wp_trash_meta_time', time() - 40 * DAY_IN_SECONDS); // it ended as the copy reached the bin
call('mend_cut_short');
check('a copy that had just reached the bin comes off WordPress\'s own emptying of it, and can still come back', array(metadata_exists('post', $copy, '_wp_trash_meta_time'), call('undo_entry', newest())['done'], stands($copy)), array(false, true, true));

list($keep, $copy) = pair('cropped');
$wpdb->after_log = static function (): void { throw new RuntimeException('The request ends here'); };
try {
    merge($keep, array($copy));
} catch (RuntimeException $e) {
    prop('turns', 0);
    prop('entry', 0);
}
file_put_contents($uploads . '/2024/05/cropped-e17.jpg', 'cropped by somebody');
update_post_meta($copy, '_wp_attached_file', '2024/05/cropped-e17.jpg');
age_entry(newest(), 20 * MINUTE_IN_SECONDS);
call('mend_cut_short');
check('one that was marked to go, stayed, and was cropped since keeps its new picture when that is put right', array(get_post_meta($copy, '_wp_attached_file', true), stands($copy)), array('2024/05/cropped-e17.jpg', true));

// --- What a cache or a restored backup says is there ----------------------------------------------------------------------------------------------
$folder = call('quarantine_dir');
$GLOBALS['stub']['stale']['honeill_mdm_quarantine_dir'] = true;
check('a request whose cache is from before the quarantine folder was made uses that folder, and makes no other', array(call('quarantine_dir'), count(glob($uploads . '/honeill-mdm-quarantine-*'))), array($folder, 1));

foreach (array('wp_honeill_media_fingerprints', 'wp_honeill_mdm_cleanups', 'wp_honeill_mdm_cleanup_parts') as $table) {
    $before = newest();
    $wpdb->db->exec("DROP TABLE {$table}");
    $GLOBALS['stub']['logged'] = array();
    Honeill_MDM::purge_expired();
    list($keep, $copy) = pair('after-' . strlen($table));
    check("the daily job makes {$table} again when a restored backup has lost it, and says so", array(in_array('tables_lost', $GLOBALS['stub']['logged'], true), merge($keep, array($copy))['done']), array(true, 1));
    if ($table === 'wp_honeill_mdm_cleanups') {
        check('a new clean-up then gets a number of its own, and none of an old one\'s parts', array(newest() > $before, array_unique(array_map(static function (object $part): int { return (int) $part->object_id; }, part_rows(newest())))), array(true, array($copy)));
    }
}
$GLOBALS['stub']['logged'] = array();
Honeill_MDM::purge_expired();
check('and finds nothing to do the next day', $GLOBALS['stub']['logged'], array());

// --- What a run keeps between its steps --------------------------------------------------------------------------------------------------------------
$ids = array();
foreach (range(1, 9) as $n) {
    $ids[] = make_attachment("2024/05/crowd-{$n}.jpg", "crowd {$n}");
}
foreach ($ids as $id) {
    $wpdb->db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 4900) INSERT INTO wp_postmeta (post_id, meta_key, meta_value) SELECT i, 'photo', '{$id}' FROM n");
}
$find = call('new_find_pass', $ids);
call_ref('run_find_pass', $find);
$lists = array_map(static function (int $id) use ($find) { return $find['rows'][$id]['wp_postmeta'] ?? null; }, $ids);
$kept = array_sum(array_map(static function ($rows): int { return is_array($rows) ? count($rows) : 0; }, $lists));
check('the rows noted for a batch stay few enough for one setting, however many there are, and a copy left out is searched for in full', array($kept <= 40000, $kept > 30000, in_array(false, $lists, true), in_array(null, $lists, true), strlen(serialize($find)) < 1000000), array(true, true, true, false, true));

check('the names WordPress takes out of the address are added to whatever another plugin left of the list', array(Honeill_MDM::forget_notice(null), Honeill_MDM::forget_notice(array('updated'))), array(array('honeill_mdm_notice', 'honeill_mdm_auto'), array('updated', 'honeill_mdm_notice', 'honeill_mdm_auto')));

echo $failures ? "\n{$failures} check(s) of what others do meanwhile failed.\n" : "\nAll checks of what others do meanwhile passed.\n";
exit($failures ? 1 : 0);
