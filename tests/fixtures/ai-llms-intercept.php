<?php
/* For test-ai-llms.php: another plugin that answers /llms.txt itself and replaces robots.txt after Site MCP has added its rules. */

add_filter('do_parse_request', function ($do) {
    if (wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) === wp_parse_url(home_url('/llms.txt'), PHP_URL_PATH)) {
        header('Content-Type: text/plain');
        echo "# Another plugin's llms.txt\n";
        exit;
    }
    return $do;
}, -1);

add_filter('robots_txt', fn () => "User-agent: *\nDisallow:\n", PHP_INT_MAX);
