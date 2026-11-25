<?php
defined('ABSPATH') || exit;

/**
 * The settings behind Site Check's one-click security fixes. Each fix is a
 * switch stored here and enforced with hooks on every request, never an edit
 * to wp-config.php or .htaccess, so it can be undone from the same place.
 * The checks and the Fix buttons are in includes/audits/security-fixes.php.
 */
class Site_MCP_Hardening
{
    const OPTION = 'site_mcp_hardening';

    public static function boot()
    {
        if (self::on('disable_file_editing')) {
            self::block_code_editors();
        }
        if (self::on('disable_xmlrpc')) {
            self::block_xmlrpc();
        }
        if (self::on('block_user_enumeration')) {
            self::block_user_enumeration();
        }
        if (self::on('security_headers')) {
            self::send_security_headers();
        }
    }

    /** Fixes that are on: {fix id: unix time it was turned on}. */
    public static function applied()
    {
        $applied = get_option(self::OPTION, []);
        return is_array($applied) ? $applied : [];
    }

    public static function on($fix)
    {
        return isset(self::applied()[$fix]);
    }

    /** Turns a fix on or off. Returns false when it already was. */
    public static function set($fix, $on)
    {
        $applied = self::applied();
        if (isset($applied[$fix]) === (bool) $on) {
            return false;
        }
        if ($on) {
            $applied[$fix] = time();
        } else {
            unset($applied[$fix]);
        }
        update_option(self::OPTION, $applied); // Autoloaded: every request reads it.
        Site_MCP_Switch::purge_caches(); // Cached pages would still show the old behaviour.
        return true;
    }

    /**
     * Requests one of the site's own addresses as a logged-out visitor, so a
     * check sees what the outside world sees, including what other security
     * plugins or the server already block. Throws when the site can't reach
     * itself, so the check is reported as couldn't check.
     */
    public static function fetch($url, array $args = [])
    {
        $response = wp_remote_request($url, $args + ['method' => 'GET', 'timeout' => 15, 'redirection' => 0, 'cookies' => []]);
        if (is_wp_error($response)) {
            throw new Site_MCP_Error("WordPress couldn't load its own address to check ({$response->get_error_message()}). Ask your host to allow the site to request its own pages.");
        }
        return $response;
    }

    /* ---------- Code editors ---------- */

    /**
     * Closes wp-admin's Theme File Editor and Plugin File Editor, and their
     * save. Not with DISALLOW_FILE_EDIT or by taking away edit_themes and
     * edit_plugins: Site MCP's theme and feature tools need those, and they
     * keep a history of every change that the editors don't.
     */
    private static function block_code_editors()
    {
        $message = 'The theme and plugin code editors are turned off on this site. An administrator can turn them back on under Site Check → Security, in Fixes applied.';
        $refuse = function () use ($message) {
            wp_die(esc_html($message), 'Code editors are turned off', ['response' => 403, 'back_link' => true]);
        };
        add_action('load-theme-editor.php', $refuse);
        add_action('load-plugin-editor.php', $refuse);
        add_action('wp_ajax_edit-theme-plugin-file', function () use ($message) {
            wp_send_json_error(['code' => 'code_editors_off', 'message' => $message], 403);
        }, 0);
        add_action('admin_menu', function () {
            foreach (['themes.php', 'tools.php'] as $parent) {
                remove_submenu_page($parent, 'theme-editor.php');
            }
            foreach (['plugins.php', 'tools.php'] as $parent) {
                remove_submenu_page($parent, 'plugin-editor.php');
            }
        }, PHP_INT_MAX);
    }

    /* ---------- Security headers ---------- */

    /**
     * The headers the security_headers fix sends: no guessing file types, no
     * framing by other sites, only the domain (not the full address) passed
     * on to other sites, and on HTTPS sites, HTTPS only from now on.
     */
    public static function security_headers()
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options'        => 'SAMEORIGIN',
            'Referrer-Policy'        => 'strict-origin-when-cross-origin',
        ];
        if (str_starts_with(home_url(), 'https:') && str_starts_with(site_url(), 'https:')) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }
        return $headers;
    }

    /** On pages, wp-admin and the sign-in page, leaving any the server or another plugin already set. */
    private static function send_security_headers()
    {
        $send = function () {
            if (headers_sent()) {
                return;
            }
            $sent = array_map(function ($line) {
                return strtolower(trim(strtok($line, ':')));
            }, headers_list());
            foreach (self::security_headers() as $name => $value) {
                if (!in_array(strtolower($name), $sent, true)) {
                    header("$name: $value");
                }
            }
        };
        add_action('send_headers', $send);
        add_action('admin_init', $send);
        add_action('login_init', $send);
    }

    /* ---------- User enumeration ---------- */

    /**
     * Logged-out visitors can't turn user IDs into usernames: ?author=N is a
     * page not found instead of a redirect to /author/<username>/, and the
     * REST API's user list, the users sitemap and oEmbed's author link are
     * gone. Signed-in users keep them (the block editor lists authors).
     */
    private static function block_user_enumeration()
    {
        add_action('template_redirect', function () {
            if (isset($_GET['author']) && !is_user_logged_in()) {
                global $wp_query;
                $wp_query->set_404();
                status_header(404);
                nocache_headers();
                remove_action('template_redirect', 'redirect_canonical');
            }
        }, 1);
        add_filter('rest_request_before_callbacks', function ($response, $handler, $request) {
            if (!is_user_logged_in() && preg_match('#^/wp/v2/users(/|$)#', $request->get_route())) {
                return new WP_Error('rest_user_cannot_view', 'Sorry, you are not allowed to list users.', ['status' => rest_authorization_required_code()]);
            }
            return $response;
        }, 10, 3);
        add_filter('wp_sitemaps_add_provider', function ($provider, $name) {
            return $name === 'users' ? false : $provider;
        }, 10, 2);
        add_filter('oembed_response_data', function ($data) {
            unset($data['author_url']);
            return $data;
        });
    }

    /* ---------- XML-RPC ---------- */

    private static function block_xmlrpc()
    {
        if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
            status_header(403);
            nocache_headers();
            header('Content-Type: text/plain; charset=utf-8');
            echo 'XML-RPC is turned off on this site.';
            exit;
        }
        add_filter('xmlrpc_enabled', '__return_false');
        add_filter('xmlrpc_methods', '__return_empty_array');
        // Stop pointing visitors and bots at it.
        remove_action('wp_head', 'rsd_link');
        add_filter('wp_headers', function ($headers) {
            unset($headers['X-Pingback']);
            return $headers;
        });
    }
}
