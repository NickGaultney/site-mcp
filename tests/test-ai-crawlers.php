<?php
/* AI crawler rules in robots.txt, and the switch that blocks AI training bots. */

const AI_SEARCH_BOTS = ['OAI-SearchBot', 'ChatGPT-User', 'Claude-SearchBot', 'Claude-User', 'PerplexityBot', 'Perplexity-User'];
const AI_TRAINING_BOTS = ['GPTBot', 'ClaudeBot', 'Google-Extended', 'CCBot', 'Applebot-Extended', 'Bytespider'];

/**
 * Whether robots.txt lets $agent fetch $path, read the way RFC 9309 says a
 * crawler reads it: only the groups naming the agent apply, or the "*" groups
 * if none do; the longest matching rule wins, and Allow wins a tie.
 */
function robots_allows($robots, $agent, $path)
{
    $groups = [];
    $current = null;
    $in_agents = false;
    foreach (preg_split('/\r?\n/', $robots) as $line) {
        $line = trim(preg_replace('/#.*/', '', $line));
        if (!preg_match('/^([A-Za-z-]+)\s*:\s*(.*)$/', $line, $m)) {
            continue;
        }
        [$key, $value] = [strtolower($m[1]), trim($m[2])];
        if ($key === 'user-agent') {
            if (!$in_agents) {
                $groups[] = ['agents' => [], 'rules' => []];
                $current = count($groups) - 1;
            }
            $groups[$current]['agents'][] = strtolower($value);
            $in_agents = true;
        } elseif (($key === 'allow' || $key === 'disallow') && $current !== null) {
            $groups[$current]['rules'][] = [$key, $value];
            $in_agents = false;
        } else {
            $in_agents = false;
        }
    }
    $named = array_filter($groups, fn ($g) => in_array(strtolower($agent), $g['agents'], true));
    $rules = array_merge(...array_column($named ?: array_filter($groups, fn ($g) => in_array('*', $g['agents'], true)), 'rules'));
    $best = ['allow', -1];
    foreach ($rules as [$type, $prefix]) {
        if ($prefix !== '' && str_starts_with($path, $prefix) && (strlen($prefix) > $best[1] || (strlen($prefix) === $best[1] && $type === 'allow'))) {
            $best = [$type, strlen($prefix)];
        }
    }
    return $best[0] === 'allow';
}

function robots_txt()
{
    $response = http('GET', 'robots.txt');
    assert_same(200, $response['status']);
    return $response['body'];
}

test('by default every AI bot may crawl the site, and WordPress\'s own rules and sitemap are kept', function () {
    $robots = robots_txt();
    assert_contains('Sitemap: ' . home_url('/wp-sitemap.xml'), $robots);
    foreach (array_merge(AI_SEARCH_BOTS, AI_TRAINING_BOTS) as $bot) {
        assert_true(robots_allows($robots, $bot, '/'), "$bot should be allowed by default:\n$robots");
        assert_true(!robots_allows($robots, $bot, '/wp-admin/'), "$bot should still keep out of wp-admin:\n$robots");
    }
    assert_contains('AI crawlers', $robots, 'robots.txt explains its AI crawler rules');
});

test('the switch on Settings → Site MCP blocks AI training bots, and only them', function () {
    $saved = admin_post('site_mcp_ai_crawlers', ['block_training' => '1']);
    assert_same(302, $saved['status'], 'The form saves and goes back to the settings page');

    $robots = robots_txt();
    foreach (AI_TRAINING_BOTS as $bot) {
        assert_true(!robots_allows($robots, $bot, '/'), "$bot should be blocked:\n$robots");
        assert_true(!robots_allows($robots, $bot, '/shop/'), "$bot should be blocked everywhere:\n$robots");
    }
    foreach (array_merge(AI_SEARCH_BOTS, ['Googlebot', 'bingbot', 'Applebot']) as $bot) {
        assert_true(robots_allows($robots, $bot, '/'), "$bot should still be allowed:\n$robots");
        assert_true(!robots_allows($robots, $bot, '/wp-admin/'), "$bot should still keep out of wp-admin:\n$robots");
    }
    assert_contains('Sitemap: ' . home_url('/wp-sitemap.xml'), $robots);
    assert_contains('User-agent: __usage_ai-training', $robots, 'The shared opt-out from AI training is included');
});

test('turning the switch off lets AI training bots back in', function () {
    admin_post('site_mcp_ai_crawlers');
    $robots = robots_txt();
    foreach (AI_TRAINING_BOTS as $bot) {
        assert_true(robots_allows($robots, $bot, '/'), "$bot should be allowed again:\n$robots");
    }
});

test('a robots.txt file on the server, which crawlers get instead, is pointed out on the settings page', function () {
    $page = admin_http('GET', 'wp-admin/options-general.php?page=site-mcp');
    assert_same(200, $page['status']);
    assert_contains('Block AI training bots', $page['body']);
    assert_true(!str_contains($page['body'], 'is served instead'), 'No warning while WordPress serves robots.txt');

    file_put_contents(ABSPATH . 'robots.txt', "User-agent: *\nDisallow:\n");
    try {
        assert_true(!str_contains(robots_txt(), 'AI crawlers'), 'The file replaces WordPress\'s robots.txt');
        $page = admin_http('GET', 'wp-admin/options-general.php?page=site-mcp');
        assert_contains('A robots.txt file on the server (' . ABSPATH . 'robots.txt) is served instead', html_entity_decode($page['body'], ENT_QUOTES));
    } finally {
        unlink(ABSPATH . 'robots.txt');
    }
});

test('the rules survive an SEO plugin that rewrites robots.txt, as Yoast and Rank Math do', function () {
    publish_plugin('fixture-robots', '1.0', "add_filter('robots_txt', fn () => \"User-agent: *\\nDisallow: /private/\\n\", 99999);");
    install_plugin('fixture-robots', '1.0');
    admin_post('site_mcp_ai_crawlers', ['block_training' => '1']);
    try {
        $robots = robots_txt();
        assert_contains('Disallow: /private/', $robots, 'The SEO plugin\'s own rules are kept');
        assert_true(!robots_allows($robots, 'GPTBot', '/'), "GPTBot should be blocked:\n$robots");
        assert_true(robots_allows($robots, 'OAI-SearchBot', '/'), "OAI-SearchBot should be allowed:\n$robots");
    } finally {
        admin_post('site_mcp_ai_crawlers');
        deactivate_plugins('fixture-robots/fixture-robots.php');
    }
});

test('with plain permalinks WordPress serves no robots.txt, and the settings page says so', function () {
    global $wp_rewrite;
    $wp_rewrite->set_permalink_structure('');
    flush_rewrite_rules();
    try {
        $response = http('GET', 'robots.txt'); // WordPress redirects it to /robots.txt/, which isn't a robots.txt.
        assert_true($response['status'] !== 200 && !str_contains($response['body'], 'User-agent'), 'No robots.txt is served');
        $page = admin_http('GET', 'wp-admin/options-general.php?page=site-mcp');
        assert_contains('plain permalinks', html_entity_decode($page['body'], ENT_QUOTES));
    } finally {
        $wp_rewrite->set_permalink_structure('/%postname%/');
        flush_rewrite_rules();
    }
});
