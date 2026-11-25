<?php
/**
 * A host that kills long requests: while updates/time-limit exists (it holds
 * the limit in seconds), the run's own requests (its requests to carry on and
 * the hub's wake-ups) are killed as soon as they save the run after that
 * long, as a host's time limit would kill them part-way through. Each does
 * one piece of work (the chunk is 0 seconds), as a run on such a host would
 * be tuned to. While updates/slow-pages exists, the layout check's page loads
 * take 0.6 s each. Only in the site's own requests, never in the test
 * process. Loaded with load_everywhere().
 */
if (!defined('WP_CLI')) {
    $site_mcp_tests_runner = str_contains($_SERVER['REQUEST_URI'] ?? '', 'updates/continue') || str_contains($_SERVER['REQUEST_URI'] ?? '', 'tick');
    if ($site_mcp_tests_runner && is_file(SITE_MCP_TESTS_UPDATES . 'time-limit')) {
        $site_mcp_tests_limit = (float) file_get_contents(SITE_MCP_TESTS_UPDATES . 'time-limit');
        add_filter('site_mcp_updates_chunk_seconds', '__return_zero');
        add_filter('pre_update_option_site_mcp_updates_run', function ($value) use ($site_mcp_tests_limit) {
            if (microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'] > $site_mcp_tests_limit) {
                file_put_contents(SITE_MCP_TESTS_UPDATES . 'killed', "x", FILE_APPEND);
                exit; // Killed: no finally blocks, so the run's lock is never let go.
            }
            return $value;
        });
    }
    if (isset($_GET['site_mcp_nocache']) && is_file(SITE_MCP_TESTS_UPDATES . 'slow-pages')) {
        usleep(600000);
    }
}
