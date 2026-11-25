<?php
/*
 * The security checks on the site's files: WordPress's own files against
 * WordPress.org's checksums (answered by the fake update source from the
 * untouched copy the test site was made from), and backups, .git folders and
 * folder listings that can be downloaded from the web.
 */

function security_finding($report, $id)
{
    foreach ($report['findings'] as $f) {
        if ($f['id'] === $id) {
            return $f;
        }
    }
    return null;
}

function security_run()
{
    return tool('audit_run', ['section' => 'security']);
}

test("when WordPress.org can't be reached the core files check says it couldn't check", function () {
    $offline = fn ($pre, $args, $url) => str_contains($url, 'api.wordpress.org/core/checksums') ? new WP_Error('http_request_failed', 'cURL error 6: Could not resolve host') : $pre;
    add_filter('pre_http_request', $offline, 20, 3);
    $report = security_run();
    remove_filter('pre_http_request', $offline, 20);
    $reasons = array_column($report['could_not_check'], 'reason', 'title');
    assert_contains('WordPress.org', (string) ($reasons['WordPress core files'] ?? ''));
    assert_true(!in_array('WordPress core files', $report['passed'], true));
});

test('on a fresh site WordPress\'s files match WordPress.org\'s checksums', function () {
    $report = security_run();
    assert_contains('WordPress core files', $report['passed']);
    assert_true(!array_filter($report['findings'], fn ($f) => str_starts_with($f['id'], 'core_files')), 'Nothing is changed, missing or added');
});

test('a changed core file is a critical finding, a missing one and an added PHP file are warnings', function () {
    $rss = ABSPATH . 'wp-includes/rss.php'; // Deprecated: nothing loads it.
    file_put_contents($rss, file_get_contents($rss) . "\n// planted\n");
    unlink(ABSPATH . 'wp-includes/atomlib.php');
    file_put_contents(ABSPATH . 'wp-includes/class-wp-cache-helper.php', "<?php // planted\n");
    unlink(ABSPATH . 'readme.html'); // Often deleted on purpose; not a finding.

    $report = security_run();
    $changed = security_finding($report, 'core_files_changed');
    assert_true($changed !== null, 'The changed file is found');
    assert_same('critical', $changed['severity']);
    assert_same('A WordPress core file has been changed', $changed['title']);
    assert_same(['wp-includes/rss.php'], array_column($changed['items'], 'label'));

    $missing = security_finding($report, 'core_files_missing');
    assert_same('warning', $missing['severity']);
    assert_same(['wp-includes/atomlib.php'], array_column($missing['items'], 'label'));

    $extra = security_finding($report, 'core_files_extra');
    assert_same('warning', $extra['severity']);
    assert_same(['wp-includes/class-wp-cache-helper.php'], array_column($extra['items'], 'label'));
});

test('once fetched, a version\'s checksums are kept, so later runs need no WordPress.org', function () {
    $calls = 0;
    $count = function ($pre, $args, $url) use (&$calls) {
        if (str_contains($url, 'api.wordpress.org/core/checksums')) {
            $calls++;
            return new WP_Error('http_request_failed', 'offline');
        }
        return $pre;
    };
    add_filter('pre_http_request', $count, 20, 3);
    $report = security_run();
    remove_filter('pre_http_request', $count, 20);
    assert_same(0, $calls, 'The checksums of a WordPress version never change, so they are asked for once');
    assert_true(security_finding($report, 'core_files_changed') !== null);
});

test('a backup, a copy of wp-config.php and a log that anyone can download are found', function () {
    $report = security_run();
    assert_contains('Backups and logs are private', $report['passed'], 'Nothing to download on a fresh site');

    file_put_contents(ABSPATH . 'site-backup.zip', "PK\x03\x04 a planted backup");
    file_put_contents(ABSPATH . 'wp-config.php.bak', "<?php define('DB_PASSWORD', 'secret');");
    file_put_contents(WP_CONTENT_DIR . '/debug.log', "[24-Nov-2026] PHP Notice: planted\n");
    file_put_contents(ABSPATH . 'wp-config-old.php', '<?php // Runs instead of downloading, so it is no leak.');

    $report = security_run();
    $backups = security_finding($report, 'exposed_backups');
    assert_true($backups !== null, 'The backups are found');
    assert_same('critical', $backups['severity']);
    assert_same('2 backups of the site can be downloaded by anyone', $backups['title']);
    assert_same(['/site-backup.zip', '/wp-config.php.bak'], array_column($backups['items'], 'label'));
    assert_same(home_url('/site-backup.zip'), $backups['items'][0]['url']);

    $logs = security_finding($report, 'exposed_logs');
    assert_same('warning', $logs['severity']);
    assert_same(['/wp-content/debug.log'], array_column($logs['items'], 'label'));
});

test('a backup the server refuses to send is not a finding', function () {
    $refuse = fn ($pre, $args, $url) => str_ends_with($url, '/site-backup.zip') ? ['headers' => [], 'body' => 'Forbidden', 'response' => ['code' => 403, 'message' => 'Forbidden'], 'cookies' => [], 'filename' => null] : $pre;
    add_filter('pre_http_request', $refuse, 5, 3);
    $report = security_run();
    remove_filter('pre_http_request', $refuse, 5);
    assert_same(['/wp-config.php.bak'], array_column(security_finding($report, 'exposed_backups')['items'], 'label'));
    assert_same('A backup of the site can be downloaded by anyone', security_finding($report, 'exposed_backups')['title']);
});

test('a .git folder that can be downloaded is found, in the site\'s folder or a theme\'s', function () {
    $report = security_run();
    assert_contains('No .git folders on the web', $report['passed']);

    wp_mkdir_p(ABSPATH . '.git');
    file_put_contents(ABSPATH . '.git/HEAD', "ref: refs/heads/main\n");
    $theme = get_stylesheet_directory();
    wp_mkdir_p("$theme/.git");
    file_put_contents("$theme/.git/HEAD", "ref: refs/heads/trunk\n");

    $git = security_finding(security_run(), 'exposed_git');
    assert_true($git !== null, 'The .git folders are found');
    assert_same('critical', $git['severity']);
    assert_same('2 .git folders can be downloaded by anyone', $git['title']);
    assert_same(['/.git', '/wp-content/themes/' . get_stylesheet() . '/.git'], array_column($git['items'], 'label'));
});

test('a folder that lists its files is found', function () {
    $report = security_run();
    assert_contains('Folders don\'t list their files', $report['passed']);

    $uploads = wp_upload_dir()['basedir'];
    wp_mkdir_p($uploads);
    // PHP's test server never lists folders, so this stands in for Apache's or nginx's listing.
    file_put_contents("$uploads/index.html", '<html><head><title>Index of /wp-content/uploads</title></head><body><h1>Index of /wp-content/uploads</h1><a href="2026/">2026/</a></body></html>');

    $listing = security_finding(security_run(), 'browsable_folders');
    assert_true($listing !== null, 'The listing is found');
    assert_same('warning', $listing['severity']);
    assert_same('A folder lists its files to anyone', $listing['title']);
    assert_same(['/wp-content/uploads/'], array_column($listing['items'], 'label'));
});
