<?php
defined('ABSPATH') || exit;

/*
 * The SEO checks that need the whole site, not a sample: broken internal links, from a crawl
 * spread over many requests, and the missing pages visitors hit most, from Site MCP's analytics.
 */

/**
 * Walks the site as a visitor would, following its internal links and its
 * sitemap, and records which addresses don't load. Fetching a whole site
 * doesn't fit in one request on a shared host, so the crawl does a few
 * addresses each time WP-Cron or the hub wakes the site, keeps its place in
 * an option, and stops at a fixed number of addresses. The checks only read
 * the last finished crawl, so running them stays quick. It never works while
 * the nightly update run or audits are going, so it doesn't load the site
 * mid-update.
 */
class Site_MCP_Seo_Crawl
{
    /** {current: the crawl in progress or null, last: the last finished one or null} (autoload off). */
    const OPTION = 'site_mcp_seo_crawl';
    const LOCK = 'site_mcp_seo_crawl.lock';
    /** WP-Cron's turn at the crawl, for sites the hub doesn't wake. */
    const HOOK = 'site_mcp_seo_crawl';
    /** A new crawl starts this long after the last one did, unless a run of the SEO checks starts one first. */
    const EVERY = DAY_IN_SECONDS;
    /** The most addresses one crawl fetches; each wake-up's share (addresses and seconds); one address's timeout. */
    const LIMITS = ['urls' => 300, 'per_tick' => 20, 'seconds' => 15];
    const TIMEOUT = 10;
    /** Seconds to the first byte of a page, and its weight in bytes (HTML and images), over which it's slow. */
    const SLOW = 0.8;
    const HEAVY = 3000000;
    /** Pages that link to a broken address, kept per address. */
    const SOURCES = 3;

    public static function boot()
    {
        add_action(self::HOOK, [__CLASS__, 'work']);
        add_action('site_mcp_tick', [__CLASS__, 'work'], 20); // After the update run's turn, which comes first.
        // Running the SEO checks (by hand, or after the nightly update run) starts a fresh crawl for next time.
        add_action('site_mcp_audit_start', function ($section) {
            if ($section === 'seo' && !self::state()['current']) {
                self::start();
            }
        });
        add_action('init', function () {
            if (!wp_next_scheduled(self::HOOK)) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::HOOK);
            }
        });
        register_deactivation_hook(SITE_MCP_FILE, function () {
            return wp_unschedule_hook(self::HOOK);
        });
    }

    public static function limits()
    {
        /** The crawl's size: urls (per crawl), per_tick (addresses per wake-up) and seconds (per wake-up). */
        return array_map('intval', apply_filters('site_mcp_seo_crawl_limits', self::LIMITS));
    }

    public static function state()
    {
        wp_cache_delete(self::OPTION, 'options');
        $state = get_option(self::OPTION);
        return (is_array($state) ? $state : []) + ['current' => null, 'last' => null];
    }

    private static function save(array $state)
    {
        update_option(self::OPTION, $state, false);
    }

    /**
     * Begins a new crawl from the home page and the sitemap, and looks again at the missing pages
     * visitors hit most, in case they have been redirected since. The last finished crawl is kept
     * for the checks until this one is done.
     */
    public static function start()
    {
        $state = self::state();
        $home = self::normalise(home_url('/'));
        $state['current'] = [
            'started' => time(),
            'queue'   => [[$home, 'page'], ['', 'sitemaps'], ['', 'probes']],
            'urls'    => [$home => []],
            'probes'  => [],
            'done'    => 0,
            'more'    => 0,
        ];
        self::save($state);
    }

    /** One wake-up's share of the crawl: starts one when it's due, then fetches addresses until this turn's limits. */
    public static function work()
    {
        /** The update run, or the nightly audits, in progress: they have the site to themselves. */
        if (apply_filters('site_mcp_tick_running', false)) {
            return;
        }
        $state = self::state();
        if (!$state['current'] && time() - (int) ($state['last']['started'] ?? 0) < self::EVERY) {
            return;
        }
        if (!self::lock()) {
            return;
        }
        try {
            if (!self::state()['current']) {
                self::start();
            }
            self::advance();
        } finally {
            delete_option(self::LOCK);
        }
    }

    private static function lock()
    {
        if (add_option(self::LOCK, time(), '', false)) {
            return true;
        }
        wp_cache_delete(self::LOCK, 'options');
        if (time() - (int) get_option(self::LOCK) < 5 * MINUTE_IN_SECONDS) {
            return false;
        }
        delete_option(self::LOCK); // Left by a request that died.
        return add_option(self::LOCK, time(), '', false);
    }

    private static function advance()
    {
        Site_MCP_Health::$exempt = true; // Slow by design.
        $limit = (int) ini_get('max_execution_time');
        if ($limit && $limit < 120 && function_exists('set_time_limit')) {
            @set_time_limit(120); // The last fetch of a turn may take its full timeout.
        }
        $limits = self::limits();
        $until = microtime(true) + $limits['seconds'];
        $state = self::state();
        $crawl = $state['current'];
        for ($n = 0; $crawl['queue'] && $n < $limits['per_tick'] && microtime(true) < $until; $n++) {
            [$url, $kind] = array_shift($crawl['queue']);
            self::visit($crawl, $url, $kind, $limits['urls']);
            if (isset($crawl['urls'][$url])) {
                $crawl['done']++; // An address of the site, not a step such as finding the sitemaps.
            }
        }
        if (!$crawl['queue']) {
            $state['last'] = self::summary($crawl);
            $state['current'] = null;
        } else {
            $state['current'] = $crawl;
        }
        self::save($state);
    }

    /** Fetches one address and queues what it leads to. */
    private static function visit(array &$crawl, $url, $kind, $max)
    {
        if ($kind === 'sitemaps') {
            foreach (self::sitemaps() as $sitemap) {
                self::queue($crawl, $sitemap, 'sitemap', null, '', $max);
            }
            return;
        }
        if ($kind === 'probes') {
            foreach (Site_MCP_Analytics::enabled() ? Site_MCP_Seo_Not_Found::top(false) : [] as $missing) {
                $crawl['queue'][] = [$missing['path'], 'probe'];
            }
            return;
        }
        if ($kind === 'probe') {
            $response = wp_remote_get(home_url($url), ['timeout' => self::TIMEOUT, 'redirection' => 0, 'cookies' => [], 'limit_response_size' => 1024]);
            $crawl['probes'][$url] = [is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response), time()];
            return;
        }
        $file = $kind === 'file';
        [$response, $ttfb] = self::fetch($url, $file ? 'HEAD' : 'GET');
        if (!is_wp_error($response) && $file && (int) wp_remote_retrieve_response_code($response) === 405) {
            $response = wp_remote_get($url, ['timeout' => self::TIMEOUT, 'redirection' => 5, 'cookies' => [], 'limit_response_size' => 1024]);
        }
        if (is_wp_error($response)) {
            $crawl['urls'][$url]['status'] = 0;
            return;
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $crawl['urls'][$url]['status'] = $status;
        if ($status !== 200 || $file) {
            return;
        }
        $body = wp_remote_retrieve_body($response);
        if ($kind === 'sitemap') {
            preg_match_all('#<(sitemap|url)\b[^>]*>.*?<loc>\s*(.*?)\s*</loc>#si', $body, $m, PREG_SET_ORDER);
            foreach ($m as [, $tag, $loc]) {
                self::queue($crawl, html_entity_decode($loc, ENT_QUOTES | ENT_XML1), strtolower($tag) === 'sitemap' ? 'sitemap' : 'page', $url, '', $max);
            }
            return;
        }
        if (!str_contains(strtolower(implode(',', (array) wp_remote_retrieve_header($response, 'content-type'))), 'html')) {
            return;
        }
        $html = preg_replace(['#<!--.*?-->#s', '#<(script|style|noscript|template)\b[^>]*>.*?</\1>#si'], '', $body);
        self::measure($crawl, $url, $ttfb, strlen($body), $html);
        preg_match_all('#<a\b([^>]*)>(.*?)</a>#si', $html, $m, PREG_SET_ORDER);
        foreach ($m as [, $attrs, $text]) {
            if (!preg_match('#\bhref\s*=\s*(["\'])(.*?)\1#si', $attrs, $href)) {
                continue;
            }
            $target = self::internal(html_entity_decode($href[2], ENT_QUOTES), $url);
            if ($target !== null) {
                $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                self::queue($crawl, $target, self::is_file($target) ? 'file' : 'page', $url, $text, $max);
            }
        }
    }

    /**
     * [response, seconds to the first byte of the answer]. The time comes from curl when WordPress
     * uses it (for the last hop of any redirects), else it's the time the whole request took.
     */
    private static function fetch($url, $method = 'GET')
    {
        $info = null;
        $grab = function ($headers, $curl = null) use (&$info) {
            $info = $curl;
        };
        add_action('requests-curl.after_request', $grab, 10, 2);
        $start = microtime(true);
        $response = wp_remote_request($url, ['method' => $method, 'timeout' => self::TIMEOUT, 'redirection' => 5, 'cookies' => []]);
        $took = microtime(true) - $start;
        remove_action('requests-curl.after_request', $grab, 10);
        return [$response, isset($info['starttransfer_time']) ? (float) $info['starttransfer_time'] : $took];
    }

    /**
     * Records a page that is slow to answer or heavy: its time to first byte (the better of two
     * tries, so one busy moment doesn't count), and its weight, the HTML plus the images it shows
     * that are files on this site (their sizes are read from disk, not downloaded).
     */
    private static function measure(array &$crawl, $url, $ttfb, $bytes, $html)
    {
        if ($ttfb > self::SLOW) {
            $ttfb = min($ttfb, self::fetch($url)[1]);
        }
        $images = [];
        preg_match_all('#<img\b[^>]*?\bsrc\s*=\s*(["\'])(.*?)\1#si', $html, $m);
        foreach (array_unique($m[2]) as $src) {
            $file = self::local_file(WP_Http::make_absolute_url(html_entity_decode($src, ENT_QUOTES), $url));
            if ($file) {
                $images[wp_basename($file)] = filesize($file);
            }
        }
        $weight = $bytes + array_sum($images);
        if ($ttfb > self::SLOW || $weight > self::HEAVY) {
            arsort($images);
            $crawl['pages'][$url] = ['ttfb' => round($ttfb, 2), 'weight' => $weight, 'images' => array_slice($images, 0, 3, true)];
        }
    }

    /** The file on disk behind a URL on this site (uploads, themes, plugins, WordPress), or null. */
    private static function local_file($url)
    {
        $url = self::normalise($url);
        if ($url === null) {
            return null;
        }
        $path = rawurldecode((string) wp_parse_url($url, PHP_URL_PATH));
        $roots = [(string) wp_parse_url(content_url('/'), PHP_URL_PATH) => WP_CONTENT_DIR . '/', (string) wp_parse_url(site_url('/'), PHP_URL_PATH) => ABSPATH];
        foreach ($roots as $prefix => $dir) {
            if (str_starts_with($path, $prefix)) {
                $file = realpath($dir . substr($path, strlen($prefix)));
                return $file && is_file($file) && str_starts_with($file, (string) realpath($dir)) ? $file : null;
            }
        }
        return null;
    }

    /** Remembers a link to $url from $from, and queues $url the first time it's seen, while the crawl has room. */
    private static function queue(array &$crawl, $url, $kind, $from, $text, $max)
    {
        $url = self::normalise($url);
        if ($url === null) {
            return;
        }
        if (!isset($crawl['urls'][$url])) {
            if (count($crawl['urls']) >= $max) {
                $crawl['more']++;
                return;
            }
            $crawl['urls'][$url] = [];
            $crawl['queue'][] = [$url, $kind];
        }
        $sources = $crawl['urls'][$url]['from'] ?? [];
        if ($from !== null && count($sources) < self::SOURCES && !in_array($from, array_column($sources, 0), true)) {
            $crawl['urls'][$url]['from'][] = [$from, mb_substr($text, 0, 80)];
        }
    }

    /** What a finished crawl leaves for the checks: the broken addresses and what links to them. */
    private static function summary(array $crawl)
    {
        $broken = [];
        foreach ($crawl['urls'] as $url => $u) {
            if (isset($u['status']) && self::is_broken($u['status']) && !empty($u['from'])) {
                $broken[$url] = ['status' => $u['status'], 'from' => $u['from']];
            }
        }
        return ['started' => $crawl['started'], 'finished' => time(), 'checked' => $crawl['done'], 'limit' => self::limits()['urls'], 'more' => $crawl['more'] > 0, 'broken' => $broken, 'probes' => $crawl['probes'] ?? [], 'pages' => $crawl['pages'] ?? []];
    }

    /** Not found, gone, a server error or no answer. A page that needs signing in (401, 403) isn't broken for the people it's for. */
    private static function is_broken($status)
    {
        return $status === 0 || $status === 404 || $status === 410 || $status >= 500;
    }

    /** The sitemaps robots.txt lists, or else the usual addresses of WordPress's, Yoast's and Rank Math's. */
    private static function sitemaps()
    {
        $robots = wp_remote_get(home_url('/robots.txt'), ['timeout' => self::TIMEOUT, 'cookies' => []]);
        if (!is_wp_error($robots) && wp_remote_retrieve_response_code($robots) === 200 && preg_match_all('/^\s*sitemap:\s*(\S+)/mi', wp_remote_retrieve_body($robots), $m)) {
            return array_slice(array_unique($m[1]), 0, 5);
        }
        $urls = [home_url('/sitemap_index.xml')];
        if (function_exists('wp_sitemaps_get_server') && wp_sitemaps_get_server()->sitemaps_enabled()) {
            array_unshift($urls, get_sitemap_url('index'));
        }
        return $urls;
    }

    /** $href, from the page at $base, as an address on this site worth checking; null for other sites, admin screens and the like. */
    private static function internal($href, $base)
    {
        $href = trim($href);
        if ($href === '' || $href[0] === '#' || preg_match('/^(mailto|tel|javascript|data|sms):/i', $href)) {
            return null;
        }
        return self::normalise(WP_Http::make_absolute_url($href, $base));
    }

    /**
     * $url without its #fragment, with the home page's scheme, or null if it isn't a page of this
     * site worth fetching: another host, wp-admin, logging in, the REST API, or an address with a
     * query string (filters, sorting and "add to cart" links can make endless addresses).
     */
    private static function normalise($url)
    {
        $parts = wp_parse_url($url);
        $home = wp_parse_url(home_url('/'));
        if (!$parts || empty($parts['host']) || strtolower($parts['host']) !== strtolower($home['host']) || ($parts['port'] ?? null) !== ($home['port'] ?? null) || isset($parts['query'])) {
            return null;
        }
        $path = $parts['path'] ?? '/';
        $base = rtrim($home['path'] ?? '', '/');
        if (!str_starts_with($path, $base . '/') || preg_match('#^' . preg_quote($base, '#') . '/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php)#', $path)) {
            return null;
        }
        return $home['scheme'] . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '') . $path;
    }

    /** Uploads, theme and plugin files, and anything with a file extension other than a page's: checked without downloading. */
    private static function is_file($url)
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        return str_contains($path, '/wp-content/') || str_contains($path, '/wp-includes/') || preg_match('#\.(?!html?$|php$)[a-z0-9]{2,5}$#i', $path);
    }

    /**
     * The last finished crawl, or a Site_MCP_Error saying why there isn't one yet,
     * so a check that needs it is listed under "Couldn't check".
     */
    public static function results()
    {
        $state = self::state();
        if ($state['last']) {
            return $state['last'];
        }
        $done = (int) ($state['current']['done'] ?? 0);
        throw new Site_MCP_Error('The site is being checked a few pages at a time in the background, and the results show here once it has been round the whole site'
            . ($done ? " ($done addresses so far)" : '') . '. That usually takes an hour or two.');
    }

    /** A finding's item for a page on this site: its title and edit link when it's a post, else its address. */
    public static function item($url, $detail)
    {
        $id = url_to_postid($url);
        if ($id && ($post = get_post($id))) {
            return ['label' => (wp_specialchars_decode(get_the_title($post), ENT_QUOTES) ?: '(no title)') . ": $detail", 'url' => $url, 'edit' => get_edit_post_link($id, 'raw'), 'post_id' => $id];
        }
        return ['label' => self::path($url) . ": $detail", 'url' => $url];
    }

    /** $url as a path on this site, for showing. */
    public static function path($url)
    {
        $home = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        return $home !== '' && str_starts_with($path, $home) ? (substr($path, strlen($home)) ?: '/') : ($path ?: '/');
    }

    public static function megabytes($bytes)
    {
        return round($bytes / 1000000, 1) . ' MB';
    }

    /** What went wrong at a broken address, in words. */
    public static function problem($status)
    {
        return match (true) {
            $status === 0   => "doesn't load",
            $status === 404 => 'not found',
            $status === 410 => 'gone',
            default         => "server error $status",
        };
    }
}

Site_MCP_Seo_Crawl::boot();

/**
 * The missing addresses visitors land on most, from the analytics script's
 * 404 page views, each with the page it most likely meant: the published
 * page or post whose address shares the most words with it.
 */
class Site_MCP_Seo_Not_Found
{
    const DAYS = 30;
    const LIMIT = 10;
    /** Fewer visits than this in DAYS is probably a one-off typo. */
    const MIN_VISITS = 2;
    /** How much of two addresses' words must be shared for one to stand in for the other (Dice coefficient). */
    const MATCH = 0.5;

    /**
     * [{path, visits}], most visited first, leaving out addresses that are pages now, and (if
     * $answered) those the last crawl found answering, with a redirect or a page, after their last 404.
     */
    public static function top($answered = true)
    {
        global $wpdb;
        $t = Site_MCP_Analytics::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT path, COUNT(*) visits, MAX(created) last FROM $t WHERE day >= %s AND type = 'pageview' AND label = '404' GROUP BY path HAVING visits >= %d ORDER BY visits DESC, path LIMIT %d",
            wp_date('Y-m-d', time() - (self::DAYS - 1) * DAY_IN_SECONDS),
            self::MIN_VISITS,
            self::LIMIT * 2
        ), ARRAY_A);
        $probes = $answered ? (Site_MCP_Seo_Crawl::state()['last']['probes'] ?? []) : [];
        $top = [];
        foreach ($rows as $row) {
            [$status, $when] = $probes[$row['path']] ?? [0, 0];
            if ($status >= 200 && $status < 400 && $when >= strtotime($row['last'] . ' UTC')) {
                continue;
            }
            if (!url_to_postid(home_url($row['path']))) {
                $top[] = ['path' => $row['path'], 'visits' => (int) $row['visits']];
            }
        }
        return array_slice($top, 0, self::LIMIT);
    }

    /** The published post or page that $path most likely meant, or null. */
    public static function suggest($path)
    {
        global $wpdb;
        $segments = array_values(array_filter(explode('/', trim(rawurldecode($path), '/')), 'strlen'));
        $slug = sanitize_title(preg_replace('/\.(html?|php|aspx?)$/i', '', (string) end($segments)));
        $words = self::words($slug);
        if (!$words) {
            return null;
        }
        $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment']));
        $like = implode(' OR ', array_map(function ($w) use ($wpdb) {
            return $wpdb->prepare('post_name LIKE %s', '%' . $wpdb->esc_like($w) . '%');
        }, $words));
        $in = implode(', ', array_map(function ($type) use ($wpdb) {
            return $wpdb->prepare('%s', $type);
        }, $types));
        $best = null;
        $score = self::MATCH;
        foreach ($wpdb->get_results("SELECT ID, post_name FROM $wpdb->posts WHERE post_status = 'publish' AND post_type IN ($in) AND ($like) LIMIT 200") as $row) {
            $theirs = self::words($row->post_name);
            $dice = 2 * count(array_intersect($words, $theirs)) / (count($words) + count($theirs));
            if ($dice > $score || ($dice === $score && $best === null)) {
                [$best, $score] = [(int) $row->ID, $dice];
            }
        }
        return $best ? get_post($best) : null;
    }

    private static function words($slug)
    {
        return array_values(array_unique(array_filter(explode('-', $slug), function ($w) {
            return strlen($w) >= 3 || ctype_digit($w);
        })));
    }
}

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('broken_links', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Links between pages work',
        'run'      => function () {
            $crawl = Site_MCP_Seo_Crawl::results();
            $pages = [];
            foreach ($crawl['broken'] as $url => $broken) {
                foreach ($broken['from'] as [$from, $text]) {
                    $pages[$from][] = ($text !== '' ? "“{$text}” → " : '') . Site_MCP_Seo_Crawl::path($url) . ' (' . Site_MCP_Seo_Crawl::problem($broken['status']) . ')';
                }
            }
            if (!$pages) {
                return null;
            }
            $items = [];
            foreach ($pages as $from => $links) {
                $items[] = Site_MCP_Seo_Crawl::item($from, implode('; ', $links));
            }
            $links = array_sum(array_map('count', $pages));
            return [
                'title'       => Site_MCP_Seo_Audit::count_title(['A link leads to a missing page', '%d links lead to missing pages'], $links),
                'explanation' => 'These pages link to addresses on this site that don\'t work, so visitors who click them hit a dead end and search engines stop following them. Change each link to the page it meant, remove it, or redirect the old address to its replacement. '
                    . 'Checked ' . $crawl['checked'] . ' addresses on ' . wp_date('j F', $crawl['finished']) . '.' . ($crawl['more'] ? " The check stops at {$crawl['limit']} addresses, so some pages weren't reached and more links may be broken." : ''),
                'items'       => array_slice($items, 0, 50),
            ];
        },
    ]);

    Site_MCP_Audit::check('page_speed', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Pages load quickly',
        'run'      => function () {
            $crawl = Site_MCP_Seo_Crawl::results();
            $slow = $heavy = [];
            foreach ($crawl['pages'] as $url => $page) {
                if ($page['ttfb'] > Site_MCP_Seo_Crawl::SLOW) {
                    $slow[] = Site_MCP_Seo_Crawl::item($url, sprintf('first byte after %.1f seconds', $page['ttfb']));
                }
                if ($page['weight'] > Site_MCP_Seo_Crawl::HEAVY) {
                    $images = [];
                    foreach ($page['images'] as $name => $bytes) {
                        $images[] = "$name " . Site_MCP_Seo_Crawl::megabytes($bytes);
                    }
                    $heavy[] = Site_MCP_Seo_Crawl::item($url, Site_MCP_Seo_Crawl::megabytes($page['weight']) . ($images ? ' (biggest images: ' . implode(', ', $images) . ')' : ''));
                }
            }
            $out = [];
            if ($slow) {
                $out[] = [
                    'id'          => 'slow_pages',
                    'title'       => Site_MCP_Seo_Audit::count_title(['A page is slow to start loading', '%d pages are slow to start loading'], count($slow)),
                    'explanation' => 'These pages took more than ' . Site_MCP_Seo_Crawl::SLOW . ' seconds to start arriving (the "time to first byte"), which is the time the server spends building the page. Search engines rank slow pages lower, and visitors leave before they appear. '
                        . 'A page cache plugin (or the host\'s caching) usually fixes it; otherwise a slow plugin, a heavy page builder or an overloaded hosting plan is the cause. Ask Claude to look at what the page runs.',
                    'items'       => $slow,
                ];
            }
            if ($heavy) {
                $out[] = [
                    'id'          => 'heavy_pages',
                    'title'       => Site_MCP_Seo_Audit::count_title(['A page is heavy to download', '%d pages are heavy to download'], count($heavy)),
                    'explanation' => 'These pages and their images add up to more than ' . Site_MCP_Seo_Crawl::megabytes(Site_MCP_Seo_Crawl::HEAVY) . ', which takes a long time on a phone connection and counts against them in search. Usually it is photos uploaded straight from a camera: resize them to the size they are shown at (rarely more than 2000 pixels wide) and save them as compressed JPEG or WebP, or use an image optimisation plugin.',
                    'items'       => $heavy,
                ];
            }
            return $out;
        },
    ]);

    Site_MCP_Audit::check('top_404s', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Visitors find the pages they look for',
        'applies'  => function () {
            return Site_MCP_Analytics::enabled();
        },
        'run'      => function () {
            $items = [];
            foreach (Site_MCP_Seo_Not_Found::top() as $missing) {
                $label = $missing['path'] . ': ' . $missing['visits'] . ' visits, ';
                $post = Site_MCP_Seo_Not_Found::suggest($missing['path']);
                if ($post) {
                    $url = get_permalink($post);
                    $items[] = ['label' => $label . 'redirect to ' . Site_MCP_Seo_Crawl::path($url) . ' (' . (wp_specialchars_decode(get_the_title($post), ENT_QUOTES) ?: '(no title)') . ')', 'url' => $url];
                } else {
                    $items[] = ['label' => $label . 'no close match'];
                }
            }
            if (!$items) {
                return null;
            }
            return [
                'title'       => Site_MCP_Seo_Audit::count_title(['Visitors keep landing on a missing page', 'Visitors keep landing on %d missing pages'], count($items)),
                'explanation' => 'In the last ' . Site_MCP_Seo_Not_Found::DAYS . ' days, visitors arrived at these addresses and found "page not found", usually from an old link, a search result for a page that moved, or a mistyped address in an email or print. '
                    . 'Send each one on to the page it meant with a permanent (301) redirect, so the visitors and the address\'s search ranking aren\'t lost: a redirect plugin such as Redirection does it, or ask Claude. The suggested page is the one whose address is closest; where there is no close match, pick the nearest page, or leave it if nothing replaces it.',
                'items'       => $items,
            ];
        },
    ]);
});
