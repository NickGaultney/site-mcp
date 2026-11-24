<?php
/**
 * Helpers for the SEO tests: what a crawler sees in a page's head, read independently of
 * Site_MCP_Seo so the tests check the real output.
 */

/** The <head> tags a crawler sees on $path: [title => [], meta => [name|property => [content…]], json_ld => [decoded…], canonical => []]. */
function seo_head($path)
{
    $page = http('GET', $path);
    assert_same(200, $page['status'], "GET $path");
    $html = $page['body'];
    $head = ['title' => [], 'meta' => [], 'json_ld' => [], 'canonical' => [], 'html' => $html];
    preg_match_all('#<title[^>]*>(.*?)</title>#si', $html, $m);
    $head['title'] = array_map(fn ($t) => html_entity_decode(trim($t), ENT_QUOTES), $m[1]);
    preg_match_all('#<meta\s[^>]*>#i', $html, $m);
    foreach ($m[0] as $tag) {
        if (preg_match('#\b(?:name|property)=["\']([^"\']+)["\']#i', $tag, $key) && preg_match('#\bcontent=(["\'])(.*?)\1#is', $tag, $content)) {
            $head['meta'][strtolower($key[1])][] = html_entity_decode($content[2], ENT_QUOTES);
        }
    }
    preg_match_all('#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#si', $html, $m);
    foreach ($m[1] as $json) {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            fail("JSON-LD on $path doesn't parse: " . json_last_error_msg() . "\n$json");
        }
        $head['json_ld'][] = $data;
    }
    preg_match_all('#<link[^>]*rel=["\']canonical["\'][^>]*href=["\']([^"\']+)#i', $html, $m);
    $head['canonical'] = $m[1];
    return $head;
}

/** Every JSON-LD node on the page, with @graph flattened. */
function seo_nodes(array $head)
{
    $nodes = [];
    foreach ($head['json_ld'] as $data) {
        foreach (isset($data['@graph']) ? $data['@graph'] : [$data] as $node) {
            $nodes[] = $node;
        }
    }
    return $nodes;
}

function seo_node(array $head, $type)
{
    foreach (seo_nodes($head) as $node) {
        if (in_array($type, (array) ($node['@type'] ?? []), true)) {
            return $node;
        }
    }
    fail("No $type node in the page's JSON-LD:\n" . wp_json_encode($head['json_ld'], JSON_PRETTY_PRINT));
}

function seo_image($name = 'share.png')
{
    $file = wp_tempnam($name);
    $image = imagecreatetruecolor(1200, 630);
    imagepng($image, $file);
    $id = media_handle_sideload(['name' => $name, 'tmp_name' => $file], 0);
    if (is_wp_error($id)) {
        fail($id->get_error_message());
    }
    return $id;
}
