<?php
/* Live update runs: holds for items that fail, retries on the next runs, and a rollback that doesn't fix the site. */

/** The site's entry in the hub's fleet list (what `site-mcp-inbox fleet` shows). */
function hub_site()
{
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    assert_same(1, count($fleet), 'one registration');
    return $fleet[0];
}

/** Registers the site with the hub once and has the maintainer approve it, so run reports reach the hub. */
function connected()
{
    if (!hub_admin('GET', '/v1/admin/fleet')) {
        run_cron('site_mcp_hub_sync'); // Scheduled once, on activation.
        hub_admin('POST', '/v1/admin/fleet/' . hub_site()['id'] . '/approve', ['approved' => true]);
        run_cron('site_mcp_health_check');
    }
}

/** The hold of an item, as updates_status shows it, or null. */
function held($file)
{
    return array_column(tool('updates_status')['held'], null, 'item')[$file] ?? null;
}

test('a held item is retried on each of the next three runs, then stays held until the hold is cleared', function () {
    live_updates();
    publish_plugin('fixture-flaky', '1.0', signup('flaky_signup'));
    install_plugin('fixture-flaky', '1.0');
    publish_plugin('fixture-flaky', '2.0');
    shortcode_page('Flaky', '<!-- wp:shortcode -->[flaky_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $file = 'fixture-flaky/fixture-flaky.php';

    $first = live_run();
    assert_same('rolled_back', run_item($first, $file)['status'], run_item($first, $file)['message']);
    assert_contains('retried in the next run (retry 1 of 3)', run_item($first, $file)['message']);
    $since = held($file)['since'];

    $second = live_run();
    assert_same('rolled_back', run_item($second, $file)['status'], 'Tried again in the next run');
    assert_same(2, held($file)['attempts'], 'The count carries over from the run before');
    assert_same($since, held($file)['since'], 'Held since the first failure');

    $third = live_run();
    assert_same(3, held($file)['attempts']);
    assert_contains('retried in the next run (retry 3 of 3)', run_item($third, $file)['message']);

    $fourth = live_run();
    assert_same(4, held($file)['attempts']);
    assert_contains('failed 4 runs in a row (the first try and 3 retries), so it stays held until the hold is cleared', run_item($fourth, $file)['message']);

    $fifth = live_run();
    assert_true(!in_array($file, array_column($fifth['items'], 'item'), true), 'Not tried a fifth time');
    $reason = array_column($fifth['skipped'], 'reason', 'item')[$file] ?? '';
    assert_contains('Held since', $reason);
    assert_contains('failed 4 runs in a row', $reason);
    assert_same(4, held($file)['attempts']);
    assert_same('1.0', plugin_version($file));
});

test("a held item whose author ships a fix is updated on its next try, and isn't held any more", function () {
    publish_plugin('fixture-fixed', '1.0', signup('fixed_signup'));
    install_plugin('fixture-fixed', '1.0');
    publish_plugin('fixture-fixed', '2.0');
    shortcode_page('Fixed', '<!-- wp:shortcode -->[fixed_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $file = 'fixture-fixed/fixture-fixed.php';
    assert_same('rolled_back', run_item(live_run(), $file)['status']);
    assert_same(1, held($file)['attempts']);

    publish_plugin('fixture-fixed', '2.1', signup('fixed_signup'));
    plugin_updates();
    $item = run_item(live_run(), $file);

    assert_same(['updated', '2.1'], [$item['status'], $item['to']], $item['message']);
    assert_contains("isn't any more", $item['message']);
    assert_same(null, held($file));
    assert_same('2.1', plugin_version($file));
});

test('a hold is dropped once the item has no update waiting', function () {
    publish_plugin('fixture-manual', '1.0', signup('manual_signup'));
    install_plugin('fixture-manual', '1.0');
    publish_plugin('fixture-manual', '2.0');
    shortcode_page('Manual', '<!-- wp:shortcode -->[manual_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $file = 'fixture-manual/fixture-manual.php';
    live_run();
    assert_true(held($file) !== null, 'Held after breaking the page');

    // Someone updates it by hand to a fixed version, the newest there is.
    publish_plugin('fixture-manual', '2.1', signup('manual_signup'));
    install_plugin('fixture-manual', '2.1');
    plugin_updates();
    $run = live_run();
    assert_same(null, held($file));
    assert_contains("Fixture Manual no longer has an update waiting, so it isn't held any more.", array_column(run_log(), 'message'));
});

test('a dry run leaves holds as they are, and says what a live run would do with them', function () {
    publish_plugin('fixture-dry', '1.0', signup('dry_signup'));
    install_plugin('fixture-dry', '1.0');
    publish_plugin('fixture-dry', '2.0');
    shortcode_page('Dry', '<!-- wp:shortcode -->[dry_signup]<!-- /wp:shortcode -->');
    plugin_updates();
    $file = 'fixture-dry/fixture-dry.php';
    live_run();
    assert_true(held($file) !== null, 'Held after breaking the page');

    // Updated by hand, so a live run would let go of the hold.
    publish_plugin('fixture-dry', '2.1', signup('dry_signup'));
    install_plugin('fixture-dry', '2.1');
    plugin_updates();
    $holds = Site_MCP_Update_Holds::holds();
    live_updates(false);
    $run = live_run();
    live_updates();

    assert_same(true, $run['dry_run']);
    assert_same($holds, Site_MCP_Update_Holds::holds(), 'Nothing about the holds changed');
    assert_contains("Fixture Dry no longer has an update waiting, so a live run would stop holding it.", array_column(run_log(), 'message'));
});

test('a held plugin whose installed version has a known vulnerability reaches the hub as held_vulnerable', function () {
    connected();
    publish_plugin('fixture-exposed', '1.0', signup('exposed_signup'));
    install_plugin('fixture-exposed', '1.0');
    publish_plugin('fixture-exposed', '2.0'); // The fix, but it drops the shortcode.
    shortcode_page('Exposed', '<!-- wp:shortcode -->[exposed_signup]<!-- /wp:shortcode -->');
    publish_vulnerabilities([['type' => 'plugin', 'slug' => 'fixture-exposed', 'name' => 'Fixture Exposed', 'to' => '1.0', 'fixed' => '2.0', 'cve' => 'CVE-2026-0115', 'title' => 'Fixture Exposed <= 1.0 - Stored XSS']]);
    plugin_updates();
    $file = 'fixture-exposed/fixture-exposed.php';

    $item = run_item(live_run(), $file);
    assert_same('rolled_back', $item['status'], $item['message']);
    assert_same('1.0', plugin_version($file));

    $site = hub_site();
    $held = array_column($site['report']['held'], null, 'item')[$file] ?? null;
    assert_same(['2.0', '1.0', true], [$held['version'] ?? null, $held['installed'] ?? null, $held['vulnerable'] ?? null], wp_json_encode($site['report']['held']));
    $kinds = fn ($item) => array_column(array_filter($site['problems'], fn ($p) => $p['item'] === $item), null, 'kind');
    $problem = $kinds($file)['held_vulnerable'] ?? null;
    assert_true($problem !== null, wp_json_encode($site['problems']));
    assert_true(!isset($kinds($file)['held']), 'Not also plainly held');
    assert_contains('Fixture Exposed 1.0 has a known vulnerability: Fixture Exposed <= 1.0 - Stored XSS (CVE-2026-0115), fixed in 2.0', $problem['detail']);
    // A held plugin that isn't in the feed is only held.
    assert_same(['held'], array_keys($kinds('fixture-flaky/fixture-flaky.php')));
});

test('an update whose undo leaves the site broken is reported as a failed rollback, and the run stops updating', function () {
    connected();
    // Version 2 switches its own shortcode off with a setting that version 1 also reads, so putting 1.0 back doesn't help.
    publish_plugin('fixture-sticky', '1.0', "if (!get_option('fixture_sticky_off')) { " . signup('sticky_signup') . ' }');
    install_plugin('fixture-sticky', '1.0');
    publish_plugin('fixture-sticky', '2.0', "update_option('fixture_sticky_off', 1);");
    $page = shortcode_page('Sticky', '<!-- wp:shortcode -->[sticky_signup]<!-- /wp:shortcode -->');
    publish_plugin('fixture-zz-later', '1.0');
    install_plugin('fixture-zz-later', '1.0');
    publish_plugin('fixture-zz-later', '2.0');
    plugin_updates();

    $run = live_run();

    $item = run_item($run, 'fixture-sticky/fixture-sticky.php');
    assert_same('rollback_failed', $item['status'], $item['message']);
    assert_contains('put back to 1.0, but the site still fails the layout check', $item['message']);
    assert_contains('RESTORE.txt', $item['message']);
    assert_same(["$page unrendered"], array_map(fn ($d) => "{$d['page']} {$d['signal']}", $item['recheck']), 'The second check says what is still wrong');
    assert_same('1.0', plugin_version('fixture-sticky/fixture-sticky.php'), 'Its files are back');
    $later = run_item($run, 'fixture-zz-later/fixture-zz-later.php');
    assert_same('not_tried', $later['status'], 'Later items are left alone while the site is broken');
    assert_same('1.0', plugin_version('fixture-zz-later/fixture-zz-later.php'));
    assert_contains("1 couldn't be undone", $run['message']);

    // The hub has it as a problem straight away (it emails a failed rollback at once), with the check's findings.
    $site = hub_site();
    $problems = array_column($site['problems'], null, 'item');
    assert_same('rollback_failed', $problems['fixture-sticky/fixture-sticky.php']['kind'] ?? null, wp_json_encode($site['problems']));
    $reported = array_column($site['report']['run']['items'], null, 'item')['fixture-sticky/fixture-sticky.php'];
    assert_same([['page' => $page, 'signal' => 'unrendered', 'message' => "$page shows unrendered shortcodes or blocks: [sticky_signup]"]], $reported['check'], 'Each finding as {page, signal, message}');
    assert_same($reported['check'], $problems['fixture-sticky/fixture-sticky.php']['findings'], 'The problem keeps them too');
    $held = array_column($site['report']['held'], null, 'item')['fixture-sticky/fixture-sticky.php'] ?? null;
    assert_same(['plugin', 'Fixture Sticky', '2.0', 1], [$held['kind'], $held['name'], $held['version'], $held['attempts']], wp_json_encode($site['report']['held']));
    assert_true(strtotime($held['since']) > time() - HOUR_IN_SECONDS, 'Held since a moment ago');
    assert_contains('the site still fails the layout check', $held['message']);
    assert_true(!str_contains(wp_json_encode($site['report']), '_updates/'), 'No download address is reported');
});
