#!/usr/bin/env bash

set -euo pipefail

wordpress="${RAN_BOOSTER_WORDPRESS_PATH:-}"
wp_cli="${WP_CLI_BIN:-wp}"
php_bin="${PHP_BIN:-php}"

if [[ "${RAN_BOOSTER_RELEASE_CAPABILITY_TEST_DISPOSABLE:-}" != '1' ]]; then
	echo 'Set RAN_BOOSTER_RELEASE_CAPABILITY_TEST_DISPOSABLE=1 only for an isolated disposable WordPress installation.' >&2
	exit 2
fi
if [[ -z "$wordpress" || ! -f "$wordpress/wp-load.php" ]]; then
	echo 'Set RAN_BOOSTER_WORDPRESS_PATH to a disposable WordPress installation.' >&2
	exit 2
fi
if [[ "${RAN_BOOSTER_RELEASE_CAPABILITY_TEST_URL:-}" != 'http://localhost' ]]; then
	echo 'The installed release-capability proof requires the exact CI site URL.' >&2
	exit 2
fi
if [[ -z "${RUNNER_TEMP:-}" || ! -d "$RUNNER_TEMP" ]]; then
	echo 'The installed release-capability proof requires CI RUNNER_TEMP.' >&2
	exit 2
fi
if ! command -v "$wp_cli" >/dev/null 2>&1 || ! command -v "$php_bin" >/dev/null 2>&1 || ! command -v zip >/dev/null 2>&1; then
	echo 'WP-CLI, PHP, and zip are required for the installed release-capability proof.' >&2
	exit 2
fi

wp_cli="$(command -v "$wp_cli")"
wordpress="$(cd "$wordpress" && pwd -P)"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
proof="$root/tests/WordPress/release-capability-installed-smoke.php"
native_seed="$root/tests/WordPress/native-lifecycle-installed-seed.php"
native_proof="$root/tests/WordPress/native-lifecycle-installed-smoke.php"
public_release_proof="$root/tests/WordPress/public-release-installed-smoke.php"
self_update_proof="$root/tests/WordPress/core-self-update-installed-smoke.php"
# These proofs fake every provider response, so they must not depend on real DNS either (#2242).
pinned_dns=(-d disable_functions=gethostbyname -d "auto_prepend_file=$root/tests/Support/pinned-provider-dns.php")
fixture_source="$root/tests/fixtures/ran-booster-release-capability-provider"
fixture_target="$wordpress/wp-content/plugins/ran-booster-release-capability-provider"
plugin_target="$wordpress/wp-content/plugins/ran-booster-p2-fixture-plugin"
theme_target="$wordpress/wp-content/themes/ran-booster-p2-fixture-theme"
marker="$wordpress/.ran-booster-disposable-test-site"

if [[ -L "$wordpress" || -L "$wordpress/wp-content" || -L "$wordpress/wp-content/plugins" || -L "$wordpress/wp-content/themes" ]]; then
	echo 'The installed release-capability proof refuses symlinked WordPress roots.' >&2
	exit 2
fi
if [[ -L "$marker" || ! -f "$marker" ]] || [[ "$(<"$marker")" != 'RAN Booster disposable test site' ]]; then
	echo "The installed release-capability proof requires $marker with the expected disposable-site marker." >&2
	exit 2
fi
if [[ -e "$fixture_target" || -L "$fixture_target" || -e "$plugin_target" || -L "$plugin_target" || -e "$theme_target" || -L "$theme_target" ]]; then
	echo 'A disposable release-capability fixture target already exists.' >&2
	exit 2
fi
expected_php="${RAN_BOOSTER_TEST_PHP_VERSION-8.3}"
if [[ ! "$expected_php" =~ ^[0-9]+\.[0-9]+$ ]] || ! actual_php="$("$php_bin" -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')" || [[ "$actual_php" != "$expected_php" ]]; then
	echo "The installed release-capability proof requires PHP $expected_php (major.minor)." >&2
	exit 2
fi
expected_wordpress="${RAN_BOOSTER_TEST_WORDPRESS_VERSION-}"
version="$("$php_bin" "$wp_cli" core version --path="$wordpress")" || exit 2
if [[ ${RAN_BOOSTER_TEST_WORDPRESS_VERSION+x} ]]; then
	if [[ ! "$expected_wordpress" =~ ^[0-9]+\.[0-9]+(\.[0-9]+)?$ ]] || [[ "$version" != "$expected_wordpress" ]]; then
		echo "The installed release-capability proof requires WordPress $expected_wordpress (exact version)." >&2
		exit 2
	fi
else
	case "$version" in
		7.0|7.0.*) ;;
		*)
			echo 'The installed release-capability proof requires WordPress 7.0.x.' >&2
			exit 2
			;;
	esac
fi
if [[ "$("$php_bin" "$wp_cli" option get siteurl --path="$wordpress")" != "$RAN_BOOSTER_RELEASE_CAPABILITY_TEST_URL" ]]; then
	echo 'The installed release-capability proof is pointed at an unexpected site URL.' >&2
	exit 2
fi

archive_root="$(mktemp -d "$RUNNER_TEMP/ran-booster-release-capability.XXXXXX")"
probe_source=''
probe_target=''
self_update_secrets_configured=0
cleanup() {
	if [[ -n "${probe_target:-}" && -n "${probe_source:-}" && -f "$probe_target" && ! -L "$probe_target" ]] && cmp -s "$probe_source" "$probe_target"; then rm -- "$probe_target"; fi
	if [[ -f "$archive_root/ran-booster-candidate.zip" && ! -f "$wordpress/wp-content/plugins/ran-booster/ran-booster.php" ]]; then
		unzip -oq "$archive_root/ran-booster-candidate.zip" -d "$wordpress/wp-content/plugins" || true
	fi
	if [[ "$self_update_secrets_configured" == '1' ]]; then
		RAN_BOOSTER_SELF_UPDATE_PROOF_PHASE=cleanup "$php_bin" "$wp_cli" eval-file "$self_update_proof" --use-include --user=admin --path="$wordpress" || echo "Core self-update fixture cleanup failed." >&2
		"$php_bin" "$wp_cli" config delete RAN_BOOSTER_ENCRYPTED_SECRETS_DIR --path="$wordpress" >/dev/null 2>&1 || true
	fi
	"$php_bin" "$wp_cli" eval-file "$root/tests/WordPress/native-lifecycle-installed-cleanup.php" --user=admin --path="$wordpress" || echo "Native fixture cleanup failed; ownership manifest retained." >&2
	"$php_bin" "$wp_cli" option delete ran_booster_p2_plugin_archive ran_booster_p2_theme_archive ran_booster_p2_last_artifact --path="$wordpress" >/dev/null 2>&1 || true
	if [[ -d "$fixture_target" && ! -L "$fixture_target" ]]; then
		"$php_bin" "$wp_cli" plugin deactivate ran-booster-release-capability-provider --path="$wordpress" >/dev/null 2>&1 || true
		"$php_bin" "$wp_cli" plugin delete ran-booster-release-capability-provider --path="$wordpress" >/dev/null 2>&1 || true
	fi
	rm -rf -- "$archive_root"
}
trap cleanup EXIT

mkdir -p "$archive_root/plugin/ran-booster-p2-fixture-plugin" "$archive_root/theme/ran-booster-p2-fixture-theme"
cp -R "$fixture_source" "$fixture_target"

printf '%s\n' '<?php' '/**' ' * Plugin Name: RAN Booster P2 Fixture Plugin' ' * Version: 2.0.0' ' * Update URI: https://p2.invalid/fixtures/plugin' ' */' > "$archive_root/plugin/ran-booster-p2-fixture-plugin/ran-booster-p2-fixture-plugin.php"
printf '%s\n' '/*' 'Theme Name: RAN Booster P2 Fixture Theme' 'Version: 2.0.0' 'Update URI: https://p2.invalid/fixtures/theme' '*/' > "$archive_root/theme/ran-booster-p2-fixture-theme/style.css"
printf '%s\n' '<?php' '// Silence is golden.' > "$archive_root/theme/ran-booster-p2-fixture-theme/index.php"
( cd "$archive_root/plugin" && zip -qr "$archive_root/plugin.zip" ran-booster-p2-fixture-plugin )
( cd "$archive_root/theme" && zip -qr "$archive_root/theme.zip" ran-booster-p2-fixture-theme )

"$php_bin" "$wp_cli" plugin activate ran-booster-release-capability-provider --path="$wordpress"
"$php_bin" "$wp_cli" option add ran_booster_p2_plugin_archive "$archive_root/plugin.zip" --autoload=no --path="$wordpress"
"$php_bin" "$wp_cli" option add ran_booster_p2_theme_archive "$archive_root/theme.zip" --autoload=no --path="$wordpress"

export RAN_BOOSTER_RELEASE_CAPABILITY_ARCHIVE_ROOT="$archive_root"
"$php_bin" "${pinned_dns[@]}" "$wp_cli" eval-file "$proof" --user=admin --path="$wordpress"
# Booster's debug log prints only bounded codes, so a failed inspection names its reason in the CI output.
"$php_bin" "${pinned_dns[@]}" "$wp_cli" eval-file "$public_release_proof" --exec="define( 'WP_DEBUG_LOG', true );" --user=admin --path="$wordpress"

probe_source="$root/tests/WordPress/native-lifecycle-bootstrap-probe.php"
probe_target="$wordpress/wp-content/mu-plugins/ran-booster-c4-bootstrap-probe.php"
if [[ -L "$wordpress/wp-content/mu-plugins" || -e "$probe_target" || -L "$probe_target" ]]; then
    echo 'Bootstrap probe target is not exclusively owned.' >&2
    exit 1
fi
mkdir -p "$wordpress/wp-content/mu-plugins"
cp "$probe_source" "$probe_target"
# Opt-in per-request query log for #1091; normal runs leave it off.
query_log=''
if [[ "${RAN_BOOSTER_NATIVE_LIFECYCLE_QUERY_LOG:-}" == '1' ]]; then
	query_log="$RUNNER_TEMP/ran-booster-native-query-log"
	if [[ -e "$query_log" || -L "$query_log" ]]; then
		echo 'The native lifecycle query log directory is not exclusively owned.' >&2
		exit 1
	fi
	mkdir "$query_log"
fi

for scale in 1 5 10 20; do
	export RAN_BOOSTER_NATIVE_LIFECYCLE_SCALE="$scale"
	"$php_bin" "$wp_cli" eval-file "$native_seed" --user=admin --path="$wordpress"
	for (( target_index=1; target_index<=scale; ++target_index )); do
		export RAN_BOOSTER_NATIVE_LIFECYCLE_INDEX="$target_index"
		"$php_bin" "${pinned_dns[@]}" "$wp_cli" eval-file "$native_proof" --user=admin --path="$wordpress"
	done
	"$php_bin" "$wp_cli" eval-file "$root/tests/WordPress/native-lifecycle-installed-verify.php" --user=admin --path="$wordpress"
	"$php_bin" "$wp_cli" eval-file "$root/tests/WordPress/native-lifecycle-installed-cleanup.php" --user=admin --path="$wordpress"
done

cmp "$probe_source" "$probe_target"
rm -- "$probe_target"
if [[ -n "$query_log" ]]; then
	"$php_bin" "$root/tests/WordPress/native-lifecycle-query-summary.php" "$query_log"
fi

if [[ -e "$plugin_target" || -L "$plugin_target" || -e "$theme_target" || -L "$theme_target" ]]; then
	echo 'The installed release-capability proof left a package fixture behind.' >&2
	exit 1
fi

# Prove Booster Core self-update in place (older verified release -> exact candidate ZIP)
# and verify post-upgrade survival + follow-up update in a fresh PHP process (#2517).
if "$php_bin" "$wp_cli" config has RAN_BOOSTER_ENCRYPTED_SECRETS_DIR --path="$wordpress" >/dev/null 2>&1; then
	echo 'Core self-update proof refuses to overwrite an existing RAN_BOOSTER_ENCRYPTED_SECRETS_DIR constant.' >&2
	exit 2
fi
if [[ -L "$wordpress/wp-content/plugins/ran-booster" || ! -f "$wordpress/wp-content/plugins/ran-booster/ran-booster.php" ]]; then
	echo 'Core self-update proof requires an installed non-symlinked Booster directory.' >&2
	exit 2
fi
( cd "$wordpress/wp-content/plugins" && unset ZIP ZIPOPT && zip -qr "$archive_root/ran-booster-candidate.zip" ran-booster )
mkdir -m 0700 "$archive_root/self-update-secrets"
self_update_secrets_dir="$(cd "$archive_root/self-update-secrets" && pwd -P)"
"$php_bin" "$wp_cli" config set RAN_BOOSTER_ENCRYPTED_SECRETS_DIR "$self_update_secrets_dir" --type=constant --path="$wordpress" >/dev/null
self_update_secrets_configured=1

RAN_BOOSTER_SELF_UPDATE_PROOF_PHASE=prepare "$php_bin" "$wp_cli" eval-file "$self_update_proof" --use-include --user=admin --path="$wordpress"
RAN_BOOSTER_SELF_UPDATE_PROOF_PHASE=upgrade "$php_bin" "${pinned_dns[@]}" "$wp_cli" eval-file "$self_update_proof" --use-include --user=admin --path="$wordpress"
RAN_BOOSTER_SELF_UPDATE_PROOF_PHASE=verify "$php_bin" "${pinned_dns[@]}" "$wp_cli" eval-file "$self_update_proof" --use-include --user=admin --path="$wordpress"
RAN_BOOSTER_SELF_UPDATE_PROOF_PHASE=cleanup "$php_bin" "$wp_cli" eval-file "$self_update_proof" --use-include --user=admin --path="$wordpress"
"$php_bin" "$wp_cli" config delete RAN_BOOSTER_ENCRYPTED_SECRETS_DIR --path="$wordpress" >/dev/null
self_update_secrets_configured=0

"$php_bin" "$wp_cli" option delete ran_booster_p2_plugin_archive ran_booster_p2_theme_archive --path="$wordpress"
"$php_bin" "$wp_cli" plugin deactivate ran-booster-release-capability-provider --path="$wordpress"
"$php_bin" "$wp_cli" plugin delete ran-booster-release-capability-provider --path="$wordpress"
rm -rf -- "$archive_root"
trap - EXIT

if [[ -e "$fixture_target" || -L "$fixture_target" || -e "$archive_root" || -L "$archive_root" ]]; then
	echo 'The installed release-capability proof did not restore its fixture state.' >&2
	exit 1
fi
