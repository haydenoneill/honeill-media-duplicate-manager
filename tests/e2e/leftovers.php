<?php
/**
 * Lists what a site still stores under the given name fragments: options (transients are options), user meta, post
 * meta, posts of a type of the plugin's own, tables, scheduled events, and files or folders in uploads. The uninstall
 * test runs it before and after uninstalling. The same file in every Honeill plugin.
 *
 * Run by tests/e2e/specs/99-uninstall.spec.js: wp eval-file leftovers.php <fragment>...
 */

global $wpdb;

$honeill_e2e_left = array();
foreach ($args as $honeill_e2e_fragment) {
    $honeill_e2e_like = '%' . $wpdb->esc_like($honeill_e2e_fragment) . '%';
    foreach ($wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $honeill_e2e_like)) as $honeill_e2e_name) {
        $honeill_e2e_left[] = 'option ' . $honeill_e2e_name;
    }
    foreach ($wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $honeill_e2e_like)) as $honeill_e2e_name) {
        $honeill_e2e_left[] = 'user meta ' . $honeill_e2e_name;
    }
    foreach ($wpdb->get_col($wpdb->prepare("SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $honeill_e2e_like)) as $honeill_e2e_name) {
        $honeill_e2e_left[] = 'post meta ' . $honeill_e2e_name;
    }
    foreach ($wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $honeill_e2e_like)) as $honeill_e2e_name) {
        $honeill_e2e_left[] = 'table ' . $honeill_e2e_name;
    }
    // A post type or a folder can be the prefix itself, with nothing after it, and folders are named with hyphens.
    $honeill_e2e_stem = rtrim($honeill_e2e_fragment, '_');
    foreach ($wpdb->get_col("SELECT DISTINCT post_type FROM {$wpdb->posts}") as $honeill_e2e_name) {
        if (strpos($honeill_e2e_name, $honeill_e2e_stem) !== false) {
            $honeill_e2e_left[] = 'posts of type ' . $honeill_e2e_name;
        }
    }
    foreach ((array) glob(wp_upload_dir(null, false)['basedir'] . '/*') as $honeill_e2e_path) {
        if (strpos(str_replace('-', '_', basename($honeill_e2e_path)), $honeill_e2e_stem) !== false) {
            $honeill_e2e_left[] = 'in uploads ' . basename($honeill_e2e_path);
        }
    }
    foreach ((array) _get_cron_array() as $honeill_e2e_hooks) {
        foreach (array_keys((array) $honeill_e2e_hooks) as $honeill_e2e_hook) {
            if (strpos((string) $honeill_e2e_hook, $honeill_e2e_fragment) !== false) {
                $honeill_e2e_left[] = 'scheduled event ' . $honeill_e2e_hook;
            }
        }
    }
}

$honeill_e2e_left = array_values(array_unique($honeill_e2e_left));
sort($honeill_e2e_left);
echo wp_json_encode($honeill_e2e_left);
