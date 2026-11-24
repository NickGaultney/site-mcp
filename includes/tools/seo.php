<?php
defined('ABSPATH') || exit;

add_action('site_mcp_register_tools', function () {
    $fields = [
        'title'       => ['type' => 'string', 'description' => 'The title shown in search results and the browser tab, about 50-60 characters. Empty goes back to the default.'],
        'description' => ['type' => 'string', 'description' => 'The meta description shown under the title in search results, about 120-160 characters. Empty goes back to the default.'],
        'og_image'    => ['type' => ['integer', 'string'], 'description' => 'Image shown when the page is shared on social media or in chat apps: a media library ID (best) or an image URL, ideally 1200×630. Empty or 0 goes back to the featured image.'],
    ];

    Site_MCP_Tools::add('seo_meta_update', [
        'group'       => 'audits',
        'description' => "Set the SEO title, meta description and social share image of one post (id plus fields) or many at once (posts). Only the fields you pass change. With Yoast SEO or Rank Math active this writes that plugin's fields, so the change shows in its box on the edit screen; otherwise Site MCP prints the tags itself. Returns the values before and after.",
        'properties'  => ['id' => ['type' => 'integer', 'description' => 'One post, page or product.']] + $fields + [
            'posts' => [
                'type'        => 'array',
                'description' => 'Several posts at once (up to 100): [{"id": 12, "title": "...", "description": "..."}]. Nothing changes if any of them is wrong.',
                'items'       => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']] + $fields, 'required' => ['id']],
            ],
        ],
        'run'         => function ($args) {
            if (Site_MCP_Seo::mode() === 'other') {
                throw new Site_MCP_Error(Site_MCP_Seo::plugin() . " controls this site's titles and descriptions, and Site MCP can't write its fields. Change them in its box on each post's edit screen.");
            }
            $items = isset($args['posts']) ? (array) $args['posts'] : [array_intersect_key($args, array_flip(['id', 'title', 'description', 'og_image']))];
            if (!$items || empty($items[0]['id'])) {
                throw new Site_MCP_Error('Pass id with the fields to change, or posts: [{id, title, description, og_image}].');
            }
            if (count($items) > 100) {
                throw new Site_MCP_Error('Update at most 100 posts at a time.');
            }

            // Check every post first, so a mistake in one changes none.
            $changes = [];
            foreach ($items as $i => $item) {
                $id = (int) ($item['id'] ?? 0);
                $post = $id ? get_post($id) : null;
                if (!$post || in_array($post->post_type, ['revision', 'attachment', 'nav_menu_item'], true)) {
                    throw new Site_MCP_Error("Post $id (item #$i) not found. Nothing was changed.");
                }
                if (!current_user_can('edit_post', $id)) {
                    throw new Site_MCP_Error("Your account is not allowed to edit post $id. Nothing was changed.");
                }
                $change = array_intersect_key((array) $item, array_flip(['title', 'description', 'og_image']));
                if (!$change) {
                    throw new Site_MCP_Error("Post $id has nothing to change: pass title, description or og_image.");
                }
                if (array_key_exists('og_image', $change)) {
                    try {
                        Site_MCP_Seo::image($change['og_image']);
                    } catch (Site_MCP_Error $e) {
                        throw new Site_MCP_Error("Post $id: " . $e->getMessage() . ' Nothing was changed.');
                    }
                }
                $changes[$id] = isset($changes[$id]) ? $change + $changes[$id] : $change;
            }

            $out = [];
            foreach ($changes as $id => $change) {
                $before = Site_MCP_Seo::get($id);
                $after = Site_MCP_Seo::update($id, $change);
                $out[] = ['id' => $id, 'post_title' => get_the_title($id), 'link' => get_permalink($id)] + $after + ['before' => $before];
            }
            $plugin = Site_MCP_Seo::plugin();
            $what = count($out) === 1 ? 'SEO for “' . $out[0]['post_title'] . '” (' . implode(', ', array_keys(reset($changes))) . ')' : 'SEO for ' . count($out) . ' posts';
            return [
                'message' => "Updated $what" . ($plugin ? " in $plugin's fields." : '.'),
                'mode'    => Site_MCP_Seo::mode(),
                'plugin'  => $plugin,
                'posts'   => $out,
            ];
        },
    ]);
});
