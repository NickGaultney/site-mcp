<?php
/**
 * The fake update source, served by router.php under /_updates/. It answers
 * WordPress.org's update-check API from the fixture versions tests publish
 * (see fixtures.php), laid out as updates/plugins/<slug>/<version>.zip next to
 * the site's public folder. Themes work the same way (updates/themes/), and
 * core offers the highest version in updates/core/. Translations are
 * updates/translations/<plugin|theme>/<slug>/<locale>/<YmdHis>.zip, offered
 * to an installed plugin or theme while the installed one is older, whatever
 * languages the site has.
 *
 * /_updates/wordfence is the test hub's Wordfence Intelligence feed:
 * updates/wordfence.json, written by publish_vulnerabilities().
 *
 * core/checksums/1.0/ answers with the checksums of the untouched WordPress
 * the test site was copied from (for its version only), and
 * plugins/info/1.2/ answers from updates/plugin-info/<slug>.json, written by
 * publish_plugin_info(), or as WordPress.org does for a plugin it never had.
 */
$updates = dirname($_SERVER['DOCUMENT_ROOT']) . '/updates/';
$base = 'http://' . $_SERVER['HTTP_HOST'] . '/_updates/';
$route = substr($path, strlen('/_updates/'));

if (preg_match('#^(plugins|themes|core|translations/(?:plugin|theme)/[a-z0-9_-]+)/([a-zA-Z0-9_-]+/)?([^/]+)\.zip$#', $route, $m) && is_file($file = $updates . "$m[1]/$m[2]$m[3].zip")) {
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    return;
}

header('Content-Type: application/json');

if ($route === 'wordfence') {
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer test-wordfence-key') {
        http_response_code(401);
        echo '{"errors":[{"status":401,"detail":"API key must be supplied using a Bearer token."}]}';
    } elseif (!is_file($updates . 'wordfence.json')) {
        http_response_code(404);
        echo '{"errors":[{"status":404}]}';
    } else {
        readfile($updates . 'wordfence.json');
    }
    return;
}

/** The versions published in a folder of the fake source, lowest first. */
function site_mcp_tests_versions($dir)
{
    $versions = array_map(fn ($zip) => basename($zip, '.zip'), glob($dir . '/*.zip') ?: []);
    usort($versions, 'version_compare');
    return $versions;
}

/**
 * The translations offered for installed plugins or themes ($type): the newest
 * published pack for each language, unless one as new is installed.
 * $installed is what WordPress sends: [slug => [locale => [PO-Revision-Date]]].
 */
function site_mcp_tests_translations($type, array $versions, array $installed)
{
    global $updates, $base;
    $out = [];
    foreach ($versions as $slug => $version) {
        foreach (glob($updates . "translations/$type/$slug/*", GLOB_ONLYDIR) ?: [] as $dir) {
            $locale = basename($dir);
            $packs = site_mcp_tests_versions($dir);
            if (!$packs) {
                continue;
            }
            $latest = end($packs);
            $updated = DateTime::createFromFormat('YmdHis', $latest, new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $have = $installed[$slug][$locale]['PO-Revision-Date'] ?? '';
            if ($have !== '' && strtotime($have) >= strtotime("$updated UTC")) {
                continue;
            }
            $out[] = ['type' => $type, 'slug' => $slug, 'language' => $locale, 'version' => $version, 'updated' => $updated, 'package' => $base . "translations/$type/$slug/$locale/$latest.zip", 'autoupdate' => true];
        }
    }
    return $out;
}

if (str_starts_with($route, 'plugins/update-check/')) {
    $sent = json_decode($_POST['plugins'] ?? '', true);
    $out = ['plugins' => [], 'no_update' => [], 'translations' => []];
    foreach ($sent['plugins'] ?? [] as $plugin => $data) {
        $slug = dirname($plugin);
        $versions = site_mcp_tests_versions($updates . "plugins/$slug");
        if ($slug === '.' || !$versions) {
            continue;
        }
        $latest = end($versions);
        $item = [
            'id'          => "w.org/plugins/$slug",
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
    $slugs = [];
    foreach ($sent['plugins'] ?? [] as $plugin => $data) {
        if (dirname($plugin) !== '.') {
            $slugs[dirname($plugin)] = $data['Version'] ?? '';
        }
    }
    $out['translations'] = site_mcp_tests_translations('plugin', $slugs, json_decode($_POST['translations'] ?? '', true) ?: []);
    echo json_encode($out);
} elseif (str_starts_with($route, 'themes/update-check/')) {
    $sent = json_decode($_POST['themes'] ?? '', true);
    $out = ['themes' => [], 'no_update' => [], 'translations' => []];
    foreach ($sent['themes'] ?? [] as $theme => $data) {
        $versions = site_mcp_tests_versions($updates . "themes/$theme");
        if (!$versions) {
            continue;
        }
        $latest = end($versions);
        $item = ['theme' => $theme, 'new_version' => $latest, 'url' => $base . "themes/$theme/", 'package' => $base . "themes/$theme/$latest.zip", 'requires' => '', 'requires_php' => ''];
        $out[version_compare($latest, $data['Version'] ?? '0', '>') ? 'themes' : 'no_update'][$theme] = $item;
    }
    $translations = site_mcp_tests_translations('theme', array_map(fn ($data) => $data['Version'] ?? '', $sent['themes'] ?? []), json_decode($_POST['translations'] ?? '', true) ?: []);
    echo json_encode(['themes' => (object) $out['themes'], 'no_update' => (object) $out['no_update'], 'translations' => $translations]);
} elseif (str_starts_with($route, 'core/version-check/')) {
    $versions = site_mcp_tests_versions($updates . 'core');
    $latest = end($versions);
    $offers = [];
    if ($latest && version_compare($latest, $_GET['version'] ?? '0', '>')) {
        $package = $base . "core/$latest.zip";
        $offers[] = [
            'response'        => 'upgrade',
            'download'        => $package,
            'locale'          => 'en_US',
            'packages'        => ['full' => $package, 'no_content' => '', 'new_bundled' => '', 'partial' => '', 'rollback' => ''],
            'current'         => $latest,
            'version'         => $latest,
            'php_version'     => '7.4',
            'mysql_version'   => '5.5.5',
            'new_bundled'     => '',
            'partial_version' => '',
        ];
    }
    echo json_encode(['offers' => $offers, 'translations' => []]);
} elseif (str_starts_with($route, 'core/checksums/')) {
    // The copy of WordPress every test site starts from (run.sh), hashed once per version.
    $wordpress = dirname($_SERVER['DOCUMENT_ROOT'], 2) . '/wordpress';
    include $wordpress . '/wp-includes/version.php';
    if (($_GET['version'] ?? '') !== $wp_version) {
        echo json_encode(['checksums' => false]);
        return;
    }
    $cached = dirname($_SERVER['DOCUMENT_ROOT']) . "/core-checksums-$wp_version.json";
    if (!is_file($cached)) {
        $sums = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($wordpress, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $sums[substr($file->getPathname(), strlen($wordpress) + 1)] = md5_file($file->getPathname());
        }
        ksort($sums);
        file_put_contents($cached . '.tmp', json_encode(['checksums' => $sums]));
        rename($cached . '.tmp', $cached);
    }
    readfile($cached);
} elseif (str_starts_with($route, 'plugins/info/')) {
    $slug = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($_GET['request']['slug'] ?? '')));
    $file = $updates . "plugin-info/$slug.json";
    if ($slug === '' || !is_file($file)) {
        http_response_code(404);
        echo json_encode(['error' => 'Plugin not found.']);
        return;
    }
    $info = json_decode(file_get_contents($file), true);
    http_response_code($info['status']);
    echo json_encode($info['body']);
} else {
    http_response_code(404);
    echo json_encode(['error' => "The fake update source has nothing at $route"]);
}
