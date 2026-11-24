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
 * Calls a Site MCP tool the way a connected Claude does: a tools/call request to the MCP endpoint,
 * signed in as the current user with an application password. Use it when the tool must run with
 * plugins this process didn't load (one a test activated after it started, such as Yoast SEO).
 * Returns the decoded result and fails the test if the tool returns an error.
 */
function mcp_tool($name, array $args = [])
{
    static $passwords = [];
    $user = wp_get_current_user();
    if (!isset($passwords[$user->ID])) {
        update_user_meta($user->ID, 'site_mcp_access', 1);
        [$password] = WP_Application_Passwords::create_new_application_password($user->ID, ['name' => 'Site MCP tests']);
        $passwords[$user->ID] = $password;
    }
    $response = http('POST', 'wp-json/site-mcp/v1/mcp', [
        'headers' => ['Authorization' => 'Basic ' . base64_encode($user->user_login . ':' . $passwords[$user->ID]), 'Accept' => 'application/json, text/event-stream'],
        'json'    => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => (object) $args]],
    ]);
    $result = $response['json']['result'] ?? null;
    if (!$result) {
        fail("$name over MCP failed ({$response['status']}): " . wp_html_excerpt($response['body'], 500, '…'));
    }
    $text = $result['content'][0]['text'];
    $data = json_decode($text, true);
    if ($result['isError']) {
        fail("$name returned an error: " . ($data['error'] ?? $text));
    }
    return $data ?? $text;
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
 * Like http(), but signed in as the current user (the administrator unless
 * the test switched), with a real session, e.g. to load a wp-admin page.
 */
function admin_http($method, $path, array $options = [])
{
    $options['cookies'] = ($options['cookies'] ?? []) + admin_cookies();
    return http($method, $path, $options);
}

/**
 * Submits a wp-admin form handled by admin-post.php, as the current user:
 * $action is the form's "action" field, which is also its nonce action.
 * $fields are the other form fields. Returns what http() returns.
 */
function admin_post($action, array $fields = [])
{
    $cookies = admin_cookies();
    $saved = $_COOKIE[LOGGED_IN_COOKIE] ?? null;
    $_COOKIE[LOGGED_IN_COOKIE] = $cookies[LOGGED_IN_COOKIE]; // Nonces are tied to the session in this cookie.
    $nonce = wp_create_nonce($action);
    if ($saved === null) {
        unset($_COOKIE[LOGGED_IN_COOKIE]);
    } else {
        $_COOKIE[LOGGED_IN_COOKIE] = $saved;
    }
    return admin_http('POST', 'wp-admin/admin-post.php', ['body' => ['action' => $action, '_wpnonce' => $nonce] + $fields]);
}

/** Sign-in cookies for one session of the current user, made once per test file. */
function admin_cookies()
{
    static $cookies = [];
    $user_id = get_current_user_id();
    if (!isset($cookies[$user_id])) {
        $expires = time() + HOUR_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($user_id)->create($expires);
        foreach ([AUTH_COOKIE => 'auth', SECURE_AUTH_COOKIE => 'secure_auth', LOGGED_IN_COOKIE => 'logged_in'] as $name => $scheme) {
            $cookies[$user_id][$name] = wp_generate_auth_cookie($user_id, $expires, $scheme, $token);
        }
    }
    return $cookies[$user_id];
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
