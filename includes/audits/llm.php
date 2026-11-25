<?php
defined('ABSPATH') || exit;

/* The AI & LLMs tab on Site Check, and its checks: what AI assistants and their crawlers can learn about the business from the site. */

add_action('site_mcp_site_check_tabs', function () {
    Site_MCP_Site_Check::tab('llm', ['label' => 'AI & LLMs', 'order' => 30, 'section' => 'llm', 'render' => [Site_MCP_Ai_Check::class, 'render_tab']]);
});
add_action('admin_post_site_mcp_business', [Site_MCP_Ai_Check::class, 'save']);

add_action('site_mcp_register_audits', function () {
    Site_MCP_Audit::check('business_schema', [
        'section'  => 'llm',
        'severity' => 'warning',
        'title'    => 'Business details in the schema',
        'run'      => function () {
            $page = Site_MCP_Seo::page(home_url('/'));
            $node = Site_MCP_Ai_Check::business_node($page['schema']);
            if (!$node) {
                return [
                    'id'          => 'business_schema_missing',
                    'title'       => 'The home page doesn\'t describe the business for AI assistants',
                    'explanation' => 'AI assistants and search engines read the business details in the home page\'s schema (structured data that visitors don\'t see) to answer questions such as where the business is, when it\'s open and how to reach it. This home page has none, so they have to guess. ' . Site_MCP_Ai_Check::business_where(),
                ];
            }
            $missing = Site_MCP_Ai_Check::business_gaps($node);
            if (!$missing) {
                return null;
            }
            return [
                'id'          => 'business_schema_incomplete',
                'title'       => 'The business details for AI assistants are missing the ' . Site_MCP_Ai_Check::list_words(array_map(function ($key) {
                    return Site_MCP_Ai_Check::BUSINESS_FIELDS[$key][0];
                }, $missing)),
                'explanation' => 'AI assistants and search engines read the business details in the home page\'s schema (structured data that visitors don\'t see) to answer questions such as where the business is, when it\'s open and how to reach it. Without these they guess, or send people elsewhere. Same-as links tell them which social profiles and listings are this business\'s. ' . Site_MCP_Ai_Check::business_where(),
                'items'       => array_map(function ($key) {
                    return Site_MCP_Ai_Check::BUSINESS_FIELDS[$key][1];
                }, $missing),
            ];
        },
    ]);

    Site_MCP_Audit::check('product_schema', [
        'section'  => 'llm',
        'severity' => 'warning',
        'title'    => 'Product details in the schema',
        'applies'  => function () {
            return (bool) array_filter(Site_MCP_Ai_Check::PRODUCT_TYPES, 'post_type_exists');
        },
        'run'      => function () {
            Site_MCP_Health::$exempt = true; // Reads up to ten product pages.
            $items = [];
            foreach (Site_MCP_Ai_Check::products() as $product) {
                $page = Site_MCP_Seo::page($product);
                // A product page with no Product schema at all is the SEO tab's finding.
                $nodes = Site_MCP_Ai_Check::product_nodes($page['schema']);
                if ($page['status'] !== 200 || !$nodes) {
                    continue;
                }
                $missing = Site_MCP_Ai_Check::product_gaps($nodes[0]);
                if ($missing) {
                    $items[] = [
                        'label' => get_the_title($product) . ': no ' . Site_MCP_Ai_Check::list_words($missing, 'or'),
                        'url'   => get_permalink($product),
                        'edit'  => (string) get_edit_post_link($product->ID, 'raw'),
                    ];
                }
            }
            if (!$items) {
                return null;
            }
            return [
                'id'          => 'product_schema_incomplete',
                'title'       => count($items) === 1 ? 'A product is missing details AI assistants use to recommend it' : count($items) . ' products are missing details AI assistants use to recommend them',
                'explanation' => 'When someone asks an AI assistant or a search engine what to buy, it reads each product page\'s schema (structured data that visitors don\'t see) for the price, the currency, whether it\'s in stock, a picture and a description. Products without these are left out or shown with wrong details. They come from the product itself: give it a price, stock status, featured image and short description in the shop\'s product editor. The ten most recently changed products are checked.',
                'items'       => $items,
            ];
        },
    ]);

    Site_MCP_Audit::check('llms_txt_served', [
        'section'  => 'llm',
        'severity' => 'warning',
        'title'    => '/llms.txt is served',
        'run'      => function () {
            require_once ABSPATH . 'wp-admin/includes/file.php';
            foreach (array_unique([get_home_path(), ABSPATH]) as $dir) {
                if (is_file($dir . 'llms.txt')) {
                    return [
                        'id'          => 'llms_txt_file',
                        'title'       => 'An llms.txt file on the server replaces the one Site MCP keeps up to date',
                        'explanation' => 'AI assistants read /llms.txt to learn what the business is and which pages matter. The web server sends them the file ' . $dir . 'llms.txt instead of the guide Site MCP builds from the site, so they get whatever that file says, however old. Delete or rename it to use Site MCP\'s, which you can edit under Settings → Site MCP or with Claude (llms_txt_update).',
                    ];
                }
            }
            $url = Site_MCP_Llms::url();
            $response = Site_MCP_Seo::visit($url, ['timeout' => 15, 'redirection' => 0]);
            if (is_wp_error($response)) {
                throw new Site_MCP_Error("Couldn't load $url: " . $response->get_error_message());
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $body = rtrim(wp_remote_retrieve_body($response));
            if ($status === 200 && in_array($body, [rtrim(Site_MCP_Llms::text()), rtrim(Site_MCP_Llms::cached())], true)) {
                return null;
            }
            return [
                'id'          => 'llms_txt_not_served',
                'title'       => $status === 200 ? 'Something other than Site MCP answers /llms.txt' : "AI assistants can't read /llms.txt (it answers $status)",
                'explanation' => 'AI assistants read ' . $url . ' to learn what the business is and which pages matter, and Site MCP builds it from the site. Visitors aren\'t getting that file: something answers before WordPress does, such as a web server rule for .txt files, another plugin, or a page cache keeping an old copy. Ask your host, or clear the cache, so the address reaches WordPress.',
            ];
        },
    ]);

    Site_MCP_Audit::check('llms_txt_summary', [
        'section'  => 'llm',
        'severity' => 'info',
        'title'    => '/llms.txt sums up the business',
        'run'      => function () {
            if (Site_MCP_Llms::settings()['intro'] !== '') {
                return null;
            }
            $tagline = trim(wp_specialchars_decode(get_bloginfo('description'), ENT_QUOTES));
            if ($tagline === '' || $tagline === 'Just another WordPress site') {
                return [
                    'id'          => 'llms_txt_no_summary',
                    'severity'    => 'warning',
                    'title'       => '/llms.txt doesn\'t say what the business does',
                    'explanation' => 'AI assistants read /llms.txt first to learn what a site is about. Its summary is the intro, or the site\'s tagline when there is no intro, and this site has neither, so the file is only a list of links. Write an intro of one or two sentences that sum up the business, then a few lines on what it sells, where, and who for. Claude can write it with llms_txt_update.',
                ];
            }
            return [
                'id'          => 'llms_txt_intro',
                'title'       => '/llms.txt only has the tagline to describe the business',
                'explanation' => 'AI assistants read /llms.txt first to learn what a site is about. Without an intro it uses the tagline ("' . $tagline . '"). An intro of a sentence or two, then a few lines on what the business sells, where, delivery and who it\'s for, gives them the facts to answer questions correctly. Claude can write it with llms_txt_update.',
            ];
        },
    ]);

    Site_MCP_Audit::check('ai_crawler_rules', [
        'section'  => 'llm',
        'severity' => 'warning',
        'title'    => 'AI crawler rules in robots.txt',
        'run'      => function () {
            $why = 'robots.txt tells crawlers what they may read. Site MCP adds rules to it that let AI search and assistant bots (ChatGPT search, Claude, Perplexity and others) read the site so they can cite it' . (Site_MCP_Robots::blocking() ? ', and keep AI training bots out, as chosen under Settings → Site MCP. ' : '. ');
            $titles = [
                'file'             => 'A robots.txt file on the server overrides the rules for AI crawlers',
                'subfolder'        => 'Crawlers never read this site\'s robots.txt',
                'plain_permalinks' => 'Crawlers get no robots.txt at all',
            ];
            $found = [];
            foreach (Site_MCP_Robots::problems() as $key => $problem) {
                $found[] = ['id' => 'robots_txt_' . $key, 'title' => $titles[$key], 'explanation' => $why . $problem];
            }
            if ($found) {
                return $found;
            }
            $url = home_url('/robots.txt');
            $response = Site_MCP_Seo::visit($url, ['timeout' => 15, 'redirection' => 0]);
            if (is_wp_error($response)) {
                throw new Site_MCP_Error("Couldn't load $url: " . $response->get_error_message());
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            if ($status !== 200 || !str_contains($body, Site_MCP_Robots::MARKER)) {
                return [
                    'id'          => 'robots_txt_rules_missing',
                    'title'       => $status === 200 ? 'robots.txt doesn\'t have the rules for AI crawlers' : "Crawlers can't read robots.txt (it answers $status)",
                    'explanation' => $why . 'Crawlers reading ' . $url . ' don\'t get them: something answers before WordPress, or changes what it sends, such as a web server rule, a cache or CDN keeping an old copy, or another plugin that writes its own robots.txt. Clear the cache, check the SEO or security plugin\'s robots.txt setting, or ask your host.',
                ];
            }
            if (Site_MCP_Robots::blocking() && !preg_match('/^User-agent:\s*GPTBot\s*$/mi', $body)) {
                return [
                    'id'          => 'robots_txt_block_missing',
                    'title'       => 'AI training bots aren\'t blocked yet',
                    'explanation' => $why . 'The robots.txt crawlers get still allows them, which usually means a cache is keeping an old copy. Clear the cache.',
                ];
            }
            return null;
        },
    ]);

    Site_MCP_Audit::check('faq_content', [
        'section'  => 'llm',
        'severity' => 'info',
        'title'    => 'Questions and answers for assistants to quote',
        'run'      => function () {
            if (Site_MCP_Ai_Check::faq_post()) {
                return null;
            }
            return [
                'title'       => 'There are no questions and answers for AI assistants to quote',
                'explanation' => 'People ask AI assistants questions, and assistants answer best from a page that already asks and answers them in plain words. A page of frequently asked questions (or a section on an existing page), with each question as a heading and a short, direct answer under it, gives them that. Below are questions customers of this site are likely to ask. Ask the owner for anything the site doesn\'t already say, such as delivery times or the returns policy, rather than guessing.',
                'items'       => Site_MCP_Ai_Check::faq_questions(),
            ];
        },
    ]);

    Site_MCP_Audit::check('content_without_javascript', [
        'section'  => 'llm',
        'severity' => 'warning',
        'title'    => 'Pages show their text without JavaScript',
        'run'      => function () {
            Site_MCP_Health::$exempt = true; // Reads several pages.
            $flagged = [];
            foreach (Site_MCP_Ai_Check::key_pages() as $target) {
                $page = Site_MCP_Seo::page($target);
                if ($page['status'] === 200 && Site_MCP_Ai_Check::needs_javascript($page['html'])) {
                    $flagged[] = is_int($target) ? $target : ['label' => 'Home page', 'url' => $target];
                }
            }
            if (!$flagged) {
                return null;
            }
            return [
                'id'          => 'content_needs_javascript',
                'title'       => count($flagged) === 1 ? 'A page only shows its text when JavaScript runs' : count($flagged) . ' pages only show their text when JavaScript runs',
                'explanation' => 'Most AI crawlers (ChatGPT, Claude and Perplexity among them) read a page\'s HTML without running its scripts. On these pages the main text is put there by JavaScript, so to them the page is almost empty and they can\'t quote or recommend it. Put the text in the page itself, as ordinary blocks or theme template text, and keep scripts for what needs them, such as sliders or maps.',
                'items'       => $flagged,
            ];
        },
    ]);
});

// The business details' contact lines in /llms.txt, after the store address it already has.
add_filter('site_mcp_llms_contact', function ($contact) {
    $b = Site_MCP_Seo::business();
    if (empty($contact['Address']) && !empty($b['address'])) {
        $a = $b['address'];
        $contact['Address'] = implode(', ', array_filter([$a['street'] ?? '', $a['locality'] ?? '', $a['region'] ?? '', $a['postal_code'] ?? '', $a['country'] ?? '']));
    }
    foreach (['telephone' => 'Phone', 'email' => 'Email'] as $key => $label) {
        if (!empty($b[$key])) {
            $contact[$label] = $b[$key];
        }
    }
    if (!empty($b['opening_hours'])) {
        $contact['Opening hours'] = implode('; ', $b['opening_hours']);
    }
    return $contact;
});
