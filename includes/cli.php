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
}
