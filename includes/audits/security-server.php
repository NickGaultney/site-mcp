<?php
defined('ABSPATH') || exit;

/*
 * Security checks on what the host provides: HTTPS with a certificate browsers
 * accept, and a PHP version that still gets security fixes. Whether the other
 * scheme and www variant redirect properly is the SEO section's "redirects" check.
 */

class Site_MCP_Security_Server
{
    /**
     * When each PHP version stops getting security fixes (php.net/supported-versions).
     * Add the next version's date when it is announced; a version not listed counts as supported.
     */
    const PHP_END_OF_LIFE = [
        '5.6' => '2018-12-31',
        '7.0' => '2019-01-10',
        '7.1' => '2019-12-01',
        '7.2' => '2020-11-30',
        '7.3' => '2021-12-06',
        '7.4' => '2022-11-28',
        '8.0' => '2023-11-26',
        '8.1' => '2025-12-31',
        '8.2' => '2026-12-31',
        '8.3' => '2027-12-31',
        '8.4' => '2028-12-31',
        '8.5' => '2029-12-31',
    ];

    /** The PHP version the site runs ("8.3.14"). Filterable for tests. */
    public static function php_version()
    {
        return (string) apply_filters('site_mcp_php_version', PHP_VERSION);
    }

    /** The end-of-life date of a PHP version older than the oldest listed one is the oldest listed one's. */
    public static function php_end_of_life($version)
    {
        $branch = implode('.', array_slice(explode('.', $version), 0, 2));
        if (isset(self::PHP_END_OF_LIFE[$branch])) {
            return self::PHP_END_OF_LIFE[$branch];
        }
        return version_compare($branch, array_key_first(self::PHP_END_OF_LIFE), '<') ? reset(self::PHP_END_OF_LIFE) : null;
    }

    /** Whether a request's error is about the secure connection (the certificate or TLS) rather than reaching the server. */
    public static function tls_error($message)
    {
        return (bool) preg_match('/SSL|TLS|certificate|cURL error (35|51|53|54|58|59|60|64|66|77|80|82|83|90|91):/i', $message);
    }
}

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('https', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'HTTPS',
        'run'      => function () {
            $home = str_starts_with(home_url(), 'https:');
            $site = str_starts_with(site_url(), 'https:');
            if (!$home) {
                return [
                    'id'          => 'https_off',
                    'title'       => 'The site doesn\'t use HTTPS',
                    'explanation' => 'Pages, sign-ins and checkout are sent unencrypted, so anyone on the same network (a café\'s Wi-Fi, for example) can read or change them. Browsers mark the site "Not secure", payment services expect HTTPS, and search engines rank it lower. Ask your host for a free certificate (Let\'s Encrypt); once the site opens on https://, change both addresses under Settings → General to start with https://.',
                    'items'       => [['label' => home_url('/'), 'url' => admin_url('options-general.php')]],
                ];
            }
            $findings = [];
            if (!$site) {
                $findings[] = [
                    'id'          => 'https_partial',
                    'title'       => 'wp-admin and sign-in don\'t use HTTPS',
                    'explanation' => 'The site\'s address (Site Address) starts with https://, but the WordPress Address under Settings → General starts with http://, so signing in and wp-admin may be sent unencrypted, passwords included. Change the WordPress Address to start with https:// too.',
                    'items'       => [['label' => site_url('/'), 'url' => admin_url('options-general.php')]],
                ];
            }
            $response = wp_remote_request(home_url('/'), ['method' => 'GET', 'timeout' => 15, 'redirection' => 0, 'sslverify' => true, 'cookies' => []]);
            if (is_wp_error($response)) {
                $error = $response->get_error_message();
                if (!Site_MCP_Security_Server::tls_error($error)) {
                    throw new Site_MCP_Error("WordPress couldn't load its own address to check its certificate ($error). Ask your host to allow the site to request its own pages.");
                }
                $findings[] = [
                    'id'          => 'https_certificate',
                    'severity'    => 'warning',
                    'title'       => 'The site\'s HTTPS certificate isn\'t accepted',
                    'explanation' => "Loading the home page over HTTPS failed: $error. Visitors may see a full-page security warning instead of the site, and most leave. Ask your host to renew or reinstall the certificate (Let's Encrypt certificates renew every 90 days, and a renewal can fail quietly).",
                    'items'       => [['label' => home_url('/'), 'url' => home_url('/')]],
                ];
            }
            return $findings;
        },
    ]);

    Site_MCP_Audit::check('php_version', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'PHP version',
        'run'      => function () {
            $version = Site_MCP_Security_Server::php_version();
            $end = Site_MCP_Security_Server::php_end_of_life($version);
            if (!$end || strtotime("$end 23:59:59 UTC") > time()) {
                return null;
            }
            $branch = implode('.', array_slice(explode('.', $version), 0, 2));
            $supported = array_keys(array_filter(Site_MCP_Security_Server::PHP_END_OF_LIFE, function ($date) {
                return strtotime("$date 23:59:59 UTC") > time();
            }));
            return [
                'id'          => 'php_end_of_life',
                'title'       => "PHP $branch no longer gets security fixes",
                'explanation' => "The site runs on PHP $version. PHP $branch stopped getting security fixes on $end, so flaws found in it since then are never fixed. This is up to your host: ask them to move the site to " . ($supported ? 'PHP ' . end($supported) . ' (or at least ' . $supported[0] . ')' : 'a supported PHP version') . ', usually a setting in the hosting control panel. Check that the theme and plugins are up to date first; Site MCP\'s nightly updates and layout check help with that.',
                'items'       => ["PHP $version"],
            ];
        },
    ]);
});
