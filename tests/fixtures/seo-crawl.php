<?php
/* What test-seo-crawl.php plants in what the site serves. */

// Redirects, as a redirect plugin would make them: option test_redirects, [path => path].
add_action('template_redirect', function () {
    $to = get_option('test_redirects', [])[wp_parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)] ?? null;
    if ($to) {
        wp_redirect(home_url($to), 301);
        exit;
    }
}, 1);

// A page that is slow to start answering: post meta _test_slow.
add_action('template_redirect', function () {
    if (is_singular() && get_post_meta(get_queried_object_id(), '_test_slow', true)) {
        usleep(1000000);
    }
});
