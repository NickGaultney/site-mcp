<?php
/**
 * Extra wp-config.php settings for the test site, loaded before WordPress
 * starts. Add constants here that every test needs, such as an address that
 * points Site MCP at a local stand-in instead of a real service.
 */

// Status reporting and suggestion sharing both go to the test hub.
define('SITE_MCP_HUB_URL', SITE_MCP_TESTS_HUB);
define('SITE_MCP_SHARE_URL', SITE_MCP_TESTS_HUB);
