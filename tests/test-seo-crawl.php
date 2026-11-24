<?php
/**
 * The SEO checks that read the whole site rather than a sample: broken internal links and slow
 * pages (from a crawl spread across WP-Cron runs and hub wake-ups), and the 404s visitors hit most
 * (from analytics). Each test plants something, lets the crawl finish, and runs audit_run.
 */

load_everywhere(__DIR__ . '/fixtures/seo-crawl.php');

function crawl_finding($report, $id)
{
    foreach ($report['findings'] as $f) {
        if ($f['id'] === $id) {
            return $f;
        }
    }
    return null;
}

function crawl_must_find($report, $id)
{
    $f = crawl_finding($report, $id);
    if (!$f) {
        fail("No $id finding. Found: " . implode(', ', array_column($report['findings'], 'id')) . '. Passed: ' . implode(', ', $report['passed']) . '. Could not check: ' . wp_json_encode($report['could_not_check']));
    }
    return $f;
}

/** Why a check is under "Couldn't check", or null if it isn't. */
function crawl_reason($report, $title)
{
    foreach ($report['could_not_check'] as $c) {
        if ($c['title'] === $title) {
            return $c['reason'];
        }
    }
    return null;
}

/** Runs the crawl's scheduled event until it has nothing left to do (as WP-Cron would, hour after hour). Returns the URLs it requested. */
function crawl_to_the_end($times = 30)
{
    $requested = [];
    $record = function ($pre, $args, $url) use (&$requested) {
        $requested[] = $url;
        return $pre;
    };
    add_filter('pre_http_request', $record, 1, 3);
    for ($i = 0; $i < $times; $i++) {
        run_cron('site_mcp_seo_crawl');
    }
    remove_filter('pre_http_request', $record, 1);
    return $requested;
}

function crawl_page($title, $content, array $extra = [])
{
    return wp_insert_post($extra + ['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content]);
}

test('a broken internal link is listed with the page that has it, once the crawl has been round the site', function () {
    $links = crawl_page('Our yarn shops', '<p>See <a href="' . home_url('/sample-page/') . '">the sample</a>, <a href="/missing-page/">our old shop</a> and <a href="' . home_url('/wp-content/uploads/price-list.pdf') . '">the price list</a>. Also <a href="https://example.com/gone/">elsewhere</a>.</p>');

    $report = tool('audit_run', ['section' => 'seo']);
    $reason = crawl_reason($report, 'Links between pages work');
    assert_true($reason !== null, 'Until the crawl has finished, the check can\'t say: ' . wp_json_encode($report['could_not_check']));
    assert_contains('being checked', $reason);

    crawl_to_the_end();
    $report = tool('audit_run', ['section' => 'seo']);
    $finding = crawl_must_find($report, 'broken_links');
    assert_same('warning', $finding['severity']);
    $item = null;
    foreach ($finding['items'] as $candidate) {
        if (($candidate['post_id'] ?? 0) === $links) {
            $item = $candidate;
        }
    }
    assert_true($item !== null, 'The page with the broken links is listed: ' . wp_json_encode($finding['items']));
    assert_contains('Our yarn shops', $item['label']);
    assert_contains('/missing-page/', $item['label']);
    assert_contains('/wp-content/uploads/price-list.pdf', $item['label'], 'Links to files are checked too');
    assert_contains('our old shop', $item['label'], 'With the link text, to find it on the page');
    assert_true(!str_contains($item['label'], 'sample'), 'Not the link that works');
    assert_true(!str_contains(wp_json_encode($finding), 'example.com'), 'Links to other sites aren\'t checked');
    assert_same(get_permalink($links), $item['url']);
    assert_contains('post.php?post=' . $links, $item['edit']);
});

/** $n visits by different visitors to a missing page, as the analytics script on the 404 page sends them. */
function crawl_404_visits($path, $n)
{
    static $visitor = 0;
    for ($i = 0; $i < $n; $i++) {
        $visitor++;
        $response = http('POST', 'wp-json/site-mcp/v1/hit', ['headers' => ['User-Agent' => "Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) Safari/605.1.15 Visitor/$visitor", 'Content-Type' => 'text/plain'], 'body' => wp_json_encode(['p' => $path, 'r' => '', 'w' => 1280, 'n' => 1])]);
        assert_same(204, $response['status']);
    }
}

test('the missing pages visitors hit most are listed, most visited first, each with a page to redirect it to', function () {
    $merino = crawl_page('Hand-dyed merino yarn', 'Soft and warm.');
    crawl_404_visits('/merino-yarn-hand-dyed/', 3);
    crawl_404_visits('/no-such-thing-at-all/', 4);
    crawl_404_visits('/typo/', 1);

    $finding = crawl_must_find(tool('audit_run', ['section' => 'seo']), 'top_404s');
    assert_same('warning', $finding['severity']);
    $labels = array_column($finding['items'], 'label');
    assert_same(2, count($labels), 'A missing page visited only once is left out: ' . wp_json_encode($labels));
    assert_contains('/no-such-thing-at-all/', $labels[0]);
    assert_contains('4 visits', $labels[0]);
    assert_contains('no close match', $labels[0]);
    assert_contains('/merino-yarn-hand-dyed/', $labels[1]);
    assert_contains('3 visits', $labels[1]);
    assert_contains('redirect to /hand-dyed-merino-yarn/ (Hand-dyed merino yarn)', $labels[1]);
    assert_same(get_permalink($merino), $finding['items'][1]['url'], 'The item links to the suggested page');

    // The owner makes a page at the missing address: it isn't missing any more.
    crawl_page('No such thing at all', 'Here now.');
    $finding = crawl_must_find(tool('audit_run', ['section' => 'seo']), 'top_404s');
    assert_same(1, count($finding['items']));
    assert_contains('/merino-yarn-hand-dyed/', $finding['items'][0]['label']);
});

test('a missing page that has been redirected since drops off the list once the crawl has seen the redirect', function () {
    update_option('test_redirects', ['/merino-yarn-hand-dyed/' => '/hand-dyed-merino-yarn/']);
    $finding = crawl_must_find(tool('audit_run', ['section' => 'seo']), 'top_404s');
    assert_contains('/merino-yarn-hand-dyed/', $finding['items'][0]['label'] ?? '', 'Still listed until the crawl has looked');

    crawl_to_the_end();
    assert_true(!crawl_finding(tool('audit_run', ['section' => 'seo']), 'top_404s'), 'It redirects now, so visitors find the page');
});

test('pages slow to start loading, and pages made heavy by their images, are flagged', function () {
    $slow = crawl_page('Slow page', 'Takes its time.');
    update_post_meta($slow, '_test_slow', '1');
    $uploads = wp_upload_dir();
    file_put_contents($uploads['basedir'] . '/huge-photo.jpg', random_bytes(3500000));
    $heavy = crawl_page('Heavy page', '<figure><img src="' . $uploads['baseurl'] . '/huge-photo.jpg" alt="A big photo"></figure>');

    tool('audit_run', ['section' => 'seo']); // Starts a crawl, unless one is waiting to begin already.
    crawl_to_the_end();
    $report = tool('audit_run', ['section' => 'seo']);

    $finding = crawl_must_find($report, 'slow_pages');
    assert_same('warning', $finding['severity']);
    assert_same([$slow], array_column($finding['items'], 'post_id'), 'Only the slow page: ' . wp_json_encode($finding['items']));
    assert_contains('Slow page: first byte after 1.', $finding['items'][0]['label']);

    $finding = crawl_must_find($report, 'heavy_pages');
    assert_same([$heavy], array_column($finding['items'], 'post_id'), 'Only the heavy page: ' . wp_json_encode($finding['items']));
    assert_contains('Heavy page: 3.', $finding['items'][0]['label'], 'The page and its images');
    assert_contains('huge-photo.jpg 3.5 MB', $finding['items'][0]['label'], 'Names the biggest images');
});

test('the crawl does a few addresses each time, picks up where it stopped, and stops at its limit', function () {
    foreach (get_posts(['post_type' => 'page', 'meta_key' => '_test_slow', 'numberposts' => -1]) as $slow) {
        delete_post_meta($slow->ID, '_test_slow'); // A slow page is timed twice.
    }
    $limits = fn ($limits) => ['urls' => 8, 'per_tick' => 3] + $limits;
    add_filter('site_mcp_seo_crawl_limits', $limits);
    tool('audit_run', ['section' => 'seo']);

    $all = [];
    for ($turn = 0; $turn < 10; $turn++) {
        $requested = crawl_to_the_end(1);
        assert_true(count($requested) <= 3, "At most 3 addresses in one turn, not " . count($requested) . ': ' . wp_json_encode($requested));
        $all = array_merge($all, $requested);
    }
    remove_filter('site_mcp_seo_crawl_limits', $limits);

    assert_same(array_values(array_unique($all)), $all, 'Each address once: each turn carries on from the last');
    // robots.txt (to find the sitemap) and the missing page visitors hit, besides the 8 addresses of the crawl itself.
    assert_true(count($all) <= 10, 'No more than the limit: ' . count($all) . ' ' . wp_json_encode($all));
    assert_same([], crawl_to_the_end(3), 'Finished: nothing more until the next crawl is due');
});

test('the crawl waits while the nightly update run is going, and carries on once it is over', function () {
    hold_continues();
    add_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    do_action('site_mcp_updates_nightly', time());
    assert_same('running', tool('updates_status')['last_run']['status']);
    tool('audit_run', ['section' => 'seo']); // A new crawl, waiting for its turn.

    assert_same([], crawl_to_the_end(3), 'Nothing fetched while the update run is going');

    for ($i = 0; $i < 60 && tool('updates_status')['last_run']['status'] === 'running'; $i++) {
        do_action('site_mcp_updates_work');
    }
    remove_filter('site_mcp_updates_chunk_seconds', '__return_zero');
    release_continues();
    assert_same('done', tool('updates_status')['last_run']['status']);
    assert_true(count(crawl_to_the_end(1)) > 0, 'Then it carries on');
});

test('the hub\'s wake-ups carry the crawl on', function () {
    crawl_to_the_end(); // Finish the crawl from before.
    run_cron('site_mcp_hub_sync');
    $id = hub_admin('GET', '/v1/admin/fleet')[0]['id'];
    hub_admin('POST', "/v1/admin/fleet/$id/approve", ['approved' => true]);
    $page = crawl_page('Newly linked', '<p><a href="/a-page-that-never-was/">gone</a></p>');
    tool('audit_run', ['section' => 'seo']); // Starts a crawl, which will find the new page.

    // The update run just finished, so the nightly audits go first, a section at each wake-up; then the crawl, 20 addresses at a time.
    $crawling = 0;
    for ($wake = 0; $wake < 10 && $crawling < 3; $wake++) {
        delete_option('site_mcp_tick'); // As if the last one was a while ago.
        $reply = hub_admin('POST', "/v1/admin/fleet/$id/wake")['reply'];
        assert_same(true, $reply['ran']);
        $crawling += $reply['running'] ? 0 : 1;
    }
    assert_same(3, $crawling, 'The nightly audits finished, and the crawl isn\'t a run of its own: the hub keeps its usual pace');

    $finding = crawl_must_find(tool('audit_run', ['section' => 'seo']), 'broken_links');
    assert_contains($page, array_column($finding['items'], 'post_id'), 'Found by the crawl the wake-up carried: ' . wp_json_encode($finding['items']));
});
