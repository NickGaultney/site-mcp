<?php
/* Test-only cron hooks for tests/test-tick.php, loaded in the site's own requests too. */

// A cron event that records it ran, and whether it ran as cron.
add_action('site_mcp_tests_tick_probe', function () {
    update_option('site_mcp_tests_tick_probe', ['ran' => time(), 'cron' => wp_doing_cron()], false);
});

// What a tick does for Site MCP's own scheduled work (the update runner, ticket 05).
add_action('site_mcp_tick', function () {
    update_option('site_mcp_tests_tick_work', (int) get_option('site_mcp_tests_tick_work', 0) + 1, false);
});

// A run in progress, while the test sets this option.
add_filter('site_mcp_tick_running', fn ($running) => $running || get_option('site_mcp_tests_tick_running'));
