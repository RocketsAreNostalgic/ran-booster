#!/usr/bin/env bash
# Prove concurrent webhook admission idempotency and end-to-end Push-to-Deploy
# over localhost HTTP with normal WordPress WP-Cron execution.

set -euo pipefail

wordpress="${RAN_BOOSTER_WORDPRESS_PATH:-}"
wp_cli="${WP_CLI_BIN:-wp}"
php_bin="${PHP_BIN:-php}"

if [[ -z "$wordpress" || ! -f "$wordpress/wp-load.php" ]]; then
	echo 'Set RAN_BOOSTER_WORDPRESS_PATH to a disposable WordPress installation.' >&2
	exit 2
fi

for cmd in "$wp_cli" "$php_bin" curl; do
	command -v "$cmd" >/dev/null 2>&1 || { printf '%s is required for the delivery-intake proof.\n' "$cmd" >&2; exit 2; }
done
wp_cli="$(command -v "$wp_cli")"
wordpress="$(cd "$wordpress" && pwd -P)"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
control="$root/tests/WordPress/delivery-intake-race-control.php"
child="$root/tests/WordPress/delivery-intake-race-child.php"
mu_plugin_source="$root/tests/e2e/support/e2e-http-intercept.php"
mu_plugins_dir="$wordpress/wp-content/mu-plugins"
mu_plugin_target="$mu_plugins_dir/ran-booster-p2d-http-intercept.php"
run_id="$("$php_bin" -r 'echo bin2hex(random_bytes(12));')"
temp_dir="$(mktemp -d "${TMPDIR:-/tmp}/ran-booster-delivery-race.XXXXXXXX")"
ready_a="$temp_dir/ready-a"
ready_b="$temp_dir/ready-b"
release_marker="$temp_dir/release"
result_a="$temp_dir/result-a.json"
result_b="$temp_dir/result-b.json"
log_a="$temp_dir/child-a.log"
log_b="$temp_dir/child-b.log"
pid_a=''; pid_b=''; stub_pid=''; wp_pid=''
mu_plugins_created=0; mu_plugin_installed=0; http_seeded=0; urls_updated=0
original_siteurl=''; original_home=''

stop_server() {
	local pid="$1"
	[[ -n "$pid" ]] || return 0
	if kill -0 -- "-$pid" 2>/dev/null || kill -0 "$pid" 2>/dev/null; then
		kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null || true
		for _ in {1..40}; do kill -0 -- "-$pid" 2>/dev/null || kill -0 "$pid" 2>/dev/null || break; sleep 0.05; done
		if kill -0 -- "-$pid" 2>/dev/null || kill -0 "$pid" 2>/dev/null; then
			kill -KILL -- "-$pid" 2>/dev/null || kill -KILL "$pid" 2>/dev/null || true
		fi
	fi
	wait "$pid" 2>/dev/null || true
}

allocate_loopback_port() {
	# shellcheck disable=SC2016
	"$php_bin" -r '$s = stream_socket_server("tcp://127.0.0.1:0"); if (false === $s) exit(1); $n = stream_socket_get_name($s, false); fclose($s); echo preg_match("/:([0-9]+)$/", (string) $n, $m) ? $m[1] : exit(1);'
}

wait_http_200() {
	local url="$1" pid="$2" label="$3"
	for _ in {1..100}; do
		kill -0 "$pid" 2>/dev/null || { printf '%s exited before becoming ready.\n' "$label" >&2; return 1; }
		[[ "$(curl --silent --output /dev/null --write-out '%{http_code}' --connect-timeout 1 --max-time 2 "$url" || true)" == '200' ]] && return 0
		sleep 0.1
	done
	printf '%s did not become ready within ten seconds.\n' "$label" >&2
	return 1
}

teardown_http_phase() {
	stop_server "$wp_pid"; wp_pid=''
	stop_server "$stub_pid"; stub_pid=''
	if [[ "$urls_updated" == '1' ]]; then
		"$php_bin" "$wp_cli" option update siteurl "$original_siteurl" --exec="define( 'DISABLE_WP_CRON', true );" --path="$wordpress" >/dev/null
		"$php_bin" "$wp_cli" option update home "$original_home" --exec="define( 'DISABLE_WP_CRON', true );" --path="$wordpress" >/dev/null
		urls_updated=0
	fi
	if [[ "$mu_plugin_installed" == '1' ]]; then
		[[ -f "$mu_plugin_target" && ! -L "$mu_plugin_target" ]] && cmp -s "$mu_plugin_source" "$mu_plugin_target" && rm -- "$mu_plugin_target"
		[[ ! -e "$mu_plugin_target" && ! -L "$mu_plugin_target" ]]
		mu_plugin_installed=0
	fi
	if [[ "$mu_plugins_created" == '1' ]]; then rmdir -- "$mu_plugins_dir"; mu_plugins_created=0; fi
	if [[ "$http_seeded" == '1' ]]; then
		RAN_BOOSTER_WORDPRESS_PATH="$wordpress" "$php_bin" "$wp_cli" eval-file "$control" http-cleanup "$run_id" "$temp_dir" --path="$wordpress"
		http_seeded=0
	fi
}

cleanup() {
	local status=$?
	trap - EXIT INT TERM
	for pid in "$pid_a" "$pid_b"; do
		if [[ -n "$pid" ]] && kill -0 "$pid" 2>/dev/null; then kill -KILL "$pid" 2>/dev/null || true; wait "$pid" 2>/dev/null || true; fi
	done
	# Calling teardown_http_phase with || true disables errexit inside it on error paths only.
	teardown_http_phase >/dev/null 2>&1 || true
	"$php_bin" "$wp_cli" eval-file "$control" cleanup "$run_id" --path="$wordpress" >/dev/null 2>&1 || true
	rm -rf -- "$temp_dir"
	exit "$status"
}
trap cleanup EXIT INT TERM

"$php_bin" "$wp_cli" plugin is-active ran-booster --path="$wordpress"
"$php_bin" "$wp_cli" eval-file "$control" cleanup "$run_id" --path="$wordpress" >/dev/null
"$php_bin" "$wp_cli" eval-file "$control" seed "$run_id" --path="$wordpress"
cron_before="$("$php_bin" "$wp_cli" eval-file "$control" cron-state "$run_id" --path="$wordpress")"

"$php_bin" "$wp_cli" eval-file "$child" a "$run_id" "$ready_a" "$release_marker" "$result_a" --path="$wordpress" >"$log_a" 2>&1 &
pid_a=$!
"$php_bin" "$wp_cli" eval-file "$child" b "$run_id" "$ready_b" "$release_marker" "$result_b" --path="$wordpress" >"$log_b" 2>&1 &
pid_b=$!

both_ready='false'
for _ in {1..150}; do
	if [[ -e "$ready_a" && -e "$ready_b" ]]; then
		both_ready='true'
		break
	fi
	if ! kill -0 "$pid_a" 2>/dev/null; then
		if wait "$pid_a"; then child_status=0; else child_status=$?; fi
		pid_a=''
		cat "$log_a" >&2
		printf 'Delivery-intake child A exited before the admission barrier (status %s).\n' "$child_status" >&2
		exit 1
	fi
	if ! kill -0 "$pid_b" 2>/dev/null; then
		if wait "$pid_b"; then child_status=0; else child_status=$?; fi
		pid_b=''
		cat "$log_b" >&2
		printf 'Delivery-intake child B exited before the admission barrier (status %s).\n' "$child_status" >&2
		exit 1
	fi
	sleep 0.1
done

if [[ 'true' != "$both_ready" ]]; then
	cat "$log_a" >&2
	cat "$log_b" >&2
	echo 'Both delivery-intake children did not reach the admission barrier within fifteen seconds.' >&2
	exit 1
fi

# The PHP expression is intentionally passed literally to the selected runtime.
# shellcheck disable=SC2016
"$php_bin" -r '$path = $argv[1]; $file = fopen($path, "x"); if (false === $file) { exit(1); } fwrite($file, "release\n"); fflush($file); fclose($file);' "$release_marker"

if ! wait "$pid_a"; then
	cat "$log_a" >&2
	echo 'Delivery-intake child A failed after the race was released.' >&2
	exit 1
fi
pid_a=''
if ! wait "$pid_b"; then
	cat "$log_b" >&2
	echo 'Delivery-intake child B failed after the race was released.' >&2
	exit 1
fi
pid_b=''

test -s "$result_a"
test -s "$result_b"
"$php_bin" "$wp_cli" eval-file "$control" assert "$run_id" "$result_a" "$result_b" --path="$wordpress"

cron_after="$("$php_bin" "$wp_cli" eval-file "$control" cron-state "$run_id" --path="$wordpress")"
if [[ "$cron_before" != "$cron_after" ]]; then
	echo 'Concurrent repository intake changed the deployment worker cron state.' >&2
	exit 1
fi
"$php_bin" "$wp_cli" eval-file "$control" cleanup "$run_id" --path="$wordpress" >/dev/null

echo 'Delivery-intake race proof passed: concurrent admission converged on one immutable target set without partial rows.'

# Phase 2: Prove Push-to-Deploy end-to-end over localhost HTTP + normal WP-Cron (#2519).
http_seeded=1
IFS='|' read -r delivery_id original_siteurl original_home <<< "$(RAN_BOOSTER_WORDPRESS_PATH="$wordpress" "$php_bin" "$wp_cli" eval-file "$control" http-seed "$run_id" "$temp_dir" --path="$wordpress")"
[[ -n "$delivery_id" && -n "$original_siteurl" && -n "$original_home" ]] || { echo 'HTTP Push-to-Deploy seed state is incomplete.' >&2; exit 1; }

[[ ! -L "$mu_plugins_dir" && ! -e "$mu_plugin_target" && ! -L "$mu_plugin_target" ]] || { echo 'HTTP Push-to-Deploy intercept MU-plugin path is not exclusively owned.' >&2; exit 2; }
if [[ ! -d "$mu_plugins_dir" ]]; then mkdir "$mu_plugins_dir"; mu_plugins_created=1; fi
cp "$mu_plugin_source" "$mu_plugin_target"
mu_plugin_installed=1

stub_port="$(allocate_loopback_port)"
wp_port="$(allocate_loopback_port)"
while [[ "$wp_port" == "$stub_port" ]]; do wp_port="$(allocate_loopback_port)"; done
wp_base_url="http://127.0.0.1:${wp_port}"

urls_updated=1
"$php_bin" "$wp_cli" option update siteurl "$wp_base_url" --exec="define( 'DISABLE_WP_CRON', true );" --path="$wordpress" >/dev/null
"$php_bin" "$wp_cli" option update home "$wp_base_url" --exec="define( 'DISABLE_WP_CRON', true );" --path="$wordpress" >/dev/null
"$php_bin" "$wp_cli" eval-file "$control" http-cron-clear "$run_id" --path="$wordpress"

# Launch each multi-worker PHP server in its own process group so stop_server reaps all workers.
set -m
RAN_E2E_STUB_MANIFEST="$temp_dir/stub-manifest.json" RAN_E2E_STUB_LOG="$temp_dir/stub.jsonl" PHP_CLI_SERVER_WORKERS=2 \
	"$php_bin" -S "127.0.0.1:${stub_port}" "$root/tests/e2e/support/provider-stub-router.php" >"$temp_dir/stub-server.log" 2>&1 &
stub_pid=$!
RAN_E2E_STUB_URL="http://127.0.0.1:${stub_port}" RAN_E2E_INTERCEPT_LOG="$temp_dir/intercept.jsonl" \
RAN_E2E_MAIL_LOG="$temp_dir/mail.jsonl" RAN_E2E_HEARTBEAT_FILE="$temp_dir/heartbeat" PHP_CLI_SERVER_WORKERS=4 \
	"$php_bin" -d memory_limit=512M -d disable_functions=gethostbyname \
	-S "127.0.0.1:${wp_port}" -t "$wordpress" "$root/tests/e2e/support/wp-router.php" >"$temp_dir/wp-server.log" 2>&1 &
wp_pid=$!
set +m
wait_http_200 "http://127.0.0.1:${stub_port}/__e2e/ready" "$stub_pid" 'Provider stub HTTP server'
wait_http_200 "${wp_base_url}/wp-login.php" "$wp_pid" 'WordPress localhost HTTP server'

# Warm up WordPress and fail closed if initial core WP-Cron events do not settle to idle.
warmup_status="$(curl --silent --output /dev/null --write-out '%{http_code}' --connect-timeout 2 --max-time 10 "${wp_base_url}/")"
[[ "$warmup_status" == '200' ]] || { printf 'Warmup GET to WordPress returned HTTP %s.\n' "$warmup_status" >&2; exit 1; }
warmup_idle='false'
for _ in {1..40}; do
	if [[ "$("$php_bin" "$wp_cli" eval-file "$control" http-poll "$run_id" --path="$wordpress")" == *'|idle' ]]; then warmup_idle='true'; break; fi
	sleep 0.25
done
[[ "$warmup_idle" == 'true' ]] || { echo 'Warmup WP-Cron did not settle to idle within ten seconds.' >&2; exit 1; }

# Hold doing_cron across the signed webhook POST so shutdown _wp_cron cannot race http-assert-queued.
"$php_bin" "$wp_cli" eval-file "$control" http-cron-hold "$run_id" --path="$wordpress"
webhook_response_file="$temp_dir/webhook-response.json"
webhook_status="$(curl --silent --show-error --connect-timeout 2 --max-time 15 --output "$webhook_response_file" --write-out '%{http_code}' -X POST -H 'Content-Type: application/json' -H 'X-GitHub-Event: push' -H "X-GitHub-Delivery: ${delivery_id}" -H "X-Hub-Signature-256: $(<"$temp_dir/push-signature")" --data-binary "@$temp_dir/push-payload.json" "${wp_base_url}/?rest_route=/ran-booster/v1/webhooks/gh")"
[[ "$webhook_status" == '202' && "$(<"$webhook_response_file")" == '{"message":"Webhook accepted."}' ]] || { printf 'Signed webhook HTTP POST failed (status=%s body=%s).\n' "$webhook_status" "$(<"$webhook_response_file")" >&2; exit 1; }

RAN_BOOSTER_WORDPRESS_PATH="$wordpress" "$php_bin" "$wp_cli" eval-file "$control" http-assert-queued "$run_id" "$temp_dir" --path="$wordpress"
cron_hits_before="$(grep -cF 'POST /wp-cron.php?doing_wp_cron=' "$temp_dir/wp-server.log" 2>/dev/null || true)"

# Trigger WP-Cron through a normal WordPress HTTP GET request (never wp cron event run).
trigger_status="$(curl --silent --show-error --output /dev/null --write-out '%{http_code}' --connect-timeout 2 --max-time 15 "${wp_base_url}/")"
[[ "$trigger_status" == '200' ]] || { printf 'Normal WordPress HTTP GET trigger returned HTTP %s.\n' "$trigger_status" >&2; exit 1; }

deployed='false'
for attempt in {1..120}; do
	poll_output="$("$php_bin" "$wp_cli" eval-file "$control" http-poll "$run_id" --path="$wordpress")"
	IFS='|' read -r attempt_state attempt_outcome cron_idle <<< "$poll_output"
	if [[ "$attempt_state" == 'succeeded' && "$cron_idle" == 'idle' ]]; then deployed='true'; break; fi
	if [[ "$attempt_state" == 'failed' || "$attempt_state" == 'needs_attention' ]]; then printf 'Push-to-Deploy attempt terminated with state=%s outcome=%s.\n' "$attempt_state" "$attempt_outcome" >&2; exit 1; fi
	if [[ "$attempt_state" == 'queued' && "$cron_idle" == 'idle' && $(( attempt % 8 )) -eq 0 ]]; then curl --silent --output /dev/null --connect-timeout 2 --max-time 10 "${wp_base_url}/" || true; fi
	sleep 0.25
done
[[ "$deployed" == 'true' ]] || { printf 'Push-to-Deploy did not complete via normal WP-Cron within thirty seconds (last=%s).\n' "${poll_output:-unknown}" >&2; exit 1; }

stop_server "$wp_pid"; wp_pid=''
stop_server "$stub_pid"; stub_pid=''

cron_hits_after="$(grep -cF 'POST /wp-cron.php?doing_wp_cron=' "$temp_dir/wp-server.log" 2>/dev/null || true)"
(( cron_hits_after > cron_hits_before )) || { printf 'Normal WordPress HTTP GET did not spawn a fresh wp-cron.php loopback POST (before=%s after=%s).\n' "$cron_hits_before" "$cron_hits_after" >&2; exit 1; }

RAN_BOOSTER_WORDPRESS_PATH="$wordpress" "$php_bin" "$wp_cli" eval-file "$control" http-assert-deployed "$run_id" "$temp_dir" --path="$wordpress"
teardown_http_phase

[[ "$("$php_bin" "$wp_cli" option get siteurl --exec="define( 'DISABLE_WP_CRON', true );" --path="$wordpress")" == "$original_siteurl" && "$("$php_bin" "$wp_cli" option get home --exec="define( 'DISABLE_WP_CRON', true );" --path="$wordpress")" == "$original_home" && "$("$php_bin" "$wp_cli" eval-file "$control" cron-state "$run_id" --path="$wordpress")" == "$cron_before" ]] || { echo 'HTTP Push-to-Deploy cleanup did not restore site URLs and cron state.' >&2; exit 1; }
