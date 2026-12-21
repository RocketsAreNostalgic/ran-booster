<?php

declare(strict_types=1);

namespace RAN\Tests;

use PHPUnit\Framework\TestCase;

final class ReleaseScriptContractTest extends TestCase {
	public function test_archive_binds_core_bytes_and_manifest_to_the_commit_across_git_settings_and_umasks(): void {
		$this->run_contract(
			$this->release_fixture_setup() . "\n" . <<<'BASH'
			# Make just one Core file eligible for CRLF conversion.
			printf '\n* -text\n/assets/release-fixture.css text\n' >> .gitattributes

			record_commit 'Seed release fixture'
			committed=$(git rev-parse HEAD)
			printf '# No active entries\n' > release-files.txt
			record_commit 'Commit an empty release manifest'
			empty_manifest=$(git rev-parse HEAD)
			printf 'working-tree-only.txt\n' > release-files.txt

			version=$(php -r 'echo json_decode(file_get_contents(".release-please-manifest.json"), true)["."];')
			archive="build/ran-booster-$version.zip"
			(umask 022; bash scripts/build-release.sh "$committed" "$version")
			cp "$archive" baseline.zip
			cp "$archive.sha256" baseline.sha256
			for mask in 002 077; do
				(umask "$mask"; bash scripts/build-release.sh "$committed" "$version")
				cmp baseline.zip "$archive"
				cmp baseline.sha256 "$archive.sha256"
			done

			reject_with 'does not contain the complete Core runtime allowlist' \
				bash scripts/build-release.sh "$empty_manifest" "$version"
			reject_with 'does not contain the complete Core runtime allowlist' \
				bash scripts/verify-release.sh "$archive" "$version" "$empty_manifest"

			unzip -q "$archive" -d changed
			mkdir tampered
			for path in assets/release-fixture.css ran-booster.php readme.txt; do
				cp "$archive" "tampered/${archive##*/}"
				printf '\n/* Changed fixture bytes. */\n' >> "changed/ran-booster/$path"
				(cd changed && zip -q -0 -X "../tampered/${archive##*/}" "ran-booster/$path")
				reject_with "archived Core file $path does not match the release ref." \
					bash scripts/verify-release.sh "tampered/${archive##*/}" "$version" "$committed"
			done

			export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.autocrlf GIT_CONFIG_VALUE_0=true
			path=assets/release-fixture.css
			git archive --format=tar "$committed" -- "$path" | tar -xOf - "$path" > "changed/ran-booster/$path"
			printf 'body {}\r\n' | cmp -s - "changed/ran-booster/$path"
			git cat-file blob "$committed:$path" > committed.css
			cp committed.css "changed/ran-booster/$path"
			cp baseline.zip "tampered/${archive##*/}"
			(cd changed && zip -q -X -l "../tampered/${archive##*/}" "ran-booster/$path")
			unzip -p "tampered/${archive##*/}" "ran-booster/$path" | cmp -s - <(printf 'body {}\r\n')
			# Prove the ZIP entry is marked as text and Info-ZIP would mask the mismatch.
			UNZIP=-a UNZIPOPT=-a unzip -q "tampered/${archive##*/}" -d converted
			cmp committed.css "converted/ran-booster/$path"
			reject_with "archived Core file $path does not match the release ref." \
				bash scripts/verify-release.sh "tampered/${archive##*/}" "$version" "$committed"
			for option in UNZIP UNZIPOPT; do
				reject_with "archived Core file $path does not match the release ref." \
					env "$option=-a" bash scripts/verify-release.sh "tampered/${archive##*/}" "$version" "$committed"
			done
			reject_with "archived Core file $path does not match the release ref." \
				env UNZIP=-a UNZIPOPT=-a bash scripts/verify-release.sh "tampered/${archive##*/}" "$version" "$committed"

			(umask 022; UNZIP=-a UNZIPOPT=-a ZIP=-l ZIPOPT=-l ZIPINFO=-l ZIPINFOOPT=-l \
				bash scripts/build-release.sh "$committed" "$version")
			cmp baseline.zip "$archive"
			cmp baseline.sha256 "$archive.sha256"
			unzip -p "$archive" "ran-booster/$path" | cmp -s committed.css -
			bash scripts/verify-release.sh "$archive" "$version" "$committed"
			BASH
		);
	}

	public function test_release_scripts_package_valid_locales_and_reject_invalid_language_or_generated_paths(): void {
		$this->run_contract(
			$this->release_fixture_setup() . "\n" . <<<'BASH'
			record_commit 'Seed release fixture'
			clean_commit=$(git rev-parse HEAD)
			version=$(php -r 'echo json_decode(file_get_contents(".release-please-manifest.json"), true)["."];')
			archive="build/ran-booster-$version.zip"

			# An untracked local POT in the working tree must not break building or verifying a clean commit.
			mkdir -p languages
			printf 'Local untracked POT\n' > languages/ran-booster.pot
			bash scripts/build-release.sh "$clean_commit" "$version"
			bash scripts/verify-release.sh "$archive" "$version" "$clean_commit"
			rm -rf languages

			# A complete committed locale set (.po, .mo, optional .l10n.php and Jed .json) packages and verifies cleanly alongside the generated POT.
			git reset --quiet --hard "$clean_commit"
			mkdir -p languages
			printf 'msgid "Hello"\nmsgstr "Bonjour"\n' > languages/ran-booster-fr_FR.po
			printf 'MO fixture\n' > languages/ran-booster-fr_FR.mo
			printf '<?php return array();\n' > languages/ran-booster-fr_FR.l10n.php
			printf '{"locale_data":{"messages":{"":{}}}}\n' > languages/ran-booster-fr_FR-0740f819f199a9141dd38d191f417a06.json
			record_commit 'Commit complete fr_FR locale file set'
			locale_commit=$(git rev-parse HEAD)
			bash scripts/build-release.sh "$locale_commit" "$version"
			bash scripts/verify-release.sh "$archive" "$version" "$locale_commit"
			for expected_lang in \
				ran-booster/languages/ran-booster.pot \
				ran-booster/languages/ran-booster-fr_FR.po \
				ran-booster/languages/ran-booster-fr_FR.mo \
				ran-booster/languages/ran-booster-fr_FR.l10n.php \
				ran-booster/languages/ran-booster-fr_FR-0740f819f199a9141dd38d191f417a06.json; do
				unzip -Z1 "$archive" | grep -Fqx "$expected_lang"
			done

			# Tampering with an archived locale file fails verification.
			unzip -q "$archive" -d changed_locale
			mkdir -p tampered_locale
			cp "$archive" "tampered_locale/${archive##*/}"
			printf '\n# tampered\n' >> changed_locale/ran-booster/languages/ran-booster-fr_FR.po
			(cd changed_locale && zip -q -0 -X "../tampered_locale/${archive##*/}" ran-booster/languages/ran-booster-fr_FR.po)
			reject_with 'archived Core file languages/ran-booster-fr_FR.po does not match the release ref.' \
				bash scripts/verify-release.sh "tampered_locale/${archive##*/}" "$version" "$locale_commit"

			# A committed POT template is always rejected.
			git reset --quiet --hard "$clean_commit"
			mkdir -p languages
			printf 'fixture\n' > languages/ran-booster.pot
			record_commit 'Commit generated POT template'
			committed_pot=$(git rev-parse HEAD)
			reject_with 'generated translation template must not be committed in release ref: languages/ran-booster.pot' \
				bash scripts/build-release.sh "$committed_pot" "$version"
			reject_with 'generated translation template must not be committed in release ref: languages/ran-booster.pot' \
				bash scripts/verify-release.sh "$archive" "$version" "$committed_pot"

			# Incomplete locale sets (missing .po or .mo) are rejected.
			for incomplete_path in \
				languages/ran-booster-fr_FR.po \
				languages/ran-booster-fr_FR.mo \
				languages/ran-booster-fr_FR.l10n.php \
				languages/ran-booster-fr_FR-0740f819f199a9141dd38d191f417a06.json; do
				git reset --quiet --hard "$clean_commit"
				mkdir -p languages
				printf 'fixture\n' > "$incomplete_path"
				record_commit "Commit incomplete $incomplete_path"
				committed_incomplete=$(git rev-parse HEAD)
				reject_with 'incomplete committed locale file set under languages/ for fr_FR: both .po and .mo are required.' \
					bash scripts/build-release.sh "$committed_incomplete" "$version"
				reject_with 'incomplete committed locale file set under languages/ for fr_FR: both .po and .mo are required.' \
					bash scripts/verify-release.sh "$archive" "$version" "$committed_incomplete"
			done

			# Unexpected filenames or subdirectories under languages/ are rejected.
			for stray_path in \
				languages/notes.txt \
				languages/ran-booster-fr_FR-notahash.json \
				languages/sub/ran-booster-fr_FR.po; do
				git reset --quiet --hard "$clean_commit"
				mkdir -p "$(dirname "$stray_path")"
				printf 'fixture\n' > "$stray_path"
				record_commit "Commit stray $stray_path"
				committed_stray=$(git rev-parse HEAD)
				reject_with "unexpected committed file under languages/: $stray_path" \
					bash scripts/build-release.sh "$committed_stray" "$version"
				reject_with "unexpected committed file under languages/: $stray_path" \
					bash scripts/verify-release.sh "$archive" "$version" "$committed_stray"
			done

			git reset --quiet --hard "$clean_commit"
			printf '{}\n' > ran-booster-release.json
			record_commit 'Commit generated release marker'
			committed_marker=$(git rev-parse HEAD)
			reject_with 'generated release path must not be committed in release ref: ran-booster-release.json' \
				bash scripts/build-release.sh "$committed_marker" "$version"
			reject_with 'generated release path must not be committed in release ref: ran-booster-release.json' \
				bash scripts/verify-release.sh "$archive" "$version" "$committed_marker"
			BASH
		);
	}

	public function test_candidate_preserves_modes_and_accepts_only_single_value_headers(): void {
		$this->run_contract(
			<<<'BASH'
			printf '{".":"1.2.3"}\n' > .release-please-manifest.json
			printf '# Changelog\n\n## [1.2.3](previous)\n\nPrevious release.\n' > CHANGELOG.md
			printf '<?php\n/**\n * Version: 1.2.3\n */\n' > ran-booster.php
			printf 'Stable tag: 1.2.3\n' > readme.txt
			record_commit 'Seed candidate fixture'
			base=$(git rev-parse HEAD)

			printf '{".":"1.2.4"}\n' > .release-please-manifest.json
			printf '# Changelog\n\n## [1.2.4](current)\n\nCurrent release.\n\n## [1.2.3](previous)\n\nPrevious release.\n' > CHANGELOG.md
			printf '<?php\n/**\n * Version: 1.2.4\n */\n' > ran-booster.php
			printf 'Stable tag: 1.2.4\n' > readme.txt
			record_commit 'Valid release candidate'
			candidate=$(git rev-parse HEAD)
			validator="$source_root/scripts/validate-release-candidate.sh"
			bash "$validator" "$base" "$candidate"

			chmod +x ran-booster.php
			record_commit 'Change bootstrap file mode'
			reject_with 'must preserve generated release file modes' bash "$validator" "$base" HEAD
			git reset --quiet --hard "$candidate"

			printf '<?php\n/**\n * Version: 1.2.4 trailing text\n */\n' > ran-booster.php
			record_commit 'Append text to plugin Version'
			reject_with 'release plugin header does not match' bash "$validator" "$base" HEAD
			git reset --quiet --hard "$candidate"

			printf 'Stable tag: 1.2.4 trailing text\n' > readme.txt
			record_commit 'Append text to Stable tag'
			reject_with 'release Stable tag does not match' bash "$validator" "$base" HEAD
			git reset --quiet --hard "$candidate"

			printf 'Stable tag: 1.2.4\nStable tag: invalid duplicate\n' > readme.txt
			record_commit 'Add a malformed duplicate Stable tag'
			reject_with 'release Stable tag does not match' bash "$validator" "$base" HEAD
			BASH
		);
	}

	public function test_i18n_scripts_clean_up_failed_pot_and_accept_an_empty_jed_set(): void {
		$this->run_contract(
			<<<'BASH'
			mkdir -p scripts tools tests/fixtures/i18n
			cp "$source_root"/scripts/{make-pot,make-test-i18n-fixture}.sh scripts/
			touch tests/fixtures/i18n/ran-booster-fr_FR.po
			touch tests/fixtures/i18n/ran-booster-fr_FR-obsolete.json
			cat > tools/wp <<'WP'
			<?php
			if ($argv[1] === '--info') { exit(0); }
			if ($argv[1] === '--version') { echo "WP-CLI 2.12.0\n"; exit(0); }
			switch ($argv[2]) {
				case 'make-pot': file_put_contents($argv[4], "Partial POT\n"); exit(1);
				case 'make-mo': file_put_contents($argv[4], "MO fixture\n"); exit(0);
				case 'make-json': exit(0);
				default: exit(1);
			}
			WP
			chmod +x tools/wp
			export PATH="$PWD/tools:$PATH"

			reject_with 'WP-CLI could not generate the catalogue' bash scripts/make-pot.sh --check
			[[ -z "$(ls -A "$TMPDIR")" ]]

			/bin/bash scripts/make-test-i18n-fixture.sh
			/bin/bash scripts/make-test-i18n-fixture.sh --check
			[[ ! -e tests/fixtures/i18n/ran-booster-fr_FR-obsolete.json ]]
			[[ -z "$(ls -A "$TMPDIR")" ]]
			BASH
		);
	}

	private function release_fixture_setup(): string {
		return <<<'BASH'
			mkdir scripts tools RAN assets views
			for path in scripts/{build-release,verify-release,make-pot}.sh scripts/verify-runtime-dependencies.php \
				.gitattributes .release-please-manifest.json composer.{json,lock} runtime-packaging-policy.json \
				release-files.txt NOTICE.md autoload.php index.php license.txt ran-booster.php readme.txt uninstall.php \
				RAN/{Booster,BoosterServiceProvider}.php RAN/Secrets/SecretsFile.php \
				RAN/AddOn/Portability/PortabilityFacade.php \
				RAN/RepositoryProvider/RepositoryWebhook{Lifecycle,OperationResult}.php; do
				mkdir -p "$(dirname "$path")"
				cp "$source_root/$path" "$path"
			done
			printf 'body {}\n' > assets/release-fixture.css
			printf '<?php // View fixture.\n' > views/release-fixture.php

			# Provide small local files for the committed packaging policy's surfaces.
			# The real verifier still checks the lock, paths and archive bytes.
			cat > tools/composer <<'COMPOSER'
			#!/usr/bin/env bash
			set -euo pipefail
			for option in UNZIP UNZIPOPT ZIP ZIPOPT ZIPINFO ZIPINFOOPT; do
				if [[ -n ${!option+x} ]]; then
					printf 'Composer %s inherited %s\n' "$1" "$option" >&2
					exit 1
				fi
			done
			case "$1" in
				validate)
					[[ " $* " == *' --strict '* ]]
					touch .validated
					;;
				install)
					[[ -f .validated && " $* " == *' --no-dev '* ]]
					php -r '
						$policy = json_decode(file_get_contents("runtime-packaging-policy.json"), true, 16, JSON_THROW_ON_ERROR);
						foreach ($policy["packages"] as $package) {
							$root = $package["archive_root"];
							mkdir($root, 0755, true);
							foreach ($package["surfaces"] as $surface) {
								$path = $root . "/" . $surface["path"];
								if ($surface["kind"] === "directory") {
									mkdir($path, 0755);
									$path .= "/Fixture.php";
								}
								file_put_contents($path, "<?php // Runtime package fixture.\n");
							}
						}
					'
					;;
				*) exit 1 ;;
			esac
			COMPOSER
			cat > tools/wp <<'WP'
			<?php
			if ($argv[1] === '--info') { exit(0); }
			if ($argv[1] === '--version') { echo "WP-CLI 2.12.0\n"; exit(0); }
			if ($argv[1] !== 'i18n' || $argv[2] !== 'make-pot') { exit(1); }
			file_put_contents($argv[4], "Fixed POT fixture\n");
			WP
			chmod +x tools/{composer,wp}
			export PATH="$PWD/tools:$PATH"
			BASH;
	}

	private function run_contract( string $contract ): void {
		$setup = <<<'BASH'
			exec 2>&1
			set -euo pipefail
			unset ZIP ZIPOPT UNZIP UNZIPOPT ZIPINFO ZIPINFOOPT
			source_root=$1
			work_dir=$(mktemp -d "${TMPDIR:-/tmp}/ran-booster-release-contract.XXXXXX")
			trap 'rm -rf "$work_dir"' EXIT
			mkdir "$work_dir/fixture" "$work_dir/tmp#[fixture]"
			export TMPDIR="$work_dir/tmp#[fixture]"
			cd "$work_dir/fixture"
			git init --quiet --template=''
			git config core.hooksPath /dev/null
			git config core.filemode true
			git config user.name 'Release Contract'
			git config user.email 'release-contract@example.invalid'

			record_commit() {
				git add -A
				git -c commit.gpgsign=false commit --quiet -m "$1"
			}

			reject_with() {
				local expected=$1
				shift
				local output
				if output=$("$@" 2>&1) || [[ "$output" != *"$expected"* ]]; then
					printf 'Expected rejection: %s\nObserved: %s\n' "$expected" "$output" >&2
					return 1
				fi
			}
			BASH;

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Run the actual release scripts against an isolated local fixture.
		$process = proc_open(
			array( '/bin/bash', '-c', $setup . "\n" . $contract, 'release-contract', dirname( __DIR__ ) ),
			array(
				1 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the subprocess output pipe.
		fclose( $pipes[1] );

		self::assertSame( 0, proc_close( $process ), $output );
	}
}
