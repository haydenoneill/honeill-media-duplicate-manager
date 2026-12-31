<?php
/**
 * Activity and error log for HONeill Media Duplicate Manager.
 *
 * Shared across the HONeill plugins: each copy differs only in the plugin's prefix (class name,
 * PREFIX, ids and CSS classes, and the two filter names in prune(), written out in full so
 * WordPress's Plugin Check can see them), its name and the text domain. Entries go to the plugin's
 * own database table, never to a file (files under uploads can be publicly readable on misconfigured
 * servers), and are pruned daily. Secrets and credentials are redacted and IP addresses dropped
 * before anything is written. The Diagnostics tab, the WP-CLI command and the line in Site Health
 * are here too, so the log looks and works the same everywhere.
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_MDM_Logger
{
    const PREFIX = 'honeill_mdm';
    const DB_VERSION = '1';

    const OFF = 0;
    const ERROR = 1;
    const WARNING = 2;
    const INFO = 3;
    const DEBUG = 4;

    /** Not translated: for WP-CLI and the text for support. */
    const NAMES = array(self::ERROR => 'error', self::WARNING => 'warning', self::INFO => 'info', self::DEBUG => 'debug');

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
            self::OFF => __('Off', 'honeill-media-duplicate-manager'),
            self::ERROR => __('Errors', 'honeill-media-duplicate-manager'),
            self::WARNING => __('Errors and warnings', 'honeill-media-duplicate-manager'),
            self::INFO => __('Errors, warnings and activity', 'honeill-media-duplicate-manager'),
            self::DEBUG => __('Everything (debug, switches off after 24 hours)', 'honeill-media-duplicate-manager'),
        );
    }

    public static function maybe_install(): void
    {
        // A database that refused the table isn't asked again on every request.
        if (self::ready() || get_transient(self::PREFIX . '_log_refused')) {
            return;
        }
        global $wpdb;
        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }
        $shown = $wpdb->hide_errors(); // a refusal goes in the log, not on the page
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
        $wpdb->show_errors($shown);
        if (self::exists()) {
            update_option(self::PREFIX . '_log_db', self::DB_VERSION);
        } else {
            set_transient(self::PREFIX . '_log_refused', 1, HOUR_IN_SECONDS);
        }
    }

    private static function ready(): bool
    {
        return get_option(self::PREFIX . '_log_db') === self::DB_VERSION;
    }

    /** Noted as made, but not there: a partial restore can take it, and earlier versions also noted a refusal. Asked for again. */
    private static function mend(): void
    {
        if (!self::exists()) {
            delete_option(self::PREFIX . '_log_db');
            self::maybe_install();
        }
    }

    private static function exists(): bool
    {
        global $wpdb;
        // Not compared with the name: a Windows server answers in lower case.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- whether the plugin's own table is there
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like(self::table())));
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
            update_option(self::PREFIX . '_log_level', array('level' => $level), true);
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
        // Autoloaded: every log call checks the level, and a call below it must not cost a query.
        update_option(self::PREFIX . '_log_level', $setting, true);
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
        if (!self::ready()) {
            return;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the plugin's own log table
        $noted = $wpdb->insert(self::table(), array(
            'logged_at' => gmdate('Y-m-d H:i:s'),
            'level' => $level,
            'code' => substr(sanitize_key(preg_replace('/^' . self::PREFIX . '_/', '', $code)), 0, 64),
            'message' => self::scrub($message),
            'context' => (string) wp_json_encode(self::redact($context)),
        ), array('%s', '%d', '%s', '%s', '%s'));
        if ($noted === false) {
            self::mend();
        }
    }

    /**
     * Context safe to store: credential-like keys are blanked, IP addresses are dropped,
     * known secrets are stripped from strings.
     *
     * @param array<mixed> $context
     * @return array<mixed>
     */
    public static function redact(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_string($key) && preg_match('/key|token|secret|pass|authorization|cookie/i', $key)) {
                $context[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $context[$key] = self::redact($value);
            } elseif (is_string($value) && filter_var($value, FILTER_VALIDATE_IP)) {
                $context[$key] = '[IP address]'; // never stored, not even scrambled
            } elseif (is_string($value)) {
                $context[$key] = self::scrub($value);
            }
        }
        return $context;
    }

    private static function scrub(string $text): string
    {
        foreach (self::$secrets ? (array) call_user_func(self::$secrets) : array() as $secret) {
            if ((string) $secret !== '') {
                $text = str_replace(array($secret, rawurlencode($secret)), '[redacted]', $text);
            }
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
        if (!self::ready()) {
            return array();
        }
        global $wpdb;
        $table = esc_sql(self::table());
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; the table name can't be a placeholder before WordPress 6.2
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} WHERE level <= %d ORDER BY id DESC LIMIT %d", $max_level, $limit));
        if (!$rows) {
            self::mend();
        }
        return is_array($rows) ? $rows : array();
    }

    public static function count_since(int $max_level, int $since): int
    {
        if (!self::ready()) {
            return 0; // no table yet: nothing has been logged on this site
        }
        global $wpdb;
        $table = esc_sql(self::table());
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE level <= %d AND logged_at >= %s", $max_level, gmdate('Y-m-d H:i:s', $since)));
    }

    /** Daily: drop entries older than 30 days, then all but the newest 1,000. */
    public static function prune(): void
    {
        if (!self::ready()) {
            return;
        }
        global $wpdb;
        $table = esc_sql(self::table());
        $days = max(1, (int) apply_filters('honeill_mdm_log_days', 30));
        $max = max(10, (int) apply_filters('honeill_mdm_log_max_rows', 1000));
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
        if (!self::ready()) {
            return;
        }
        global $wpdb;
        $table = esc_sql(self::table());
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- emptying the plugin's own table
        $wpdb->query("TRUNCATE TABLE {$table}");
    }

    /** Plain-text export for support requests (already redacted). */
    public static function export(int $limit = 200): string
    {
        $lines = array();
        foreach (self::entries(self::DEBUG, $limit) as $row) {
            $lines[] = $row->logged_at . ' UTC  ' . strtoupper(self::NAMES[(int) $row->level] ?? '?') . '  ' . $row->code . '  ' . $row->message . ($row->context !== '[]' ? '  ' . $row->context : '');
        }
        return implode("\n", $lines);
    }

    /**
     * The Diagnostics tab: what to record, the entries, the text to send for support, and clearing it all. Both
     * forms go to the plugin's own admin-post action, which checks who is asking and then calls save().
     *
     * @param array{action:string,about:string,help:string,never?:string,system?:string,manage?:bool,below?:bool} $tab
     *     action: the admin-post action. about: what is noted here. help: the address of Troubleshooting.
     *     never: what is never noted. system: added to the versions in the text for support. manage: whether this
     *     person may change the level and clear the entries. below: an add-on's log under its parent's own.
     */
    public static function screen(array $tab): void
    {
        $manage = $tab['manage'] ?? true;
        $below = $tab['below'] ?? false;
        $level = self::level();
        $setting = get_option(self::PREFIX . '_log_level', array());
        $format = get_option('date_format') . ' ' . get_option('time_format');

        echo '<p>' . esc_html($tab['about']) . ' <a href="' . esc_url($tab['help']) . '">' . esc_html__('Something not working? See Troubleshooting.', 'honeill-media-duplicate-manager') . '</a></p>';
        if ($manage) {
            self::open_form($tab['action']);
            echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="honeill-mdm-log-level">' . esc_html__('What to record', 'honeill-media-duplicate-manager') . '</label></th><td>';
            self::choice('honeill-mdm-log-level', self::levels(), $level, 'honeill-mdm-log-level-help');
            if ($level === self::DEBUG && !empty($setting['until'])) {
                /* translators: %s: date and time. */
                echo '<p class="description" id="honeill-mdm-log-level-help">' . esc_html(sprintf(__('Debug logging switches itself off at %s.', 'honeill-media-duplicate-manager'), wp_date($format, (int) $setting['until']))) . '</p>';
            } else {
                echo '<p class="description" id="honeill-mdm-log-level-help">' . esc_html(trim(__('Entries are kept for 30 days (at most 1,000).', 'honeill-media-duplicate-manager') . ' ' . ($tab['never'] ?? ''))) . '</p>';
            }
            echo '</td></tr></table>';
            submit_button(__('Save', 'honeill-media-duplicate-manager'), 'primary', 'submit', false, array('id' => 'honeill-mdm-log-save'));
            echo '</form>';
        }

        self::heading(__('Recent entries', 'honeill-media-duplicate-manager'), $below);
        $log = self::export();
        if (!self::ready()) {
            echo '<p>' . esc_html__('The table for these entries couldn\'t be created, so nothing is recorded. Your database user may not be allowed to add tables; ask your host.', 'honeill-media-duplicate-manager') . '</p>';
        } elseif ($log === '') {
            echo '<p>' . esc_html__('Nothing recorded yet. If something goes wrong, it will appear here.', 'honeill-media-duplicate-manager') . '</p>';
        } else {
            self::table_of_entries($format);
        }

        self::heading(__('Copy for support', 'honeill-media-duplicate-manager'), $below);
        echo '<p><label for="honeill-mdm-log-export">' . esc_html__('The versions and the diagnostics as plain text, with secrets already removed.', 'honeill-media-duplicate-manager') . '</label></p>';
        echo '<textarea id="honeill-mdm-log-export" class="large-text code" rows="8" readonly>' . esc_textarea('HONeill Media Duplicate Manager ' . HONEILL_MDM_VERSION . ', WordPress ' . get_bloginfo('version') . ', PHP ' . PHP_VERSION . ($tab['system'] ?? '') . "\n" . (self::ready() ? ($log === '' ? 'Nothing recorded.' : $log) : 'No log table.')) . '</textarea>';
        echo '<div class="honeill-mdm-log-actions"><button type="button" class="button" id="honeill-mdm-log-copy" data-copied="' . esc_attr__('Copied.', 'honeill-media-duplicate-manager') . '">' . esc_html__('Copy to clipboard', 'honeill-media-duplicate-manager') . '</button><span role="status"></span>';
        wp_register_script('honeill-mdm-log', false, array(), HONEILL_MDM_VERSION, true);
        wp_enqueue_script('honeill-mdm-log');
        wp_add_inline_script('honeill-mdm-log', "(function(b,f){b.addEventListener('click',function(){var done=function(){b.nextElementSibling.textContent=b.getAttribute('data-copied');};if(navigator.clipboard){navigator.clipboard.writeText(f.value).then(done);}else{f.select();document.execCommand('copy');b.focus();done();}});})(document.getElementById('honeill-mdm-log-copy'),document.getElementById('honeill-mdm-log-export'));");
        if ($manage && $log !== '') {
            self::open_form($tab['action'], __('Delete every diagnostic entry? Nothing else is deleted.', 'honeill-media-duplicate-manager'));
            echo '<input type="hidden" name="clear" value="1">';
            submit_button(__('Clear diagnostics', 'honeill-media-duplicate-manager'), 'delete', 'submit', false, array('id' => 'honeill-mdm-log-clear'));
            echo '</form>';
        }
        echo '</div>';
    }

    /** The newest 200 entries, and the form that narrows them to a level. */
    private static function table_of_entries(string $format): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing which entries to look at
        $show = isset($_GET['level']) ? max(self::ERROR, min(self::DEBUG, absint($_GET['level']))) : self::DEBUG;
        echo '<form method="get" class="honeill-mdm-log-actions">';
        foreach (array('page', 'tab') as $part) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the address of the tab this is on
            echo '<input type="hidden" name="' . esc_attr($part) . '" value="' . esc_attr(isset($_GET[$part]) ? sanitize_key(wp_unslash($_GET[$part])) : '') . '">';
        }
        echo '<label for="honeill-mdm-log-show">' . esc_html__('Show', 'honeill-media-duplicate-manager') . '</label> ';
        self::choice('honeill-mdm-log-show', array_diff_key(self::levels(), array(self::OFF => 1, self::DEBUG => 1)) + array(self::DEBUG => __('Everything', 'honeill-media-duplicate-manager')), $show);
        submit_button(__('Filter', 'honeill-media-duplicate-manager'), 'secondary', '', false);
        echo '</form>';

        $names = array(self::ERROR => __('Error', 'honeill-media-duplicate-manager'), self::WARNING => __('Warning', 'honeill-media-duplicate-manager'), self::INFO => __('Info', 'honeill-media-duplicate-manager'), self::DEBUG => __('Debug', 'honeill-media-duplicate-manager'));
        echo '<div class="honeill-mdm-scroll" role="region" tabindex="0" aria-label="' . esc_attr__('HONeill Media Duplicate Manager diagnostics', 'honeill-media-duplicate-manager') . '"><table class="widefat striped"><caption class="screen-reader-text">' . esc_html__('Diagnostic entries, newest first', 'honeill-media-duplicate-manager') . '</caption>';
        echo '<thead><tr><th scope="col">' . esc_html__('Time', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Level', 'honeill-media-duplicate-manager') . '</th><th scope="col">' . esc_html__('Message', 'honeill-media-duplicate-manager') . '</th></tr></thead><tbody>';
        $entries = self::entries($show, 200);
        if (!$entries) {
            echo '<tr><td colspan="3">' . esc_html__('No entries at this level.', 'honeill-media-duplicate-manager') . '</td></tr>';
        }
        foreach ($entries as $row) {
            echo '<tr><td>' . esc_html(wp_date($format, (int) strtotime($row->logged_at . ' UTC'))) . '</td><td>' . esc_html($names[(int) $row->level] ?? '') . '</td><td>' . esc_html($row->message) . ' <code>' . esc_html($row->code) . '</code>';
            if ($row->context !== '[]' && $row->context !== '') {
                echo '<details><summary>' . esc_html__('Details', 'honeill-media-duplicate-manager') . '</summary><pre class="honeill-mdm-log-context">' . esc_html((string) wp_json_encode(json_decode($row->context, true), JSON_PRETTY_PRINT)) . '</pre></details>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    /** What the tab's two forms ask for. Only to be called once the capability and the nonce are checked. Returns what to say about it. */
    public static function save(): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller has checked it
        if (isset($_POST['clear'])) {
            self::ask_first(__('Delete every diagnostic entry? Nothing else is deleted.', 'honeill-media-duplicate-manager'));
            self::clear();
            return __('Diagnostics cleared.', 'honeill-media-duplicate-manager');
        }
        self::set_level(isset($_POST['level']) ? absint($_POST['level']) : self::WARNING);
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return __('Logging level saved.', 'honeill-media-duplicate-manager');
    }

    /**
     * For what can't be undone: whatever comes after this runs once $question has been answered. The page's script asks
     * it and adds "asked" to the form. Where that script hasn't run, it is asked here, on a page of its own that sends
     * the same form again. Only to be called once the capability and the nonce are checked.
     */
    public static function ask_first(string $question): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the caller has checked it
        if (isset($_POST['asked'])) {
            return;
        }
        $page = '<h1>' . esc_html__('Are you sure?', 'honeill-media-duplicate-manager') . '</h1><p>' . esc_html($question) . '</p><form method="post">';
        foreach (wp_unslash($_POST) as $name => $values) {
            foreach ((array) $values as $value) {
                $page .= '<input type="hidden" name="' . esc_attr($name . (is_array($values) ? '[]' : '')) . '" value="' . esc_attr($value) . '">';
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $page .= '<p><button type="submit" class="button" name="asked" value="1">' . esc_html__('Yes, go ahead', 'honeill-media-duplicate-manager') . '</button> <a class="button" href="' . esc_url(wp_get_referer() ?: admin_url()) . '">' . esc_html__('Cancel', 'honeill-media-duplicate-manager') . '</a></p></form>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped where it is put in
        wp_die($page, esc_html__('Are you sure?', 'honeill-media-duplicate-manager'), array('response' => 200));
    }

    /**
     * The WP-CLI command: lists the newest entries, or empties the log.
     *
     * @param array<int,string>    $args  "clear", or nothing.
     * @param array<string,string> $assoc limit and format.
     */
    public static function cli(array $args, array $assoc): void
    {
        if (($args[0] ?? '') === 'clear') {
            self::clear();
            WP_CLI::success('Diagnostics cleared.');
            return;
        }
        $rows = array();
        foreach (self::entries(self::DEBUG, max(1, (int) ($assoc['limit'] ?? 50))) as $row) {
            $rows[] = array('time' => $row->logged_at, 'level' => self::NAMES[(int) $row->level] ?? '', 'code' => $row->code, 'message' => $row->message, 'context' => $row->context);
        }
        WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('time', 'level', 'code', 'message', 'context'));
    }

    /**
     * Site Health: when a plugin's own check has nothing to report, errors from the last 24 hours are worth a look.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public static function health(array $result, string $diagnostics_url): array
    {
        $errors = $result['status'] === 'good' ? self::count_since(self::ERROR, time() - DAY_IN_SECONDS) : 0;
        if ($errors > 0) {
            $result['status'] = 'recommended';
            /* translators: %d: number of problems. */
            $result['label'] = sprintf(_n('HONeill Media Duplicate Manager had %d problem in the last 24 hours', 'HONeill Media Duplicate Manager had %d problems in the last 24 hours', $errors, 'honeill-media-duplicate-manager'), $errors);
            $result['description'] = '<p>' . esc_html__('The Diagnostics tab says what happened and what to do.', 'honeill-media-duplicate-manager') . '</p>';
            $result['actions'] = '<p><a href="' . esc_url($diagnostics_url) . '">' . esc_html__('Open Diagnostics', 'honeill-media-duplicate-manager') . '</a></p>';
        }
        return $result;
    }

    private static function heading(string $text, bool $below): void
    {
        echo $below ? '<h3>' . esc_html($text) . '</h3>' : '<h2>' . esc_html($text) . '</h2>';
    }

    /** One of the tab's forms, asking $question first if there is one. The nonce has no id: a page holds both forms, and an id must be unique. */
    private static function open_form(string $action, string $question = ''): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"' . ($question === '' ? '' : ' data-confirm="' . esc_attr($question) . '"') . '>';
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($action)) . '"><input type="hidden" name="action" value="' . esc_attr($action) . '">';
        echo '<input type="hidden" name="network" value="' . (is_network_admin() ? '1' : '0') . '">'; // which admin to go back to
    }

    /** @param array<int,string> $levels */
    private static function choice(string $id, array $levels, int $chosen, string $help = ''): void
    {
        echo '<select id="' . esc_attr($id) . '" name="level"' . ($help === '' ? '' : ' aria-describedby="' . esc_attr($help) . '"') . '>';
        foreach ($levels as $value => $label) {
            echo '<option value="' . esc_attr((string) $value) . '"' . selected($chosen, $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select>';
    }
}
