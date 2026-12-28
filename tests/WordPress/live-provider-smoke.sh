#!/usr/bin/env bash

set -euo pipefail

wordpress="${RAN_BOOSTER_WORDPRESS_PATH:-}"
wp_cli="${WP_CLI_BIN:-wp}"
php_bin="${PHP_BIN:-php}"

if [[ "${RAN_BOOSTER_LIVE_PROVIDER_SMOKE_DISPOSABLE:-}" != '1' ]]; then
	echo 'Set RAN_BOOSTER_LIVE_PROVIDER_SMOKE_DISPOSABLE=1 only for an isolated disposable WordPress installation.' >&2
	exit 2
fi
if [[ -z "$wordpress" || ! -f "$wordpress/wp-load.php" ]]; then
	echo 'Set RAN_BOOSTER_WORDPRESS_PATH to a disposable WordPress installation.' >&2
	exit 2
fi
if [[ "${RAN_BOOSTER_LIVE_PROVIDER_TEST_URL:-}" != 'http://localhost' ]]; then
	echo 'The live provider smoke requires the exact disposable CI site URL (http://localhost).' >&2
	exit 2
fi
for required_var in RAN_BOOSTER_LIVE_PROVIDER RAN_BOOSTER_LIVE_REPOSITORY RAN_BOOSTER_LIVE_BRANCH RAN_BOOSTER_LIVE_EXPECTED_PLUGIN RAN_BOOSTER_LIVE_RELEASE_CHANNEL; do
	if [[ -z "${!required_var:-}" ]]; then
		echo "Set $required_var before running the live provider smoke." >&2
		exit 2
	fi
done
if ! command -v "$wp_cli" >/dev/null 2>&1 || ! command -v "$php_bin" >/dev/null 2>&1; then
	echo 'WP-CLI and PHP are required for the live provider smoke.' >&2
	exit 2
fi

wp_cli="$(command -v "$wp_cli")"
wordpress="$(cd "$wordpress" && pwd -P)"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
proof="$root/tests/WordPress/live-provider-smoke.php"
marker="$wordpress/.ran-booster-disposable-test-site"

if [[ -L "$wordpress" || -L "$wordpress/wp-content" || -L "$wordpress/wp-content/plugins" || -L "$wordpress/wp-content/themes" || -L "$wordpress/wp-content/plugins/ran-booster" ]]; then
	echo 'The live provider smoke refuses symlinked WordPress or plugin roots.' >&2
	exit 2
fi
if [[ -L "$marker" || ! -f "$marker" ]] || [[ "$(<"$marker")" != 'RAN Booster disposable test site' ]]; then
	echo "The live provider smoke requires $marker with the expected disposable-site marker." >&2
	exit 2
fi
if ! "$php_bin" -r 'exit( PHP_VERSION_ID >= 80400 ? 0 : 1 );'; then
	echo 'The live provider smoke requires PHP 8.4 or newer to satisfy example fixture headers.' >&2
	exit 2
fi
wp_version="$("$php_bin" "$wp_cli" core version --path="$wordpress")" || exit 2
# $argv is evaluated by PHP, not bash.
# shellcheck disable=SC2016
if ! "$php_bin" -r 'exit( version_compare( $argv[1], "7.0", ">=" ) ? 0 : 1 );' "$wp_version"; then
	echo "The live provider smoke requires WordPress 7.0 or newer (found $wp_version)." >&2
	exit 2
fi
if [[ "$("$php_bin" "$wp_cli" option get siteurl --path="$wordpress")" != "$RAN_BOOSTER_LIVE_PROVIDER_TEST_URL" ]]; then
	echo 'The live provider smoke is pointed at an unexpected site URL.' >&2
	exit 2
fi
if ! "$php_bin" "$wp_cli" plugin is-active ran-booster --path="$wordpress"; then
	echo 'The live provider smoke requires an active installed ran-booster release archive.' >&2
	exit 2
fi

cleanup() {
	RAN_BOOSTER_LIVE_PHASE=cleanup "$php_bin" "$wp_cli" eval-file "$proof" --use-include --user=admin --path="$wordpress" >/dev/null 2>&1 || true
}
trap cleanup EXIT

# Check GitHub's free /rate_limit endpoint up front so shared runner IP exhaustion is never misread as provider drift.
if [[ "$RAN_BOOSTER_LIVE_PROVIDER" == 'gh' ]] && command -v curl >/dev/null 2>&1; then
	if rate_json="$(curl -fsS --max-time 15 --proto '=https' --tlsv1.2 -H 'Accept: application/vnd.github+json' -H 'User-Agent: ran-booster-live-smoke' 'https://api.github.com/rate_limit' 2>/dev/null)"; then
		# $argv is evaluated by PHP, not bash.
		# shellcheck disable=SC2016
		"$php_bin" -r '
			$data = json_decode( $argv[1], true );
			$core = is_array( $data["resources"]["core"] ?? null ) ? $data["resources"]["core"] : null;
			if ( null === $core ) {
				exit( 0 );
			}
			$remaining = (int) ( $core["remaining"] ?? -1 );
			$limit     = (int) ( $core["limit"] ?? 0 );
			$reset     = (int) ( $core["reset"] ?? 0 );
			$reset_utc = $reset > 0 ? gmdate( "Y-m-d H:i:s\Z", $reset ) : "unknown";
			fwrite( STDOUT, sprintf( "GitHub anonymous core quota: %d/%d (resets %s)\n", $remaining, $limit, $reset_utc ) );
			if ( $remaining >= 0 && $remaining < 45 ) {
				fwrite( STDERR, sprintf( "Live provider smoke aborted: GitHub anonymous rate limit exhausted (%d/%d remaining, need >=45; resets %s) — runner IP rate limit, not a provider regression.\n", $remaining, $limit, $reset_utc ) );
				exit( 1 );
			}
		' "$rate_json"
	fi
fi

# Live network black-box proof: NO pinned DNS and NO HTTP mocking.
# Pass --use-include so WP-CLI uses include instead of eval('?>' . ...), keeping declare(strict_types=1) valid on PHP 8.3/8.4.
# Request 1 proves live branch install + branch update, then live release list + inspect + prospective install.
RAN_BOOSTER_LIVE_PHASE=install "$php_bin" "$wp_cli" eval-file "$proof" --use-include --exec="define( 'WP_DEBUG_LOG', true );" --user=admin --path="$wordpress"

# Request 2 crosses a fresh after_setup_theme lifecycle to prove live native WordPress release discovery and update.
RAN_BOOSTER_LIVE_PHASE=native-update "$php_bin" "$wp_cli" eval-file "$proof" --use-include --exec="define( 'WP_DEBUG_LOG', true );" --user=admin --path="$wordpress"

# Request 3 verifies Request 2's shutdown check recorded release_updated in Activity before removing the fixture.
RAN_BOOSTER_LIVE_PHASE=verify-cleanup "$php_bin" "$wp_cli" eval-file "$proof" --use-include --exec="define( 'WP_DEBUG_LOG', true );" --user=admin --path="$wordpress"

trap - EXIT
