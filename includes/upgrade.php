<?php
/**
 * One-time upgrades, run on the first request after the plugin's files change version.
 *
 * Version 0.14.0 gave every stored name the short honeill_mdm_ prefix: options, user meta, scheduled events and
 * tables saved under the earlier honeill_media_duplicate_manager_ names are moved across once per site.
 *
 * Shared across the HONeill plugins: each copy differs only in the prefix and the names in honeill_mdm_renamed().
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Old name => new name. A table's new name comes with the option that records it as installed.
 *
 * @return array{options: array<string,string>, site_options?: array<string,string>, user_meta: array<string,string>, cron: array<string,string>, tables: array<string,array{0:string,1:string}>}
 */
function honeill_mdm_renamed() {
    return array(
        'options' => array(
            'honeill_media_duplicate_manager_log_db' => 'honeill_mdm_log_db',
            'honeill_media_duplicate_manager_log_level' => 'honeill_mdm_log_level',
            'honeill_media_duplicate_manager_telemetry' => 'honeill_mdm_telemetry',
            'honeill_media_duplicate_manager_telemetry_counts' => 'honeill_mdm_telemetry_counts',
            'honeill_media_duplicate_manager_telemetry_forget' => 'honeill_mdm_telemetry_forget',
            'honeill_media_duplicate_manager_install_id' => 'honeill_mdm_install_id',
        ),
        'user_meta' => array(
            'honeill_media_duplicate_manager_telemetry_later' => 'honeill_mdm_telemetry_later',
        ),
        'cron' => array(
            'honeill_media_duplicate_manager_prune' => 'honeill_mdm_prune',
            'honeill_media_duplicate_manager_telemetry_send' => 'honeill_mdm_telemetry_send',
            'honeill_media_duplicate_manager_telemetry_forget' => 'honeill_mdm_telemetry_forget',
        ),
        'tables' => array(
            'honeill_media_duplicate_manager_log' => array('honeill_mdm_log', 'honeill_mdm_log_db'),
        ),
    );
}

function honeill_mdm_upgrade() {
    $from = get_option('honeill_mdm_upgraded');
    if ($from === HONEILL_MDM_VERSION) {
        return;
    }
    if ($from === false) {
        honeill_mdm_move_names(honeill_mdm_renamed());
    }

    // The day a name from before 0.14.0 was last used is looked at whenever one is, so it has to exist and load with the other options.
    add_option('honeill_mdm_old_names_day', '', '', true);

    // Which list of feature counts the site agreed to (includes/telemetry.php). A plugin asks before noting a
    // count on a visitor request, so it has to exist and load with the other options. A yes from before the
    // lists were numbered covers the first.
    add_option('honeill_mdm_telemetry_counts_list', get_option('honeill_mdm_telemetry_counts') === 'yes' ? 1 : 0, '', true);

    // The log level is read on every log call, so it has to exist and load with the other options.
    $level = get_option('honeill_mdm_log_level', array('level' => 2));
    delete_option('honeill_mdm_log_level');
    add_option('honeill_mdm_log_level', $level, '', true);

    update_option('honeill_mdm_upgraded', HONEILL_MDM_VERSION, true);
}

/**
 * Moves everything saved under an old name to its new one. Every step looks before it acts, so a
 * second run, or two requests arriving together, changes nothing.
 *
 * @param array<string,array<string,mixed>> $names As honeill_mdm_renamed() returns them.
 */
function honeill_mdm_move_names(array $names) {
    global $wpdb;

    $missing = new stdClass();
    $autoloaded = wp_load_alloptions();
    foreach ($names['options'] as $old => $new) {
        $value = get_option($old, $missing);
        if ($value === $missing) {
            continue;
        }
        add_option($new, $value, '', isset($autoloaded[$old])); // never over a value already saved under the new name
        delete_option($old);
    }

    // Settings a network-activated plugin shares across the whole network.
    if (is_multisite() && !empty($names['site_options'])) {
        foreach ($names['site_options'] as $old => $new) {
            $value = get_site_option($old, $missing);
            if ($value === $missing) {
                continue;
            }
            add_site_option($new, $value);
            delete_site_option($old);
        }
    }

    foreach ($names['user_meta'] as $old => $new) {
        // Straight in the table: this runs while plugins are still loading, and WordPress's user functions need
        // get_user_by(), which it only loads after them. Calling one here stops the whole site.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- once per site
        $wpdb->update($wpdb->usermeta, array('meta_key' => $new), array('meta_key' => $old));
    }

    // Events keep their time, schedule and arguments.
    foreach ((array) _get_cron_array() as $time => $hooks) {
        foreach (array_intersect_key((array) $hooks, $names['cron']) as $old => $events) {
            foreach ((array) $events as $event) {
                $args = isset($event['args']) ? (array) $event['args'] : array();
                wp_unschedule_event((int) $time, $old, $args);
                if (wp_next_scheduled($names['cron'][$old], $args)) {
                    continue;
                }
                if (empty($event['schedule'])) {
                    wp_schedule_single_event((int) $time, $names['cron'][$old], $args);
                } else {
                    wp_schedule_event((int) $time, $event['schedule'], $names['cron'][$old], $args);
                }
            }
        }
    }

    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own tables, named from $wpdb->prefix and fixed strings
    $exists = static function ($table) use ($wpdb) {
        return (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))); // not compared: a Windows server answers in lower case
    };
    foreach ($names['tables'] as $old => $to) {
        list($new, $installed) = $to;
        $old = $wpdb->prefix . $old;
        $new = $wpdb->prefix . $new;
        if ($exists($old) && !$exists($new)) {
            $shown = $wpdb->suppress_errors();
            $wpdb->query("ALTER TABLE `{$old}` RENAME TO `{$new}`");
            $wpdb->suppress_errors($shown);
        }
        if (!$exists($new)) {
            delete_option($installed); // not moved (or never made): the installer makes it on the next admin page
        }
    }
    // phpcs:enable
}
