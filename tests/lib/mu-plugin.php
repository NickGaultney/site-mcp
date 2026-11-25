<?php
/**
 * Plugin Name: Site MCP tests
 * Description: Keeps the disposable test site to itself. Email is written to a file instead of sent. WordPress.org's update checks, core checksums and plugin directory lookups go to the fake update source (tests/lib/update-source.php), and requests to outside hosts fail, except WordPress.org's plugin and theme directory (so tests can install real plugins such as Yoast).
 */

add_filter('pre_http_request', function ($pre, $args, $url) {
    $parts = wp_parse_url($url);
    $host = $parts['host'] ?? '';
    $path = $parts['path'] ?? '';
    if ($host === 'api.wordpress.org' && preg_match('#^/(plugins/update-check|themes/update-check|core/version-check|core/checksums|plugins/info)/#', $path)) {
        return wp_remote_request(SITE_MCP_TESTS_URL . '_updates' . $path . (isset($parts['query']) ? '?' . $parts['query'] : ''), $args);
    }
    if (in_array($host, ['127.0.0.1', 'localhost', 'api.wordpress.org', 'downloads.wordpress.org'], true)) {
        return $pre;
    }
    return new WP_Error('site_mcp_tests_offline', "The test site doesn't reach outside hosts ($host).");
}, 10, 3);

add_filter('pre_wp_mail', function ($pre, $mail) {
    $mail['to'] = is_array($mail['to']) ? array_values($mail['to']) : array_map('trim', explode(',', $mail['to']));
    file_put_contents(SITE_MCP_TESTS_MAIL, wp_json_encode($mail) . "\n", FILE_APPEND | LOCK_EX);
    return true;
}, 10, 2);

// Application passwords normally need HTTPS; the test site is plain HTTP on localhost. See mcp_tool().
add_filter('wp_is_application_passwords_available', '__return_true');
