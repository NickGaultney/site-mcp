<?php
/* The harness itself: what later tests rely on. */

test('the site answers HTTP requests, with pretty permalinks', function () {
    $post = wp_insert_post(['post_title' => 'Hello harness', 'post_name' => 'hello-harness', 'post_status' => 'publish', 'post_content' => 'Served over HTTP.']);
    $page = http('GET', 'hello-harness/');
    assert_same(200, $page['status']);
    assert_contains('Served over HTTP.', $page['body']);
});

test('REST endpoints answer with JSON', function () {
    $index = http('GET', 'wp-json/');
    assert_same(200, $index['status']);
    assert_same('Site MCP Tests', $index['json']['name']);
    assert_contains('site-mcp/v1', $index['json']['namespaces']);
});

test('requests to outside hosts fail, so tests never reach a real site', function () {
    $response = wp_remote_get('https://example.com/');
    assert_true(is_wp_error($response), 'example.com should be unreachable');
    assert_contains('outside', $response->get_error_message());
});

test('a published fixture version shows up as an available update', function () {
    publish_plugin('fixture-basic', '1.0');
    install_plugin('fixture-basic', '1.0');
    assert_same([], plugin_updates());

    publish_plugin('fixture-basic', '2.0', "add_shortcode('fixture_basic', fn () => 'Fixture basic v2');");
    assert_same(['fixture-basic/fixture-basic.php' => '2.0'], plugin_updates());
});

test('WordPress downloads and installs the update from the fake source', function () {
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
    $upgraded = (new Plugin_Upgrader(new Automatic_Upgrader_Skin()))->upgrade('fixture-basic/fixture-basic.php');
    assert_true($upgraded, 'The upgrade should succeed');
    assert_same('2.0', get_plugin_data(WP_PLUGIN_DIR . '/fixture-basic/fixture-basic.php')['Version']);
    activate_plugin('fixture-basic/fixture-basic.php'); // The upgrader turns it off outside cron, and wp-admin turns it back on.

    wp_insert_post(['post_title' => 'Shortcode', 'post_name' => 'shortcode', 'post_status' => 'publish', 'post_content' => '[fixture_basic]']);
    assert_contains('Fixture basic v2', http('GET', 'shortcode/')['body']);
});

test('published theme and WordPress versions show up as available updates', function () {
    assert_same([], theme_updates());
    publish_theme('twentytwentyfive', '99.0');
    assert_same(['twentytwentyfive' => '99.0'], theme_updates());
    assert_same('99.0', publish_core('99.0'));
    $zip = http('GET', '_updates/themes/twentytwentyfive/99.0.zip');
    assert_same(200, $zip['status'], 'The theme zip downloads from the fake source');
});

test('email is captured instead of sent', function () {
    assert_same([], sent_mail());
    assert_true(wp_mail('owner@example.test', 'Hello', 'Body text'), 'wp_mail reports success');
    $mail = sent_mail();
    assert_same(1, count($mail));
    assert_same(['owner@example.test'], $mail[0]['to']);
    assert_same('Hello', $mail[0]['subject']);
    assert_same('Body text', $mail[0]['message']);
});
