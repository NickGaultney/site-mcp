<?php
/* The security checks on what the host provides: HTTPS and the PHP version. */

function server_finding($report, $id)
{
    foreach ($report['findings'] as $f) {
        if ($f['id'] === $id) {
            return $f;
        }
    }
    return null;
}

/** Runs the security checks as if the site's addresses were $home (and $site), answering requests to that host with $answer. */
function security_run_at($home, $site = null, ?callable $answer = null)
{
    $host = wp_parse_url($home, PHP_URL_HOST);
    $filters = [
        'pre_option_home'    => fn () => $home,
        'pre_option_siteurl' => fn () => $site ?? $home,
    ];
    foreach ($filters as $hook => $fn) {
        add_filter($hook, $fn);
    }
    // After the test site's own filter (priority 10), which refuses outside hosts.
    $http = fn ($pre, $args, $url) => wp_parse_url($url, PHP_URL_HOST) === $host
        ? ($answer ? $answer($url, $args) : ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null])
        : $pre;
    add_filter('pre_http_request', $http, 20, 3);
    try {
        return tool('audit_run', ['section' => 'security']);
    } finally {
        foreach ($filters as $hook => $fn) {
            remove_filter($hook, $fn);
        }
        remove_filter('pre_http_request', $http, 20);
    }
}

test('a site on plain HTTP is told to move to HTTPS', function () {
    $report = tool('audit_run', ['section' => 'security']); // The test site is http://127.0.0.1.
    $finding = server_finding($report, 'https_off');
    assert_true($finding !== null, 'Plain HTTP is found');
    assert_same('warning', $finding['severity']);
    assert_same('The site doesn\'t use HTTPS', $finding['title']);
});

test('a site on HTTPS with a working certificate passes', function () {
    $report = security_run_at('https://shop.example.com');
    assert_contains('HTTPS', $report['passed']);
});

test('HTTPS for the site but not for wp-admin is found', function () {
    $finding = server_finding(security_run_at('https://shop.example.com', 'http://shop.example.com'), 'https_partial');
    assert_true($finding !== null);
    assert_contains('WordPress Address', $finding['explanation']);
});

test('a certificate browsers refuse is found', function () {
    $expired = fn () => new WP_Error('http_request_failed', 'cURL error 60: SSL certificate problem: certificate has expired');
    $finding = server_finding(security_run_at('https://shop.example.com', null, $expired), 'https_certificate');
    assert_true($finding !== null, 'The expired certificate is found');
    assert_contains('certificate has expired', $finding['explanation']);
});

test('PHP past its end of life is a warning', function () {
    $as = function ($version) {
        $fn = fn () => $version;
        add_filter('site_mcp_php_version', $fn);
        try {
            return tool('audit_run', ['section' => 'security']);
        } finally {
            remove_filter('site_mcp_php_version', $fn);
        }
    };
    assert_contains('PHP version', tool('audit_run', ['section' => 'security'])['passed'], 'The test server\'s PHP is supported');

    $old = server_finding($as('7.4.33'), 'php_end_of_life');
    assert_same('warning', $old['severity']);
    assert_same('PHP 7.4 no longer gets security fixes', $old['title']);
    assert_contains('2022-11-28', $old['explanation']);

    assert_true(server_finding($as('8.5.4'), 'php_end_of_life') === null);
});
