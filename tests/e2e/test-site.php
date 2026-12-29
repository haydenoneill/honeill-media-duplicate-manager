<?php
/**
 * Must-use plugin for the throwaway test site only (tests/e2e/boot.sh copies it in). It is never shipped.
 * The same file in every HONeill plugin.
 *
 * It keeps the site to itself: a request to any other host is noted and answered here, and no email is sent, so a
 * test run never reaches WordPress.org, a webhook, the usage-statistics service or anybody's inbox. The note is
 * the host alone; the tests read it to prove that nothing was sent without consent.
 */

add_filter('pre_http_request', static function ($response, $args, $url) {
    $host = (string) wp_parse_url($url, PHP_URL_HOST);
    if (in_array($host, array('127.0.0.1', 'localhost'), true)) {
        return $response;
    }
    file_put_contents(dirname(ABSPATH) . '/outside-requests.log', $host . "\n", FILE_APPEND | LOCK_EX);
    // An answer, not a WP_Error: WordPress raises a PHP warning when its own update checks fail to connect.
    return array(
        'headers' => array(),
        'body' => '',
        'response' => array('code' => 503, 'message' => 'Service Unavailable'),
        'cookies' => array(),
        'filename' => null,
    );
}, 10, 3);

add_filter('pre_wp_mail', '__return_true');

// 192.0.2.1 is reserved for documentation, so it is nobody's server. Here it counts as a public address, which
// lets a test save an outside address (a webhook, say) without naming a real one or needing DNS.
add_filter('http_request_host_is_external', static function ($external, $host) {
    return $host === '192.0.2.1' ? true : $external;
}, 10, 2);

// A nonce for whoever is signed in, for any action. The access tests use it to show that a user without the
// capability is still turned away when the nonce is right: the nonce stops forged requests, not the wrong person.
add_action('wp_ajax_honeill_e2e_nonce', static function () {
    wp_die(esc_html(wp_create_nonce(isset($_GET['for']) ? sanitize_key(wp_unslash($_GET['for'])) : '')));
});
