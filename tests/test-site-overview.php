<?php
test('site_overview returns the site name', function () {
    $site = tool('site_overview');
    assert_same('Site MCP Tests', $site['name']);
});
