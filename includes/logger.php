<?php
/**
 * Activity and error log for Honeill Media Duplicate Manager.
 *
 * Shared across the Honeill plugins: each copy differs only in the class name, the constants
 * below, the text domain and the two filter names in prune() (written out in full so WordPress's
 * Plugin Check can see they carry the plugin's prefix). Entries go to the plugin's own database table, never to a file (files under uploads can
 * be publicly readable on misconfigured servers), and are pruned daily. Secrets, credentials and
 * IP addresses are redacted before anything is written.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_Media_Duplicate_Manager_Logger
{
    const PREFIX = 'honeill_media_duplicate_manager';
    const DB_VERSION = '1';

    const OFF = 0;
    const ERROR = 1;
    const WARNING = 2;
    const INFO = 3;
    const DEBUG = 4;

    /** @var callable|null Returns secrets (licence keys and the like) to strip from messages. */
    private static $secrets = null;

    public static function boot(?callable $secrets = null): void
    {
        self::$secrets = $secrets;
        add_action('admin_init', array(__CLASS__, 'maybe_install'));
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . self::PREFIX . '_log';
    }

    /** @return array<int,string> */
    public static function levels(): array
    {
        return array(
            self::OFF     => __('Off', 'honeill-media-duplicate-manager'),
            self::ERROR   => __('Errors', 'honeill-media-duplicate-manager'),
            self::WARNING => __('Errors and warnings', 'honeill-media-duplicate-manager'),
            self::INFO    => __('Errors, warnings and activity', 'honeill-media-duplicate-manager'),
            self::DEBUG   => __('Everything (debug, switches off after 24 hours)', 'honeill-media-duplicate-manager'),
        );
    }

    public static function maybe_install(): void
    {
        if (get_option(self::PREFIX . '_log_db') === self::DB_VERSION) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta('CREATE TABLE ' . self::table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  logged_at datetime NOT NULL,
  level tinyint(1) unsigned NOT NULL,
  code varchar(64) NOT NULL DEFAULT '',
  message text NOT NULL,
  context longtext NOT NULL,
  PRIMARY KEY  (id),
  KEY logged_at (logged_at),
  KEY level (level)
) " . $wpdb->get_charset_collate() . ';');
        update_option(self::PREFIX . '_log_db', self::DB_VERSION);
    }

    /** The current level. Debug reverts to the level before it once its 24 hours are up. */
    public static function level(): int
    {
        $setting = get_option(self::PREFIX . '_log_level', array());
        if (!is_array($setting) || !isset($setting['level'])) {
            return self::WARNING;
        }
        $level = (int) $setting['level'];
        if ($level === self::DEBUG && (int) ($setting['until'] ?? 0) < time()) {
            $level = (int) ($setting['previous'] ?? self::WARNING);
            update_option(self::PREFIX . '_log_level', array('level' => $level), false);
        }
        return max(self::OFF, min(self::DEBUG, $level));
    }

    public static function set_level(int $level): void
    {
        $level = max(self::OFF, min(self::DEBUG, $level));
        $current = self::level();
        $setting = array('level' => $level);
        if ($level === self::DEBUG) {
            $setting['previous'] = $current === self::DEBUG ? self::WARNING : $current;
            $setting['until'] = time() + DAY_IN_SECONDS;
        }
        update_option(self::PREFIX . '_log_level', $setting, false);
    }

    /** @param array<string,mixed> $context */
    public static function error(string $code, string $message, array $context = array()): void
    {
        self::log(self::ERROR, $code, $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function warning(string $code, string $message, array $context = array()): void
    {
        self::log(self::WARNING, $code, $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function info(string $code, string $message, array $context = array()): void
    {
        self::log(self::INFO, $code, $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function debug(string $code, string $message, array $context = array()): void
    {
        self::log(self::DEBUG, $code, $message, $context);
    }

    /** @param array<string,mixed> $context */
    public static function log(int $level, string $code, string $message, array $context = array()): void
    {
        if ($level < self::ERROR || $level > self::level()) {
            return;
        }
        if ($level === self::ERROR && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            error_log(self::PREFIX . ': ' . self::scrub($message)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- mirrors errors to debug.log only when the site owner turned it on
        }
        self::maybe_install();
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own log table
        $wpdb->insert(self::table(), array(
            'logged_at' => gmdate('Y-m-d H:i:s'),
            'level'     => $level,
            'code'      => substr(sanitize_key(preg_replace('/^' . self::PREFIX . '_/', '', $code)), 0, 64),
            'message'   => self::scrub($message),
            'context'   => (string) wp_json_encode(self::redact($context)),
        ), array('%s', '%d', '%s', '%s', '%s'));
    }

    /**
     * Context safe to store: credential-like keys are blanked, IP addresses become a salted hash,
     * known secrets are stripped from strings.
     *
     * @param array<mixed> $context
     * @return array<mixed>
     */
    public static function redact(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match('/key|token|secret|password|authorization|cookie/i', $key)) {
                $context[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $context[$key] = self::redact($value);
            } elseif (is_string($value) && filter_var($value, FILTER_VALIDATE_IP)) {
                $context[$key] = 'ip:' . substr(wp_hash($value, 'nonce'), 0, 12);
            } elseif (is_string($value)) {
                $context[$key] = self::scrub($value);
            }
        }
        return $context;
    }

    private static function scrub(string $text): string
    {
        $secrets = self::$secrets ? array_filter((array) call_user_func(self::$secrets), 'strlen') : array();
        foreach ($secrets as $secret) {
            $text = str_replace(array($secret, rawurlencode($secret)), '[redacted]', $text);
        }
        return $text;
    }

    /**
     * Newest first.
     *
     * @return array<int,object>
     */
    public static function entries(int $max_level = self::DEBUG, int $limit = 200): array
    {
        global $wpdb;
        $table = esc_sql(self::table());
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; the table name can't be a placeholder before WordPress 6.2
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE level <= %d ORDER BY id DESC LIMIT %d", $max_level, $limit));
        return is_array($rows) ? $rows : array();
    }

    public static function count_since(int $max_level, int $since): int
    {
        global $wpdb;
        $table = esc_sql(self::table());
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE level <= %d AND logged_at >= %s", $max_level, gmdate('Y-m-d H:i:s', $since)));
    }

    /** Daily: drop entries older than 30 days, then all but the newest 1,000. */
    public static function prune(): void
    {
        if (get_option(self::PREFIX . '_log_db') !== self::DB_VERSION) {
            return;
        }
        global $wpdb;
        $table = esc_sql(self::table());
        $days = max(1, (int) apply_filters('honeill_media_duplicate_manager_log_days', 30));
        $max = max(10, (int) apply_filters('honeill_media_duplicate_manager_log_max_rows', 1000));
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE logged_at < %s", gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)));
        $cutoff = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET %d", $max));
        if ($cutoff > 0) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE id <= %d", $cutoff));
        }
        // phpcs:enable
    }

    public static function clear(): void
    {
        global $wpdb;
        $table = esc_sql(self::table());
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- emptying the plugin's own table
        $wpdb->query("TRUNCATE TABLE {$table}");
    }

    /** Plain-text export for support requests (already redacted). */
    public static function export(int $limit = 200): string
    {
        $names = array(self::ERROR => 'ERROR', self::WARNING => 'WARNING', self::INFO => 'INFO', self::DEBUG => 'DEBUG');
        $lines = array();
        foreach (self::entries(self::DEBUG, $limit) as $row) {
            $lines[] = $row->logged_at . ' UTC  ' . ($names[(int) $row->level] ?? '?') . '  ' . $row->code . '  ' . $row->message . ($row->context !== '[]' ? '  ' . $row->context : '');
        }
        return implode("\n", $lines);
    }
}
