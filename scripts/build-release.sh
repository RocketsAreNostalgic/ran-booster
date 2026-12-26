#!/usr/bin/env bash

# Build a deterministic, runtime-only RAN Booster release archive.
#
# Core files come from an immutable Git commit. Runtime dependencies come from a
# clean production Composer install using that commit's composer.json and lock,
# constrained by the commit's runtime-packaging-policy.json.
# ZIP entries are store-only, sorted, timestamp-normalized, and stripped of
# platform-specific metadata.
#
# Usage: build-release.sh [ref] [expected-version]
# Defaults: ref=HEAD; expected-version=the plugin Version at ref.

set -euo pipefail

# ZIP stores timezone-naive DOS timestamps, so fix the build zone for reproducibility.
export TZ=UTC

fail() {
	printf 'build-release: %s\n' "$*" >&2
	exit 1
}

script_dir=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
repo_root=$(git -C "$script_dir" rev-parse --show-toplevel 2>/dev/null) \
	|| fail 'run this script from a Git checkout.'
cd "$repo_root"

# shellcheck source=scripts/verify-release.sh
source "$script_dir/verify-release.sh"

for command_name in composer git php tar unzip zip zipinfo; do
	command -v "$command_name" >/dev/null 2>&1 \
		|| fail "$command_name is required."
done

ref=${1:-HEAD}
[[ "$ref" != -* ]] || fail 'release ref must not begin with a hyphen.'
commit=$(git rev-parse --verify "${ref}^{commit}" 2>/dev/null) \
	|| fail "release ref does not identify a commit: $ref"

load_release_manifest
load_release_metadata

for required_source in composer.json composer.lock .release-please-manifest.json runtime-packaging-policy.json; do
	git cat-file -e "$commit:$required_source" 2>/dev/null \
		|| fail "release ref is missing $required_source."
done

expected_version=${2:-$plugin_version}
[[ "$expected_version" == "$plugin_version" ]] \
	|| fail "expected version ($expected_version) does not match release ref ($plugin_version)."

build_dir="$repo_root/build"
mkdir -p "$build_dir"
tmp_dir=$(mktemp -d "$build_dir/.release-build.XXXXXX") \
	|| fail 'could not create a temporary build directory.'
trap 'rm -rf "$tmp_dir"' EXIT HUP INT TERM

composer_dir="$tmp_dir/composer"
composer_home="$tmp_dir/composer-home"
stage_dir="$tmp_dir/stage"
stage_root="$stage_dir/ran-booster"
policy_file="$composer_dir/runtime-packaging-policy.json"
packaging_records="$tmp_dir/runtime-packaging.tsv"
mkdir -p "$composer_dir" "$composer_home" "$stage_root"
git show "$commit:composer.json" > "$composer_dir/composer.json"
git show "$commit:composer.lock" > "$composer_dir/composer.lock"
git show "$commit:runtime-packaging-policy.json" > "$policy_file"

if ! php "$repo_root/scripts/verify-runtime-dependencies.php" --packaging "$composer_dir/composer.lock" "$policy_file" > "$packaging_records"; then
	fail 'composer.lock and runtime packaging policy do not describe one approved runtime dependency set.'
fi
[[ -s "$packaging_records" ]] || fail 'runtime packaging policy did not produce any package records.'

package_roots=()
package_surface_specs=()
package_installed=()
while IFS=$'\t' read -r package_name package_version package_reference package_repository package_root surface_specs build_role; do
	[[ -n "$package_name" && -n "$package_version" && -n "$package_reference" && -n "$package_repository" && -n "$package_root" && -n "$surface_specs" && -n "$build_role" ]] \
		|| fail 'runtime packaging projection contains an incomplete package record.'
	package_roots+=( "$package_root" )
	package_surface_specs+=( "$surface_specs" )
	package_installed+=( "$composer_dir/$package_root" )
done < "$packaging_records"

install_release_runtime "$composer_dir" "$composer_home"

if ! php "$repo_root/scripts/verify-runtime-dependencies.php" --verify-install "$composer_dir" "$composer_dir/composer.lock" "$policy_file"; then
	fail 'installed runtime package surfaces do not match the locked runtime packaging policy.'
fi

(
	# tar can apply the caller's umask when restoring committed modes.
	umask 022
	git -c core.autocrlf=false -c core.eol=lf archive --format=tar --prefix=ran-booster/ "$commit" -- "${committed_entries[@]}" \
		> "$tmp_dir/stage-core.tar"
	tar -xf "$tmp_dir/stage-core.tar" -C "$stage_dir"
)

for excluded_file in "${excluded_core_files[@]}"; do
	rm -f "$stage_root/$excluded_file"
	excluded_dir=$(dirname "$stage_root/$excluded_file")
	while [[ "$excluded_dir" != "$stage_root" && -d "$excluded_dir" ]]; do
		rmdir "$excluded_dir" 2>/dev/null || break
		excluded_dir=$(dirname "$excluded_dir")
	done
done

for index in "${!package_roots[@]}"; do
	package_root=${package_roots[$index]}
	installed_package=${package_installed[$index]}
	IFS=',' read -r -a surface_specs <<< "${package_surface_specs[$index]}"
	mkdir -p "$stage_root/$package_root"
	for surface_spec in "${surface_specs[@]}"; do
		surface_kind=${surface_spec%%:*}
		surface=${surface_spec#*:}
		source="$installed_package/$surface"
		target="$stage_root/$package_root/$surface"
		case "$surface_kind" in
			file)
				cp "$source" "$target"
				;;
			directory)
				cp -R "$source" "$target"
				;;
			*)
				fail "runtime packaging projection contains an unsupported surface kind: $surface_kind"
				;;
		esac
	done
done

# The translation template is generated from the staged sources, not committed.
# The verifier regenerates it from the release commit and compares the bytes.
bash "$script_dir/make-pot.sh" --source "$stage_root" --output "$stage_root/languages/ran-booster.pot"
chmod 0755 "$stage_root/languages"

# This positive provenance marker exists only inside an official staged archive.
# Source checkouts therefore fail closed unless an operator explicitly enables
# Core update discovery for a disposable update test.
# shellcheck disable=SC2016
php -r '
	$marker = array(
		"schema"         => "ran-booster-core-release",
		"schema_version" => 1,
		"version"        => $argv[1],
		"commit"         => $argv[2],
	);
	file_put_contents(
		$argv[3],
		json_encode( $marker, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n"
	);
' "$expected_version" "$commit" "$stage_root/ran-booster-release.json"

# Release archives ship no Composer metadata, so the exact locked versions of the
# bundled runtime packages are recorded here for the Installation screen and the
# support report. The content derives only from composer.lock, so the build stays
# deterministic.
# shellcheck disable=SC2016
php -r '
	$packages = array();
	foreach ( file( $argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
		$fields                = explode( "\t", $line );
		$packages[ $fields[0] ] = $fields[1];
	}
	ksort( $packages );
	file_put_contents(
		$argv[2],
		json_encode(
			array(
				"schema"         => "ran-booster-built-with",
				"schema_version" => 1,
				"packages"       => $packages,
			),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
		) . "\n"
	);
' "$packaging_records" "$stage_root/ran-booster-packages.json"

if find "$stage_root" -type l -print -quit | grep -q .; then
	fail 'release files must not contain symbolic links.'
fi

chmod 0755 "$stage_root" "$stage_root/vendor" "$stage_root/vendor/rocketsarenostalgic"

commit_epoch=$(git show -s --format=%ct "$commit")
# Normalize generated package modes and every ZIP timestamp. The archive's
# committed Core modes still come from git archive.
# shellcheck disable=SC2016
php -r '
	$package_root = $argv[1];
	$archive_root = $argv[2];
	$epoch = (int) $argv[3];
	$marker = $argv[4];
	$packages_record = $argv[5];
	$package_iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $package_root, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ( $package_iterator as $item ) {
		chmod( $item->getPathname(), $item->isDir() ? 0755 : 0644 );
	}
	chmod( $marker, 0644 );
	chmod( $packages_record, 0644 );
	$archive_iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $archive_root, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $archive_iterator as $item ) {
		touch( $item->getPathname(), $epoch );
	}
	touch( $archive_root, $epoch );
	' "$stage_root/vendor/rocketsarenostalgic" "$stage_root" "$commit_epoch" "$stage_root/ran-booster-release.json" "$stage_root/ran-booster-packages.json"

archive_name="ran-booster-$expected_version.zip"
tmp_archive="$tmp_dir/$archive_name"

(
	cd "$stage_dir"
	# Caller ZIP options can change the stored bytes or archive layout.
	unset ZIP ZIPOPT
	find ran-booster -print \
		| LC_ALL=C sort \
		| zip -q -0 -X "$tmp_archive" -@
)

archive_size=$(wc -c < "$tmp_archive" | tr -d '[:space:]')
[[ "$archive_size" =~ ^[1-9][0-9]*$ ]] || fail 'archive size is invalid.'

bash "$script_dir/verify-release.sh" "$tmp_archive" "$expected_version" "$commit"

archive_sha256=$(sha256_file "$tmp_archive")
mv -f "$tmp_archive" "$build_dir/$archive_name"
printf '%s  %s\n' "$archive_sha256" "$archive_name" > "$build_dir/${archive_name}.sha256"

printf 'Built %s\n' "$build_dir/$archive_name"
