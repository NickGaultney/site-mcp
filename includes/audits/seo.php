<?php
defined('ABSPATH') || exit;

/* The SEO tab on Site Check, and the checks that look at what search engines get from the site's pages. */

/**
 * The pages the SEO checks read, fetched once per run as a logged-out visitor
 * through Site_MCP_Seo::page(), so the checks see what search engines see
 * whichever SEO plugin printed the tags. Fetching every page would not fit a
 * shared host's time limit, so this is a sample of the ones that matter most
 * (the home page, top-level pages, the newest products and posts), with a
 * time budget: pages not reached in time are left for the next run.
 */
class Site_MCP_Seo_Audit
{
    const PAGES = 5;
    const PRODUCTS = 3;
    const POSTS = 3;
    /** Seconds for fetching the whole sample, and for one page. */
    const BUDGET = 20;
    const TIMEOUT = 10;
    /** The lengths, in characters, that show in full in search results without saying too little. */
    const TITLE = [10, 60];
    const DESCRIPTION = [50, 160];
    /** Fewer words than this in a page's main content (posts, then other pages) make it thin. */
    const THIN = ['post' => 300, 'other' => 150];
    /**
     * The schema.org types a kind of page should have one of: [label, pattern]. Any type will do on an
     * ordinary page. Business types can be very specific (Bakery, ClothingStore), so the home page
     * passes with a WebSite node, which every SEO plugin prints, or an organisation-like one.
     */
    const SCHEMA = [
        'home'    => ['WebSite or Organization', '/^(WebSite|Organization|Corporation|LocalBusiness|OnlineStore|OnlineBusiness|\w*(Store|Shop|Business))$/'],
        'post'    => ['Article', '/^(\w*Article|BlogPosting|SocialMediaPosting|Report)$/'],
        'product' => ['Product', '/^(Product|ProductGroup|IndividualProduct|ProductModel)$/'],
        'page'    => ['', '/./'],
    ];

    private static $pages = null;
    private static $sitemap = null;

    public static function boot()
    {
        add_action('site_mcp_audit_start', function ($section) {
            if ($section === 'seo') {
                self::$pages = self::$sitemap = null;
            }
        });
    }

    /**
     * Where search engines find the sitemap: {listed (Sitemap: URLs in robots.txt), robots (robots.txt's
     * HTTP status, 0 if it couldn't be fetched), found (the first URL that answers with a sitemap, or null)}.
     * Tries the listed URLs, then WordPress's, Yoast's and Rank Math's, and the usual /sitemap.xml.
     */
    public static function sitemap()
    {
        if (self::$sitemap !== null) {
            return self::$sitemap;
        }
        Site_MCP_Health::$exempt = true;
        $robots = self::fetch(home_url('/robots.txt'));
        $listed = [];
        if ($robots && $robots['status'] === 200 && preg_match_all('/^\s*sitemap:\s*(\S+)/mi', $robots['body'], $m)) {
            $listed = array_values(array_unique($m[1]));
        }
        $candidates = $listed;
        if (function_exists('wp_sitemaps_get_server') && wp_sitemaps_get_server()->sitemaps_enabled()) {
            $candidates[] = get_sitemap_url('index');
        }
        array_push($candidates, home_url('/sitemap_index.xml'), home_url('/sitemap.xml'));
        $found = null;
        foreach (array_slice(array_unique($candidates), 0, 6) as $url) {
            $response = self::fetch($url);
            if ($response && $response['status'] === 200 && preg_match('/<(urlset|sitemapindex)\b/i', $response['body'])) {
                $found = $url;
                break;
            }
        }
        return self::$sitemap = ['listed' => $listed, 'robots' => $robots['status'] ?? 0, 'found' => $found];
    }

    /**
     * The other addresses the home page could be reached at: the other of http and https, and the
     * other of with and without "www." (for a host name, not an IP address or localhost).
     */
    public static function other_addresses()
    {
        $home = wp_parse_url(home_url('/'));
        $host = $home['host'] ?? '';
        $rest = (isset($home['port']) ? ':' . $home['port'] : '') . ($home['path'] ?? '/');
        $scheme = $home['scheme'] ?? 'http';
        $other = $scheme === 'https' ? 'http' : 'https';
        $urls = ["$other://$host$rest"];
        if (str_contains($host, '.') && !filter_var($host, FILTER_VALIDATE_IP)) {
            $urls[] = $scheme . '://' . (str_starts_with($host, 'www.') ? substr($host, 4) : "www.$host") . $rest;
        }
        return $urls;
    }

    /**
     * What a visitor gets at a URL, following redirects one at a time: null if nothing answers there
     * (or only an error), else {status (of the first answer), final (URL after redirects), shown (true
     * if it ends on a page rather than a redirect)}.
     */
    public static function follow($url)
    {
        $first = null;
        for ($hop = 0; $hop < 5; $hop++) {
            $response = wp_remote_get(add_query_arg('site_mcp_nocache', time(), $url), ['timeout' => 5, 'redirection' => 0, 'cookies' => []]);
            if (is_wp_error($response)) {
                return $first === null ? null : ['status' => $first, 'final' => $url, 'shown' => false];
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $first = $first ?? $status;
            $location = wp_remote_retrieve_header($response, 'location');
            if ($status < 300 || $status >= 400 || !$location) {
                if ($status >= 400 && $hop === 0) {
                    return null;
                }
                return ['status' => $first, 'final' => $url, 'shown' => $status >= 200 && $status < 300];
            }
            $url = remove_query_arg('site_mcp_nocache', WP_Http::make_absolute_url(is_array($location) ? end($location) : $location, $url));
        }
        return ['status' => $first, 'final' => $url, 'shown' => false];
    }

    /** {status, body} for a URL fetched as a visitor, or null if the request failed. */
    private static function fetch($url)
    {
        $response = wp_remote_get(add_query_arg('site_mcp_nocache', time(), $url), ['timeout' => self::TIMEOUT, 'redirection' => 3, 'cookies' => []]);
        return is_wp_error($response) ? null : ['status' => wp_remote_retrieve_response_code($response), 'body' => wp_remote_retrieve_body($response)];
    }

    /**
     * What to fetch: [{kind (home, page, post or product), label, url, edit?, post_id?}].
     * Filter site_mcp_seo_audit_targets to change the sample.
     */
    public static function targets()
    {
        $targets = [];
        $front = get_option('show_on_front') === 'page' ? get_post((int) get_option('page_on_front')) : null;
        $front = $front && $front->post_status === 'publish' ? $front : null;
        $targets[] = ['kind' => 'home', 'label' => 'Home page', 'url' => home_url('/')] + ($front ? self::links($front) : []);

        $skip = array_filter([(int) get_option('page_on_front'), (int) get_option('page_for_posts')]);
        $pages = get_posts(['post_type' => 'page', 'post_status' => 'publish', 'post_parent' => 0, 'has_password' => false, 'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'], 'numberposts' => 50]);
        $pages = array_filter($pages, fn ($p) => !in_array($p->ID, $skip, true) && !self::machinery($p));
        foreach (array_slice(array_values($pages), 0, self::PAGES) as $post) {
            $targets[] = ['kind' => 'page', 'label' => self::title($post), 'url' => get_permalink($post)] + self::links($post);
        }
        $types = array_values(array_filter(['fluent-products', 'product'], 'post_type_exists'));
        $groups = [['product', $types, self::PRODUCTS], ['post', ['post'], self::POSTS]];
        foreach ($groups as [$kind, $type, $limit]) {
            if (!$type) {
                continue;
            }
            foreach (get_posts(['post_type' => $type, 'post_status' => 'publish', 'has_password' => false, 'numberposts' => $limit]) as $post) {
                $targets[] = ['kind' => $kind, 'label' => self::title($post), 'url' => get_permalink($post)] + self::links($post);
            }
        }
        return apply_filters('site_mcp_seo_audit_targets', $targets);
    }

    /** Cart, checkout, account and similar pages, which shops keep out of search results on purpose. */
    private static function machinery(WP_Post $page)
    {
        $ids = [];
        foreach ((array) get_option('fluent_cart_store_settings', []) as $key => $value) {
            if (str_ends_with((string) $key, '_page_id') && $key !== 'shop_page_id') {
                $ids[] = (int) $value;
            }
        }
        foreach (['cart', 'checkout', 'myaccount'] as $key) {
            $ids[] = (int) get_option("woocommerce_{$key}_page_id");
        }
        return in_array($page->ID, $ids, true) || preg_match(Site_MCP_Llms::SKIP_SLUGS, $page->post_name);
    }

    private static function title(WP_Post $post)
    {
        return wp_specialchars_decode(get_the_title($post), ENT_QUOTES) ?: '(no title)';
    }

    private static function links(WP_Post $post)
    {
        return array_filter(['post_id' => $post->ID, 'edit' => get_edit_post_link($post->ID, 'raw')]);
    }

    /**
     * The sample, fetched: each target plus "page" (Site_MCP_Seo::page()'s result) when it loaded
     * with a 200, or "error" (why not). Throws when not even the home page could be read.
     */
    public static function pages()
    {
        if (self::$pages !== null) {
            return self::$pages;
        }
        Site_MCP_Health::$exempt = true;
        $limit = (int) ini_get('max_execution_time');
        if ($limit && $limit < 120 && function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        $start = microtime(true);
        $pages = [];
        foreach (self::targets() as $target) {
            if (microtime(true) - $start > self::BUDGET) {
                break;
            }
            try {
                $page = Site_MCP_Seo::page($target['url'], self::TIMEOUT);
                $target += $page['status'] === 200 ? ['page' => $page] : ['error' => "it answered with HTTP {$page['status']}"];
            } catch (Site_MCP_Error $e) {
                $target['error'] = $e->getMessage();
            }
            $pages[] = $target;
        }
        if (!$pages || isset($pages[0]['error'])) {
            throw new Site_MCP_Error("Couldn't load the home page as a visitor: " . rtrim($pages[0]['error'] ?? 'there was no time left', '.') . '.');
        }
        return self::$pages = $pages;
    }

    /** The pages that loaded. */
    public static function loaded()
    {
        return array_values(array_filter(self::pages(), fn ($p) => isset($p['page'])));
    }

    /** A finding's item for a fetched page, with an optional detail after its name. */
    public static function item(array $p, $detail = '')
    {
        return ['label' => $p['label'] . ($detail !== '' ? ": $detail" : '')] + array_intersect_key($p, array_flip(['url', 'edit', 'post_id']));
    }

    /**
     * Findings for a head tag every page needs once, with a value of the right length that no other
     * page shares: the title or the meta description. $f gives each finding's id, title and explanation.
     */
    public static function tag_findings($key, $min, $max, array $f)
    {
        $missing = $doubled = $sized = $values = [];
        foreach (self::loaded() as $p) {
            $value = $p['page'][$key];
            if (($p['page']['counts'][$key] ?? 0) > 1) {
                $doubled[] = self::item($p);
            }
            if ($value === '') {
                $missing[] = self::item($p);
                continue;
            }
            $values[mb_strtolower($value)][] = $p;
            $length = mb_strlen($value);
            if ($length < $min || $length > $max) {
                $sized[] = self::item($p, "$length characters");
            }
        }
        $dupes = [];
        foreach ($values as $group) {
            if (count($group) > 1) {
                foreach ($group as $p) {
                    $dupes[] = self::item($p, '“' . $p['page'][$key] . '”');
                }
            }
        }
        $out = [];
        foreach (['missing' => $missing, 'duplicate' => $dupes, 'doubled' => $doubled, 'length' => $sized] as $kind => $items) {
            if ($items) {
                $out[] = ['id' => $f[$kind][0], 'title' => self::count_title($f[$kind][1], count($items)), 'explanation' => $f[$kind][2], 'items' => $items] + (isset($f[$kind][3]) ? ['severity' => $f[$kind][3]] : []);
            }
        }
        return $out;
    }

    /** A page's HTML without comments, scripts and styles, so their text and tags aren't counted. */
    public static function markup(array $p)
    {
        return preg_replace(['#<!--.*?-->#s', '#<(script|style|noscript|template)\b[^>]*>.*?</\1>#si'], '', $p['page']['html']);
    }

    /** The main content of a page: its <main> element, else its <body>. */
    public static function main(array $p)
    {
        $html = self::markup($p);
        if (preg_match('#<main\b[^>]*>(.*)</main>#si', $html, $m) || preg_match('#<body\b[^>]*>(.*)</body>#si', $html, $m)) {
            return $m[1];
        }
        return $html;
    }

    public static function words($html)
    {
        $text = html_entity_decode(wp_strip_all_tags(preg_replace('#<[^>]+>#', ' $0 ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return count(preg_grep('/[\p{L}\p{N}]/u', preg_split('/\s+/u', $text)));
    }

    /** Every @type in a page's JSON-LD nodes. */
    public static function types(array $p)
    {
        $types = [];
        foreach ($p['page']['schema'] as $node) {
            foreach ((array) ($node['@type'] ?? []) as $type) {
                if (is_string($type)) {
                    $types[] = $type;
                }
            }
        }
        return array_values(array_unique($types));
    }

    /** [one, many] => the right one, with %d replaced by $n. */
    public static function count_title(array $titles, $n)
    {
        return sprintf($n === 1 ? $titles[0] : $titles[1], $n);
    }

    /** Where the owner changes a page's search settings, for findings' explanations. */
    public static function where()
    {
        $plugin = Site_MCP_Seo::plugin();
        return $plugin
            ? "Change it in $plugin's box on the page's edit screen."
            : 'Site MCP prints these tags itself, and Claude can change them with its seo_meta_update tool.';
    }
}

Site_MCP_Seo_Audit::boot();

add_action('site_mcp_site_check_tabs', function () {
    Site_MCP_Site_Check::tab('seo', ['label' => 'SEO', 'order' => 20, 'section' => 'seo']);
});

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('search_engines_blocked', [
        'section'  => 'seo',
        'severity' => 'critical',
        'title'    => 'Search engines can index the site',
        'run'      => function () {
            if (!get_option('blog_public')) {
                return [
                    'title'       => 'The site asks search engines not to show it',
                    'explanation' => 'Settings → Reading → "Discourage search engines from indexing this site" is ticked, so every page tells Google and Bing to leave it out of their results, and WordPress\'s sitemap is switched off. It is meant for sites still being built. Unless the site is meant to be hidden, untick it: pages come back into results over the following days or weeks.',
                    'fix'         => 'allow_search_engines',
                ];
            }
            $hidden = [];
            foreach (Site_MCP_Seo_Audit::loaded() as $p) {
                $robots = strtolower($p['page']['robots'] . ' ' . ($p['page']['headers']['x-robots-tag'] ?? ''));
                if (str_contains($robots, 'noindex')) {
                    $hidden[] = Site_MCP_Seo_Audit::item($p);
                }
            }
            if (!$hidden) {
                return null;
            }
            $plugin = Site_MCP_Seo::plugin();
            return [
                'id'          => 'noindex_pages',
                'title'       => count($hidden) === 1 ? 'An important page is hidden from search engines' : count($hidden) . ' important pages are hidden from search engines',
                'explanation' => 'These pages tell search engines not to list them ("noindex", in a robots meta tag or an X-Robots-Tag header), so nobody finds them through Google or Bing. That is right for a thank-you page, but not for the home page or the pages visitors look for. '
                    . ($plugin ? "Check the page's advanced settings in $plugin's box on its edit screen, and $plugin's settings for this kind of page. " : '')
                    . 'If the setting isn\'t there, a plugin or the theme is adding it.',
                'items'       => $hidden,
            ];
        },
    ]);

    Site_MCP_Audit::check('sitemap_missing', [
        'section'  => 'seo',
        'severity' => 'critical',
        'title'    => 'A sitemap for search engines',
        'run'      => function () {
            if (Site_MCP_Seo_Audit::sitemap()['found']) {
                return null;
            }
            $plugin = Site_MCP_Seo::plugin();
            return [
                'title'       => 'Search engines can\'t find a sitemap',
                'explanation' => 'A sitemap is the list of every page that search engines read to find and revisit them; without one, new and rarely linked pages can take a long time to appear in results, or never do. '
                    . (!get_option('blog_public')
                        ? 'WordPress switches its own sitemap off while the site asks search engines not to index it, so fix that first.'
                        : ($plugin
                            ? "$plugin normally provides one: check that its sitemap is switched on in its settings."
                            : 'WordPress normally provides one at ' . home_url('/wp-sitemap.xml') . ', so a plugin or the theme has probably switched it off.')),
            ];
        },
    ]);

    Site_MCP_Audit::check('sitemap_not_in_robots', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'robots.txt lists the sitemap',
        'run'      => function () {
            $sitemap = Site_MCP_Seo_Audit::sitemap();
            if (!$sitemap['found'] || $sitemap['listed']) {
                return null;
            }
            return [
                'title'       => 'robots.txt doesn\'t point to the sitemap',
                'explanation' => "The site has a sitemap at {$sitemap['found']}, but " . home_url('/robots.txt')
                    . ($sitemap['robots'] === 200 ? ' has no "Sitemap:" line for it' : ' doesn\'t load (HTTP ' . ($sitemap['robots'] ?: 'error') . ')')
                    . '. robots.txt is the first file search engines read, and the sitemap line is how most of them find the sitemap, unless it has been submitted to each one by hand (in Google Search Console, for example). Add "Sitemap: ' . $sitemap['found'] . '" to robots.txt, or remove whatever replaces WordPress\'s own robots.txt.',
            ];
        },
    ]);

    Site_MCP_Audit::check('titles', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Page titles',
        'run'      => function () {
            $where = Site_MCP_Seo_Audit::where();
            return Site_MCP_Seo_Audit::tag_findings('title', Site_MCP_Seo_Audit::TITLE[0], Site_MCP_Seo_Audit::TITLE[1], [
                'missing'   => ['missing_titles', ['A page has no title', '%d pages have no title'], 'The title is the blue link people click in search results, and the name of the browser tab. Without one, search engines make one up from the page. Give each page a title that says what it is about. ' . $where],
                'duplicate' => ['duplicate_titles', ['Pages share a title', '%d pages share a title'], 'When several pages have the same title, search engines can\'t tell which one to show, and people can\'t tell them apart in results. Give each page its own title. ' . $where],
                'doubled'   => ['duplicate_title_tags', ['A page has two title tags', '%d pages have more than one title tag'], 'These pages print two <title> tags, usually because the theme and a plugin both add one. Search engines pick one, perhaps the wrong one. Ask Claude to find what adds the second and turn it off.'],
                'length'    => ['title_length', ['A title is too short or too long', '%d titles are too short or too long'], 'Titles between ' . Site_MCP_Seo_Audit::TITLE[0] . ' and ' . Site_MCP_Seo_Audit::TITLE[1] . ' characters work best: longer ones are cut off in search results, and very short ones say too little. ' . $where, 'info'],
            ]);
        },
    ]);

    Site_MCP_Audit::check('meta_descriptions', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Meta descriptions',
        'run'      => function () {
            $where = Site_MCP_Seo_Audit::where();
            return Site_MCP_Seo_Audit::tag_findings('description', Site_MCP_Seo_Audit::DESCRIPTION[0], Site_MCP_Seo_Audit::DESCRIPTION[1], [
                'missing'   => ['missing_meta_descriptions', ['A page has no meta description', '%d pages have no meta description'], 'The meta description is the short summary under the title in search results. Without one, search engines pick a sentence from the page, often not the one that would make people click. Write one or two sentences for each page. ' . $where],
                'duplicate' => ['duplicate_meta_descriptions', ['Pages share a meta description', '%d pages share a meta description'], 'The same summary on several pages makes them look alike in search results. Write a description for each page that says what is on it. ' . $where],
                'doubled'   => ['duplicate_description_tags', ['A page has two meta descriptions', '%d pages have more than one meta description'], 'These pages print two meta description tags, usually because the theme and a plugin both add one. Search engines pick one, perhaps the wrong one. Ask Claude to find what adds the second and turn it off.'],
                'length'    => ['meta_description_length', ['A meta description is too short or too long', '%d meta descriptions are too short or too long'], 'Descriptions between ' . Site_MCP_Seo_Audit::DESCRIPTION[0] . ' and ' . Site_MCP_Seo_Audit::DESCRIPTION[1] . ' characters work best: longer ones are cut off in search results, and short ones leave out what would make people click. ' . $where, 'info'],
            ]);
        },
    ]);

    Site_MCP_Audit::check('headings', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'One main heading (H1) on each page',
        'run'      => function () {
            $none = $many = [];
            foreach (Site_MCP_Seo_Audit::loaded() as $p) {
                $count = preg_match_all('#<h1\b#i', Site_MCP_Seo_Audit::markup($p));
                if ($count === 0) {
                    $none[] = Site_MCP_Seo_Audit::item($p);
                } elseif ($count > 1) {
                    $many[] = Site_MCP_Seo_Audit::item($p, "$count H1 headings");
                }
            }
            $out = [];
            if ($none) {
                $out[] = [
                    'id'          => 'no_h1',
                    'title'       => Site_MCP_Seo_Audit::count_title(['A page has no main heading', '%d pages have no main heading'], count($none)),
                    'explanation' => 'The main heading (an H1, usually the page\'s title at the top) tells search engines and screen readers what the page is about. These pages have none: make the first heading a "Heading 1", or ask Claude to check the page\'s template.',
                    'items'       => $none,
                ];
            }
            if ($many) {
                $out[] = [
                    'id'          => 'multiple_h1',
                    'title'       => Site_MCP_Seo_Audit::count_title(['A page has more than one main heading', '%d pages have more than one main heading'], count($many)),
                    'explanation' => 'Each page should have one main heading (H1) that says what it is about, with the sections under it as H2 and H3. With several, the page\'s topic is less clear. The page title is usually already the H1, so change the other H1 headings in the content to Heading 2.',
                    'items'       => $many,
                ];
            }
            return $out;
        },
    ]);

    Site_MCP_Audit::check('images_without_alt', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Alt text on images',
        'run'      => function () {
            $items = [];
            $total = 0;
            foreach (Site_MCP_Seo_Audit::loaded() as $p) {
                preg_match_all('#<img\b[^>]*>#i', Site_MCP_Seo_Audit::main($p), $m);
                $files = [];
                foreach ($m[0] as $tag) {
                    if (preg_match('#\baria-hidden\s*=\s*["\']?true|\brole\s*=\s*["\']?(presentation|none)\b#i', $tag)) {
                        continue; // Marked as decoration on purpose.
                    }
                    if (!preg_match('#\balt\s*=\s*(["\'])\s*\S.*?\1#is', $tag)) {
                        $files[] = preg_match('#\bsrc\s*=\s*["\']([^"\']+)#i', $tag, $src) ? wp_basename(wp_parse_url($src[1], PHP_URL_PATH) ?: $src[1]) : 'an image';
                    }
                }
                if ($files) {
                    $total += count($files);
                    $shown = array_unique($files);
                    $items[] = Site_MCP_Seo_Audit::item($p, sprintf(count($files) === 1 ? '1 image (%2$s)' : '%1$d images (%2$s)', count($files), implode(', ', array_slice($shown, 0, 5)) . (count($shown) > 5 ? ', …' : '')));
                }
            }
            if (!$items) {
                return null;
            }
            return [
                'title'       => Site_MCP_Seo_Audit::count_title(['An image has no alt text', '%d images have no alt text'], $total),
                'explanation' => 'Alt text describes an image for people using screen readers, and for search engines, which use it to understand the image and show it in image search. Describe what each image shows in a few words (for example "Skein of deep blue merino yarn"), in the media library or the image block\'s settings, or ask Claude to write them. Purely decorative images can be left empty if they are marked as decorative.',
                'items'       => $items,
            ];
        },
    ]);

    Site_MCP_Audit::check('thin_pages', [
        'section'  => 'seo',
        'severity' => 'info',
        'title'    => 'Enough text on each page',
        'run'      => function () {
            $items = [];
            foreach (Site_MCP_Seo_Audit::loaded() as $p) {
                $words = Site_MCP_Seo_Audit::words(Site_MCP_Seo_Audit::main($p));
                if ($words < Site_MCP_Seo_Audit::THIN[$p['kind'] === 'post' ? 'post' : 'other']) {
                    $items[] = Site_MCP_Seo_Audit::item($p, "$words words");
                }
            }
            if (!$items) {
                return null;
            }
            return [
                'title'       => Site_MCP_Seo_Audit::count_title(['A page has very little text', '%d pages have very little text'], count($items)),
                'explanation' => 'Search engines rank pages by what they say, and a page with only a few sentences gives them little to go on, so it rarely shows up for what people search. Aim for at least ' . Site_MCP_Seo_Audit::THIN['other'] . ' words on pages and products and ' . Site_MCP_Seo_Audit::THIN['post'] . ' on posts: what it is, who it is for, the details people ask about. Claude can draft more text for you to check.',
                'items'       => $items,
            ];
        },
    ]);

    Site_MCP_Audit::check('canonical', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Canonical links',
        'run'      => function () {
            $none = $many = [];
            foreach (Site_MCP_Seo_Audit::loaded() as $p) {
                $count = $p['page']['counts']['canonical'] ?? 0;
                if ($count === 0) {
                    $none[] = Site_MCP_Seo_Audit::item($p);
                } elseif ($count > 1) {
                    $many[] = Site_MCP_Seo_Audit::item($p, "$count canonical links");
                }
            }
            $out = [];
            if ($none) {
                $out[] = [
                    'id'          => 'missing_canonical',
                    'title'       => Site_MCP_Seo_Audit::count_title(['A page has no canonical link', '%d pages have no canonical link'], count($none)),
                    'explanation' => 'A canonical link tells search engines the one true address of a page. The same page can be reached at several addresses (with tracking codes, with or without "www"), and without it search engines may split its ranking between them or list the wrong one. WordPress adds it to posts and pages unless a plugin or the theme takes it out; ask Claude to find what removed it.',
                    'items'       => $none,
                ];
            }
            if ($many) {
                $out[] = [
                    'id'          => 'duplicate_canonical',
                    'title'       => Site_MCP_Seo_Audit::count_title(['A page has more than one canonical link', '%d pages have more than one canonical link'], count($many)),
                    'explanation' => 'These pages name more than one canonical address, usually because the theme and a plugin both add one. Search engines then ignore them all. Ask Claude to find what adds the second and turn it off.',
                    'items'       => $many,
                ];
            }
            return $out;
        },
    ]);

    Site_MCP_Audit::check('missing_og_image', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Share images (Open Graph)',
        'run'      => function () {
            $items = [];
            foreach (Site_MCP_Seo_Audit::loaded() as $p) {
                if (trim($p['page']['og']['og:image'] ?? '') === '') {
                    $items[] = Site_MCP_Seo_Audit::item($p);
                }
            }
            if (!$items) {
                return null;
            }
            $plugin = Site_MCP_Seo::plugin();
            return [
                'title'       => Site_MCP_Seo_Audit::count_title(['A page has no share image', '%d pages have no share image'], count($items)),
                'explanation' => 'When someone shares a link on Facebook, WhatsApp, LinkedIn or in a message, the preview shows the page\'s Open Graph image (og:image). Without one the link shows as plain text or with a random picture, and fewer people click. '
                    . ($plugin
                        ? "Set a featured image on each page, or a default share image in $plugin's social settings."
                        : 'Set a featured image on each page, or a site icon (Appearance → Customize → Site Identity) to use when a page has none. Claude can set a share image with the seo_meta_update tool.'),
                'items'       => $items,
            ];
        },
    ]);

    Site_MCP_Audit::check('schema', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'Structured data (schema) for each kind of page',
        'run'      => function () {
            $missing = $broken = [];
            foreach (Site_MCP_Seo_Audit::loaded() as $p) {
                if ($p['page']['json_ld_errors']) {
                    $n = $p['page']['json_ld_errors'];
                    $broken[] = Site_MCP_Seo_Audit::item($p, sprintf($n === 1 ? '1 block that doesn\'t parse' : '%d blocks that don\'t parse', $n));
                }
                [$want, $pattern] = Site_MCP_Seo_Audit::SCHEMA[$p['kind']] ?? Site_MCP_Seo_Audit::SCHEMA['page'];
                $types = Site_MCP_Seo_Audit::types($p);
                if (!preg_grep($pattern, $types)) {
                    $missing[] = Site_MCP_Seo_Audit::item($p, !$types ? 'no structured data' : "no $want (it has " . implode(', ', array_slice($types, 0, 4)) . ')');
                }
            }
            $plugin = Site_MCP_Seo::plugin();
            $out = [];
            if ($missing) {
                $out[] = [
                    'id'          => 'schema_missing',
                    'title'       => Site_MCP_Seo_Audit::count_title(['A page is missing the right structured data', '%d pages are missing the right structured data'], count($missing)),
                    'explanation' => 'Structured data (JSON-LD schema) tells search engines and AI assistants what a page is: the business on the home page, an Article for a blog post, a Product with its price on a product page. It is what earns rich results such as prices and ratings in Google. '
                        . ($plugin ? "$plugin prints it: check its schema settings for this kind of page." : 'Site MCP prints it for each kind of page, so something on the site is removing or replacing it; ask Claude to look.'),
                    'items'       => $missing,
                ];
            }
            if ($broken) {
                $out[] = [
                    'id'          => 'schema_invalid',
                    'title'       => Site_MCP_Seo_Audit::count_title(['A page has broken structured data', '%d pages have broken structured data'], count($broken)),
                    'explanation' => 'These pages have a JSON-LD block that isn\'t valid JSON, so search engines ignore it completely. It usually comes from code pasted into a page or a plugin\'s settings. Ask Claude to find and correct it, then check the page with Google\'s Rich Results Test.',
                    'items'       => $broken,
                ];
            }
            return $out;
        },
    ]);

    Site_MCP_Audit::check('redirects', [
        'section'  => 'seo',
        'severity' => 'warning',
        'title'    => 'One address for the site (HTTPS and www)',
        'run'      => function () {
            Site_MCP_Health::$exempt = true;
            $home = home_url('/');
            $origin = fn ($url) => strtolower(wp_parse_url($url, PHP_URL_SCHEME) . '://' . wp_parse_url($url, PHP_URL_HOST) . (wp_parse_url($url, PHP_URL_PORT) ? ':' . wp_parse_url($url, PHP_URL_PORT) : ''));
            $items = [];
            foreach (Site_MCP_Seo_Audit::other_addresses() as $url) {
                $got = Site_MCP_Seo_Audit::follow($url);
                if (!$got) {
                    continue; // Nothing answers there, so nothing competes with the main address.
                }
                if ($got['shown'] && $got['final'] === $url) {
                    $items[] = "$url shows the site instead of redirecting to $home";
                } elseif ($origin($got['final']) !== $origin($home)) {
                    $items[] = "$url ends up at {$got['final']} instead of $home";
                } elseif (!in_array($got['status'], [301, 308], true)) {
                    $items[] = "$url redirects to {$got['final']} with a temporary ({$got['status']}) redirect instead of a permanent one";
                }
            }
            if (!$items) {
                return null;
            }
            return [
                'title'       => 'The site can be reached at more than one address',
                'explanation' => "Search engines treat http:// and https://, and addresses with and without \"www.\", as different sites. Each of them should send visitors on to the main address, $home, with a permanent (301) redirect; otherwise the site's ranking is split between the copies and some visitors miss the secure version. This is set up on the server or at the host (often a switch called \"Force HTTPS\" and a www setting), not in WordPress, so ask your host if you can't find it.",
                'items'       => $items,
            ];
        },
    ]);

    Site_MCP_Audit::fix('allow_search_engines', [
        'section' => 'seo',
        'title'   => 'Let search engines index the site',
        'apply'   => function () {
            update_option('blog_public', '1');
            return 'Search engines can index the site again (Settings → Reading).';
        },
        // No "applied": being indexable is the normal state, not a fix to list with an Undo button.
        'undo'    => function () {
            update_option('blog_public', '0');
            return 'The site asks search engines not to index it again.';
        },
    ]);
});
