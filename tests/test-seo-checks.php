<?php
/**
 * The SEO checks on Site Check, with no SEO plugin (Site MCP prints the tags). Each test plants a
 * problem on the test site, runs the SEO section with audit_run, and looks for the finding.
 */

/** The finding with this id in an SEO report, or null. */
function seo_finding($report, $id)
{
    foreach ($report['findings'] as $f) {
        if ($f['id'] === $id) {
            return $f;
        }
    }
    return null;
}

function seo_must_find($report, $id)
{
    $f = seo_finding($report, $id);
    if (!$f) {
        fail("No $id finding. Found: " . implode(', ', array_column($report['findings'], 'id')) . '. Passed: ' . implode(', ', $report['passed']) . '. Could not check: ' . implode(', ', array_column($report['could_not_check'], 'title')));
    }
    return $f;
}

function seo_labels($finding)
{
    return array_column($finding['items'], 'label');
}

test('a site that asks search engines not to index it is critical, and the fix lets them in again', function () {
    update_option('blog_public', '0');
    $report = tool('audit_run', ['section' => 'seo']);
    $finding = seo_must_find($report, 'search_engines_blocked');
    assert_same('critical', $finding['severity']);
    assert_same('allow_search_engines', $finding['fix'] ?? null);

    $response = admin_post('site_mcp_audit_fix', ['fix' => 'allow_search_engines', 'tab' => 'seo']);
    assert_same(302, $response['status']);
    wp_cache_flush();
    assert_same('1', get_option('blog_public'));
    assert_true(!seo_finding(tool('audit_get', ['section' => 'seo']), 'search_engines_blocked'), 'The fix re-ran the checks and the finding went');
});

load_everywhere(__DIR__ . '/fixtures/seo-checks.php');

/** Deletes every page, so the next ones made fit in the sample of five pages the checks read. */
function seo_no_pages()
{
    foreach (get_posts(['post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1]) as $old) {
        wp_delete_post($old->ID, true);
    }
}

function seo_page($title, $content = '', array $extra = [])
{
    return wp_insert_post($extra + ['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $title, 'post_content' => $content]);
}

test('important pages marked noindex, by a meta tag or a header, are critical', function () {
    $about = seo_page('About us', 'Who we are.');
    $shop = seo_page('Visit the shop', 'Where we are.');
    update_post_meta($about, '_test_noindex', '1');
    update_post_meta($shop, '_test_x_robots', '1');

    $finding = seo_must_find(tool('audit_run', ['section' => 'seo']), 'noindex_pages');
    assert_same('critical', $finding['severity']);
    assert_same(['About us', 'Visit the shop'], seo_labels($finding));
    assert_same($about, $finding['items'][0]['post_id'], 'Items carry the post ID, for seo_meta_update');
    assert_contains('post.php?post=' . $about, $finding['items'][0]['edit']);

    delete_post_meta($about, '_test_noindex');
    delete_post_meta($shop, '_test_x_robots');
    assert_true(!seo_finding(tool('audit_run', ['section' => 'seo']), 'noindex_pages'), 'Indexable again');
});

test('WordPress\'s own sitemap, listed in robots.txt, passes', function () {
    $report = tool('audit_run', ['section' => 'seo']);
    assert_true(!seo_finding($report, 'sitemap_missing'), 'wp-sitemap.xml is there');
    assert_true(!seo_finding($report, 'sitemap_not_in_robots'), 'robots.txt lists it');
    assert_contains('A sitemap for search engines', $report['passed']);
});

test('a missing sitemap is critical', function () {
    update_option('test_no_sitemap', '1');
    $finding = seo_must_find(tool('audit_run', ['section' => 'seo']), 'sitemap_missing');
    assert_same('critical', $finding['severity']);
    delete_option('test_no_sitemap');
});

test('a sitemap robots.txt doesn\'t mention is a warning', function () {
    update_option('test_robots_without_sitemap', '1');
    $report = tool('audit_run', ['section' => 'seo']);
    assert_true(!seo_finding($report, 'sitemap_missing'), 'The sitemap is still there');
    $finding = seo_must_find($report, 'sitemap_not_in_robots');
    assert_same('warning', $finding['severity']);
    assert_contains(home_url('/wp-sitemap.xml'), $finding['explanation']);
    delete_option('test_robots_without_sitemap');
});

test('missing, duplicate, doubled and wrongly sized titles are listed page by page', function () {
    seo_no_pages();
    $none = seo_page('No title here', str_repeat('Words about yarn. ', 20));
    update_post_meta($none, '_test_no_title', '1');
    $a = seo_page('Dyeing', str_repeat('Words about dye. ', 20));
    $b = seo_page('Dyeing again', str_repeat('More words about dye. ', 20));
    $long = seo_page('Long', str_repeat('Long words. ', 20));
    $doubled = seo_page('Doubled', str_repeat('Doubled words. ', 20));
    update_post_meta($doubled, '_test_second_tags', '1');
    tool('seo_meta_update', ['posts' => [
        ['id' => $a, 'title' => 'Hand-dyed yarn workshops'],
        ['id' => $b, 'title' => 'Hand-dyed yarn workshops'],
        ['id' => $long, 'title' => 'An extremely long page title that goes on and on about hand-dyed yarn and much more'],
    ]]);

    $report = tool('audit_run', ['section' => 'seo']);
    assert_same(['No title here'], seo_labels(seo_must_find($report, 'missing_titles')));
    $dupes = seo_must_find($report, 'duplicate_titles');
    assert_same(['Dyeing: “Hand-dyed yarn workshops”', 'Dyeing again: “Hand-dyed yarn workshops”'], seo_labels($dupes));
    assert_same([$a, $b], array_column($dupes['items'], 'post_id'));
    assert_same(['Long: 83 characters'], seo_labels(seo_must_find($report, 'title_length')));
    assert_same(['Doubled'], seo_labels(seo_must_find($report, 'duplicate_title_tags')));
    assert_contains('seo_meta_update', seo_must_find($report, 'duplicate_titles')['explanation']);
});

test('missing, duplicate, doubled and wrongly sized meta descriptions are listed page by page', function () {
    seo_no_pages();
    update_option('blogdescription', 'Hand-dyed yarn from the hills, dyed in small batches by hand.');
    $empty = seo_page('Empty page', '');
    $short = seo_page('Short page', 'Who we are.');
    $a = seo_page('Colours', str_repeat('Colour words. ', 20));
    $b = seo_page('Colours too', str_repeat('Colour words. ', 20));
    $doubled = seo_page('Doubled', str_repeat('Doubled words. ', 20));
    update_post_meta($doubled, '_test_second_tags', '1');
    tool('seo_meta_update', ['posts' => [
        ['id' => $a, 'description' => 'Every colour we dye, with photos of each skein in daylight.'],
        ['id' => $b, 'description' => 'Every colour we dye, with photos of each skein in daylight.'],
    ]]);

    $report = tool('audit_run', ['section' => 'seo']);
    assert_same(['Empty page'], seo_labels(seo_must_find($report, 'missing_meta_descriptions')));
    assert_same(['Colours: “Every colour we dye, with photos of each skein in daylight.”', 'Colours too: “Every colour we dye, with photos of each skein in daylight.”'], seo_labels(seo_must_find($report, 'duplicate_meta_descriptions')));
    assert_same(['Short page: 11 characters'], seo_labels(seo_must_find($report, 'meta_description_length')));
    assert_same(['Doubled'], seo_labels(seo_must_find($report, 'duplicate_description_tags')));
});

function seo_words($n)
{
    return '<!-- wp:paragraph --><p>' . trim(str_repeat('yarn ', $n)) . '</p><!-- /wp:paragraph -->';
}

test('pages with no H1 or more than one are listed', function () {
    seo_no_pages();
    $none = seo_page('No heading', seo_words(200));
    update_post_meta($none, '_test_no_h1', '1');
    $two = seo_page('Two headings', '<!-- wp:heading {"level":1} --><h1 class="wp-block-heading">Another big heading</h1><!-- /wp:heading -->' . seo_words(200));
    seo_page('One heading', seo_words(200));

    $report = tool('audit_run', ['section' => 'seo']);
    $missing = seo_labels(seo_must_find($report, 'no_h1'));
    assert_contains('No heading', $missing);
    assert_true(!in_array('One heading', $missing), 'The page template gives each page one H1');
    assert_same(['Two headings: 2 H1 headings'], seo_labels(seo_must_find($report, 'multiple_h1')));
});

test('images without alt text are listed with their page', function () {
    seo_no_pages();
    seo_page('Gallery', '<!-- wp:html --><img src="/wp-content/uploads/skein-blue.jpg"><img src="/wp-content/uploads/skein-red.jpg" alt=""><img src="/wp-content/uploads/skein-green.jpg" alt="A green skein"><img src="/wp-content/uploads/divider.png" alt="" aria-hidden="true"><!-- /wp:html -->' . seo_words(200));
    seo_page('Described', '<!-- wp:html --><img src="/wp-content/uploads/skein.jpg" alt="A skein"><!-- /wp:html -->' . seo_words(200));

    $finding = seo_must_find(tool('audit_run', ['section' => 'seo']), 'images_without_alt');
    assert_same(['Gallery: 2 images (skein-blue.jpg, skein-red.jpg)'], seo_labels($finding));
});

test('thin pages are a suggestion, with their word count', function () {
    seo_no_pages();
    seo_page('Hardly anything', seo_words(30));
    seo_page('Plenty', seo_words(400));

    $finding = seo_must_find(tool('audit_run', ['section' => 'seo']), 'thin_pages');
    assert_same('info', $finding['severity']);
    $labels = seo_labels($finding);
    assert_true((bool) preg_grep('/^Hardly anything: \d+ words$/', $labels), 'Hardly anything is thin: ' . wp_json_encode($labels));
    assert_true(!preg_grep('/^Plenty/', $labels), 'Plenty is not');
});

test('pages without a canonical link, or with two, are listed', function () {
    seo_no_pages();
    $none = seo_page('No canonical', seo_words(200));
    update_post_meta($none, '_test_no_canonical', '1');
    $two = seo_page('Two canonicals', seo_words(200));
    update_post_meta($two, '_test_second_canonical', '1');
    seo_page('Fine', seo_words(200));

    $report = tool('audit_run', ['section' => 'seo']);
    assert_same(['No canonical'], seo_labels(seo_must_find($report, 'missing_canonical')));
    assert_same(['Two canonicals: 2 canonical links'], seo_labels(seo_must_find($report, 'duplicate_canonical')));
});

test('pages with no Open Graph image are listed, and a featured image fixes it', function () {
    require_once __DIR__ . '/lib/seo.php';
    seo_no_pages();
    $bare = seo_page('No picture', seo_words(200));
    $pictured = seo_page('Pictured', seo_words(200));
    set_post_thumbnail($pictured, seo_image());

    $labels = seo_labels(seo_must_find(tool('audit_run', ['section' => 'seo']), 'missing_og_image'));
    assert_contains('No picture', $labels);
    assert_true(!in_array('Pictured', $labels), 'The featured image is shared');

    update_option('site_icon', seo_image('icon.png')); // Site MCP falls back to the site icon.
    assert_true(!seo_finding(tool('audit_run', ['section' => 'seo']), 'missing_og_image'), 'Every page has a share image now');
});

test('missing, wrong and broken schema is listed for each kind of page', function () {
    seo_no_pages();
    foreach (get_posts(['numberposts' => -1]) as $old) {
        wp_delete_post($old->ID, true);
    }
    $page = seo_page('No schema', seo_words(200));
    update_post_meta($page, '_test_schema', 'none');
    $post = wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Only a WebPage', 'post_content' => seo_words(400)]);
    update_post_meta($post, '_test_schema', 'webpage');
    seo_page('Broken schema', '<!-- wp:html --><script type="application/ld+json">{"@type": "FAQPage",</script><!-- /wp:html -->' . seo_words(200));
    seo_page('Fine', seo_words(200));
    wp_insert_post(['post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'A proper article', 'post_content' => seo_words(400)]);

    $report = tool('audit_run', ['section' => 'seo']);
    assert_same(['No schema: no structured data', 'Only a WebPage: no Article (it has WebPage)'], seo_labels(seo_must_find($report, 'schema_missing')));
    assert_same(['Broken schema: 1 block that doesn\'t parse'], seo_labels(seo_must_find($report, 'schema_invalid')));
});

/**
 * Runs the SEO checks as if the site lived at https://shop.example.test, with the web server's answers
 * for the other addresses ("url" => [status, location]) given by $answers. The test site can't be
 * reached at another host name, so these requests are answered here instead of over the network.
 */
function seo_with_addresses(array $answers)
{
    $home = fn () => 'https://shop.example.test';
    $answer = function ($pre, $args, $url) use ($answers) {
        $url = remove_query_arg('site_mcp_nocache', $url);
        if (!isset($answers[$url])) {
            return $pre;
        }
        [$status, $location] = $answers[$url] + [1 => null];
        return ['headers' => $location ? ['location' => $location] : [], 'body' => $status === 200 ? '<html><body>The shop</body></html>' : '', 'response' => ['code' => $status, 'message' => ''], 'cookies' => [], 'filename' => null];
    };
    add_filter('pre_option_home', $home);
    add_filter('pre_http_request', $answer, 20, 3); // After the harness's own filter, which turns outside hosts away.
    try {
        return tool('audit_run', ['section' => 'seo']);
    } finally {
        remove_filter('pre_option_home', $home);
        remove_filter('pre_http_request', $answer, 20);
    }
}

test('addresses that show the site instead of redirecting permanently to the main one are listed', function () {
    $report = seo_with_addresses([
        'http://shop.example.test/'      => [200],
        'https://www.shop.example.test/' => [302, 'https://shop.example.test/'],
    ]);
    $finding = seo_must_find($report, 'redirects');
    assert_same([
        'http://shop.example.test/ shows the site instead of redirecting to https://shop.example.test/',
        'https://www.shop.example.test/ redirects to https://shop.example.test/ with a temporary (302) redirect instead of a permanent one',
    ], seo_labels($finding));

    $report = seo_with_addresses([
        'http://shop.example.test/'      => [200],
        'https://www.shop.example.test/' => [301, 'http://www.shop.example.test/'],
        'http://www.shop.example.test/'  => [301, 'http://shop.example.test/'],
    ]);
    assert_same([
        'http://shop.example.test/ shows the site instead of redirecting to https://shop.example.test/',
        'https://www.shop.example.test/ ends up at http://shop.example.test/ instead of https://shop.example.test/',
    ], seo_labels(seo_must_find($report, 'redirects')));

    $report = seo_with_addresses([
        'http://shop.example.test/'      => [301, 'https://shop.example.test/'],
        'https://www.shop.example.test/' => [308, 'https://shop.example.test/'],
    ]);
    assert_true(!seo_finding($report, 'redirects'), 'Both redirect permanently to the main address');
    assert_contains('One address for the site (HTTPS and www)', $report['passed']);
});

test('only a sample of pages is read, so the checks fit a shared host\'s time limit', function () {
    seo_no_pages();
    for ($i = 1; $i <= 8; $i++) {
        seo_page("Thin page $i", seo_words(10));
    }
    $labels = seo_labels(seo_must_find(tool('audit_run', ['section' => 'seo']), 'thin_pages'));
    assert_same(5, count(preg_grep('/^Thin page \d/', $labels)), 'Five pages, in menu order: ' . wp_json_encode($labels));
});

test('the SEO tab shows the score, the findings with links to the pages, and the Fix button', function () {
    update_option('blog_public', '0');
    $none = seo_page('Missing heading', seo_words(200));
    update_post_meta($none, '_test_no_h1', '1');
    tool('audit_run', ['section' => 'seo']);

    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=seo');
    assert_same(200, $page['status']);
    assert_contains('aria-current="page">SEO</a>', $page['body']);
    assert_contains('id="smcpc-search_engines_blocked"', $page['body']);
    assert_contains('Let search engines index the site', $page['body'], 'The fix is offered as a button');
    assert_contains('id="smcpc-no_h1"', $page['body']);
    assert_contains(esc_url(get_edit_post_link($none, 'raw')), $page['body'], 'The page links to its editor');

    $overview = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check');
    assert_contains('tab=seo', $overview['body'], 'Overview has an SEO tile');
    assert_contains('The site asks search engines not to show it', $overview['body'], 'The critical finding is in "Fix these first"');
    update_option('blog_public', '1');
});
