<?php
/* The one-click security fixes, applied with security_fix or the Fix button and seen from outside, as a visitor would. */

function fix_finding_ids()
{
    return array_column(tool('audit_run', ['section' => 'security'])['findings'], 'id');
}

function xmlrpc_call()
{
    return http('POST', 'xmlrpc.php', [
        'headers' => ['Content-Type' => 'text/xml'],
        'body'    => '<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName><params></params></methodCall>',
    ]);
}

test('turning off XML-RPC makes xmlrpc.php refuse, clears the finding, and can be undone', function () {
    $open = xmlrpc_call();
    assert_same(200, $open['status']);
    assert_contains('<methodResponse>', $open['body'], 'xmlrpc.php answers on a fresh site');
    assert_contains('xmlrpc', fix_finding_ids());
    $finding = array_values(array_filter(tool('audit_get', ['section' => 'security'])['findings'], fn ($f) => $f['id'] === 'xmlrpc'))[0];
    assert_same('disable_xmlrpc', $finding['fix']);

    $result = tool('security_fix', ['fix' => 'disable_xmlrpc']);
    assert_contains('XML-RPC', $result['message']);
    $log = tool('activity_log', ['limit' => 1])[0];
    assert_same('security_fix', $log['tool']);
    assert_same($result['message'], $log['message']);
    $closed = xmlrpc_call();
    assert_same(403, $closed['status']);
    assert_true(!str_contains($closed['body'], '<methodResponse>'), 'No XML-RPC answer once it is off');
    assert_true(!in_array('xmlrpc', fix_finding_ids()), 'The finding passes once XML-RPC is off');

    tool('security_fix', ['fix' => 'disable_xmlrpc', 'undo' => true]);
    assert_contains('<methodResponse>', xmlrpc_call()['body'], 'xmlrpc.php answers again after undo');
    assert_contains('xmlrpc', fix_finding_ids());
});

/** A REST request signed in as the administrator (cookies alone count as logged out without the nonce). */
function rest_as_admin($path)
{
    $cookies = admin_cookies();
    $_COOKIE[LOGGED_IN_COOKIE] = $cookies[LOGGED_IN_COOKIE];
    $nonce = wp_create_nonce('wp_rest');
    unset($_COOKIE[LOGGED_IN_COOKIE]);
    return admin_http('GET', $path, ['headers' => ['X-WP-Nonce' => $nonce]]);
}

test('blocking user enumeration hides usernames from logged-out visitors only, and can be undone', function () {
    $author = http('GET', '?author=1');
    assert_same(301, $author['status']);
    assert_contains('/author/admin/', $author['headers']['location'], '?author=1 reveals the username on a fresh site');
    assert_contains('admin', array_column(http('GET', 'wp-json/wp/v2/users')['json'], 'slug'), 'The REST API lists usernames');
    assert_contains('user_enumeration', fix_finding_ids());

    tool('security_fix', ['fix' => 'block_user_enumeration']);
    $author = http('GET', '?author=1');
    assert_same(404, $author['status']);
    assert_true(!isset($author['headers']['location']) && !str_contains($author['body'], '/author/admin'), '?author=1 no longer reveals the username');
    $users = http('GET', 'wp-json/wp/v2/users');
    assert_same(401, $users['status']);
    assert_true(!str_contains($users['body'], '"slug"'), 'The REST API lists no usernames');
    assert_same(401, http('GET', 'wp-json/wp/v2/users/1')['status']);
    assert_same(404, http('GET', 'wp-sitemap-users-1.xml')['status'], 'The users sitemap is gone');
    assert_true(!in_array('user_enumeration', fix_finding_ids()), 'The finding passes once it is blocked');

    assert_contains('admin', array_column(rest_as_admin('wp-json/wp/v2/users')['json'], 'slug'), 'Signed-in users still see the list (the block editor needs it)');
    assert_same(301, admin_http('GET', '?author=1')['status']);

    tool('security_fix', ['fix' => 'block_user_enumeration', 'undo' => true]);
    assert_same(301, http('GET', '?author=1')['status']);
    assert_contains('user_enumeration', fix_finding_ids());
});

test('adding security headers sends them on pages and the sign-in page, clears the finding, and can be undone', function () {
    $home = http('GET', '/');
    assert_true(!isset($home['headers']['x-content-type-options']), 'A fresh site sends no nosniff header on pages');
    $finding = array_values(array_filter(tool('audit_run', ['section' => 'security'])['findings'], fn ($f) => $f['id'] === 'security_headers'))[0] ?? null;
    assert_true($finding !== null, 'Missing headers are found');
    assert_same('security_headers', $finding['fix']);
    assert_contains('Referrer-Policy', array_column($finding['items'], 'label'));

    tool('security_fix', ['fix' => 'security_headers']);
    foreach (['/', 'wp-login.php'] as $path) {
        $headers = http('GET', $path)['headers'];
        assert_same('nosniff', $headers['x-content-type-options'] ?? null, "nosniff on $path");
        assert_same('SAMEORIGIN', $headers['x-frame-options'] ?? null, "X-Frame-Options on $path");
        assert_same('strict-origin-when-cross-origin', $headers['referrer-policy'] ?? null, "Referrer-Policy on $path");
    }
    assert_true(!isset(http('GET', '/')['headers']['strict-transport-security']), 'No HSTS on a site without HTTPS');
    assert_true(!in_array('security_headers', fix_finding_ids()), 'The finding passes once the headers are sent');

    tool('security_fix', ['fix' => 'security_headers', 'undo' => true]);
    assert_true(!isset(http('GET', '/')['headers']['referrer-policy']), 'The headers stop after undo');
    assert_contains('security_headers', fix_finding_ids());
});

test('turning off the code editors from the Fix button blocks the editor screens, but not Site MCP\'s theme tools', function () {
    assert_same(200, admin_http('GET', 'wp-admin/theme-editor.php')['status'], 'The theme editor opens on a fresh site');
    $security = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=security')['body'];
    assert_contains('Turn off the code editors</button>', $security);

    $response = admin_post('site_mcp_audit_fix', ['fix' => 'disable_file_editing', 'tab' => 'security']);
    assert_same(302, $response['status']);
    wp_cache_flush();
    assert_true(!in_array('file_editing', array_column(tool('audit_get', ['section' => 'security'])['findings'], 'id')), 'The finding cleared after the button');

    foreach (['theme-editor.php', 'plugin-editor.php'] as $screen) {
        $page = admin_http('GET', "wp-admin/$screen");
        assert_same(403, $page['status'], "$screen is blocked");
        assert_contains('Site Check', $page['body'], "$screen says where to turn it back on");
    }
    $save = admin_http('POST', 'wp-admin/admin-ajax.php', ['body' => ['action' => 'edit-theme-plugin-file', 'theme' => get_stylesheet(), 'file' => 'style.css', 'newcontent' => 'x']]);
    assert_same(403, $save['status'], 'Saving from the editor is refused');
    assert_true(!str_contains(admin_http('GET', 'wp-admin/themes.php')['body'], 'theme-editor.php'), 'The menu no longer links to the theme editor');
    assert_true(!str_contains(admin_http('GET', 'wp-admin/plugins.php')['body'], 'plugin-editor.php'), 'The menu no longer links to the plugin editor');

    $files = mcp_tool('theme_files_list');
    assert_true(is_array($files) && $files, 'Site MCP\'s theme tools still work over MCP');
    assert_true(current_user_can('edit_themes') && current_user_can('edit_plugins'), 'Administrators keep the capabilities');

    tool('security_fix', ['fix' => 'disable_file_editing', 'undo' => true]);
    assert_same(200, admin_http('GET', 'wp-admin/theme-editor.php')['status'], 'The theme editor opens again after undo');
    assert_contains('file_editing', fix_finding_ids());
});

test('applied fixes are listed on the Security tab and in audit_get, with an Undo button', function () {
    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=security')['body'];
    assert_true(page_element($page, 'smcpc-fixes-applied') === null, 'No Fixes applied card before any fix');

    tool('security_fix', ['fix' => 'disable_xmlrpc']);
    tool('security_fix', ['fix' => 'security_headers']);
    assert_same(['disable_xmlrpc', 'security_headers'], array_column(tool('audit_get', ['section' => 'security'])['fixes_applied'], 'id'));
    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=security')['body'];
    $card = page_text($page, 'smcpc-fixes-applied');
    assert_contains('XML-RPC is turned off', $card);
    assert_contains('Security headers are added', $card);
    assert_contains('Undo', $card);

    $response = submit_form('wp-admin/admin.php?page=site-mcp-check&tab=security', 'smcpc-undo-disable_xmlrpc');
    assert_same(302, $response['status']);
    assert_contains('tab=security', $response['headers']['location']);
    assert_contains('<methodResponse>', xmlrpc_call()['body'], 'Undo turned XML-RPC back on');
    $log = tool('activity_log', ['limit' => 1])[0];
    assert_same('audit_undo', $log['tool']);
    assert_same('Turned XML-RPC back on.', $log['message']);

    wp_cache_flush();
    assert_same(['security_headers'], array_column(tool('audit_get', ['section' => 'security'])['fixes_applied'], 'id'));
    assert_contains('xmlrpc', array_column(tool('audit_get', ['section' => 'security'])['findings'], 'id'), 'The section was checked again after undo');
    $page = admin_http('GET', 'wp-admin/admin.php?page=site-mcp-check&tab=security')['body'];
    assert_contains('Turned XML-RPC back on.', $page, 'The outcome is shown once');
    assert_true(!str_contains(page_text($page, 'smcpc-fixes-applied'), 'XML-RPC'), 'Only fixes still on are listed');
});

test('security_fix explains unknown fixes, is in the audits group, and the instructions mention it', function () {
    assert_contains('There is no fix called "nope"', tool_error('security_fix', ['fix' => 'nope']));
    assert_contains('security_fix', Site_MCP_Server::instructions());
    update_option('site_mcp_groups', array_values(array_diff(array_keys(Site_MCP_Tools::GROUPS), ['audits'])));
    assert_contains('Unknown or disabled tool', tool_error('security_fix', ['fix' => 'disable_xmlrpc']));
    delete_option('site_mcp_groups');
});
