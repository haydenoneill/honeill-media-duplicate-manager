<?php
/**
 * "Merge all", for the exact or the similar groups: batches of groups, each sized from how long the last one
 * took, worked through in phases that each stop at a step's deadline. Run by a background run
 * (includes/jobs.php) or WP-CLI.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Merge_All
{
    /**
     * A merge run that has ended (finished, stopped itself or cancelled) lets go of the batch it was in the
     * middle of: an entry with nothing in it leaves the Clean-up Log, and what was already changed stays in
     * its entry, where it can be undone. A cancelled run says so in the log.
     */
    private static function merge_job_close(array &$job): void
    {
        if ($job['kind'] !== 'merge') {
            return;
        }
        $dropped = $job['batch'] ? count((array) $job['batch']['groups'] ?: (array) ($job['batch']['chosen'] ?? array())) : 0;
        self::merge_batch_drop($job['batch']);
        $job['batch'] = null;
        $job['phase'] = '';
        $job['part'] = 0.0;
        $job['batch_groups'] = 0;
        if ($job['state'] === 'cancelled') {
            Honeill_MDM_Logger::info('job_cancelled', __('A "Merge all" run was cancelled. What it merged stays merged; the groups it was in the middle of were left as they were, apart from references already moved, which their Clean-up Log entry can undo.', 'honeill-media-duplicate-manager'), array('groups_merged' => (int) $job['groups'], 'copies_merged' => (int) $job['merged'], 'groups_dropped' => $dropped));
        }
    }

    /** Close the log entries of a batch that won't be finished: those with nothing in them go. */
    private static function merge_batch_drop(?array $batch): void
    {
        foreach ((array) ($batch['groups'] ?? array()) as $group) {
            if (!empty($group['entry'])) {
                self::discard_if_empty((int) $group['entry']);
            }
        }
    }

    /**
     * Where a "Merge all" batch has got to, for the run's panel: what it is doing, and how much of the batch
     * is done (0 to 1), from the table and row the current read has reached.
     *
     * @return array{0:string,1:float}
     */
    private static function merge_batch_progress(?array $batch): array
    {
        global $wpdb;

        if (!$batch) {
            return array('', 0.0);
        }
        $read = static function (?array $pass) use ($wpdb): array {
            // What finds references reads the tables they can be moved in; what counts uses reads them all.
            $tables = array_slice(self::content_tables(), 0, isset($pass['counts']) ? null : 1 + count(self::meta_tables()));
            $t = min((int) ($pass['table'] ?? 0), count($tables) - 1);
            list($table, $column) = $tables[$t];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a core table and its key column from meta_tables(), a fixed list.
            $max = (int) $wpdb->get_var("SELECT MAX({$column}) FROM {$table}");
            $within = $max > 0 ? min(1.0, (int) ($pass['cursor'] ?? 0) / $max) : 0.0;
            return array($t + 1, count($tables), ($t + $within) / count($tables));
        };
        $groups = (array) $batch['groups'];
        $size = max(1, (int) $batch['size']);
        switch ($batch['phase']) {
            case 'prime':
                list($n, $of, $done) = $read($batch['prime']);
                /* translators: 1: table number, 2: number of tables. */
                return array(sprintf(__('Working out which image to keep in each group of this batch (table %1$d of %2$d).', 'honeill-media-duplicate-manager'), $n, $of), 0.1 * ($batch['prime'] ? $done : 1));
            case 'find':
                list($n, $of, $done) = $read($batch['find']);
                /* translators: 1: table number, 2: number of tables. */
                return array(sprintf(__('Finding where this batch\'s copies are used (table %1$d of %2$d).', 'honeill-media-duplicate-manager'), $n, $of), 0.1 + 0.3 * $done);
            case 'repoint':
                $moved = count(array_filter($groups, static function (array $group): bool {
                    return (int) $group['next'] >= count((array) $group['ids']);
                }));
                /* translators: 1: number of groups done, 2: number of groups in the batch. */
                return array(sprintf(__('Moving references (group %1$d of %2$d in this batch).', 'honeill-media-duplicate-manager'), $moved, count($groups)), 0.4 + 0.2 * $moved / max(1, count($groups)));
            case 'check':
                list($n, $of, $done) = $read($batch['check']);
                /* translators: 1: table number, 2: number of tables. */
                return array(sprintf(__('Checking nothing still uses the copies (table %1$d of %2$d).', 'honeill-media-duplicate-manager'), $n, $of), 0.6 + 0.3 * $done);
        }
        /* translators: 1: number of groups finished, 2: number of groups in the batch. */
        return array(sprintf(__('Finishing the batch (group %1$d of %2$d).', 'honeill-media-duplicate-manager'), $size - count($groups), $size), 0.9 + 0.1 * ($size - count($groups)) / $size);
    }

    /**
     * "Merge all", one step at a time. Groups are merged in batches of copies, each sized from how long the last took:
     * one read of the site finds where every copy in the batch might be used, each copy's references are
     * moved in those rows alone, one more read checks that nothing still uses them, and then they go to
     * quarantine. One copy at a time took those two reads for every copy. Every phase stops at the deadline
     * and carries on from $state next time. $state also holds the groups already dealt with, so a group that
     * couldn't be fully merged (or any group in Safe mode, where the copies stay) is never picked twice.
     *
     * @param array{skip:array<string,bool>,resume:?array,current:string,batch?:?array,safe?:bool} $state
     * @return array{finished:bool,result:array,left:int}
     */
    private static function merge_all_step(array &$state, float $deadline): array
    {
        $started = microtime(true);
        // Whether this step has done some work yet: from then on every loop stops at the deadline, however
        // the work is divided into groups. Until then it carries on, so every step gets something done.
        $worked = false;
        $result = array('done' => 0, 'refs' => 0, 'skipped' => array(), 'freed' => 0, 'remaining' => array(), 'groups' => 0);
        unset($state['groups_now']);
        if (empty($state['batch'])) {
            $state['batch'] = self::new_merge_batch($state);
            if ($state['batch'] === null) {
                return array('finished' => true, 'result' => $result, 'left' => 0);
            }
        }
        $batch = &$state['batch'];
        if ($batch['phase'] === 'prime') {
            $state['current'] = implode(',', array_keys((array) $batch['chosen']));
            if ($batch['prime'] !== null) {
                $passed = self::run_usage_pass($batch['prime'], $deadline);
                $worked = true;
                if (!$passed) {
                    return self::merge_all_progress($state, $result, $started);
                }
                foreach ($batch['prime']['counts'] as $id => $usage) {
                    self::$usage_memo[(int) $id] = (int) $usage;
                    set_transient('honeill_mdm_usage_' . $id, (int) $usage, HOUR_IN_SECONDS);
                }
                $batch['prime'] = null;
            }
            if (!self::plan_merge_batch($state, $batch)) {
                // Nothing in this batch to merge: on to the next one, not the end of the run.
                unset($batch);
                $state['batch'] = null;
                return self::merge_all_progress($state, $result, $started);
            }
        }
        $state['current'] = implode(',', array_keys($batch['groups']));

        if ($batch['phase'] === 'find') {
            $passed = self::run_find_pass($batch['find'], $deadline);
            $worked = true;
            if (!$passed) {
                return self::merge_all_progress($state, $result, $started);
            }
            $batch['rows'] = $batch['find']['rows'];
            $batch['find'] = null;
            $batch['phase'] = 'repoint';
        }
        if ($batch['phase'] === 'repoint') {
            foreach ($batch['groups'] as &$group) {
                if (!self::merge_repoint($group, (array) $batch['rows'], $deadline, $worked)) {
                    unset($group);
                    return self::merge_all_progress($state, $result, $started);
                }
            }
            unset($group);
            $batch['rows'] = null;
            $batch['check'] = self::merge_check_pass((array) $batch['groups']);
            $batch['phase'] = 'check';
        }
        if ($batch['phase'] === 'check') {
            if ($batch['check'] !== null) {
                if ($worked && microtime(true) >= $deadline) {
                    return self::merge_all_progress($state, $result, $started);
                }
                $passed = self::run_usage_pass($batch['check'], $deadline);
                $worked = true;
                if (!$passed) {
                    return self::merge_all_progress($state, $result, $started);
                }
            }
            $batch['left'] = self::merge_check_result($batch['check']);
            $batch['check'] = null;
            $batch['phase'] = 'finish';
        }
        if (!isset($batch['left']['counts'])) {
            // A batch left part-way by 1.0.x, which kept the counts alone.
            $batch['left'] = array('counts' => (array) $batch['left'], 'where' => array());
        }
        foreach ($batch['groups'] as $key => &$group) {
            if (!self::merge_finish($group, (array) $batch['left'], $deadline, $worked)) {
                unset($group);
                return self::merge_all_progress($state, $result, $started);
            }
            $done = self::merge_end($group);
            foreach (array('done', 'refs', 'freed') as $field) {
                $result[$field] += (int) $done[$field];
            }
            foreach ($done['skipped'] as $reason => $n) {
                $result['skipped'][$reason] = ($result['skipped'][$reason] ?? 0) + (int) $n;
            }
            // Planned in Safe mode: these stay in the library, whatever the run was started with.
            $result['stayed'] = ($result['stayed'] ?? 0) + ($group['delete_mode'] === 'delete' ? 0 : (int) $done['done']);
            $result['groups']++;
            $state['skip'][$key] = true;
            unset($batch['groups'][$key]);
            self::note_timing('merge', 0.0, $done['done'] > 0);
        }
        unset($group);
        // The next batch is sized so it takes about MERGE_BATCH_SECONDS of work, by how long this one took for its copies.
        $seconds = max(1.0, (float) ($batch['seconds'] ?? 0) + (microtime(true) - $started));
        $copies = max(1, (int) ($batch['copies'] ?? self::MERGE_BATCH_START));
        $state['size'] = (int) max(self::MERGE_BATCH_MIN, min(self::MERGE_BATCH_COPIES, round($copies * self::MERGE_BATCH_SECONDS / $seconds)));
        unset($batch);
        $state['batch'] = null;

        return self::merge_all_progress($state, $result, $started);
    }

    /**
     * That step, unless somebody is merging by hand, undoing or deleting for good at this moment: then nothing is done yet,
     * and the next step tries again.
     *
     * @return array{finished:bool,result:array,left:int}
     */
    private static function merge_all_in_turn(array &$state, float $deadline): array
    {
        if (!self::take_turn(2)) {
            return self::merge_all_progress($state, array('done' => 0, 'refs' => 0, 'skipped' => array(), 'freed' => 0, 'remaining' => array(), 'groups' => 0), microtime(true));
        }
        try {
            return self::merge_all_step($state, $deadline);
        } finally {
            self::end_turn();
        }
    }

    /**
     * The groups "Merge all" works through: the exact duplicate groups, or for similar images the groups the
     * Similar Images tab shows.
     *
     * @return array<string,int[]>
     */
    private static function merge_all_groups(array &$state): array
    {
        // Worked out once per step (a step asks when it starts a batch and again for its progress), as the
        // similar groups of a large library take seconds to work out.
        if (!isset($state['groups_now'])) {
            $state['groups_now'] = ($state['mode'] ?? 'exact') === 'similar' ? self::get_similar_groups(self::get_visual_distance()) : self::get_exact_duplicate_groups();
        }

        return $state['groups_now'];
    }

    /**
     * The lowest similarity "Merge all similar" can be asked for: what "Visual match strictness" lets into a
     * group at all. Lower would merge nothing more.
     */
    private static function lowest_similarity(): int
    {
        return (int) ceil((64 - self::get_visual_distance()) / 64 * 100);
    }

    /** Where "Merge all" has got to: how long this step took is added to the merge timings. */
    private static function merge_all_progress(array &$state, array $result, float $started): array
    {
        self::note_timing('merge', microtime(true) - $started, false);
        if (!empty($state['batch'])) {
            $state['batch']['seconds'] = (float) ($state['batch']['seconds'] ?? 0) + (microtime(true) - $started);
        }
        $left = 0;
        foreach (array_keys(self::merge_all_groups($state)) as $signature) {
            if (empty($state['skip'][substr(md5((string) $signature), 0, 12)])) {
                $left++;
            }
        }
        unset($state['groups_now']);

        return array('finished' => false, 'result' => $result, 'left' => $left);
    }

    /**
     * The next batch for "Merge all": groups not yet dealt with, in order, until about $state['size'] copies.
     * A group "Merge all" was in the middle of when the plugin was updated is carried on with first. The
     * batch starts in the "prime" phase: how much each image is used decides which one is kept, and that is
     * counted for the whole batch in one read of the site, which stops at a step's deadline like every other
     * read. Null when nothing is left.
     */
    private static function new_merge_batch(array &$state): ?array
    {
        $resume = null;
        if (!empty($state['resume']['key']) && !empty($state['resume']['ids'])) {
            $resume = array('key' => (string) $state['resume']['key'], 'keep' => (int) $state['resume']['keep'], 'copies' => array_map('absint', (array) $state['resume']['ids']));
        }
        $state['resume'] = null;
        self::file_twins(true);

        $copies = $resume ? count($resume['copies']) : 0;
        $chosen = array();
        foreach (self::merge_all_groups($state) as $signature => $ids) {
            $key = substr(md5((string) $signature), 0, 12);
            if (!empty($state['skip'][$key]) || ($resume && $resume['key'] === $key)) {
                continue;
            }
            $chosen[$key] = array_map('absint', (array) $ids);
            $copies += count($ids) - 1;
            if ($copies >= (int) ($state['size'] ?? self::MERGE_BATCH_START)) {
                break;
            }
        }
        if (!$chosen && !$resume) {
            return null;
        }

        $todo = array();
        if ($chosen) {
            $all = array_merge(...array_values($chosen));
            update_meta_cache('post', $all);
            foreach (array_unique($all) as $id) {
                if (!isset(self::$usage_memo[$id]) && get_transient('honeill_mdm_usage_' . $id) === false) {
                    $todo[] = $id;
                }
            }
        }

        return array('phase' => 'prime', 'chosen' => $chosen, 'resume' => $resume, 'prime' => count($todo) > 1 ? self::new_usage_pass($todo, self::is_deep_usage()) : null, 'groups' => array(), 'size' => count($chosen) + ($resume ? 1 : 0), 'copies' => 0, 'seconds' => 0.0);
    }

    /**
     * Once a batch's usage is counted: each group's master, its copies (for similar images, only those at
     * least as similar as was asked for) and the read that finds where they are used. False when none of
     * the batch's groups has anything to merge; they are all marked as dealt with.
     */
    private static function plan_merge_batch(array &$state, array &$batch): bool
    {
        $pending = array();
        if ($batch['resume']) {
            $pending[$batch['resume']['key']] = array('keep' => $batch['resume']['keep'], 'copies' => $batch['resume']['copies'], 'continuing' => true);
        }
        foreach ((array) $batch['chosen'] as $key => $ids) {
            $items = self::build_group_items($ids);
            if (count($items) < 2) {
                $state['skip'][$key] = true;
                continue;
            }
            usort($items, array(__CLASS__, 'sort_items_by_keep_priority'));
            $copies = array_slice($items, 1);
            if (($state['mode'] ?? 'exact') === 'similar') {
                // Only the copies at least as similar to the master as was asked for.
                $master = (string) $items[0]['hash'];
                $copies = array_filter($copies, static function (array $item) use ($master, $state): bool {
                    return $master !== '' && $item['hash'] !== '' && self::similarity_percent($item['hash'], $master) >= (int) $state['min'];
                });
            }
            if (!$copies) {
                $state['skip'][$key] = true;
                continue;
            }
            $pending[$key] = array('keep' => (int) $items[0]['id'], 'copies' => array_values(array_map('intval', wp_list_pluck($copies, 'id'))), 'continuing' => false);
        }
        if (!$pending) {
            return false;
        }

        $ids = array();
        foreach ($pending as $key => $plan) {
            $batch['groups'][$key] = self::merge_plan(($state['mode'] ?? 'exact') === 'similar' ? 'similar' : 'exact', $plan['keep'], $plan['copies'], $plan['continuing'], !empty($state['safe']));
            $ids = array_merge($ids, $batch['groups'][$key]['ids']);
        }
        $batch['phase'] = 'find';
        $batch['find'] = self::new_find_pass($ids);
        $batch['rows'] = null;
        $batch['check'] = null;
        $batch['left'] = array();
        $batch['size'] = count($batch['groups']);
        $batch['copies'] = count($ids);
        $batch['chosen'] = null;
        $batch['resume'] = null;

        return true;
    }
}
