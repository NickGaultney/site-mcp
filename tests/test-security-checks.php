<?php
/* The first security checks, seen through audit_run and audit_get. The test site's administrator is named "admin". */

function security_ids($report)
{
    return array_column($report['findings'], 'id');
}

test('audit_run finds the account named admin and the open file editors, and scores the section', function () {
    $report = tool('audit_run', ['section' => 'security']);
    assert_same('security', $report['section']);
    assert_contains('admin_username', security_ids($report));
    assert_contains('file_editing', security_ids($report));
    $first_four = ['debug_mode', 'errors_displayed', 'admin_username', 'file_editing', 'too_many_admins'];
    assert_same(2, count(array_intersect(security_ids($report), $first_four)), 'Debug mode and the number of administrators are fine on a fresh site');
    // The fixable checks (security-fixes.php: usernames, XML-RPC, headers) also fail on a fresh site, and so does
    // HTTPS (security-server.php: the test site is plain HTTP). The three critical file checks pass. Other updaters
    // aren't checked in a dry run.
    assert_same(75, $report['score'], 'Of 14 warnings (weight 3) six fail; three critical checks (weight 10) pass: 54 of 72');
});

test('the Site Check page shows the security score on Overview, and the findings on the Security tab', function () {
    tool('audit_run', ['section' => 'security']);
    $overview = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check');
    assert_same(200, $overview['status']);
    assert_contains('<h1>Site Check</h1>', $overview['body']);
    assert_contains('tab=security', $overview['body'], 'Overview links to the Security tab');
    assert_contains('An administrator is named &quot;admin&quot;', $overview['body'], 'Warnings are listed on Overview');

    $security = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=security');
    assert_same(200, $security['status']);
    assert_contains('id="smcpc-admin_username"', $security['body']);
    assert_contains('Ask Claude to fix', $security['body'], 'Findings without a fix offer text for Claude');
    assert_contains('Start with audit_get for the security section', $security['body']);
    assert_contains('11 checks passed', $security['body']);
});

test('more than three administrators are listed', function () {
    foreach (['ana', 'ben'] as $login) {
        wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'user_email' => "$login@example.test", 'role' => 'administrator']);
    }
    assert_true(!in_array('too_many_admins', security_ids(tool('audit_run', ['section' => 'security']))), 'Three administrators are fine');

    wp_insert_user(['user_login' => 'cy', 'user_pass' => wp_generate_password(), 'user_email' => 'cy@example.test', 'role' => 'administrator']);
    $report = tool('audit_run', ['section' => 'security']);
    $finding = array_values(array_filter($report['findings'], fn ($f) => $f['id'] === 'too_many_admins'))[0] ?? null;
    assert_true($finding !== null, 'A fourth administrator is too many');
    assert_same('4 people have administrator access', $finding['title']);
    assert_same(['admin', 'ana', 'ben', 'cy'], array_column($finding['items'], 'label'));
    assert_contains('user-edit.php', $finding['items'][1]['url']);
});

test('the account named admin passes once it is renamed, and is only info when it is not an administrator', function () {
    global $wpdb;
    $id = wp_insert_user(['user_login' => 'editor-temp', 'user_pass' => wp_generate_password(), 'user_email' => 'temp@example.test', 'role' => 'editor']);
    $wpdb->update($wpdb->users, ['user_login' => 'owner'], ['user_login' => 'admin']);
    $wpdb->update($wpdb->users, ['user_login' => 'admin'], ['ID' => $id]);
    clean_user_cache(1);
    clean_user_cache($id);
    $report = tool('audit_run', ['section' => 'security']);
    $finding = array_values(array_filter($report['findings'], fn ($f) => $f['id'] === 'admin_username'))[0];
    assert_same('info', $finding['severity']);
    assert_same('An account is named "admin"', $finding['title']);

    $wpdb->update($wpdb->users, ['user_login' => 'writer'], ['ID' => $id]);
    clean_user_cache($id);
    assert_true(!in_array('admin_username', security_ids(tool('audit_run', ['section' => 'security']))), 'No account is named admin now');

    $wpdb->update($wpdb->users, ['user_login' => 'admin'], ['ID' => 1]); // Back as it was, so later tests can sign in.
    clean_user_cache(1);
});

test('the code editors pass once file editing is turned off', function () {
    define('DISALLOW_FILE_EDIT', true);
    assert_true(!in_array('file_editing', security_ids(tool('audit_run', ['section' => 'security']))));
});

/** Adds PHP to the test site's wp-config.php for the requests made in $fn (the server reads it on every request). */
function with_wp_config($php, callable $fn)
{
    $file = ABSPATH . 'wp-config.php';
    $original = file_get_contents($file);
    file_put_contents($file, str_replace("if ( ! defined( 'WP_DEBUG' ) ) {", "$php\nif ( ! defined( 'WP_DEBUG' ) ) {", $original));
    try {
        return $fn();
    } finally {
        file_put_contents($file, $original);
    }
}

/** Re-runs a section from the Site Check page's button, in a web request, and returns the stored report. */
function rerun_from_page($section)
{
    $response = admin_post('site_mcp_audit_run', ['section' => $section]);
    assert_same(302, $response['status'], 'The button redirects back to the page');
    assert_contains('page=site-mcp-check', $response['headers']['location']);
    wp_cache_flush();
    return tool('audit_get', ['section' => $section]);
}

test('debug mode is found when wp-config.php turns it on', function () {
    $report = with_wp_config("define('WP_DEBUG', true);\ndefine('WP_DEBUG_DISPLAY', false);", fn () => rerun_from_page('security'));
    $finding = array_values(array_filter($report['findings'], fn ($f) => $f['id'] === 'debug_mode'))[0] ?? null;
    assert_true($finding !== null, 'Debug mode should be found');
    assert_same('Debug mode is on', $finding['title']);
    assert_true(!in_array('errors_displayed', security_ids($report)), 'Errors are not shown with WP_DEBUG_DISPLAY off');
});

test('error messages shown to visitors are found, whether from debug mode or PHP\'s own setting', function () {
    $report = with_wp_config("define('WP_DEBUG', true);", fn () => rerun_from_page('security'));
    assert_contains('errors_displayed', security_ids($report));
    assert_contains('WP_DEBUG', array_values(array_filter($report['findings'], fn ($f) => $f['id'] === 'errors_displayed'))[0]['explanation']);

    $report = with_wp_config("ini_set('display_errors', '1');", fn () => rerun_from_page('security'));
    assert_contains('errors_displayed', security_ids($report));
    assert_contains('display_errors', array_values(array_filter($report['findings'], fn ($f) => $f['id'] === 'errors_displayed'))[0]['explanation']);

    $report = rerun_from_page('security');
    assert_true(!array_intersect(['debug_mode', 'errors_displayed'], security_ids($report)), 'Both pass once wp-config.php is back to normal');
});
