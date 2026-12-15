<?php
/**
 * Stand-ins for WP-CLI, so the plugin's commands can be run by tests/quarantine.php.
 */

namespace WP_CLI\Utils {
    function format_items($format, $rows, $fields)
    {
        $GLOBALS['stub']['cli'][] = array('table', $format, count($rows), $fields);
    }
}

namespace {
    final class WP_CLI
    {
        public static function log($text) { $GLOBALS['stub']['cli'][] = array('log', $text); }
        public static function success($text) { $GLOBALS['stub']['cli'][] = array('success', $text); }
        public static function warning($text) { $GLOBALS['stub']['cli'][] = array('warning', $text); }
        public static function error($text) { throw new RuntimeException($text); }
        public static function confirm($question, $assoc = array())
        {
            if (!isset($assoc['yes'])) {
                throw new RuntimeException('asked: ' . $question);
            }
        }
    }
}
