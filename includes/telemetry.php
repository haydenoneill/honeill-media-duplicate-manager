<?php
/**
 * Opt-in usage statistics for Honeill Media Duplicate Manager.
 *
 * Nothing is sent unless an administrator explicitly opts in. Once they do, the plugin sends a
 * small report once a week (site address, WordPress/PHP/database versions, language, multisite,
 * user/post/page/media counts, web server, theme name, memory limit), plus a few feature counts
 * only if the administrator also agrees to those (a separate choice). Opting out — or deleting
 * the plugin — asks the server to erase everything stored for this site.
 * What is sent and why: https://plugin-telemetry.haydenoneill.co.uk/privacy
 */

if (!defined('ABSPATH')) {
    exit;
}

final class Honeill_Media_Duplicate_Manager_Telemetry
{
    const ENDPOINT = 'https://plugin-telemetry.haydenoneill.co.uk/api/v1/';
    const PRIVACY_URL = 'https://plugin-telemetry.haydenoneill.co.uk/privacy';
    const SLUG = 'honeill-media-duplicate-manager';
    const OPTION = 'honeill_media_duplicate_manager_telemetry';        // '' = not asked yet, 'yes', 'no'
    const OPTION_ID = 'honeill_media_duplicate_manager_install_id';    // random UUID, created on opt-in
    const COUNTS = 'honeill_media_duplicate_manager_telemetry_counts'; // '' = not asked, 'yes', 'no': feature counts too
    const CRON = 'honeill_media_duplicate_manager_telemetry_send';
    const ACTION = 'honeill_media_duplicate_manager_telemetry';
    const USER_LATER = 'honeill_media_duplicate_manager_telemetry_later'; // user meta: when "dismiss" was clicked
    const LATER_PERIOD = 90 * DAY_IN_SECONDS;
    // Shared by every Honeill plugin: "No thanks" in one stops them all asking; dismissing hides them all for a while.
    const SUITE_DECLINED = 'honeill_plugins_telemetry_declined';
    const SUITE_LATER = 'honeill_plugins_telemetry_later';

    /** @var string */
    private static $version = '';
    /** @var string[] Admin screen IDs where the one-time question may appear (the plugin's own pages only). */
    private static $screens = array();
    /** @var string What this plugin's feature counts are, in plain words; '' if it sends none. */
    private static $counts = '';

    public static function boot(string $plugin_file, string $version, array $own_screens, string $counts = ''): void
    {
        self::$version = $version;
        self::$screens = $own_screens;
        self::$counts = $counts;

        add_action(self::CRON, array(__CLASS__, 'send'));
        add_action('admin_init', array(__CLASS__, 'sync_schedule'));
        add_action('admin_notices', array(__CLASS__, 'notice'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle'));
        register_deactivation_hook($plugin_file, array(__CLASS__, 'unschedule'));
    }

    public static function opted_in(): bool
    {
        return get_option(self::OPTION, '') === 'yes';
    }

    /** Feature counts go out only with their own, separate yes. */
    public static function shares_counts(): bool
    {
        return self::$counts !== '' && self::opted_in() && get_option(self::COUNTS, '') === 'yes';
    }

    /** Which question is still open: 'statistics' (never asked), 'counts' (said yes before counts existed) or ''. */
    private static function open_question(): string
    {
        if (get_option(self::OPTION, '') === '') {
            return get_option(self::SUITE_DECLINED) ? '' : 'statistics';
        }
        return self::$counts !== '' && self::opted_in() && get_option(self::COUNTS, '') === '' ? 'counts' : '';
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

    /** The one-time question: only for administrators, only on the plugin's own pages, until answered or dismissed. */
    public static function notice(): void
    {
        $question = self::open_question();
        if ($question === '' || !current_user_can('manage_options')) {
            return;
        }
        $later = max((int) get_user_meta(get_current_user_id(), self::USER_LATER, true), (int) get_user_meta(get_current_user_id(), self::SUITE_LATER, true));
        if ($later && time() - $later < self::LATER_PERIOD) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !in_array($screen->id, self::$screens, true)) {
            return;
        }

        echo '<div class="notice notice-info is-dismissible" data-honeill-telemetry="1" data-action="' . esc_attr(self::ACTION) . '" data-nonce="' . esc_attr(wp_create_nonce(self::ACTION)) . '" data-url="' . esc_url(admin_url('admin-post.php')) . '"><p>';
        if ($question === 'counts') {
            echo '<strong>' . esc_html__('Share feature counts too?', 'honeill-media-duplicate-manager') . '</strong> ';
            /* translators: %s: what the feature counts are. */
            echo esc_html(sprintf(__('You already send basic usage statistics. Honeill Media Duplicate Manager can also send a few counts about how it is used: %s. Numbers only: no names, addresses or anything about your visitors. Nothing extra is sent unless you agree.', 'honeill-media-duplicate-manager'), self::$counts));
        } else {
            echo '<strong>' . esc_html__('Help improve Honeill Media Duplicate Manager?', 'honeill-media-duplicate-manager') . '</strong> ';
            echo esc_html__('Allow it to send basic, non-personal site information to its author once a week: your site address, WordPress, PHP and database versions, language, theme, web server, memory limit, and how many users, posts, pages and media items the site has. No content or personal data is sent. You can turn this off at any time in the plugin settings, and your data is then deleted.', 'honeill-media-duplicate-manager');
            if (self::$counts !== '') {
                /* translators: %s: what the feature counts are. */
                echo ' ' . esc_html(sprintf(__('"Allow" also sends a few counts about how the plugin is used: %s.', 'honeill-media-duplicate-manager'), self::$counts));
            }
        }
        echo ' <a href="' . esc_url(self::PRIVACY_URL) . '" target="_blank" rel="noopener">' . esc_html__('What is sent and why', 'honeill-media-duplicate-manager') . '</a></p><p style="display:flex;flex-wrap:wrap;gap:8px">';
        if ($question === 'counts') {
            self::button('counts', __('Share counts', 'honeill-media-duplicate-manager'), 'button-primary');
            self::button('nocounts', __('Keep basic only', 'honeill-media-duplicate-manager'), 'button-secondary');
        } else {
            self::button('yes', __('Allow', 'honeill-media-duplicate-manager'), 'button-primary');
            if (self::$counts !== '') {
                self::button('basic', __('Basic statistics only', 'honeill-media-duplicate-manager'), 'button-secondary');
            }
            self::button('no', __('No thanks', 'honeill-media-duplicate-manager'), 'button-secondary');
        }
        echo '</p></div>';
    }

    /**
     * Dismissing the question (the notice's X) hides it for this user for 90 days without answering.
     * The script is inline and only loaded while the question can show.
     */
    public static function enqueue(string $hook): void
    {
        if (!in_array($hook, self::$screens, true) || self::open_question() === '') {
            return;
        }
        $handle = self::SLUG . '-telemetry';
        wp_register_script($handle, '', array(), self::$version, true);
        wp_enqueue_script($handle);
        wp_add_inline_script($handle, "document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('.notice-dismiss'),n=b&&b.closest('[data-honeill-telemetry]');if(!n||!window.fetch){return;}var d=new FormData();d.append('action',n.getAttribute('data-action'));d.append('_wpnonce',n.getAttribute('data-nonce'));d.append('choice','later');fetch(n.getAttribute('data-url'),{method:'POST',body:d,credentials:'same-origin',headers:{Accept:'application/json'}});});");
    }

    /** The same choice on the plugin's own settings screen, so it can be changed later. */
    public static function render_setting(): void
    {
        $on = self::opted_in();
        echo '<p>' . ($on ? esc_html__('Usage statistics: on. Basic, non-personal site information is sent once a week.', 'honeill-media-duplicate-manager') : esc_html__('Usage statistics: off. Nothing is sent.', 'honeill-media-duplicate-manager')) . '</p>';
        echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin:0 0 16px">';
        if ($on) {
            self::button('no', __('Turn off and delete my data', 'honeill-media-duplicate-manager'), 'button-secondary');
        } else {
            self::button('basic', __('Turn on', 'honeill-media-duplicate-manager'), 'button-secondary');
        }
        echo '<a href="' . esc_url(self::PRIVACY_URL) . '" target="_blank" rel="noopener">' . esc_html__('What is sent and why', 'honeill-media-duplicate-manager') . '</a></div>';
        if ($on && self::$counts !== '') {
            $counts = self::shares_counts();
            /* translators: %s: what the feature counts are. */
            echo '<p>' . esc_html(sprintf($counts ? __('Feature counts: shared (%s).', 'honeill-media-duplicate-manager') : __('Feature counts: not shared (%s).', 'honeill-media-duplicate-manager'), self::$counts)) . '</p>';
            echo '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;margin:0 0 16px">';
            self::button($counts ? 'nocounts' : 'counts', $counts ? __('Stop sharing feature counts', 'honeill-media-duplicate-manager') : __('Share feature counts', 'honeill-media-duplicate-manager'), 'button-secondary');
            echo '</div>';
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
            wp_die(esc_html__('You do not have permission to do this.', 'honeill-media-duplicate-manager'));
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
                wp_schedule_single_event(time() + 30, self::CRON); // next report reflects the choice straight away
            }
        } elseif ($choice === 'yes' || $choice === 'basic') {
            if (!preg_match('/^[0-9a-f-]{36}$/', (string) get_option(self::OPTION_ID, ''))) {
                update_option(self::OPTION_ID, wp_generate_uuid4(), false);
            }
            update_option(self::OPTION, 'yes', false);
            update_option(self::COUNTS, $choice === 'yes' && self::$counts !== '' ? 'yes' : 'no', false);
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
        }

        $back = wp_get_referer();
        wp_safe_redirect($back ? $back : admin_url());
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
        $pages = wp_count_posts('page');
        $media = wp_count_posts('attachment');
        $users = function_exists('get_user_count') ? get_user_count() : count_users()['total_users'];
        $server = isset($_SERVER['SERVER_SOFTWARE']) ? sanitize_text_field(wp_unslash($_SERVER['SERVER_SOFTWARE'])) : '';

        return array(
            'install_id'      => (string) get_option(self::OPTION_ID, ''),
            'plugin'          => self::SLUG,
            'plugin_version'  => self::$version,
            'site_url'        => home_url('/'),
            'wp_version'      => get_bloginfo('version'),
            'php_version'     => PHP_VERSION,
            'mysql_version'   => method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : '',
            'locale'          => get_locale(),
            'multisite'       => is_multisite(),
            'users'           => (int) $users,
            'posts'           => isset($posts->publish) ? (int) $posts->publish : 0,
            'pages'           => isset($pages->publish) ? (int) $pages->publish : 0,
            'media'           => isset($media->inherit) ? (int) $media->inherit : 0,
            'server_software' => substr($server, 0, 128),
            'theme'           => (string) wp_get_theme()->get('Name'),
            'memory_limit'    => defined('WP_MEMORY_LIMIT') ? (string) WP_MEMORY_LIMIT : (string) ini_get('memory_limit'),
            // Only with the separate yes. The plugin adds its counts through this filter; the server keeps
            // only the counts it lists for this plugin and drops anything else.
            'metrics'         => self::shares_counts() ? (array) apply_filters('honeill_media_duplicate_manager_telemetry_metrics', array()) : null,
        );
    }

    /** Weekly (and once after opting in). Does nothing unless opted in. */
    public static function send(): void
    {
        if (!self::opted_in() || get_option(self::OPTION_ID, '') === '') {
            return;
        }
        wp_safe_remote_post(self::ENDPOINT . 'report', array(
            'timeout' => 10,
            'headers' => array('Content-Type' => 'application/json'),
            'body'    => wp_json_encode(self::payload()),
        ));
    }

    /** Ask the server to erase this site's data. Used on opt-out (uninstall.php does the same). */
    public static function forget(): void
    {
        $id = (string) get_option(self::OPTION_ID, '');
        if ($id === '') {
            return;
        }
        wp_safe_remote_post(self::ENDPOINT . 'forget', array(
            'timeout'  => 5,
            'blocking' => false,
            'headers'  => array('Content-Type' => 'application/json'),
            'body'     => wp_json_encode(array('install_id' => $id, 'plugin' => self::SLUG)),
        ));
    }
}
