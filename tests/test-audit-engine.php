<?php
/*
 * The audit engine and the Site Check page, with checks, a fix and a tab
 * registered in fixtures/audit-engine.php the way a section's file registers
 * them. The real checks are taken out so the numbers below are only these.
 */

load_everywhere(__DIR__ . '/fixtures/audit-engine.php');

function finding_ids($report)
{
    return array_column($report['findings'], 'id');
}

test('the score is the share of checks that pass, weighted by severity', function () {
    update_option('test_page', wp_insert_post(['post_title' => 'Short page', 'post_type' => 'page', 'post_status' => 'publish']));
    $report = tool('audit_run', ['section' => 'seo']);
    // Critical (10) fails, warning (3) passes, info (1) fails; the broken and not-applicable checks don't count: 3 / 14.
    assert_same(21, $report['score']);
    assert_same(['critical' => 1, 'warning' => 0, 'info' => 1], $report['counts']);
    assert_same(['A warning-sized thing'], $report['passed']);
    assert_same([['title' => 'Needs the hub', 'reason' => 'The hub could not be reached.']], $report['could_not_check']);
});

test('findings come most severe first, with their items and fix', function () {
    update_option('test_warn', 1);
    $report = tool('audit_run', ['section' => 'seo']);
    assert_same(['test_critical', 'test_warning', 'test_info_pages'], finding_ids($report));
    assert_same('test_fix', $report['findings'][0]['fix']);
    $items = $report['findings'][2]['items'];
    assert_same('Short page', $items[0]['label']);
    assert_same(get_permalink(get_option('test_page')), $items[0]['url']);
    assert_contains('post.php?post=' . get_option('test_page'), $items[0]['edit']);
    assert_same(['label' => 'A plain item'], $items[1]);
    assert_same(['label' => 'Linked', 'url' => 'https://example.test/x'], $items[2]);
});

test('a finding naming a fix that does not exist has no fix', function () {
    $report = tool('audit_get', ['section' => 'llm']);
    assert_same('Write an FAQ', $report['findings'][0]['title']);
    assert_true(!isset($report['findings'][0]['fix']), 'Only registered fixes are offered');
});

test('stored results are read without re-running the checks', function () {
    delete_option('test_warn');
    assert_contains('test_warning', finding_ids(tool('audit_get', ['section' => 'seo'])), 'audit_get shows the last run');
    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=seo');
    assert_contains('The warning thing is off', $page['body'], 'The page shows the last run too');
    assert_true(!in_array('test_warning', finding_ids(tool('audit_run', ['section' => 'seo']))), 'audit_run picks up the change');
});

test('audit_get without a section returns every section that has checks', function () {
    $all = tool('audit_get');
    assert_same(['seo', 'llm'], array_column($all['sections'], 'section'));
    assert_same('AI & LLMs', $all['sections'][1]['label']);
    assert_contains('There is no "nope" section', tool_error('audit_get', ['section' => 'nope']));
});

test('registered tabs appear on the page in order, with their own content', function () {
    $overview = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check');
    assert_same(200, $overview['status']);
    $body = $overview['body'];
    assert_true(strpos($body, '>Overview</a>') < strpos($body, '>SEO</a>') && strpos($body, '>SEO</a>') < strpos($body, '>AI &amp; LLMs</a>'), 'Tabs are in order');
    assert_contains('The critical thing is broken', $body, 'Critical findings are on Overview');

    $llm = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=llm')['body'];
    assert_contains('Custom tab content for llm', $llm);
    assert_contains('Write an FAQ', $llm);
    assert_contains('Ask Claude to fix', $llm);
});

test('the Fix button applies the fix, re-runs the section and logs it', function () {
    $seo = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=seo')['body'];
    assert_contains('Fix the critical thing</button>', $seo);

    $response = admin_http('POST', 'wp-admin/admin-post.php', ['nonce' => 'site_mcp_audit_fix', 'body' => ['action' => 'site_mcp_audit_fix', 'fix' => 'test_fix', 'tab' => 'seo']]);
    assert_same(302, $response['status']);
    assert_contains('tab=seo', $response['headers']['location']);
    wp_cache_flush();
    assert_true(!in_array('test_critical', finding_ids(tool('audit_get', ['section' => 'seo']))), 'The finding cleared without running the checks by hand');
    $log = tool('activity_log', ['limit' => 1])[0];
    assert_same('audit_fix', $log['tool']);
    assert_same('ok', $log['status']);
    assert_same('Fixed the critical thing.', $log['message']);

    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=seo')['body'];
    assert_contains('Fixed the critical thing.', $page, 'The outcome is shown once');
});

test('the audits tools can be switched off like the other groups, and the instructions follow', function () {
    assert_contains('audit_get', Site_MCP_Server::instructions());
    update_option('site_mcp_groups', array_values(array_diff(array_keys(Site_MCP_Tools::GROUPS), ['audits'])));
    assert_contains('Unknown or disabled tool', tool_error('audit_get'));
    assert_contains('Unknown or disabled tool', tool_error('audit_run'));
    assert_true(!str_contains(Site_MCP_Server::instructions(), 'audit_get'), 'No audit guidance without the tools');
});
