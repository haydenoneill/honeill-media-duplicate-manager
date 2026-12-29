<?php
/**
 * Background runs: a scan, or "merge every exact group", carried on by WP-Cron so it keeps going with the
 * tab closed. One run at a time. While a tab is open its status check runs the steps itself, so nothing
 * waits for WP-Cron; with the tab closed, each WP-Cron visit works for up to about 20 seconds.
 */

if (!defined('ABSPATH')) {
    exit;
}

trait Honeill_MDM_Jobs
{
    /** @return array<string,mixed>|null The background run, running or finished, if there is one. */
    private static function get_job(): ?array
    {
        $job = get_option(self::OPT_JOB, null);

        return is_array($job) && !empty($job['kind']) && !empty($job['state']) ? $job : null;
    }

    /** The same, read from the database: another request may have paused or cancelled it. */
    private static function fresh_job(): ?array
    {
        wp_cache_delete(self::OPT_JOB, 'options');

        return self::get_job();
    }

    private static function save_job(array $job): void
    {
        $job['updated'] = time();
        update_option(self::OPT_JOB, $job, false);
    }

    private static function job_active(?array $job): bool
    {
        return $job !== null && in_array($job['state'], array('running', 'paused'), true);
    }

    /**
     * Whether a "Merge all" run is still at work: any, or the one that made the clean-ups of $run. A cancelled one is until
     * the step it was in the middle of ends. Not asked of the run by itself (its steps hold the lock).
     */
    private static function merge_run_busy(string $run = ''): bool
    {
        global $wpdb;

        $job = self::$lock === '' ? self::fresh_job() : null;
        if (!$job || $job['kind'] !== 'merge' || ($run !== '' && (string) ($job['run'] ?? '') !== $run)) {
            return false;
        }
        if (self::job_active($job)) {
            return true;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row (job_lock()).
        return (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::JOB_LOCK)) > time() - 2 * MINUTE_IN_SECONDS;
    }

    private static function job_label(array $job): string
    {
        if ($job['kind'] === 'merge' && ($job['mode'] ?? 'exact') === 'similar') {
            /* translators: %d: the lowest similarity merged, as a percentage. */
            return sprintf(__('Merging every similar image at %d%% or above', 'honeill-media-duplicate-manager'), (int) $job['min']);
        }
        if ($job['kind'] === 'merge') {
            return __('Merging every exact duplicate group', 'honeill-media-duplicate-manager');
        }
        $labels = array(
            'honeill_mdm_scan_exact' => __('Exact duplicate scan', 'honeill-media-duplicate-manager'),
            'honeill_mdm_scan_visual' => __('Similar image scan', 'honeill-media-duplicate-manager'),
            'honeill_mdm_scan_thumbnails' => __('Imported thumbnail check', 'honeill-media-duplicate-manager'),
            'honeill_mdm_scan_bytes' => __('Disk usage measurement', 'honeill-media-duplicate-manager'),
            'honeill_mdm_scan_usage' => __('Usage check', 'honeill-media-duplicate-manager'),
            'honeill_mdm_scan_folders' => __('Uploads folder check', 'honeill-media-duplicate-manager'),
        );

        return $labels[(string) $job['scan']] ?? '';
    }

    /**
     * Start a background run: one of the scans in STEP_SCANS, or "merge_all".
     *
     * @return bool False when another run is still going, or $what isn't something that can run.
     */
    private static function start_job(string $what, int $min = 0): bool
    {
        $merge = in_array($what, array('merge_all', 'merge_similar'), true);
        if (!$merge && !in_array($what, self::STEP_SCANS, true)) {
            return false;
        }
        if (self::job_active(self::fresh_job())) {
            return false;
        }
        self::save_job(array(
            'kind' => $merge ? 'merge' : 'scan',
            'scan' => $merge ? '' : $what,
            'mode' => $what === 'merge_similar' ? 'similar' : 'exact',
            'min' => $what === 'merge_similar' ? max(self::lowest_similarity(), min(100, $min)) : 0,
            'state' => 'running',
            'user' => get_current_user_id(),
            'started' => time(),
            'finished' => 0,
            'seconds' => 0.0,
            'steps' => 0,
            'failed' => 0,
            'stalls' => 0,
            'error' => '',
            'done' => 0,
            'total' => 0,
            'remaining' => 0,
            'groups' => 0,
            'merged' => 0,
            'refs' => 0,
            'freed' => 0,
            'skipped' => array(),
            'skip' => array(),
            'resume' => null,
            'batch' => null,
            'size' => self::MERGE_BATCH_START,
            'phase' => '',
            'part' => 0.0,
            'batch_groups' => 0,
            'last_step' => 0,
            'last_cron' => 0,
            'run' => substr(md5(uniqid((string) wp_rand(), true)), 0, 16),
            'delete_mode' => self::get_delete_mode(),
        ));
        wp_clear_scheduled_hook(self::JOB_HOOK);
        self::job_schedule(0);
        Honeill_MDM_Logger::info('job_started', __('A background run was started.', 'honeill-media-duplicate-manager'), array('what' => $what));

        return true;
    }

    private static function job_schedule(int $delay): void
    {
        if (!wp_next_scheduled(self::JOB_HOOK)) {
            wp_schedule_single_event(time() + $delay, self::JOB_HOOK);
        }
    }

    /** With the daily tidy-up: a run whose next step went missing gets one. */
    public static function job_nudge(): void
    {
        $job = self::get_job();
        if ($job && $job['state'] === 'running') {
            self::job_schedule(0);
        }
    }

    /**
     * One step at a time, whoever asks: the page and WP-Cron can both turn up. The lock is a row that only
     * one request can insert; one left behind by a step that died is taken over after two minutes.
     */
    private static function job_lock(): bool
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock has to be read from and written to the database itself.
        // "time:token": the time says when a lock left behind can be taken over, the token whose lock it is.
        $mine = time() . ':' . wp_generate_password(12, false, false);
        $made = $wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::JOB_LOCK, $mine));
        if (!$made) {
            $held = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::JOB_LOCK));
            if ((int) $held > time() - 2 * MINUTE_IN_SECONDS) {
                return false;
            }
            $made = $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $mine, self::JOB_LOCK, $held));
        }
        if ($made) {
            self::$lock = $mine;
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

        return (bool) $made;
    }

    private static function job_unlock(): void
    {
        global $wpdb;

        // Only this request's own lock: one that was taken over (after two minutes) belongs to another step now.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock row, written the same way.
        $wpdb->delete($wpdb->options, array('option_name' => self::JOB_LOCK, 'option_value' => self::$lock));
        self::$lock = '';
    }

    /**
     * WP-Cron's turn: steps for up to about 20 seconds, as the person who started the run (so the log says
     * who, and nothing runs for someone who has since lost the right to).
     *
     * ponytail: WP-Cron only runs when the site gets a request, and starts at most once a minute, so with
     * the tab closed a run moves in bursts. A loopback chain would be the upgrade if that proves too slow.
     */
    public static function job_cron(): void
    {
        $job = self::fresh_job();
        if (!$job || $job['state'] !== 'running') {
            return;
        }
        if (!user_can((int) $job['user'], 'manage_options')) {
            $job['state'] = 'stalled';
            $job['error'] = __('The person who started this run can no longer manage the site, so it was stopped.', 'honeill-media-duplicate-manager');
            $job['finished'] = time();
            self::save_job($job);
            return;
        }
        // Only for these steps: whatever else runs in this request (other plugins' scheduled tasks) gets the user it had.
        $before = get_current_user_id();
        wp_set_current_user((int) $job['user']);

        $limit = (int) ini_get('max_execution_time');
        $slice = (float) ($job['kind'] === 'merge' ? self::MERGE_TIME_BUDGET : self::STEP_TIME_BUDGET);
        $end = microtime(true) + max($slice, min(20, $limit > 0 ? $limit - 10 : 20));
        try {
            do {
                $more = self::job_run($slice);
            } while ($more && microtime(true) + $slice < $end);
        } finally {
            wp_set_current_user($before);
        }
    }

    /**
     * Run one step of the background run, if it is running and no other request is in the middle of one.
     *
     * @return bool True when the run has more to do.
     */
    private static function job_run(float $budget): bool
    {
        $job = self::fresh_job();
        if (!$job || $job['state'] !== 'running') {
            return false;
        }
        if (!self::job_lock()) {
            self::job_schedule(MINUTE_IN_SECONDS);
            return false;
        }
        // The next step is booked before this one starts, so a step that dies doesn't end the run.
        self::job_schedule(wp_doing_cron() ? 0 : MINUTE_IN_SECONDS);
        // A closed tab doesn't stop a step half-way, and a step PHP stops (out of time or memory) unlocks
        // the run straight away with a smaller batch, rather than leaving it stuck for two minutes. Every
        // part of a step can be done again safely, so the next one just picks up from the last saved state.
        ignore_user_abort(true);
        $ended = false;
        register_shutdown_function(static function () use (&$ended): void {
            if (!$ended) {
                self::job_died();
            }
        });

        $started = microtime(true);
        try {
            self::job_slice($job, $budget);
        } catch (Throwable $e) {
            $job['failed'] = (int) $job['failed'] + 1;
            $job['stalls'] = (int) $job['stalls'] + 1;
            $job['error'] = substr($e->getMessage(), 0, 300);
            Honeill_MDM_Logger::error('job_step', __('A step of a background run failed and was passed over; the run carried on.', 'honeill-media-duplicate-manager'), array('kind' => $job['kind'], 'scan' => $job['scan'], 'error' => $job['error']));
        }
        if ($job['state'] === 'running' && (int) $job['stalls'] >= self::JOB_MAX_STALLS) {
            $job['state'] = 'stalled';
        }
        $job['steps'] = (int) $job['steps'] + 1;
        $job['seconds'] = (float) $job['seconds'] + (microtime(true) - $started);
        $job['last_step'] = time();
        if (wp_doing_cron()) {
            $job['last_cron'] = time();
        }

        // Paused or cancelled while this step ran: that stands.
        $stored = self::fresh_job();
        if ($stored && $stored['state'] !== 'running' && $job['state'] === 'running') {
            $job['state'] = $stored['state'];
        }
        if ($job['state'] !== 'running') {
            $job['finished'] = time();
            wp_clear_scheduled_hook(self::JOB_HOOK);
            if ($job['state'] !== 'paused') {
                self::merge_job_close($job);
            }
            if ($job['state'] === 'done' || $job['state'] === 'stalled') {
                Honeill_MDM_Logger::log($job['state'] === 'done' ? Honeill_MDM_Logger::INFO : Honeill_MDM_Logger::WARNING, 'job_finished', $job['state'] === 'done' ? __('A background run finished.', 'honeill-media-duplicate-manager') : __('A background run stopped itself: several steps in a row finished nothing.', 'honeill-media-duplicate-manager'), array('kind' => $job['kind'], 'scan' => $job['scan'], 'steps' => $job['steps'], 'failed' => $job['failed'], 'seconds' => round((float) $job['seconds'], 1), 'error' => $job['error']));
            }
        }
        self::save_job($job);
        self::job_unlock();
        $ended = true;

        return $job['state'] === 'running';
    }

    /** A step that PHP stopped part-way: noted, the batch made smaller, and the run unlocked. */
    private static function job_died(): void
    {
        $job = self::fresh_job();
        if ($job) {
            $error = error_get_last();
            $error = $error && in_array($error['type'], array(E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true) ? $error : null;
            $job['failed'] = (int) $job['failed'] + 1;
            $job['stalls'] = (int) $job['stalls'] + 1;
            $job['error'] = substr($error ? (string) $error['message'] : __('A step was stopped before it finished.', 'honeill-media-duplicate-manager'), 0, 300);
            $job['size'] = max(self::MERGE_BATCH_MIN, intdiv((int) ($job['size'] ?? self::MERGE_BATCH_START), 2));
            if (!empty($job['batch'])) {
                // The next batch is sized from how long this one took, and the step that died isn't timed: count it as a
                // minute, so the next batch comes out smaller. ponytail: a guess; time the step itself if it proves off.
                $job['batch']['seconds'] = (float) ($job['batch']['seconds'] ?? 0) + MINUTE_IN_SECONDS;
            }
            if ($job['state'] === 'running' && (int) $job['stalls'] >= self::JOB_MAX_STALLS) {
                $job['state'] = 'stalled';
                $job['finished'] = time();
                wp_clear_scheduled_hook(self::JOB_HOOK);
            }
            self::save_job($job);
            Honeill_MDM_Logger::error('job_step', __('A step of a background run was stopped before it finished; the run carries on with a smaller batch.', 'honeill-media-duplicate-manager'), array('kind' => $job['kind'], 'scan' => $job['scan'], 'error' => $job['error']));
        }
        self::job_unlock();
    }

    /** One slice of the run's work. Marks the run done when nothing is left. */
    private static function job_slice(array &$job, float $budget): void
    {
        if ($job['kind'] === 'scan') {
            $before = array((int) $job['done'], (int) $job['remaining']);
            $progress = self::scan_step_progress((string) $job['scan'], $budget);
            $job['done'] = $progress['done'];
            $job['total'] = $progress['total'];
            $job['remaining'] = $progress['remaining'];
            $moved = $progress['checking'] || (int) $job['steps'] === 0 || array($progress['done'], $progress['remaining']) !== $before;
            $job['stalls'] = $moved ? 0 : (int) $job['stalls'] + 1;
            if ($progress['remaining'] <= 0) {
                $job['state'] = 'done';
            }
            return;
        }

        // Carried on after a pause (no last step), or by a page opened after an hour without a step: something may have
        // started to use a copy since, so the batch is checked again. So it is after an update: this version may know
        // of uses that the one before didn't. Not for WP-Cron's own gaps: on a quiet site
        // every step could follow one, and the check would never end.
        $last = (int) ($job['last_step'] ?? 0);
        if (in_array($job['batch']['phase'] ?? '', array('check', 'finish'), true) && (!$last || ($job['version'] ?? '') !== self::VERSION || (!wp_doing_cron() && time() - $last > HOUR_IN_SECONDS))) {
            $job['batch']['check'] = self::merge_check_pass((array) $job['batch']['groups']);
            $job['batch']['phase'] = 'check';
        }

        $job['version'] = self::VERSION;

        self::$run = (string) $job['run'];
        $state = array('skip' => (array) $job['skip'], 'resume' => $job['resume'], 'current' => '', 'batch' => $job['batch'] ?? null, 'mode' => $job['mode'] ?? 'exact', 'min' => (int) ($job['min'] ?? 0), 'size' => (int) ($job['size'] ?? self::MERGE_BATCH_START), 'safe' => ($job['delete_mode'] ?? '') === 'repoint');
        $deadline = microtime(true) + $budget;
        do {
            try {
                $step = self::merge_all_in_turn($state, $deadline);
            } catch (Throwable $e) {
                // One group that can't be merged doesn't stop the rest: it is passed over, and said so.
                foreach (array_filter(explode(',', (string) $state['current'])) as $key) {
                    $state['skip'][$key] = true;
                }
                self::merge_batch_drop($state['batch']);
                $state['resume'] = null;
                $state['batch'] = null;
                $job['skip'] = $state['skip'];
                $job['resume'] = null;
                $job['batch'] = null;
                self::$run = '';
                throw $e;
            }
            if ($step['finished']) {
                $job['state'] = 'done';
                $job['remaining'] = 0;
                break;
            }
            $result = $step['result'];
            $stayed = ($job['delete_mode'] ?? '') === 'delete' ? (int) ($result['stayed'] ?? 0) : 0;
            if ($stayed > 0) {
                $result['skipped']['safemode'] = (int) ($result['skipped']['safemode'] ?? 0) + $stayed;
            }
            $job['merged'] = (int) $job['merged'] + (int) $result['done'] - $stayed;
            $job['refs'] = (int) $job['refs'] + (int) $result['refs'];
            $job['freed'] = (int) $job['freed'] + (int) $result['freed'];
            foreach ((array) $result['skipped'] as $reason => $n) {
                $job['skipped'][$reason] = (int) ($job['skipped'][$reason] ?? 0) + (int) $n;
            }
            $job['groups'] = (int) $job['groups'] + (int) $result['groups'];
            $job['remaining'] = $step['left'];
            $job['stalls'] = 0;
        } while (microtime(true) < $deadline);
        self::$run = '';
        $job['skip'] = $state['skip'];
        $job['resume'] = $state['resume'];
        $job['batch'] = $state['batch'];
        $job['size'] = $state['size'];
        list($job['phase'], $job['part']) = self::merge_batch_progress($state['batch']);
        $job['batch_groups'] = $state['batch'] ? (int) $state['batch']['size'] : 0;
    }

    /**
     * What the page shows of a run.
     *
     * @return array{state:string,label:string,text:string,percent:?int,can:string[],ran:bool}
     */
    private static function job_view(array $job, bool $ran = false): array
    {
        $state = (string) $job['state'];
        $parts = array();
        $percent = null;
        if ($job['kind'] === 'scan') {
            /* translators: 1: number checked so far, 2: total number. */
            $parts[] = sprintf(__('%1$s of %2$s checked.', 'honeill-media-duplicate-manager'), number_format_i18n((int) $job['done']), number_format_i18n((int) $job['total']));
            $percent = (int) $job['total'] > 0 ? (int) floor(((int) $job['done'] / (int) $job['total']) * 100) : ($state === 'done' ? 100 : 0);
        } else {
            $freed = size_format((int) $job['freed'], 1) ?: '0 B';
            // Worded by the setting the run started with (runs from before 1.3.1 don't have it), not today's.
            if ((string) ($job['delete_mode'] ?? self::get_delete_mode()) === 'delete') {
                /* translators: 1: number of groups, 2: number of copies, 3: disk space, 4: number of references. */
                $parts[] = sprintf(__('Groups merged: %1$s. Copies moved to quarantine: %2$s (%3$s). References repointed: %4$s.', 'honeill-media-duplicate-manager'), number_format_i18n((int) $job['groups']), number_format_i18n((int) $job['merged']), $freed, number_format_i18n((int) $job['refs']));
            } else {
                /* translators: 1: number of groups, 2: number of references. */
                $parts[] = sprintf(__('Groups dealt with: %1$s. References repointed: %2$s. Safe mode is on, so no file was removed.', 'honeill-media-duplicate-manager'), number_format_i18n((int) $job['groups']), number_format_i18n((int) $job['refs']));
            }
            if (self::job_active($job)) {
                /* translators: %s: number of groups. */
                $parts[] = sprintf(__('Groups to go: %s.', 'honeill-media-duplicate-manager'), number_format_i18n((int) $job['remaining']));
                if ((string) ($job['phase'] ?? '') !== '') {
                    $parts[] = (string) $job['phase'];
                }
            }
            foreach ((array) $job['skipped'] as $reason => $n) {
                if ((int) $n > 0) {
                    $parts[] = self::skip_reason_text((string) $reason, (int) $n);
                }
            }
            // The batch being worked on counts for as much of itself as is done, so the bar moves within a batch.
            $total = (int) $job['groups'] + (int) $job['remaining'];
            $partly = min((int) ($job['batch_groups'] ?? 0), (int) $job['remaining']) * (float) ($job['part'] ?? 0);
            $percent = $total > 0 ? (int) floor((((int) $job['groups'] + $partly) / $total) * 100) : ($state === 'done' ? 100 : 0);
        }
        if ($state === 'running' && (int) ($job['last_step'] ?? 0) > 0) {
            $ago = max(0, time() - (int) $job['last_step']);
            /* translators: %s: how long ago, e.g. "12 seconds". */
            $parts[] = sprintf(__('Still working: the last step finished %s ago.', 'honeill-media-duplicate-manager'), self::duration_text((float) $ago));
            $cron = max((int) ($job['last_cron'] ?? 0), (int) $job['started']);
            if (time() - $cron > self::JOB_CRON_QUIET) {
                $parts[] = __('The site\'s scheduled tasks (WP-Cron) haven\'t run a step for a while, so this run only moves while this page is open. Keep the tab open, or ask your host to check WP-Cron.', 'honeill-media-duplicate-manager');
            }
        }
        if ((int) $job['failed'] > 0) {
            /* translators: %s: number of steps. */
            $parts[] = sprintf(__('Steps that failed and were passed over: %s (the Diagnostics tab has the details).', 'honeill-media-duplicate-manager'), number_format_i18n((int) $job['failed']));
        }

        $states = array(
            'running' => __('Running. It carries on if you close this tab, whenever the site is visited.', 'honeill-media-duplicate-manager'),
            'paused' => __('Paused.', 'honeill-media-duplicate-manager'),
            'done' => __('Finished.', 'honeill-media-duplicate-manager'),
            'cancelled' => $job['kind'] === 'merge' ? __('Cancelled. What was already merged stays merged, and can be undone from the Clean-up Log.', 'honeill-media-duplicate-manager') : __('Cancelled. What was already checked is kept.', 'honeill-media-duplicate-manager'),
            'stalled' => (string) $job['error'] !== '' && (int) $job['failed'] === 0 ? (string) $job['error'] : __('Stopped: several steps in a row finished nothing. The Diagnostics tab has the details.', 'honeill-media-duplicate-manager'),
        );
        $parts[] = $states[$state] ?? '';

        $can = array('running' => array('pause', 'cancel'), 'paused' => array('resume', 'cancel'));

        return array(
            'state' => $state,
            'label' => self::job_label($job),
            'text' => trim(implode(' ', $parts)),
            'percent' => $percent,
            'can' => $can[$state] ?? array('dismiss'),
            'ran' => $ran,
        );
    }

    /** Pause, carry on with, cancel or hide the run. @return array<string,mixed>|null The run afterwards. */
    private static function job_control(string $do): ?array
    {
        $job = self::fresh_job();
        if (!$job) {
            return null;
        }
        if ($do === 'pause' && $job['state'] === 'running') {
            $job['state'] = 'paused';
            wp_clear_scheduled_hook(self::JOB_HOOK);
        } elseif ($do === 'resume' && $job['state'] === 'paused') {
            $job['state'] = 'running';
            $job['stalls'] = 0;
            $job['last_step'] = 0;
            self::save_job($job);
            self::job_schedule(0);
            return $job;
        } elseif ($do === 'cancel' && self::job_active($job)) {
            $job['state'] = 'cancelled';
            $job['finished'] = time();
            wp_clear_scheduled_hook(self::JOB_HOOK);
            // With a step running, that step sees the cancel when it ends and closes the batch itself.
            if (self::job_lock()) {
                self::merge_job_close($job);
                self::save_job($job);
                self::job_unlock();
                return $job;
            }
        } elseif ($do === 'dismiss' && !self::job_active($job)) {
            delete_option(self::OPT_JOB);
            return null;
        } else {
            return $job;
        }
        self::save_job($job);

        return $job;
    }

    /** The page's status check. While the run is running, the check itself does a step, so an open tab keeps it moving. */
    public static function ajax_job(): void
    {
        self::verify_ajax('honeill_mdm_job');

        $do = self::post_key('do', 'status');
        $ran = false;
        if ($do === 'status') {
            $job = self::fresh_job();
            if ($job && $job['state'] === 'running') {
                $before = (int) $job['steps'];
                self::job_run((float) ($job['kind'] === 'merge' ? self::MERGE_TIME_BUDGET : self::STEP_TIME_BUDGET));
                $job = self::fresh_job();
                $ran = $job && (int) $job['steps'] > $before;
            } elseif ($job && in_array($job['state'], array('cancelled', 'stalled'), true) && !empty($job['batch']) && self::job_lock()) {
                // Ended while a step was stopped part-way: its batch is closed now.
                $job = self::fresh_job();
                if ($job && !empty($job['batch'])) {
                    self::merge_job_close($job);
                    self::save_job($job);
                }
                self::job_unlock();
            }
        } else {
            $job = self::job_control($do);
        }

        wp_send_json_success(array('job' => $job ? self::job_view($job, $ran) : null));
    }

    /** The same buttons without JavaScript. */
    public static function job_control_action(): void
    {
        self::verify_action('honeill_mdm_job');

        self::job_control(self::post_key('do'));
        wp_safe_redirect(self::admin_url(in_array(self::post_key('tab'), self::TABS, true) ? self::post_key('tab') : 'overview'));
        exit;
    }

    public static function job_start_action(): void
    {
        self::verify_action('honeill_mdm_job_start');

        $tab = in_array(self::post_key('tab'), self::TABS, true) ? self::post_key('tab') : 'overview';
        if (!self::start_job(self::post_key('what'), self::post_int('min'))) {
            self::flash('warning', __('Another background run is still going. Wait for it to finish, or cancel it, then try again.', 'honeill-media-duplicate-manager'));
            wp_safe_redirect(self::admin_url($tab, array('honeill_mdm_notice' => 'message')));
            exit;
        }
        wp_safe_redirect(self::admin_url($tab));
        exit;
    }

    /** The run's panel, at the top of every tab while there is one. */
    private static function render_job_panel(string $tab): void
    {
        $job = self::get_job();
        if (!$job) {
            return;
        }
        $view = self::job_view($job);
        echo '<form class="honeill-mdm-panel honeill-mdm-job" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" data-state="' . esc_attr($view['state']) . '">';
        self::nonce_field('honeill_mdm_job');
        echo '<input type="hidden" name="action" value="honeill_mdm_job_control"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
        echo '<h2>' . esc_html($view['label']) . '</h2>';
        echo '<div class="honeill-mdm-progress" aria-hidden="true"><span style="width:' . esc_attr((string) (int) $view['percent']) . '%"></span></div>';
        echo '<p class="honeill-mdm-job__text" role="status">' . esc_html($view['text']) . '</p>';
        echo '<p class="honeill-mdm-job__actions">';
        $buttons = array(
            'pause' => __('Pause', 'honeill-media-duplicate-manager'),
            'resume' => __('Carry on', 'honeill-media-duplicate-manager'),
            'cancel' => __('Cancel', 'honeill-media-duplicate-manager'),
            'dismiss' => __('Hide this', 'honeill-media-duplicate-manager'),
        );
        $confirm = $job['kind'] === 'merge' ? __('Cancel now? The batch being worked on stops where it is: its copies aren\'t merged, and any references already moved for it stay moved and can be undone from the Clean-up Log. Everything merged before it stays merged. To stop without leaving anything part-done, use Pause instead and carry on later.', 'honeill-media-duplicate-manager') : '';
        foreach ($buttons as $do => $label) {
            echo '<button type="submit" class="button" name="do" value="' . esc_attr($do) . '"' . ($do === 'cancel' && $confirm !== '' ? ' data-confirm="' . esc_attr($confirm) . '"' : '') . (in_array($do, $view['can'], true) ? '' : ' hidden') . '>' . esc_html($label) . '</button> ';
        }
        echo '</p></form>';
    }

    /** A button that starts a background run, shown where the same thing can be run in the page. */
    private static function render_job_start(string $what, string $tab, string $label, string $confirm = '', string $class = 'button', string $fields = ''): void
    {
        if (self::job_active(self::get_job())) {
            return;
        }
        echo '<form class="honeill-mdm-inline-form honeill-mdm-job-start" method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($confirm !== '' ? ' data-confirm="' . esc_attr($confirm) . '"' : '') . '>';
        self::nonce_field('honeill_mdm_job_start');
        echo '<input type="hidden" name="action" value="honeill_mdm_job_start"><input type="hidden" name="what" value="' . esc_attr($what) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">';
        echo wp_kses($fields, array('label' => array('class' => true), 'input' => array('type' => true, 'name' => true, 'min' => true, 'max' => true, 'step' => true, 'value' => true, 'aria-describedby' => true)));
        echo '<button type="submit" class="' . esc_attr($class) . '">' . esc_html($label) . '</button>';
        echo '</form>';
    }

    /**
     * For the plugin's own WP-CLI commands (includes/cli.php): one slice of a scan by its short name.
     *
     * @internal
     * @return array{done:int,total:int,remaining:int,checking:bool}|null Null for a name that isn't a scan.
     */
    public static function cli_scan_step(string $name, bool $restart = false): ?array
    {
        $scans = array('exact' => 'honeill_mdm_scan_exact', 'similar' => 'honeill_mdm_scan_visual', 'thumbnails' => 'honeill_mdm_scan_thumbnails', 'disk' => 'honeill_mdm_scan_bytes', 'usage' => 'honeill_mdm_scan_usage', 'folders' => 'honeill_mdm_scan_folders');
        if (!isset($scans[$name])) {
            return null;
        }
        if ($restart) {
            self::forget_scan($scans[$name]);
        }

        return self::scan_step_progress($scans[$name], (float) self::SCAN_TIME_BUDGET);
    }

    /** @internal For WP-CLI: have the next scan step look for files that have changed since they were scanned. */
    public static function cli_recheck(): void
    {
        self::start_freshness_pass();
    }

    /**
     * @internal For WP-CLI: what "merge --exact" would do, and what it does with the copies.
     * @return array{groups:int,copies:int,bytes:int,mode:string,busy:bool}
     */
    public static function cli_merge_plan(): array
    {
        $groups = self::get_exact_duplicate_groups();
        $savings = self::potential_savings($groups);

        return array('groups' => count($groups), 'copies' => (int) $savings['count'], 'bytes' => (int) $savings['bytes'], 'mode' => self::get_delete_mode(), 'busy' => self::merge_run_busy());
    }

    /**
     * @internal For WP-CLI: one slice of "merge every exact group". Pass the same $state back each time. Nothing on the site
     * says that such a run is at work, so while a batch is under way it keeps the turn from one slice to the next.
     * @return array{finished:bool,result:?array,left:int}
     */
    public static function cli_merge_step(array &$state, float $budget = self::MERGE_TIME_BUDGET): array
    {
        if (self::$turns === 0 && !self::take_turn()) {
            return array('finished' => false, 'result' => null, 'left' => 0); // something else is at work: the next slice waits for it again
        }
        $state += array('skip' => array(), 'resume' => null, 'current' => '', 'batch' => null, 'run' => substr(md5(uniqid((string) wp_rand(), true)), 0, 16));
        self::$run = (string) $state['run'];
        try {
            $step = self::merge_all_in_turn($state, microtime(true) + $budget);
        } finally {
            self::$run = '';
            if (empty($state['batch'])) {
                self::end_turn();
            }
        }

        return $step;
    }

    /**
     * @internal For WP-CLI: the figures of "report", as label and value.
     * @return array<int,array{item:string,value:string}>
     */
    public static function cli_report(): array
    {
        $images = self::count_image_attachments();
        $exact = self::get_exact_duplicate_groups();
        $exact_savings = self::potential_savings($exact);
        $capped = false;
        $similar = self::get_similar_groups(self::get_visual_distance(), $capped);
        $held = self::quarantine_totals();
        $thumbs = self::variant_totals();
        $timings = get_option(self::OPT_TIMINGS, array());
        $rows = array(
            'Images' => number_format_i18n($images),
            'Exact scan: images checked' => number_format_i18n(min($images, self::scan_counts('exact')['done'])),
            'Similar scan: images checked' => number_format_i18n(min($images, self::scan_counts('similar')['done'])),
            'Fingerprint table' => Honeill_MDM_Fingerprints::ready() ? (self::fingerprints_moved() ? 'ready' : 'moving scan results into it') : 'not created',
            'Exact duplicate groups' => number_format_i18n(count($exact)),
            'Exact copies that could be merged' => number_format_i18n((int) $exact_savings['count']) . ' (' . (size_format((int) $exact_savings['bytes'], 1) ?: '0 B') . ')',
            'Similar image groups' => number_format_i18n(count($similar)) . ($capped ? '+' : ''),
            'Imported thumbnails' => number_format_i18n((int) $thumbs['count']) . ' (' . (size_format((int) $thumbs['bytes'], 1) ?: '0 B') . ')',
            'In quarantine' => number_format_i18n((int) $held['entries']) . ' clean-ups (' . (size_format((int) $held['bytes'], 1) ?: '0 B') . ')',
            'Freed by this plugin' => size_format((int) get_option(self::OPT_FREED, 0), 1) ?: '0 B',
            'When merging' => self::get_delete_mode() === 'delete' ? 'copies go to quarantine for ' . self::get_quarantine_days() . ' days' : 'Safe mode: references are repointed, no file is removed',
        );
        foreach (array('honeill_mdm_scan_exact' => 'Last exact scan took', 'honeill_mdm_scan_visual' => 'Last similar scan took') as $scan => $label) {
            if (is_array($timings) && !empty($timings[$scan]['finished'])) {
                $rows[$label] = self::duration_text((float) $timings[$scan]['seconds']);
            }
        }

        $out = array();
        foreach ($rows as $item => $value) {
            $out[] = array('item' => $item, 'value' => (string) $value);
        }

        return $out;
    }

    /** "42 seconds", "3 minutes 5 seconds", "1 hour 12 minutes". */
    private static function duration_text(float $seconds): string
    {
        $seconds = (int) round($seconds);
        if ($seconds < 60) {
            /* translators: %s: number of seconds. */
            return sprintf(_n('%s second', '%s seconds', max(1, $seconds), 'honeill-media-duplicate-manager'), number_format_i18n(max(1, $seconds)));
        }
        $minutes = intdiv($seconds, 60);
        if ($minutes < 60) {
            /* translators: 1: number of minutes, 2: number of seconds. */
            return sprintf(__('%1$s min %2$s s', 'honeill-media-duplicate-manager'), number_format_i18n($minutes), number_format_i18n($seconds % 60));
        }

        /* translators: 1: number of hours, 2: number of minutes. */
        return sprintf(__('%1$s h %2$s min', 'honeill-media-duplicate-manager'), number_format_i18n(intdiv($minutes, 60)), number_format_i18n($minutes % 60));
    }
}
