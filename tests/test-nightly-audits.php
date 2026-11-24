<?php
/* Nightly audits: run after the update run (or on their own), with their summary sent to the hub. */

load_everywhere(__DIR__ . '/fixtures/nightly-audits.php');
hold_continues(); // The update run's queue is worked in this process.

function hub_site()
{
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    assert_same(1, count($fleet), 'one registration');
    return $fleet[0];
}

/** Has the test hub wake the site now, as its scheduler does. */
function hub_wake()
{
    delete_option('site_mcp_tick'); // As if the last tick was a while ago.
    return hub_admin('POST', '/v1/admin/fleet/' . hub_site()['id'] . '/wake')['reply'];
}

function nightly_run()
{
    do_action('site_mcp_updates_nightly', time());
    for ($i = 0; $i < 20 && Site_MCP_Updates::run()['status'] === 'running'; $i++) {
        Site_MCP_Updates::work();
    }
    assert_same('done', Site_MCP_Updates::run()['status']);
    return Site_MCP_Updates::run()['id'];
}

/** Runs the nightly audits to the end, in this process: one section each time the event runs. */
function nightly_audits()
{
    for ($i = 0; $i < 10; $i++) {
        run_cron('site_mcp_audits_nightly');
        wp_cache_flush();
        if (!get_option('site_mcp_audits_nightly_run')) {
            return;
        }
        assert_true(wp_next_scheduled('site_mcp_audits_nightly') <= time(), 'The next section is due now');
    }
    fail('The nightly audits never finished');
}

/** The hub's open problems for the site, as "kind item". */
function hub_problems()
{
    return array_map(fn ($p) => trim($p['kind'] . ' ' . ($p['item'] ?? '')), hub_site()['problems']);
}

function audit_section(array $report, $section)
{
    foreach ($report['audits']['sections'] ?? [] as $s) {
        if ($s['section'] === $section) {
            return $s;
        }
    }
    fail("No $section section in the hub's report: " . wp_json_encode($report));
}

test('after the nightly update run, the audits run and the hub gets their summary', function () {
    run_cron('site_mcp_hub_sync');
    hub_admin('POST', '/v1/admin/fleet/' . hub_site()['id'] . '/approve', ['approved' => true]);
    run_cron('site_mcp_health_check');
    update_option('site_mcp_tests_exposed', true);

    $run = nightly_run();
    assert_same(null, hub_site()['report']['audits'] ?? null, 'The audits come after the run, not with it');
    // The hub's wake-ups run them, a section at a time, and come every minute until they're done.
    $sections = count(Site_MCP_Audit::sections());
    assert_true($sections >= 2, 'security and llm have checks, at least');
    for ($i = 1; $i < $sections; $i++) {
        assert_same(true, hub_wake()['running'], "Wake-up $i: more sections to go");
        assert_same(null, hub_site()['report']['audits'] ?? null, 'The summary goes when every section has run');
    }
    assert_same(false, hub_wake()['running'], 'The last section');

    $report = hub_site()['report'];
    assert_same($run, $report['run']['id'], 'The hub still has the run');
    $security = audit_section($report, 'security');
    assert_same([['id' => 'test_backup_downloadable', 'check' => 'test_exposed_backup', 'title' => 'A backup of the site can be downloaded by anyone']], $security['critical'], 'Only critical findings, by ID and title');
    wp_cache_flush();
    assert_same(Site_MCP_Audit::stored()['security']['score'], $security['score']);
    assert_true(Site_MCP_Audit::stored()['security']['checked'] >= time() - 60, 'The audits ran just now');
    $sent = wp_json_encode($report['audits']);
    foreach (['jane@example.com', 'Order from', 'admin_username', 'file_editing'] as $never) {
        assert_true(!str_contains($sent, $never), "The summary has no details or non-critical findings ($never): $sent");
    }
    assert_same(['security_critical test_backup_downloadable'], hub_problems());
});

test('on a night with no update run, the audits run on their own after the run would have started', function () {
    wp_cache_flush();
    $start = Site_MCP_Updates::next_start();
    assert_same($start + 2 * HOUR_IN_SECONDS, wp_next_scheduled('site_mcp_audits_nightly'), 'They ran after tonight\'s run, so the next ones are due 2 hours after the next start time, ' . wp_date('Y-m-d H:i', $start));

    // Updates off (or the run never woken): the event is all there is.
    update_option('site_mcp_tests_exposed', false);
    nightly_audits();
    assert_same([], audit_section(hub_site()['report'], 'security')['critical']);
    assert_same([], hub_problems(), 'The fixed finding is closed on the hub');
    assert_same($start + 2 * HOUR_IN_SECONDS, wp_next_scheduled('site_mcp_audits_nightly'), 'Audits run in the evening still leave the next night\'s');
    $log = array_values(array_filter(tool('activity_log', ['limit' => 50]), fn ($row) => $row['tool'] === 'audit_run'));
    assert_contains('Ran the nightly audits (Security ', $log[0]['message']);
});

test('while an update run is going, the audits wait for it to finish', function () {
    update_option('site_mcp_tests_exposed', true);
    add_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    do_action('site_mcp_updates_nightly', time());
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    assert_same('running', Site_MCP_Updates::run()['status']);
    run_cron('site_mcp_audits_nightly');
    assert_same([], audit_section(hub_site()['report'], 'security')['critical'], 'Not audited mid-run');

    nightly_run();
    assert_true(wp_next_scheduled('site_mcp_audits_nightly') <= time(), 'The finished run makes them due now');
    nightly_audits();
    assert_same(['security_critical test_backup_downloadable'], hub_problems());
});

test("if the hub can't be reached, the summary is kept and sent with the hourly check", function () {
    update_option('site_mcp_tests_exposed', false);
    $block = fn ($pre, $args, $url) => str_starts_with($url, SITE_MCP_TESTS_HUB) ? new WP_Error('http_request_failed', 'Connection refused') : $pre;
    add_filter('pre_http_request', $block, 5, 3);
    Site_MCP_Audit::after_update_run();
    nightly_audits();
    remove_filter('pre_http_request', $block, 5);
    $log = array_values(array_filter(tool('activity_log', ['limit' => 50]), fn ($row) => $row['tool'] === 'hub_report'));
    assert_contains("Couldn't send the nightly audit summary to the hub", $log[0]['message']);
    assert_same(['security_critical test_backup_downloadable'], hub_problems(), 'The hub has the summary before');

    run_cron('site_mcp_health_check');
    assert_same([], hub_problems());
});

test("a check that couldn't run isn't taken as fixed", function () {
    update_option('site_mcp_tests_exposed', true);
    Site_MCP_Audit::after_update_run();
    nightly_audits();
    update_option('site_mcp_tests_unreachable', true);
    Site_MCP_Audit::after_update_run();
    nightly_audits();
    // The vulnerability check couldn't run either: the test hub has no Wordfence data in this file.
    assert_same(['vulnerabilities', 'test_exposed_backup'], audit_section(hub_site()['report'], 'security')['unknown']);
    assert_same(['security_critical test_backup_downloadable'], hub_problems(), 'still open');
});

test('a site blocked from search engines reaches the hub as such', function () {
    update_option('site_mcp_tests_unreachable', false);
    update_option('blog_public', '0');
    Site_MCP_Audit::after_update_run();
    nightly_audits();
    update_option('blog_public', '1');
    $problems = hub_problems();
    assert_contains('seo_blocked search_engines_blocked', $problems);
    assert_contains('sitemap_missing sitemap_missing', $problems, 'WordPress turns its sitemap off too');
});
