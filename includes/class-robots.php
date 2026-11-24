<?php
defined('ABSPATH') || exit;

/**
 * Rules for AI crawlers in the robots.txt WordPress serves. AI search and
 * assistant bots are what let ChatGPT, Claude, Perplexity and others cite the
 * site and send visitors, so they're always allowed. They aren't named, so
 * they follow the rules for every crawler (a bot named in its own group would
 * ignore WordPress's "Disallow: /wp-admin/"). AI training bots are allowed
 * too, unless the owner turns on the switch that blocks them.
 *
 * WordPress only serves robots.txt when nothing gets in its way: problem()
 * says, in plain words, why crawlers wouldn't see these rules.
 */
class Site_MCP_Robots
{
    const OPTION = 'site_mcp_block_ai_training';

    /** Starts the AI crawler part of robots.txt, so a fetched robots.txt shows whether WordPress's rules are being served. */
    const MARKER = '# AI crawlers (Site MCP)';

    /** Search and assistant bots, which fetch pages to answer people and link to them. Never blocked. */
    const SEARCH = [
        'OAI-SearchBot'        => 'OpenAI (ChatGPT search)',
        'ChatGPT-User'         => 'OpenAI (pages ChatGPT opens for someone)',
        'Claude-SearchBot'     => 'Anthropic (Claude search)',
        'Claude-User'          => 'Anthropic (pages Claude opens for someone)',
        'PerplexityBot'        => 'Perplexity (search)',
        'Perplexity-User'      => 'Perplexity (pages it opens for someone)',
        'meta-webindexer'      => 'Meta (Meta AI search)',
        'meta-externalfetcher' => 'Meta (pages Meta AI opens for someone)',
        'Amzn-SearchBot'       => 'Amazon (Alexa and Rufus search)',
        'Amzn-User'            => 'Amazon (pages it opens for someone)',
        'MistralAI-Index'      => 'Mistral (Le Chat search)',
        'MistralAI-User'       => 'Mistral (pages Le Chat opens for someone)',
        'DuckAssistBot'        => 'DuckDuckGo (DuckAssist answers)',
    ];

    /**
     * Bots and robots.txt names that collect pages to train AI models, blocked
     * by the switch. Google-Extended, Applebot-Extended and __usage_ai-training
     * are names only: Googlebot and Applebot read them, so search isn't affected.
     */
    const TRAINING = [
        'GPTBot'                       => 'OpenAI',
        'ClaudeBot'                    => 'Anthropic',
        'anthropic-ai'                 => 'Anthropic (old name)',
        'Claude-Web'                   => 'Anthropic (old name)',
        'Google-Extended'              => 'Google (Gemini training)',
        'Applebot-Extended'            => 'Apple (Apple Intelligence training)',
        'meta-externalagent'           => 'Meta',
        'FacebookBot'                  => 'Meta (old name)',
        'Amazonbot'                    => 'Amazon',
        'MistralAI-Training'           => 'Mistral',
        'CCBot'                        => 'Common Crawl (an open dataset many models train on)',
        'Bytespider'                   => 'ByteDance',
        'cohere-ai'                    => 'Cohere',
        'cohere-training-data-crawler' => 'Cohere',
        '__usage_ai-training'          => 'the shared opt-out from AI training that Anthropic reads, and Google, Microsoft and OpenAI are adopting',
    ];

    public static function boot()
    {
        // Last, so the rules are added after the sitemap line (priority 0) and after SEO
        // plugins that rewrite robots.txt (Yoast at 99999, Rank Math's own robots.txt at 10).
        add_filter('robots_txt', [__CLASS__, 'rules'], PHP_INT_MAX - 10);
    }

    public static function blocking()
    {
        return get_option(self::OPTION) === '1';
    }

    public static function set_blocking($block)
    {
        update_option(self::OPTION, $block ? '1' : '0');
    }

    /** The robots.txt file in the site's root folder that is served instead of WordPress's robots.txt, or null if there isn't one. */
    public static function file()
    {
        require_once ABSPATH . 'wp-admin/includes/file.php';
        foreach (array_unique([get_home_path(), ABSPATH]) as $dir) {
            if (is_file($dir . 'robots.txt')) {
                return $dir . 'robots.txt';
            }
        }
        return null;
    }

    /**
     * Why crawlers don't get the robots.txt WordPress makes, or null when they
     * should. This only looks at the site's own settings and files; a web
     * server rule or a cache can still serve something else, which only
     * fetching /robots.txt and looking for MARKER shows.
     */
    public static function problem()
    {
        return array_values(self::problems())[0] ?? null;
    }

    /** Each reason problem() can give, keyed by a stable ID (file, subfolder, plain_permalinks). Empty when there is none. */
    public static function problems()
    {
        $problems = [];
        if ($file = self::file()) {
            $problems['file'] = 'A robots.txt file on the server (' . $file . ') is served instead of the one WordPress makes, so these rules don\'t reach crawlers. Delete or rename that file to use them.';
        }
        if (trim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/') !== '') {
            $problems['subfolder'] = 'This site is in a folder (' . home_url('/') . '), and crawlers only read robots.txt at the top of the domain, so these rules don\'t reach them.';
        }
        if (get_option('permalink_structure') === '') {
            $problems['plain_permalinks'] = 'WordPress can\'t serve robots.txt while the site uses plain permalinks, so crawlers get no rules at all. Choose another structure under Settings → Permalinks.';
        }
        return $problems;
    }

    /** The robots_txt filter: appends the AI crawler rules to whatever robots.txt WordPress and other plugins made. */
    public static function rules($output)
    {
        $lines = [
            '',
            self::MARKER,
            '# AI search and assistant bots (' . implode(', ', array_slice(array_keys(self::SEARCH), 0, 5)) . ' and others) follow the rules for all crawlers, so they can find and cite this site.',
        ];
        if (!self::blocking()) {
            $lines[] = '# AI training bots are allowed.';
        } else {
            $lines[] = '# AI training bots are blocked.';
            foreach (array_keys(self::TRAINING) as $agent) {
                $lines[] = 'User-agent: ' . $agent;
            }
            $lines[] = 'Disallow: /';
        }
        return rtrim($output, "\n") . "\n" . implode("\n", $lines) . "\n";
    }
}
