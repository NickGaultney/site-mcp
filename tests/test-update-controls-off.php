<?php
/* SITE_MCP_AUTO_UPDATES = false: the maintainer's switch that turns the nightly update run off, while the nightly audits keep running. */

/** Adds PHP to the test site's wp-config.php for the requests made in $fn (the server reads it on every request). */
function with_wp_config($php, callable $fn)
{
    $file = ABSPATH . 'wp-config.php';
    $original = file_get_contents($file);
    file_put_contents($file, str_replace("if ( ! defined( 'WP_DEBUG' ) ) {", "$php\nif ( ! defined( 'WP_DEBUG' ) ) {", $original));
    try {
        return $fn();
    } finally {
        file_put_contents($file, $original);
    }
}

const OFF = "define('SITE_MCP_AUTO_UPDATES', false);";

/** Whether WP-Cron has an event for $hook, read fresh. */
function cron_has($hook)
{
    wp_cache_flush();
    foreach (_get_cron_array() ?: [] as $hooks) {
        if (isset($hooks[$hook])) {
            return true;
        }
    }
    return false;
}

test("the constant takes the nightly run off WP-Cron in the site's own requests, and leaves the audits", function () {
    assert_true(cron_has('site_mcp_updates_nightly'), 'Scheduled while the runner is on');
    assert_true(cron_has('site_mcp_audits_nightly'));

    with_wp_config(OFF, fn () => http('GET', ''));

    assert_true(!cron_has('site_mcp_updates_nightly'), 'Not scheduled once the constant is set');
    assert_true(cron_has('site_mcp_audits_nightly'), 'The nightly audits are still scheduled');
});

test('the Updates tab says the run is turned off in wp-config.php, with no switch, and saving its form leaves it off', function () {
    with_wp_config(OFF, function () {
        $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=updates')['body'];
        $schedule = page_text($page, 'smcpc-updates-schedule');
        assert_contains('Nightly updates Off', $schedule);
        assert_contains('Turned off for this site in wp-config.php (SITE_MCP_AUTO_UPDATES) by your maintainer', $schedule);
        assert_true(!str_contains($page, 'name="enabled"') && !str_contains($page, 'name="auto_updates"'), 'Nothing on the page turns it on');
        assert_same(302, admin_post('site_mcp_updates_time', ['updates_time' => '02:00', 'enabled' => '1', 'auto_updates' => '1'])['status']);

        $tab = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=updates')['body'];
        assert_contains('id="smcpc-updates_off"', $tab, 'The checks ran again after the form, in a request that has the constant');
        assert_contains('Nightly updates are turned off for this site', $tab);
    });
    assert_true(!cron_has('site_mcp_updates_nightly'), 'Still not scheduled');
});

test('with the constant set, no run starts, whatever the tools or live mode say', function () {
    define('SITE_MCP_AUTO_UPDATES', false);
    define('SITE_MCP_UPDATES_LIVE', true); // Only chooses dry run or live while the runner is on.
    publish_plugin('fixture-ok', '1.0');
    install_plugin('fixture-ok', '1.0');
    publish_plugin('fixture-ok', '2.0');
    plugin_updates();

    tool('updates_set_time', ['time' => '04:00']);
    tool('updates_exclude', ['item' => 'fixture-ok']);
    tool('updates_exclude', ['item' => 'fixture-ok', 'exclude' => false]);
    $status = tool('updates_status');
    assert_same([false, true], [$status['enabled'], $status['locked']]);
    assert_same(null, $status['schedule']['next_run'], 'No next run');
    assert_same('04:00', $status['schedule']['time'], 'The time is kept for when it is turned back on');

    do_action('site_mcp_updates_nightly', time());
    assert_same(false, Site_MCP_Updates::start('manual'));
    assert_same(null, Site_MCP_Updates::run(), 'No run was started');
    assert_same('1.0', plugin_version('fixture-ok/fixture-ok.php'));
    assert_true(!cron_has('site_mcp_updates_nightly'));

    $findings = array_column(tool('audit_run', ['section' => 'updates'])['findings'], 'severity', 'id');
    assert_same(['updates_off' => 'warning'], $findings, 'The Updates checks warn that the run is off, and nothing else');
});

test('with the constant set, the nightly audits still run', function () {
    for ($i = 0; $i < 10 && !array_filter(tool('activity_log', ['limit' => 50]), fn ($row) => $row['tool'] === 'audit_run'); $i++) {
        run_cron('site_mcp_audits_nightly');
    }
    $row = array_values(array_filter(tool('activity_log', ['limit' => 50]), fn ($row) => $row['tool'] === 'audit_run'))[0] ?? null;
    assert_contains('Ran the nightly audits', $row['message'] ?? '');
    assert_true(cron_has('site_mcp_audits_nightly'), 'Scheduled for the next night');
});
