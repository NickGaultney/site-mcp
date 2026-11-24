<?php
/* Known vulnerabilities in core, plugins and themes: the site asks the hub, which has the Wordfence Intelligence feed. */

/** Registers the site with the test hub and has the maintainer approve it. */
function connect_to_hub()
{
    run_cron('site_mcp_hub_sync');
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    hub_admin('POST', '/v1/admin/fleet/' . $fleet[0]['id'] . '/approve', ['approved' => true]);
}

/** Makes the hub unreachable for this process (or reachable again), as if it were down. */
function hub_unreachable($down = true)
{
    static $block;
    $block ??= fn ($pre, $args, $url) => str_starts_with($url, SITE_MCP_TESTS_HUB) ? new WP_Error('http_request_failed', 'Connection refused') : $pre;
    $down ? add_filter('pre_http_request', $block, 5, 3) : remove_filter('pre_http_request', $block, 5);
}

function finding($report, $id)
{
    foreach ($report['findings'] as $f) {
        if ($f['id'] === $id) {
            return $f;
        }
    }
    return null;
}

/** The reason the vulnerability check couldn't run, or null if it ran. */
function could_not_check($report)
{
    foreach ($report['could_not_check'] as $c) {
        if ($c['title'] === 'Known vulnerabilities in WordPress, plugins and themes') {
            return $c['reason'];
        }
    }
    return null;
}

test("before the site is connected to the hub, the check says it couldn't check, not that the site is safe", function () {
    $report = tool('audit_run', ['section' => 'security']);
    assert_contains('connected to the hub', (string) could_not_check($report));
    assert_true(!in_array('Known vulnerabilities in WordPress, plugins and themes', $report['passed'], true), 'Never listed as passed');
    assert_same(29, $report['score'], "A check that couldn't run isn't scored");
});

test("while the hub has no vulnerability data yet, the check says so instead of passing", function () {
    connect_to_hub();
    $report = tool('audit_run', ['section' => 'security']);
    assert_contains("The hub can't check for known vulnerabilities at the moment, so this wasn't checked: the hub has no vulnerability data yet.", (string) could_not_check($report));
    assert_same(29, $report['score']);
});

test('a vulnerable plugin, theme and WordPress version are each a critical finding naming the vulnerability and the fixed version', function () {
    publish_plugin('fixture-gallery', '2.2');
    install_plugin('fixture-gallery', '2.2');
    publish_plugin('fixture-safe', '1.0');
    install_plugin('fixture-safe', '1.0', false);
    $wp = get_bloginfo('version');
    $theme = wp_get_theme('twentytwentythree');
    [$gallery, , $core] = publish_vulnerabilities([
        ['type' => 'plugin', 'slug' => 'fixture-gallery', 'name' => 'Fixture Gallery', 'to' => '2.2', 'fixed' => '2.3', 'title' => 'Fixture Gallery <= 2.2 - Reflected Cross-Site Scripting', 'cve' => 'CVE-2026-11111', 'score' => 7.2, 'rating' => 'High'],
        ['type' => 'plugin', 'slug' => 'fixture-safe', 'name' => 'Fixture Safe', 'to' => '0.9', 'fixed' => '1.0'],
        ['type' => 'core', 'slug' => 'wordpress', 'name' => 'WordPress', 'from' => $wp, 'to' => $wp, 'fixed' => $wp . '.1', 'title' => "WordPress Core $wp - Stored XSS", 'cve' => 'CVE-2026-22222'],
        ['type' => 'theme', 'slug' => 'twentytwentythree', 'name' => 'Twenty Twenty-Three', 'to' => '*', 'fixed' => null, 'title' => 'Twenty Twenty-Three <= * - File Upload', 'rating' => 'Critical', 'score' => 9.8],
    ]);

    $report = tool('audit_run', ['section' => 'security']);
    assert_same(null, could_not_check($report));

    $f = finding($report, 'vulnerable_plugin_fixture-gallery');
    assert_true($f !== null, 'The vulnerable plugin is a finding: ' . wp_json_encode($report['findings']));
    assert_same('critical', $f['severity']);
    assert_same('Fixture Gallery 2.2 has a known vulnerability', $f['title']);
    assert_contains('Update Fixture Gallery to 2.3 or later', $f['explanation']);
    assert_same('Fixture Gallery <= 2.2 - Reflected Cross-Site Scripting (CVE-2026-11111, High 7.2). Fixed in 2.3.', $f['items'][0]['label']);
    assert_same("https://www.wordfence.com/threat-intel/vulnerabilities/id/$gallery?source=api-prod", $f['items'][0]['url']);

    $f = finding($report, 'vulnerable_core');
    assert_true($f !== null, 'WordPress itself is a finding');
    assert_same("WordPress $wp has a known vulnerability", $f['title']);
    assert_contains("Update WordPress to $wp.1 or later", $f['explanation']);
    assert_same("https://www.wordfence.com/threat-intel/vulnerabilities/id/$core?source=api-prod", $f['items'][0]['url']);

    $f = finding($report, 'vulnerable_theme_twentytwentythree');
    assert_true($f !== null, 'The theme is a finding');
    assert_same('Twenty Twenty-Three ' . $theme->get('Version') . ' has a known vulnerability', $f['title']);
    assert_contains('no fixed version', $f['explanation']);
    assert_contains('It isn\'t the active theme', $f['explanation']);

    assert_same(null, finding($report, 'vulnerable_plugin_fixture-safe'), 'A fixed version is fine');
    assert_same(3, $report['counts']['critical']);
});

test('the nightly audit summary sends each vulnerable item to the hub, by name and version only, as a vulnerable problem', function () {
    Site_MCP_Hub::report(['versions' => Site_MCP_Hub::versions(), 'audits' => Site_MCP_Audit::summary()]); // as the nightly audits do
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    $problems = [];
    foreach ($fleet[0]['problems'] as $p) {
        $problems[$p['item']] = [$p['kind'], $p['detail']];
    }
    assert_same(['vulnerable', 'Fixture Gallery 2.2 has a known vulnerability'], $problems['vulnerable_plugin_fixture-gallery'] ?? null);
    assert_same('vulnerable', $problems['vulnerable_core'][0] ?? null);
    assert_same('vulnerable', $problems['vulnerable_theme_twentytwentythree'][0] ?? null);
});

test('the Security tab shows the findings with links to their records, and credits Wordfence and the copyright holders', function () {
    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=security');
    assert_same(200, $page['status']);
    assert_contains('id="smcpc-vulnerable_plugin_fixture-gallery"', $page['body']);
    assert_contains('https://www.wordfence.com/threat-intel/vulnerabilities/id/', $page['body']);
    $credit = page_text($page['body'], 'smcpc-vulnerability-credit');
    assert_contains('Vulnerability data: Wordfence Intelligence', $credit);
    assert_contains('Copyright 2012-2026 Defiant Inc.', $credit);
    assert_contains('Copyright 1999-2026 The MITRE Corporation', $credit);
    $el = page_element($page['body'], 'smcpc-vulnerability-credit');
    $html = $el->ownerDocument->saveHTML($el);
    assert_contains('href="https://www.wordfence.com/wordfence-intelligence-terms-and-conditions/"', $html);
    assert_contains('href="https://www.cve.org/Legal/TermsOfUse"', $html);
});

test("if the hub can't be reached, the check is unknown rather than safe, and earlier findings aren't kept as passing", function () {
    hub_unreachable();
    try {
        $report = tool('audit_run', ['section' => 'security']);
    } finally {
        hub_unreachable(false);
    }
    $reason = (string) could_not_check($report);
    assert_contains("Couldn't ask the hub about known vulnerabilities", $reason);
    assert_contains('Connection refused', $reason);
    assert_same(null, finding($report, 'vulnerable_plugin_fixture-gallery'));
    assert_true(!in_array('Known vulnerabilities in WordPress, plugins and themes', $report['passed'], true), 'Not passed');
    assert_same('unknown', Site_MCP_Audit::stored()['security']['results']['vulnerabilities']['status']);
});

test('a site waiting for approval is told so', function () {
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    hub_admin('POST', '/v1/admin/fleet/' . $fleet[0]['id'] . '/approve', ['approved' => false]);
    $report = tool('audit_run', ['section' => 'security']);
    assert_contains('waiting for approval on the hub', (string) could_not_check($report));
});

test('updating to the fixed version clears the finding, and an informational record is only a suggestion', function () {
    $fleet = hub_admin('GET', '/v1/admin/fleet');
    hub_admin('POST', '/v1/admin/fleet/' . $fleet[0]['id'] . '/approve', ['approved' => true]);
    publish_plugin('fixture-gallery', '2.3');
    install_plugin('fixture-gallery', '2.3');
    publish_vulnerabilities([
        ['type' => 'plugin', 'slug' => 'fixture-gallery', 'name' => 'Fixture Gallery', 'to' => '2.2', 'fixed' => '2.3'],
        ['type' => 'plugin', 'slug' => 'fixture-safe', 'name' => 'Fixture Safe', 'to' => '1.0', 'fixed' => '1.0.1', 'informational' => true, 'title' => 'Fixture Safe <= 1.0 - Version Disclosure'],
    ]);
    $report = tool('audit_run', ['section' => 'security']);
    assert_same(null, finding($report, 'vulnerable_plugin_fixture-gallery'), 'Fixed in 2.3');
    $f = finding($report, 'vulnerable_plugin_fixture-safe');
    assert_same('info', $f['severity'] ?? null);
    assert_contains("It isn't active", $f['explanation']);
    assert_same(0, $report['counts']['critical']);
});
