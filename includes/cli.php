<?php
/**
 * WP-CLI: wp honeill-mdm stats | diagnostics [clear].
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Media Duplicate Manager from the command line.
 */
final class Honeill_MDM_CLI
{
    /**
     * Show library and clean-up figures.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table, json or yaml. Default table.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function stats($args, $assoc): void
    {
        $rows = array();
        foreach (Honeill_MDM::stats() as $key => $value) {
            $rows[] = array('item' => $key, 'value' => (string) $value);
        }
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('item', 'value'));
    }

    /**
     * Show the plugin's diagnostics, or empty them.
     *
     * ## OPTIONS
     *
     * [<action>]
     * : "clear" empties the diagnostics.
     *
     * [--limit=<limit>]
     * : How many entries. Default 50.
     *
     * [--format=<format>]
     * : table, json or csv. Default table.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function diagnostics($args, $assoc): void
    {
        if (($args[0] ?? '') === 'clear') {
            Honeill_MDM_Logger::clear();
            WP_CLI::success('Diagnostics cleared.');
            return;
        }
        $names = array(1 => 'error', 2 => 'warning', 3 => 'info', 4 => 'debug');
        $rows = array();
        foreach (Honeill_MDM_Logger::entries(Honeill_MDM_Logger::DEBUG, max(1, (int) ($assoc['limit'] ?? 50))) as $row) {
            $rows[] = array('time' => $row->logged_at, 'level' => $names[(int) $row->level] ?? '', 'code' => $row->code, 'message' => $row->message, 'context' => $row->context);
        }
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('time', 'level', 'code', 'message', 'context'));
    }

    /**
     * Run scans to the end. With no scan named, the exact and similar scans.
     *
     * ## OPTIONS
     *
     * [--exact]
     * : The exact duplicate scan.
     *
     * [--similar]
     * : The similar image scan.
     *
     * [--thumbnails]
     * : The imported thumbnail check.
     *
     * [--disk]
     * : Measure disk usage.
     *
     * [--usage]
     * : Check where attachments are used.
     *
     * [--folders]
     * : Check the whole uploads folder.
     *
     * [--restart]
     * : Forget what the named scans have stored and start them from the beginning.
     *
     * ## EXAMPLES
     *
     *     wp honeill-mdm scan
     *     wp honeill-mdm scan --exact --restart
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function scan($args, $assoc): void
    {
        $names = array_values(array_intersect(array('exact', 'similar', 'thumbnails', 'disk', 'usage', 'folders'), array_keys($assoc)));
        $names = $names ? $names : array('exact', 'similar');
        // Files that have changed since they were scanned are found first, and scanned again.
        Honeill_MDM::cli_recheck();
        foreach ($names as $name) {
            $restart = isset($assoc['restart']);
            $last = '';
            $same = 0;
            do {
                $progress = Honeill_MDM::cli_scan_step($name, $restart);
                $restart = false;
                if ($progress === null) {
                    WP_CLI::error("Unknown scan: {$name}");
                }
                $now = $progress['done'] . '/' . $progress['total'];
                $same = $now === $last && !$progress['checking'] ? $same + 1 : 0;
                if ($now !== $last) {
                    WP_CLI::log(sprintf('%s: %d of %d', $name, $progress['done'], $progress['total']));
                }
                $last = $now;
                if ($same >= 5) {
                    WP_CLI::warning("The {$name} scan stopped moving with {$progress['remaining']} left. Look at: wp honeill-mdm diagnostics");
                    break;
                }
            } while ($progress['remaining'] > 0);
            if ($progress['remaining'] <= 0) {
                WP_CLI::success("The {$name} scan is finished.");
            }
        }
    }

    /**
     * Merge every exact duplicate group into its suggested master: the copy used on the site, then the
     * highest resolution, then the oldest. What happens to the copies follows the plugin's setting:
     * quarantine, or nothing in Safe mode. Every merge is in the Clean-up Log and can be undone from there.
     *
     * ## OPTIONS
     *
     * --exact
     * : Exact duplicates (similar images are only ever merged by hand).
     *
     * [--dry-run]
     * : Say what would be merged and stop.
     *
     * [--yes]
     * : Don't ask before starting.
     *
     * ## EXAMPLES
     *
     *     wp honeill-mdm merge --exact --dry-run
     *     wp honeill-mdm merge --exact --yes
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function merge($args, $assoc): void
    {
        if (!isset($assoc['exact'])) {
            WP_CLI::error('Say what to merge: --exact merges every exact duplicate group into its suggested master.');
        }
        $plan = Honeill_MDM::cli_merge_plan();
        if ($plan['groups'] < 1) {
            WP_CLI::success('There are no exact duplicate groups. If the library has changed, run: wp honeill-mdm scan --exact');
            return;
        }
        $mode = $plan['mode'] === 'delete' ? 'Their references move to the master and they go to quarantine.' : 'Safe mode is on: their references move to the master and no file is removed.';
        WP_CLI::log(sprintf('%d groups, about %d copies (%s). %s', $plan['groups'], $plan['copies'], size_format($plan['bytes'], 1) ?: '0 B', $mode));
        if (isset($assoc['dry-run'])) {
            return;
        }
        WP_CLI::confirm('Merge them?', $assoc);

        $state = array();
        $totals = array('groups' => 0, 'copies' => 0, 'refs' => 0, 'bytes' => 0, 'skipped' => 0);
        do {
            $step = Honeill_MDM::cli_merge_step($state);
            if ($step['result']['groups'] > 0) {
                $totals['groups'] += (int) $step['result']['groups'];
                $totals['copies'] += (int) $step['result']['done'];
                $totals['refs'] += (int) $step['result']['refs'];
                $totals['bytes'] += (int) $step['result']['freed'];
                $totals['skipped'] += (int) array_sum((array) $step['result']['skipped']);
                WP_CLI::log(sprintf('%d groups done, %d to go', $totals['groups'], $step['left']));
            }
        } while (!$step['finished']);

        if ($totals['skipped'] > 0) {
            WP_CLI::warning(sprintf('%d copies were left where they are. The reasons are in: wp honeill-mdm diagnostics', $totals['skipped']));
        }
        WP_CLI::success(sprintf('%d groups dealt with: %d copies merged, %d references repointed, %s moved to quarantine. Undo from the Clean-up Log.', $totals['groups'], $totals['copies'], $totals['refs'], size_format($totals['bytes'], 1) ?: '0 B'));
    }

    /**
     * What the scans have found and what could be merged.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : table, json, csv or yaml. Default table.
     *
     * @param array<int,string>    $args
     * @param array<string,string> $assoc
     */
    public function report($args, $assoc): void
    {
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', Honeill_MDM::cli_report(), array('item', 'value'));
    }
}
