<?php
/**
 * Checks for "Merge all" in batches (1.0.0): a batch must leave the site, the files and the clean-up log
 * exactly as merging the same copies one at a time does, however many requests it is spread over, and
 * without searching the whole site once per copy. Run: php tests/batch-merge.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';

$wpdb->db->exec("ALTER TABLE wp_posts ADD post_date_gmt TEXT DEFAULT '2024-05-01 00:00:00'");

call('install_log');
Honeill_MDM_Fingerprints::install();
update_option('honeill_mdm_fingerprints_moved', array('done' => time()));

$log_db = (new ReflectionClassConstant('Honeill_MDM', 'OPT_LOG_DB'))->getValue();

/** A site with four groups of exact copies, used in pages, blocks, a gallery shared by two groups, featured images, a setting and a revision. */
function build_site(): array
{
    global $wpdb, $uploads;
    $groups = array();
    foreach (array('sea' => 3, 'hill' => 2, 'town' => 4, 'moor' => 1) as $name => $copies) {
        $ids = array();
        for ($i = 0; $i <= $copies; $i++) {
            $id = make_attachment("2024/05/{$name}-{$i}.jpg", "the {$name} photo");
            fp_set($id, array('sha256' => hash('sha256', "the {$name} photo")));
            $ids[] = $id;
        }
        $groups[$name] = $ids;
    }
    $url = static function (int $id): string { return 'https://example.test/wp-content/uploads/' . get_post_meta($id, '_wp_attached_file', true); };
    foreach ($groups as $ids) {
        foreach ($ids as $n => $id) {
            if ($n % 2 === 0) {
                $page = add_page('<img class="wp-image-' . $id . '" src="' . $url($id) . '"> text');
                $wpdb->insert('wp_postmeta', array('post_id' => $page, 'meta_key' => '_thumbnail_id', 'meta_value' => (string) $id));
            }
        }
    }
    add_page('<!-- wp:gallery {"ids":[' . $groups['sea'][1] . ',' . $groups['town'][2] . ',' . $groups['town'][3] . ']} --><figure>gallery</figure><!-- /wp:gallery -->');
    add_page('<!-- wp:image {"id":' . $groups['hill'][1] . '} --><img src="' . $url($groups['hill'][1]) . '" class="wp-image-' . $groups['hill'][1] . '"/><!-- /wp:image --> and ' . $url($groups['sea'][2]));
    $wpdb->insert('wp_posts', array('post_type' => 'revision', 'post_status' => 'inherit', 'post_content' => '<img class="wp-image-' . $groups['sea'][3] . '">'));
    $wpdb->insert('wp_options', array('option_name' => 'theme_settings', 'option_value' => serialize(array('logo' => $url($groups['town'][4]), 'icon' => $groups['moor'][1]))));
    // A field the merge can't be sure of: counted, never rewritten, so that copy is kept.
    $page = add_page('plain');
    $wpdb->insert('wp_postmeta', array('post_id' => $page, 'meta_key' => 'hero_image', 'meta_value' => (string) $groups['town'][1]));
    // A copy whose file has changed since the scan is left alone.
    file_put_contents($uploads . '/2024/05/hill-2.jpg', 'edited since');
    // Enough other content that the reads take more than one chunk.
    for ($i = 0; $i < 650; $i++) {
        $p = add_page('Filler ' . $i . ' with number ' . ($i + 3));
        $wpdb->insert('wp_postmeta', array('post_id' => $p, 'meta_key' => 'views', 'meta_value' => (string) $i));
    }
    return $groups;
}

function reset_site(): void
{
    global $wpdb, $uploads;
    foreach (array('wp_posts', 'wp_postmeta', 'wp_termmeta', 'wp_usermeta', 'wp_honeill_mdm_cleanups', 'wp_honeill_mdm_cleanup_parts', 'wp_honeill_media_fingerprints') as $table) {
        $wpdb->db->exec("DELETE FROM {$table}");
    }
    $wpdb->db->exec("DELETE FROM wp_options WHERE option_name <> '" . $GLOBALS['log_db'] . "'");
    $wpdb->db->exec('DELETE FROM sqlite_sequence');
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    mkdir($uploads . '/2024/05', 0777, true);
    prop('usage_memo', array());
    prop('exclusions', null);
    update_option('honeill_mdm_quarantine_dir', 'honeill-mdm-quarantine-test');
    update_option('honeill_media_fingerprints_db', Honeill_MDM_Fingerprints::SCHEMA);
    update_option('honeill_mdm_fingerprints_moved', array('done' => time()));
}

/** Everything a merge can change, without the things that differ by when it ran or which row ID a log line got. */
function snapshot(): array
{
    global $wpdb, $uploads;
    $files = array();
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploads, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        // The quarantine's folder names are random on purpose.
        $files[] = preg_replace('#^honeill-mdm-quarantine-[a-z0-9]+/(?:[a-z0-9]{20}/)?#', 'quarantine/', substr($f->getPathname(), strlen($uploads) + 1)) . ' ' . md5_file($f->getPathname());
    }
    sort($files);
    $rows = static function (string $sql): array {
        global $wpdb;
        $out = array_map(static function ($r) { return implode(' | ', (array) $r); }, $wpdb->get_results($sql));
        sort($out);
        return $out;
    };
    return array(
        'posts' => $rows('SELECT ID, post_type, post_status, post_content FROM wp_posts'),
        'meta' => $rows("SELECT post_id, meta_key, meta_value FROM wp_postmeta WHERE meta_key NOT LIKE '%time%'"),
        'setting' => get_option('theme_settings'),
        'files' => $files,
        'entries' => $rows('SELECT type, state, keep_id, copies, files, refs, bytes FROM wp_honeill_mdm_cleanups'),
        'parts' => $rows('SELECT kind, state, object_id, place, bytes, summary FROM wp_honeill_mdm_cleanup_parts'),
    );
}

function keep_of(array $ids): int
{
    call('prime_usage_counts', $ids);
    $items = call('build_group_items', $ids);
    usort($items, array('Honeill_MDM', 'sort_items_by_keep_priority'));
    return (int) $items[0]['id'];
}

/** Each group on its own, every copy searching the whole site and then checked on its own: how merges worked before 1.0.0. */
function one_at_a_time(): array
{
    $done = 0;
    $everywhere = array_fill_keys(array('wp_posts', 'wp_postmeta', 'wp_termmeta', 'wp_usermeta', 'wp_options'), false);
    foreach (call('get_exact_duplicate_groups') as $ids) {
        $keep = keep_of($ids);
        $group = call('merge_plan', 'exact', $keep, array_values(array_diff($ids, array($keep))));
        call_ref('merge_repoint', $group, array_fill_keys($group['ids'], $everywhere));
        $left = array();
        if ($group['delete_mode'] === 'delete') {
            foreach (array_column($group['repointed'], 'id') as $copy) {
                $left[$copy] = call('replace_attachment_references', $copy, 0, true);
            }
        }
        call_ref('merge_finish', $group, array('counts' => $left, 'where' => array()));
        $done += call('merge_end', $group)['done'];
    }
    return array('done' => $done);
}

/** "Merge all", stopping after every piece of work if $tight, with its state stored and read back between requests. */
function merge_all(bool $tight): array
{
    global $wpdb;
    $state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null);
    $totals = array('done' => 0, 'groups' => 0, 'steps' => 0);
    $wpdb->queries = array();
    do {
        $step = call_ref('merge_all_step', $state, $tight ? microtime(true) : microtime(true) + 60);
        $state = unserialize(serialize($state));
        $totals['done'] += (int) $step['result']['done'];
        $totals['groups'] += (int) $step['result']['groups'];
        $totals['steps']++;
    } while (!$step['finished'] && $totals['steps'] < 50000);
    $totals['queries'] = $wpdb->queries;
    $wpdb->queries = null;
    return $totals;
}

foreach (array('delete' => 'Deleting', 'repoint' => 'Safe mode') as $mode => $label) {
    reset_site();
    update_option('honeill_mdm_delete_mode', $mode);
    build_site();
    $wpdb->queries = array();
    $single = one_at_a_time();
    $single_queries = $wpdb->queries;
    $wpdb->queries = null;
    $expected = snapshot();

    foreach (array(false => 'in one request', true => 'stopping after every piece of work') as $tight => $how) {
        reset_site();
        update_option('honeill_mdm_delete_mode', $mode);
        $groups = build_site();
        $run = merge_all((bool) $tight);
        $got = snapshot();
        foreach ($expected as $part => $value) {
            check("{$label}, {$how}: the {$part} end up exactly as with each copy searched for on its own", $got[$part], $value);
        }
        check("{$label}, {$how}: the same number of copies merged, and every group dealt with", array($run['done'], $run['groups']), array($single['done'], 4));
        if ($tight) {
            check("{$label}, {$how}: it really was spread over many requests", $run['steps'] > 10, true);
        } else {
            $whole = static function (array $queries): int {
                return count(array_filter($queries, static function (string $sql): bool {
                    return (bool) preg_match('/FROM wp_posts\s+WHERE post_type <> \'revision\'\s+AND \(/', $sql) && strpos($sql, ' AND ID IN (') === false;
                }));
            };
            check("{$label}, {$how}: no copy's merge searches every post, where before each of the 9 copies did", array($whole($run['queries']), $whole($single_queries) >= 9), array(0, true));
        }
    }
}

reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
$groups = build_site();
$before = snapshot();
merge_all(false);
foreach ($wpdb->get_col("SELECT id FROM wp_honeill_mdm_cleanups ORDER BY id DESC") as $entry) {
    call('undo_entry', (int) $entry);
}
$after = snapshot();
// The plugin's own scan results are worked out again by the next scan, so they aren't compared.
$own = static function (array $meta): array { return array_values(array_filter($meta, static function (string $row): bool { return strpos($row, ' | _honeill_mdm_') === false; })); };
check('undoing every entry a batch made puts the posts, fields and settings back as they were', array($after['posts'], $own($after['meta']), $after['setting']), array($before['posts'], $own($before['meta']), $before['setting']));
check('and the copies\' files back where they were', array_values(array_filter($after['files'], static function (string $f): bool { return strpos($f, 'quarantine/') !== 0; })), $before['files']);

// --- "Merge all similar images" at or above a similarity -----------------------------------------------
reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
$photos = array();
foreach (array('ffffffffffffffff', 'fffffffffffffff0', 'ffffffffffff0000') as $n => $hash) {
    // 64 bits: the second is 4 bits from the first (94% similar), the third 16 (75%).
    $id = make_attachment("2024/05/view-{$n}.jpg", "a view, take {$n}");
    fp_set($id, array('visual_hash' => $hash));
    add_page('<img class="wp-image-' . $id . '" src="https://example.test/wp-content/uploads/2024/05/view-' . $n . '.jpg">');
    $photos[] = $id;
}
update_option('honeill_mdm_visual_distance', 20);
$state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null, 'mode' => 'similar', 'min' => 90);
$steps = 0;
do {
    $step = call_ref('merge_all_step', $state, microtime(true) + 60);
} while (!$step['finished'] && ++$steps < 20);
check('"Merge all similar" at 90% merges the copy that is 94% alike and leaves the one that is 75% alike', array(get_post_status($photos[0]), get_post_status($photos[1]), get_post_status($photos[2])), array('inherit', 'trash', 'inherit'));
check('and the page that showed the merged copy now shows the kept image', (bool) $wpdb->get_var("SELECT COUNT(*) FROM wp_posts WHERE post_type = 'page' AND post_content LIKE '%wp-image-{$photos[0]}\"%view-0.jpg%'"), true);
check('the lowest similarity it can be asked for follows Visual match strictness', array(call('lowest_similarity'), (update_option('honeill_mdm_visual_distance', 6) ? call('lowest_similarity') : 0)), array(69, 91));

check('a merge of a few copies from the page still works the same way', (function (): array {
    reset_site();
    update_option('honeill_mdm_delete_mode', 'delete');
    $groups = build_site();
    $keep = keep_of($groups['sea']);
    $result = call('merge_group', 'exact', $keep, array_values(array_diff($groups['sea'], array($keep))));
    return array($result['done'], $result['remaining'], get_post_status($groups['sea'][3]));
})(), array(3, array(), 'trash'));

// --- Cancelling part-way, and the run's progress (1.0.2) ---------------------------------------------
reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
build_site();
$state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null);
$steps = 0;
do {
    $step = call_ref('merge_all_step', $state, microtime(true));
} while (!$step['finished'] && ($state['batch']['phase'] ?? '') !== 'check' && ++$steps < 50000);
$progress = call('merge_batch_progress', $state['batch']);
check('part-way through a batch the run says which phase it is in and how far through the batch it is', array(strpos($progress[0], 'Checking nothing still uses the copies') === 0, $progress[1] >= 0.6 && $progress[1] <= 0.9), array(true, true));
$empty_entries = static function (): int {
    global $wpdb;
    $log = call('log_table');
    $parts = call('parts_table');
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$log} c WHERE NOT EXISTS (SELECT 1 FROM {$parts} p WHERE p.cleanup_id = c.id AND NOT (p.kind = 'attachment' AND p.state = 'kept'))");
};
$open = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . call('log_table'));
$job = array('kind' => 'merge', 'state' => 'cancelled', 'batch' => $state['batch'], 'groups' => 0, 'merged' => 0, 'phase' => '', 'part' => 0.0, 'batch_groups' => 0);
call_ref('merge_job_close', $job);
check('cancelling in the check phase leaves no empty entries in the Clean-up Log, and keeps the ones that moved references', array($open > 0, $empty_entries(), (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . call('log_table')) > 0, $job['batch']), array(true, 0, true, null));
check('and no copy in the dropped batch was moved to quarantine', (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_posts WHERE post_type = 'attachment' AND post_status = 'trash'"), 0);

reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
build_site();
$state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null);
$steps = 0;
do {
    $step = call_ref('merge_all_step', $state, microtime(true) + 60);
} while (!$step['finished'] && ++$steps < 50);
check('the next batch is sized from how long the last one took, within the limits', $state['size'] >= 20 && $state['size'] <= 1000 && $state['size'] !== 100, true);

// --- What still uses a copy, and copies that share the master's file ------------------------------------
reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
$groups = build_site();
$keep = keep_of($groups['town']);
$group = call('merge_plan', 'exact', $keep, array_values(array_diff($groups['town'], array($keep))));
$everywhere = array('wp_posts' => false, 'wp_postmeta' => false, 'wp_termmeta' => false, 'wp_usermeta' => false, 'wp_options' => false);
call_ref('merge_repoint', $group, array_fill_keys($group['ids'], $everywhere));
$left = call('merge_left', $group);
$hero = (int) $wpdb->get_var("SELECT post_id FROM wp_postmeta WHERE meta_key = 'hero_image'");
check('a copy that is still used says where: the post and the field', $left['where'][$groups['town'][1]] ?? null, array('post ' . $hero . ', field hero_image'));

reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
$master = make_attachment('2024/05/lake-0.jpg', 'the lake photo');
$twin = make_attachment('2024/05/lake-1.jpg', 'the lake photo');
update_post_meta($twin, '_wp_attached_file', '2024/05/lake-0.jpg');
add_page('<img class="wp-image-' . $master . '" src="https://example.test/wp-content/uploads/2024/05/lake-0.jpg">');
$plain = call('new_usage_pass', array($twin), true);
call_ref('run_usage_pass', $plain);
$group = array('delete_mode' => 'delete', 'keep_file' => (string) get_attached_file($master), 'repointed' => array(array('id' => $twin, 'file' => (string) get_attached_file($twin), 'refs' => 0, 'orphan' => false)));
$check = call('merge_check_pass', array($group));
call_ref('run_usage_pass', $check);
check('a copy whose file is the master\'s own is looked for by ID alone: a link to the master\'s file is not a use of the copy', array($plain['counts'][$twin] > 0, call('merge_check_result', $check)['counts'][$twin]), array(true, 0));

reset_site();
$copy = make_attachment('2024/05/pier-1.jpg', 'the pier photo');
@mkdir($uploads . '/2024/06', 0777, true);
file_put_contents($uploads . '/2024/06/pier-1.jpg', 'same name, other folder');
$entry = call('open_entry', 'merge', 0, 'pier');
$moved = call('quarantine_attachment', $entry, $copy, array($uploads . '/2024/05/pier-1.jpg', $uploads . '/2024/06/pier-1.jpg'));
$why = (new ReflectionProperty('Honeill_MDM', 'hold_problem'));
$why->setAccessible(true);
check('a copy that can\'t go to quarantine says why, and nothing moves', array($moved, strpos((string) $why->getValue(), 'both called pier-1.jpg') !== false, is_file($uploads . '/2024/05/pier-1.jpg'), get_post_status($copy)), array(-1, true, true, 'inherit'));

$job = array('kind' => 'merge', 'scan' => '', 'mode' => 'exact', 'state' => 'running', 'started' => time() - 900, 'steps' => 3, 'failed' => 0, 'error' => '', 'groups' => 40, 'remaining' => 60, 'merged' => 80, 'refs' => 90, 'freed' => 0, 'skipped' => array(), 'phase' => 'Checking nothing still uses the copies (table 2 of 5).', 'part' => 0.5, 'batch_groups' => 20, 'last_step' => time() - 12, 'last_cron' => 0);
$view = call('job_view', $job);
check('while running, the panel shows the phase, counts the batch done so far, and says when the last step was and that WP-Cron is quiet', array($view['percent'], strpos($view['text'], 'table 2 of 5') !== false, strpos($view['text'], 'last step finished 12 seconds ago') !== false, strpos($view['text'], 'WP-Cron') !== false), array(50, true, true, true));
$job['last_cron'] = time() - 30;
check('and says nothing about WP-Cron while it is running steps', strpos(call('job_view', $job)['text'], 'WP-Cron') === false, true);
$job['state'] = 'done';
$worded = static function (array $job, string $setting): string {
    update_option('honeill_mdm_delete_mode', $setting);
    $text = call('job_view', $job)['text'];
    return strpos($text, 'Safe mode is on') !== false ? 'safe' : (strpos($text, 'moved to quarantine') !== false ? 'quarantine' : '?');
};
check('a finished run is described by the setting it ran with, whatever the setting is now (runs from before 1.3.1 follow the setting)', array($worded($job + array('delete_mode' => 'repoint'), 'delete'), $worded($job + array('delete_mode' => 'delete'), 'repoint'), $worded($job, 'repoint')), array('safe', 'quarantine', 'safe'));

// --- Choosing each group's master stops at the deadline, and an empty batch doesn't end the run (1.1.1) ---
reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
build_site();
$state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null);
call_ref('merge_all_step', $state, microtime(true));
check('a new batch first works out which image to keep, and that read stops at the deadline like the others', array($state['batch']['phase'], $state['batch']['prime'] !== null, (int) $state['batch']['prime']['table'] === 0 && (int) $state['batch']['prime']['cursor'] > 0), array('prime', true, true));
$steps = 0;
do {
    $step = call_ref('merge_all_step', $state, microtime(true));
} while (!$step['finished'] && ++$steps < 50000);
$stopped = (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_posts WHERE post_type = 'attachment' AND post_status = 'trash'");
reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
build_site();
merge_all(false);
check('and the run still merges everything a run without stops does', $stopped, (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_posts WHERE post_type = 'attachment' AND post_status = 'trash'"));

reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
update_option('honeill_mdm_visual_distance', 20);
$near = array();
foreach (array('ffffffffffffffff', 'fffffffffffffff0') as $n => $hash) {
    $near[] = $id = make_attachment("2024/05/near-{$n}.jpg", "near, take {$n}");
    fp_set($id, array('visual_hash' => $hash));
}
$same = array();
foreach (array(0, 1) as $n) {
    $same[] = $id = make_attachment("2024/05/same-{$n}.jpg", "the same view, take {$n}");
    fp_set($id, array('visual_hash' => '00000000ffffffff'));
}
$state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null, 'mode' => 'similar', 'min' => 100, 'size' => 1);
$steps = 0;
do {
    $step = call_ref('merge_all_step', $state, microtime(true) + 60);
} while (!$step['finished'] && ++$steps < 20);
check('a batch with nothing at the chosen similarity doesn\'t end the run: the next group is still merged', array(get_post_status($near[1]), get_post_status($same[0]) === 'trash' || get_post_status($same[1]) === 'trash'), array('inherit', true));

// --- 1.1.2: a step stops on time however the batch is divided, and a step that dies is picked up cleanly ---
/** Thirty groups of one master and one copy, each copy shown on its own page: a batch of many one-copy groups. */
function many_pairs(int $n): array
{
    global $wpdb;
    $pairs = array();
    for ($g = 0; $g < $n; $g++) {
        $ids = array();
        foreach (array(0, 1) as $i) {
            $ids[] = $id = make_attachment("2024/05/pair-{$g}-{$i}.jpg", "pair {$g}");
            fp_set($id, array('sha256' => hash('sha256', "pair {$g}")));
        }
        add_page('<img class="wp-image-' . $ids[1] . '" src="https://example.test/wp-content/uploads/2024/05/pair-' . $g . '-1.jpg">');
        $pairs[] = $ids;
    }
    return $pairs;
}
$repointed = static function (array $state): int {
    return array_sum(array_map(static function (array $group): int { return count($group['repointed']); }, (array) ($state['batch']['groups'] ?? array())));
};
$binned = static function (): int {
    global $wpdb;
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM wp_posts WHERE post_type = 'attachment' AND post_status = 'trash'");
};
reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
many_pairs(30);
$state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null);
$steps = 0;
do {
    $step = call_ref('merge_all_step', $state, microtime(true));
} while (($state['batch']['phase'] ?? '') !== 'repoint' && ++$steps < 50000);
$before = $repointed($state);
call_ref('merge_all_step', $state, microtime(true));
check('with its time up, a step moves the references of one copy, not one copy in each of 30 groups', $repointed($state) - $before, 1);
do {
    $step = call_ref('merge_all_step', $state, microtime(true));
} while (($state['batch']['phase'] ?? '') !== 'finish' && ++$steps < 50000);
$before = $binned();
call_ref('merge_all_step', $state, microtime(true));
check('and moves one copy to quarantine, not one from each group', $binned() - $before, 1);

reset_site();
$lone = make_attachment('2024/05/lone.jpg', 'nothing shows this');
update_option('honeill_mdm_job', array('batch' => array('ids' => array($lone), 'file' => 'https://example.test/wp-content/uploads/2024/05/lone.jpg')));
$pass = call('new_usage_pass', array($lone), true);
call_ref('run_usage_pass', $pass);
$find = call('new_find_pass', array($lone));
call_ref('run_find_pass', $find);
check('the plugin\'s own run state, which lists every copy in a batch, is never counted or searched as a use', array((int) ($pass['counts'][$lone] ?? 0), isset($find['rows'][$lone]['wp_options'])), array(0, false));

// --- The Overview's totals add up to the Clean-up Log, however many groups a run had (1.1.3). ---
reset_site();
update_option('honeill_mdm_delete_mode', 'delete');
update_option('honeill_mdm_cleanup_history', array());
build_site();
prop('run', 'one-merge-all');
merge_all(false);
$logged = $wpdb->get_row("SELECT SUM(copies) AS copies, SUM(bytes) AS bytes FROM wp_honeill_mdm_cleanups");
$history = Honeill_MDM::cleanup_history();
check('a Merge all is one line in the history, however many groups it merged', array(count($history), (int) $history[0]['count'], (int) $history[0]['bytes']), array(1, (int) $logged->copies, (int) $logged->bytes));
check('the 30-day totals are the Clean-up Log\'s, and the run counts once', Honeill_MDM::cleanup_totals(time() - 30 * DAY_IN_SECONDS), array('count' => (int) $logged->copies, 'bytes' => (int) $logged->bytes, 'runs' => 1));
$first = (int) $wpdb->get_var('SELECT MIN(id) FROM wp_honeill_mdm_cleanups');
$gone = $wpdb->get_row($wpdb->prepare('SELECT copies, bytes FROM wp_honeill_mdm_cleanups WHERE id = %d', $first));
call('undo_entry', $first);
check('an undone clean-up no longer counts', Honeill_MDM::cleanup_totals(0), array('count' => (int) $logged->copies - (int) $gone->copies, 'bytes' => (int) $logged->bytes - (int) $gone->bytes, 'runs' => 1));
prop('run', '');

prop('run', 'stopped-steps');
foreach (array('finish' => 'moving copies to quarantine', 'repoint' => 'moving references', 'half' => 'half-way through moving a copy', 'safe' => 'finishing in Safe mode') as $phase => $doing) {
    $mode = $phase === 'safe' ? 'repoint' : 'delete';
    reset_site();
    update_option('honeill_mdm_delete_mode', $mode);
    build_site();
    $before = snapshot();
    merge_all(false);
    $expected = snapshot();
    reset_site();
    update_option('honeill_mdm_delete_mode', $mode);
    build_site();
    $state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null);
    $steps = 0;
    $skipped = array();
    do {
        $step = call_ref('merge_all_step', $state, microtime(true));
    } while (($state['batch']['phase'] ?? '') !== (in_array($phase, array('half', 'safe'), true) ? 'finish' : $phase) && ++$steps < 50000);
    // One step does its work and then dies before its state is saved: the next starts from the state before it.
    $saved = unserialize(serialize($state));
    if ($phase === 'half') {
        // Stopped after the copy's files went to quarantine and its details came off, before its record reached the bin.
        $group = reset($state['batch']['groups']);
        $copy = (int) $group['repointed'][0]['id'];
        $held = call('hold_files', (int) $group['entry'], 'attachment', $copy, (string) get_post_meta($copy, '_wp_attached_file', true), array_values(array_filter(call('removable_files', $copy), 'is_file')), array('status' => 'inherit', 'meta' => array('_wp_attached_file' => get_post_meta($copy, '_wp_attached_file', true), '_wp_attachment_metadata' => get_post_meta($copy, '_wp_attachment_metadata', true))));
        call('detach_files', $copy);
        check('(the half-way copy is held, its file moved, its record not in the bin)', array($held !== null, get_post_status($copy)), array(true, 'inherit'));
    } else {
        call_ref('merge_all_step', $state, microtime(true));
    }
    $state = $saved;
    do {
        $step = call_ref('merge_all_step', $state, microtime(true));
        foreach ($step['result']['skipped'] as $reason => $n) {
            $skipped[$reason] = ($skipped[$reason] ?? 0) + $n;
        }
    } while (!$step['finished'] && ++$steps < 50000);
    $got = snapshot();
    // A copy put back from half-way leaves its first try in the log as restored.
    $got['parts'] = array_values(array_filter($got['parts'], static function (string $p): bool { return strpos($p, 'attachment | restored |') !== 0; }));
    check("a step that died while {$doing} is picked up: the posts, fields, files and Clean-up Log end up as in a run that didn't", array($got['posts'], $got['meta'], $got['files'], $got['parts'], $got['entries']), array($expected['posts'], $expected['meta'], $expected['files'], $expected['parts'], $expected['entries']));
    check("and no copy is reported as one that couldn't go to quarantine ({$doing})", $skipped['noquarantine'] ?? 0, 0);
    foreach ($wpdb->get_col('SELECT id FROM wp_honeill_mdm_cleanups ORDER BY id DESC') as $entry) {
        call('undo_entry', (int) $entry);
    }
    $undone = snapshot();
    check("and undoing it puts everything back ({$doing})", array($undone['posts'], $own($undone['meta']), array_values(array_filter($undone['files'], static function (string $f): bool { return strpos($f, 'quarantine/') !== 0; }))), array($before['posts'], $own($before['meta']), $before['files']));
}

prop('run', '');

// --- 1.3.4: what a merge can't rewrite stays exactly as it was, and its copy is kept ---------------------
/** A site with one image and one copy of it. @return int[] The two. */
function one_copy(string $mode): array
{
    reset_site();
    update_option('honeill_mdm_delete_mode', $mode);
    $ids = array();
    foreach (array('photo', 'photo-1') as $name) {
        $ids[] = $id = make_attachment("2024/05/{$name}.jpg", 'the same photo');
        fp_set($id, array('sha256' => hash('sha256', 'the same photo')));
    }
    return $ids;
}
/** What became of a copy after a merge: its status, and whether its file is still in uploads. */
function fate(int $copy, string $name): array
{
    global $uploads;
    return array(get_post_status($copy), file_exists($uploads . '/2024/05/' . $name));
}
ini_set('pcre.backtrack_limit', '1000000'); // PHP's own default
foreach (array('delete' => 'to quarantine', 'repoint' => 'in Safe mode') as $mode => $how) {
    list($keep, $copy) = one_copy($mode);
    $block = static function (int $id, string $file): string { return '<!-- wp:image {"id":' . $id . '} --><img src="https://example.test/wp-content/uploads/2024/05/' . $file . '" class="wp-image-' . $id . '"/><!-- /wp:image -->'; };
    $image = $block($copy, 'photo-1.jpg');
    $large = $image . "\n" . '<!-- wp:example/map {"points":[' . rtrim(str_repeat('[51.5,-0.1],', 100000), ',') . "]} /-->\n<p>The rest of the page.</p>";
    $page = add_page($large);
    $ordinary = add_page($image);
    $wpdb->insert('wp_postmeta', array('post_id' => $page, 'meta_key' => 'saved_layout', 'meta_value' => $large));
    if ($mode === 'delete') {
        check('a preview says the copy would be kept', call('preview_merge', 'exact', $keep, array($copy), microtime(true) + 60)['copies'][0]['outcome'], 'kept');
    }
    $result = call('merge_group', 'exact', $keep, array($copy));
    check("merging {$how}: a page and a field with a block too large to search keep every byte", array(get_post($page)->post_content === $large, get_post_meta($page, 'saved_layout', true) === $large), array(true, true));
    check("an ordinary page is still repointed ({$how})", array($result['refs'], get_post($ordinary)->post_content), array(1, $block($keep, 'photo.jpg')));
    check("and the copy stays where it is ({$how})", array($result['skipped'], fate($copy, 'photo-1.jpg')), array($mode === 'delete' ? array('stillused' => 1) : array(), array('inherit', true)));
}

/** Values that hold a link where a merge can't rewrite it. @return array<string,string> */
$hidden = static function (string $address): array {
    $damaged = 'a:2:{s:5:"title";s:4:"Home";s:5:"image";s:99:"' . $address . '";}'; // it isn't 99 characters long
    $object = 'O:13:"Unknown_Slide":1:{s:5:"image";s:' . strlen($address) . ':"' . $address . '";}';
    return array(
        'damaged serialised data' => $damaged,
        'damaged serialised data inside data that isn\'t' => serialize(array('slides' => $damaged, 'speed' => 5)),
        'an object whose class isn\'t loaded' => $object,
        'a list of such objects' => 'a:1:{i:0;' . $object . '}',
    );
};
foreach ($hidden('https://example.test/wp-content/uploads/2024/05/photo-1.jpg') as $what => $value) {
    foreach (array('delete' => 'to quarantine', 'repoint' => 'in Safe mode') as $mode => $how) {
        list($keep, $copy) = one_copy($mode);
        update_option('slider', 'x');
        $wpdb->update('wp_options', array('option_value' => $value), array('option_name' => 'slider'));
        $counts = array(call('replace_attachment_references', $copy, 0, true), call('count_usage_batch', array($copy, $keep))[$copy]);
        $result = call('merge_group', 'exact', $keep, array($copy));
        check("a link in {$what} counts as a use, and is left as it was by a merge {$how}", array($counts, $wpdb->get_var("SELECT option_value FROM wp_options WHERE option_name = 'slider'") === $value, $result['refs'], fate($copy, 'photo-1.jpg')), array(array(1, 1), true, 0, array('inherit', true)));
    }
}
// A copy whose ID isn't also the length of some string in the data: the number itself is what is looked for.
foreach (array('as a number' => 'i:%d;', 'as text' => 's:4:"%d";', 'in a list' => 's:9:"4521,%d";') as $how => $form) {
    list($keep, $copy) = one_copy('delete');
    $wpdb->db->exec("UPDATE wp_posts SET ID = 4522 WHERE ID = {$copy}");
    $wpdb->db->exec("UPDATE wp_postmeta SET post_id = 4522 WHERE post_id = {$copy}");
    $wpdb->db->exec("UPDATE wp_honeill_media_fingerprints SET attachment_id = 4522 WHERE attachment_id = {$copy}");
    $value = 'a:2:{s:9:"title";s:4:"Home";s:5:"image";' . sprintf($form, 4522) . '}'; // "title" isn't 9 characters long
    $wpdb->insert('wp_options', array('option_name' => 'slider', 'option_value' => $value));
    $used = call('count_usage_batch', array(4522, $keep))[4522];
    call('merge_group', 'exact', $keep, array(4522));
    check("damaged data that holds the copy's ID {$how} counts as a use, and is left as it was", array($used, $wpdb->get_var("SELECT option_value FROM wp_options WHERE option_name = 'slider'") === $value, fate(4522, 'photo-1.jpg')), array(1, true, array('inherit', true)));
}

list($keep, $copy) = one_copy('delete');
foreach (array_values($hidden('https://example.test/wp-content/uploads/2024/05/photo-12.jpg')) as $n => $value) {
    $wpdb->insert('wp_options', array('option_name' => 'other_' . $n, 'option_value' => $value));
}
$used = call('replace_attachment_references', $copy, 0, true);
call('merge_group', 'exact', $keep, array($copy));
check('the same data about another image is no reason to keep the copy', array($used, fate($copy, 'photo-1.jpg')), array(0, array('trash', false)));

// References that are only a number, which a merge can't move: the copy stays, and an image used only that way isn't unused.
$numbers = array(
    'a page builder\'s shortcode' => static function (int $id): void { add_page('[vc_row][vc_single_image image="' . $id . '" img_size="full"][/vc_row]'); },
    'a shortcode in a widget' => static function (int $id) use ($wpdb): void { $wpdb->insert('wp_options', array('option_name' => 'widget_text', 'option_value' => serialize(array(2 => array('text' => '[vc_gallery images="' . $id . '"]'))))); },
    'a field that lists images' => static function (int $id) use ($wpdb): void { $wpdb->insert('wp_postmeta', array('post_id' => add_page('A shop page'), 'meta_key' => '_wc_additional_variation_images', 'meta_value' => '900,' . $id)); },
);
foreach ($numbers as $where => $use) {
    list($keep, $copy) = one_copy('delete');
    $use($copy);
    update_post_meta($copy, '_honeill_mdm_usage', '0');
    $unused = call('delete_unused', array($copy));
    $result = call('merge_group', 'exact', $keep, array($copy));
    check("an image used only by its number in {$where} is not unused, and a merge keeps it", array($unused['kept'], $result['skipped'], fate($copy, 'photo-1.jpg')), array(1, array('stillused' => 1), array('inherit', true)));
}

// A table that can't be read may use any of them, so nothing is removed on the strength of it.
foreach (array('posts' => 'FROM wp_posts WHERE ID >', 'fields' => 'FROM wp_postmeta WHERE meta_id >', 'settings' => 'FROM wp_options WHERE option_id >') as $what => $reads) {
    list($keep, $copy) = one_copy('delete');
    update_post_meta($copy, '_honeill_mdm_usage', '0');
    $other = make_attachment('2024/05/other.jpg', 'another');
    update_post_meta($other, '_honeill_mdm_usage', '0');
    $wpdb->fail_reads_of = $reads;
    $unused = call('delete_unused', array($copy, $other));
    $result = call('merge_group', 'exact', $keep, array($copy));
    $wpdb->fail_reads_of = '';
    check("while the {$what} can't be read, no image is unused and a merge keeps its copies", array($unused['deleted'], $result['skipped'], fate($copy, 'photo-1.jpg'), get_post_status($other)), array(array(), array('stillused' => 1), array('inherit', true), 'inherit'));
}
foreach (array('SELECT ID FROM wp_posts', 'SELECT ID, post_content', 'SELECT meta_id') as $reads) {
    list($keep, $copy) = one_copy('delete');
    add_page('The word photo, which is worth a look.');
    $wpdb->fail_reads_of = $reads;
    $used = call('replace_attachment_references', $copy, 0, true);
    $wpdb->fail_reads_of = '';
    check('the same goes for the search for one image (' . $reads . ')', array($used > 0, call('replace_attachment_references', $copy, 0, true)), array(true, 0));
}

list($keep, $copy) = one_copy('delete');
$settings = array('type' => 'message', 'message' => '<img src="https://example.test/wp-content/uploads/2024/05/photo-1.jpg">');
$field = add_page(serialize($settings));
call('merge_group', 'exact', $keep, array($copy));
check('serialised data kept as a post\'s content is repointed and can still be read', array(unserialize(get_post($field)->post_content), fate($copy, 'photo-1.jpg')), array(str_replace('photo-1.jpg', 'photo.jpg', $settings), array('trash', false)));

// --- 1.3.4: a run carried on after a break checks its copies again, and Safe mode stops it removing more ---
/** "Merge all" over three pairs, a row at a time, until $until says to stop. @return int[][] The pairs: the copy that will go, then the image a page shows. */
function run_until(callable $until, string $mode = 'delete'): array
{
    reset_site();
    update_option('honeill_mdm_delete_mode', $mode);
    $pairs = many_pairs(3);
    call('start_job', 'merge_all');
    $steps = 0;
    while (!$until(call('get_job')['batch']) && ++$steps < 5000) {
        call('job_run', 0.0);
    }
    return $pairs;
}
$to_the_end = static function (): array {
    $steps = 0;
    while (call('job_run', 1.0) && ++$steps < 5000);
    return call('get_job');
};
$breaks = array(
    'a pause' => static function (): void {
        call('job_control', 'pause');
        call('job_control', 'resume');
    },
    'two hours with no page open' => static function (): void {
        $job = call('get_job');
        $job['last_step'] = time() - 2 * HOUR_IN_SECONDS;
        update_option('honeill_mdm_job', $job);
    },
);
$points = array(
    'part-way through its check' => static function (?array $batch): bool { return ($batch['phase'] ?? '') === 'check' && ($batch['check']['table'] ?? 0) > 0; },
    'after its check' => static function (?array $batch): bool { return ($batch['phase'] ?? '') === 'finish'; },
);
foreach ($breaks as $break => $take) {
    foreach ($points as $point => $reached) {
        $pairs = run_until($reached);
        $before = $binned();
        $last = $pairs[2][0];
        $shows = '<img class="wp-image-' . $last . '" src="https://example.test/wp-content/uploads/2024/05/pair-2-0.jpg">';
        $page = add_page($shows);
        $take();
        $job = $to_the_end();
        check("a copy that a page started to use during {$break}, {$point}, is kept, and the rest still go", array($before, $job['state'], $job['skipped'], fate($last, 'pair-2-0.jpg'), get_post($page)->post_content === $shows, $binned()), array(0, 'done', array('stillused' => 1), array('inherit', true), true, 2));
    }
}
$pairs = run_until(static function () use ($binned): bool { return $binned() === 1; });
call('job_control', 'pause');
update_option('honeill_mdm_delete_mode', 'repoint');
call('job_control', 'resume');
$job = $to_the_end();
$says = static function (array $job, int $moved, int $stay): bool { $text = (string) call('job_view', $job)['text']; return strpos($text, "Copies moved to quarantine: {$moved} (") !== false && strpos($text, "{$stay} copies stay in the library, because Safe mode was switched on") !== false; };
check('and says how many went and how many stay', $says($job, 1, 2), true);
check('once Safe mode is switched on, the run it finds part-way moves nothing more to quarantine', array($job['state'], $job['merged'], $binned(), file_exists($uploads . '/2024/05/pair-1-0.jpg'), file_exists($uploads . '/2024/05/pair-2-0.jpg')), array('done', 1, 1, true, true));

run_until(static function (?array $batch): bool { return ($batch['phase'] ?? '') === 'prime'; });
update_option('honeill_mdm_delete_mode', 'repoint');
check('the same when it had done nothing yet', $says($to_the_end(), 0, 3), true);

// The other way round: a run confirmed with "no file is removed" keeps to that, whatever Settings says later.
$pairs = run_until(static function (?array $batch): bool { return ($batch['phase'] ?? '') === 'prime'; }, 'repoint');
update_option('honeill_mdm_delete_mode', 'delete');
$job = $to_the_end();
check('a run started in Safe mode removes nothing, even when Safe mode is switched off part-way', array($job['state'], $binned(), file_exists($uploads . '/2024/05/pair-0-0.jpg'), strpos(call('job_view', $job)['text'], 'no file was removed') !== false), array('done', 0, true, true));

prop('run', '');
echo $failures ? "\n{$failures} batch merge check(s) failed.\n" : "\nAll batch merge checks passed.\n";
exit($failures ? 1 : 0);
