<?php
defined('ABSPATH') || exit;

/**
 * Search and social output, without fighting an SEO plugin.
 *
 * When Yoast SEO or Rank Math is active it owns the page head: Site MCP prints nothing and reads and
 * writes that plugin's own title, description and Open Graph image fields, so a fix made here shows up
 * in the plugin's editor box too. Another SEO plugin (All in One SEO, SEOPress, The SEO Framework) also
 * owns the head, but Site MCP can't write its fields. With none of them, Site MCP stores its own post
 * meta and prints the title, meta description, Open Graph tags and JSON-LD itself.
 *
 * Audits should read what visitors actually get through page(), which works the same in every mode.
 */
class Site_MCP_Seo
{
    /** Business details for the home page's Organization or LocalBusiness node; see business(). */
    const BUSINESS = 'site_mcp_seo_business';

    /** Each writable mode's post meta keys. og_image is the image URL, og_image_id its attachment. */
    const FIELDS = [
        'yoast'     => ['title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc', 'og_image' => '_yoast_wpseo_opengraph-image', 'og_image_id' => '_yoast_wpseo_opengraph-image-id'],
        'rank-math' => ['title' => 'rank_math_title', 'description' => 'rank_math_description', 'og_image' => 'rank_math_facebook_image', 'og_image_id' => 'rank_math_facebook_image_id'],
        'site-mcp'  => ['title' => '_site_mcp_seo_title', 'description' => '_site_mcp_seo_description', 'og_image' => '_site_mcp_seo_og_image', 'og_image_id' => '_site_mcp_seo_og_image_id'],
    ];

    /** SEO plugins that print their own head tags but whose fields Site MCP doesn't write: constant => name. */
    const OTHERS = [
        'AIOSEO_VERSION'             => 'All in One SEO',
        'SEOPRESS_VERSION'           => 'SEOPress',
        'THE_SEO_FRAMEWORK_VERSION'  => 'The SEO Framework',
    ];

    const DESCRIPTION_LENGTH = 160;

    public static function boot()
    {
        add_filter('pre_get_document_title', [__CLASS__, 'document_title'], 20);
        add_action('wp_head', [__CLASS__, 'head'], 1);
    }

    /* ---------- Which plugin owns the head ---------- */

    /** 'yoast', 'rank-math', 'other' (an SEO plugin whose fields Site MCP can't write) or 'site-mcp'. */
    public static function mode()
    {
        if (defined('WPSEO_VERSION')) {
            return 'yoast';
        }
        if (defined('RANK_MATH_VERSION')) {
            return 'rank-math';
        }
        foreach (array_keys(self::OTHERS) as $constant) {
            if (defined($constant)) {
                return 'other';
            }
        }
        return 'site-mcp';
    }

    /** The active SEO plugin's name, or null when Site MCP prints the tags itself. */
    public static function plugin()
    {
        switch (self::mode()) {
            case 'yoast':
                return 'Yoast SEO';
            case 'rank-math':
                return 'Rank Math';
            case 'other':
                foreach (self::OTHERS as $constant => $name) {
                    if (defined($constant)) {
                        return $name;
                    }
                }
        }
        return null;
    }

    /* ---------- Reading and writing a post's fields ---------- */

    /**
     * The title, description and Open Graph image set for a post in the fields the active mode uses
     * (an empty string or 0 means "not set", so the plugin's or Site MCP's default applies).
     * Returns [title, description, og_image (URL), og_image_id].
     */
    public static function get($post)
    {
        $post = $post ? get_post($post) : null;
        $keys = self::FIELDS[self::mode()] ?? null;
        if (!$post || !$keys) {
            return ['title' => '', 'description' => '', 'og_image' => '', 'og_image_id' => 0];
        }
        return [
            'title'       => (string) get_post_meta($post->ID, $keys['title'], true),
            'description' => (string) get_post_meta($post->ID, $keys['description'], true),
            'og_image'    => (string) get_post_meta($post->ID, $keys['og_image'], true),
            'og_image_id' => (int) get_post_meta($post->ID, $keys['og_image_id'], true),
        ];
    }

    /**
     * Sets any of title, description and og_image (an attachment ID or an image URL on this site;
     * '' or 0 clears it) for a post, in the active mode's fields. Returns get() afterwards.
     */
    public static function update($post, array $changes)
    {
        $post = get_post($post);
        if (!$post) {
            throw new Site_MCP_Error('Post not found.');
        }
        $keys = self::FIELDS[self::mode()] ?? null;
        if (!$keys) {
            throw new Site_MCP_Error(self::plugin() . " controls this site's titles and descriptions, and Site MCP can't write its fields. Change them in its box on the post's edit screen.");
        }
        foreach (['title', 'description'] as $field) {
            if (array_key_exists($field, $changes)) {
                $value = trim(sanitize_text_field((string) $changes[$field]));
                $value === '' ? delete_post_meta($post->ID, $keys[$field]) : update_post_meta($post->ID, $keys[$field], wp_slash($value));
            }
        }
        if (array_key_exists('og_image', $changes)) {
            [$url, $id] = self::image($changes['og_image']);
            if ($url === '') {
                delete_post_meta($post->ID, $keys['og_image']);
                delete_post_meta($post->ID, $keys['og_image_id']);
            } else {
                update_post_meta($post->ID, $keys['og_image'], $url);
                $id ? update_post_meta($post->ID, $keys['og_image_id'], $id) : delete_post_meta($post->ID, $keys['og_image_id']);
            }
        }
        clean_post_cache($post->ID);
        return self::get($post);
    }

    /** [url, attachment id] for an attachment ID or image URL; ['', 0] for empty. Throws if it isn't an image. */
    public static function image($value)
    {
        if ($value === '' || $value === null || $value === 0 || $value === '0') {
            return ['', 0];
        }
        if (is_numeric($value)) {
            $id = (int) $value;
            if (get_post_type($id) !== 'attachment' || !wp_attachment_is_image($id)) {
                throw new Site_MCP_Error("Image $id is not an image in the media library.");
            }
            return [wp_get_attachment_url($id), $id];
        }
        $url = esc_url_raw((string) $value);
        if (!$url || !preg_match('#^https?://#i', $url)) {
            throw new Site_MCP_Error('og_image must be a media library image ID or a full image URL.');
        }
        return [$url, attachment_url_to_postid($url)];
    }

    /* ---------- What visitors and crawlers get ---------- */

    /**
     * Fetches a page as a logged-out visitor and returns its head as search engines and AI crawlers
     * see it, whoever printed the tags: status, url, title, description, canonical, robots, og
     * (property => first value), twitter, schema (JSON-LD nodes, @graph flattened), json_ld_errors,
     * counts (how many of each tag, to spot duplicates), html and headers (lower-case name => value,
     * repeated headers joined with ", ").
     * $target is a post (ID or object), a path on this site, or a full URL on it.
     */
    public static function page($target, $timeout = 20)
    {
        if ($target instanceof WP_Post || is_int($target) || ctype_digit((string) $target)) {
            $url = get_permalink($target);
            if (!$url) {
                throw new Site_MCP_Error('Post not found.');
            }
        } else {
            $url = str_starts_with((string) $target, 'http') ? (string) $target : home_url('/' . ltrim((string) $target, '/'));
        }
        $response = self::visit($url, ['timeout' => $timeout]);
        if (is_wp_error($response)) {
            throw new Site_MCP_Error("Couldn't load $url: " . $response->get_error_message());
        }
        $html = wp_remote_retrieve_body($response);
        $headers = [];
        foreach (wp_remote_retrieve_headers($response) as $name => $value) {
            $headers[strtolower($name)] = implode(', ', (array) $value);
        }
        return ['status' => wp_remote_retrieve_response_code($response), 'url' => $url] + self::parse($html) + ['html' => $html, 'headers' => $headers];
    }

    /**
     * Loads a page of this site as a logged-out visitor gets it, past page
     * caches (with a query string they haven't seen). $args are
     * wp_remote_get()'s (timeout 20 s and 3 redirects unless they say
     * otherwise). Returns the response or a WP_Error.
     */
    public static function visit($url, array $args = [])
    {
        return wp_remote_get(add_query_arg('site_mcp_nocache', time(), $url), ['cookies' => []] + $args + ['timeout' => 20, 'redirection' => 3]);
    }

    /** The head tags in an HTML page; see page(). */
    public static function parse($html)
    {
        $out = ['title' => '', 'description' => '', 'canonical' => '', 'robots' => '', 'og' => [], 'twitter' => [], 'schema' => [], 'json_ld_errors' => 0, 'counts' => []];
        $count = function ($key) use (&$out) {
            $out['counts'][$key] = ($out['counts'][$key] ?? 0) + 1;
        };
        $html = preg_replace('#<!--.*?-->#s', '', (string) $html);

        if (preg_match_all('#<title[^>]*>(.*?)</title>#si', $html, $m)) {
            $out['title'] = self::text($m[1][0]);
            foreach ($m[1] as $unused) {
                $count('title');
            }
        }
        preg_match_all('#<meta\s[^>]*>#i', $html, $m);
        foreach ($m[0] as $tag) {
            $attrs = self::attributes($tag);
            $key = strtolower($attrs['property'] ?? $attrs['name'] ?? '');
            if ($key === '' || !isset($attrs['content'])) {
                continue;
            }
            $value = self::text($attrs['content']);
            $count($key);
            if ($key === 'description' || $key === 'robots') {
                $out[$key] = $out[$key] === '' ? $value : $out[$key];
            } elseif (str_starts_with($key, 'og:') || str_starts_with($key, 'article:') || str_starts_with($key, 'product:')) {
                $out['og'][$key] = $out['og'][$key] ?? $value;
            } elseif (str_starts_with($key, 'twitter:')) {
                $out['twitter'][$key] = $out['twitter'][$key] ?? $value;
            }
        }
        preg_match_all('#<link\s[^>]*>#i', $html, $m);
        foreach ($m[0] as $tag) {
            $attrs = self::attributes($tag);
            if (strtolower($attrs['rel'] ?? '') === 'canonical') {
                $count('canonical');
                $out['canonical'] = $out['canonical'] ?: ($attrs['href'] ?? '');
            }
        }
        preg_match_all('#<script\s[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#si', $html, $m);
        foreach ($m[1] as $json) {
            $count('json_ld');
            $data = json_decode(trim($json), true);
            if (!is_array($data)) {
                $out['json_ld_errors']++;
                continue;
            }
            foreach (array_is_list($data) ? $data : [$data] as $block) {
                foreach (isset($block['@graph']) ? (array) $block['@graph'] : [$block] as $node) {
                    if (is_array($node)) {
                        $out['schema'][] = $node;
                    }
                }
            }
        }
        return $out;
    }

    private static function attributes($tag)
    {
        preg_match_all('#([a-z:-]+)\s*=\s*(["\'])(.*?)\2#is', $tag, $m, PREG_SET_ORDER);
        $attrs = [];
        foreach ($m as $attr) {
            $attrs[strtolower($attr[1])] = $attr[3];
        }
        return $attrs;
    }

    private static function text($html)
    {
        return trim(html_entity_decode(wp_strip_all_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /* ---------- Site MCP's own tags (no SEO plugin) ---------- */

    /** The page being viewed: the post for singular views and a static front page, else null. */
    private static function current()
    {
        if (is_singular()) {
            return get_queried_object();
        }
        return null;
    }

    public static function document_title($title)
    {
        if (self::mode() !== 'site-mcp' || !($post = self::current())) {
            return $title;
        }
        $custom = self::get($post)['title'];
        return $custom !== '' ? esc_html($custom) : $title;
    }

    public static function head()
    {
        if (self::mode() !== 'site-mcp' || is_feed() || is_404()) {
            return;
        }
        $post = self::current();
        $front = is_front_page();
        foreach (self::meta_tags($post, $front) as [$attr, $key, $value]) {
            if ($value !== '' && $value !== null) {
                printf('<meta %s="%s" content="%s" />' . "\n", $attr, esc_attr($key), esc_attr($value));
            }
        }
        // Core prints a canonical link on single posts and pages, but not on a latest-posts home page.
        if ($front && !$post && !is_paged()) {
            printf('<link rel="canonical" href="%s" />' . "\n", esc_url(home_url('/')));
        }
        $nodes = self::schema($post, $front);
        if ($nodes) {
            echo '<script type="application/ld+json">' . wp_json_encode(['@context' => 'https://schema.org', '@graph' => $nodes], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . "</script>\n";
        }
    }

    /** The meta tags for a page: [[attribute, key, value]…]. */
    private static function meta_tags($post, $front)
    {
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $fields = self::get($post);
        $description = self::description($post, $front);
        $title = $fields['title'] !== '' ? $fields['title'] : ($post && !$front ? wp_specialchars_decode(get_the_title($post), ENT_QUOTES) : ($front ? $site : wp_specialchars_decode(wp_get_document_title(), ENT_QUOTES)));
        [$image, $image_id] = self::share_image($post);
        $type = $front ? 'website' : ($post && $post->post_type === 'post' ? 'article' : ($post && self::is_product($post) ? 'product' : 'website'));
        $url = $post ? get_permalink($post) : ($front ? home_url('/') : '');

        $meta = [
            ['name', 'description', $description],
            ['property', 'og:locale', get_locale()],
            ['property', 'og:site_name', $site],
            ['property', 'og:type', $type],
            ['property', 'og:title', $title],
            ['property', 'og:description', $description],
            ['property', 'og:url', $url],
        ];
        if ($image) {
            $meta[] = ['property', 'og:image', $image];
            $size = $image_id ? wp_get_attachment_image_src($image_id, 'full') : null;
            if ($size) {
                $meta[] = ['property', 'og:image:width', (string) $size[1]];
                $meta[] = ['property', 'og:image:height', (string) $size[2]];
            }
        }
        if ($type === 'article') {
            $meta[] = ['property', 'article:published_time', get_post_time('c', true, $post)];
            $meta[] = ['property', 'article:modified_time', get_post_modified_time('c', true, $post)];
        }
        $meta[] = ['name', 'twitter:card', $image ? 'summary_large_image' : 'summary'];
        return $meta;
    }

    /** The custom description, else the excerpt or opening text, else (home page) the tagline. */
    private static function description($post, $front)
    {
        if ($post) {
            $custom = self::get($post)['description'];
            if ($custom !== '') {
                return $custom;
            }
            if (!post_password_required($post)) {
                $text = $post->post_excerpt !== '' ? $post->post_excerpt : strip_shortcodes(excerpt_remove_blocks($post->post_content));
                $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                if ($text !== '') {
                    return self::trim_words($text, self::DESCRIPTION_LENGTH);
                }
            }
        }
        if ($front) {
            return wp_specialchars_decode(get_bloginfo('description'), ENT_QUOTES);
        }
        if (is_category() || is_tag() || is_tax()) {
            return self::trim_words(trim(wp_strip_all_tags(term_description())), self::DESCRIPTION_LENGTH);
        }
        return '';
    }

    private static function trim_words($text, $max)
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space > $max / 2 ? mb_substr($cut, 0, $space) : $cut, " ,.;:") . '…';
    }

    /** [url, attachment id]: the custom share image, else the featured image, else the site logo or icon. */
    private static function share_image($post)
    {
        if ($post) {
            $fields = self::get($post);
            if ($fields['og_image'] !== '') {
                return [$fields['og_image'], $fields['og_image_id']];
            }
            $thumb = get_post_thumbnail_id($post);
            if ($thumb && ($url = wp_get_attachment_image_url($thumb, 'full'))) {
                return [$url, $thumb];
            }
        }
        $logo = (int) get_theme_mod('custom_logo') ?: (int) get_option('site_icon');
        if ($logo && ($url = wp_get_attachment_image_url($logo, 'full'))) {
            return [$url, $logo];
        }
        return ['', 0];
    }

    private static function is_product($post)
    {
        return in_array($post->post_type, ['fluent-products', 'product'], true);
    }

    /* ---------- JSON-LD ---------- */

    /**
     * The JSON-LD nodes Site MCP prints for a page when no SEO plugin is active: WebSite and
     * Organization (or LocalBusiness) on the home page, Article on posts, Product with offers on
     * shop products (unless the shop plugin prints its own), WebPage on other pages.
     */
    public static function schema($post = null, $front = false)
    {
        $post = $post ? get_post($post) : null;
        $nodes = [];
        $home = home_url('/');
        if ($front) {
            $nodes[] = ['@type' => 'WebSite', '@id' => $home . '#website', 'url' => $home, 'name' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), 'publisher' => ['@id' => $home . '#organization']]
                + array_filter(['description' => wp_specialchars_decode(get_bloginfo('description'), ENT_QUOTES)]);
            $nodes[] = self::organization();
        }
        if ($post && !$front) {
            if ($post->post_type === 'post') {
                $nodes[] = self::article($post);
            } elseif (self::is_product($post)) {
                $product = self::product($post);
                if ($product) {
                    $nodes[] = $product;
                }
            } else {
                $nodes[] = self::webpage($post);
            }
        }
        return array_values(apply_filters('site_mcp_seo_schema', $nodes, $post, $front));
    }

    /**
     * The business details used for the home page's schema: name, type (a schema.org type such as
     * LocalBusiness, Store or Organization), description, logo, telephone, email, address (street,
     * locality, region, postal_code, country), opening_hours (schema.org strings like "Mo-Fr 09:00-17:00"),
     * same_as (profile URLs) and price_range. Saved in option site_mcp_seo_business; the address falls
     * back to Fluent Cart's store address.
     */
    public static function business()
    {
        $saved = (array) get_option(self::BUSINESS, []);
        $store = (array) get_option('fluent_cart_store_settings', []);
        $address = array_filter((array) ($saved['address'] ?? [])) + array_filter([
            'street'      => trim(($store['store_address1'] ?? '') . ' ' . ($store['store_address2'] ?? '')),
            'locality'    => $store['store_city'] ?? '',
            'region'      => $store['store_state'] ?? '',
            'postal_code' => $store['store_postcode'] ?? '',
            'country'     => $store['store_country'] ?? '',
        ]);
        $logo = (int) get_theme_mod('custom_logo') ?: (int) get_option('site_icon');
        return array_filter([
            'name'          => ($saved['name'] ?? '') ?: wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            'type'          => ($saved['type'] ?? '') ?: ($address ? 'LocalBusiness' : 'Organization'),
            'description'   => ($saved['description'] ?? '') ?: wp_specialchars_decode(get_bloginfo('description'), ENT_QUOTES),
            'logo'          => ($saved['logo'] ?? '') ?: ($logo ? (string) wp_get_attachment_image_url($logo, 'full') : ''),
            'telephone'     => $saved['telephone'] ?? '',
            'email'         => $saved['email'] ?? '',
            'address'       => $address,
            'opening_hours' => array_values(array_filter((array) ($saved['opening_hours'] ?? []))),
            'same_as'       => array_values(array_filter((array) ($saved['same_as'] ?? []))),
            'price_range'   => $saved['price_range'] ?? '',
        ]);
    }

    /** schema.org opening hours: days ("Mo", "Mo-Fr", "Mo,We,Fr") and an optional time range ("09:00-17:00"). */
    const OPENING_HOURS = '/^(Mo|Tu|We|Th|Fr|Sa|Su)([-,](Mo|Tu|We|Th|Fr|Sa|Su))*( ([01]\d|2[0-4]):[0-5]\d-([01]\d|2[0-4]):[0-5]\d)?$/';
    const ADDRESS_FIELDS = ['street', 'locality', 'region', 'postal_code', 'country'];

    /**
     * Saves changes to the business details (see business()). Only the keys passed change, and within
     * address only the parts passed; an empty value clears a detail. Every value is checked first, so
     * one mistake saves nothing. Returns business() afterwards.
     */
    public static function save_business(array $changes)
    {
        $saved = (array) get_option(self::BUSINESS, []);
        $errors = [];
        foreach (['name' => 200, 'description' => 500, 'price_range' => 20] as $key => $max) {
            if (array_key_exists($key, $changes)) {
                $saved[$key] = trim(sanitize_text_field((string) $changes[$key]));
                if (mb_strlen($saved[$key]) > $max) {
                    $errors[] = "$key is longer than $max characters.";
                }
            }
        }
        if (array_key_exists('type', $changes)) {
            $saved['type'] = trim((string) $changes['type']);
            if ($saved['type'] !== '' && !preg_match('/^[A-Z][A-Za-z]{2,60}$/', $saved['type'])) {
                $errors[] = "type \"{$saved['type']}\" isn't a schema.org type: use one such as Organization, OnlineStore, LocalBusiness or Store, or leave it empty to choose automatically.";
            }
        }
        if (array_key_exists('logo', $changes)) {
            try {
                $saved['logo'] = self::image($changes['logo'])[0];
            } catch (Site_MCP_Error $e) {
                $errors[] = 'logo must be a media library image ID or a full image URL.';
            }
        }
        if (array_key_exists('telephone', $changes)) {
            $saved['telephone'] = trim((string) $changes['telephone']);
            if ($saved['telephone'] !== '' && !preg_match('/^\+?[0-9][0-9 ().\/-]{4,28}$/', $saved['telephone'])) {
                $errors[] = "telephone \"{$saved['telephone']}\" isn't a phone number. Write it as customers would dial it, best with the country code (+44 1422 555 0100).";
            }
        }
        if (array_key_exists('email', $changes)) {
            $saved['email'] = trim((string) $changes['email']);
            if ($saved['email'] !== '' && !is_email($saved['email'])) {
                $errors[] = "email \"{$saved['email']}\" isn't an email address.";
            }
        }
        if (array_key_exists('address', $changes)) {
            $address = $changes['address'];
            if ($address === '' || $address === null || $address === []) {
                $saved['address'] = [];
            } elseif (!is_array($address) || ($unknown = array_diff(array_keys($address), self::ADDRESS_FIELDS))) {
                $errors[] = 'address takes ' . implode(', ', self::ADDRESS_FIELDS) . (empty($unknown) ? '.' : ', not ' . implode(', ', $unknown) . '.');
            } else {
                $saved['address'] = (array) ($saved['address'] ?? []);
                foreach ($address as $key => $value) {
                    $saved['address'][$key] = trim(sanitize_text_field((string) $value));
                }
            }
        }
        if (array_key_exists('opening_hours', $changes)) {
            $saved['opening_hours'] = array_values(array_filter(array_map(function ($line) {
                return trim(preg_replace('/\s+/', ' ', (string) $line));
            }, (array) $changes['opening_hours']), 'strlen'));
            foreach ($saved['opening_hours'] as $line) {
                if (!preg_match(self::OPENING_HOURS, $line)) {
                    $errors[] = "opening_hours \"$line\" isn't in the schema.org form: days then times, such as \"Mo-Fr 09:00-17:00\" or \"Sa 10:00-16:00\".";
                }
            }
        }
        if (array_key_exists('same_as', $changes)) {
            $saved['same_as'] = array_values(array_filter(array_map(function ($url) {
                return trim((string) $url);
            }, (array) $changes['same_as']), 'strlen'));
            foreach ($saved['same_as'] as $url) {
                if (!preg_match('#^https?://[^\s/]+\.[^\s/]+#i', $url)) {
                    $errors[] = "same_as \"$url\" isn't a full web address (https://…).";
                }
            }
            $saved['same_as'] = array_map('esc_url_raw', $saved['same_as']);
        }
        if ($errors) {
            throw new Site_MCP_Error(implode(' ', $errors) . ' Nothing was saved.');
        }
        $saved['address'] = array_filter((array) ($saved['address'] ?? []), 'strlen');
        update_option(self::BUSINESS, array_filter($saved), false);
        return self::business();
    }

    private static function organization()
    {
        $b = self::business();
        $home = home_url('/');
        $node = ['@type' => $b['type'], '@id' => $home . '#organization', 'name' => $b['name'] ?? '', 'url' => $home];
        if (!empty($b['logo'])) {
            $node['logo'] = $b['logo'];
            $node['image'] = $b['logo'];
        }
        foreach (['description' => 'description', 'telephone' => 'telephone', 'email' => 'email', 'price_range' => 'priceRange'] as $from => $to) {
            if (!empty($b[$from])) {
                $node[$to] = $b[$from];
            }
        }
        if (!empty($b['address'])) {
            $a = $b['address'];
            $node['address'] = array_filter([
                '@type'           => 'PostalAddress',
                'streetAddress'   => $a['street'] ?? '',
                'addressLocality' => $a['locality'] ?? '',
                'addressRegion'   => $a['region'] ?? '',
                'postalCode'      => $a['postal_code'] ?? '',
                'addressCountry'  => $a['country'] ?? '',
            ]);
        }
        if (!empty($b['opening_hours'])) {
            $node['openingHours'] = $b['opening_hours'];
        }
        if (!empty($b['same_as'])) {
            $node['sameAs'] = $b['same_as'];
        }
        return $node;
    }

    private static function article($post)
    {
        $url = get_permalink($post);
        [$image] = self::share_image($post);
        $b = self::business();
        $node = [
            '@type'            => 'Article',
            '@id'              => $url . '#article',
            'headline'         => wp_specialchars_decode(get_the_title($post), ENT_QUOTES),
            'url'              => $url,
            'mainEntityOfPage' => $url,
            'datePublished'    => get_post_time('c', true, $post),
            'dateModified'     => get_post_modified_time('c', true, $post),
            'author'           => ['@type' => 'Person', 'name' => get_the_author_meta('display_name', $post->post_author)],
            'publisher'        => array_filter(['@type' => 'Organization', 'name' => $b['name'] ?? '', 'logo' => $b['logo'] ?? '']),
        ];
        $description = self::description($post, false);
        if ($description !== '') {
            $node['description'] = $description;
        }
        if ($image) {
            $node['image'] = $image;
        }
        return $node;
    }

    private static function webpage($post)
    {
        $url = get_permalink($post);
        return array_filter([
            '@type'       => 'WebPage',
            '@id'         => $url . '#webpage',
            'url'         => $url,
            'name'        => wp_specialchars_decode(get_the_title($post), ENT_QUOTES),
            'description' => self::description($post, false),
            'isPartOf'    => ['@id' => home_url('/') . '#website'],
        ]);
    }

    /**
     * A Product node with an Offer (one price) or AggregateOffer (a price range) for a Fluent Cart
     * product, or null when the shop plugin prints its own: WooCommerce always does, and Fluent Cart
     * does from 2.3 unless its fluent_cart/product/schema_enabled filter turns it off.
     */
    private static function product($post)
    {
        if ($post->post_type === 'product') {
            return null;
        }
        if (class_exists('FluentCart\App\Services\Schema\ProductSchema') && apply_filters('fluent_cart/product/schema_enabled', true, ['post_id' => $post->ID])) {
            return null;
        }
        if (!class_exists('FluentCart\App\Models\ProductDetail') || $post->post_status !== 'publish' || post_password_required($post)) {
            return null;
        }
        $detail = \FluentCart\App\Models\ProductDetail::query()->where('post_id', $post->ID)->first();
        if (!$detail) {
            return null;
        }
        $url = get_permalink($post);
        [$image] = self::share_image($post);
        $store = (array) get_option('fluent_cart_store_settings', []);
        $offer = [
            'priceCurrency' => strtoupper($store['currency'] ?? 'USD'),
            'availability'  => $detail->stock_availability === 'out-of-stock' ? 'https://schema.org/OutOfStock' : 'https://schema.org/InStock',
            'url'           => $url,
        ];
        $low = $detail->min_price / 100;
        $high = $detail->max_price / 100;
        $offer = $low === $high
            ? ['@type' => 'Offer', 'price' => number_format($low, 2, '.', '')] + $offer
            : ['@type' => 'AggregateOffer', 'lowPrice' => number_format($low, 2, '.', ''), 'highPrice' => number_format($high, 2, '.', '')] + $offer;
        return array_filter([
            '@type'       => 'Product',
            '@id'         => $url . '#product',
            'name'        => wp_specialchars_decode(get_the_title($post), ENT_QUOTES),
            'url'         => $url,
            'description' => self::description($post, false),
            'image'       => $image,
            'offers'      => $offer,
        ]);
    }
}
