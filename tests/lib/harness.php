<?php
/**
 * What tests can use: test() to declare one, tool() and http() to drive the
 * site, sent_mail() to see its email, the assert_*() functions, and the
 * fixture helpers in fixtures.php.
 */

class Site_MCP_Test_Failure extends Exception
{
}

class Site_MCP_Test
{
    public static $file;
    private static $tests = [];

    public static function add($name, callable $fn)
    {
        self::$tests[$name] = $fn;
    }

    /** Runs every test in the file, printing "ok" or "not ok" for each. Returns whether all passed. */
    public static function run()
    {
        $all = true;
        foreach (self::$tests as $name => $fn) {
            try {
                $fn();
                fwrite(STDOUT, "ok - $name\n");
            } catch (Throwable $e) {
                $all = false;
                $message = $e instanceof Site_MCP_Test_Failure ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage();
                fwrite(STDOUT, "not ok - $name\n    " . str_replace("\n", "\n    ", $message) . "\n    at " . self::where($e) . "\n");
            }
        }
        return $all;
    }

    /** The line in the test file that failed. */
    private static function where(Throwable $e)
    {
        $frames = array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $e->getTrace());
        foreach ($frames as $frame) {
            if (($frame['file'] ?? '') === self::$file) {
                return basename(self::$file) . ':' . $frame['line'];
            }
        }
        return $e->getFile() . ':' . $e->getLine();
    }
}

/** Declares a test. Tests in one file run in order and share the site; each file starts from a fresh one. */
function test($name, callable $fn)
{
    Site_MCP_Test::add($name, $fn);
}

/* ---------- Driving the site ---------- */

/**
 * Calls a Site MCP tool as the signed-in user (the administrator unless the
 * test switched with wp_set_current_user) and returns its decoded result.
 * Fails the test if the tool returns an error; use tool_error() to expect one.
 */
function tool($name, array $args = [])
{
    $result = Site_MCP_Tools::call($name, $args);
    $text = $result['content'][0]['text'];
    $data = json_decode($text, true);
    if ($result['isError']) {
        fail("$name returned an error: " . ($data['error'] ?? $text));
    }
    return $data ?? $text;
}

/** Calls a tool that should fail and returns its error message. */
function tool_error($name, array $args = [])
{
    $result = Site_MCP_Tools::call($name, $args);
    $text = $result['content'][0]['text'];
    if (!$result['isError']) {
        fail("$name should have failed but returned: $text");
    }
    return json_decode($text, true)['error'] ?? $text;
}

/**
 * Makes a real HTTP request to the test site, as an anonymous visitor.
 * $path is relative to the home page, e.g. "/", "wp-json/site-mcp/v1/tick".
 * $options are wp_remote_request() arguments, plus "json" to send a JSON body.
 * Redirects aren't followed. Returns [status, headers, body, json].
 */
function http($method, $path, array $options = [])
{
    if (array_key_exists('json', $options)) {
        $options['body'] = wp_json_encode($options['json']);
        $options['headers'] = ($options['headers'] ?? []) + ['Content-Type' => 'application/json'];
        unset($options['json']);
    }
    $url = home_url('/' . ltrim($path, '/'));
    $response = wp_remote_request($url, $options + ['method' => $method, 'timeout' => 30, 'redirection' => 0]);
    if (is_wp_error($response)) {
        fail("$method $url failed: " . $response->get_error_message());
    }
    $body = wp_remote_retrieve_body($response);
    return [
        'status'  => wp_remote_retrieve_response_code($response),
        'headers' => wp_remote_retrieve_headers($response)->getAll(),
        'body'    => $body,
        'json'    => json_decode($body, true),
    ];
}

/**
 * Like http(), but signed in to wp-admin as the current user, for admin pages
 * and admin-post.php forms. "nonce" => action adds a matching _wpnonce to the
 * body (or the query string for GET), as wp_nonce_field() would.
 */
function admin_http($method, $path, array $options = [])
{
    static $sessions = [];
    $user = wp_get_current_user();
    $key = $user->ID . ':' . $user->user_login;
    if (!isset($sessions[$key])) {
        $expire = time() + DAY_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($user->ID)->create($expire);
        $sessions[$key] = [
            AUTH_COOKIE      => wp_generate_auth_cookie($user->ID, $expire, 'auth', $token),
            LOGGED_IN_COOKIE => wp_generate_auth_cookie($user->ID, $expire, 'logged_in', $token),
        ];
    }
    // Nonces are tied to the session, so make them with this request's cookie.
    $_COOKIE[LOGGED_IN_COOKIE] = $sessions[$key][LOGGED_IN_COOKIE];
    if (isset($options['nonce'])) {
        $nonce = wp_create_nonce($options['nonce']);
        if (strtoupper($method) === 'GET') {
            $path = add_query_arg('_wpnonce', $nonce, $path);
        } else {
            $options['body'] = (array) ($options['body'] ?? []) + ['_wpnonce' => $nonce];
        }
        unset($options['nonce']);
    }
    $options['cookies'] = $sessions[$key];
    return http($method, $path, $options);
}

/**
 * Loads a PHP file in this process and, as a must-use plugin, in every request
 * the site serves from now on (for example to register test checks that the
 * Site Check page must show too). It is loaded before plugins in requests but
 * after them here, so hook into plugins_loaded if that matters (did_action()).
 */
function load_everywhere($file)
{
    $file = realpath($file);
    file_put_contents(WPMU_PLUGIN_DIR . '/test-' . md5($file) . '.php', '<?php require ' . var_export($file, true) . ";\n");
    require $file;
}

/** Email the site has "sent" since this test file started, oldest first: [{to: [], subject, message, headers, attachments}]. */
function sent_mail()
{
    $lines = is_file(SITE_MCP_TESTS_MAIL) ? file(SITE_MCP_TESTS_MAIL, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    return array_map(fn ($line) => json_decode($line, true), $lines);
}

/* ---------- Assertions ---------- */

function fail($message)
{
    throw new Site_MCP_Test_Failure($message);
}

function assert_same($expected, $actual, $message = '')
{
    if ($expected !== $actual) {
        fail(($message ? "$message\n" : '') . 'Expected ' . var_export($expected, true) . "\n     got " . var_export($actual, true));
    }
}

function assert_true($condition, $message = 'Expected true')
{
    if ($condition !== true) {
        fail($message);
    }
}

/** $haystack is a string (substring match) or an array (contains the value). */
function assert_contains($needle, $haystack, $message = '')
{
    $found = is_array($haystack) ? in_array($needle, $haystack, true) : str_contains((string) $haystack, (string) $needle);
    if (!$found) {
        $shown = is_array($haystack) ? var_export($haystack, true) : wp_html_excerpt((string) $haystack, 500, '…');
        fail(($message ? "$message\n" : '') . 'Expected to find ' . var_export($needle, true) . " in\n" . $shown);
    }
}

require __DIR__ . '/fixtures.php';
