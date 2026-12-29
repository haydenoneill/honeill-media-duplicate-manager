<?php
/**
 * Opt-in usage statistics for HONeill Media Duplicate Manager.
 *
 * Nothing is sent unless an administrator explicitly opts in. Once they do, the plugin sends a
 * small report once a week (a random ID, WordPress/PHP/database versions, language, multisite, test site,
 * post and media counts, web server type, memory limit), plus a few feature counts only if the
 * administrator also agrees to those (a separate question). When a later version adds to the counts,
 * a site that already agreed is asked once more and sends the additions only after a yes. Nothing that
 * says whose site it is may be added: not its address, not a name, not in the request's headers either.
 * Opting out — or deleting the plugin — asks the server to erase everything stored for this site.
 * What is sent and why: https://plugin-telemetry.haydenoneill.co.uk/privacy
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_MDM_Telemetry
{
    const ENDPOINT = 'https://plugin-telemetry.haydenoneill.co.uk/api/v1/';
    const PRIVACY_URL = 'https://plugin-telemetry.haydenoneill.co.uk/privacy?utm_source=' . self::SLUG . '&utm_medium=plugin&utm_campaign=usage-statistics';
    const SLUG = 'honeill-media-duplicate-manager';
    const OPTION = 'honeill_mdm_telemetry';        // '' = not asked yet, 'yes', 'no'
    const OPTION_ID = 'honeill_mdm_install_id';    // random UUID, created on opt-in
    const COUNTS = 'honeill_mdm_telemetry_counts'; // '' = not asked, 'yes', 'no': feature counts too
    const COUNTS_LIST = 'honeill_mdm_telemetry_counts_list'; // which list of counts that yes covers: 0 none, 1 the first list, 2 the first addition…
    const COUNTS_ASKED = 'honeill_mdm_telemetry_counts_asked'; // the newest list this site has answered about
    const CRON = 'honeill_mdm_telemetry_send';
    const ACTION = 'honeill_mdm_telemetry';
    const FORGET_PENDING = 'honeill_mdm_telemetry_forget'; // an erase request still to confirm: array(id, tries)
    const FORGET_CRON = 'honeill_mdm_telemetry_forget';
    const USER_LATER = 'honeill_mdm_telemetry_later'; // user meta: when "dismiss" was clicked
    const LATER_PERIOD = 90 * DAY_IN_SECONDS;
    // Shared by every HONeill plugin: "No thanks" in one stops them all asking; dismissing hides them all for a while.
    const SUITE_DECLINED = 'honeill_plugins_telemetry_declined';
    const SUITE_LATER = 'honeill_plugins_telemetry_later';

    /** @var string */
    private static $version = '';
    /** @var string[] Admin screen IDs where the one-time question may appear (the plugin's own pages only). */
    private static $screens = array();
    /**
     * What this plugin's feature counts are, in plain words (or a function returning them); '' if it sends none.
     * A plugin that has added counts since it first offered them passes an array instead, list number => words:
     * 1 is what it first sent, 2 the first addition, and so on.
     *
     * @var string|callable|array<int,string|callable>
     */
    private static $counts = '';

    public static function boot(string $plugin_file, string $version, array $own_screens, $counts = ''): void
    {
        self::$version = $version;
        self::$screens = $own_screens;
        self::$counts = $counts;

        add_action(self::CRON, array(__CLASS__, 'send'));
        add_action('admin_init', array(__CLASS__, 'sync_schedule'));
        // The plugin's own screen asks first; another plugin's question on the same screen waits its turn.
        add_action('admin_notices', array(__CLASS__, 'said'), 8);
        add_action('admin_notices', array(__CLASS__, 'notice_own'), 9);
        add_action('admin_notices', array(__CLASS__, 'notice_shared'), 10);
        add_action(self::FORGET_CRON, array(__CLASS__, 'retry_forget'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle'));
        // WordPress takes it out of the address once the page is open, so opening the page again doesn't say it again. No type
        // is asked for: another plugin's filter can have forgotten to return the names, and this one runs on every admin page.
        add_filter('removable_query_args', static function ($names): array {
            return array_merge((array) $names, array(self::ACTION . '_said'));
        });
        register_deactivation_hook($plugin_file, array(__CLASS__, 'unschedule'));
    }

    /** @return array<int,string|callable> The feature counts as numbered lists (see $counts). */
    private static function lists(): array
    {
        if (self::$counts === '' || self::$counts === array()) {
            return array();
        }
        return is_array(self::$counts) && !is_callable(self::$counts) ? self::$counts : array(1 => self::$counts);
    }

    private static function has_counts(): bool
    {
        return self::lists() !== array();
    }

    /** The number of the newest list this version of the plugin can send. */
    private static function list_now(): int
    {
        return self::has_counts() ? (int) max(array_keys(self::lists())) : 0;
    }

    /** What the counts in lists $from to $to are, translated when needed (never at plugin load, which is too early). */
    private static function counts_text(int $from = 1, int $to = PHP_INT_MAX): string
    {
        $parts = array();
        foreach (self::lists() as $list => $text) {
            if ($list >= $from && $list <= $to) {
                $parts[] = is_callable($text) ? (string) call_user_func($text) : (string) $text;
            }
        }
        return implode('; ', $parts);
    }

    public static function opted_in(): bool
    {
        return get_option(self::OPTION, '') === 'yes';
    }

    /** Feature counts go out only with their own, separate yes. */
    public static function shares_counts(): bool
    {
        return self::has_counts() && self::opted_in() && get_option(self::COUNTS, '') === 'yes';
    }

    /** The number of the list this site's yes covers (0 when it shares no counts). A yes from before lists were numbered covers the first. */
    private static function agreed_list(): int
    {
        return self::shares_counts() ? max(1, (int) get_option(self::COUNTS_LIST, 1)) : 0;
    }

    /**
     * True when the site agreed to the list that brought in a count, so the plugin may record and send it.
     * The list number is looked at first: it always exists and loads with the other options, so asking this
     * on a visitor request costs no database query on a site that shares nothing.
     */
    public static function shares_list(int $list): bool
    {
        return (int) get_option(self::COUNTS_LIST, 0) >= $list && self::shares_counts();
    }

    /**
     * Which question is still open: 'statistics' (never asked), 'counts' (said yes before counts existed),
     * 'more' (shares counts, and this version has added some it hasn't been asked about) or ''.
     */
    private static function open_question(): string
    {
        if (get_option(self::OPTION, '') === '') {
            return get_option(self::SUITE_DECLINED) ? '' : 'statistics';
        }
        if (!self::has_counts() || !self::opted_in()) {
            return '';
        }
        if (get_option(self::COUNTS, '') === '') {
            return 'counts';
        }
        return self::shares_counts() && self::agreed_list() < self::list_now() && (int) get_option(self::COUNTS_ASKED, 0) < self::list_now() ? 'more' : '';
    }

    /** Keep the weekly event in step with the choice (also restores it after reactivation). */
    public static function sync_schedule(): void
    {
        $scheduled = wp_next_scheduled(self::CRON);
        if (self::opted_in() && !$scheduled) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'weekly', self::CRON);
        } elseif (!self::opted_in() && $scheduled) {
            self::unschedule();
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::CRON);
    }

    /** On the plugin's own screen (its slug is in the screen ID), its question comes first. */
    public static function notice_own(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && strpos($screen->id, self::SLUG) !== false) {
            self::notice();
        }
    }

    public static function notice_shared(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ($screen && strpos($screen->id, self::SLUG) === false) {
            self::notice();
        }
    }

    private static function on_own_screen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        return $screen && in_array($screen->id, self::$screens, true);
    }

    /** @return string[] What is sent at the moment: the statistics, and, once they are on, the feature counts of a plugin that has any. */
    private static function state(): array
    {
        $on = self::opted_in();
        $lines = array($on ? __('Usage statistics: on. A technical report without your site\'s address is sent once a week.', 'honeill-media-duplicate-manager') : __('Usage statistics: off. Nothing is sent.', 'honeill-media-duplicate-manager'));
        if ($on && self::has_counts()) {
            $counts = self::shares_counts();
            /* translators: %s: what the feature counts are. */
            $lines[] = sprintf($counts ? __('Feature counts: shared (%s).', 'honeill-media-duplicate-manager') : __('Feature counts: not shared (%s).', 'honeill-media-duplicate-manager'), $counts ? self::counts_text(1, self::agreed_list()) : self::counts_text());
        }
        return $lines;
    }

    /** After a choice, the page opens at the top, away from the button that was pressed: say there what holds now, with the focus on it. */
    public static function said(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- shows what the site's settings are, whatever the address says
        if (!isset($_GET[self::ACTION . '_said']) || !current_user_can('manage_options') || !self::on_own_screen()) {
            return;
        }
        // While the counts are still being asked about, the question below says it better.
        $lines = self::open_question() === '' ? self::state() : array_slice(self::state(), 0, 1);
        echo '<div id="honeill-mdm-telemetry-said" class="notice notice-success is-dismissible" role="status" tabindex="-1"><p>' . esc_html(implode(' ', $lines)) . '</p></div>';
        // After "common", which moves notices below the heading: moving one would take the focus off it.
        wp_register_script('honeill-mdm-telemetry-said', false, array('common'), self::$version, true);
        wp_enqueue_script('honeill-mdm-telemetry-said');
        wp_add_inline_script('honeill-mdm-telemetry-said', "jQuery(function(){document.getElementById('honeill-mdm-telemetry-said').focus();});");
    }

    /** The one-time question: only for administrators, only on the plugin's own pages, until answered or dismissed. One HONeill question per page. */
    private static function notice(): void
    {
        if (!empty($GLOBALS['honeill_plugins_telemetry_question_shown'])) {
            return;
        }
        $question = self::open_question();
        if ($question === '' || !current_user_can('manage_options')) {
            return;
        }
        $later = max((int) get_user_meta(get_current_user_id(), self::USER_LATER, true), (int) get_user_meta(get_current_user_id(), self::SUITE_LATER, true));
        if ($later && time() - $later < self::LATER_PERIOD) {
            return;
        }
        if (!self::on_own_screen()) {
            return;
        }

        $GLOBALS['honeill_plugins_telemetry_question_shown'] = true;
        echo '<div class="notice notice-info is-dismissible" data-honeill-telemetry="1" data-action="' . esc_attr(self::ACTION) . '" data-nonce="' . esc_attr(wp_create_nonce(self::ACTION)) . '" data-url="' . esc_url(admin_url('admin-post.php')) . '"><p>';
        if ($question === 'more') {
            echo '<strong>' . esc_html__('Share more feature counts?', 'honeill-media-duplicate-manager') . '</strong> ';
            /* translators: %s: what the added feature counts are. */
            echo esc_html(sprintf(__('HONeill Media Duplicate Manager already sends the feature counts you agreed to. This version can also send: %s. That is sent only if you say yes; nothing else changes.', 'honeill-media-duplicate-manager'), self::counts_text(self::agreed_list() + 1)));
        } elseif ($question === 'counts') {
            echo '<strong>' . esc_html__('Share feature counts too?', 'honeill-media-duplicate-manager') . '</strong> ';
            /* translators: %s: what the feature counts are. */
            echo esc_html(sprintf(__('You already send basic usage statistics. HONeill Media Duplicate Manager can also send a few counts about how it is used: %s. No names, addresses or anything about individual visitors. Nothing extra is sent unless you agree.', 'honeill-media-duplicate-manager'), self::counts_text()));
        } else {
            echo '<strong>' . esc_html__('Help improve HONeill Media Duplicate Manager?', 'honeill-media-duplicate-manager') . '</strong> ';
            echo esc_html__('Allow it to send a short technical report to its author, Hayden O\'Neill, once a week: a random ID for this site, the plugin, WordPress, PHP and database versions, language, web server type, memory limit, whether it is a multisite network or a test site, and how many posts and media items it has. Your site\'s address, its content and anything about its users or visitors are left out. You can turn this off at any time in the plugin settings, which also asks for what was sent to be deleted.', 'honeill-media-duplicate-manager');
        }
        echo ' <a href="' . esc_url(self::PRIVACY_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('What is sent and why', 'honeill-media-duplicate-manager') . ' <span class="screen-reader-text">' . esc_html__('(opens in a new tab)', 'honeill-media-duplicate-manager') . '</span></a></p><div style="display:flex;flex-wrap:wrap;gap:8px;margin:0.5em 0">'; // a div, not a p: a form can't sit inside a p
        if ($question === 'more') {
            self::button('more', __('Share this too', 'honeill-media-duplicate-manager'), 'button-primary');
            self::button('nomore', __('Keep what I share now', 'honeill-media-duplicate-manager'), 'button-secondary');
        } elseif ($question === 'counts') {
            self::button('counts', __('Share counts', 'honeill-media-duplicate-manager'), 'button-primary');
            self::button('nocounts', __('Keep basic only', 'honeill-media-duplicate-manager'), 'button-secondary');
        } else {
            self::button('yes', __('Allow', 'honeill-media-duplicate-manager'), 'button-primary');
            self::button('no', __('No thanks', 'honeill-media-duplicate-manager'), 'button-secondary');
        }
        echo '</div></div>';
    }

    /**
     * Dismissing the question (the notice's X) hides it for this user for 90 days without answering.
     * The script is inline and only loaded while the question can show.
     */
    public static function enqueue(): void
    {
        if (!self::on_own_screen() || self::open_question() === '') {
            return;
        }
        $handle = 'honeill-mdm-telemetry';
        wp_register_script($handle, '', array(), self::$version, true);
        wp_enqueue_script($handle);
        wp_add_inline_script($handle, "document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('.notice-dismiss'),n=b&&b.closest('[data-honeill-telemetry]');if(!n||!window.fetch){return;}var d=new FormData();d.append('action',n.getAttribute('data-action'));d.append('_wpnonce',n.getAttribute('data-nonce'));d.append('choice','later');fetch(n.getAttribute('data-url'),{method:'POST',body:d,credentials:'same-origin',headers:{Accept:'application/json'}});});");
    }

    /** The same choice on the plugin's own settings screen, so it can be changed later. */
    public static function render_setting(): void
    {
        $on = self::opted_in();
        $lines = self::state();
        echo '<p>' . esc_html($on ? $lines[0] : $lines[0] . ' ' . __('Turned on, they send the plugin\'s author, Hayden O\'Neill, a technical report once a week: a random ID, software versions, language, server details, whether the site is a multisite network or a test site, and how many posts and media items it has. Never its address.', 'honeill-media-duplicate-manager')) . '</p>';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin:16px 0 0">';
        if ($on) {
            self::button('no', __('Turn off and delete my data', 'honeill-media-duplicate-manager'), 'button-secondary');
        } else {
            self::button('basic', __('Turn on', 'honeill-media-duplicate-manager'), 'button-secondary');
        }
        echo '<a href="' . esc_url(self::PRIVACY_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('What is sent and why', 'honeill-media-duplicate-manager') . ' <span class="screen-reader-text">' . esc_html__('(opens in a new tab)', 'honeill-media-duplicate-manager') . '</span></a></div>';
        if ($on && self::has_counts()) {
            $counts = self::shares_counts();
            $agreed = self::agreed_list();
            echo '<p>' . esc_html($lines[1]) . '</p>';
            echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin:16px 0 0">';
            self::button($counts ? 'nocounts' : 'counts', $counts ? __('Stop sharing feature counts', 'honeill-media-duplicate-manager') : __('Share feature counts', 'honeill-media-duplicate-manager'), 'button-secondary');
            echo '</div>';
            if ($counts && $agreed < self::list_now()) {
                /* translators: %s: what the added feature counts are. */
                echo '<p>' . esc_html(sprintf(__('Added since you agreed, and not shared: %s.', 'honeill-media-duplicate-manager'), self::counts_text($agreed + 1))) . '</p>';
                echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin:16px 0 0">';
                self::button('more', __('Share this too', 'honeill-media-duplicate-manager'), 'button-secondary');
                echo '</div>';
            }
        }
    }

    private static function button(string $choice, string $label, string $class): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::ACTION)) . '">'; // no id: two of these forms sit side by side
        echo '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">';
        echo '<input type="hidden" name="choice" value="' . esc_attr($choice) . '">';
        echo '<button type="submit" class="button ' . esc_attr($class) . '">' . esc_html($label) . '</button></form>';
    }

    public static function handle(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-media-duplicate-manager'), '', array('response' => 403));
        }
        check_admin_referer(self::ACTION);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by check_admin_referer() above.
        $choice = isset($_POST['choice']) ? sanitize_key(wp_unslash($_POST['choice'])) : 'no';

        if ($choice === 'later') {
            // Dismissed without answering: hide the question for this user for a while, change nothing else.
            update_user_meta(get_current_user_id(), self::USER_LATER, time());
            update_user_meta(get_current_user_id(), self::SUITE_LATER, time());
            if (wp_doing_ajax() || self::wants_json()) {
                wp_send_json_success();
            }
        } elseif ($choice === 'counts' || $choice === 'nocounts') {
            // The separate feature-counts choice; only meaningful once basic statistics are on.
            if (self::opted_in()) {
                update_option(self::COUNTS, $choice === 'counts' ? 'yes' : 'no', false);
                // A yes covers every count named in the question just answered.
                update_option(self::COUNTS_LIST, $choice === 'counts' ? self::list_now() : 0, true);
                update_option(self::COUNTS_ASKED, self::list_now(), false);
                wp_schedule_single_event(time() + 30, self::CRON); // next report reflects the choice straight away
            }
        } elseif ($choice === 'more' || $choice === 'nomore') {
            // Counts added since this site agreed: sent only after their own yes. Either answer ends the question.
            if (self::shares_counts()) {
                if ($choice === 'more') {
                    update_option(self::COUNTS_LIST, self::list_now(), true);
                    wp_schedule_single_event(time() + 30, self::CRON);
                }
                update_option(self::COUNTS_ASKED, self::list_now(), false);
            }
        } elseif ($choice === 'yes' || $choice === 'basic') {
            if (!preg_match('/^[0-9a-f-]{36}$/', (string) get_option(self::OPTION_ID, ''))) {
                update_option(self::OPTION_ID, wp_generate_uuid4(), false);
            }
            update_option(self::OPTION, 'yes', false);
            // Feature counts are their own question, asked next (never bundled with "Allow").
            update_option(self::COUNTS, self::has_counts() ? '' : 'no', false);
            update_option(self::COUNTS_LIST, 0, true);
            self::sync_schedule();
            wp_schedule_single_event(time() + 30, self::CRON); // first report shortly, off this request
        } else {
            $was_in = self::opted_in();
            update_option(self::OPTION, 'no', false);
            update_option(self::SUITE_DECLINED, '1', false);
            self::unschedule();
            if ($was_in) {
                self::forget();
            }
            delete_option(self::OPTION_ID);
            delete_option(self::COUNTS);
            update_option(self::COUNTS_LIST, 0, true); // kept, at 0: plugins read it on visitor requests, so it has to exist
            delete_option(self::COUNTS_ASKED);
        }

        $back = wp_get_referer();
        wp_safe_redirect(add_query_arg(self::ACTION . '_said', '1', $back ? $back : admin_url()));
        exit;
    }

    private static function wants_json(): bool
    {
        return isset($_SERVER['HTTP_ACCEPT']) && strpos(sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'])), 'application/json') !== false;
    }

    /** @return array<string,mixed> */
    public static function payload(): array
    {
        global $wpdb;

        $posts = wp_count_posts('post');
        $media = wp_count_posts('attachment');
        $server = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '';
        // The product only (Apache, nginx, LiteSpeed…): nothing needs its exact version.
        $server = preg_match('/^[A-Za-z][A-Za-z0-9._-]*/', $server, $m) ? $m[0] : '';

        return array(
            'install_id' => (string) get_option(self::OPTION_ID, ''),
            'plugin' => self::SLUG,
            'plugin_version' => self::$version,
            'wp_version' => get_bloginfo('version'),
            'php_version' => PHP_VERSION,
            'mysql_version' => method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : '',
            'locale' => get_locale(),
            'multisite' => is_multisite(),
            'test_site' => self::is_test_site(),
            'posts' => isset($posts->publish) ? (int) $posts->publish : 0,
            'media' => isset($media->inherit) ? (int) $media->inherit : 0,
            'server_software' => substr($server, 0, 64),
            'memory_limit' => (string) ini_get('memory_limit'), // PHP's own limit (WP_MEMORY_LIMIT is always defined, so it said nothing)
            // Only with the separate yes. The plugin adds its counts through this filter; the server keeps
            // only the counts it lists for this plugin and drops anything else.
            'metrics' => self::shares_counts() ? (array) apply_filters('honeill_mdm_telemetry_metrics', array()) : null,
        );
    }

    /** A developer's own machine or a staging copy, which the totals leave out. Worked out here, so that the address stays here. */
    private static function is_test_site(): bool
    {
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        return wp_get_environment_type() !== 'production'
            || preg_match('/^(localhost|[\d.]+|\[.*\])$|\.(local|localhost|test|example|invalid)$/', $host) // an IP address is never a public site's
            || preg_match('/(^|\.)(sg-host\.com|wpengine\.com|wpenginepowered\.com|kinsta\.cloud|pantheonsite\.io|flywheelsites\.com|cloudwaysapps\.com|myftpupload\.com|instawp\.xyz)$/', $host)
            || preg_match('/(^|\.)(staging|stage|dev|test|sandbox|preprod|uat)\d*\./', $host);
    }

    /** Weekly (and once after opting in). Does nothing unless opted in. */
    public static function send(): void
    {
        if (!self::opted_in() || get_option(self::OPTION_ID, '') === '') {
            return;
        }
        wp_safe_remote_post(self::ENDPOINT . 'report', array(
            'timeout' => 10,
            'user-agent' => self::SLUG . '/' . self::$version, // WordPress's own names the site
            'headers' => array('Content-Type' => 'application/json'),
            'body' => wp_json_encode(self::payload()),
        ));
    }

    /**
     * Ask the server to erase this site's data (on opt-out; uninstall.php does the same). If the server
     * doesn't confirm, the ID is kept and the request retried hourly for a day, because without it the
     * data could only be erased by the 12-month clean-up.
     */
    public static function forget(): void
    {
        $id = (string) get_option(self::OPTION_ID, '');
        if ($id === '' || self::send_forget($id)) {
            return;
        }
        update_option(self::FORGET_PENDING, array('id' => $id, 'tries' => 0), false);
        if (!wp_next_scheduled(self::FORGET_CRON)) {
            wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::FORGET_CRON);
        }
    }

    public static function retry_forget(): void
    {
        $pending = get_option(self::FORGET_PENDING, array());
        if (!is_array($pending) || empty($pending['id'])) {
            delete_option(self::FORGET_PENDING);
            return;
        }
        $tries = (int) ($pending['tries'] ?? 0) + 1;
        if (self::send_forget((string) $pending['id']) || $tries >= 24) {
            delete_option(self::FORGET_PENDING);
            return;
        }
        update_option(self::FORGET_PENDING, array('id' => (string) $pending['id'], 'tries' => $tries), false);
        wp_schedule_single_event(time() + HOUR_IN_SECONDS, self::FORGET_CRON);
    }

    /** True only when the server confirms the erase. */
    private static function send_forget(string $id): bool
    {
        $response = wp_safe_remote_post(self::ENDPOINT . 'forget', array(
            'timeout' => 5,
            'user-agent' => self::SLUG . '/' . self::$version,
            'headers' => array('Content-Type' => 'application/json'),
            'body' => wp_json_encode(array('install_id' => $id, 'plugin' => self::SLUG)),
        ));
        $code = (int) wp_remote_retrieve_response_code($response);
        return !is_wp_error($response) && $code >= 200 && $code < 300;
    }
}
