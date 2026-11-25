<?php
/**
 * Makes the update run's worker die part-way through updating Fixture Dies
 * (or the theme Fixture Theme Dies),
 * as a fatal error or a server's time limit would: just after WordPress has
 * put the new version's files in place, while the flag file
 * updates/die-mid-update exists. Only in the site's own requests, never in
 * the test process. Loaded with load_everywhere(). Each death adds a byte
 * to updates/died, for the test to count.
 */
add_filter('upgrader_post_install', function ($result, $extra) {
    if (!defined('WP_CLI') && (($extra['plugin'] ?? '') === 'fixture-dies/fixture-dies.php' || ($extra['theme'] ?? '') === 'fixture-theme-dies') && file_exists(SITE_MCP_TESTS_UPDATES . 'die-mid-update')) {
        file_put_contents(SITE_MCP_TESTS_UPDATES . 'died', 'x', FILE_APPEND); // For the test to count.
        exit; // Like a fatal error: no finally blocks, so the run's lock is never let go.
    }
    return $result;
}, 10, 2);

// The same for WordPress itself, while updates/die-mid-core exists: once its new files are in place, just before its database upgrade.
add_filter('update_feedback', function ($message) {
    if (!defined('WP_CLI') && str_contains((string) $message, 'Upgrading database') && file_exists(SITE_MCP_TESTS_UPDATES . 'die-mid-core')) {
        file_put_contents(SITE_MCP_TESTS_UPDATES . 'died', 'x', FILE_APPEND);
        exit;
    }
    return $message;
}, 1);
