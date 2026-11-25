<?php
/* The "updates" audit section: how the nightly update run is going, scored on the Updates tab and on Overview. */

/** The updates section, checked now. */
function updates_report()
{
    return tool('audit_run', ['section' => 'updates']);
}

function updates_finding(array $report, $id)
{
    return array_column($report['findings'], null, 'id')[$id] ?? null;
}

/** Runs tonight's run in this process to the end, whatever it ends as, and returns updates_status's last run. */
function run_tonight()
{
    hold_continues();
    do_action('site_mcp_updates_nightly', time());
    for ($i = 0; $i < 30 && Site_MCP_Updates::run()['status'] === 'running'; $i++) {
        Site_MCP_Updates::work();
    }
    release_continues();
    return tool('updates_status')['last_run'];
}

test('before any run, the section passes, and Overview has its tile', function () {
    $report = updates_report();
    assert_same('Updates', $report['label']);
    assert_same([], $report['findings']);
    assert_same(100, $report['score']);
    assert_contains('Nightly updates switched on', $report['passed']);
    assert_contains('Held updates', $report['passed']);

    $overview = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check')['body'];
    assert_contains('tab=updates', $overview, 'Overview links to the Updates tab');
    assert_contains('Updates', page_text($overview, 'smcpc-tile-updates'));
    assert_contains('100', page_text($overview, 'smcpc-tile-updates'));
});

test('an update that was put back is held, which is a warning on the tab and on Overview', function () {
    live_updates();
    publish_plugin('fixture-shortcode', '1.0', signup('fixture_signup'));
    install_plugin('fixture-shortcode', '1.0');
    publish_plugin('fixture-shortcode', '2.0');
    shortcode_page('Join us', '<!-- wp:shortcode -->[fixture_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    run_tonight();

    $report = updates_report();
    $finding = updates_finding($report, 'updates_held');
    assert_true($finding !== null, wp_json_encode($report['findings']));
    assert_same(['warning', "Fixture Shortcode's update is held"], [$finding['severity'], $finding['title']]);
    assert_contains('Fixture Shortcode 2.0 (retried 0 of 3 times): Updated Fixture Shortcode from 1.0 to 2.0, but the layout check failed', $finding['items'][0]['label']);
    assert_true($report['score'] < 100 && $report['score'] > 0, "A warning lowers the score: {$report['score']}");
    assert_same(null, updates_finding($report, 'update_rollback_failed'), 'Putting it back worked');
    assert_contains('Broken updates undone', $report['passed']);
    assert_contains('Last update run finished', $report['passed']);
    assert_contains('Nightly update run on time', $report['passed']);

    $overview = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check')['body'];
    assert_contains('tab=updates#smcpc-updates_held', $overview, 'Listed under "Fix these first"');
    $tab = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=updates')['body'];
    assert_contains('id="smcpc-updates_held"', $tab);
    assert_contains('Start with audit_get for the updates section', $tab, 'With text for Claude');

    tool('updates_clear_hold', ['item' => 'fixture-shortcode']);
    assert_same(null, updates_finding(updates_report(), 'updates_held'), 'Passes once the hold is cleared');
    live_updates(false);
});

test('an update whose undo leaves the site broken is critical', function () {
    live_updates();
    // Version 2 switches its own shortcode off with a setting that version 1 also reads, so putting 1.0 back doesn't help.
    publish_plugin('fixture-sticky', '1.0', "if (!get_option('fixture_sticky_off')) { " . signup('sticky_signup') . ' }');
    install_plugin('fixture-sticky', '1.0');
    publish_plugin('fixture-sticky', '2.0', "update_option('fixture_sticky_off', 1);");
    shortcode_page('Sticky', '<!-- wp:shortcode -->[sticky_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    run_tonight();

    $finding = updates_finding(updates_report(), 'update_rollback_failed');
    assert_true($finding !== null, 'Found');
    assert_same(['critical', "Fixture Sticky's update couldn't be undone"], [$finding['severity'], $finding['title']]);
    assert_contains('Fixture Sticky: Updated Fixture Sticky from 1.0 to 2.0', $finding['items'][0]['label']);
    assert_contains('RESTORE.txt', $finding['explanation']);
    delete_option('fixture_sticky_off');
    tool('updates_clear_hold', ['item' => 'fixture-sticky']);
    live_updates(false);
});

test("a run that stops before it updates anything is a warning, saying why", function () {
    $backups = dirname(untrailingslashit(ABSPATH)) . '/site-backups';
    exec('rm -rf ' . escapeshellarg($backups));
    file_put_contents($backups, 'not a folder'); // So the run can't make its backup.
    try {
        $run = run_tonight();
    } finally {
        unlink($backups);
    }
    assert_same('failed', $run['status']);
    $finding = updates_finding(updates_report(), 'update_run_failed');
    assert_true($finding !== null, 'Found');
    assert_same('warning', $finding['severity']);
    assert_contains("Couldn't create a backup folder", $finding['explanation']);

    run_tonight();
    assert_same(null, updates_finding(updates_report(), 'update_run_failed'), 'Passes after a run that finishes');
});

/** Moves the last run's start back by $seconds, as if it ran that long ago. */
function run_started_ago($seconds, $status = null)
{
    $run = Site_MCP_Updates::run();
    $run['started'] = time() - $seconds;
    $run['status'] = $status ?? $run['status'];
    update_option(Site_MCP_Updates::RUN, $run, false);
}

test('no run for more than two days, or a run that never finishes, is a warning', function () {
    run_started_ago(DAY_IN_SECONDS + HOUR_IN_SECONDS);
    assert_same(null, updates_finding(updates_report(), 'update_run_overdue'), 'Last night is fine');

    run_started_ago(2 * DAY_IN_SECONDS + HOUR_IN_SECONDS);
    $finding = updates_finding(updates_report(), 'update_run_overdue');
    assert_true($finding !== null, 'Found');
    assert_same(['warning', 'The update run last ran on ' . wp_date('Y-m-d', time() - 2 * DAY_IN_SECONDS - HOUR_IN_SECONDS)], [$finding['severity'], $finding['title']]);

    run_started_ago(7 * HOUR_IN_SECONDS, 'running');
    $finding = updates_finding(updates_report(), 'update_run_overdue');
    assert_contains("hasn't finished", $finding['title'] ?? '');
    run_started_ago(0, 'done');
});

test('none of this emails anyone', function () {
    assert_same([], sent_mail());
});
