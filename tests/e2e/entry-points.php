<?php
/**
 * Lists what a live WordPress has registered for one plugin: admin-post and AJAX actions and REST routes whose
 * handler is defined in the plugin's own folder. The access tests compare the list with plugin.json, so an entry
 * point added to the code without a test fails the run. The same file in every Honeill plugin.
 *
 * Run by tests/e2e/specs/04-access.spec.js: wp eval-file entry-points.php <slug> --context=admin
 */

$honeill_e2e_folder = wp_normalize_path(WP_PLUGIN_DIR . '/' . $args[0] . '/');
$honeill_e2e_own = static function ($callback) use ($honeill_e2e_folder) {
    try {
        if (is_string($callback) && strpos($callback, '::') !== false) {
            $callback = explode('::', $callback, 2);
        }
        if (is_array($callback)) {
            $handler = new ReflectionMethod($callback[0], $callback[1]);
        } elseif (is_object($callback) && !$callback instanceof Closure) {
            $handler = new ReflectionMethod($callback, '__invoke');
        } else {
            $handler = new ReflectionFunction($callback);
        }
    } catch (ReflectionException $e) {
        return false;
    }
    return strpos(wp_normalize_path((string) $handler->getFileName()), $honeill_e2e_folder) === 0;
};

$honeill_e2e_found = array('adminPost' => array(), 'ajax' => array(), 'rest' => array());

foreach ($GLOBALS['wp_filter'] as $honeill_e2e_hook => $honeill_e2e_handlers) {
    if (!preg_match('/^(admin_post|wp_ajax)_(nopriv_)?(.+)$/', $honeill_e2e_hook, $honeill_e2e_match)) {
        continue;
    }
    foreach ($honeill_e2e_handlers->callbacks as $honeill_e2e_callbacks) {
        foreach ($honeill_e2e_callbacks as $honeill_e2e_callback) {
            if ($honeill_e2e_own($honeill_e2e_callback['function'])) {
                // "visitor " in front marks an action open to people who are not signed in.
                $honeill_e2e_found[$honeill_e2e_match[1] === 'admin_post' ? 'adminPost' : 'ajax'][] = ($honeill_e2e_match[2] === '' ? '' : 'visitor ') . $honeill_e2e_match[3];
            }
        }
    }
}

foreach (rest_get_server()->get_routes() as $honeill_e2e_route => $honeill_e2e_handlers) {
    foreach ($honeill_e2e_handlers as $honeill_e2e_handler) {
        if (isset($honeill_e2e_handler['callback']) && $honeill_e2e_own($honeill_e2e_handler['callback'])) {
            foreach (array_keys(array_filter($honeill_e2e_handler['methods'])) as $honeill_e2e_method) {
                $honeill_e2e_found['rest'][] = $honeill_e2e_method . ' ' . $honeill_e2e_route;
            }
        }
    }
}

echo wp_json_encode(array_map(static function ($names) {
    $names = array_values(array_unique($names));
    sort($names);
    return $names;
}, $honeill_e2e_found));
