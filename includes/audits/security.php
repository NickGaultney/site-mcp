<?php
defined('ABSPATH') || exit;

/* The Security tab on Site Check, and the security checks that look at the site's own settings and accounts. */

add_action('site_mcp_site_check_tabs', function () {
    Site_MCP_Site_Check::tab('security', [
        'label'   => 'Security',
        'order'   => 40,
        'section' => 'security',
        'render'  => function ($key) {
            Site_MCP_Site_Check::findings('security', $key);
            Site_MCP_Vulnerabilities::credit_card();
        },
    ]);
});

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('debug_mode', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Debug mode and error messages',
        'run'      => function () {
            $debug = defined('WP_DEBUG') && WP_DEBUG;
            // In a web request PHP's own setting is the truth (WordPress sets it from WP_DEBUG_DISPLAY).
            // WP-CLI sets it for the terminal, so there only the constants tell.
            $shown = defined('WP_CLI') && WP_CLI
                ? $debug && (!defined('WP_DEBUG_DISPLAY') || WP_DEBUG_DISPLAY)
                : in_array(strtolower((string) ini_get('display_errors')), ['1', 'on', 'true', 'yes', 'stdout'], true);
            $log = $debug && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG
                ? ' Errors are also being written to ' . (is_string(WP_DEBUG_LOG) ? WP_DEBUG_LOG : 'wp-content/debug.log') . ', which can grow large and, inside the website\'s folder, may be downloadable.'
                : '';
            if ($shown) {
                return [
                    'id'          => 'errors_displayed',
                    'title'       => 'Error messages are shown to visitors',
                    'explanation' => 'When something goes wrong, PHP\'s error messages appear on the page for anyone to read. They can reveal file paths and plugin details that help an attacker, and they make the site look broken to customers. '
                        . ($debug
                            ? 'WordPress debug mode (WP_DEBUG in wp-config.php) is on, which turns them on. Turn debug mode off, or set WP_DEBUG_DISPLAY to false so errors are logged instead of shown.'
                            : 'The server\'s PHP setting display_errors is on. Ask your host to turn it off.')
                        . $log,
                ];
            }
            if ($debug) {
                return [
                    'title'       => 'Debug mode is on',
                    'explanation' => 'WordPress debug mode (WP_DEBUG in wp-config.php) is meant for building a site, not for running it: it records every notice and slows pages a little. Error messages aren\'t shown to visitors, but turn it off when testing is finished.' . $log,
                ];
            }
            return null;
        },
    ]);

    Site_MCP_Audit::check('file_editing', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Code editors in wp-admin',
        'run'      => function () {
            if ((defined('DISALLOW_FILE_EDIT') && DISALLOW_FILE_EDIT) || !wp_is_file_mod_allowed('capability_edit_themes') || Site_MCP_Hardening::on('disable_file_editing')) {
                return null;
            }
            return [
                'title'       => 'Plugin and theme code can be edited from wp-admin',
                'explanation' => 'WordPress\'s built-in code editors (Appearance → Theme File Editor and Plugins → Plugin File Editor) let anyone signed in as an administrator change the site\'s PHP code. If an administrator\'s password is ever stolen, they are the quickest way to take over the site, and a typing mistake in them can take the site down with no undo. Site MCP\'s theme and feature tools don\'t use them, and keep a history of every change.',
                'fix'         => 'disable_file_editing',
            ];
        },
    ]);

    Site_MCP_Audit::check('admin_username', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'No account named "admin"',
        'run'      => function () {
            $user = get_user_by('login', 'admin');
            if (!$user) {
                return null;
            }
            $admin = user_can($user, 'manage_options');
            return [
                'severity'    => $admin ? 'warning' : 'info',
                'title'       => $admin ? 'An administrator is named "admin"' : 'An account is named "admin"',
                'explanation' => 'Attackers trying to guess passwords start with the username "admin", so this account only needs its password guessed. Create a new account with a different username and the same role, sign in with it, then delete "admin" and give its posts to the new account.',
                'items'       => [['label' => $user->user_login . ($user->display_name !== $user->user_login ? " ({$user->display_name})" : ''), 'url' => get_edit_user_link($user->ID)]],
            ];
        },
    ]);

    Site_MCP_Audit::check('too_many_admins', [
        'section'  => 'security',
        'severity' => 'warning',
        'title'    => 'Number of administrators',
        'run'      => function () {
            $max = 3;
            $admins = get_users(['role' => 'administrator', 'orderby' => 'login']);
            if (count($admins) <= $max) {
                return null;
            }
            return [
                'title'       => count($admins) . ' people have administrator access',
                'explanation' => "Every administrator can change anything on the site, including installing plugins, so each account is a way in if its password is stolen. Give people the lowest role that covers their work (Editor for writing and editing, Shop Manager for orders) and keep administrator access to $max people or fewer.",
                'items'       => array_map(function ($u) {
                    return ['label' => $u->display_name !== $u->user_login ? "{$u->display_name} ({$u->user_login})" : $u->user_login, 'url' => get_edit_user_link($u->ID)];
                }, $admins),
            ];
        },
    ]);
});
