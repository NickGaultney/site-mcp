<?php
/**
 * What tests can use: test() to declare one; tool(), http(), admin_http(),
 * admin_post(), submit_form() and run_cron() to drive the site; page_text()
 * to read a page; sent_mail() to see its email; hub_admin() to ask the test
 * hub; the assert_*() functions; and the fixture helpers in fixtures.php.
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

/** The element with this id in an HTML page, or null. */
function page_element($html, $id)
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    return (new DOMXPath($doc))->query('//*[@id="' . $id . '"]')->item(0);
}

/** The text of the element with this id in an HTML page, with whitespace collapsed. Fails if there's none. */
function page_text($html, $id)
{
    $el = page_element($html, $id);
    if (!$el) {
        fail("No element with id $id on the page");
    }
    return trim(preg_replace('/\s+/', ' ', $el->textContent));
}

/**
 * Submits a form on a wp-admin page as the current user, like clicking its
 * button: loads $page (e.g. "wp-admin/options-general.php?page=site-mcp"),
 * finds the form with id $form_id (or the form inside that element), sends its
 * fields (hidden ones, the nonce and checked boxes) with $fields on top (null
 * leaves a field out, like unticking a box), and returns the response.
 * Redirects aren't followed.
 */
function submit_form($page, $form_id, array $fields = [])
{
    $html = admin_http('GET', $page)['body'];
    $form = page_element($html, $form_id);
    if ($form && $form->nodeName !== 'form') {
        $form = $form->getElementsByTagName('form')->item(0);
    }
    if (!$form) {
        fail("No form $form_id on $page");
    }
    $values = [];
    foreach ($form->getElementsByTagName('input') as $input) {
        $type = $input->getAttribute('type');
        if ($input->getAttribute('name') !== '' && (!in_array($type, ['checkbox', 'radio'], true) || $input->hasAttribute('checked'))) {
            $values[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }
    $action = $form->getAttribute('action');
    $path = preg_replace('#^' . preg_quote(home_url('/'), '#') . '#', '', $action);
    return admin_http('POST', $path, ['body' => array_filter(array_merge($values, $fields), fn ($v) => $v !== null)]);
}

/**
 * Runs the scheduled event $hook now, the way WP-Cron does when it's due:
 * a one-off event is removed first, a repeating one rescheduled. Fails if
 * $hook isn't scheduled. (WP-Cron is off on the test site.) The object cache
 * is flushed first, so it sees what HTTP requests have changed, as a fresh
 * cron request would.
 */
function run_cron($hook)
{
    wp_cache_flush();
    foreach (_get_cron_array() ?: [] as $time => $hooks) {
        foreach ($hooks[$hook] ?? [] as $event) {
            // Unscheduled first: run early, a repeating event can be rescheduled for the time it had.
            wp_unschedule_event($time, $hook, $event['args']);
            if ($event['schedule']) {
                wp_reschedule_event($time, $event['schedule'], $hook, $event['args']);
            }
            do_action_ref_array($hook, $event['args']);
            return;
        }
    }
    fail("$hook isn't scheduled");
}

/**
 * Calls the test hub's admin API (what the site-mcp-inbox CLI uses), e.g.
 * hub_admin('GET', '/v1/admin/fleet'). Returns the decoded JSON answer.
 */
function hub_admin($method, $path, $body = null)
{
    $response = wp_remote_request(SITE_MCP_TESTS_HUB . $path, [
        'method'  => $method,
        'timeout' => 10,
        'headers' => ['Authorization' => 'Bearer ' . SITE_MCP_TESTS_HUB_TOKEN, 'Content-Type' => 'application/json'],
        'body'    => $body === null ? null : wp_json_encode($body),
    ]);
    if (is_wp_error($response)) {
        fail("The test hub didn't answer $method $path: " . $response->get_error_message());
    }
    $code = wp_remote_retrieve_response_code($response);
    if ($code >= 300) {
        fail("The test hub answered $method $path with $code: " . wp_remote_retrieve_body($response) . ($code === 404 ? ' (is SITE_MCP_HUB_SRC a hub with this endpoint?)' : ''));
    }
    return json_decode(wp_remote_retrieve_body($response), true);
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
