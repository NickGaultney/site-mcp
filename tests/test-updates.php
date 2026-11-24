<?php
/* The nightly update run, in dry-run mode: scheduling, the queue, resuming, and updates_status. */

/** The site-local time of a "Y-m-d H:i" string from updates_status, as a DateTimeImmutable. */
function local_time($text)
{
    return new DateTimeImmutable($text, wp_timezone());
}

test('before any run, updates_status shows the next run at 3am site time plus up to an hour', function () {
    $status = tool('updates_status');
    assert_same(null, $status['last_run']);
    assert_true($status['dry_run'], 'The updater starts as a dry run');

    $next = local_time($status['schedule']['next_run']);
    $minutes = (int) $next->format('H') * 60 + (int) $next->format('i');
    assert_true($minutes >= 180 && $minutes <= 240, "Next run at {$status['schedule']['next_run']} should be between 03:00 and 04:00");
    assert_true($next->getTimestamp() > time() && $next->getTimestamp() <= time() + DAY_IN_SECONDS, 'The next run is within the next day');
    assert_same($minutes - 180, $status['schedule']['offset_minutes']);
    assert_same(tool('updates_status')['schedule'], $status['schedule'], 'The offset is chosen once and kept');
});

test('the next run follows the site timezone', function () {
    update_option('timezone_string', 'Pacific/Auckland');
    $next = local_time(tool('updates_status')['schedule']['next_run']);
    assert_same('Pacific/Auckland', $next->getTimezone()->getName());
    $scheduled = wp_next_scheduled('site_mcp_updates_nightly', [$next->getTimestamp()]);
    assert_same($next->getTimestamp(), $scheduled, 'WP-Cron has the run at that time');
    update_option('timezone_string', 'UTC');
});

/** A fingerprint of every file under the plugins and themes folders and WordPress's version, to prove nothing changed. */
function code_snapshot()
{
    $files = [];
    foreach ([WP_PLUGIN_DIR, get_theme_root()] as $root) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $files[$file->getPathname()] = md5_file($file->getPathname());
        }
    }
    ksort($files);
    clearstatcache();
    return ['wordpress' => get_bloginfo('version'), 'files' => md5(serialize($files)), 'count' => count($files), 'active' => get_option('active_plugins')];
}

/**
 * Stops the run's requests to itself from reaching the site, as if they were
 * lost, so the test works the queue by hand. Returns the list of requests
 * stopped. release_continues() lets them through again.
 */
function hold_continues()
{
    $sent = new ArrayObject();
    $GLOBALS['held_continues'] = function ($pre, $args, $url) use ($sent) {
        if (str_contains($url, 'site-mcp/v1/updates/continue')) {
            $sent[] = $url;
            return ['headers' => [], 'body' => '', 'response' => ['code' => 202, 'message' => 'Accepted'], 'cookies' => [], 'filename' => null];
        }
        return $pre;
    };
    add_filter('pre_http_request', $GLOBALS['held_continues'], 5, 3);
    return $sent;
}

function release_continues()
{
    remove_filter('pre_http_request', $GLOBALS['held_continues'], 5);
}

/** Activity log rows written by the update run, oldest first. */
function run_log()
{
    return array_reverse(array_values(array_filter(tool('activity_log', ['limit' => 200]), fn ($row) => $row['tool'] === 'updates_run')));
}

test('a dry run backs up, lists what it would update, and changes nothing', function () {
    publish_plugin('fixture-ok', '1.0');
    install_plugin('fixture-ok', '1.0');
    publish_plugin('fixture-ok', '2.0', "add_shortcode('fx', fn () => 'v2');");
    publish_plugin('fixture-off', '1.0');
    install_plugin('fixture-off', '1.0', false);
    publish_plugin('fixture-off', '1.5');
    publish_plugin('fixture-current', '1.0');
    install_plugin('fixture-current', '1.0');
    assert_same(['fixture-off/fixture-off.php' => '1.5', 'fixture-ok/fixture-ok.php' => '2.0'], plugin_updates());
    $before = code_snapshot();
    hold_continues();

    do_action('site_mcp_updates_nightly', time());

    assert_same($before, code_snapshot(), 'No plugin, theme or core file changed');
    $run = tool('updates_status')['last_run'];
    assert_same('done', $run['status']);
    assert_true($run['dry_run'], 'It was a dry run');
    assert_same(['backup', 'plan', 'fingerprint', 'items', 'report'], array_column($run['steps'], 'step'));
    assert_same(['done', 'done', 'done', 'done', 'done'], array_column($run['steps'], 'status'));
    foreach (array_merge([$run], $run['steps']) as $timed) {
        assert_true(isset($timed['started'], $timed['finished'], $timed['seconds']), 'Has start, finish and duration: ' . wp_json_encode($timed));
    }

    $backups = tool('backups_list')['backups'];
    assert_same(1, count($backups), 'One backup was made');
    assert_same($backups[0]['id'], $run['backup']);

    $items = array_column($run['items'], null, 'item');
    assert_same(['fixture-off/fixture-off.php', 'fixture-ok/fixture-ok.php'], array_keys($items), 'Updates are listed by name, inactive plugins too');
    assert_same(['kind' => 'plugin', 'name' => 'Fixture Ok', 'from' => '1.0', 'to' => '2.0', 'status' => 'would_update'], array_intersect_key($items['fixture-ok/fixture-ok.php'], array_flip(['kind', 'name', 'from', 'to', 'status'])));
    assert_same('would_update', $items['fixture-off/fixture-off.php']['status']);
    assert_contains('2 updates', $run['message']);

    $logged = array_column(run_log(), 'message');
    assert_contains('Would update Fixture Ok from 1.0 to 2.0. The layout check passes.', $logged);
    assert_contains("Backed up as {$run['backup']}.", $logged);
    release_continues();
});

test('Site MCP, Site Features, custom themes and items with no download are never on the list', function () {
    tool('feature_file_write', ['path' => 'features/hello/feature.php', 'content' => "<?php\n/**\n * Feature: Hello\n * Description: Says hello.\n */\n", 'message' => 'Add hello']);
    publish_plugin('site-features', '99.0');
    tool('theme_create', ['theme' => 'acme-2026', 'name' => 'Acme 2026']);
    publish_theme('acme-2026', '9.0');
    publish_theme('twentytwentyfive', '99.0');
    $core = publish_core('99.0');
    $offered = plugin_updates();
    assert_true(isset($offered['site-features/site-features.php']), 'WordPress offers an update to Site Features: ' . wp_json_encode($offered));
    assert_same(['acme-2026' => '9.0', 'twentytwentyfive' => '99.0'], theme_updates());
    assert_same('99.0', $core);
    add_filter('site_transient_update_plugins', $GLOBALS['offers'] = function ($updates) {
        // Site MCP's own update checker offers a new GitHub release like this.
        $updates->response['site-mcp/site-mcp.php'] = (object) ['slug' => 'site-mcp', 'plugin' => 'site-mcp/site-mcp.php', 'new_version' => '99.0', 'package' => 'https://github.com/NickGaultney/site-mcp/releases/download/v99.0/site-mcp.zip'];
        // A premium plugin whose licence has lapsed: WordPress knows there's a new version but has no download for it.
        if (isset($updates->response['fixture-ok/fixture-ok.php'])) {
            $updates->response['fixture-ok/fixture-ok.php']->package = '';
        }
        return $updates;
    });
    hold_continues();

    do_action('site_mcp_updates_nightly', time());

    $run = tool('updates_status')['last_run'];
    assert_same('done', $run['status']);
    $listed = array_map(fn ($item) => "{$item['kind']}:{$item['item']}", $run['items']);
    assert_same(['core:wordpress', 'plugin:fixture-off/fixture-off.php', 'theme:twentytwentyfive'], $listed, 'Core first, then plugins, then themes');
    $skipped = array_column($run['skipped'], 'reason', 'item');
    assert_same(['fixture-ok/fixture-ok.php', 'site-features/site-features.php', 'site-mcp/site-mcp.php', 'acme-2026'], array_keys($skipped), 'Left out, by kind then name');
    assert_contains('Site MCP', $skipped['site-mcp/site-mcp.php']);
    assert_contains('licence', $skipped['fixture-ok/fixture-ok.php']);
    assert_contains('own code', $skipped['site-features/site-features.php']);
    assert_contains('own theme', $skipped['acme-2026']);
    $core = $run['items'][0];
    assert_same(['WordPress', get_bloginfo('version'), '99.0', 'would_update'], [$core['name'], $core['from'], $core['to'], $core['status']]);
    remove_filter('site_transient_update_plugins', $GLOBALS['offers']);
    release_continues();
});

test('a run cut off part-way carries on where it stopped, without repeating finished work', function () {
    // Updates offered now: WordPress 99.0, Fixture Off, Fixture Ok and Twenty Twenty-Five.
    $backups = count(tool('backups_list')['backups']);
    $continues = hold_continues();
    add_filter('site_mcp_updates_chunk_seconds', '__return_zero'); // One piece of work per request.

    do_action('site_mcp_updates_nightly', time());

    $run = tool('updates_status')['last_run'];
    assert_same('running', $run['status']);
    assert_same(['done', 'pending', 'pending', 'pending', 'pending'], array_column($run['steps'], 'status'), 'Only the backup is done');
    assert_same(1, count($continues), 'It asked the site to carry on');
    assert_true((bool) wp_next_scheduled('site_mcp_updates_work'), 'WP-Cron is the backstop if that request is lost');

    // The request to carry on was lost; WP-Cron (or the hub) wakes the run up, one piece at a time.
    do_action('site_mcp_updates_work');
    $run = tool('updates_status')['last_run'];
    assert_same(['done', 'done', 'pending', 'pending', 'pending'], array_column($run['steps'], 'status'), 'Then the list is made');
    assert_same(['pending', 'pending', 'pending', 'pending'], array_column($run['items'], 'status'));
    do_action('site_mcp_updates_work');
    do_action('site_mcp_updates_work');
    $run = tool('updates_status')['last_run'];
    assert_same(['done', 'done', 'started', 'pending', 'pending'], array_column($run['steps'], 'status'), 'Then the key pages are fingerprinted, one at a time');
    assert_same(1, count($run['fingerprint']['pages']));
    for ($i = 0; $i < 20 && array_column(tool('updates_status')['last_run']['steps'], 'status', 'step')['fingerprint'] !== 'done'; $i++) {
        do_action('site_mcp_updates_work');
    }
    assert_same(array_keys(Site_MCP_Fingerprint::pages()), array_keys(tool('updates_status')['last_run']['fingerprint']['pages']), 'Each page once');
    do_action('site_mcp_updates_work');
    $first = tool('updates_status')['last_run']['items'][0];
    assert_same('would_update', $first['status']);

    for ($i = 0; $i < 10 && tool('updates_status')['last_run']['status'] === 'running'; $i++) {
        do_action('site_mcp_updates_work');
    }
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    release_continues();

    $run = tool('updates_status')['last_run'];
    assert_same('done', $run['status']);
    assert_same(['would_update', 'would_update', 'would_update', 'would_update'], array_column($run['items'], 'status'));
    assert_same($first, $run['items'][0], 'The first item was done once, and left alone after');
    assert_same($backups + 1, count(tool('backups_list')['backups']), 'One backup for the run');
    $logged = array_filter(run_log(), fn ($row) => json_decode($row['args'], true)['run'] === $run['id']);
    $messages = array_column($logged, 'message');
    assert_same(count($messages), count(array_unique($messages)), 'Nothing was logged twice: ' . implode(' | ', $messages));
    assert_same(4, count(preg_grep('/^Would update /', $messages)));
    assert_true(!wp_next_scheduled('site_mcp_updates_work'), 'The backstop is cleared when the run ends');
});

test('the run carries itself on to the end with requests to itself', function () {
    add_filter('site_mcp_updates_chunk_seconds', '__return_zero'); // Only the backup in this request; the rest happens in the site's requests to itself.
    do_action('site_mcp_updates_nightly', time());
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    $id = tool('updates_status')['last_run']['id'];

    for ($i = 0; $i < 240 && ($run = tool('updates_status')['last_run'])['status'] === 'running'; $i++) {
        usleep(250000);
    }
    assert_same('done', $run['status'], 'Finished without anyone waking it up: ' . wp_json_encode($run['steps']));
    assert_same($id, $run['id']);
    assert_same(4, count($run['items']));
});

test('a run woken more than six hours late waits for the next night', function () {
    $runs = count(array_unique(array_map(fn ($row) => json_decode($row['args'], true)['run'], run_log())));
    do_action('site_mcp_updates_nightly', time() - 7 * HOUR_IN_SECONDS);
    $last = array_slice(run_log(), -1)[0];
    assert_contains("wasn't woken until", $last['message']);
    assert_same($runs, count(array_unique(array_map(fn ($row) => json_decode($row['args'], true)['run'] ?? '', array_slice(run_log(), 0, -1)))), 'No run started');
    assert_true(wp_next_scheduled('site_mcp_updates_nightly', [Site_MCP_Updates::next_start()]) > time(), 'The next night is scheduled');
});

test('nightly backups never push out other backups', function () {
    $made = tool('site_backup', ['note' => 'Before a big change']);
    $other = array_values(array_filter(tool('backups_list')['backups'], fn ($b) => $b['reason'] === 'Before a big change'));
    assert_same(1, count($other));
    hold_continues();
    add_filter('site_mcp_fingerprint_pages', $home_only = fn () => ['/' => 'the home page']); // Six runs: keep them quick.
    for ($i = 0; $i < 6; $i++) {
        do_action('site_mcp_updates_nightly', time());
        sleep(1); // Backups are named by the second.
    }
    remove_filter('site_mcp_fingerprint_pages', $home_only);
    release_continues();

    $backups = tool('backups_list')['backups'];
    $nightly = array_filter($backups, fn ($b) => !empty($b['nightly']));
    assert_same(3, count($nightly), 'The newest 3 nightly backups are kept');
    assert_contains($other[0]['id'], array_column($backups, 'id'), 'The backup made on request is still there');
    assert_same(tool('updates_status')['last_run']['backup'], array_values($nightly)[0]['id'], 'The newest is the last run\'s');
});

test('if the backup fails, the run stops there and says so', function () {
    $dir = Site_MCP_Backup::dir();
    chmod($dir, 0500); // Nothing can be written to the backups folder.
    hold_continues();
    do_action('site_mcp_updates_nightly', time());
    release_continues();
    chmod($dir, 0755);

    $run = tool('updates_status')['last_run'];
    assert_same('failed', $run['status']);
    assert_same(['failed', 'skipped', 'skipped', 'skipped', 'done'], array_column($run['steps'], 'status'), 'The list is never made, but the run is still reported');
    assert_same([], $run['items']);
    assert_contains('nothing was updated', $run['message']);
    assert_same('error', array_slice(run_log(), -1)[0]['status']);
});

test('a dry run records a baseline of the key pages and reports what the layout check would flag', function () {
    publish_plugin('fixture-shortcode', '1.0', "add_shortcode('fixture_signup', fn () => '<p>Join our newsletter.</p>');");
    install_plugin('fixture-shortcode', '1.0');
    publish_plugin('fixture-shortcode', '1.1', "add_shortcode('fixture_signup', fn () => '<p>Join our newsletter.</p>');");
    $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Newsletter', 'post_content' => '<!-- wp:shortcode -->[fixture_signup id=3]<!-- /wp:shortcode -->']);
    $page = wp_make_link_relative(get_permalink($id));
    hold_continues();
    add_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    do_action('site_mcp_updates_nightly', time());
    for ($i = 0; $i < 40 && array_column(tool('updates_status')['last_run']['steps'], 'status', 'step')['fingerprint'] !== 'done'; $i++) {
        do_action('site_mcp_updates_work');
    }

    $run = tool('updates_status')['last_run'];
    assert_same(['backup', 'plan', 'fingerprint', 'items', 'report'], array_column($run['steps'], 'step'), 'The pages are fingerprinted before any item');
    assert_same(['done', 'done', 'done', 'pending', 'pending'], array_column($run['steps'], 'status'));
    $baseline = $run['fingerprint'];
    assert_same(array_keys(Site_MCP_Fingerprint::pages()), array_keys($baseline['pages']), 'Every key page is in the baseline');
    assert_same('checked after every change', $baseline['pages']['/']['why'], 'Each page says why it is a key page');
    assert_same(200, $baseline['pages'][$page]['status']);
    assert_same([], $baseline['pages'][$page]['unrendered']);
    assert_true(isset($baseline['taken']), 'The baseline says when it was taken');

    // Something on the site breaks while the run goes on: the dry run says what the check would flag.
    deactivate_plugins('fixture-shortcode/fixture-shortcode.php');
    for ($i = 0; $i < 20 && tool('updates_status')['last_run']['status'] === 'running'; $i++) {
        do_action('site_mcp_updates_work');
    }
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    release_continues();

    $run = tool('updates_status')['last_run'];
    assert_same('done', $run['status']);
    $items = array_column($run['items'], null, 'item');
    $item = $items['fixture-shortcode/fixture-shortcode.php'];
    assert_same('would_update', $item['status'], 'Nothing is rolled back in a dry run');
    assert_same(["$page unrendered"], array_map(fn ($d) => "{$d['page']} {$d['signal']}", $item['check']));
    assert_same(['[fixture_signup id=3]'], $item['check'][0]['after']);
    assert_contains('The layout check would flag', $item['message']);
    assert_contains('[fixture_signup id=3]', $item['message']);
    assert_contains('layout check would have flagged', $run['message']);
    assert_contains($item['message'], array_column(run_log(), 'message'));
});
