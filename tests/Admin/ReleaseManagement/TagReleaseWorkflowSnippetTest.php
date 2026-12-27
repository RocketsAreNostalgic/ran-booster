<?php
/**
 * Unit tests for the standalone tag-triggered GitHub Actions release workflow snippet.
 *
 * @package RAN\Booster\Tests
 */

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
use RAN\Tests\Support\AssertsMarkupStrings;

final class TagReleaseWorkflowSnippetTest extends TestCase {
	use AssertsMarkupStrings;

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
		self::assert_contains_all(
			$yaml,
			array(
				'actions/checkout@d23441a48e516b6c34aea4fa41551a30e30af803 # v6.1.0',
				'persist-credentials: false',
				"permissions:\n  contents: write",
				"on:\n  push:\n    tags:\n      - 'v*'",
				'runs-on: ubuntu-24.04',
				"SLUG='my-plugin'",
				'Packages committed files only and ignores untracked/generated build output.',
				'replace git archive by staging and zipping the built directory (e.g., zip).',
				'git archive --format=zip --prefix="${SLUG}/" -o "$ZIP" HEAD',
				'${STAGE}/${SLUG}/my-plugin.php',
				"'https://github.com/acme-org/my-plugin'",
				'php -l >/dev/null',
				'CREATE_ARGS=(--draft --verify-tag --generate-notes)',
				'CREATE_ARGS+=(--prerelease)',
				'gh release create "$GITHUB_REF_NAME" "$ZIP" "${CREATE_ARGS[@]}"',
				'gh release edit "$GITHUB_REF_NAME" --draft=false',
			)
		);
		self::assert_omits_all( $yaml, array( 'pull_request_target', 'RocketsAreNostalgic/.github' ) );
		self::assertDoesNotMatchRegularExpression( '/uses:\s*[^@\s]+@v[0-9]/', $yaml );
	}

	public function test_checkout_sha_matches_quality_workflow_pin(): void {
		$quality = self::read_file( dirname( __DIR__, 3 ) . '/.github/workflows/quality.yml' );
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
		self::assert_contains_all( $built['yaml'], array( '${STAGE}/${SLUG}/style.css', "SLUG='starter-theme'" ) );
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

	public function test_for_package_omits_subdirectory_packages_and_missing_status(): void {
		$package = self::package( identifier: 'my-plugin/my-plugin.php', subdirectory: 'packages/my-plugin' );
		$status  = self::tracking_status( identifier: 'my-plugin/my-plugin.php', eligibility_code: ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED, update_uri: '', slug: '' );

		self::assertNull( TagReleaseWorkflowSnippet::for_package( $package, $status ) );
		self::assertNull( TagReleaseWorkflowSnippet::for_package( $package, null ) );
	}

	/**
	 * @return iterable<string, array{string, string, string, string, string, 5?: string}>
	 */
	public static function omitted_or_unsafe_inputs(): iterable {
		yield 'bitbucket provider' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://bitbucket.org/acme-org/my-plugin', 'my-plugin', 'main' );
		yield 'custom git host' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://git.example.test/acme-org/my-plugin', 'my-plugin', 'main' );
		yield 'subdirectory package' => array( 'plugin', 'my-plugin/my-plugin.php', 'https://github.com/acme-org/my-plugin', 'my-plugin', 'main', 'packages/my-plugin' );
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

	#[DataProvider( 'omitted_or_unsafe_inputs' )]
	public function test_rejects_unsupported_and_unsafe_inputs(
		string $type,
		string $identifier,
		string $expected_update_uri,
		string $slug,
		string $branch,
		string $subdirectory = ''
	): void {
		self::assertNull(
			TagReleaseWorkflowSnippet::build( $type, $identifier, $expected_update_uri, $slug, $branch, $subdirectory )
		);
	}

	public function test_renders_copy_yaml_disclosure_and_github_link_inside_release_management_display(): void {
		$html = self::render_display(
			branch: 'trunk',
			eligibility_code: ReleaseTrackingEligibility::MISSING_UPDATE_URI
		);

		self::assertStringNotContainsString( 'package-release-workflow-yaml', $html );
		self::assert_contains_all(
			$html,
			array(
				'data-ran-booster-release-setup-guide-open="switch_panel"',
				'data-ran-booster-release-setup-guide-source',
				'Release setup guide',
				'aria-label="Copy Update URI header"',
				'aria-label="Copy YAML"',
				'aria-label="Copy tag command"',
				'actions/checkout@d23441a48e516b6c34aea4fa41551a30e30af803 # v6.1.0',
				'<code>git archive</code> packages committed files only and ignores untracked or generated build output',
				'replace <code>git archive</code> by staging and zipping the built directory (for example with <code>zip</code>).',
				'href="https://github.com/acme-org/example-plugin/new/trunk?filename=.github/workflows/release.yml"',
				'target="_blank" rel="noopener noreferrer"',
				ExternalLinkMarker::markup(),
				'To publish a new release, push a version tag:',
				'<code data-copy-value>git tag vX.Y.Z &amp;&amp; git push origin vX.Y.Z</code>',
			)
		);
		self::assertSame( 3, substr_count( $html, 'class="button ran-booster-copy-value__button hide-if-no-js" data-copy-value-button' ) );
		$cancel_pos = strpos( $html, 'data-ran-booster-switch-releases-cancel' );
		$guide_pos  = strpos( $html, 'data-ran-booster-release-setup-guide-open="switch_panel"' );
		self::assertIsInt( $cancel_pos );
		self::assertIsInt( $guide_pos );
		self::assertGreaterThan( $cancel_pos, $guide_pos );

		// Releases package places Release setup guide right-aligned in the Release readiness footer band.
		$release_html = self::render_display(
			source: 'release_asset',
			revision: 2,
			branch: 'trunk',
			eligibility_code: ReleaseTrackingEligibility::ELIGIBLE
		);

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
		$cases = array(
			'bitbucket provider'   => self::render_display(
				provider: 'bb',
				eligibility_code: ReleaseTrackingEligibility::UNSUPPORTED_PROVIDER,
				update_uri: 'https://bitbucket.org/acme-org/example-plugin'
			),
			'subdirectory package' => self::render_display(
				subdirectory: 'packages/example',
				eligibility_code: ReleaseTrackingEligibility::SUBDIRECTORY_NOT_SUPPORTED,
				update_uri: '',
				slug: ''
			),
		);

		foreach ( $cases as $label => $html ) {
			self::assertStringContainsString( 'data-ran-booster-ui-disclosure="package-switch-to-releases"', $html, $label );
			self::assert_omits_all( $html, array( 'package-release-workflow-yaml', 'Open in GitHub' ), $label );
		}
	}

	public function test_generated_build_and_verify_script_validates_headers_and_rejects_mismatches(): void {
		$script = self::extract_workflow_script( '/- name: Build and verify package ZIP\n\s+run: \|\n((?: {10}.*\n)+)/' );
		$root   = sys_get_temp_dir() . '/ran-tag-yaml-proof-' . bin2hex( random_bytes( 6 ) );
		self::make_dir( $root );

		try {
			$this->run_process( array( 'git', 'init', '--quiet' ), $root );

			$this->commit_plugin(
				$root,
				"<?php\n/**\n * Plugin Name: Demo\n * Version: 1.2.3\n * Update URI: https://github.com/acme-org/demo-plugin\n */\n",
				'Initial release',
				true
			);
			$ok = $this->run_process( array( '/bin/bash', '-c', $script ), $root, array( 'GITHUB_REF_NAME' => 'v1.2.3' ) );
			self::assertSame( 0, $ok['code'], $ok['stderr'] );
			self::assertFileExists( $root . '/demo-plugin-1.2.3.zip' );

			$mismatch = $this->run_process( array( '/bin/bash', '-c', $script ), $root, array( 'GITHUB_REF_NAME' => 'v9.9.9' ) );
			self::assertNotSame( 0, $mismatch['code'] );
			self::assertStringContainsString( '::error::Header Version mismatch', $mismatch['stdout'] );

			$this->commit_plugin(
				$root,
				"<?php\n/*\n * plugin name: Demo\n * version: 2.0.0-beta.1\n * update uri: https://github.com/acme-org/demo-plugin */\n",
				'Lowercase headers and inline comment close'
			);
			$variant_ok = $this->run_process( array( '/bin/bash', '-c', $script ), $root, array( 'GITHUB_REF_NAME' => 'v2.0.0-beta.1' ) );
			self::assertSame( 0, $variant_ok['code'], $variant_ok['stderr'] );
			self::assertFileExists( $root . '/demo-plugin-2.0.0-beta.1.zip' );

			$this->commit_plugin(
				$root,
				"<?php\n/**\n * Plugin Name: Demo\n * Version: 1.2.4\n * Update URI: https://github.com/acme-org/demo-plugin\n */\nfunction broken( {\n",
				'Syntax error'
			);
			$syntax_fail = $this->run_process( array( '/bin/bash', '-c', $script ), $root, array( 'GITHUB_REF_NAME' => 'v1.2.4' ) );
			self::assertNotSame( 0, $syntax_fail['code'] );
		} finally {
			$this->remove_tree( $root );
		}
	}

	public function test_generated_publish_script_marks_prerelease_tags_and_keeps_stable_tags_regular(): void {
		$script = self::extract_workflow_script( '/- name: Publish GitHub Release\n\s+env:\n\s+GH_TOKEN: [^\n]+\n\s+run: \|\n((?: {10}.*\n)+)/' );
		$root   = sys_get_temp_dir() . '/ran-tag-yaml-publish-' . bin2hex( random_bytes( 6 ) );
		self::make_dir( $root . '/bin' );

		try {
			$log_file = $root . '/gh.log';
			self::write_file( $root . '/bin/gh', "#!/bin/sh\n" . 'printf \'%s\n\' "$*" >> ' . escapeshellarg( $log_file ) . "\n" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make temporary gh stub executable.
			self::assertTrue( chmod( $root . '/bin/gh', 0700 ) );

			$path = getenv( 'PATH' );
			$env  = array( 'PATH' => $root . '/bin:' . ( is_string( $path ) && '' !== $path ? $path : '/usr/bin:/bin' ) );

			foreach ( array( 'v1.2.3', 'v2.0.0-beta.1', 'v1.2.3+build-1' ) as $tag ) {
				$result = $this->run_process( array( '/bin/bash', '-c', $script ), $root, $env + array( 'GITHUB_REF_NAME' => $tag ) );
				self::assertSame( 0, $result['code'], $tag . ': ' . $result['stderr'] );
			}

			$lines = array_values( array_filter( explode( "\n", trim( self::read_file( $log_file ) ) ), static fn ( string $line ): bool => '' !== $line ) );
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

	private static function package(
		string $identifier = 'example/example.php',
		string $provider = 'gh',
		string $source = 'branch',
		int $revision = 1,
		string $subdirectory = '',
		string $branch = 'main'
	): AdminPackageProjection {
		return new AdminPackageProjection(
			'plugin',
			$identifier,
			'Example Plugin',
			$provider,
			$source,
			$revision,
			'manual',
			'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=' . rawurlencode( $identifier ),
			$subdirectory,
			$branch
		);
	}

	private static function tracking_status(
		string $identifier = 'example/example.php',
		string $source = 'branch',
		int $revision = 1,
		string $eligibility_code = ReleaseTrackingEligibility::ELIGIBLE,
		string $update_uri = 'https://github.com/acme-org/example-plugin',
		string $slug = 'example'
	): ReleaseTrackingStatus {
		return new ReleaseTrackingStatus(
			'plugin',
			$identifier,
			$source,
			$revision,
			'101',
			'manual',
			new ReleaseTrackingEligibility( $eligibility_code, $update_uri, $slug )
		);
	}

	private static function render_display(
		string $provider = 'gh',
		string $source = 'branch',
		int $revision = 1,
		string $subdirectory = '',
		string $branch = 'main',
		string $eligibility_code = ReleaseTrackingEligibility::ELIGIBLE,
		string $update_uri = 'https://github.com/acme-org/example-plugin',
		string $slug = 'example'
	): string {
		$package = self::package( provider: $provider, source: $source, revision: $revision, subdirectory: $subdirectory, branch: $branch );
		$status  = self::tracking_status( source: $source, revision: $revision, eligibility_code: $eligibility_code, update_uri: $update_uri, slug: $slug );

		ob_start();
		( new ReleaseManagementDisplay() )->render_settings( $package, $status, $package->settings_url() );
		return (string) ob_get_clean();
	}

	private static function extract_workflow_script( string $pattern ): string {
		$built = TagReleaseWorkflowSnippet::build(
			'plugin',
			'demo-plugin/demo-plugin.php',
			'https://github.com/acme-org/demo-plugin',
			'demo-plugin',
			'main'
		);
		self::assertNotNull( $built );

		$matches = array();
		self::assertSame( 1, preg_match( $pattern, $built['yaml'], $matches ) );
		self::assertArrayHasKey( 1, $matches );
		$script = preg_replace( '/^ {10}/m', '', $matches[1] );
		self::assertIsString( $script );

		return $script;
	}

	private function commit_plugin( string $root, string $contents, string $message, bool $stage = false ): void {
		self::write_file( $root . '/demo-plugin.php', $contents );
		if ( $stage ) {
			$this->run_process( array( 'git', 'add', 'demo-plugin.php' ), $root );
		}
		$this->run_process(
			array( 'git', '-c', 'user.email=test@example.test', '-c', 'user.name=Test', 'commit', '--quiet', '-a', '-m', $message ),
			$root
		);
	}

	private static function make_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary workflow fixture directory.
		self::assertTrue( mkdir( $path, 0700, true ) );
	}

	private static function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated temporary workflow fixture file.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	private static function read_file( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads local workflow contract or temporary stub log.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents );

		return $contents;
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
		foreach ( $pipes as $pipe ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated fixture pipe.
			fclose( $pipe );
		}

		return array(
			'code'   => proc_close( $process ),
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
