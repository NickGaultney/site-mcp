<?php
defined('ABSPATH') || exit;

/**
 * What the AI & LLMs checks look for in the pages crawlers and assistants
 * actually get: how complete the business and product details in the schema
 * are, and whether a page's text is there without running JavaScript (most AI
 * crawlers don't run it), and whether there are questions and answers to quote.
 * The checks are registered in includes/audits/llm.php and kept short; this
 * class reads the pages for them, and draws the tab's own cards and the
 * Business details form.
 */
class Site_MCP_Ai_Check
{
    /** schema.org types that describe a business: Organization and LocalBusiness and the common kinds of each. */
    const BUSINESS_TYPES = '/^(Organization|Corporation|NGO|LocalBusiness|OnlineBusiness|OnlineStore)$|(Business|Store|Shop|Restaurant|Service|Agency|Office|Studio|Cafe|Bakery)$/';
    /** Types that need a place customers can find: LocalBusiness and its kinds (not OnlineBusiness or OnlineStore). */
    const LOCAL_TYPES = '/^(?!Online)(LocalBusiness|Store|Restaurant|Cafe|Bakery|.*(Business|Store|Shop|Service|Agency|Office|Studio))$/';
    /** Text visible without JavaScript below which a page counts as empty. */
    const MIN_TEXT = 200;

    /** [short name for a title, item label] of each business detail. */
    const BUSINESS_FIELDS = [
        'name'        => ['name', 'Business name (name)'],
        'logo'        => ['logo', 'Logo (logo)'],
        'contact'     => ['phone number or email', 'Phone number or email (telephone, email)'],
        'telephone'   => ['phone number', 'Phone number (telephone)'],
        'address'     => ['address', 'Address (address)'],
        'street'      => ['street address', 'Street address (streetAddress)'],
        'locality'    => ['town or city', 'Town or city (addressLocality)'],
        'postal_code' => ['postcode', 'Postcode or ZIP code (postalCode)'],
        'country'     => ['country', 'Country (addressCountry)'],
        'hours'       => ['opening hours', 'Opening hours (openingHours)'],
        'same_as'     => ['same-as links', 'Same-as links (sameAs): the business\'s profiles on social networks and listing sites'],
    ];

    /** The schema node on a page that describes the business, or null. */
    public static function business_node(array $nodes)
    {
        foreach ($nodes as $node) {
            foreach ((array) ($node['@type'] ?? []) as $type) {
                if (is_string($type) && preg_match(self::BUSINESS_TYPES, $type)) {
                    return $node;
                }
            }
        }
        return null;
    }

    public static function is_local(array $node)
    {
        foreach ((array) ($node['@type'] ?? []) as $type) {
            if (is_string($type) && preg_match(self::LOCAL_TYPES, $type)) {
                return true;
            }
        }
        return false;
    }

    /** Keys of BUSINESS_FIELDS missing from a business node. Addresses and opening hours are only expected of local businesses. */
    public static function business_gaps(array $node)
    {
        $has = function ($key) use ($node) {
            return !empty($node[$key]);
        };
        $missing = [];
        if (!$has('name')) {
            $missing[] = 'name';
        }
        if (!$has('logo') && !$has('image')) {
            $missing[] = 'logo';
        }
        if (self::is_local($node)) {
            if (!$has('telephone')) {
                $missing[] = 'telephone';
            }
            $address = $node['address'] ?? null;
            if (!$address) {
                $missing[] = 'address';
            } elseif (is_array($address)) {
                foreach (['street' => 'streetAddress', 'locality' => 'addressLocality', 'postal_code' => 'postalCode', 'country' => 'addressCountry'] as $field => $key) {
                    if (empty($address[$key])) {
                        $missing[] = $field;
                    }
                }
            }
            if (!$has('openingHours') && !$has('openingHoursSpecification')) {
                $missing[] = 'hours';
            }
        } elseif (!$has('telephone') && !$has('email') && !$has('contactPoint')) {
            $missing[] = 'contact';
        }
        if (!$has('sameAs')) {
            $missing[] = 'same_as';
        }
        return $missing;
    }

    /** Titles of question-and-answer pages. */
    const FAQ_TITLE = '/\b(faqs?|frequently asked|questions|q ?& ?a)\b/i';
    /** Blocks and schema that hold questions and answers: Yoast's and Rank Math's FAQ blocks, FAQPage schema. */
    const FAQ_MARKERS = ['wp:yoast/faq-block', 'wp:rank-math/faq-block', 'FAQPage'];

    /** A published page or post with questions and answers on it (by its title, an FAQ block, or three headings that ask questions), or null. */
    public static function faq_post()
    {
        global $wpdb;
        $types = array_diff(get_post_types(['public' => true]), ['attachment']);
        $in = implode(',', array_map(function ($type) use ($wpdb) {
            return $wpdb->prepare('%s', $type);
        }, $types));
        $likes = [];
        foreach (array_merge(self::FAQ_MARKERS, ['?</h', 'wp:details']) as $needle) {
            $likes[] = $wpdb->prepare('post_content LIKE %s', '%' . $wpdb->esc_like($needle) . '%');
        }
        $rows = $wpdb->get_results("SELECT ID, post_title, post_content FROM $wpdb->posts WHERE post_status = 'publish' AND post_password = '' AND post_type IN ($in) AND (post_title REGEXP 'faq|frequently|question|q ?& ?a' OR " . implode(' OR ', $likes) . ') ORDER BY menu_order, ID LIMIT 200');
        foreach ($rows as $row) {
            if (preg_match(self::FAQ_TITLE, $row->post_title)) {
                return (int) $row->ID;
            }
            foreach (self::FAQ_MARKERS as $marker) {
                if (str_contains($row->post_content, $marker)) {
                    return (int) $row->ID;
                }
            }
            if (preg_match_all('#<h[2-6][^>]*>[^<]*\?\s*</h[2-6]>#i', $row->post_content) >= 3 || substr_count($row->post_content, '<!-- wp:details') >= 3) {
                return (int) $row->ID;
            }
        }
        return null;
    }

    /** Questions customers of this business are likely to ask an assistant, for the FAQ suggestion. */
    public static function faq_questions()
    {
        $questions = ['What do you make or sell, and what makes it different?'];
        if (self::products(1)) {
            $questions[] = 'How long does delivery take, and where do you send orders?';
            $questions[] = 'Can I return or exchange something?';
            foreach (['product-categories', 'product_cat'] as $taxonomy) {
                $terms = taxonomy_exists($taxonomy) ? get_terms(['taxonomy' => $taxonomy, 'orderby' => 'count', 'order' => 'DESC', 'number' => 1, 'hide_empty' => true]) : [];
                if ($terms && !is_wp_error($terms)) {
                    $questions[] = 'How do I choose the right ' . strtolower($terms[0]->name) . '?';
                    break;
                }
            }
        }
        $questions[] = !empty(Site_MCP_Seo::business()['address']) ? 'Where are you, and when are you open?' : 'How can I get in touch, and how quickly do you reply?';
        return $questions;
    }

    /** Shop products, by the post types Fluent Cart and WooCommerce use. */
    const PRODUCT_TYPES = ['fluent-products', 'product'];

    /** Published products, most recently changed first. */
    public static function products($limit = 10)
    {
        $types = array_values(array_filter(self::PRODUCT_TYPES, 'post_type_exists'));
        return $types ? get_posts(['post_type' => $types, 'post_status' => 'publish', 'has_password' => false, 'orderby' => 'modified', 'order' => 'DESC', 'numberposts' => $limit]) : [];
    }

    /** The Product nodes on a page. */
    public static function product_nodes(array $nodes)
    {
        return array_values(array_filter($nodes, function ($node) {
            return in_array('Product', (array) ($node['@type'] ?? []), true) || in_array('ProductGroup', (array) ($node['@type'] ?? []), true);
        }));
    }

    /** What a Product node lacks of: image, description, price, currency, availability (name too, rarely). */
    public static function product_gaps(array $node)
    {
        $missing = array_values(array_filter(['name', 'image', 'description'], function ($key) use ($node) {
            return empty($node[$key]);
        }));
        // Offers can be one Offer, a list, or an AggregateOffer holding offers of its own.
        $offers = [];
        $queue = isset($node['offers']) ? (array_is_list((array) $node['offers']) ? (array) $node['offers'] : [$node['offers']]) : [];
        while ($queue) {
            $offer = array_shift($queue);
            if (!is_array($offer)) {
                continue;
            }
            $offers[] = $offer;
            foreach (isset($offer['offers']) ? (array_is_list((array) $offer['offers']) ? (array) $offer['offers'] : [$offer['offers']]) : [] as $inner) {
                $queue[] = $inner;
            }
        }
        $any = function (callable $has) use ($offers) {
            foreach ($offers as $offer) {
                if ($has($offer)) {
                    return true;
                }
            }
            return false;
        };
        if (!$any(function ($o) {
            return isset($o['price']) && $o['price'] !== '' || isset($o['lowPrice']) || isset($o['priceSpecification']['price']);
        })) {
            $missing[] = 'price';
        }
        if (!$any(function ($o) {
            return !empty($o['priceCurrency']) || !empty($o['priceSpecification']['priceCurrency']);
        })) {
            $missing[] = 'currency';
        }
        if (!$any(function ($o) {
            return !empty($o['availability']);
        })) {
            $missing[] = 'availability';
        }
        return $missing;
    }

    /**
     * Whether a page's main content only appears when JavaScript runs: little text in the HTML itself,
     * and a sign that a script fills it in (an empty app container, a "turn on JavaScript" message, or
     * scripts inside the content). A page that is simply short has none of those signs.
     */
    public static function needs_javascript($html)
    {
        $html = preg_replace('#<!--.*?-->#s', '', (string) $html);
        $body = preg_match('#<body[^>]*>(.*)</body>#si', $html, $m) ? $m[1] : $html;
        if (preg_match('#<main[\s>].*</main>#si', $body, $m)) {
            $main = $m[0];
        } else {
            $main = preg_replace('#<(header|footer|nav|aside)[\s>].*?</\1>#si', '', $body);
        }
        if (mb_strlen(self::visible_text($main)) >= self::MIN_TEXT) {
            return false;
        }
        $code = 0;
        preg_match_all('#<script(\s[^>]*)?>(.*?)</script>#si', $main, $scripts, PREG_SET_ORDER);
        foreach ($scripts as $script) {
            if (!preg_match('#type=["\']?(application/(ld\+)?json|importmap|speculationrules)#i', $script[1] ?? '')) {
                $code += strlen(trim($script[2])) + (preg_match('#\ssrc=#i', $script[1] ?? '') ? 500 : 0);
            }
        }
        return $code >= 100
            || preg_match('#<div[^>]+id=["\'](root|app|__next|__nuxt|___gatsby|svelte|q-app)["\'][^>]*>\s*</div>#i', $body)
            || preg_match('#<noscript[^>]*>[^<]*(enable|turn on|requires?)[^<]*javascript#i', $body);
    }

    /** The text a crawler that doesn't run scripts reads in a piece of HTML. */
    public static function visible_text($html)
    {
        $html = preg_replace('#<(script|style|template|noscript|svg|iframe)[\s>].*?</\1>#si', ' ', (string) $html);
        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** The pages the JavaScript check reads: the home page, then the main pages that /llms.txt lists. Post IDs, or the home URL when the home page is a list of posts. */
    public static function key_pages($limit = 10)
    {
        $front = (int) get_option('page_on_front');
        $pages = [get_option('show_on_front') === 'page' && $front ? $front : home_url('/')];
        foreach (Site_MCP_Llms::pages() as $page) {
            $pages[] = $page->ID;
        }
        return array_slice(array_unique($pages, SORT_REGULAR), 0, $limit);
    }

    /** "a, b and c" (or "a, b or c"). */
    public static function list_words(array $words, $and = 'and')
    {
        $last = array_pop($words);
        return $words ? implode(', ', $words) . " $and " . $last : (string) $last;
    }

    /** Where the business details are set, for findings: Site MCP's own, or the SEO plugin's settings. */
    public static function business_where()
    {
        switch (Site_MCP_Seo::mode()) {
            case 'yoast':
                return 'Yoast SEO prints this site\'s business details: fill them in under Yoast SEO → Settings → Site representation (the address and opening hours need its Local SEO add-on). Business details saved in Site MCP are still used in /llms.txt.';
            case 'rank-math':
                return 'Rank Math prints this site\'s business details: fill them in under Rank Math → Titles & Meta → Local SEO. Business details saved in Site MCP are still used in /llms.txt.';
            case 'other':
                return Site_MCP_Seo::plugin() . ' prints this site\'s business details, so fill them in in its settings. Business details saved in Site MCP are still used in /llms.txt.';
        }
        return 'Fill them in under Business details on the AI & LLMs tab of Site Check, or ask Claude (it uses business_details_update). The logo is the site logo or site icon.';
    }

    /* ---------- The AI & LLMs tab ---------- */

    const TYPES = ['' => 'Choose automatically', 'Organization' => 'Organization', 'OnlineStore' => 'Online shop', 'LocalBusiness' => 'Local business', 'Store' => 'Shop with premises', 'HobbyShop' => 'Craft or hobby shop', 'ProfessionalService' => 'Professional service', 'Restaurant' => 'Restaurant or café'];

    /** The Business details form: saves, then re-runs the section so the finding clears. */
    public static function save()
    {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('site_mcp_business');
        $post = wp_unslash($_POST);
        $lines = function ($key) use ($post) {
            return array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string) ($post[$key] ?? ''))), 'strlen'));
        };
        $changes = [
            'type'          => (string) ($post['type'] ?? ''),
            'telephone'     => (string) ($post['telephone'] ?? ''),
            'email'         => (string) ($post['email'] ?? ''),
            'address'       => array_map(function ($key) use ($post) {
                return (string) ($post[$key] ?? '');
            }, array_combine(Site_MCP_Seo::ADDRESS_FIELDS, Site_MCP_Seo::ADDRESS_FIELDS)),
            'opening_hours' => $lines('opening_hours'),
            'same_as'       => $lines('same_as'),
        ];
        try {
            Site_MCP_Seo::save_business($changes);
            Site_MCP_Log::add('business_details_update', $changes + ['from' => 'Site Check'], 'ok', 'Saved the business details.');
            Site_MCP_Health::$exempt = true;
            Site_MCP_Audit::run('llm');
            Site_MCP_Site_Check::notice('ok', 'Saved the business details, and ran the AI & LLMs checks again.');
        } catch (Site_MCP_Error $e) {
            Site_MCP_Site_Check::notice('error', $e->getMessage());
        }
        wp_safe_redirect(Site_MCP_Site_Check::url('llm'));
        exit;
    }

    public static function render_tab($key)
    {
        Site_MCP_Site_Check::findings('llm', $key);
        self::visits_card();
        self::business_card();
        self::access_card();
    }

    private static function visits_card()
    {
        $v = Site_MCP_Analytics::ai_visits('30d');
        ?>
        <section class="smcpc-card" id="smcpc-ai-visits">
            <h2>Visits from AI assistants</h2>
            <p>
                <strong class="smcpc-score"><?php echo (int) $v['total']; ?></strong>
                <?php echo esc_html(($v['total'] === 1 ? 'visit' : 'visits') . ' from AI assistants in the last 30 days'); ?>
                <span class="smcpc-muted"><?php echo esc_html('(' . (int) $v['previous'] . ' in the 30 days before).'); ?></span>
            </p>
            <?php if ($v['assistants']) : ?>
                <div class="smcpc-columns">
                    <ul class="smcpc-counts" id="smcpc-ai-assistants" aria-label="By assistant">
                        <?php foreach ($v['assistants'] as $row) : ?>
                            <li><span><?php echo esc_html($row['name']); ?></span> <strong><?php echo (int) $row['visitors']; ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                    <ul class="smcpc-counts" id="smcpc-ai-pages" aria-label="Pages they arrived on">
                        <?php foreach ($v['pages'] as $row) : ?>
                            <li><span><?php echo esc_html($row['name']); ?></span> <strong><?php echo (int) $row['visitors']; ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <p class="smcpc-muted">
                <?php echo esc_html(Site_MCP_Analytics::enabled()
                    ? 'People who followed a link from ChatGPT, Perplexity, Claude, Gemini, Copilot and other assistants, from the site\'s own analytics. Each person counts once a day. Some assistants hide where a visitor came from, so the real number is higher.'
                    : 'Analytics is switched off under Settings → Site MCP, so new visits aren\'t counted.'); ?>
                <a href="<?php echo esc_url(admin_url('admin.php?page=site-mcp-analytics')); ?>">Analytics</a>
            </p>
        </section>
        <?php
    }

    private static function business_card()
    {
        $saved = (array) get_option(Site_MCP_Seo::BUSINESS, []);
        $address = (array) ($saved['address'] ?? []);
        $shown = Site_MCP_Seo::business();
        $field = function ($name, $label, $value, $placeholder = '', $type = 'text') {
            echo '<p class="smcpc-field"><label for="smcpc-b-' . esc_attr($name) . '">' . esc_html($label) . '</label>'
                . '<input type="' . esc_attr($type) . '" class="regular-text" id="smcpc-b-' . esc_attr($name) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" placeholder="' . esc_attr($placeholder) . '"></p>';
        };
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="smcpc-card smcpc-form" id="smcpc-business">
            <?php wp_nonce_field('site_mcp_business'); ?>
            <input type="hidden" name="action" value="site_mcp_business">
            <h2>Business details</h2>
            <p>What AI assistants and search engines say about where the business is, when it's open and how to reach it. They're added to the home page's schema and to /llms.txt. The name, description and logo come from the site title, tagline and logo. <?php echo Site_MCP_Seo::mode() === 'site-mcp' ? '' : esc_html(self::business_where()); ?></p>
            <p class="smcpc-field">
                <label for="smcpc-b-type">Kind of business</label>
                <select id="smcpc-b-type" name="type">
                    <?php foreach (self::TYPES as $value => $label) : ?>
                        <option value="<?php echo esc_attr($value); ?>" <?php selected($saved['type'] ?? '', $value); ?>><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                    <?php if (!empty($saved['type']) && !isset(self::TYPES[$saved['type']])) : ?>
                        <option value="<?php echo esc_attr($saved['type']); ?>" selected><?php echo esc_html($saved['type']); ?></option>
                    <?php endif; ?>
                </select>
            </p>
            <?php
            $field('telephone', 'Phone', $saved['telephone'] ?? '', '+1 555 010 0100', 'tel');
            $field('email', 'Email', $saved['email'] ?? '', '', 'email');
            $field('street', 'Street address', $address['street'] ?? '', $shown['address']['street'] ?? '');
            $field('locality', 'Town or city', $address['locality'] ?? '', $shown['address']['locality'] ?? '');
            $field('region', 'County, state or region', $address['region'] ?? '', $shown['address']['region'] ?? '');
            $field('postal_code', 'Postcode or ZIP code', $address['postal_code'] ?? '', $shown['address']['postal_code'] ?? '');
            $field('country', 'Country code', $address['country'] ?? '', $shown['address']['country'] ?? 'US');
            ?>
            <p class="smcpc-field">
                <label for="smcpc-b-hours">Opening hours</label>
                <textarea id="smcpc-b-hours" name="opening_hours" rows="3" class="regular-text" placeholder="Mo-Fr 09:00-17:00&#10;Sa 10:00-16:00"><?php echo esc_textarea(implode("\n", (array) ($saved['opening_hours'] ?? []))); ?></textarea>
                <span class="smcpc-muted">One line per set of days: Mo Tu We Th Fr Sa Su, then the times. Leave empty if customers can't visit.</span>
            </p>
            <p class="smcpc-field">
                <label for="smcpc-b-same-as">Profiles and listings</label>
                <textarea id="smcpc-b-same-as" name="same_as" rows="3" class="regular-text" placeholder="https://www.instagram.com/…"><?php echo esc_textarea(implode("\n", (array) ($saved['same_as'] ?? []))); ?></textarea>
                <span class="smcpc-muted">One web address per line: Instagram, Facebook, Google Business Profile, Etsy and so on.</span>
            </p>
            <p><button type="submit" class="button button-primary">Save business details</button></p>
        </form>
        <?php
    }

    private static function access_card()
    {
        $settings = admin_url('options-general.php?page=site-mcp');
        ?>
        <section class="smcpc-card" id="smcpc-ai-access">
            <h2>What AI assistants can read</h2>
            <ul class="smcpc-items">
                <li><a href="<?php echo esc_url(Site_MCP_Llms::url()); ?>" target="_blank" rel="noopener">/llms.txt</a>, the guide to this site for AI assistants, is built from the site and kept up to date. <a href="<?php echo esc_url($settings . '#smcp-llms'); ?>">Edit its intro and pages</a>.</li>
                <li>AI search and assistant bots may read the site, so they can cite it. AI training bots are <?php echo Site_MCP_Robots::blocking() ? 'blocked' : 'allowed'; ?>. <a href="<?php echo esc_url($settings . '#smcp-ai-crawlers'); ?>">Change this</a>.</li>
            </ul>
        </section>
        <?php
    }
}
