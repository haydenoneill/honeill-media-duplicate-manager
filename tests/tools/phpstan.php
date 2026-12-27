<?php
// What PHPStan has to know about one plugin, so that phpstan.neon.dist can be the same file in every Honeill plugin,
// as this one is: the PHP to read the code as (the oldest the plugin supports, "requiresPhp" in
// tests/e2e/plugin.json), and the functions of a companion plugin, declared in tests/companion-stubs.php by a plugin
// that calls one.
$plugin = json_decode((string) file_get_contents(dirname(__DIR__) . '/e2e/plugin.json'), true);
list($major, $minor) = explode('.', $plugin['requiresPhp']);
$stubs = dirname(__DIR__) . '/companion-stubs.php';

return array(
    'parameters' => array(
        'phpVersion' => $major * 10000 + $minor * 100,
        'scanFiles' => is_file($stubs) ? array($stubs) : array(),
    ),
);
