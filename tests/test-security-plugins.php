<?php
/*
 * The security checks on plugins and their updates: inactive plugins, plugins
 * removed from or abandoned in WordPress.org's directory (answered by the fake
 * update source, see publish_plugin_info()), updates that can't be downloaded,
 * the owner's exclusions from the nightly updates, and things updated outside
 * the nightly run.
 */

function plugin_finding($report, $id)
{
    foreach ($report['findings'] as $f) {
        if ($f['id'] === $id) {
            return $f;
        }
    }
    return null;
}

function plugins_run()
{
    return tool('audit_run', ['section' => 'security']);
}

/** Counts the requests to WordPress.org's plugin directory made while $fn runs, optionally failing them. */
function directory_requests(callable $fn, $offline = false)
{
    $slugs = [];
    $count = function ($pre, $args, $url) use (&$slugs, $offline) {
        if (str_contains($url, 'api.wordpress.org/plugins/info/')) {
            parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
            $slugs[] = $query['request']['slug'] ?? '';
            return $offline ? new WP_Error('http_request_failed', 'cURL error 6: Could not resolve host: api.wordpress.org') : $pre;
        }
        return $pre;
    };
    add_filter('pre_http_request', $count, 20, 3);
    try {
        $result = $fn();
    } finally {
        remove_filter('pre_http_request', $count, 20);
    }
    return [$result, $slugs];
}

test('a fresh site passes every plugin check', function () {
    $report = plugins_run();
    foreach (['Inactive plugins', 'Plugins still maintained', 'Updates can be downloaded', 'Exclusions from the nightly updates'] as $title) {
        assert_contains($title, $report['passed']);
    }
    assert_true(!in_array('Updates only by the nightly run', $report['passed'], true), 'In a dry run WordPress\'s own updates carry on, so other updaters aren\'t checked');
    live_updates();
    assert_contains('Updates only by the nightly run', plugins_run()['passed'], 'Live: nothing but the run updates');
    live_updates(false);
});

test('an inactive plugin is a warning naming it', function () {
    publish_plugin('fixture-idle', '1.0');
    install_plugin('fixture-idle', '1.0', false);
    $finding = plugin_finding(plugins_run(), 'inactive_plugins');
    assert_true($finding !== null, 'The inactive plugin is found');
    assert_same('warning', $finding['severity']);
    assert_same('A plugin is installed but not active', $finding['title']);
    assert_same(['Fixture Idle'], array_column($finding['items'], 'label'));
    deactivate_plugins('fixture-idle/fixture-idle.php');
    delete_plugins(['fixture-idle/fixture-idle.php']);
});

test("when WordPress.org can't be reached and there are no earlier answers, the directory check says it couldn't check", function () {
    publish_plugin('fixture-new', '1.0');
    install_plugin('fixture-new', '1.0');
    [$report, $asked] = directory_requests('plugins_run', true);
    assert_same(['fixture-new'], $asked);
    $reasons = array_column($report['could_not_check'], 'reason', 'title');
    assert_contains('WordPress.org', (string) ($reasons['Plugins still maintained'] ?? ''), "Couldn't check: " . wp_json_encode($report['could_not_check']));
    assert_true(!in_array('Plugins still maintained', $report['passed'], true));
});

test('a plugin removed from WordPress.org is found, critical when it was for a security issue, and one not updated in two years is a warning', function () {
    foreach (['fixture-closed', 'fixture-retired', 'fixture-old', 'fixture-fresh'] as $slug) {
        publish_plugin($slug, '1.0');
        install_plugin($slug, '1.0');
    }
    plugin_updates();
    publish_plugin_info('fixture-closed', ['error' => 'closed', 'name' => 'Fixture Closed', 'slug' => 'fixture-closed', 'closed' => true, 'closed_date' => '2025-06-02', 'reason' => 'security-issue', 'reason_text' => 'Security Issue'], 404);
    publish_plugin_info('fixture-retired', ['error' => 'closed', 'name' => 'Fixture Retired', 'slug' => 'fixture-retired', 'closed' => true, 'closed_date' => '2024-01-15', 'reason' => 'author-request', 'reason_text' => 'Author Request'], 404);
    publish_plugin_info('fixture-old', ['last_updated' => '2022-03-04 5:06pm GMT']);
    publish_plugin_info('fixture-fresh', ['last_updated' => gmdate('Y-m-d g:ia', time() - 30 * DAY_IN_SECONDS) . ' GMT']);

    [$report, $asked] = directory_requests('plugins_run');
    sort($asked);
    assert_same(['fixture-closed', 'fixture-fresh', 'fixture-new', 'fixture-old', 'fixture-retired'], $asked, 'Each plugin is looked up, not Site MCP itself');

    $closed = plugin_finding($report, 'plugin_removed_fixture-closed');
    assert_same('critical', $closed['severity']);
    assert_same('Fixture Closed was removed from the WordPress.org plugin directory for a security issue', $closed['title']);
    assert_contains('2025-06-02', $closed['explanation']);
    $retired = plugin_finding($report, 'plugin_removed_fixture-retired');
    assert_same('warning', $retired['severity']);
    assert_same('Fixture Retired was removed from the WordPress.org plugin directory', $retired['title']);
    assert_contains('Author Request', $retired['explanation']);

    $old = plugin_finding($report, 'abandoned_plugins');
    assert_same('warning', $old['severity']);
    assert_same('A plugin hasn\'t been updated in over two years', $old['title']);
    assert_same(['Fixture Old: last updated 2022-03-04'], array_column($old['items'], 'label'));
});

test('directory answers are kept for a week, so the next run asks WordPress.org nothing', function () {
    [$report, $asked] = directory_requests('plugins_run');
    assert_same([], $asked);
    assert_true(plugin_finding($report, 'abandoned_plugins') !== null, 'Still found from the kept answers');
});

test("when WordPress.org can't be reached, the answers kept from before are used", function () {
    [$report, $asked] = directory_requests('plugins_run', true);
    assert_true(plugin_finding($report, 'plugin_removed_fixture-closed') !== null, 'Kept answers still count');
});

test("a premium plugin whose update can't be downloaded is found, and isn't looked up in WordPress.org's directory", function () {
    publish_plugin('fixture-premium', '1.0');
    install_plugin('fixture-premium', '1.0');
    // Premium updaters add their own entry, with no download once the licence has lapsed.
    $lapsed = function ($value) {
        if (is_object($value)) {
            unset($value->no_update['fixture-premium/fixture-premium.php']);
            $value->response['fixture-premium/fixture-premium.php'] = (object) ['slug' => 'fixture-premium', 'plugin' => 'fixture-premium/fixture-premium.php', 'new_version' => '2.1', 'package' => '', 'license_status' => 'expired'];
        }
        return $value;
    };
    add_filter('site_transient_update_plugins', $lapsed);
    try {
        [$report, $asked] = directory_requests('plugins_run');
    } finally {
        remove_filter('site_transient_update_plugins', $lapsed);
    }
    assert_true(!in_array('fixture-premium', $asked, true), 'Its updates come from elsewhere');
    $finding = plugin_finding($report, 'updates_unavailable');
    assert_true($finding !== null, 'The update it can\'t download is found');
    assert_same('warning', $finding['severity']);
    assert_same('Fixture Premium can\'t download its update', $finding['title']);
    assert_same(['Fixture Premium 1.0 → 2.1'], array_column($finding['items'], 'label'));
    assert_contains('licence', $finding['explanation']);
});

test('each exclusion from the nightly updates is a warning, without the name of whoever made it in the title', function () {
    wp_update_user(['ID' => get_current_user_id(), 'display_name' => 'Pat Owner']);
    $id = get_current_user_id();
    wp_set_current_user(0); // Reload the signed-in user with the new name.
    wp_set_current_user($id);
    tool('updates_exclude', ['item' => 'fixture-fresh', 'note' => 'Version 2 breaks the booking form']);
    tool('updates_exclude', ['item' => get_stylesheet()]);
    $report = plugins_run();

    $plugin = plugin_finding($report, 'update_excluded_plugin_fixture-fresh');
    assert_true($plugin !== null, 'The excluded plugin is a finding: ' . wp_json_encode(array_column($report['findings'], 'id')));
    assert_same('warning', $plugin['severity']);
    assert_same('Fixture Fresh is excluded from the nightly updates', $plugin['title']);
    assert_contains('Version 2 breaks the booking form', $plugin['explanation']);
    assert_contains('Pat Owner', $plugin['explanation']);

    $theme = plugin_finding($report, 'update_excluded_theme_' . get_stylesheet());
    assert_same(wp_get_theme()->get('Name') . ' is excluded from the nightly updates', $theme['title']);
    foreach ($report['findings'] as $f) {
        assert_true(!str_contains($f['title'], 'Pat Owner'), "No names in titles: {$f['title']}");
    }

    tool('updates_exclude', ['item' => 'fixture-fresh', 'exclude' => false]);
    tool('updates_exclude', ['item' => get_stylesheet(), 'exclude' => false]);
    assert_contains('Exclusions from the nightly updates', plugins_run()['passed']);
});

test('in live mode WordPress\'s own automatic updates are off, but a plugin that turns them back on is found', function () {
    live_updates();
    update_site_option('auto_update_plugins', ['fixture-fresh/fixture-fresh.php']);
    assert_contains('Updates only by the nightly run', plugins_run()['passed'], 'Site MCP turns the Plugins screen\'s automatic updates off itself');
    delete_site_option('auto_update_plugins');

    // After Site MCP's own filter, which turns WordPress's updates off at PHP_INT_MAX.
    publish_plugin('fixture-updater', '1.0', "add_filter('auto_update_plugin', function (\$update, \$item) { return (\$item->slug ?? '') === 'fixture-old' ? true : \$update; }, PHP_INT_MAX, 2);");
    install_plugin('fixture-updater', '1.0');
    $finding = plugin_finding(plugins_run(), 'outside_auto_updates');
    assert_true($finding !== null, 'The plugin forcing updates is found');
    assert_same('warning', $finding['severity']);
    assert_same(['Fixture Updater: Fixture Old'], array_column($finding['items'], 'label'), 'Only the forced plugin, named by what forces it; never Site MCP');
    deactivate_plugins('fixture-updater/fixture-updater.php');
});

test('a plugin updated by something other than the nightly run with nobody signed in, such as the host\'s WP-CLI, is found', function () {
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    publish_plugin('fixture-old', '1.1');
    plugin_updates();
    $admin = get_current_user_id();
    wp_set_current_user(0);
    try {
        (new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin()))->bulk_upgrade(['fixture-old/fixture-old.php']);
    } finally {
        wp_set_current_user($admin);
    }
    $finding = plugin_finding(plugins_run(), 'outside_updates');
    assert_true($finding !== null, 'The outside update is found');
    assert_same('warning', $finding['severity']);
    assert_same(['Fixture Old 1.1 on ' . wp_date('Y-m-d') . ', by WP-CLI'], array_column($finding['items'], 'label'));
});

test('updates by the nightly run, or by a person in wp-admin, aren\'t outside updates', function () {
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    publish_plugin('fixture-fresh', '1.1');
    publish_plugin('fixture-closed', '1.1');
    plugin_updates();
    (new Plugin_Upgrader(new WP_Ajax_Upgrader_Skin()))->bulk_upgrade(['fixture-closed/fixture-closed.php']); // Signed in.

    live_updates();
    // The nightly run as WP-Cron or the hub's wake-up runs it: nobody signed in.
    $admin = get_current_user_id();
    wp_set_current_user(0);
    hold_continues();
    try {
        do_action('site_mcp_updates_nightly', time());
        for ($i = 0; $i < 30 && Site_MCP_Updates::run()['status'] === 'running'; $i++) {
            Site_MCP_Updates::work();
        }
    } finally {
        release_continues();
        wp_set_current_user($admin);
    }
    $run = tool('updates_status')['last_run'];
    assert_same('updated', run_item($run, 'fixture-fresh/fixture-fresh.php')['status']);
    $finding = plugin_finding(plugins_run(), 'outside_updates');
    assert_same(['Fixture Old 1.1 on ' . wp_date('Y-m-d') . ', by WP-CLI'], array_column($finding['items'], 'label'), 'Only the earlier one');
});
