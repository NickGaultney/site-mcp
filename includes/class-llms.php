<?php
defined('ABSPATH') || exit;

/**
 * /llms.txt: a short markdown guide to the site for AI assistants (llmstxt.org), so they
 * describe and cite the business correctly. It's built from what the site already knows (name,
 * tagline, main pages, product categories, contact details); the owner can replace the intro
 * and choose the pages. No rewrite rule: the request is answered before WordPress parses it.
 */
class Site_MCP_Llms
{
    /** Pages that are part of a shop's or account's machinery, not worth an assistant's reading. */
    const SKIP_SLUGS = '/^(cart|basket|checkout|my-account|account|customer-profile|login|log-in|register|registration|receipt|thank-you|order-received|order-review|wishlist)(-|$)/';
    const CONTACT = '/\b(contact|find us|visit us|get in touch)\b/i';
    const OPTIONAL = '/\b(privacy|terms|cookies?|legal|disclaimer|accessibility)\b/i';
    const MAX_PAGES = 30;
    const MAX_CATEGORIES = 50;
    const MAX_INTRO = 3000;
    /** {intro: owner's text, '' = the tagline; pages: page IDs in order, null = chosen automatically}. */
    const OPTION = 'site_mcp_llms';
    /** The built file, so serving it is one query. Cleared whenever something it's built from changes. */
    const CACHE = 'site_mcp_llms_cache';
    /** Options the file is built from. */
    const SOURCES = [
        'blogname', 'blogdescription', 'home', 'permalink_structure', 'show_on_front', 'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy',
        'site_mcp_seo_business', 'fluent_cart_store_settings', 'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id',
        'woocommerce_store_address', 'woocommerce_store_address_2', 'woocommerce_store_city', 'woocommerce_store_postcode', 'woocommerce_default_country', 'default_product_cat',
    ];

    public static function boot()
    {
        add_filter('do_parse_request', [__CLASS__, 'serve'], 0, 1);
        foreach (['save_post', 'deleted_post', 'created_term', 'edited_term', 'delete_term', 'edited_term_taxonomy', 'set_object_terms'] as $hook) {
            add_action($hook, [__CLASS__, 'forget']);
        }
        foreach (['added_option', 'updated_option', 'deleted_option'] as $hook) {
            add_action($hook, function ($option) {
                if ($option === self::OPTION || in_array($option, self::SOURCES, true)) {
                    self::forget();
                }
            });
        }
    }

    public static function forget()
    {
        delete_option(self::CACHE);
    }

    /** The file, from the cache when it's fresh (a day at most, for anything a hook missed). */
    public static function cached()
    {
        $cache = get_option(self::CACHE);
        if (is_array($cache) && ($cache['built'] ?? 0) > time() - DAY_IN_SECONDS && isset($cache['text'])) {
            return $cache['text'];
        }
        $text = self::text();
        update_option(self::CACHE, ['built' => time(), 'text' => $text], false);
        return $text;
    }

    public static function url()
    {
        return home_url('/llms.txt');
    }

    public static function settings()
    {
        $saved = get_option(self::OPTION, []);
        return (is_array($saved) ? $saved : []) + ['intro' => '', 'pages' => null];
    }

    /** Saves changes to the intro and/or pages (see OPTION). Returns the new settings. */
    public static function save(array $changes)
    {
        $settings = self::settings();
        if (array_key_exists('intro', $changes)) {
            $intro = trim(sanitize_textarea_field((string) $changes['intro']));
            if (mb_strlen($intro) > self::MAX_INTRO) {
                throw new Site_MCP_Error('The intro is ' . mb_strlen($intro) . ' characters long. Keep it under ' . self::MAX_INTRO . ': a short summary and a few lines of detail. Nothing was saved.');
            }
            $settings['intro'] = $intro;
        }
        if (array_key_exists('pages', $changes)) {
            $settings['pages'] = self::chosen($changes['pages']);
        }
        update_option(self::OPTION, $settings, false);
        return $settings;
    }

    /** Checks a list of page IDs ('auto' or null for automatic). Throws, naming the IDs that can't be listed. */
    private static function chosen($pages)
    {
        if ($pages === null || $pages === 'auto') {
            return null;
        }
        if (!is_array($pages)) {
            throw new Site_MCP_Error('pages must be a list of page IDs, or "auto". Nothing was saved.');
        }
        $ids = array_values(array_unique(array_map('intval', $pages)));
        $bad = array_filter($ids, function ($id) {
            $page = get_post($id);
            return !$page || $page->post_type !== 'page' || $page->post_status !== 'publish' || $page->post_password !== '';
        });
        if ($bad) {
            throw new Site_MCP_Error('These IDs aren\'t published pages open to everyone, so they can\'t be listed: ' . implode(', ', $bad) . '. Find pages with posts_list post_type=page. Nothing was saved.');
        }
        if (count($ids) > self::MAX_PAGES) {
            throw new Site_MCP_Error('List at most ' . self::MAX_PAGES . ' pages: the ones that best explain the business. Nothing was saved.');
        }
        return $ids;
    }

    /** The pages listed now: the owner's choice, or the automatic one. */
    public static function pages()
    {
        $chosen = self::settings()['pages'];
        if (!is_array($chosen)) {
            return self::auto_pages();
        }
        $pages = array_map('get_post', $chosen);
        return array_values(array_filter($pages, function ($page) {
            return $page && $page->post_status === 'publish' && $page->post_password === '';
        }));
    }

    public static function serve($do)
    {
        $path = wp_parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if ($path !== wp_parse_url(home_url('/llms.txt'), PHP_URL_PATH)) {
            return $do;
        }
        $text = self::cached();
        $etag = '"' . md5($text) . '"';
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-cache'); // Caches may keep it but must check the ETag, so changes show at once.
        header("ETag: $etag");
        if (trim(wp_unslash((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))) === $etag) {
            status_header(304);
            exit;
        }
        status_header(200);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
            echo $text;
        }
        exit;
    }

    /** The file as markdown. */
    public static function text()
    {
        $out = '# ' . self::line(get_bloginfo('name')) . "\n";
        $intro = self::settings()['intro'];
        $paragraphs = $intro !== '' ? self::paragraphs($intro) : array_filter([self::line(get_bloginfo('description'))], 'strlen');
        if ($paragraphs) {
            // The first paragraph is the summary, as a blockquote; the rest is detail.
            $paragraphs[0] = '> ' . str_replace("\n", "\n> ", $paragraphs[0]);
            $out .= "\n" . implode("\n\n", $paragraphs) . "\n";
        }
        $details = [];
        foreach (self::contact() as $label => $value) {
            $details[] = self::line($label) . ': ' . self::line($value);
        }
        if ($details) {
            $out .= "\n" . implode("  \n", $details) . "\n";
        }
        $sections = ['Pages' => [], 'Shop' => self::shop(), 'Contact' => [], 'Optional' => []];
        $shop = self::shop_page();
        foreach (self::pages() as $page) {
            if ($shop && $page->ID === $shop->ID) {
                continue; // Already first under Shop.
            }
            $sections[self::section($page)][] = self::link($page->post_title, get_permalink($page), has_excerpt($page) ? $page->post_excerpt : '');
        }
        foreach (array_filter($sections) as $title => $links) {
            $out .= "\n## $title\n\n" . implode("\n", $links) . "\n";
        }
        return $out;
    }

    /**
     * Contact details from the store's settings (Fluent Cart, else WooCommerce), as label => value.
     * Filter site_mcp_llms_contact to add more, e.g. a phone number or opening hours.
     */
    private static function contact()
    {
        $fluent = get_option('fluent_cart_store_settings', []);
        $fluent = is_array($fluent) ? $fluent : [];
        $parts = array_map(function ($key) use ($fluent) {
            return $fluent["store_$key"] ?? '';
        }, ['address1', 'address2', 'city', 'state', 'postcode', 'country']);
        if (!trim((string) ($fluent['store_address1'] ?? ''))) {
            [$country, $state] = array_pad(explode(':', (string) get_option('woocommerce_default_country')), 2, '');
            $parts = [get_option('woocommerce_store_address'), get_option('woocommerce_store_address_2'), get_option('woocommerce_store_city'), $state, get_option('woocommerce_store_postcode'), $country];
            if (!trim((string) $parts[0])) {
                $parts = [];
            }
        }
        $address = implode(', ', array_filter(array_map(function ($part) {
            return self::line($part);
        }, $parts), 'strlen'));
        $contact = $address !== '' ? ['Address' => $address] : [];
        return array_filter((array) apply_filters('site_mcp_llms_contact', $contact), function ($value) {
            return self::line($value) !== '';
        });
    }

    /** The shop's page (or product archive) and its product categories that have products. */
    private static function shop()
    {
        $links = [];
        if ($page = self::shop_page()) {
            $links[] = self::link($page->post_title, get_permalink($page), has_excerpt($page) ? $page->post_excerpt : '');
        } else {
            foreach (['fluent-products', 'product'] as $type) {
                if (post_type_exists($type) && ($url = get_post_type_archive_link($type))) {
                    $links[] = self::link('All products', $url);
                    break;
                }
            }
        }
        foreach (['product-categories', 'product_cat'] as $taxonomy) {
            if (!taxonomy_exists($taxonomy)) {
                continue;
            }
            $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => true, 'orderby' => 'name', 'number' => self::MAX_CATEGORIES, 'exclude' => $taxonomy === 'product_cat' ? [(int) get_option('default_product_cat')] : []]);
            foreach (is_array($terms) ? $terms : [] as $term) {
                if (is_wp_error(get_term_link($term))) {
                    continue;
                }
                $links[] = self::link($term->name, get_term_link($term), mb_strimwidth(self::line($term->description), 0, 200, '…'));
            }
        }
        return $links;
    }

    private static function shop_page()
    {
        $fluent = get_option('fluent_cart_store_settings', []);
        $page = get_post((int) ($fluent['shop_page_id'] ?? 0) ?: (int) get_option('woocommerce_shop_page_id'));
        return $page && $page->post_type === 'page' && $page->post_status === 'publish' ? $page : null;
    }

    /** Which section a page belongs in. */
    private static function section(WP_Post $page)
    {
        if ($page->ID === (int) get_option('wp_page_for_privacy_policy') || preg_match(self::OPTIONAL, $page->post_title . ' ' . str_replace('-', ' ', $page->post_name))) {
            return 'Optional';
        }
        if (preg_match(self::CONTACT, $page->post_title . ' ' . str_replace('-', ' ', $page->post_name))) {
            return 'Contact';
        }
        return 'Pages';
    }

    /** Top-level published pages, in menu order, without the home page or the site's machinery. */
    private static function auto_pages()
    {
        $skip = array_merge([(int) get_option('page_on_front'), (int) get_option('page_for_posts')], self::store_pages());
        $pages = get_posts(['post_type' => 'page', 'post_status' => 'publish', 'post_parent' => 0, 'has_password' => false, 'orderby' => ['menu_order' => 'ASC', 'title' => 'ASC'], 'numberposts' => 100]);
        $pages = array_filter($pages, function ($page) use ($skip) {
            return !in_array($page->ID, $skip, true) && !preg_match(self::SKIP_SLUGS, $page->post_name);
        });
        return array_slice(array_values($pages), 0, self::MAX_PAGES);
    }

    /** Fluent Cart's and WooCommerce's own pages (shop, cart, checkout, account…). */
    private static function store_pages()
    {
        $ids = [];
        $fluent = get_option('fluent_cart_store_settings', []);
        foreach (is_array($fluent) ? $fluent : [] as $key => $value) {
            if (str_ends_with($key, '_page_id')) {
                $ids[] = (int) $value;
            }
        }
        foreach (['shop', 'cart', 'checkout', 'myaccount'] as $key) {
            $ids[] = (int) get_option("woocommerce_{$key}_page_id");
        }
        return array_values(array_filter($ids));
    }

    /** The owner's intro as markdown paragraphs. Headings aren't allowed before the lists, so they become plain lines. */
    private static function paragraphs($text)
    {
        $text = preg_replace('/^[ \t]*#+[ \t]*/m', '', str_replace("\r", '', $text));
        $paragraphs = array_map(function ($p) {
            return trim(preg_replace('/[ \t]+$/m', '', $p));
        }, preg_split('/\n\s*\n/', trim($text)));
        return array_values(array_filter($paragraphs, 'strlen'));
    }

    private static function link($name, $url, $notes = '')
    {
        $notes = self::line($notes);
        $name = self::line($name) ?: urldecode(basename(untrailingslashit(wp_parse_url($url, PHP_URL_PATH) ?: $url)));
        return '- [' . str_replace(['[', ']'], ['(', ')'], $name) . '](' . esc_url_raw($url) . ')' . ($notes !== '' ? ": $notes" : '');
    }

    /** Plain text on one line, with entities decoded. */
    private static function line($text)
    {
        return trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }
}
