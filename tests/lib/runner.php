<?php
/**
 * Runs one test file inside the test site, with WordPress loaded and an
 * administrator signed in. run.sh calls it as:
 *   wp eval-file tests/lib/runner.php tests/test-something.php --user=admin
 */
require __DIR__ . '/harness.php';

Site_MCP_Test::$file = realpath($args[0]);
require Site_MCP_Test::$file;
exit(Site_MCP_Test::run() ? 0 : 1);
