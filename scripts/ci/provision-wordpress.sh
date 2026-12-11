#!/usr/bin/env bash

# Provision a fresh disposable WordPress site against a running MySQL or MariaDB
# database, optionally installing and activating a verified RAN Booster ZIP.
#
# Shared by .github/actions/provision-wordpress/action.yml and local Playwright
# E2E runs. All inputs are read from RAN_PROVISION_* environment variables with
# strict validation and safe quoting.

set -euo pipefail

fail() {
	printf 'provision-wordpress: %s\n' "$*" >&2
	exit 1
}

require_bool() {
	local name=$1
	local value=$2
	if [[ "$value" != 'true' && "$value" != 'false' ]]; then
		fail "${name} must be 'true' or 'false' (got '${value}')."
	fi
}

php_bin=${PHP_BIN:-php}
wp_cli_bin=${WP_CLI_BIN:-wp}
wp_cli_memory_limit=${RAN_PROVISION_WP_CLI_MEMORY_LIMIT:-512M}

wp_version=${RAN_PROVISION_WP_VERSION:-7.2}
php_version=${RAN_PROVISION_PHP_VERSION:-}
wp_path=${RAN_PROVISION_WP_PATH:-build/wordpress}

db_name=${RAN_PROVISION_DB_NAME:-wordpress_test}
db_user=${RAN_PROVISION_DB_USER:-root}
db_pass=${RAN_PROVISION_DB_PASS-root}
db_host=${RAN_PROVISION_DB_HOST:-127.0.0.1:3306}

site_url=${RAN_PROVISION_SITE_URL:-http://localhost}
site_title=${RAN_PROVISION_SITE_TITLE:-RAN Booster CI}
admin_user=${RAN_PROVISION_ADMIN_USER:-admin}
admin_password=${RAN_PROVISION_ADMIN_PASSWORD:-admin}
admin_email=${RAN_PROVISION_ADMIN_EMAIL:-admin@example.com}

plugin_zip=${RAN_PROVISION_PLUGIN_ZIP:-}
activate_plugin=${RAN_PROVISION_ACTIVATE_PLUGIN:-true}
plugin_slug=${RAN_PROVISION_PLUGIN_SLUG:-ran-booster}
disable_wp_cron=${RAN_PROVISION_DISABLE_WP_CRON:-false}
mark_disposable=${RAN_PROVISION_MARK_DISPOSABLE:-false}
mu_plugin_files=${RAN_PROVISION_MU_PLUGIN_FILES:-}

[[ "$wp_version" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] \
	|| fail "Invalid WordPress version: ${wp_version}"
if [[ -n "$php_version" ]]; then
	[[ "$php_version" =~ ^[0-9]+\.[0-9]+$ ]] \
		|| fail "Invalid expected PHP version: ${php_version}"
fi
[[ "$wp_cli_memory_limit" =~ ^(-1|[0-9]+[KMG]?)$ ]] \
	|| fail "Invalid WP-CLI memory limit: ${wp_cli_memory_limit}"
[[ -n "$wp_path" ]] || fail 'RAN_PROVISION_WP_PATH must not be empty.'
[[ "$wp_path" != -* ]] || fail 'RAN_PROVISION_WP_PATH must not start with a hyphen.'
[[ -n "$db_name" && -n "$db_user" && -n "$db_host" ]] \
	|| fail 'Database connection parameters (db-name, db-user, db-host) are required.'
[[ "$site_url" =~ ^https?://[^[:space:]]+$ ]] \
	|| fail "Invalid site URL: ${site_url}"

require_bool 'RAN_PROVISION_ACTIVATE_PLUGIN' "$activate_plugin"
require_bool 'RAN_PROVISION_DISABLE_WP_CRON' "$disable_wp_cron"
require_bool 'RAN_PROVISION_MARK_DISPOSABLE' "$mark_disposable"

php_path=$(command -v "$php_bin" 2>/dev/null) || fail "PHP binary not found: ${php_bin}"
wp_cli_path=$(command -v "$wp_cli_bin" 2>/dev/null) || fail "WP-CLI binary not found: ${wp_cli_bin}"

if [[ -n "$php_version" ]]; then
	actual_php=$("$php_path" -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')
	[[ "$actual_php" == "$php_version" ]] \
		|| fail "Expected PHP ${php_version}, found ${actual_php} (${php_path})."
fi

if [[ -L "$wp_path" ]]; then
	fail "Refusing to provision into symlinked target: ${wp_path}"
fi

mkdir -p "$wp_path"
wp_abs=$(cd "$wp_path" && pwd -P)

run_wp() {
	"$php_path" -d "memory_limit=${wp_cli_memory_limit}" "$wp_cli_path" "$@" --path="$wp_abs"
}

run_wp core download --version="$wp_version"
installed_wp_version=$(run_wp core version)
[[ "$installed_wp_version" == "$wp_version" ]] \
	|| fail "Expected WordPress ${wp_version}, installed ${installed_wp_version}."

run_wp config create \
	--dbname="$db_name" \
	--dbuser="$db_user" \
	--dbpass="$db_pass" \
	--dbhost="$db_host" \
	--skip-check

if [[ "$disable_wp_cron" == 'true' ]]; then
	run_wp config set DISABLE_WP_CRON true --raw
fi

run_wp core install \
	--url="$site_url" \
	--title="$site_title" \
	--admin_user="$admin_user" \
	--admin_password="$admin_password" \
	--admin_email="$admin_email" \
	--skip-email

if [[ -n "$mu_plugin_files" ]]; then
	mu_dir="$wp_abs/wp-content/mu-plugins"
	mkdir -p "$mu_dir"
	IFS=':' read -r -a mu_sources <<< "$mu_plugin_files"
	for mu_source in "${mu_sources[@]}"; do
		[[ -n "$mu_source" ]] || continue
		[[ -f "$mu_source" ]] || fail "MU-plugin file not found: ${mu_source}"
		cp "$mu_source" "$mu_dir/$(basename "$mu_source")"
	done
fi

if [[ -n "$plugin_zip" ]]; then
	[[ -f "$plugin_zip" ]] || fail "Plugin archive not found: ${plugin_zip}"
	command -v unzip >/dev/null 2>&1 || fail 'unzip is required to verify plugin archives.'
	unzip -tqq "$plugin_zip" || fail "Plugin archive failed integrity check: ${plugin_zip}"
	if [[ "$activate_plugin" == 'true' ]]; then
		run_wp plugin install "$plugin_zip" --activate
		run_wp plugin is-active "$plugin_slug"
	else
		run_wp plugin install "$plugin_zip"
	fi
fi

if [[ "$mark_disposable" == 'true' ]]; then
	[[ ! -L "$wp_abs" ]] || fail "Disposable WordPress root must not be a symlink: ${wp_abs}"
	# shellcheck disable=SC2016 # PHP code is intentionally passed literally to WP-CLI.
	RAN_PROVISION_EXPECTED_SITE="$wp_abs" RAN_PROVISION_EXPECTED_URL="$site_url" run_wp eval '
		$site = getenv( "RAN_PROVISION_EXPECTED_SITE" );
		$expected_url = rtrim( (string) getenv( "RAN_PROVISION_EXPECTED_URL" ), "/" );
		if ( ! is_string( $site ) || "" === $site
			|| realpath( ABSPATH ) !== $site
			|| is_link( WP_CONTENT_DIR )
			|| is_link( WP_PLUGIN_DIR )
			|| realpath( WP_CONTENT_DIR ) !== $site . "/wp-content"
			|| realpath( WP_PLUGIN_DIR ) !== $site . "/wp-content/plugins"
			|| rtrim( (string) get_option( "siteurl" ), "/" ) !== $expected_url ) {
			throw new RuntimeException( "The disposable site boundaries do not match." );
		}
	'
	marker="$wp_abs/.ran-booster-disposable-test-site"
	[[ ! -L "$marker" ]] || fail "Disposable site marker must not be a symlink: ${marker}"
	printf '%s\n' 'RAN Booster disposable test site' > "$marker"
fi
