<?php
/* The AI & LLMs section of Site Check: business and product schema, pages that need JavaScript, FAQ suggestions, /llms.txt, AI crawler rules and visits from AI assistants. */

function llm_report()
{
    return tool('audit_run', ['section' => 'llm']);
}

function llm_finding($report, $id)
{
    foreach ($report['findings'] as $finding) {
        if ($finding['id'] === $id) {
            return $finding;
        }
    }
    return null;
}

function llm_ids($report)
{
    return array_column($report['findings'], 'id');
}

test('an organisation without a logo, contact details or same-as links gets a finding naming them', function () {
    $finding = llm_finding(llm_report(), 'business_schema_incomplete');
    assert_true($finding !== null, 'The fresh site has a bare Organization node');
    assert_same('warning', $finding['severity']);
    assert_same('The business details for AI assistants are missing the logo, phone number or email and same-as links', $finding['title']);
    assert_same(['Logo (logo)', 'Phone number or email (telephone, email)', 'Same-as links (sameAs): the business\'s profiles on social networks and listing sites'], array_column($finding['items'], 'label'));
    assert_contains('business_details_update', $finding['explanation'], 'Says how Claude can fix it');
});

test('business_details_update sets the address, and a local business is then asked for its phone and opening hours', function () {
    $result = tool('business_details_update', ['address' => ['street' => '12 Mill Lane', 'locality' => 'Hebden Bridge', 'postal_code' => 'HX7 8AA', 'country' => 'GB']]);
    assert_same('LocalBusiness', $result['business']['type'], 'An address makes it a local business');
    assert_same('Hebden Bridge', $result['business']['address']['locality']);

    $finding = llm_finding(llm_report(), 'business_schema_incomplete');
    assert_same('The business details for AI assistants are missing the logo, phone number, opening hours and same-as links', $finding['title']);

    $last = Site_MCP_Log::recent(1)[0] ?? null;
    assert_same('business_details_update', $last['tool'] ?? null, 'Saving business details is in the activity log');
});

test('with every detail filled in, the business passes, and the home page schema carries them', function () {
    tool('business_details_update', [
        'logo'          => 'https://example.test/logo.png',
        'telephone'     => '+44 1422 555 0100',
        'opening_hours' => ['Mo-Fr 09:00-17:00', 'Sa 10:00-16:00'],
        'same_as'       => ['https://www.instagram.com/example', 'https://www.ravelry.com/designers/example'],
    ]);
    $report = llm_report();
    assert_true(!array_intersect(['business_schema_incomplete', 'business_schema_missing'], llm_ids($report)), 'No business finding: ' . wp_json_encode($report['findings']));
    assert_contains('Business details in the schema', $report['passed']);

    $node = Site_MCP_Ai_Check::business_node(Site_MCP_Seo::page(home_url('/'))['schema']);
    assert_same(['Mo-Fr 09:00-17:00', 'Sa 10:00-16:00'], $node['openingHours']);
    assert_same('+44 1422 555 0100', $node['telephone']);
});

test("an online shop isn't asked for opening hours", function () {
    tool('business_details_update', ['type' => 'OnlineStore', 'opening_hours' => []]);
    $report = llm_report();
    assert_true(!in_array('business_schema_incomplete', llm_ids($report)), wp_json_encode($report['findings']));
    tool('business_details_update', ['type' => '', 'opening_hours' => ['Mo-Fr 09:00-17:00', 'Sa 10:00-16:00']]);
});

test('business_details_update refuses bad values and saves nothing, and an empty value clears a detail', function () {
    $error = tool_error('business_details_update', ['telephone' => '01422 555 0199', 'email' => 'not an email', 'opening_hours' => ['weekdays 9 to 5'], 'same_as' => ['instagram']]);
    assert_contains('email', $error);
    assert_contains('weekdays 9 to 5', $error);
    assert_contains('instagram', $error);
    assert_contains('Nothing was saved', $error);
    assert_same('+44 1422 555 0100', Site_MCP_Seo::business()['telephone'], 'The good value in the same call wasn\'t saved either');

    $result = tool('business_details_update', ['same_as' => []]);
    assert_true(!isset($result['business']['same_as']), 'Same-as links cleared');
    assert_same('The business details for AI assistants are missing the same-as links', llm_finding(llm_report(), 'business_schema_incomplete')['title']);
});

test('business_details_update with no arguments shows the details without changing them, and is for administrators only', function () {
    $result = tool('business_details_update');
    assert_same('Nothing changed.', $result['message']);
    assert_same('12 Mill Lane', $result['business']['address']['street']);

    $editor = wp_insert_user(['user_login' => 'ed', 'user_pass' => wp_generate_password(), 'user_email' => 'ed@example.test', 'role' => 'editor']);
    $admin = get_current_user_id();
    wp_set_current_user($editor);
    try {
        tool_error('business_details_update', ['telephone' => '1']);
    } finally {
        wp_set_current_user($admin);
    }
});

test('a page whose text is written by JavaScript is flagged, and a short page with ordinary text is not', function () {
    $script = "<!-- wp:html -->\n<div id=\"app\"></div>\n<script>document.getElementById('app').innerHTML = '<p>' + 'We dye every skein by hand in small batches. '.repeat(20) + '</p>';</script>\n<!-- /wp:html -->";
    $js = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Our story', 'post_content' => $script]);
    $short = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Visit', 'post_content' => "<!-- wp:paragraph -->\n<p>Come and see us at the mill.</p>\n<!-- /wp:paragraph -->"]);
    assert_contains('document.getElementById', get_post($js)->post_content, 'The script was saved');

    $finding = llm_finding(llm_report(), 'content_needs_javascript');
    assert_true($finding !== null, 'The page built by JavaScript is flagged');
    assert_same('warning', $finding['severity']);
    assert_same([$js], array_column($finding['items'], 'post_id'), 'Only the JavaScript page is listed');
    assert_contains('Our story', $finding['items'][0]['label']);

    wp_update_post(['ID' => $js, 'post_content' => "<!-- wp:paragraph -->\n<p>" . str_repeat('We dye every skein by hand in small batches. ', 10) . "</p>\n<!-- /wp:paragraph -->"]);
    assert_true(!in_array('content_needs_javascript', llm_ids(llm_report())), 'Passes once the text is in the page');
});

test('products whose schema lacks a price, availability, image or description are listed with what each is missing', function () {
    load_everywhere(__DIR__ . '/fixtures/ai-llms-shop.php');
    $product = function ($title, array $schema) {
        $id = wp_insert_post(['post_type' => 'product', 'post_status' => 'publish', 'post_title' => $title]);
        update_post_meta($id, '_test_schema', wp_slash(['@type' => 'Product', 'name' => $title] + $schema));
        return $id;
    };
    $complete = $product('Merino DK', ['image' => 'https://example.test/dk.jpg', 'description' => 'Soft merino.', 'offers' => ['@type' => 'Offer', 'price' => '28.00', 'priceCurrency' => 'GBP', 'availability' => 'https://schema.org/InStock']]);
    $range = $product('Sock Set', ['image' => 'https://example.test/sock.jpg', 'description' => 'Mini skeins.', 'offers' => ['@type' => 'AggregateOffer', 'lowPrice' => '12.00', 'highPrice' => '30.00', 'priceCurrency' => 'GBP', 'offers' => [['@type' => 'Offer', 'availability' => 'https://schema.org/InStock']]]]);
    $bare = $product('Mohair Lace', ['offers' => ['@type' => 'Offer', 'price' => '18.00']]);
    delete_option('rewrite_rules'); // The site rebuilds them with the product post type.

    $finding = llm_finding(llm_report(), 'product_schema_incomplete');
    assert_true($finding !== null, 'The bare product is flagged');
    assert_same('A product is missing details AI assistants use to recommend it', $finding['title']);
    assert_same(['Mohair Lace: no image, description, currency or availability'], array_column($finding['items'], 'label'), 'Only the incomplete product, with what it lacks');
    assert_same(get_permalink($bare), $finding['items'][0]['url']);
    assert_contains('post.php?post=' . $bare, $finding['items'][0]['edit']);

    update_post_meta($bare, '_test_schema', wp_slash(['@type' => 'Product', 'name' => 'Mohair Lace', 'image' => 'https://example.test/m.jpg', 'description' => 'Fine.', 'offers' => [['@type' => 'Offer', 'price' => '18.00', 'priceCurrency' => 'GBP', 'availability' => 'https://schema.org/OutOfStock']]]));
    $report = llm_report();
    assert_true(!in_array('product_schema_incomplete', llm_ids($report)), 'All three products are complete now');
    assert_contains('Product details in the schema', $report['passed']);
});

test('/llms.txt with no intro and no tagline has no summary; with only the tagline it suggests writing an intro', function () {
    update_option('blogdescription', '');
    $finding = llm_finding(llm_report(), 'llms_txt_no_summary');
    assert_true($finding !== null, 'No summary at all');
    assert_same('warning', $finding['severity']);
    assert_contains('llms_txt_update', $finding['explanation']);

    update_option('blogdescription', 'Hand-dyed yarn from the Pennines');
    $report = llm_report();
    assert_true(!in_array('llms_txt_no_summary', llm_ids($report)));
    assert_same('info', llm_finding($report, 'llms_txt_intro')['severity'] ?? null, 'The tagline is a summary, but an intro says more');

    tool('llms_txt_update', ['intro' => 'Hand-dyed yarn and kits from a small mill in the Pennines.']);
    $report = llm_report();
    assert_true(!array_intersect(['llms_txt_intro', 'llms_txt_no_summary'], llm_ids($report)));
    assert_contains('/llms.txt is served', $report['passed']);
});

test('an llms.txt file on the server, which replaces the one Site MCP builds, is flagged', function () {
    $file = ABSPATH . 'llms.txt';
    file_put_contents($file, "# Old file\n");
    try {
        $finding = llm_finding(llm_report(), 'llms_txt_file');
        assert_true($finding !== null, 'The physical file is flagged');
        assert_contains($file, $finding['explanation']);
    } finally {
        unlink($file);
    }
    assert_true(!in_array('llms_txt_file', llm_ids(llm_report())));
});

test('the AI crawler rules pass when robots.txt carries them', function () {
    $report = llm_report();
    assert_true(!array_filter(llm_ids($report), fn ($id) => str_starts_with($id, 'robots_txt')), wp_json_encode($report['findings']));
    assert_contains('AI crawler rules in robots.txt', $report['passed']);
});

test('a robots.txt file on the server, which overrides the AI crawler rules, is flagged', function () {
    $file = ABSPATH . 'robots.txt';
    file_put_contents($file, "User-agent: *\nDisallow: /\n");
    try {
        $finding = llm_finding(llm_report(), 'robots_txt_file');
        assert_true($finding !== null, 'The physical robots.txt is flagged');
        assert_same('warning', $finding['severity']);
        assert_contains($file, $finding['explanation']);
    } finally {
        unlink($file);
    }
});

test('plain permalinks, which leave crawlers with no robots.txt, are flagged', function () {
    global $wp_rewrite;
    $structure = get_option('permalink_structure');
    $wp_rewrite->set_permalink_structure('');
    flush_rewrite_rules();
    try {
        assert_true(llm_finding(llm_report(), 'robots_txt_plain_permalinks') !== null);
    } finally {
        $wp_rewrite->set_permalink_structure($structure);
        flush_rewrite_rules();
    }
    assert_true(!in_array('robots_txt_plain_permalinks', llm_ids(llm_report())));
});

test('another plugin replacing robots.txt or answering /llms.txt is found by reading them as a crawler does', function () {
    load_everywhere(__DIR__ . '/fixtures/ai-llms-intercept.php');
    try {
        $report = llm_report();
    } finally {
        unlink(WPMU_PLUGIN_DIR . '/test-' . md5(realpath(__DIR__ . '/fixtures/ai-llms-intercept.php')) . '.php'); // The rest of the file gets the site's own again.
    }
    assert_true(llm_finding($report, 'robots_txt_rules_missing') !== null, 'robots.txt without the AI crawler rules: ' . wp_json_encode(llm_ids($report)));
    assert_same('Something other than Site MCP answers /llms.txt', llm_finding($report, 'llms_txt_not_served')['title'] ?? null);
});

test('with no questions and answers on the site, Claude is asked to write some, with questions suited to the business', function () {
    $finding = llm_finding(llm_report(), 'faq_content');
    assert_true($finding !== null, 'No FAQ content yet');
    assert_same('info', $finding['severity']);
    assert_true(!isset($finding['fix']), 'Writing answers needs Claude, not a button');
    $questions = array_column($finding['items'], 'label');
    assert_contains('How long does delivery take, and where do you send orders?', $questions, 'The site has products');
    assert_contains('Where are you, and when are you open?', $questions, 'The business has an address');
    assert_contains('Ask the owner', $finding['explanation'], 'Claude checks the facts with the owner');

    $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Questions', 'post_content' => implode("\n", array_map(
        fn ($q) => "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">$q</h2>\n<!-- /wp:heading -->\n<!-- wp:paragraph -->\n<p>An answer.</p>\n<!-- /wp:paragraph -->",
        ['Do you ship abroad?', 'Can I return yarn?', 'Are your dyes safe?']
    ))]);
    $report = llm_report();
    assert_true(!in_array('faq_content', llm_ids($report)), 'Headings asking questions count as FAQ content');
    assert_contains('Questions and answers for assistants to quote', $report['passed']);
    wp_delete_post($id, true);
});

/** One visit by a new visitor, as the analytics script in the page sends it. */
function llm_visit($n, array $beacon)
{
    $response = http('POST', 'wp-json/site-mcp/v1/hit', ['headers' => ['User-Agent' => "Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) Safari/605.1.15 Visitor/$n", 'Content-Type' => 'text/plain'], 'body' => wp_json_encode($beacon + ['p' => '/', 'r' => '', 'w' => 1280])]);
    assert_same(204, $response['status']);
}

test('the AI & LLMs tab counts the last 30 days of visits from AI assistants, by assistant, whether ChatGPT is named by its link or its referrer', function () {
    global $wpdb;
    llm_visit(1, ['source' => 'chatgpt.com', 'p' => '/shop/']);           // ChatGPT adds utm_source=chatgpt.com to its links
    llm_visit(2, ['r' => 'https://chatgpt.com/']);                         // stored as "ChatGPT"
    llm_visit(3, ['r' => 'https://www.perplexity.ai/search?q=yarn']);
    llm_visit(4, ['r' => 'https://www.google.com/']);
    $wpdb->insert(Site_MCP_Analytics::table(), ['created' => gmdate('Y-m-d H:i:s', strtotime('-40 days')), 'day' => wp_date('Y-m-d', strtotime('-40 days')), 'visitor' => 'old-claude-visit', 'type' => 'pageview', 'path' => '/', 'referrer' => 'claude.ai', 'source' => 'Claude']);

    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=llm');
    assert_same(200, $page['status']);
    $visits = page_text($page['body'], 'smcpc-ai-visits');
    assert_contains('3 visits from AI assistants in the last 30 days', $visits);
    assert_contains('(1 in the 30 days before)', $visits, 'The older Claude visit counts for the period before');
    assert_same('ChatGPT 2 Perplexity 1', page_text($page['body'], 'smcpc-ai-assistants'), "Older visits and search engines aren't listed");
    assert_same('/ 2 /shop/ 1', page_text($page['body'], 'smcpc-ai-pages'), 'Where they landed');
});

test('the Business details form on the tab saves the details, logs it and runs the checks again', function () {
    $tab = 'wp-admin/admin.php?page=site-mcp-check&tab=llm';
    $response = submit_form($tab, 'smcpc-business', ['telephone' => '+44 1422 555 0111', 'opening_hours' => "Mo-Fr 09:00-17:00\nSa 10:00-16:00", 'same_as' => "https://www.instagram.com/example\n\nhttps://www.facebook.com/example"]);
    assert_same(302, $response['status']);
    wp_cache_flush();
    $business = Site_MCP_Seo::business();
    assert_same('+44 1422 555 0111', $business['telephone']);
    assert_same(['https://www.instagram.com/example', 'https://www.facebook.com/example'], $business['same_as']);
    assert_same('Hebden Bridge', $business['address']['locality'], 'The address fields kept their values');
    assert_true(!in_array('business_schema_incomplete', array_column(Site_MCP_Audit::report('llm')['findings'], 'id')), 'The checks ran again and the finding cleared');
    assert_same(['tool' => 'business_details_update', 'status' => 'ok'], array_intersect_key(Site_MCP_Log::recent(1)[0], ['tool' => 1, 'status' => 1]));

    submit_form($tab, 'smcpc-business', ['email' => 'nope', 'opening_hours' => '', 'same_as' => '']);
    $page = admin_http('GET', $tab)['body'];
    assert_contains('isn&#039;t an email address', $page, 'The error is shown');
    wp_cache_flush();
    assert_same(2, count(Site_MCP_Seo::business()['same_as']), 'Nothing was saved');
});

test('business details show in /llms.txt', function () {
    tool('business_details_update', ['email' => 'hello@example.test']);
    $text = http('GET', 'llms.txt')['body'];
    assert_contains('Address: 12 Mill Lane, Hebden Bridge, HX7 8AA, GB', $text);
    assert_contains('Phone: +44 1422 555 0111', $text);
    assert_contains('Email: hello@example.test', $text);
    assert_contains('Opening hours: Mo-Fr 09:00-17:00; Sa 10:00-16:00', $text);
});

test('the tab shows its score and findings with text for Claude, and Overview has its tile', function () {
    llm_report();
    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=llm')['body'];
    assert_contains('id="smcpc-faq_content"', $page);
    assert_contains('Start with audit_get for the llm section', $page);
    assert_contains('How long does delivery take', $page, 'The suggested questions are in the text for Claude');
    assert_contains('id="smcpc-ai-access"', $page);
    $overview = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check')['body'];
    assert_contains('tab=llm', $overview);
    assert_contains('AI &amp; LLMs', $overview);
});
