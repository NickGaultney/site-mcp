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

hold_continues(); // Each test works the run's queue in this process.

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
    assert_same([['kind' => 'plugin', 'item' => 'fixture-ok/fixture-ok.php', 'name' => 'Fixture Ok', 'from' => '1.0', 'to' => '2.0', 'status' => 'would_update', 'message' => 'Would update Fixture Ok from 1.0 to 2.0. The layout check passes.']], $run['items']);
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

/** A live run whose fixture-sticky update can't be undone (version 2 switches off a setting version 1 reads too). */
function sticky_rollback_failure()
{
    if (!is_dir(WP_PLUGIN_DIR . '/fixture-sticky')) {
        live_updates();
        publish_plugin('fixture-sticky', '1.0', "if (!get_option('fixture_sticky_off')) { " . signup('sticky_signup') . ' }');
        install_plugin('fixture-sticky', '1.0');
        publish_plugin('fixture-sticky', '2.0', "update_option('fixture_sticky_off', 1);");
        shortcode_page('Sticky', '<!-- wp:shortcode -->[sticky_signup]<!-- /wp:shortcode -->');
    }
    delete_option('fixture_sticky_off');
    plugin_updates();
    nightly_run();
    $item = array_column(Site_MCP_Updates::run()['items'], null, 'item')['fixture-sticky/fixture-sticky.php'];
    assert_same('rollback_failed', $item['status'], $item['message']);
    return $item;
}

test("a failed rollback the hub has isn't emailed by the site", function () {
    sticky_rollback_failure();
    assert_same('rollback_failed', array_column(hub_site()['problems'], 'kind', 'item')['fixture-sticky/fixture-sticky.php'] ?? null);
    assert_same([], sent_mail(), 'The hub emails the maintainer');
});

test("when the hub can't be reached, the site emails a failed rollback to the alert address itself, once a day", function () {
    hub_down();
    $item = sticky_rollback_failure();
    $mail = sent_mail();
    assert_same(1, count($mail), wp_json_encode($mail));
    assert_same([get_option('admin_email')], $mail[0]['to']);
    assert_contains("couldn't be undone", $mail[0]['subject']);
    assert_contains('Fixture Sticky', $mail[0]['message']);
    assert_contains($item['message'], $mail[0]['message']);
    assert_contains("couldn't be reached", $mail[0]['message']);

    sticky_rollback_failure();
    hub_down(false);
    assert_same(1, count(sent_mail()), 'Not again the same day');
});
