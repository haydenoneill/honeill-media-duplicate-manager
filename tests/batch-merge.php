<?php
/**
 * Checks for "Merge all" in batches (1.0.0): a batch must leave the site, the files and the clean-up log
 * exactly as merging the same copies one at a time does, however many requests it is spread over, and
 * without searching the whole site once per copy. Run: php tests/batch-merge.php (tests/run.php runs it too).
 */

require __DIR__ . '/harness.php';

function get_post_field($field, $id, $context = 'display') { $post = get_post($id); return $post ? (string) $post->$field : ''; }
function get_transient($name) { $v = get_option('_transient_' . $name, null); return $v === null ? false : $v; }
function set_transient($name, $value, $expires = 0) { return update_option('_transient_' . $name, $value); }

function get_post_mime_type($id) { return get_post_type($id) === 'attachment' ? 'image/jpeg' : false; }
function get_the_date($format = '', $id = 0) { return '2024-05-01'; }
function wp_get_attachment_image_url($id, $size = 'thumbnail') { return wp_get_attachment_url($id); }

function wp_list_pluck($list, $field) { return array_map(static function ($item) use ($field) { return is_array($item) ? $item[$field] : $item->$field; }, $list); }
$wpdb->db->exec("ALTER TABLE wp_posts ADD post_date_gmt TEXT DEFAULT '2024-05-01 00:00:00'");

call('install_log');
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
            update_post_meta($id, '_honeill_mdm_sha256', hash('sha256', "the {$name} photo"));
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
    foreach (array('wp_posts', 'wp_postmeta', 'wp_termmeta', 'wp_usermeta', 'wp_honeill_mdm_cleanups', 'wp_honeill_mdm_cleanup_parts') as $table) {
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
                $left[$copy] = call('still_used', $copy);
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
    } while (!$step['finished'] && $totals['steps'] < 500);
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
    update_post_meta($id, '_honeill_mdm_visual_hash', $hash);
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
} while (!$step['finished'] && ($state['batch']['phase'] ?? '') !== 'check' && ++$steps < 500);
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
} while (!$step['finished'] && ++$steps < 500);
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
    update_post_meta($id, '_honeill_mdm_visual_hash', $hash);
}
$same = array();
foreach (array(0, 1) as $n) {
    $same[] = $id = make_attachment("2024/05/same-{$n}.jpg", "the same view, take {$n}");
    update_post_meta($id, '_honeill_mdm_visual_hash', '00000000ffffffff');
}
$state = array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null, 'mode' => 'similar', 'min' => 100, 'size' => 1);
$steps = 0;
do {
    $step = call_ref('merge_all_step', $state, microtime(true) + 60);
} while (!$step['finished'] && ++$steps < 20);
check('a batch with nothing at the chosen similarity doesn\'t end the run: the next group is still merged', array(get_post_status($near[1]), get_post_status($same[0]) === 'trash' || get_post_status($same[1]) === 'trash'), array('inherit', true));

echo $failures ? "\n{$failures} batch merge check(s) failed.\n" : "\nAll batch merge checks passed.\n";
exit($failures ? 1 : 0);
