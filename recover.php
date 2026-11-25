<?php
/**
 * Site MCP recovery, for when an update breaks WordPress itself. It runs
 * without loading WordPress, so it works when nothing WordPress loads can.
 *
 * It does one thing: puts the item the nightly update run is updating back
 * from the copy the run set aside, as Site MCP's note of that item says
 * (Site_MCP_Update_Guard). Only the hub calls it, with the site's wake key,
 * when a site with a run in progress stops answering its wake-ups. It refuses
 * anything else, and while the run may still be working on the item (the note
 * was touched more recently than the run's lock lasts), and when nothing is
 * being updated it says so and does nothing. The run, when it next gets to the
 * item, switches back on what the update switched off and checks the site.
 *
 * POST {"key": "<wake key>"}. Answers JSON {status, message}: idle, busy (409),
 * restored, failed (500), or refused (401, 405).
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$answer = function ($code, $status, $message, array $more = []) {
    http_response_code($code);
    echo json_encode(['status' => $status, 'message' => $message] + $more, JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    $answer(405, 'refused', 'Only the Site MCP hub calls this, with a POST.');
}

// The note and its pointer start with a line that makes them print nothing when requested over the web.
$read = function ($file) {
    return is_file($file) ? substr((string) file_get_contents($file), strlen("<?php exit; ?>\n")) : '';
};
$note = trim($read(dirname(__DIR__) . '/.site-mcp-recover.php'));
$state = $note !== '' ? json_decode($read($note), true) : null;
if (!is_array($state) || !is_array($state['paths'] ?? null)) {
    $answer(200, 'idle', 'Nothing is being updated.');
}

$body = json_decode((string) file_get_contents('php://input'), true);
$key = is_array($body) && is_string($body['key'] ?? null) ? $body['key'] : '';
if (!is_string($state['wake'] ?? null) || $state['wake'] === '' || $key === '' || !hash_equals($state['wake'], hash('sha256', $key))) {
    $answer(401, 'refused', 'Only the Site MCP hub can ask for this.');
}

$item = ['kind' => (string) $state['kind'], 'item' => (string) $state['item'], 'name' => (string) $state['name']];
if (is_file("$note.restored")) {
    $answer(200, 'restored', "{$item['name']} was put back before.", $item + ['before' => true]);
}
$wait = (int) $state['wait'] - (time() - (int) filemtime($note));
if ($wait > 0) {
    $answer(409, 'busy', "The update run may still be working on {$item['name']}, so it's left to the run for now.", $item + ['retry_after' => $wait]);
}
$lock = fopen("$note.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    $answer(409, 'busy', "{$item['name']} is being put back already.", $item);
}
ignore_user_abort(true);
if (function_exists('set_time_limit')) {
    @set_time_limit(0);
}

/** Removes a file, or a folder and everything in it. */
$remove = function ($path) use (&$remove) {
    if (is_dir($path) && !is_link($path)) {
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $name) {
            $remove("$path/$name");
        }
        $done = rmdir($path);
    } else {
        $done = unlink($path);
    }
    if (!$done) {
        throw new RuntimeException("$path could not be removed.");
    }
};

/** Copies $from over $to, then removes what $to has and $from doesn't: files only, or with $deep folders too. */
$restore = function ($from, $to, $deep) use (&$restore, $remove) {
    if (!is_dir($to) && !mkdir($to, 0755, true)) {
        throw new RuntimeException("$to could not be made.");
    }
    $names = array_diff(scandir($from) ?: [], ['.', '..']);
    foreach ($names as $name) {
        if (is_dir("$from/$name") && !is_link("$from/$name")) {
            if ($deep) {
                $restore("$from/$name", "$to/$name", true);
            }
        } elseif (!copy("$from/$name", "$to/$name")) {
            throw new RuntimeException("$to/$name could not be copied back.");
        } elseif (function_exists('opcache_invalidate') && str_ends_with($name, '.php')) {
            @opcache_invalidate("$to/$name", true);
        }
    }
    foreach (array_diff(scandir($to) ?: [], ['.', '..']) as $name) {
        $folder = is_dir("$to/$name") && !is_link("$to/$name");
        if (!in_array($name, $names, true) && ($deep || !$folder)) {
            $remove("$to/$name");
        }
    }
};

try {
    $copy = (string) $state['copy'];
    if ($copy === '' || !is_dir($copy)) {
        throw new RuntimeException('the copy set aside before the update is missing.');
    }
    foreach ($state['paths'] as $i => [$path, $how, $existed]) {
        if (!is_string($path) || trim($path, '/') === '' || !is_string($how)) {
            throw new RuntimeException('the note of what to put back is damaged.');
        }
        if (!$existed) {
            if (file_exists($path)) {
                $remove($path); // The update added it.
            }
        } elseif ($how === 'file') {
            if (!copy("$copy/$i", $path)) {
                throw new RuntimeException("$path could not be copied back.");
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($path, true);
            }
        } else {
            $restore("$copy/$i", $path, $how === 'dir');
        }
    }
} catch (Throwable $e) {
    $answer(500, 'failed', "Couldn't put {$item['name']} back: " . $e->getMessage(), $item);
}
if (is_file((string) $state['maintenance'])) {
    @unlink((string) $state['maintenance']); // The files are as they were before the update, so visitors can have the site back.
}
file_put_contents("$note.restored", (string) time());
$answer(200, 'restored', "Put {$item['name']} back from the copy set aside before its update.", $item);
