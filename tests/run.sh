#!/usr/bin/env bash
# Builds a throwaway WordPress site, installs Site MCP from this working copy and runs the tests.
# Usage: tests/run.sh [tests/test-something.php ...]   (no arguments runs every tests/test-*.php)
#        tests/run.sh --remove                          (deletes this working copy's test site and database)
#
# Each working copy (or worktree) gets its own site, database and port, so several can run at once.
# Everything lives under ~/.cache/site-mcp-tests/ and is rebuilt on every run; nothing else is touched.
# Each test file starts from the same freshly installed site.
#
# The site talks to a real hub (site-mcp-inbox), built from SITE_MCP_HUB_SRC (default ~/site-mcp-inbox,
# its working copy as it is) and started on its own port with an empty store for each test file.
set -euo pipefail

tests=$(cd "$(dirname "$0")" && pwd)
repo=$(dirname "$tests")
cache="$HOME/.cache/site-mcp-tests"
id=$(printf '%s' "$repo" | sha1sum | cut -c1-10)
state="$cache/$id"
public="$state/public"
db="smt_$id"
mkdir -p "$state"

exec 9>"$state/lock"
flock -n 9 || { echo "Tests are already running in $repo."; exit 1; }

wp() { command wp --path="$public" --quiet "$@"; }

if [ "${1:-}" = "--remove" ]; then
    [ -s "$cache/db.cnf" ] && mysql --defaults-extra-file="$cache/db.cnf" -e "DROP DATABASE IF EXISTS \`$db\`;"
    rm -rf "$state"
    echo "Removed $state and the $db database."
    exit 0
fi

# A database user that can only touch smt_* databases, made once with sudo.
dbcnf="$cache/db.cnf"
if [ ! -s "$dbcnf" ]; then
    echo "Creating the site_mcp_tests database user (needs sudo, once)..."
    pass=$(head -c 18 /dev/urandom | base64 | tr -d '/+=')
    sudo mysql -e "CREATE OR REPLACE USER 'site_mcp_tests'@'localhost' IDENTIFIED BY '$pass'; GRANT ALL PRIVILEGES ON \`smt\\_%\`.* TO 'site_mcp_tests'@'localhost';"
    (umask 077 && printf '[client]\nuser=site_mcp_tests\npassword=%s\nhost=localhost\n' "$pass" > "$dbcnf")
fi
dbuser=$(sed -n 's/^user=//p' "$dbcnf")
dbpass=$(sed -n 's/^password=//p' "$dbcnf")
sql() { mysql --defaults-extra-file="$dbcnf" "$@"; }

# WordPress itself is downloaded once and shared. Delete ~/.cache/site-mcp-tests/wordpress to get a newer one.
(
    flock 8
    if [ ! -d "$cache/wordpress" ]; then
        rm -rf "$cache/wordpress.tmp"
        command wp core download --path="$cache/wordpress.tmp" --quiet
        rm -rf "$cache/wordpress.tmp/wp-content/plugins/"{akismet,hello.php}
        mv "$cache/wordpress.tmp" "$cache/wordpress"
    fi
) 8>"$cache/wordpress.lock"

# Stop servers left over from an interrupted run.
for pidfile in "$state/server.pid" "$state/hub.pid"; do
    [ -s "$pidfile" ] && kill "$(cat "$pidfile")" 2>/dev/null || true
done
server_pid=
hub_pid=
cleanup() {
    [ -n "$server_pid" ] && kill "$server_pid" 2>/dev/null
    [ -n "$hub_pid" ] && kill "$hub_pid" 2>/dev/null
    rm -f "$state/server.pid" "$state/hub.pid"
}
trap cleanup EXIT

free_port() { python3 -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])'; }

# The hub, built from its working copy. Never the running service: it gets its own port and store.
hub_src=${SITE_MCP_HUB_SRC:-$HOME/site-mcp-inbox}
[ -f "$hub_src/go.mod" ] || { echo "No hub source at $hub_src. Set SITE_MCP_HUB_SRC to a site-mcp-inbox checkout."; exit 1; }
echo "Building the test hub from $hub_src ($(git -C "$hub_src" rev-parse --abbrev-ref HEAD 2>/dev/null || echo '?'))..."
mkdir -p "$state/hub"
(cd "$hub_src" && go build -o "$state/hub/site-mcp-inbox" ./cmd/site-mcp-inbox)
hub_port=$(free_port)
hub_url="http://127.0.0.1:$hub_port"
hub_token=$(head -c 12 /dev/urandom | base64 | tr -d '/+=')
# The site's address, chosen now because the hub needs it for its vulnerability feed.
port=$(free_port)
url="http://127.0.0.1:$port"
# INBOX_WAKE=off: the hub doesn't wake the site on its own schedule, so wake-ups never land in the middle
# of a test. Tests that need one ask for it (POST /v1/admin/fleet/<id>/wake, see tests/test-tick.php).
# The hub's Wordfence feed is the fake update source's (publish_vulnerabilities() in tests/lib/fixtures.php).
start_hub() {
    rm -rf "$state/hub/data"
    INBOX_WAKE=off INBOX_ADMIN_TOKEN="$hub_token" INBOX_DATA_DIR="$state/hub/data" INBOX_LISTEN_ADDR="127.0.0.1:$hub_port" \
        INBOX_WORDFENCE_KEY=test-wordfence-key INBOX_WORDFENCE_URL="$url/_updates/wordfence" \
        "$state/hub/site-mcp-inbox" serve >> "$state/hub/hub.log" 2>&1 &
    hub_pid=$!
    echo "$hub_pid" > "$state/hub.pid"
    for _ in $(seq 50); do
        curl -so /dev/null "$hub_url/healthz" && return
        sleep 0.1
    done
    echo "The test hub didn't start; see $state/hub/hub.log."
    exit 1
}
stop_hub() { kill "$hub_pid" 2>/dev/null; wait "$hub_pid" 2>/dev/null || true; hub_pid=; }
rm -f "$state/hub/hub.log"
start_hub

echo "Building the test site in $state..."
rm -rf "$public" "$state/snapshot" "$state/updates" "$state/theme-history" "$state/site-backups" "$state/mail.jsonl"
cp -a "$cache/wordpress" "$public"

sql -e "DROP DATABASE IF EXISTS \`$db\`; CREATE DATABASE \`$db\`;"
wp config create --dbname="$db" --dbuser="$dbuser" --dbpass="$dbpass" --dbhost=localhost --skip-check --extra-php <<PHP
define('SITE_MCP_TESTS_URL', '$url/');
define('SITE_MCP_TESTS_UPDATES', dirname(__DIR__) . '/updates/'); // The fake update source's files.
define('SITE_MCP_TESTS_MAIL', dirname(__DIR__) . '/mail.jsonl'); // Email the site "sent", one JSON object a line.
define('DISABLE_WP_CRON', true); // Tests run scheduled tasks themselves, so nothing happens behind their back.
define('SITE_MCP_TESTS_HUB', '$hub_url'); // The test hub (site-mcp-inbox), with an empty store for each test file.
define('SITE_MCP_TESTS_HUB_TOKEN', '$hub_token'); // Its admin token, for hub_admin().
require '$tests/site-config.php';
PHP

mkdir -p "$public/wp-content/mu-plugins"
cp "$tests/lib/mu-plugin.php" "$public/wp-content/mu-plugins/site-mcp-tests.php"

# Site MCP exactly as release.sh would zip it, but from the working copy (uncommitted and new files included).
index="$state/plugin.index"
rm -f "$index"
GIT_INDEX_FILE="$index" git -C "$repo" add -A
tree=$(GIT_INDEX_FILE="$index" git -C "$repo" write-tree)
rm -f "$index"
mkdir "$public/wp-content/plugins/site-mcp"
git -C "$repo" archive "$tree" | tar -x -C "$public/wp-content/plugins/site-mcp"

# opcache.revalidate_freq=0: tests edit PHP files the server runs (such as wp-config.php), so it must see them at once.
PHP_CLI_SERVER_WORKERS=4 php -d opcache.revalidate_freq=0 -S "127.0.0.1:$port" -t "$public" "$tests/lib/router.php" > "$state/server.log" 2>&1 &
server_pid=$!
echo "$server_pid" > "$state/server.pid"
for _ in $(seq 50); do
    curl -so /dev/null "$url/license.txt" && break
    sleep 0.1
done

wp core install --url="$url" --title='Site MCP Tests' --admin_user=admin --admin_password=password --admin_email=admin@example.test --skip-email
wp rewrite structure '/%postname%/'
wp plugin activate site-mcp

mysqldump --defaults-extra-file="$dbcnf" "$db" > "$state/snapshot.sql"
cp -a "$public" "$state/snapshot"
rm -f "$state/mail.jsonl"

restore() {
    stop_hub
    # Before the hub starts: it downloads its vulnerability feed from updates/ straight away.
    rm -rf "$state/updates" "$state/theme-history" "$state/site-backups" "$state/mail.jsonl"
    start_hub
    rsync -a --delete "$state/snapshot/" "$public/"
    sql -e "DROP DATABASE \`$db\`; CREATE DATABASE \`$db\`;"
    sql "$db" < "$state/snapshot.sql"
}

if [ $# -gt 0 ]; then files=("$@"); else files=("$tests"/test-*.php); fi
passed=0
failed=0
failed_files=()
first=1
for file in "${files[@]}"; do
    file=$(realpath "$file")
    [ $first = 1 ] || restore
    first=0
    echo "# ${file#"$repo"/}"
    out="$state/last-output.txt"
    status=0
    wp eval-file "$tests/lib/runner.php" "$file" --user=admin > "$out" 2>&1 || status=$?
    cat "$out"
    passed=$((passed + $(grep -c '^ok ' "$out" || true)))
    failed=$((failed + $(grep -c '^not ok ' "$out" || true)))
    if [ $status -ne 0 ]; then
        failed_files+=("${file#"$repo"/}")
        grep -q '^not ok ' "$out" || failed=$((failed + 1)) # It died before reporting.
    fi
done

echo
echo "$passed passed, $failed failed. Site: $url (stopped), files: $state"
[ ${#failed_files[@]} -eq 0 ] || { printf 'Failed: %s\n' "${failed_files[@]}"; exit 1; }
