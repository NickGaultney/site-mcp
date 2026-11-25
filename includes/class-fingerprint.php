<?php
defined('ABSPATH') || exit;

/**
 * The layout check. Before an update run, each key page is fetched as a
 * logged-out visitor and its structure recorded: status, the header, nav,
 * main and footer, counts of headings, links, images and forms, the length
 * of its text, whether its stylesheets and scripts load, PHP warnings, and
 * shortcodes or blocks that were left unrendered. After each update the
 * pages are fetched again and compared.
 *
 * A page that still returns 200 can be broken (a form plugin that stopped
 * working leaves "[fluentform id=3]" on the page), so the comparison looks at
 * the structure, not just the status. Counts and text length are compared
 * within a band, so the natural churn of a live site (one more post on the
 * home page, a rotating product) passes.
 */
class Site_MCP_Fingerprint
{
    /** Counts may move by this many, or by this share of the baseline, whichever is more. */
    const COUNT_SLACK = 5;
    const COUNT_SHARE = 0.5;
    /** Text may shrink to half or double, give or take this many characters. */
    const TEXT_SLACK = 500;

    /** How many of the most-visited pages (last 30 days, from Site MCP's analytics) are key pages. */
    const TOP_PAGES = 5;
    /** Blocks and shortcodes that put a form on a page: Fluent Forms, Contact Form 7, WPForms, Gravity Forms. */
    const FORMS = ['[fluentform', 'wp:fluentfom/', '[contact-form-7', 'wp:contact-form-7/', '[wpforms', 'wp:wpforms/', '[gravityform', 'wp:gravityforms/'];

    /**
     * Fingerprints every key page: ['taken' => timestamp, 'pages' => [path =>
     * fingerprint]]. $paths defaults to pages(), and then each fingerprint
     * also says why the page is a key page ('why').
     */
    public static function capture(?array $paths = null)
    {
        $pages = [];
        $assets = [];
        foreach ($paths === null ? self::pages() : array_fill_keys($paths, null) as $path => $why) {
            $pages[$path] = ($why ? ['why' => $why] : []) + self::take($path, $assets);
        }
        return ['taken' => time(), 'pages' => $pages];
    }

    /**
     * Fetches the baseline's pages again and compares them. Returns the
     * differences, [] if the site still looks the same: [{page, signal,
     * before, after, message}].
     */
    public static function check(array $baseline)
    {
        $now = self::capture(array_keys($baseline['pages']));
        return self::compare($baseline, $now);
    }

    /** The differences between two captures of the same pages; see check(). */
    public static function compare(array $before, array $after)
    {
        $out = [];
        foreach ($before['pages'] as $path => $page) {
            if (isset($after['pages'][$path])) {
                array_push($out, ...self::compare_page($path, $page, $after['pages'][$path]));
            }
        }
        return $out;
    }

    /**
     * The key pages, as [path => why]: the pages the health check loads after
     * every change (except the admin, which a logged-out visitor can't see),
     * the most-visited pages, the cart, the checkout and a page with a form.
     */
    public static function pages()
    {
        $pages = [];
        $add = function ($path, $why) use (&$pages) {
            if ($path && !isset($pages[$path])) {
                $pages[$path] = $why;
            }
        };
        foreach (Site_MCP_Code::theme()->check_paths() as $path) {
            if (!preg_match('#^/?wp-admin(/|$)#', $path)) {
                $add($path, 'checked after every change');
            }
        }
        foreach (self::most_visited() as $path) {
            $add($path, 'one of the ' . self::TOP_PAGES . ' most-visited pages');
        }
        $store = (array) get_option('fluent_cart_store_settings', []);
        foreach (['cart', 'checkout'] as $which) {
            $id = (int) ($store["{$which}_page_id"] ?? 0) ?: (int) get_option("woocommerce_{$which}_page_id");
            if ($id && get_post_status($id) === 'publish') {
                $add(wp_make_link_relative(get_permalink($id)), "the $which");
            }
        }
        $add(self::form_page(), 'a page with a form');
        /** Filters the key pages: [path => why]. */
        return (array) apply_filters('site_mcp_fingerprint_pages', $pages);
    }

    private static function most_visited()
    {
        global $wpdb;
        [$from, $to] = Site_MCP_Analytics::dates('30d');
        $table = Site_MCP_Analytics::table();
        $suppress = $wpdb->suppress_errors(); // The table is missing if analytics was never installed.
        $paths = $wpdb->get_col($wpdb->prepare("SELECT path FROM $table WHERE day BETWEEN %s AND %s AND type = 'pageview' AND label <> '404' GROUP BY path ORDER BY COUNT(*) DESC, path LIMIT %d", $from, $to, self::TOP_PAGES));
        $wpdb->suppress_errors($suppress);
        return $paths;
    }

    /** The most recently changed published page (or post) with a form on it, or null. */
    private static function form_page()
    {
        global $wpdb;
        $like = implode(' OR ', array_fill(0, count(self::FORMS), 'post_content LIKE %s'));
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM $wpdb->posts WHERE post_status = 'publish' AND post_type IN ('page', 'post') AND ($like) ORDER BY post_type = 'page' DESC, post_modified_gmt DESC LIMIT 1",
            array_map(function ($needle) use ($wpdb) {
                return '%' . $wpdb->esc_like($needle) . '%';
            }, self::FORMS)
        ));
        return $id ? wp_make_link_relative(get_permalink($id)) : null;
    }

    /* ---------- One page ---------- */

    /**
     * One page's fingerprint. $assets caches the status of stylesheets and
     * scripts already fetched, since most pages share them.
     */
    public static function take($path, array &$assets = [])
    {
        $response = wp_remote_get(add_query_arg('site_mcp_nocache', wp_rand(), self::url($path)), ['timeout' => 20, 'redirection' => 3, 'cookies' => []]);
        $status = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $html = is_wp_error($response) ? '' : wp_remote_retrieve_body($response);
        $type = is_wp_error($response) ? '' : (string) wp_remote_retrieve_header($response, 'content-type');
        if (!str_contains($type, 'html')) {
            return ['status' => $status];
        }
        return ['status' => $status] + self::read($html, $assets);
    }

    /** What the fingerprint records about an HTML page. */
    private static function read($html, array &$assets)
    {
        $html = (string) $html;
        $visible = preg_replace('#<(script|style|svg|noscript|template|textarea)\b.*?</\1>#si', ' ', $html);
        $visible = preg_replace('#<!--.*?-->#s', ' ', $visible);
        $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(wp_strip_all_tags($visible), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $has = function ($tag, $role) use ($visible) {
            return (bool) preg_match('#<' . $tag . '\b|\brole=["\']' . $role . '["\']#i', $visible);
        };
        return [
            'header'     => $has('header', 'banner'),
            'nav'        => $has('nav', 'navigation'),
            'main'       => $has('main', 'main'),
            'footer'     => $has('footer', 'contentinfo'),
            'headings'   => preg_match_all('#<h[1-6]\b#i', $visible),
            'links'      => preg_match_all('#<a\s[^>]*href=#i', $visible),
            'images'     => preg_match_all('#<img\b#i', $visible),
            'forms'      => preg_match_all('#<form\b#i', $visible),
            'text'       => mb_strlen($text),
            'css'        => self::assets($html, 'css', $assets),
            'js'         => self::assets($html, 'js', $assets),
            'php'        => self::php_errors($text),
            'unrendered' => self::unrendered($html, $text),
        ];
    }

    /**
     * The page's own stylesheets or scripts (those on this site): how many,
     * and which fail to load, as ["path: status"].
     */
    private static function assets($html, $kind, array &$cache)
    {
        $pattern = $kind === 'css' ? '#<link\s[^>]*>#i' : '#<script\s[^>]*>#i';
        preg_match_all($pattern, $html, $m);
        $host = wp_parse_url(home_url(), PHP_URL_HOST);
        $files = [];
        foreach ($m[0] as $tag) {
            if ($kind === 'css' && !preg_match('#\brel=["\']?stylesheet#i', $tag)) {
                continue;
            }
            if (!preg_match('#\b' . ($kind === 'css' ? 'href' : 'src') . '=(["\'])(.*?)\1#i', $tag, $src)) {
                continue;
            }
            $url = html_entity_decode($src[2], ENT_QUOTES);
            if (str_starts_with($url, '//')) {
                $url = (is_ssl() ? 'https:' : 'http:') . $url;
            } elseif (str_starts_with($url, '/')) {
                $url = home_url($url);
            }
            if (wp_parse_url($url, PHP_URL_HOST) === $host) {
                $files[strtok($url, '?#')] = $url;
            }
        }
        $broken = [];
        foreach ($files as $file => $url) {
            if (!isset($cache[$file])) {
                $response = wp_remote_get($url, ['timeout' => 10, 'redirection' => 3, 'cookies' => [], 'limit_response_size' => 1024]);
                $cache[$file] = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            }
            if ($cache[$file] === 0 || $cache[$file] >= 400) {
                $broken[] = wp_make_link_relative($file) . ': ' . ($cache[$file] ?: 'no answer');
            }
        }
        sort($broken);
        return ['files' => count($files), 'broken' => $broken];
    }

    /** PHP errors, warnings and notices printed into the page. */
    private static function php_errors($text)
    {
        preg_match_all('#\b(Fatal error|Parse error|Warning|Notice|Deprecated|Recoverable fatal error)\s*:\s+.{1,300}? on line \d+#', $text, $m);
        $out = array_values(array_unique($m[0]));
        if (stripos($text, 'There has been a critical error') !== false) {
            $out[] = 'There has been a critical error on this website.';
        }
        sort($out);
        return $out;
    }

    /**
     * Shortcodes showing as text, and block markup that was printed instead of
     * rendered. Shortcode names are lower case, which leaves out most
     * bracketed text in copy ("[Photo: Jane]"); what's left is compared with
     * the baseline, so text that was always there doesn't count.
     */
    private static function unrendered($html, $text)
    {
        preg_match_all('#\[/?[a-z][a-z0-9_-]*(?:\s[^\[\]]{0,200})?\]#', $text, $m);
        $out = $m[0];
        preg_match_all('#<!--\s*wp:([a-z0-9/-]+)#i', $html, $m);
        foreach ($m[1] as $block) {
            $out[] = "<!-- wp:$block -->";
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    private static function url($path)
    {
        if (preg_match('#^/?wp-json(/(.*))?$#', $path, $m)) {
            return rest_url($m[2] ?? '');
        }
        return str_starts_with($path, 'http') ? $path : home_url('/' . ltrim($path, '/'));
    }

    /* ---------- Comparing ---------- */

    /** The differences on one page, by signal, ignoring what changes naturally. */
    private static function compare_page($path, array $before, array $after)
    {
        $out = [];
        $flag = function ($signal, $was, $now, $message) use ($path, &$out) {
            $out[] = ['page' => $path, 'signal' => $signal, 'before' => $was, 'after' => $now, 'message' => $message];
        };
        if ($before['status'] !== $after['status']) {
            $flag('status', $before['status'], $after['status'], "$path now answers " . ($after['status'] ?: 'nothing') . " instead of {$before['status']}.");
        }
        if (!isset($before['header'], $after['header'])) {
            return $out; // Not an HTML page (the REST API index), or no longer one: the status says enough.
        }
        foreach (['header', 'nav', 'main', 'footer'] as $part) {
            if ($before[$part] && !$after[$part]) {
                $flag($part, true, false, "The page's $part is missing on $path.");
            }
        }
        foreach (['headings', 'links', 'images', 'forms'] as $count) {
            $was = $before[$count];
            $now = $after[$count];
            // Losing every heading, link or form is never natural; the one image of the newest post can be.
            if (($was > 0 && $now === 0 && $count !== 'images') || abs($now - $was) > max(self::COUNT_SLACK, $was * self::COUNT_SHARE)) {
                $flag($count, $was, $now, "$path has $now $count instead of $was.");
            }
        }
        if ($after['text'] < $before['text'] / 2 - self::TEXT_SLACK || $after['text'] > $before['text'] * 2 + self::TEXT_SLACK) {
            $flag('text', $before['text'], $after['text'], "$path has {$after['text']} characters of text instead of {$before['text']}.");
        }
        foreach (['css' => 'stylesheet', 'js' => 'script'] as $kind => $name) {
            $new = array_values(array_diff($after[$kind]['broken'], $before[$kind]['broken']));
            if ($new) {
                $flag($kind, $before[$kind]['broken'], $after[$kind]['broken'], sprintf(_n('A %s on %s doesn\'t load: %s.', '%2$s has %4$d %1$ss that don\'t load: %3$s.', count($new)), $name, $path, implode(', ', $new), count($new)));
            }
        }
        foreach (['php' => 'PHP errors or warnings', 'unrendered' => 'unrendered shortcodes or blocks'] as $list => $what) {
            $new = array_values(array_diff($after[$list], $before[$list]));
            if ($new) {
                $flag($list, $before[$list], $after[$list], "$path shows $what: " . implode(' ', $new));
            }
        }
        return $out;
    }
}
