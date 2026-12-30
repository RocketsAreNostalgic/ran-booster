#!/usr/bin/env bash
set -euo pipefail
unset UNZIP UNZIPOPT
# Requires a real localhost HTTP server serving the same disposable site. GitHub
# is superseded by the offline provider fixture, so no request leaves the runner.
# This is not browser/manual acceptance.
wordpress="${RAN_BOOSTER_WORDPRESS_PATH:?Set the disposable WordPress path.}"
php_bin="${PHP_BIN:?Set PHP.}"
wp_cli="${WP_CLI_BIN:?Set WP-CLI.}"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
proof="$root/tests/WordPress/portability-installed-smoke.php"
provider="$wordpress/wp-content/plugins/ran-booster-github-offline-provider"
marker="$wordpress/.ran-booster-disposable-test-site"
run_phase() { "$php_bin" "$wp_cli" eval-file "$proof" "$@" --use-include --user=admin --path="$wordpress"; }
# Install and activate the offline provider; it supersedes bundled GitHub from the next request.
install_provider() {
  [[ -f "$marker" && ! -L "$marker" && "$(<"$marker")" == 'RAN Booster disposable test site' ]] || { echo 'Exact disposable marker required.' >&2; exit 2; }
  [[ ! -L "$wordpress/wp-content/plugins" && ! -e "$provider" && ! -L "$provider" ]] || { echo 'Fresh non-symlinked provider destination required.' >&2; exit 2; }
  mkdir "$provider"
  cp -R "$root/tests/fixtures/ran-booster-github-offline-provider/." "$provider/"
  "$php_bin" "$wp_cli" plugin activate ran-booster-github-offline-provider --path="$wordpress"
}
# Ensure the exact offline provider is installed and active (supports running migrator mode standalone or after core mode).
ensure_provider() {
  [[ -f "$marker" && ! -L "$marker" && "$(<"$marker")" == 'RAN Booster disposable test site' ]] || { echo 'Exact disposable marker required.' >&2; exit 2; }
  [[ ! -L "$wordpress/wp-content/plugins" ]] || { echo 'Non-symlinked plugins directory required.' >&2; exit 2; }
  if [[ ! -e "$provider" && ! -L "$provider" ]]; then
    install_provider
    return
  fi
  if ! [[ -d "$provider" && ! -L "$provider" ]] || ! diff -qr "$root/tests/fixtures/ran-booster-github-offline-provider" "$provider"; then
    echo 'Existing offline provider destination differs from repository fixture.' >&2
    exit 2
  fi
  if ! "$php_bin" "$wp_cli" plugin is-active ran-booster-github-offline-provider --path="$wordpress"; then
    "$php_bin" "$wp_cli" plugin activate ran-booster-github-offline-provider --path="$wordpress"
  fi
}
# Explicit separate mode: installs the exact pinned published API 6 read-only Migrator release ZIP
# and verifies HTTP Review/Apply adoption while retained WP Pusher source rows remain untouched.
if [[ "${1:-core}" == migrator ]]; then
  # shellcheck source=scripts/verify-release.sh
  source "$root/scripts/verify-release.sh"
  migrator_version='0.1.0-beta.15'
  migrator_tag="v${migrator_version}"
  migrator_commit='50bf1b2cbd0b3e9295551128c33701255ef63e93'
  migrator_url="https://github.com/RocketsAreNostalgic/ran-booster-wp-pusher-migrator/releases/download/${migrator_tag}/ran-booster-wp-pusher-migrator-${migrator_version}.zip"
  migrator_sha256='7b409c634b33edc7fd9cada320cdb1aaf7142607fcb987c33511fbbfc0664dc1'
  pusher_version='3.0.18'
  pusher_sha256='245b029e3ad0758ac817be0a8af715efd03c143fc66aadb1527abdec0daa681c'
  for directory in "$wordpress" "$wordpress/wp-content" "$wordpress/wp-content/plugins"; do
    [[ -d "$directory" && ! -L "$directory" && "$(cd "$directory" && pwd -P)" == "$directory" ]] || { echo 'Exact canonical non-symlinked WordPress roots required.' >&2; exit 2; }
  done
  [[ -f "$marker" && ! -L "$marker" && "$(<"$marker")" == 'RAN Booster disposable test site' ]] || { echo 'Exact disposable marker required.' >&2; exit 2; }
  plugins_dir="$wordpress/wp-content/plugins"
  migrator_dir="$plugins_dir/ran-booster-wp-pusher-migrator"
  pusher_dir="$plugins_dir/wppusher"
  fixture_dir="$plugins_dir/ran-migrator-fixture"
  for destination in "$migrator_dir" "$pusher_dir" "$fixture_dir"; do
    [[ ! -e "$destination" && ! -L "$destination" ]] || { echo "Fresh non-symlinked destination required: $destination" >&2; exit 2; }
  done
  umask 077
  migrator_tmp="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/ran-migrator-smoke-XXXXXXXX")"
  migrator_tmp="$(cd "$migrator_tmp" && pwd -P)"
  migrator_state="$migrator_tmp/http-state.json"
  : > "$migrator_state"
  export RAN_BOOSTER_MIGRATOR_HTTP_STATE="$migrator_state"
  owned_migrator=0
  owned_pusher=0
  owned_fixture=0
  db_seeded=0
  # shellcheck disable=SC2329 # Invoked by EXIT trap below.
  cleanup_migrator() {
    local status=$?
    trap - EXIT INT TERM
    set +e
    if (( db_seeded )); then
      run_phase migrator-cleanup >/dev/null || status=1
    fi
    if (( owned_migrator )); then
      if "$php_bin" "$wp_cli" plugin is-active ran-booster-wp-pusher-migrator --path="$wordpress" 2>/dev/null; then
        "$php_bin" "$wp_cli" plugin deactivate ran-booster-wp-pusher-migrator --path="$wordpress" >/dev/null || status=1
      fi
      if [[ -d "$migrator_dir" && ! -L "$migrator_dir" ]]; then
        rm -rf -- "$migrator_dir" || status=1
      fi
    fi
    if (( owned_pusher )) && [[ -d "$pusher_dir" && ! -L "$pusher_dir" ]]; then
      rm -rf -- "$pusher_dir" || status=1
    fi
    if (( owned_fixture )) && [[ -d "$fixture_dir" && ! -L "$fixture_dir" ]]; then
      rm -rf -- "$fixture_dir" || status=1
    fi
    rm -rf -- "$migrator_tmp" || status=1
    exit "$status"
  }
  trap cleanup_migrator EXIT
  trap 'exit 130' INT
  trap 'exit 143' TERM
  migrator_archive="${RAN_MIGRATOR_ARCHIVE:-}"
  if [[ -n "$migrator_archive" ]]; then
    [[ -f "$migrator_archive" && ! -L "$migrator_archive" ]] || { echo 'Migrator archive must be a regular local file.' >&2; exit 2; }
  else
    migrator_archive="$migrator_tmp/ran-booster-wp-pusher-migrator-${migrator_version}.zip"
    curl --fail --location --silent --show-error \
      --connect-timeout 15 --max-time 120 \
      --retry 3 --retry-delay 2 --retry-all-errors \
      "$migrator_url" \
      --output "$migrator_archive"
  fi
  [[ "$(sha256_file "$migrator_archive")" == "$migrator_sha256" ]] || { echo "Immutable Migrator ${migrator_tag} (${migrator_commit}) ZIP digest mismatch." >&2; exit 2; }
  unzip -tqq "$migrator_archive"
  unzip -q "$migrator_archive" -d "$migrator_tmp/migrator"
  extracted_migrator="$migrator_tmp/migrator/ran-booster-wp-pusher-migrator"
  [[ -d "$extracted_migrator" && ! -L "$extracted_migrator" && -f "$extracted_migrator/ran-booster-wp-pusher-migrator.php" ]] || { echo 'Extracted Migrator plugin root unavailable.' >&2; exit 2; }
  extracted_version="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' "$extracted_migrator/ran-booster-wp-pusher-migrator.php")"
  [[ "$extracted_version" == "$migrator_version" ]] || { echo "Migrator archive header version mismatch (expected ${migrator_version})." >&2; exit 2; }
  run_phase migrator-preflight
  if [[ -n "${RAN_MIGRATOR_WP_PUSHER_ARCHIVE:-}" ]]; then
    pusher_archive="$RAN_MIGRATOR_WP_PUSHER_ARCHIVE"
    [[ -f "$pusher_archive" && ! -L "$pusher_archive" ]] || { echo 'WP Pusher archive must be a regular local file.' >&2; exit 2; }
    [[ "$(sha256_file "$pusher_archive")" == "$pusher_sha256" ]] || { echo 'WP Pusher archive differs from verified official 3.0.18 fixture.' >&2; exit 2; }
    unzip -tqq "$pusher_archive"
    unzip -q "$pusher_archive" -d "$migrator_tmp/pusher"
    extracted_pusher="$migrator_tmp/pusher/wppusher"
    extracted_pusher_version="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' "$extracted_pusher/wppusher.php")"
    [[ "$extracted_pusher_version" == "$pusher_version" ]] || { echo 'WP Pusher archive header version mismatch.' >&2; exit 2; }
    mkdir -m 0755 "$pusher_dir"
    owned_pusher=1
    cp -R "$extracted_pusher/." "$pusher_dir/"
    diff -qr "$extracted_pusher" "$pusher_dir"
  else
    # WP Pusher stays strictly inactive and never executes; Migrator reads only its plugin header and package table.
    mkdir -m 0755 "$pusher_dir"
    owned_pusher=1
    printf '%s\n' '<?php' '/*' ' * Plugin Name: WP Pusher' " * Version: ${pusher_version}" ' */' "defined( 'ABSPATH' ) || exit;" > "$pusher_dir/wppusher.php"
    chmod 0644 "$pusher_dir/wppusher.php"
  fi
  ! "$php_bin" "$wp_cli" plugin is-active wppusher --path="$wordpress" || { echo 'WP Pusher must remain inactive.' >&2; exit 2; }
  mkdir -m 0755 "$migrator_dir"
  owned_migrator=1
  cp -R "$extracted_migrator/." "$migrator_dir/"
  diff -qr "$extracted_migrator" "$migrator_dir"
  [[ -z "$(find "$migrator_dir" "$pusher_dir" -type l -print -quit)" ]] || { echo 'Installed Migrator or WP Pusher fixture contains a symlink.' >&2; exit 2; }
  "$php_bin" "$wp_cli" plugin activate ran-booster-wp-pusher-migrator --path="$wordpress"
  [[ "$("$php_bin" "$wp_cli" plugin get ran-booster-wp-pusher-migrator --field=version --path="$wordpress")" == "$migrator_version" ]] || { echo 'Installed Migrator version mismatch.' >&2; exit 2; }
  mkdir -m 0755 "$fixture_dir"
  owned_fixture=1
  printf '%s\n' '<?php' '/* Plugin Name: Migrator fixture' 'Version: 1.0.0' '*/' > "$fixture_dir/plugin.php"
  chmod 0644 "$fixture_dir/plugin.php"
  ensure_provider
  db_seeded=1
  run_phase migrator-seed
  run_phase migrator-review
  run_phase reset-counters
  run_phase migrator-apply
  run_phase migrator-complete
  run_phase migrator-cleanup
  db_seeded=0
  echo 'Installed Migrator real HTTP Disabled adoption and API 6 read-only preservation passed.'
  exit 0
fi
[[ "${1:-core}" == core ]] || { echo 'Expected core or migrator proof mode.' >&2; exit 2; }
install_provider
# Fixture::guard validates exact marker, ABSPATH, content/plugins roots and URL
# before creating this one previously absent inactive fixture target.
run_phase setup
umask 077
consumer_archive="$(mktemp /tmp/ran-consumer-XXXXXXXX.zip)"
export RAN_BOOSTER_CONSUMER_ARCHIVE="$consumer_archive"
trap 'rm -f -- "$consumer_archive"' EXIT
mkdir -m 0755 "$wordpress/wp-content/plugins/portability-consumer-proof"
printf '%s\n' '<?php' '/* Plugin Name: Portability consumer proof' 'Version: 1.0.0' '*/' > "$wordpress/wp-content/plugins/portability-consumer-proof/plugin.php"
chmod 0644 "$wordpress/wp-content/plugins/portability-consumer-proof/plugin.php"
run_phase seed-credential
run_phase api-review
run_phase dashboard-review
run_phase reset-counters
run_phase api-adopt
run_phase adoption-readback
# A distinct target keeps successful HTTP adoption independent of API adoption.
run_phase dashboard-success-setup
dashboard_archive="$(mktemp /tmp/ran-dashboard-XXXXXXXX.zip)"
export RAN_BOOSTER_CONSUMER_ARCHIVE="$dashboard_archive"
trap 'rm -f -- "$consumer_archive" "$dashboard_archive"' EXIT
mkdir -m 0755 "$wordpress/wp-content/plugins/portability-dashboard-proof"
printf '%s\n' '<?php' '/* Plugin Name: Portability dashboard proof' 'Version: 1.0.0' '*/' > "$wordpress/wp-content/plugins/portability-dashboard-proof/plugin.php"
chmod 0644 "$wordpress/wp-content/plugins/portability-dashboard-proof/plugin.php"
run_phase dashboard-success-review
run_phase reset-counters
run_phase dashboard-success-no-consent
run_phase reset-counters
run_phase dashboard-success-apply
run_phase dashboard-success-readback
echo 'Installed public API and HTTP dashboard consent and Disabled adoption proofs passed.'
echo 'Migrator controller, Bitbucket and browser acceptance are separate proofs.'
