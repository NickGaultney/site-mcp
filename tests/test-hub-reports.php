<?php
/* Reports to the hub: sent when each update run starts and ends, and kept until the hub has them. */

/** The site's entry in the hub's fleet list (what `site-mcp-inbox fleet` shows). */
function hub_site()
{
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    assert_same(1, count($fleet), 'one registration');
    return $fleet[0];
}

/** Makes the hub unreachable for this process (or reachable again), as if it were down. */
function hub_down($down = true)
{
    static $block;
    $block ??= fn ($pre, $args, $url) => str_starts_with($url, SITE_MCP_TESTS_HUB) ? new WP_Error('http_request_failed', 'Connection refused') : $pre;
    $down ? add_filter('pre_http_request', $block, 5, 3) : remove_filter('pre_http_request', $block, 5);
}

/** Stops the run's requests to itself, so each test works the queue in this process. */
add_filter('pre_http_request', function ($pre, $args, $url) {
    return str_contains($url, 'site-mcp/v1/updates/continue') ? ['headers' => [], 'body' => '', 'response' => ['code' => 202, 'message' => 'Accepted'], 'cookies' => [], 'filename' => null] : $pre;
}, 5, 3);

/** Runs tonight's update run to the end, in this process. */
function nightly_run()
{
    do_action('site_mcp_updates_nightly', time());
    for ($i = 0; $i < 20 && Site_MCP_Updates::run()['status'] === 'running'; $i++) {
        Site_MCP_Updates::work();
    }
    assert_same('done', Site_MCP_Updates::run()['status']);
    return Site_MCP_Updates::run()['id'];
}

/** Activity log messages about reports to the hub, oldest first. */
function report_log()
{
    $rows = array_filter(tool('activity_log', ['limit' => 200]), fn ($row) => $row['tool'] === 'hub_report');
    return array_reverse(array_column(array_values($rows), 'message'));
}

test('an approved site reports when a run starts and when it ends', function () {
    run_cron('site_mcp_hub_sync');
    hub_admin('POST', '/v1/admin/fleet/' . hub_site()['id'] . '/approve', ['approved' => true]);
    run_cron('site_mcp_health_check');
    publish_plugin('fixture-ok', '1.0');
    install_plugin('fixture-ok', '1.0');
    publish_plugin('fixture-ok', '2.0');
    plugin_updates();

    add_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    do_action('site_mcp_updates_nightly', time());
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    $report = hub_site()['report'] ?? null;
    assert_true($report !== null, 'The hub has a report as soon as the run starts');
    assert_same('running', $report['run']['status']);
    assert_same(true, $report['run']['in_progress'], 'so the hub wakes the site more often');

    $id = nightly_run();
    $site = hub_site();
    $run = $site['report']['run'];
    assert_same($id, $run['id']);
    assert_same(['done', false, true, 'schedule'], [$run['status'], $run['in_progress'], $run['dry_run'], $run['trigger']]);
    assert_contains('Dry run finished', $run['message']);
    assert_same([['kind' => 'plugin', 'item' => 'fixture-ok/fixture-ok.php', 'name' => 'Fixture Ok', 'from' => '1.0', 'to' => '2.0', 'status' => 'would_update', 'message' => 'Would update Fixture Ok from 1.0 to 2.0.']], $run['items']);
    assert_true(strtotime($run['finished']) >= strtotime($run['started']), 'With start and finish times: ' . wp_json_encode($run));
    assert_same(SITE_MCP_VERSION, $site['versions']['site_mcp']);
    assert_same(get_bloginfo('version'), $site['versions']['wordpress']);
    assert_same(PHP_VERSION, $site['versions']['php']);
    assert_same([], $site['problems']);
    assert_contains("Sent the report of update run $id to the hub.", report_log());
});

test("if the hub can't be reached, the report is kept and sent on the next run", function () {
    $before = hub_site()['report']['run']['id'];
    hub_down();
    $missed = nightly_run();
    hub_down(false);
    assert_same($before, hub_site()['report']['run']['id'], 'The hub still has the run before');
    $log = report_log();
    assert_contains("Couldn't send the report of update run $missed to the hub", end($log));
    assert_contains('Connection refused', end($log));

    $next = nightly_run();
    assert_true($next !== $missed, 'a new run');
    assert_same($next, hub_site()['report']['run']['id']);
    $log = report_log();
    assert_same(["Sent the report of update run $missed to the hub.", "Sent the report of update run $next to the hub."], array_slice($log, -2), 'The kept report goes first');
});

test('the hourly check sends a kept report without waiting for the next run', function () {
    hub_down();
    $missed = nightly_run();
    hub_down(false);
    run_cron('site_mcp_health_check');
    assert_same($missed, hub_site()['report']['run']['id']);
    assert_same('done', hub_site()['report']['run']['status']);
    run_cron('site_mcp_health_check');
    assert_same(1, count(array_filter(report_log(), fn ($m) => str_contains($m, "Sent the report of update run $missed"))), 'Sent once');
});

test("a site waiting for approval keeps its reports until it's approved", function () {
    $id = hub_site()['id'];
    hub_admin('POST', "/v1/admin/fleet/$id/approve", ['approved' => false]);
    run_cron('site_mcp_health_check');
    $waiting = nightly_run();
    $log = report_log();
    assert_contains('waiting for approval', end($log));

    hub_admin('POST', "/v1/admin/fleet/$id/approve", ['approved' => true]);
    run_cron('site_mcp_health_check');
    assert_same($waiting, hub_site()['report']['run']['id']);
});
