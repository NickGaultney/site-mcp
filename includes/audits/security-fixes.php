<?php
defined('ABSPATH') || exit;

/*
 * Security checks that have a one-click fix, and the fixes. Each fix is a
 * Site_MCP_Hardening switch. The checks look at the site from outside, as a
 * visitor would, unless Site MCP's own switch is on, so something else that
 * already blocks the problem (another plugin, the server) counts too.
 * The code editors check is in security.php; its fix is here.
 */

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::fix('disable_file_editing', [
        'section' => 'security',
        'title'   => 'Turn off the code editors',
        'done'    => 'The code editors in wp-admin are turned off',
        'applied' => function () {
            return Site_MCP_Hardening::on('disable_file_editing');
        },
        'apply'   => function () {
            return Site_MCP_Hardening::set('disable_file_editing', true)
                ? 'Turned off the theme and plugin code editors in wp-admin. Site MCP\'s theme and feature tools still work.'
                : 'The code editors were already turned off.';
        },
        'undo'    => function () {
            return Site_MCP_Hardening::set('disable_file_editing', false)
                ? 'Turned the theme and plugin code editors in wp-admin back on.'
                : 'The code editors weren\'t turned off by Site Check.';
        },
    ]);

    Site_MCP_Audit::check('user_enumeration', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Usernames hidden from visitors',
        'run'      => function () {
            if (Site_MCP_Hardening::on('block_user_enumeration')) {
                return null;
            }
            $open = [];
            $user = get_users(['has_published_posts' => true, 'orderby' => 'ID', 'number' => 1])[0] ?? null;
            if ($user) {
                $response = Site_MCP_Hardening::fetch(add_query_arg('author', $user->ID, home_url('/')));
                $code = wp_remote_retrieve_response_code($response);
                $location = (string) wp_remote_retrieve_header($response, 'location');
                if (($code >= 300 && $code < 400 && str_contains($location, '/' . $user->user_nicename))
                    || ($code === 200 && str_contains(wp_remote_retrieve_body($response), 'author-' . $user->user_nicename))) {
                    $open[] = ['label' => "/?author={$user->ID} shows the username \"{$user->user_nicename}\"", 'url' => add_query_arg('author', $user->ID, home_url('/'))];
                }
            }
            $response = Site_MCP_Hardening::fetch(rest_url('wp/v2/users'));
            $listed = wp_remote_retrieve_response_code($response) === 200 ? json_decode(wp_remote_retrieve_body($response), true) : null;
            $slugs = is_array($listed) ? array_filter(array_column($listed, 'slug')) : [];
            if ($slugs) {
                $open[] = ['label' => 'The REST API lists ' . count($slugs) . ' ' . _n('username', 'usernames', count($slugs)) . ' (' . implode(', ', array_slice($slugs, 0, 5)) . (count($slugs) > 5 ? ', …' : '') . ')', 'url' => rest_url('wp/v2/users')];
            }
            if (!$open) {
                return null;
            }
            return [
                'title'       => 'Visitors can find out usernames',
                'explanation' => 'Anyone can learn the usernames of the people who post on this site, by visiting /?author=1, /?author=2 and so on, or from the REST API\'s list of users. With a username, guessing the password is all that is left to break in. Blocking this hides usernames from logged-out visitors only: author pages linked from posts keep working, and signed-in users and the block editor are unaffected.',
                'items'       => $open,
                'fix'         => 'block_user_enumeration',
            ];
        },
    ]);

    Site_MCP_Audit::fix('block_user_enumeration', [
        'section' => 'security',
        'title'   => 'Hide usernames from visitors',
        'done'    => 'Usernames are hidden from visitors',
        'applied' => function () {
            return Site_MCP_Hardening::on('block_user_enumeration');
        },
        'apply'   => function () {
            return Site_MCP_Hardening::set('block_user_enumeration', true)
                ? 'Usernames are now hidden from logged-out visitors: ?author= links show "page not found", and the REST API\'s user list and the users sitemap are off for them.'
                : 'Usernames were already hidden from visitors.';
        },
        'undo'    => function () {
            return Site_MCP_Hardening::set('block_user_enumeration', false)
                ? 'Visitors can see usernames again through ?author= links, the REST API\'s user list and the users sitemap.'
                : 'Usernames weren\'t hidden by Site Check.';
        },
    ]);

    Site_MCP_Audit::check('xmlrpc', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'XML-RPC',
        'run'      => function () {
            if (Site_MCP_Hardening::on('disable_xmlrpc')) {
                return null;
            }
            $response = Site_MCP_Hardening::fetch(site_url('xmlrpc.php'), [
                'method'  => 'POST',
                'headers' => ['Content-Type' => 'text/xml'],
                'body'    => '<?xml version="1.0"?><methodCall><methodName>system.listMethods</methodName><params></params></methodCall>',
            ]);
            $body = wp_remote_retrieve_body($response);
            if (wp_remote_retrieve_response_code($response) !== 200 || !str_contains($body, '<methodResponse') || str_contains($body, '<fault>')) {
                return null;
            }
            $jetpack = defined('JETPACK__VERSION');
            return [
                'title'       => 'XML-RPC is on',
                'explanation' => 'xmlrpc.php is an old way for apps to sign in and post to WordPress. Almost nothing uses it now, but attackers do: one request to it can try hundreds of passwords, and it can be used to make the site attack others. '
                    . ($jetpack
                        ? 'Jetpack is active, and it still needs XML-RPC to talk to WordPress.com, so leave it on, or block it at the server for everyone except WordPress.com.'
                        : 'Turn it off unless an app or service you use still needs it (Jetpack does). The WordPress mobile app works without it.'),
                'fix'         => $jetpack ? null : 'disable_xmlrpc',
            ];
        },
    ]);

    Site_MCP_Audit::fix('disable_xmlrpc', [
        'section' => 'security',
        'title'   => 'Turn off XML-RPC',
        'done'    => 'XML-RPC is turned off',
        'applied' => function () {
            return Site_MCP_Hardening::on('disable_xmlrpc');
        },
        'apply'   => function () {
            if (defined('JETPACK__VERSION')) {
                throw new Site_MCP_Error('Jetpack is active and needs XML-RPC to talk to WordPress.com, so it was left on.');
            }
            return Site_MCP_Hardening::set('disable_xmlrpc', true)
                ? 'Turned off XML-RPC: xmlrpc.php now refuses every request.'
                : 'XML-RPC was already turned off.';
        },
        'undo'    => function () {
            return Site_MCP_Hardening::set('disable_xmlrpc', false)
                ? 'Turned XML-RPC back on.'
                : 'XML-RPC wasn\'t turned off by Site Check.';
        },
    ]);

    Site_MCP_Audit::check('security_headers', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Security headers',
        'run'      => function () {
            if (Site_MCP_Hardening::on('security_headers')) {
                return null;
            }
            $response = Site_MCP_Hardening::fetch(home_url('/'), ['redirection' => 3]);
            $missing = array_keys(array_filter(Site_MCP_Hardening::security_headers(), function ($value, $name) use ($response) {
                return wp_remote_retrieve_header($response, $name) === '';
            }, ARRAY_FILTER_USE_BOTH));
            if (!$missing) {
                return null;
            }
            $why = [
                'X-Content-Type-Options'    => 'stops browsers treating an uploaded file as a different kind of file, such as running it as a script',
                'X-Frame-Options'           => 'stops other sites showing your pages inside theirs to trick visitors into clicking',
                'Referrer-Policy'           => 'tells other sites only your domain, not the full address of the page a visitor came from',
                'Strict-Transport-Security' => 'tells browsers to always use HTTPS for this site',
            ];
            return [
                'title'       => count($missing) === 1 ? 'A security header is missing' : count($missing) . ' security headers are missing',
                'explanation' => 'Security headers are short instructions sent with every page that tell browsers to turn on protections they leave off by default. The home page is sent without '
                    . implode('; ', array_map(function ($name) use ($why) {
                        return "$name, which {$why[$name]}";
                    }, $missing))
                    . '. Adding them is safe for almost every site; the one thing to know is that the site\'s pages can then no longer be shown inside another website\'s frame.',
                'items'       => $missing,
                'fix'         => 'security_headers',
            ];
        },
    ]);

    Site_MCP_Audit::fix('security_headers', [
        'section' => 'security',
        'title'   => 'Add the security headers',
        'done'    => 'Security headers are added to every page',
        'applied' => function () {
            return Site_MCP_Hardening::on('security_headers');
        },
        'apply'   => function () {
            return Site_MCP_Hardening::set('security_headers', true)
                ? 'Added the security headers (' . implode(', ', array_keys(Site_MCP_Hardening::security_headers())) . ') to the site\'s pages, wp-admin and the sign-in page.'
                : 'The security headers were already being added.';
        },
        'undo'    => function () {
            $hsts = isset(Site_MCP_Hardening::security_headers()['Strict-Transport-Security']);
            return Site_MCP_Hardening::set('security_headers', false)
                ? 'Stopped adding the security headers.' . ($hsts ? ' Browsers that already visited will keep using HTTPS only for this site for up to a year.' : '')
                : 'The security headers weren\'t being added by Site Check.';
        },
    ]);
});
