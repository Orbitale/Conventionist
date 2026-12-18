#!/usr/bin/env bash
# Smoke test of the built web target (port of the legacy tests/SmokeTest.php).
#
# Builds `build-web` (skip with SKIP_BUILD=1), starts it on a random free port with a temporary
# SQLite database seeded with the demo fixtures, then checks the public pages, the admin pages, the
# security headers and the command API (anonymous, login, authenticated, logout, error statuses).
# Exits non-zero on the first failed check, printing the server log.
#
# Usage: scripts/smoke-web.sh            (from app/, or anywhere)
#        SKIP_BUILD=1 scripts/smoke-web.sh

set -euo pipefail

APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$APP_DIR"

if [[ "${SKIP_BUILD:-0}" != "1" ]]; then
	echo "==> pnpm build:web"
	pnpm build:web >/dev/null
fi
[[ -f build-web/index.js ]] || { echo "build-web/index.js is missing (run pnpm build:web)" >&2; exit 1; }

TMP_DIR="$(mktemp -d)"
PORT="$(node -e 'const s=require("net").createServer();s.listen(0,"127.0.0.1",()=>{console.log(s.address().port);s.close()})')"
BASE="http://127.0.0.1:${PORT}"
JAR="$TMP_DIR/cookies.txt"
LOG="$TMP_DIR/server.log"
SERVER_PID=""
PASSED=0

cleanup() {
	if [[ -n "$SERVER_PID" ]] && kill -0 "$SERVER_PID" 2>/dev/null; then
		kill "$SERVER_PID" 2>/dev/null || true
		wait "$SERVER_PID" 2>/dev/null || true
	fi
	rm -rf "$TMP_DIR"
}
trap cleanup EXIT

fail() {
	echo "FAIL: $*" >&2
	echo "---- server log ----" >&2
	cat "$LOG" >&2 || true
	exit 1
}

pass() {
	PASSED=$((PASSED + 1))
	echo "ok   $*"
}

echo "==> starting build-web (scripts/serve-web.js) on $BASE (database $TMP_DIR/smoke.db)"
NODE_ENV=production \
	HOST=127.0.0.1 \
	PORT="$PORT" \
	ORIGIN="$BASE" \
	BODY_SIZE_LIMIT=8M \
	DATABASE_PATH="$TMP_DIR/smoke.db" \
	DATABASE_SEED=demo \
	MAILER_DSN="console://" \
	node scripts/serve-web.js >"$LOG" 2>&1 &
SERVER_PID=$!

for _ in $(seq 1 100); do
	if curl -s -o /dev/null "$BASE/"; then
		break
	fi
	kill -0 "$SERVER_PID" 2>/dev/null || fail "the server exited at startup"
	sleep 0.1
done
curl -s -o /dev/null "$BASE/" || fail "the server did not answer on $BASE"

# --- helpers ---------------------------------------------------------------------------------

# page PATH: 200, HTML shell of the SPA.
page() {
	local path="$1" body status
	body="$TMP_DIR/page.html"
	status="$(curl -s -o "$body" -w '%{http_code}' -b "$JAR" "$BASE$path")"
	[[ "$status" == "200" ]] || fail "GET $path answered $status"
	grep -q '<html' "$body" || fail "GET $path is not an HTML page"
	grep -q '/_app/immutable/' "$body" || fail "GET $path does not load the app bundle"
	pass "GET $path -> 200"
}

# command NAME JSON EXPECTED_STATUS [GREP_PATTERN]: POST /api/commands/NAME with the cookie jar.
command() {
	local name="$1" params="$2" expected="$3" pattern="${4:-}" body status
	body="$TMP_DIR/command.json"
	status="$(curl -s -o "$body" -w '%{http_code}' -b "$JAR" -c "$JAR" \
		-H 'Content-Type: application/json' --data "$params" "$BASE/api/commands/$name")"
	[[ "$status" == "$expected" ]] || fail "$name answered $status (expected $expected): $(head -c 400 "$body")"
	if [[ -n "$pattern" ]]; then
		grep -q -- "$pattern" "$body" || fail "$name: '$pattern' not found in $(head -c 400 "$body")"
	fi
	pass "$name $params -> $status${pattern:+ ($pattern)}"
}

# --- pages (SPA: every route serves the app shell) --------------------------------------------

for path in / /fr /en /connexion /login /inscription /register /evenement/tdc /event/tdc \
	/password/request-reset /password/reset /mot-de-passe/reinitialiser /verify-email \
	/admin /admin/venues; do
	page "$path"
done

# QUIRKS-2 Q-35: anonymous back-office requests are redirected to the login page by the server.
headers="$(curl -s -D - -o /dev/null "$BASE/fr/admin/venues/list?page=2")"
grep -q '^HTTP/[0-9.]* 303' <<<"$headers" || fail "anonymous /fr/admin/venues/list not redirected: $headers"
grep -qi '^location: /connexion?target=%2Ffr%2Fadmin%2Fvenues%2Flist%3Fpage%3D2' <<<"$headers" \
	|| fail "anonymous /fr/admin/venues/list: wrong login redirect: $headers"
pass "GET /fr/admin/venues/list (anonymous) -> 303 login"

asset="$(grep -o '/_app/immutable/[^"]*\.js' "$TMP_DIR/page.html" | head -n 1)"
[[ -n "$asset" ]] || fail "no JS asset referenced by the shell"
status="$(curl -s -o /dev/null -w '%{http_code}' "$BASE$asset")"
[[ "$status" == "200" ]] || fail "GET $asset answered $status"
pass "GET $asset -> 200"

# N-11: static files are served by adapter-node before the SvelteKit hook; scripts/serve-web.js
# adds nosniff to them.
for path in "$asset" /theme-init.js; do
	curl -s -D - -o /dev/null "$BASE$path" | grep -qi '^x-content-type-options: nosniff' \
		|| fail "missing x-content-type-options: nosniff on static file $path"
done
pass "nosniff on static files"

headers="$(curl -s -D - -o /dev/null "$BASE/fr")"
for header in 'x-content-type-options: nosniff' 'x-frame-options: deny' 'referrer-policy: no-referrer' \
	'content-security-policy: .*script-src .self. .nonce-'; do
	grep -qi "^$header" <<<"$headers" || fail "missing security header '$header' on /fr"
done
pass "security headers on /fr"

# --- command API ------------------------------------------------------------------------------

command current_user '{}' 200 '^null$'
command list_public_events '{}' 200 '"slug":"tdc"'
command get_public_event '{"slug":"tdc"}' 200 '"name":"TDC"'
command get_public_event '{"slug":"nope"}' 404 '"code":"not_found"'
command list_venues '{}' 401 '"code":"unauthenticated"'
command login '{"username":"admin","password":"wrong"}' 422 '"code":"validation_failed"'
command login '{"username":"admin","password":"admin"}' 200 '"username":"admin"'
grep -q 'session' "$JAR" || fail "login did not set a session cookie"
command current_user '{}' 200 '"is_admin":true'
# Logged in: the back-office pages (SvelteAdmin routes `/{locale}/admin/{crud}/{operation}[/{id}]`)
# are served, with the user's navbar (Q-35).
for path in /fr/admin /fr/admin/venues/list /en/admin/events/new \
	/fr/admin/venues/view/ae58fc80-cf97-49b4-a7ec-6fba881dd1db \
	/fr/admin/venues/edit/ae58fc80-cf97-49b4-a7ec-6fba881dd1db /fr/admin/calendar; do
	page "$path"
done
grep -q 'admin@test.localhost' "$TMP_DIR/page.html" || fail "the back office is not rendered for the session's user"
# QUIRKS-1 Q-04: the page of an unknown entity answers 404.
status="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" \
	"$BASE/fr/admin/venues/view/00000000-0000-4000-8000-0000000000ff")"
[[ "$status" == "404" ]] || fail "unknown venue page answered $status"
pass "GET /fr/admin/venues/view/<unknown> -> 404"
# URLs of the earlier admin redirect to the SvelteAdmin routes.
location="$(curl -s -D - -o /dev/null -b "$JAR" "$BASE/fr/admin/venues" | grep -i '^location:' | tr -d '\r')"
grep -qi 'location: /fr/admin/venues/list$' <<<"$location" || fail "/fr/admin/venues: wrong redirect '$location'"
pass "GET /fr/admin/venues -> /fr/admin/venues/list"
# Ids are path segments: the URLs of the earlier admin and the transitional `?id=` URLs answer 308.
for redirect in \
	"/fr/admin/venues/ae58fc80-cf97-49b4-a7ec-6fba881dd1db|/fr/admin/venues/view/ae58fc80-cf97-49b4-a7ec-6fba881dd1db" \
	"/fr/admin/venues/ae58fc80-cf97-49b4-a7ec-6fba881dd1db/edit|/fr/admin/venues/edit/ae58fc80-cf97-49b4-a7ec-6fba881dd1db" \
	"/en/admin/venues/edit?id=ae58fc80-cf97-49b4-a7ec-6fba881dd1db&tab=map|/en/admin/venues/edit/ae58fc80-cf97-49b4-a7ec-6fba881dd1db?tab=map"; do
	from="${redirect%%|*}"
	to="${redirect#*|}"
	headers="$(curl -s -D - -o /dev/null -b "$JAR" "$BASE$from")"
	grep -q '^HTTP/[0-9.]* 308' <<<"$headers" || fail "$from: not a 308: $headers"
	grep -qiF "location: $to"$'\r' <<<"$headers" || fail "$from: wrong redirect: $headers"
	pass "GET $from -> 308 $to"
done
for path in /fr/admin/nope /fr/admin/venues/delete /fr/admin/scheduled-activities/edit/x \
	/fr/admin/venues/edit /fr/admin/venues/list/x; do
	status="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR" "$BASE$path")"
	[[ "$status" == "404" ]] || fail "$path answered $status"
	pass "GET $path -> 404"
done
command list_venues '{}' 200 '"name":"CPC"'
command get_dashboard '{}' 200 '"venues"'
command reset_demo_data '{}' 404 '"code":"unknown_command"'
# ADM-023 (SPEC D-5): batch delete, each refused item reported.
command delete_many '{"entity":"venue","ids":["ae58fc80-cf97-49b4-a7ec-6fba881dd1db"]}' 200 '"code":"conflict"'
command delete_many '{"entity":"user","ids":["x"]}' 400 '"code":"invalid_params"'
# N-01: a logged-in client is throttled too (brute force of another account).
for _ in 1 2 3 4 5; do
	command login '{"username":"visitor","password":"wrong"}' 422 '"code":"validation_failed"'
done
command login '{"username":"visitor","password":"visitor"}' 429 '"code":"too_many_requests"'
command current_user '{}' 200 '"is_admin":true'
command no_such_command '{}' 404 '"code":"unknown_command"'
command logout '{}' 200
command current_user '{}' 200 '^null$'
command list_venues '{}' 401 '"code":"unauthenticated"'

# AUTH-011 (SPEC D-5): a reset link is exchanged for a server-side reset session (HttpOnly
# cookie) and redirected to the URL without the token.
command check_password_reset '{}' 404 '"code":"not_found"'
headers="$(curl -s -D - -o /dev/null -b "$JAR" -c "$JAR" "$BASE/password/reset/abcdefghijklmnopqrstuvwxyz")"
grep -qi '^location: /password/reset\s*$' <<<"$headers" || fail "reset link not redirected: $headers"
grep -qi '^set-cookie: conventionist_reset=.*httponly' <<<"$headers" || fail "reset link: no HttpOnly reset cookie"
pass "GET /password/reset/{token} -> 303 /password/reset + reset cookie"
command check_password_reset '{}' 422 '"validators.token_invalid"'
command reset_password '{"password":"Correct-Horse-Battery-42!"}' 422 '"validators.token_invalid"'

# A form-like content type: SvelteKit's CSRF guard refuses it without a same-origin Origin header
# (403); same-origin, the endpoint still requires JSON (415).
status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: text/plain' --data '{}' "$BASE/api/commands/current_user")"
[[ "$status" == "403" ]] || fail "cross-site text/plain body answered $status (expected 403)"
pass "cross-site text/plain body -> 403"
status="$(curl -s -o /dev/null -w '%{http_code}' -H "Origin: $BASE" -H 'Content-Type: text/plain' --data '{}' "$BASE/api/commands/current_user")"
[[ "$status" == "415" ]] || fail "same-origin text/plain body answered $status (expected 415)"
pass "same-origin text/plain body -> 415"
status="$(curl -s -o /dev/null -w '%{http_code}' -H 'Content-Type: application/json' --data '{oops' "$BASE/api/commands/current_user")"
[[ "$status" == "400" ]] || fail "malformed JSON answered $status (expected 400)"
pass "malformed JSON -> 400"

echo "smoke-web: $PASSED checks passed"
