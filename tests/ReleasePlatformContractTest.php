<?php

declare(strict_types=1);

namespace RAN\Tests;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminIcon;

/**
 * Verifies release-packaging policy, manifests, scripts, and attribution contracts
 * using direct local file and process primitives.
 */
final class ReleasePlatformContractTest extends TestCase {
	private const RUNTIME_PACKAGING_POLICY = array(
		'rocketsarenostalgic/booster-github'     => array(
			'repository'   => 'RocketsAreNostalgic/ran-booster-github',
			'archive_root' => 'vendor/rocketsarenostalgic/booster-github',
			'surfaces'     => array( 'file:LICENSE', 'directory:languages', 'directory:src' ),
			'build_role'   => null,
		),
		'rocketsarenostalgic/updater-support'    => array(
			'repository'   => 'RocketsAreNostalgic/ran-updater-support',
			'archive_root' => 'vendor/rocketsarenostalgic/updater-support',
			'surfaces'     => array( 'file:LICENSE', 'directory:src' ),
			'build_role'   => null,
		),
		'rocketsarenostalgic/wp-branch-updater'  => array(
			'repository'   => 'RocketsAreNostalgic/ran-wp-branch-updater',
			'archive_root' => 'vendor/rocketsarenostalgic/wp-branch-updater',
			'surfaces'     => array( 'file:LICENSE', 'directory:src' ),
			'build_role'   => null,
		),
		'rocketsarenostalgic/wp-release-updater' => array(
			'repository'   => 'RocketsAreNostalgic/ran-wp-release-updater',
			'archive_root' => 'vendor/rocketsarenostalgic/wp-release-updater',
			'surfaces'     => array( 'file:LICENSE', 'file:bootstrap.php', 'file:json-manifest.php', 'file:runtime-copy.json', 'file:runtime.php', 'directory:src' ),
			'build_role'   => 'neutral-updater',
		),
	);

	public function test_composer_declares_the_zip_runtime_requirement(): void {
		$composer = $this->read_repo_json( 'composer.json' );

		self::assertSame( '*', $composer['require']['ext-zip'] ?? null );
	}

	public function test_runtime_packaging_policy_owns_the_exact_package_set_and_surfaces(): void {
		$policy = $this->read_repo_json( 'runtime-packaging-policy.json' );

		self::assertSame( 'ran-booster-runtime-packaging', $policy['schema'] ?? null );
		self::assertSame( 1, $policy['schema_version'] ?? null );

		$expected = array_map(
			static fn( array $record ): array => array(
				'repository'   => $record['repository'],
				'archive_root' => $record['archive_root'],
				'surfaces'     => array_map(
					static function ( string $spec ): array {
						list( $kind, $path ) = explode( ':', $spec, 2 );
						return array(
							'path' => $path,
							'kind' => $kind,
						);
					},
					$record['surfaces']
				),
				'build_role'   => $record['build_role'],
			),
			self::RUNTIME_PACKAGING_POLICY
		);

		$actual = array_map(
			static fn( array $record ): array => array(
				'repository'   => $record['repository'] ?? null,
				'archive_root' => $record['archive_root'] ?? null,
				'surfaces'     => $record['surfaces'] ?? null,
				'build_role'   => $record['build_role'] ?? null,
			),
			$this->index_by_name( $policy['packages'] ?? null )
		);

		self::assertSame( $expected, $actual );
	}

	public function test_composer_lock_pins_exactly_the_policy_approved_packages(): void {
		$lock           = $this->read_repo_json( 'composer.lock' );
		$policy         = $this->read_repo_json( 'runtime-packaging-policy.json' );
		$by_name        = $this->index_by_name( $lock['packages'] ?? null );
		$policy_by_name = $this->index_by_name( $policy['packages'] ?? null );

		self::assertCount( count( self::RUNTIME_PACKAGING_POLICY ), $by_name );
		self::assertSame( array_keys( $policy_by_name ), array_keys( $by_name ) );

		$version_pattern = '/^v?[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/D';
		foreach ( $policy_by_name as $name => $record ) {
			$package    = $by_name[ $name ];
			$repository = $record['repository'] ?? null;
			$reference  = $package['source']['reference'] ?? null;
			self::assertIsString( $repository );
			self::assertIsString( $reference );
			self::assertMatchesRegularExpression( '/^[0-9a-f]{40}$/D', $reference );
			self::assertMatchesRegularExpression( $version_pattern, (string) ( $package['version'] ?? '' ) );
			self::assertSame( 'git', $package['source']['type'] ?? null );
			self::assertSame( 'https://github.com/' . $repository . '.git', $package['source']['url'] ?? null );
			self::assertSame( 'zip', $package['dist']['type'] ?? null );
			self::assertSame( $reference, $package['dist']['reference'] ?? null );
			self::assertSame(
				'https://api.github.com/repos/' . $repository . '/zipball/' . $reference,
				$package['dist']['url'] ?? null
			);
		}
	}

	public function test_runtime_dependency_verifier_accepts_current_lock_and_policy(): void {
		$result = $this->run_verifier_with_overrides();

		self::assertSame( 0, $result['exit'], $result['stderr'] );
		$records = array_filter( explode( "\n", trim( $result['stdout'] ) ) );
		self::assertCount( count( self::RUNTIME_PACKAGING_POLICY ), $records );
	}

	public function test_runtime_dependency_packaging_projection_has_stable_typed_fields(): void {
		$lock   = $this->read_repo_json( 'composer.lock' );
		$result = $this->run_verifier_with_overrides( null, null, array( '--packaging' ) );
		self::assertSame( 0, $result['exit'], $result['stderr'] );

		$lock_by_name = $this->index_by_name( $lock['packages'] ?? null );
		$records      = array_filter( explode( "\n", trim( $result['stdout'] ) ) );
		self::assertCount( count( self::RUNTIME_PACKAGING_POLICY ), $records );

		$seen_neutral_updater = false;
		foreach ( $records as $line ) {
			$fields = explode( "\t", $line );
			self::assertCount( 7, $fields );
			list( $name, $version, $reference, $repository, $root, $surface_specs, $role ) = $fields;
			self::assertArrayHasKey( $name, self::RUNTIME_PACKAGING_POLICY );
			$expected = self::RUNTIME_PACKAGING_POLICY[ $name ];
			self::assertSame( $lock_by_name[ $name ]['version'] ?? null, $version );
			self::assertSame( $lock_by_name[ $name ]['source']['reference'] ?? null, $reference );
			self::assertSame( $expected['repository'], $repository );
			self::assertSame( $expected['archive_root'], $root );
			self::assertSame( implode( ',', $expected['surfaces'] ), $surface_specs );
			self::assertSame( $expected['build_role'] ?? '-', $role );
			if ( 'neutral-updater' === $role ) {
				self::assertFalse( $seen_neutral_updater );
				$seen_neutral_updater = true;
			}
		}
		self::assertTrue( $seen_neutral_updater );
	}

	public function test_runtime_dependency_verifier_rejects_unexpected_package_at_the_same_count(): void {
		$lock = $this->read_repo_json( 'composer.lock' );
		self::assertIsArray( $lock['packages'] ?? null );
		self::assertIsArray( $lock['packages'][0] ?? null );
		$lock['packages'][0]['name'] = 'rocketsarenostalgic/unexpected-runtime';

		$result = $this->run_verifier_with_overrides( $lock );
		self::assertNotSame( 0, $result['exit'] );
		self::assertStringContainsString( 'unexpected production package', $result['stderr'] );
	}

	public function test_runtime_dependency_verifier_rejects_repository_drift(): void {
		$policy = $this->read_repo_json( 'runtime-packaging-policy.json' );
		self::assertIsArray( $policy['packages'][0] ?? null );
		$policy['packages'][0]['repository'] = 'RocketsAreNostalgic/not-the-locked-package';

		$result = $this->run_verifier_with_overrides( null, $policy );
		self::assertNotSame( 0, $result['exit'] );
	}

	public function test_runtime_dependency_verifier_rejects_nested_surface_policy(): void {
		$policy = $this->read_repo_json( 'runtime-packaging-policy.json' );
		self::assertIsArray( $policy['packages'][0] ?? null );
		self::assertIsArray( $policy['packages'][0]['surfaces'][0] ?? null );
		$policy['packages'][0]['surfaces'][0]['path'] = 'nested/LICENSE';

		$result = $this->run_verifier_with_overrides( null, $policy );
		self::assertNotSame( 0, $result['exit'] );
		self::assertStringContainsString( 'invalid top-level surface', $result['stderr'] );
	}

	public function test_release_scripts_consume_the_shared_typed_packaging_projection(): void {
		foreach ( array( 'scripts/build-release.sh', 'scripts/verify-release.sh' ) as $script_path ) {
			$script = $this->read_repo_text( $script_path );
			self::assert_contains_all( $script, array( 'runtime-packaging-policy.json', 'scripts/verify-runtime-dependencies.php', '--packaging', 'package_roots=()', 'package_surface_specs=()', 'surface_kind=${surface_spec%%:*}' ) );
			self::assert_contains_none( $script, array( 'updater_repository=', 'dcd9ce2ca20769dc35d6b6bfd46042c17aa53bd3' ) );
		}
	}

	public function test_release_scripts_preserve_surface_kinds_and_reject_symlinks(): void {
		self::assert_contains_all( $this->read_repo_text( 'scripts/build-release.sh' ), array( 'verify-runtime-dependencies.php" --verify-install', '-type l -print -quit | grep -q .' ) );
		self::assert_contains_all( $this->read_repo_text( 'scripts/verify-release.sh' ), array( 'verify-runtime-dependencies.php" --verify-install', 'release archive must not contain symbolic links' ) );
		self::assert_contains_all(
			$this->read_repo_text( 'scripts/verify-runtime-dependencies.php' ),
			array(
				'surface is missing or changed kind',
				'directory surface contains an empty directory',
				'package root is missing or symbolic',
				'directory surface contains a symbolic link',
			)
		);
	}

	public function test_core_release_file_manifest_does_not_duplicate_package_surfaces(): void {
		$manifest = $this->read_repo_text( 'release-files.txt' );
		self::assertStringNotContainsString( 'vendor/rocketsarenostalgic/', $manifest );
		self::assertStringContainsString( 'runtime-packaging-policy.json', $manifest );
	}

	public function test_the_generated_built_with_record_is_declared_built_and_verified(): void {
		self::assertStringContainsString( 'ran-booster-packages.json', $this->read_repo_text( 'release-files.txt' ) );
		self::assert_contains_all( $this->read_repo_text( 'scripts/build-release.sh' ), array( '"$stage_root/ran-booster-packages.json"', 'ran-booster-built-with' ) );
		self::assert_contains_all(
			$this->read_repo_text( 'scripts/verify-release.sh' ),
			array(
				"'ran-booster-packages.json'",
				'ran-booster-built-with',
				"'ran-booster/ran-booster-packages.json'",
				'installed built-with package record does not match composer.lock',
			)
		);
		self::assertStringNotContainsString( 'ran-booster-packages.json', $this->read_repo_text( '.gitattributes' ), 'The record is generated only; it is never a source file.' );
	}

	public function test_quality_keeps_packaging_policy_in_the_repository_owned_archive_boundary(): void {
		$quality = $this->read_repo_text( '.github/workflows/quality.yml' );
		$release = $this->read_repo_text( '.github/workflows/release-please.yml' );
		$builder = $this->read_repo_text( 'scripts/build-release.sh' );

		self::assertStringContainsString( 'bash scripts/build-release.sh', $quality );
		self::assert_contains_all( $builder, array( 'runtime-packaging-policy.json', 'scripts/verify-runtime-dependencies.php' ) );
		self::assertStringNotContainsString( 'runtime-packaging-policy.json', $release );
		self::assert_contains_none( $quality, array( 'for trust_path in \\', 'Check out locked neutral updater source', 'dcd9ce2ca20769dc35d6b6bfd46042c17aa53bd3' ) );
	}

	public function test_disposable_lifecycle_fixture_uses_the_vendored_updaters_stable_user_agent(): void {
		$updater = $this->read_repo_text( $this->neutral_updater_archive_root() . '/src/Provider/GitHub/GitHubReleaseSource.php' );
		$fixture = $this->read_repo_text( 'tests/Integration/phase-4.4-core-disposable-harness.php' );

		self::assertMatchesRegularExpression( "/'User-Agent'\\s*=>\\s*'ran-wp-release-updater'/", $updater );
		self::assertStringContainsString( "'ran-wp-release-updater' !== ( \$headers['User-Agent'] ?? null )", $fixture );
	}

	public function test_release_verifier_requires_the_supported_core_and_policy_driven_runtime_proofs(): void {
		self::assert_contains_all(
			$this->read_repo_text( 'scripts/verify-release.sh' ),
			array(
				"define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 17 );",
				"define( 'RAN_BOOSTER_ADDON_API_VERSION', 18 );",
				"define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );",
				"define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', PortabilityFacade::API_VERSION );",
				'public const API_VERSION = 6;',
				'runtime-packaging-policy.json',
				'compare_runtime_package',
				'package_surface_specs',
			)
		);
	}

	public function test_builder_verifies_the_archive_before_publishing_it_to_the_build_directory(): void {
		$script = $this->read_repo_text( 'scripts/build-release.sh' );

		$verify = strpos( $script, 'bash "$script_dir/verify-release.sh" "$tmp_archive" "$expected_version" "$commit"' );
		$move   = strpos( $script, 'mv -f "$tmp_archive" "$build_dir/$archive_name"' );
		self::assertIsInt( $verify );
		self::assertIsInt( $move );
		self::assertTrue( $verify < $move );
	}

	public function test_release_archive_ships_notice_and_readme_with_third_party_attributions(): void {
		$manifest = array_values(
			array_filter(
				array_map( 'trim', explode( "\n", $this->read_repo_text( 'release-files.txt' ) ) ),
				static fn( string $line ): bool => '' !== $line && ! str_starts_with( $line, '#' )
			)
		);
		self::assertContains( 'NOTICE.md', $manifest );
		self::assertContains( 'readme.txt', $manifest );

		self::assert_contains_all(
			$this->read_repo_text( 'scripts/verify-release.sh' ),
			array( "'NOTICE.md'", "'readme.txt'", "'ran-booster/NOTICE.md'" )
		);

		$admin_icon_source = $this->read_repo_text( 'RAN/Admin/Component/AdminIcon.php' );
		self::assertSame( 1, preg_match( '/private const array FILLED_16_PATHS = array\((.*?)\n\t\);/s', $admin_icon_source, $filled_block ) );
		preg_match_all( '/^\t\t\'([a-z0-9-]+)\'\s+=>\s+array\(/m', $filled_block[1] ?? '', $filled_matches );
		$octicons_keys = array_values(
			array_filter(
				$filled_matches[1],
				static fn( string $key ): bool => str_contains( AdminIcon::markup( $key ), 'viewBox="0 0 16 16"' )
			)
		);
		self::assertContains( 'repo', $octicons_keys );
		$octicons_count = count( $octicons_keys );
		self::assertSame( 30, $octicons_count );

		$notice          = $this->normalize_prose_whitespace( $this->read_repo_text( 'NOTICE.md' ) );
		$readme          = $this->normalize_prose_whitespace( $this->read_repo_text( 'readme.txt' ) );
		$shared_required = array(
			'Rockets Are Nostalgic™',
			'RAN Booster™',
			'WordPress, GitHub, Bitbucket, Atlassian, GitLab, Codeberg, and WP Pusher are trademarks of their respective owners. Rockets Are Nostalgic is independent and is not affiliated with or endorsed by any of them.',
			'Third-party trademarks and brand icons remain the property of their respective owners and are excluded from the GPL license; they are used solely to identify compatible services.',
			'@primer/octicons',
			$octicons_count . ' UI and domain glyphs',
			'Copyright (c) 2026 GitHub Inc.',
			'MIT License',
			'WP Pusher 3.0.13',
			'ran/admin-shell',
			'HTMX 2.0.10',
			'@wordpress/ui',
		);

		foreach ( array(
			'NOTICE.md'  => $notice,
			'readme.txt' => $readme,
		) as $file_name => $document ) {
			self::assert_contains_all( $document, $shared_required, $file_name . ' must retain required attribution/notice text: ' );
			self::assertStringNotContainsString( 'mark-github', $document, $file_name . ' must not retain retired mark-github attribution.' );
		}

		self::assert_contains_all(
			$notice,
			array_merge(
				array_map( static fn( string $key ): string => '`' . $key . '`', $octicons_keys ),
				array_map( static fn( array $record ): string => $record['archive_root'] . '/LICENSE', array_values( self::RUNTIME_PACKAGING_POLICY ) ),
				array(
					'assets/lib/ran-booster-wp-ui-static.css',
					'assets/lib/ran-booster-wpds-tokens.css',
					'Permission is hereby granted, free of charge',
				)
			)
		);
	}

	public function test_public_notice_and_guide_docs_enforce_trademark_and_readme_guardrails(): void {
		$readme = $this->normalize_prose_whitespace( $this->read_repo_text( 'readme.txt' ) );

		self::assert_contains_all(
			$readme,
			array(
				'RAN Booster by Rockets Are Nostalgic',
				'Notices & trademarks:',
				'https://github.com/RocketsAreNostalgic/ran-booster/blob/main/NOTICE.md',
				'Booster ignores the retired exact-file constant',
			)
		);

		foreach ( array( 'NOTICE.md', 'readme.txt', 'README.md', 'CONTRIBUTING.md', 'docs/custom-git-vendors.md' ) as $doc_path ) {
			$doc_text = $this->read_repo_text( $doc_path );
			self::assertStringNotContainsString( 'TRADEMARKS.md', $doc_text, $doc_path . ' must not link to unpublished TRADEMARKS.md.' );
			self::assertStringNotContainsString( '®', $doc_text, $doc_path . ' must use ™ only and never ®.' );
		}
	}

	public function test_core_manifests_declare_consistent_gpl_2_or_later_license(): void {
		$plugin   = $this->read_repo_text( 'ran-booster.php' );
		$composer = $this->read_repo_json( 'composer.json' );
		$readme   = $this->read_repo_text( 'readme.txt' );

		self::assertMatchesRegularExpression( '/^[ \t]*\*[ \t]*License:[ \t]*GPL-2\.0-or-later[ \t]*$/m', $plugin );
		self::assertSame( 'GPL-2.0-or-later', $composer['license'] ?? null );
		self::assertMatchesRegularExpression( '/^License:[ \t]*GPL-2\.0-or-later[ \t]*$/m', $readme );
	}

	private function repo_path( string $relative ): string {
		return dirname( __DIR__ ) . '/' . $relative;
	}

	private function read_repo_text( string $relative ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$text = file_get_contents( $this->repo_path( $relative ) );
		self::assertIsString( $text );
		return $text;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function read_repo_json( string $relative ): array {
		$document = json_decode( $this->read_repo_text( $relative ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $document );
		return $document;
	}

	/**
	 * @param mixed $records
	 * @return array<string, array<string, mixed>>
	 */
	private function index_by_name( mixed $records ): array {
		self::assertIsArray( $records );
		$by_name = array();
		foreach ( $records as $record ) {
			self::assertIsArray( $record );
			$name = $record['name'] ?? null;
			self::assertIsString( $name );
			self::assertArrayNotHasKey( $name, $by_name );
			$by_name[ $name ] = $record;
		}
		return $by_name;
	}

	/**
	 * @param array<int, string> $needles
	 */
	private static function assert_contains_all( string $haystack, array $needles, string $message_prefix = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack, '' !== $message_prefix ? $message_prefix . $needle : '' );
		}
	}

	/**
	 * @param array<int, string> $needles
	 */
	private static function assert_contains_none( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack, $message );
		}
	}

	private function normalize_prose_whitespace( string $text ): string {
		$normalized = preg_replace( '/\s+/', ' ', $text );
		self::assertIsString( $normalized );
		return trim( $normalized );
	}

	private function neutral_updater_archive_root(): string {
		foreach ( $this->index_by_name( $this->read_repo_json( 'runtime-packaging-policy.json' )['packages'] ?? null ) as $record ) {
			if ( 'neutral-updater' === ( $record['build_role'] ?? null ) ) {
				$root = $record['archive_root'] ?? null;
				self::assertIsString( $root );
				return $root;
			}
		}
		self::fail( 'Runtime packaging policy does not identify a neutral updater.' );
	}

	/**
	 * @param array<string, mixed>|null $lock
	 * @param array<string, mixed>|null $policy
	 * @param array<int, string>        $extra_args
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_verifier_with_overrides(
		?array $lock = null,
		?array $policy = null,
		array $extra_args = array()
	): array {
		$temp_files  = array();
		$lock_path   = $this->repo_path( 'composer.lock' );
		$policy_path = $this->repo_path( 'runtime-packaging-policy.json' );

		try {
			if ( null !== $lock ) {
				$lock_path    = $this->write_temporary_json( $lock );
				$temp_files[] = $lock_path;
			}
			if ( null !== $policy ) {
				$policy_path  = $this->write_temporary_json( $policy );
				$temp_files[] = $policy_path;
			}

			$command = array_merge(
				array( PHP_BINARY, $this->repo_path( 'scripts/verify-runtime-dependencies.php' ) ),
				$extra_args,
				array( $lock_path, $policy_path )
			);

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- The isolated contract test must execute the real verifier process and inspect its exit status.
			$process = proc_open(
				$command,
				array(
					1 => array( 'pipe', 'w' ),
					2 => array( 'pipe', 'w' ),
				),
				$pipes
			);
			self::assertIsResource( $process );
			$stdout = stream_get_contents( $pipes[1] );
			$stderr = stream_get_contents( $pipes[2] );
			foreach ( $pipes as $pipe ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				fclose( $pipe );
			}
			$exit = proc_close( $process );
			self::assertIsString( $stdout );
			self::assertIsString( $stderr );
			return array(
				'exit'   => $exit,
				'stdout' => $stdout,
				'stderr' => $stderr,
			);
		} finally {
			foreach ( $temp_files as $path ) {
				if ( is_file( $path ) && ! is_link( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
					unlink( $path );
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private function write_temporary_json( array $document ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-booster-runtime-policy-' );
		self::assertIsString( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON encodes the isolated fixture without requiring WordPress bootstrap.
		$json = json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertIsInt( file_put_contents( $path, $json ) );
		return $path;
	}
}
