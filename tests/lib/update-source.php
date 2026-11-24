<?php
/**
 * The fake update source, served by router.php under /_updates/. It answers
 * WordPress.org's update-check API from the fixture versions tests publish
 * (see fixtures.php), laid out as updates/plugins/<slug>/<version>.zip next to
 * the site's public folder. Core and themes never have updates (yet).
 */
$updates = dirname($_SERVER['DOCUMENT_ROOT']) . '/updates/';
$base = 'http://' . $_SERVER['HTTP_HOST'] . '/_updates/';
$route = substr($path, strlen('/_updates/'));

if (preg_match('#^plugins/([a-z0-9_-]+)/([^/]+)\.zip$#', $route, $m) && is_file($file = $updates . "plugins/$m[1]/$m[2].zip")) {
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    return;
}

header('Content-Type: application/json');
if (str_starts_with($route, 'plugins/update-check/')) {
    $sent = json_decode($_POST['plugins'] ?? '', true);
    $out = ['plugins' => [], 'no_update' => [], 'translations' => []];
    foreach ($sent['plugins'] ?? [] as $plugin => $data) {
        $slug = dirname($plugin);
        $versions = array_map(fn ($zip) => basename($zip, '.zip'), glob($updates . "plugins/$slug/*.zip") ?: []);
        if ($slug === '.' || !$versions) {
            continue;
        }
        usort($versions, 'version_compare');
        $latest = end($versions);
        $item = [
            'id'          => "site-mcp-tests/$slug",
            'slug'        => $slug,
            'plugin'      => $plugin,
            'new_version' => $latest,
            'url'         => $base . "plugins/$slug/",
            'package'     => $base . "plugins/$slug/$latest.zip",
            'icons'       => [],
            'banners'     => [],
            'banners_rtl' => [],
            'tested'      => '',
            'requires_php' => '',
        ];
        $out[version_compare($latest, $data['Version'] ?? '0', '>') ? 'plugins' : 'no_update'][$plugin] = $item;
    }
    echo json_encode($out);
} elseif (str_starts_with($route, 'themes/update-check/')) {
    echo json_encode(['themes' => (object) [], 'no_update' => (object) [], 'translations' => []]);
} elseif (str_starts_with($route, 'core/version-check/')) {
    echo json_encode(['offers' => [], 'translations' => []]);
} else {
    http_response_code(404);
    echo json_encode(['error' => "The fake update source has nothing at $route"]);
}
