<?php

declare(strict_types=1);

namespace RAN\Tests;

use PHPUnit\Framework\TestCase;
use RAN\Admin\Component\AdminIcon;

// CLI-only release contract tests intentionally use direct local file/process primitives.

final class ReleasePlatformContractTest extends TestCase {
	private const RUNTIME_PACKAGING_POLICY = array(
		'rocketsarenostalgic/booster-github'     => array(
			'repository'   => 'RocketsAreNostalgic/ran-booster-github',
			'archive_root' => 'vendor/rocketsarenostalgic/booster-github',
			'surfaces'     => array(
				array(
					'path' => 'LICENSE',
					'kind' => 'file',
				),
				array(
					'path' => 'languages',
					'kind' => 'directory',
				),
				array(
					'path' => 'src',
					'kind' => 'directory',
				),
			),
			'build_role'   => null,
		),
		'rocketsarenostalgic/updater-support'    => array(
			'repository'   => 'RocketsAreNostalgic/ran-updater-support',
			'archive_root' => 'vendor/rocketsarenostalgic/updater-support',
			'surfaces'     => array(
				array(
					'path' => 'LICENSE',
					'kind' => 'file',
				),
				array(
					'path' => 'src',
					'kind' => 'directory',
				),
			),
			'build_role'   => null,
		),
		'rocketsarenostalgic/wp-branch-updater'  => array(
			'repository'   => 'RocketsAreNostalgic/ran-wp-branch-updater',
			'archive_root' => 'vendor/rocketsarenostalgic/wp-branch-updater',
			'surfaces'     => array(
				array(
					'path' => 'LICENSE',
					'kind' => 'file',
				),
				array(
					'path' => 'src',
					'kind' => 'directory',
				),
			),
			'build_role'   => null,
		),
		'rocketsarenostalgic/wp-release-updater' => array(
			'repository'   => 'RocketsAreNostalgic/ran-wp-release-updater',
			'archive_root' => 'vendor/rocketsarenostalgic/wp-release-updater',
			'surfaces'     => array(
				array(
					'path' => 'LICENSE',
					'kind' => 'file',
				),
				array(
					'path' => 'bootstrap.php',
					'kind' => 'file',
				),
				array(
					'path' => 'json-manifest.php',
					'kind' => 'file',
				),
				array(
					'path' => 'runtime-copy.json',
					'kind' => 'file',
				),
				array(
					'path' => 'runtime.php',
					'kind' => 'file',
				),
				array(
					'path' => 'src',
					'kind' => 'directory',
				),
			),
			'build_role'   => 'neutral-updater',
		),
	);

	public function test_composer_declares_the_zip_runtime_requirement(): void {
		$composer = $this->read_json( dirname( __DIR__ ) . '/composer.json' );

		self::assertSame( '*', $composer['require']['ext-zip'] ?? null );
	}

	public function test_runtime_packaging_policy_owns_the_exact_package_set_and_surfaces(): void {
		$policy = $this->read_packaging_policy();

		self::assertSame( 'ran-booster-runtime-packaging', $policy['schema'] ?? null );
		self::assertSame( 1, $policy['schema_version'] ?? null );
		self::assertIsArray( $policy['packages'] ?? null );

		$actual = array();
		foreach ( $policy['packages'] as $record ) {
			self::assertIsArray( $record );
			$name = $record['name'] ?? null;
			self::assertIsString( $name );
			$actual[ $name ] = array(
				'repository'   => $record['repository'] ?? null,
				'archive_root' => $record['archive_root'] ?? null,
				'surfaces'     => $record['surfaces'] ?? null,
				'build_role'   => $record['build_role'] ?? null,
			);
		}

		self::assertSame( self::RUNTIME_PACKAGING_POLICY, $actual );
	}

	public function test_composer_lock_pins_exactly_the_policy_approved_packages(): void {
		$lock   = $this->read_json( dirname( __DIR__ ) . '/composer.lock' );
		$policy = $this->read_packaging_policy();

		$packages = is_array( $lock['packages'] ?? null )
			? $lock['packages']
			: array();
		self::assertCount( count( self::RUNTIME_PACKAGING_POLICY ), $packages );

		$by_name = array();
		foreach ( $packages as $package ) {
			self::assertIsArray( $package );
			$name = $package['name'] ?? null;
			self::assertIsString( $name );
			self::assertArrayNotHasKey( $name, $by_name );
			$by_name[ $name ] = $package;
		}

		$policy_by_name = $this->policy_by_name( $policy );
		self::assertSame( array_keys( $policy_by_name ), array_keys( $by_name ) );

		$version_pattern = '/^v?[0-9]+\.[0-9]+\.[0-9]+'
			. '(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/D';
		foreach ( $policy_by_name as $name => $record ) {
			$package    = $by_name[ $name ];
			$repository = $record['repository'] ?? null;
			self::assertIsString( $repository );
			$reference = $package['source']['reference'] ?? null;
			self::assertIsString( $reference );
			self::assertMatchesRegularExpression( '/^[0-9a-f]{40}$/D', $reference );
			self::assertMatchesRegularExpression(
				$version_pattern,
				(string) ( $package['version'] ?? '' )
			);
			self::assertSame( 'git', $package['source']['type'] ?? null );
			self::assertSame(
				'https://github.com/' . $repository . '.git',
				$package['source']['url'] ?? null
			);
			self::assertSame( 'zip', $package['dist']['type'] ?? null );
			self::assertSame( $reference, $package['dist']['reference'] ?? null );
			self::assertSame(
				'https://api.github.com/repos/' . $repository . '/zipball/' . $reference,
				$package['dist']['url'] ?? null
			);
		}
	}

	public function test_runtime_dependency_verifier_accepts_current_lock_and_policy(): void {
		$result = $this->run_runtime_dependency_verifier(
			dirname( __DIR__ ) . '/composer.lock',
			dirname( __DIR__ ) . '/runtime-packaging-policy.json'
		);

		self::assertSame( 0, $result['exit'], $result['stderr'] );
		$records = array_filter( explode( "\n", trim( $result['stdout'] ) ) );
		self::assertCount( count( self::RUNTIME_PACKAGING_POLICY ), $records );
	}

	public function test_runtime_dependency_packaging_projection_has_stable_typed_fields(): void {
		$lock   = $this->read_json( dirname( __DIR__ ) . '/composer.lock' );
		$policy = $this->read_packaging_policy();
		$result = $this->run_runtime_dependency_verifier(
			dirname( __DIR__ ) . '/composer.lock',
			dirname( __DIR__ ) . '/runtime-packaging-policy.json',
			true
		);
		self::assertSame( 0, $result['exit'], $result['stderr'] );

		$lock_by_name = array();
		foreach ( $lock['packages'] as $package ) {
			self::assertIsArray( $package );
			$name = $package['name'] ?? null;
			self::assertIsString( $name );
			$lock_by_name[ $name ] = $package;
		}

		$records = array_filter( explode( "\n", trim( $result['stdout'] ) ) );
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
			self::assertSame( $this->surface_specs( $expected['surfaces'] ), $surface_specs );
			$expected_role = $expected['build_role'] ?? '-';
			self::assertSame( $expected_role, $role );
			if ( 'neutral-updater' === $role ) {
				self::assertFalse( $seen_neutral_updater );
				$seen_neutral_updater = true;
			}
		}
		self::assertTrue( $seen_neutral_updater );
	}

	public function test_runtime_dependency_verifier_rejects_unexpected_package_at_the_same_count(): void {
		$lock = $this->read_json( dirname( __DIR__ ) . '/composer.lock' );
		self::assertIsArray( $lock['packages'] ?? null );
		self::assertIsArray( $lock['packages'][0] ?? null );
		$lock['packages'][0]['name'] = 'rocketsarenostalgic/unexpected-runtime';
		$path                        = $this->write_temporary_json( $lock );

		try {
			$result = $this->run_runtime_dependency_verifier(
				$path,
				dirname( __DIR__ ) . '/runtime-packaging-policy.json'
			);
			self::assertNotSame( 0, $result['exit'] );
			self::assertStringContainsString( 'unexpected production package', $result['stderr'] );
		} finally {
			$this->remove_temporary_file( $path );
		}
	}

	public function test_runtime_dependency_verifier_rejects_repository_drift(): void {
		$policy = $this->read_packaging_policy();
		self::assertIsArray( $policy['packages'][0] ?? null );
		$policy['packages'][0]['repository'] = 'RocketsAreNostalgic/not-the-locked-package';
		$path                                = $this->write_temporary_json( $policy );

		try {
			$result = $this->run_runtime_dependency_verifier(
				dirname( __DIR__ ) . '/composer.lock',
				$path
			);
			self::assertNotSame( 0, $result['exit'] );
		} finally {
			$this->remove_temporary_file( $path );
		}
	}

	public function test_runtime_dependency_verifier_rejects_nested_surface_policy(): void {
		$policy = $this->read_packaging_policy();
		self::assertIsArray( $policy['packages'][0] ?? null );
		self::assertIsArray( $policy['packages'][0]['surfaces'][0] ?? null );
		$policy['packages'][0]['surfaces'][0]['path'] = 'nested/LICENSE';
		$path = $this->write_temporary_json( $policy );

		try {
			$result = $this->run_runtime_dependency_verifier(
				dirname( __DIR__ ) . '/composer.lock',
				$path
			);
			self::assertNotSame( 0, $result['exit'] );
			self::assertStringContainsString( 'invalid top-level surface', $result['stderr'] );
		} finally {
			$this->remove_temporary_file( $path );
		}
	}

	public function test_release_scripts_consume_the_shared_typed_packaging_projection(): void {
		foreach ( array( 'build-release.sh', 'verify-release.sh' ) as $script_name ) {
			$script = $this->read_text( dirname( __DIR__ ) . '/scripts/' . $script_name );
			self::assertStringContainsString( 'runtime-packaging-policy.json', $script );
			self::assertStringContainsString( 'scripts/verify-runtime-dependencies.php', $script );
			self::assertStringContainsString( '--packaging', $script );
			self::assertStringContainsString( 'package_roots=()', $script );
			self::assertStringContainsString( 'package_surface_specs=()', $script );
			self::assertStringContainsString( 'surface_kind=${surface_spec%%:*}', $script );
			self::assertStringNotContainsString( 'updater_repository=', $script );
			self::assertStringNotContainsString(
				'dcd9ce2ca20769dc35d6b6bfd46042c17aa53bd3',
				$script
			);
		}
	}

	public function test_release_scripts_preserve_surface_kinds_and_reject_symlinks(): void {
		$root = dirname( __DIR__ ) . '/scripts/';
		foreach ( array( 'build-release.sh', 'verify-release.sh' ) as $script_name ) {
			$script = $this->read_text( $root . $script_name );
			self::assertStringContainsString( 'verify-runtime-dependencies.php" --verify-install', $script );
		}
		$dependency_verifier = $this->read_text( $root . 'verify-runtime-dependencies.php' );
		self::assertStringContainsString( 'surface is missing or changed kind', $dependency_verifier );
		self::assertStringContainsString( 'directory surface contains an empty directory', $dependency_verifier );
		self::assertStringContainsString( 'package root is missing or symbolic', $dependency_verifier );
		self::assertStringContainsString( 'directory surface contains a symbolic link', $dependency_verifier );
		self::assertStringContainsString( '-type l -print -quit | grep -q .', $this->read_text( $root . 'build-release.sh' ) );
		self::assertStringContainsString( 'release archive must not contain symbolic links', $this->read_text( $root . 'verify-release.sh' ) );
	}

	public function test_core_release_file_manifest_does_not_duplicate_package_surfaces(): void {
		$manifest = $this->read_text( dirname( __DIR__ ) . '/release-files.txt' );
		self::assertStringNotContainsString( 'vendor/rocketsarenostalgic/', $manifest );
		self::assertStringContainsString( 'runtime-packaging-policy.json', $manifest );
	}

	public function test_the_generated_built_with_record_is_declared_built_and_verified(): void {
		$root = dirname( __DIR__ );
		self::assertStringContainsString( 'ran-booster-packages.json', $this->read_text( $root . '/release-files.txt' ) );
		$builder  = $this->read_text( $root . '/scripts/build-release.sh' );
		$verifier = $this->read_text( $root . '/scripts/verify-release.sh' );
		self::assertStringContainsString( '"$stage_root/ran-booster-packages.json"', $builder );
		self::assertStringContainsString( 'ran-booster-built-with', $builder );
		self::assertStringContainsString( "'ran-booster-packages.json'", $verifier );
		self::assertStringContainsString( 'ran-booster-built-with', $verifier );
		self::assertStringContainsString( "'ran-booster/ran-booster-packages.json'", $verifier );
		self::assertStringContainsString( 'installed built-with package record does not match composer.lock', $verifier );
		self::assertStringNotContainsString( 'ran-booster-packages.json', $this->read_text( $root . '/.gitattributes' ), 'The record is generated only; it is never a source file.' );
	}

	public function test_quality_keeps_packaging_policy_in_the_repository_owned_archive_boundary(): void {
		$quality = $this->read_text( dirname( __DIR__ ) . '/.github/workflows/quality.yml' );
		$release = $this->read_text( dirname( __DIR__ ) . '/.github/workflows/release-please.yml' );
		$builder = $this->read_text( dirname( __DIR__ ) . '/scripts/build-release.sh' );

		self::assertStringContainsString( 'bash scripts/build-release.sh', $quality );
		self::assertStringContainsString( 'runtime-packaging-policy.json', $builder );
		self::assertStringContainsString( 'scripts/verify-runtime-dependencies.php', $builder );
		self::assertStringNotContainsString( 'runtime-packaging-policy.json', $release );
		self::assertStringNotContainsString( 'for trust_path in \\', $quality );
		self::assertStringNotContainsString( 'Check out locked neutral updater source', $quality );
		self::assertStringNotContainsString( 'dcd9ce2ca20769dc35d6b6bfd46042c17aa53bd3', $quality );
	}

	public function test_disposable_lifecycle_fixture_uses_the_vendored_updaters_stable_user_agent(): void {
		$release_updater_path = $this->neutral_updater_archive_root();
		$updater              = $this->read_text(
			dirname( __DIR__ )
				. '/' . $release_updater_path
				. '/src/Provider/GitHub/GitHubReleaseSource.php'
		);
		$fixture              = $this->read_text(
			dirname( __DIR__ )
				. '/tests/Integration/phase-4.4-core-disposable-harness.php'
		);

		self::assertMatchesRegularExpression(
			"/'User-Agent'\\s*=>\\s*'ran-wp-release-updater'/",
			$updater
		);
		self::assertStringContainsString(
			"'ran-wp-release-updater' !== ( \$headers['User-Agent'] ?? null )",
			$fixture
		);
	}

	public function test_release_verifier_requires_the_supported_core_and_policy_driven_runtime_proofs(): void {
		$script = $this->read_text( dirname( __DIR__ ) . '/scripts/verify-release.sh' );

		foreach ( array(
			"define( 'RAN_BOOSTER_PROVIDER_API_VERSION', 17 );",
			"define( 'RAN_BOOSTER_ADDON_API_VERSION', 18 );",
			"define( 'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION', 3 );",
			"define( 'RAN_BOOSTER_PORTABILITY_API_VERSION', PortabilityFacade::API_VERSION );",
			'public const API_VERSION = 6;',
			'runtime-packaging-policy.json',
			'compare_runtime_package',
			'package_surface_specs',
		) as $marker ) {
			self::assertStringContainsString( $marker, $script );
		}
	}

	public function test_builder_verifies_the_archive_before_publishing_it_to_the_build_directory(): void {
		$script = $this->read_text( dirname( __DIR__ ) . '/scripts/build-release.sh' );

		$verify = strpos(
			$script,
			'bash "$script_dir/verify-release.sh" "$tmp_archive" '
				. '"$expected_version" "$commit"'
		);
		$move   = strpos(
			$script,
			'mv -f "$tmp_archive" "$build_dir/$archive_name"'
		);
		self::assertIsInt( $verify );
		self::assertIsInt( $move );
		self::assertTrue( $verify < $move );
	}

	public function test_release_archive_ships_notice_and_readme_with_third_party_attributions(): void {
		$root     = dirname( __DIR__ );
		$manifest = array_values(
			array_filter(
				array_map( 'trim', explode( "\n", $this->read_text( $root . '/release-files.txt' ) ) ),
				static fn( string $line ): bool => '' !== $line && ! str_starts_with( $line, '#' )
			)
		);
		self::assertContains( 'NOTICE.md', $manifest );
		self::assertContains( 'readme.txt', $manifest );

		$verifier = $this->read_text( $root . '/scripts/verify-release.sh' );
		self::assertStringContainsString( "'NOTICE.md'", $verifier );
		self::assertStringContainsString( "'readme.txt'", $verifier );
		self::assertStringContainsString( "'ran-booster/NOTICE.md'", $verifier );

		$admin_icon_source = $this->read_text( $root . '/RAN/Admin/Component/AdminIcon.php' );
		self::assertSame( 1, preg_match( '/private const array FILLED_16_PATHS = array\((.*?)\n\t\);/s', $admin_icon_source, $filled_block ) );
		preg_match_all( '/^\t\t\'([a-z0-9-]+)\'\s+=>\s+array\(/m', $filled_block[1] ?? '', $filled_matches );
		$filled_16_keys = array_values(
			array_filter(
				$filled_matches[1],
				static fn( string $key ): bool => str_contains( AdminIcon::markup( $key ), 'viewBox="0 0 16 16"' )
			)
		);
		self::assertContains( 'repo', $filled_16_keys );
		$octicons_keys  = $filled_16_keys;
		$octicons_count = count( $octicons_keys );
		self::assertSame( 30, $octicons_count );

		$notice = $this->normalize_prose_whitespace( $this->read_text( $root . '/NOTICE.md' ) );
		$readme = $this->normalize_prose_whitespace( $this->read_text( $root . '/readme.txt' ) );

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
			foreach ( $shared_required as $expected ) {
				self::assertStringContainsString( $expected, $document, $file_name . ' must retain required attribution/notice text: ' . $expected );
			}
			self::assertStringNotContainsString( 'mark-github', $document, $file_name . ' must not retain retired mark-github attribution.' );
		}

		foreach ( $octicons_keys as $glyph_key ) {
			self::assertStringContainsString( '`' . $glyph_key . '`', $notice );
		}
		foreach ( self::RUNTIME_PACKAGING_POLICY as $record ) {
			self::assertStringContainsString( $record['archive_root'] . '/LICENSE', $notice );
		}
		self::assertStringContainsString( 'assets/lib/ran-booster-wp-ui-static.css', $notice );
		self::assertStringContainsString( 'assets/lib/ran-booster-wpds-tokens.css', $notice );
		self::assertStringContainsString( 'Permission is hereby granted, free of charge', $notice );
	}

	public function test_public_notice_and_guide_docs_enforce_trademark_and_readme_guardrails(): void {
		$root   = dirname( __DIR__ );
		$readme = $this->normalize_prose_whitespace( $this->read_text( $root . '/readme.txt' ) );

		self::assertStringContainsString( 'RAN Booster by Rockets Are Nostalgic', $readme );
		self::assertStringContainsString( 'Notices & trademarks:', $readme );
		self::assertStringContainsString( 'https://github.com/RocketsAreNostalgic/ran-booster/blob/main/NOTICE.md', $readme );
		self::assertStringContainsString( 'Booster ignores the retired exact-file constant', $readme );

		foreach ( array(
			'NOTICE.md',
			'readme.txt',
			'README.md',
			'CONTRIBUTING.md',
			'docs/custom-git-vendors.md',
		) as $doc_path ) {
			$doc_text = $this->read_text( $root . '/' . $doc_path );
			self::assertStringNotContainsString( 'TRADEMARKS.md', $doc_text, $doc_path . ' must not link to unpublished TRADEMARKS.md.' );
			self::assertStringNotContainsString( '®', $doc_text, $doc_path . ' must use ™ only and never ®.' );
		}
	}

	public function test_core_manifests_declare_consistent_gpl_2_or_later_license(): void {
		$root     = dirname( __DIR__ );
		$plugin   = $this->read_text( $root . '/ran-booster.php' );
		$composer = $this->read_json( $root . '/composer.json' );
		$readme   = $this->read_text( $root . '/readme.txt' );

		self::assertMatchesRegularExpression( '/^[ \t]*\*[ \t]*License:[ \t]*GPL-2\.0-or-later[ \t]*$/m', $plugin );
		self::assertSame( 'GPL-2.0-or-later', $composer['license'] ?? null );
		self::assertMatchesRegularExpression( '/^License:[ \t]*GPL-2\.0-or-later[ \t]*$/m', $readme );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function read_packaging_policy(): array {
		return $this->read_json( dirname( __DIR__ ) . '/runtime-packaging-policy.json' );
	}

	/**
	 * @param array<string, mixed> $policy
	 * @return array<string, array<string, mixed>>
	 */
	private function policy_by_name( array $policy ): array {
		$by_name = array();
		foreach ( $policy['packages'] as $record ) {
			self::assertIsArray( $record );
			$name = $record['name'] ?? null;
			self::assertIsString( $name );
			$by_name[ $name ] = $record;
		}
		return $by_name;
	}

	/**
	 * @param array<int, array{path: string, kind: string}> $surfaces
	 */
	private function surface_specs( array $surfaces ): string {
		return implode(
			',',
			array_map(
				static fn( array $surface ): string => $surface['kind'] . ':' . $surface['path'],
				$surfaces
			)
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function read_json( string $path ): array {
		$document = json_decode(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			(string) file_get_contents( $path ),
			true,
			512,
			JSON_THROW_ON_ERROR
		);
		self::assertIsArray( $document );
		return $document;
	}

	private function read_text( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$text = file_get_contents( $path );
		self::assertIsString( $text );
		return $text;
	}

	private function normalize_prose_whitespace( string $text ): string {
		$normalized = preg_replace( '/\s+/', ' ', $text );
		self::assertIsString( $normalized );
		return trim( $normalized );
	}

	private function neutral_updater_archive_root(): string {
		foreach ( $this->read_packaging_policy()['packages'] as $record ) {
			if (
				is_array( $record )
				&& 'neutral-updater' === ( $record['build_role'] ?? null )
			) {
				$root = $record['archive_root'] ?? null;
				self::assertIsString( $root );
				return $root;
			}
		}
		self::fail( 'Runtime packaging policy does not identify a neutral updater.' );
	}

	/**
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_runtime_dependency_verifier(
		string $lock_path,
		string $policy_path,
		bool $packaging = false
	): array {
		$command = array(
			PHP_BINARY,
			dirname( __DIR__ ) . '/scripts/verify-runtime-dependencies.php',
		);
		if ( $packaging ) {
			$command[] = '--packaging';
		}
		$command[] = $lock_path;
		$command[] = $policy_path;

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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		fclose( $pipes[2] );
		$exit = proc_close( $process );
		self::assertIsString( $stdout );
		self::assertIsString( $stderr );
		return array(
			'exit'   => $exit,
			'stdout' => $stdout,
			'stderr' => $stderr,
		);
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private function write_temporary_json( array $document ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-booster-runtime-policy-' );
		self::assertIsString( $path );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$bytes = file_put_contents(
			$path,
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Native JSON encodes the isolated fixture without requiring WordPress bootstrap.
			json_encode(
				$document,
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
			) . "\n"
		);
		self::assertIsInt( $bytes );
		return $path;
	}

	private function remove_temporary_file( string $path ): void {
		if ( is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			unlink( $path );
		}
	}
}
