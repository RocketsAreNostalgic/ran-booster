<?php

declare(strict_types=1);

namespace RAN\Tests\Admin\ReleaseManagement;

require_once __DIR__ . '/Support/ReleaseManagementWordPressFunctions.php';
require_once __DIR__ . '/Support/ReleaseManagementFixtures.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\AdminPackageProjection;
use RAN\Admin\Component\ExternalLinkMarker;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Admin\ReleaseManagement\TagReleaseWorkflowSnippet;

final class TagReleaseWorkflowSnippetTest extends TestCase {
	public function test_builds_pinned_standalone_plugin_yaml_and_github_new_file_link(): void {
		$built = TagReleaseWorkflowSnippet::build(
			'plugin',
			'my-plugin/my-plugin.php',
			'https://github.com/acme-org/my-plugin',
			'my-plugin',
			'main'
		);

		self::assertNotNull( $built );
		self::assertSame( 'acme-org/my-plugin', $built['repository'] );
		self::assertSame( 'my-plugin', $built['slug'] );
		self::assertSame( 'main', $built['branch'] );
		self::assertSame( 'my-plugin.php', $built['header_file'] );
		self::assertSame(
			'https://github.com/acme-org/my-plugin/new/main?filename=.github/workflows/release.yml',
			$built['github_url']
		);

		$yaml = $built['yaml'];
		self::assertStringContainsString( 'actions/checkout@de0fac2e4500dabe0009e67214ff5f5447ce83dd # v6.0.2', $yaml );
		self::assertStringContainsString( 'persist-credentials: false', $yaml );
		self::assertStringContainsString( "permissions:\n  contents: write", $yaml );
		self::assertStringContainsString( "on:\n  push:\n    tags:\n      - 'v*'", $yaml );
		self::assertStringContainsString( 'runs-on: ubuntu-24.04', $yaml );
		self::assertStringContainsString( "SLUG='my-plugin'", $yaml );
		self::assertStringContainsString( 'Packages committed files only and ignores untracked/generated build output.', $yaml );
		self::assertStringContainsString( 'replace git archive by staging and zipping the built directory (e.g., zip).', $yaml );
		self::assertStringContainsString( 'git archive --format=zip --prefix="${SLUG}/" -o "$ZIP" HEAD', $yaml );
		self::assertStringContainsString( '${STAGE}/${SLUG}/my-plugin.php', $yaml );
		self::assertStringContainsString( "'https://github.com/acme-org/my-plugin'", $yaml );
		self::assertStringContainsString( 'php -l >/dev/null', $yaml );
		self::assertStringContainsString( 'CREATE_ARGS=(--draft --verify-tag --generate-notes)', $yaml );
		self::assertStringContainsString( 'CREATE_ARGS+=(--prerelease)', $yaml );
		self::assertStringContainsString( 'gh release create "$GITHUB_REF_NAME" "$ZIP" "${CREATE_ARGS[@]}"', $yaml );
		self::assertStringContainsString( 'gh release edit "$GITHUB_REF_NAME" --draft=false', $yaml );
		self::assertStringNotContainsString( 'pull_request_target', $yaml );
		self::assertStringNotContainsString( 'RocketsAreNostalgic/.github', $yaml );
		self::assertDoesNotMatchRegularExpression( '/uses:\s*[^@\s]+@v[0-9]/', $yaml );
	}

	public function test_checkout_sha_matches_quality_workflow_pin(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local workflow contract comparison.
		$quality = file_get_contents( dirname( __DIR__, 3 ) . '/.github/workflows/quality.yml' );
		self::assertIsString( $quality );
		self::assertStringContainsString( TagReleaseWorkflowSnippet::CHECKOUT_ACTION, $quality );
	}

	public function test_builds_theme_yaml_targeting_style_css_and_defaults_empty_branch_to_main(): void {
		$built = TagReleaseWorkflowSnippet::build(
			'theme',
			'starter-theme',
			'https://github.com/acme-org/starter-theme',
			'starter-theme',
			''
		);

		self::assertNotNull( $built );
		self::assertSame( 'main', $built['branch'] );
		self::assertSame( 'style.css', $built['header_file'] );
		self::assertSame(
			'https://github.com/acme-org/starter-theme/new/main?filename=.github/workflows/release.yml',
			$built['github_url']
		);
		self::assertStringContainsString( '${STAGE}/${SLUG}/style.css', $built['yaml'] );
		self::assertStringContainsString( "SLUG='starter-theme'", $built['yaml'] );
	}

	public function test_preserves_nested_branch_segments_in_github_new_file_url(): void {
		$built = TagReleaseWorkflowSnippet::build(
			'plugin',
			'my-plugin/plugin.php',
			'https://github.com/acme-org/my-plugin',
			'my-plugin',
			'release/1.x'
		);

		self::assertNotNull( $built );
		self::assertSame(
			'https://github.com/acme-org/my-plugin/new/release/1.x?filename=.github/workflows/release.yml',
			$built['github_url']
		);
	}

	public function test_omits_non_github_providers_and_subdirectory_packages(): void {
		self::assertNull(
			TagReleaseWorkflowSnippet::build(
				'plugin',
				'my-plugin/my-plugin.php',
				'https://bitbucket.org/acme-org/my-plugin',
				'my-plugin',
				'main'
			)
		);
		self::assertNull(
			TagReleaseWorkflowSnippet::build(
				'plugin',
				'my-plugin/my-plugin.php',
				'https://git.example.test/acme-org/my-plugin',
				'my-plugin',
				'main'
			)
		);
		self::assertNull(
			TagReleaseWorkflowSnippet::build(
				'plugin',
				'my-plugin/my-plugin.php',
				'https://github.com/acme-org/my-plugin',
				'my-plugin',
				'main',
				'packages/my-plugin'
			)
		);

		$package = new AdminPackageProjection(
			'plugin',
			'my-plugin/my-plugin.php',
			'My Plugin',
			'gh',
			'branch',
			1,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=my-plugin%2Fmy-plugin.php',
			'packages/my-plugin',
			'main'
		);
		$status  = new ReleaseTrackingStatus(
			'plugin',
			'my-plugin/my-plugin.php',
			'branch',
			1,
			'101',
			'manual',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED )
		);

		self::assertNull( TagReleaseWorkflowSnippet::for_package( $package, $status ) );
		self::assertNull( TagReleaseWorkflowSnippet::for_package( $package, null ) );
	}

	/**
	 * @return iterable<string, array{string, string, string, string, string}>
	 */
	public static function unsafe_inputs(): iterable {
		yield 'newline in update uri' => array( 'plugin', 'my-plugin/my-plugin.php', "https://github.com/acme/repo\nmalicious", 'my-plugin', 'main' );
		yield 'shell metachar in repo' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/repo$(id)', 'my-plugin', 'main' );
		yield 'dot git suffix in repo' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/repo.git', 'my-plugin', 'main' );
		yield 'dotdot repo' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/..', 'my-plugin', 'main' );
		yield 'extra path segment in repo' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/repo/extra', 'my-plugin', 'main' );
		yield 'shell quote in slug' => array( 'plugin', "my'plugin/my-plugin.php", 'https://github.com/acme/repo', "my'plugin", 'main' );
		yield 'newline in slug' => array( 'plugin', "my\nplugin/my-plugin.php", 'https://github.com/acme/repo', "my\nplugin", 'main' );
		yield 'traversal in slug' => array( 'plugin', '../my-plugin.php', 'https://github.com/acme/repo', '..', 'main' );
		yield 'nested plugin identifier' => array( 'plugin', 'my-plugin/sub/my-plugin.php', 'https://github.com/acme/repo', 'my-plugin', 'main' );
		yield 'mismatched plugin slug' => array( 'plugin', 'other/my-plugin.php', 'https://github.com/acme/repo', 'my-plugin', 'main' );
		yield 'mismatched theme slug' => array( 'theme', 'other-theme', 'https://github.com/acme/repo', 'starter-theme', 'main' );
		yield 'newline in branch' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/repo', 'my-plugin', "main\nfoo" );
		yield 'space in branch' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/repo', 'my-plugin', 'main branch' );
		yield 'shell metachar in branch' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/repo', 'my-plugin', 'main;id' );
		yield 'traversal in branch' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/repo', 'my-plugin', 'main/..//bad' );
		yield 'query injection in branch' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme/repo', 'my-plugin', 'main?foo=bar' );
	}

	#[DataProvider( 'unsafe_inputs' )]
	public function test_rejects_unsafe_or_injection_inputs(
		string $type,
		string $identifier,
		string $expected_update_uri,
		string $slug,
		string $branch
	): void {
		self::assertNull(
			TagReleaseWorkflowSnippet::build( $type, $identifier, $expected_update_uri, $slug, $branch )
		);
	}

	public function test_renders_copy_yaml_disclosure_and_github_link_inside_release_management_display(): void {
		$package = new AdminPackageProjection(
			'plugin',
			'example/example.php',
			'Example Plugin',
			'gh',
			'branch',
			1,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
			'',
			'trunk'
		);
		$status  = new ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			'branch',
			1,
			'101',
			'manual',
			new ReleaseTrackingEligibility(
				ReleaseTrackingEligibility::MISSING_UPDATE_URI,
				'https://github.com/acme-org/example-plugin',
				'example'
			)
		);

		ob_start();
		( new ReleaseManagementDisplay() )->render_settings(
			$package,
			$status,
			$package->settings_url()
		);
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'package-release-workflow-yaml', $html );
		self::assertStringContainsString( 'data-ran-booster-release-setup-guide-open="switch_panel"', $html );
		self::assertStringContainsString( 'data-ran-booster-release-setup-guide-source', $html );
		$cancel_pos = strpos( $html, 'data-ran-booster-switch-releases-cancel' );
		$guide_pos  = strpos( $html, 'data-ran-booster-release-setup-guide-open="switch_panel"' );
		self::assertIsInt( $cancel_pos );
		self::assertIsInt( $guide_pos );
		self::assertGreaterThan( $cancel_pos, $guide_pos );
		self::assertStringContainsString( 'Release setup guide', $html );
		self::assertStringContainsString( 'aria-label="Copy Update URI header"', $html );
		self::assertStringContainsString( 'aria-label="Copy YAML"', $html );
		self::assertSame( 3, substr_count( $html, 'class="button ran-booster-copy-value__button hide-if-no-js" data-copy-value-button' ) );
		self::assertStringContainsString( 'aria-label="Copy tag command"', $html );
		self::assertStringContainsString( 'actions/checkout@de0fac2e4500dabe0009e67214ff5f5447ce83dd # v6.0.2', $html );
		self::assertStringContainsString( '<code>git archive</code> packages committed files only and ignores untracked or generated build output', $html );
		self::assertStringContainsString( 'replace <code>git archive</code> by staging and zipping the built directory (for example with <code>zip</code>).', $html );
		self::assertStringContainsString(
			'href="https://github.com/acme-org/example-plugin/new/trunk?filename=.github/workflows/release.yml"',
			$html
		);
		self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $html );
		self::assertStringContainsString( ExternalLinkMarker::markup(), $html );
		self::assertStringContainsString( 'To publish a new release, push a version tag:', $html );
		self::assertStringContainsString( '<code data-copy-value>git tag vX.Y.Z &amp;&amp; git push origin vX.Y.Z</code>', $html );

		// Releases package places Release setup guide right-aligned in the Release readiness footer band.
		$release_package = new AdminPackageProjection(
			'plugin',
			'example/example.php',
			'Example Plugin',
			'gh',
			'release_asset',
			2,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
			'',
			'trunk'
		);
		$release_status  = new ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			'release_asset',
			2,
			'101',
			'manual',
			new ReleaseTrackingEligibility(
				ReleaseTrackingEligibility::ELIGIBLE,
				'https://github.com/acme-org/example-plugin',
				'example'
			)
		);
		ob_start();
		( new ReleaseManagementDisplay() )->render_settings(
			$release_package,
			$release_status,
			$release_package->settings_url()
		);
		$release_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'package-release-workflow-yaml', $release_html );
		self::assertStringContainsString( 'data-ran-booster-release-setup-guide-open="readiness"', $release_html );
		$end_slot_pos      = strpos( $release_html, 'data-ran-booster-readiness-actions-end' );
		$release_guide_pos = strpos( $release_html, 'data-ran-booster-release-setup-guide-open="readiness"' );
		$release_track_pos = strpos( $release_html, 'data-ran-booster-ui-disclosure="package-release-track"' );
		self::assertIsInt( $end_slot_pos );
		self::assertIsInt( $release_guide_pos );
		self::assertIsInt( $release_track_pos );
		self::assertGreaterThan( $end_slot_pos, $release_guide_pos );
		self::assertLessThan( $release_track_pos, $release_guide_pos );
	}

	public function test_display_omits_workflow_disclosure_for_non_github_and_subdirectory_packages(): void {
		$bitbucket_package = new AdminPackageProjection(
			'plugin',
			'example/example.php',
			'Example Plugin',
			'bb',
			'branch',
			1,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
			'',
			'main'
		);
		$bitbucket_status  = new ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			'branch',
			1,
			'101',
			'manual',
			new ReleaseTrackingEligibility(
				ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER,
				'https://bitbucket.org/acme-org/example-plugin',
				'example'
			)
		);

		ob_start();
		( new ReleaseManagementDisplay() )->render_settings(
			$bitbucket_package,
			$bitbucket_status,
			$bitbucket_package->settings_url()
		);
		$bitbucket_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'package-release-workflow-yaml', $bitbucket_html );
		self::assertStringNotContainsString( 'Open in GitHub', $bitbucket_html );

		$subdir_package = new AdminPackageProjection(
			'plugin',
			'example/example.php',
			'Example Plugin',
			'gh',
			'branch',
			1,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=example%2Fexample.php',
			'packages/example',
			'main'
		);
		$subdir_status  = new ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			'branch',
			1,
			'101',
			'manual',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED )
		);

		ob_start();
		( new ReleaseManagementDisplay() )->render_settings(
			$subdir_package,
			$subdir_status,
			$subdir_package->settings_url()
		);
		$subdir_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'package-release-workflow-yaml', $subdir_html );
		self::assertStringNotContainsString( 'Open in GitHub', $subdir_html );
	}

	public function test_generated_build_and_verify_script_validates_headers_and_rejects_mismatches(): void {
		$built = TagReleaseWorkflowSnippet::build(
			'plugin',
			'demo-plugin/demo-plugin.php',
			'https://github.com/acme-org/demo-plugin',
			'demo-plugin',
			'main'
		);
		self::assertNotNull( $built );

		$matches = array();
		self::assertSame(
			1,
			preg_match( '/- name: Build and verify package ZIP\n\s+run: \|\n((?: {10}.*\n)+)/', $built['yaml'], $matches )
		);
		if ( ! isset( $matches[1] ) ) {
			self::fail( 'Expected the generated build and verify shell script.' );
		}
		$script = preg_replace( '/^ {10}/m', '', $matches[1] );
		self::assertIsString( $script );

		$root = sys_get_temp_dir() . '/ran-tag-yaml-proof-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary Git repository fixture.
		self::assertTrue( mkdir( $root, 0700, true ) );
		try {
			$this->run_process( array( 'git', 'init', '--quiet' ), $root );
			$this->run_process( array( 'git', 'config', 'user.email', 'test@example.test' ), $root );
			$this->run_process( array( 'git', 'config', 'user.name', 'Test' ), $root );

			$valid_plugin = "<?php\n/**\n * Plugin Name: Demo\n * Version: 1.2.3\n * Update URI: https://github.com/acme-org/demo-plugin\n */\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary fixture plugin header.
			self::assertNotFalse( file_put_contents( $root . '/demo-plugin.php', $valid_plugin ) );
			$this->run_process( array( 'git', 'add', 'demo-plugin.php' ), $root );
			$this->run_process( array( 'git', 'commit', '--quiet', '-m', 'Initial release' ), $root );

			$ok = $this->run_process( array( '/bin/bash', '-c', $script ), $root, array( 'GITHUB_REF_NAME' => 'v1.2.3' ) );
			self::assertSame( 0, $ok['code'], $ok['stderr'] );
			self::assertFileExists( $root . '/demo-plugin-1.2.3.zip' );

			$mismatch = $this->run_process( array( '/bin/bash', '-c', $script ), $root, array( 'GITHUB_REF_NAME' => 'v9.9.9' ) );
			self::assertNotSame( 0, $mismatch['code'] );
			self::assertStringContainsString( '::error::Header Version mismatch', $mismatch['stdout'] );

			$wp_variant_plugin = "<?php\n/*\n * plugin name: Demo\n * version: 2.0.0-beta.1\n * update uri: https://github.com/acme-org/demo-plugin */\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary WordPress header variation fixture.
			self::assertNotFalse( file_put_contents( $root . '/demo-plugin.php', $wp_variant_plugin ) );
			$this->run_process( array( 'git', 'add', 'demo-plugin.php' ), $root );
			$this->run_process( array( 'git', 'commit', '--quiet', '-m', 'Lowercase headers and inline comment close' ), $root );

			$variant_ok = $this->run_process( array( '/bin/bash', '-c', $script ), $root, array( 'GITHUB_REF_NAME' => 'v2.0.0-beta.1' ) );
			self::assertSame( 0, $variant_ok['code'], $variant_ok['stderr'] );
			self::assertFileExists( $root . '/demo-plugin-2.0.0-beta.1.zip' );

			$bad_php = "<?php\n/**\n * Plugin Name: Demo\n * Version: 1.2.4\n * Update URI: https://github.com/acme-org/demo-plugin\n */\nfunction broken( {\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary invalid PHP fixture.
			self::assertNotFalse( file_put_contents( $root . '/demo-plugin.php', $bad_php ) );
			$this->run_process( array( 'git', 'add', 'demo-plugin.php' ), $root );
			$this->run_process( array( 'git', 'commit', '--quiet', '-m', 'Syntax error' ), $root );

			$syntax_fail = $this->run_process( array( '/bin/bash', '-c', $script ), $root, array( 'GITHUB_REF_NAME' => 'v1.2.4' ) );
			self::assertNotSame( 0, $syntax_fail['code'] );
		} finally {
			$this->remove_tree( $root );
		}
	}

	public function test_generated_publish_script_marks_prerelease_tags_and_keeps_stable_tags_regular(): void {
		$built = TagReleaseWorkflowSnippet::build(
			'plugin',
			'demo-plugin/demo-plugin.php',
			'https://github.com/acme-org/demo-plugin',
			'demo-plugin',
			'main'
		);
		self::assertNotNull( $built );

		$matches = array();
		self::assertSame(
			1,
			preg_match( '/- name: Publish GitHub Release\n\s+env:\n\s+GH_TOKEN: [^\n]+\n\s+run: \|\n((?: {10}.*\n)+)/', $built['yaml'], $matches )
		);
		if ( ! isset( $matches[1] ) ) {
			self::fail( 'Expected the generated publish shell script.' );
		}
		$script = preg_replace( '/^ {10}/m', '', $matches[1] );
		self::assertIsString( $script );

		$root = sys_get_temp_dir() . '/ran-tag-yaml-publish-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary publish fixture.
		self::assertTrue( mkdir( $root . '/bin', 0700, true ) );
		try {
			$log_file = $root . '/gh.log';
			$gh_stub  = "#!/bin/sh\n" . 'printf \'%s\n\' "$*" >> ' . escapeshellarg( $log_file ) . "\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temporary gh stub binary.
			self::assertNotFalse( file_put_contents( $root . '/bin/gh', $gh_stub ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make temporary gh stub executable.
			self::assertTrue( chmod( $root . '/bin/gh', 0700 ) );

			$path = getenv( 'PATH' );
			$env  = array(
				'PATH' => $root . '/bin:' . ( is_string( $path ) && '' !== $path ? $path : '/usr/bin:/bin' ),
			);

			$stable = $this->run_process( array( '/bin/bash', '-c', $script ), $root, $env + array( 'GITHUB_REF_NAME' => 'v1.2.3' ) );
			self::assertSame( 0, $stable['code'], $stable['stderr'] );

			$preview = $this->run_process( array( '/bin/bash', '-c', $script ), $root, $env + array( 'GITHUB_REF_NAME' => 'v2.0.0-beta.1' ) );
			self::assertSame( 0, $preview['code'], $preview['stderr'] );

			$build_meta = $this->run_process( array( '/bin/bash', '-c', $script ), $root, $env + array( 'GITHUB_REF_NAME' => 'v1.2.3+build-1' ) );
			self::assertSame( 0, $build_meta['code'], $build_meta['stderr'] );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read temporary gh invocation log.
			$log = file_get_contents( $log_file );
			self::assertIsString( $log );
			$lines = array_values( array_filter( explode( "\n", trim( $log ) ), static fn ( string $line ): bool => '' !== $line ) );
			self::assertSame(
				array(
					'release create v1.2.3 demo-plugin-1.2.3.zip --draft --verify-tag --generate-notes',
					'release edit v1.2.3 --draft=false',
					'release create v2.0.0-beta.1 demo-plugin-2.0.0-beta.1.zip --draft --verify-tag --generate-notes --prerelease',
					'release edit v2.0.0-beta.1 --draft=false',
					'release create v1.2.3+build-1 demo-plugin-1.2.3+build-1.zip --draft --verify-tag --generate-notes',
					'release edit v1.2.3+build-1 --draft=false',
				),
				$lines
			);
		} finally {
			$this->remove_tree( $root );
		}
	}

	/**
	 * @param list<string>          $command
	 * @param array<string, string> $env
	 * @return array{code:int,stdout:string,stderr:string}
	 */
	private function run_process( array $command, string $cwd, array $env = array() ): array {
		$path        = getenv( 'PATH' );
		$process_env = array_merge(
			array( 'PATH' => is_string( $path ) && '' !== $path ? $path : '/usr/bin:/bin' ),
			$env
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Runs the generated workflow build step against an isolated temporary Git fixture.
		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes,
			$cwd,
			$process_env
		);
		self::assertIsResource( $process );
		$stdout = (string) stream_get_contents( $pipes[1] );
		$stderr = (string) stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated fixture pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated fixture pipe.
		fclose( $pipes[2] );
		$code = proc_close( $process );

		return array(
			'code'   => $code,
			'stdout' => $stdout,
			'stderr' => $stderr,
		);
	}

	private function remove_tree( string $root ): void {
		if ( ! is_dir( $root ) ) {
			return;
		}
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $item ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated temporary Git fixture.
			$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated temporary Git fixture root.
		rmdir( $root );
	}
}
