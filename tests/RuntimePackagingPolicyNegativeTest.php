<?php

declare(strict_types=1);

namespace RAN\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Negative and installed-surface contract tests for scripts/verify-runtime-dependencies.php.
 *
 * CLI-only release contract tests intentionally use direct local file/process primitives.
 */
final class RuntimePackagingPolicyNegativeTest extends TestCase {
	public function test_verifier_rejects_dot_segment_package_names(): void {
		$base_policy = $this->read_json( 'runtime-packaging-policy.json' );
		self::assertIsArray( $base_policy['packages'][0] ?? null );

		foreach ( array( 'rocketsarenostalgic/.', 'rocketsarenostalgic/..' ) as $package_name ) {
			$policy                                = $base_policy;
			$policy['packages'][0]['name']         = $package_name;
			$policy['packages'][0]['archive_root'] = 'vendor/' . $package_name;
			$result                                = $this->run_verifier( policy: $policy );
			self::assertNotSame( 0, $result['exit'] );
			self::assertStringContainsString( 'package record is invalid', $result['stderr'] );
		}
	}

	public function test_verifier_rejects_malformed_sem_ver_versions(): void {
		$base_lock = $this->read_json( 'composer.lock' );
		self::assertIsArray( $base_lock['packages'][0] ?? null );

		foreach ( array(
			'v01.2.3',
			'v1.2.3-.alpha',
			'v1.2.3-alpha..1',
			'v1.2.3-01',
			'v1.2.3+meta..x',
		) as $version ) {
			$lock                           = $base_lock;
			$lock['packages'][0]['version'] = $version;
			$result                         = $this->run_verifier( lock: $lock );
			self::assertNotSame( 0, $result['exit'] );
			self::assertStringContainsString( 'identity is malformed', $result['stderr'] );
		}
	}

	public function test_verifier_accepts_sem_ver_build_metadata(): void {
		$lock = $this->read_json( 'composer.lock' );
		self::assertIsArray( $lock['packages'][0] ?? null );
		$lock['packages'][0]['version'] = 'v1.2.3+dist.1';
		$result                         = $this->run_verifier( lock: $lock );
		self::assertSame( 0, $result['exit'], $result['stderr'] );
	}

	public function test_verifier_rejects_invalid_surface_kind(): void {
		$policy = $this->read_json( 'runtime-packaging-policy.json' );
		self::assertIsArray( $policy['packages'][0]['surfaces'][0] ?? null );
		$policy['packages'][0]['surfaces'][0]['kind'] = 'blob';
		$result                                       = $this->run_verifier( policy: $policy );
		self::assertNotSame( 0, $result['exit'] );
		self::assertStringContainsString( 'invalid top-level surface', $result['stderr'] );
	}

	public function test_installed_surface_validation_accepts_avalid_fixture(): void {
		$result = $this->run_installed_fixture();
		self::assertSame( 0, $result['exit'], $result['stderr'] );
	}

	public function test_installed_surface_validation_rejects_wrong_kind(): void {
		$result = $this->run_installed_fixture(
			function ( string $root ): void {
				$target = $root . '/vendor/rocketsarenostalgic/updater-support/LICENSE';
				$this->unlink_file( $target );
				$this->make_dir( $target );
			}
		);
		self::assertNotSame( 0, $result['exit'] );
		self::assertStringContainsString( 'file surface is missing or changed kind', $result['stderr'] );
	}

	public function test_installed_surface_validation_rejects_empty_nested_directory(): void {
		$result = $this->run_installed_fixture(
			function ( string $root ): void {
				$this->make_dir( $root . '/vendor/rocketsarenostalgic/updater-support/src/empty-subdirectory' );
			}
		);
		self::assertNotSame( 0, $result['exit'] );
		self::assertStringContainsString( 'contains an empty directory', $result['stderr'] );
	}

	/**
	 * @param ?callable(string): void $mutate
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_installed_fixture( ?callable $mutate = null ): array {
		$root = $this->create_installed_fixture( $this->read_json( 'runtime-packaging-policy.json' ) );

		try {
			if ( null !== $mutate ) {
				$mutate( $root );
			}

			return $this->run_verifier( installed_root: $root );
		} finally {
			$this->remove_tree( $root );
		}
	}

	/**
	 * @param array<string, mixed> $policy
	 */
	private function create_installed_fixture( array $policy ): string {
		$root = sys_get_temp_dir() . '/ran-booster-runtime-install-' . bin2hex( random_bytes( 8 ) );
		$this->make_dir( $root, true );

		foreach ( $policy['packages'] as $record ) {
			self::assertIsArray( $record );
			$archive_root = $record['archive_root'] ?? null;
			self::assertIsString( $archive_root );
			$package_root = $root . '/' . $archive_root;
			$this->make_dir( $package_root, true );

			foreach ( $record['surfaces'] as $surface ) {
				self::assertIsArray( $surface );
				$path = $surface['path'] ?? null;
				$kind = $surface['kind'] ?? null;
				self::assertIsString( $path );
				self::assertIsString( $kind );
				$surface_path = $package_root . '/' . $path;
				if ( 'file' === $kind ) {
					$this->write_file( $surface_path, "fixture\n" );
					continue;
				}
				$this->make_dir( $surface_path, true );
				$this->write_file( $surface_path . '/fixture.txt', "fixture\n" );
			}
		}

		return $root;
	}

	/**
	 * @param array<string, mixed>|null $lock
	 * @param array<string, mixed>|null $policy
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_verifier( ?array $lock = null, ?array $policy = null, ?string $installed_root = null ): array {
		$lock_path   = null;
		$policy_path = null;

		try {
			$lock_path   = null !== $lock ? $this->write_temporary_json( $lock ) : null;
			$policy_path = null !== $policy ? $this->write_temporary_json( $policy ) : null;
			$command     = array( PHP_BINARY, $this->repo_path( 'scripts/verify-runtime-dependencies.php' ) );
			if ( null !== $installed_root ) {
				$command[] = '--verify-install';
				$command[] = $installed_root;
			}
			$command[] = $lock_path ?? $this->repo_path( 'composer.lock' );
			$command[] = $policy_path ?? $this->repo_path( 'runtime-packaging-policy.json' );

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
			foreach ( array( 1, 2 ) as $index ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				fclose( $pipes[ $index ] );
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
			if ( null !== $lock_path ) {
				$this->unlink_file( $lock_path );
			}
			if ( null !== $policy_path ) {
				$this->unlink_file( $policy_path );
			}
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function read_json( string $relative_path ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		$document = json_decode( (string) file_get_contents( $this->repo_path( $relative_path ) ), true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $document );
		return $document;
	}

	/**
	 * @param array<string, mixed> $document
	 */
	private function write_temporary_json( array $document ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-booster-runtime-negative-' );
		self::assertIsString( $path );
		$encoded = wp_json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
		self::assertIsString( $encoded );
		$this->write_file( $path, $encoded );
		return $path;
	}

	private function repo_path( string $relative_path ): string {
		return dirname( __DIR__ ) . '/' . $relative_path;
	}

	private function make_dir( string $path, bool $recursive = false ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertTrue( mkdir( $path, 0777, $recursive ) );
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		self::assertIsInt( file_put_contents( $path, $contents ) );
	}

	private function unlink_file( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			unlink( $path );
		}
	}

	private function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			$this->unlink_file( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		$entries = scandir( $path );
		if ( false === $entries ) {
			return;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$this->remove_tree( $path . '/' . $entry );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		rmdir( $path );
	}
}
