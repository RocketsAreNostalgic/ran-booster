<?php
/**
 * Offline unit tests for the Layer 2 release-PR listed-extension verifier CLI script.
 *
 * Exercises scripts/verify-listed-extensions.php via isolated subprocesses using local
 * ZipArchive fixtures and --fixture-map so every archive check, failure mode, and beta/RC
 * allowlist boundary runs deterministically offline.
 */

declare(strict_types=1);

namespace RAN\Tests\Extension;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Offline subprocess contract tests for scripts/verify-listed-extensions.php and quality.yml wiring.
 */
final class VerifyListedExtensionsScriptTest extends TestCase {
	/** @var list<string> */
	private array $temp_dirs = array();

	#[After]
	protected function clean_up_temp_dirs(): void {
		foreach ( $this->temp_dirs as $dir ) {
			$this->remove_directory( $dir );
		}
		$this->temp_dirs = array();
	}

	public function test_valid_zip_with_php_api_checks_passes(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => "<?php\nfinal class Plugin {\n\tprivate static function ok(): bool {\n\t\treturn 15 === RAN_BOOSTER_PROVIDER_API_VERSION && 17 === RAN_BOOSTER_ADDON_API_VERSION;\n\t}\n}\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array(
				$this->declaration(
					$zip,
					array(
						'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
						'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
					)
				),
			),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.54'
		);

		self::assertSame( 0, $result['exit'], $result['stderr'] );
		self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'] );
	}

	public function test_valid_zip_with_composer_manifest_passes(): void {
		$dir      = $this->create_temp_dir();
		$composer = $this->encode_json(
			array(
				'name'  => 'ran/booster-example',
				'extra' => array(
					'ran-booster-extension' => array(
						'id'                 => 'ran-booster-example',
						'plugin-basename'    => 'ran-booster-example/ran-booster-example.php',
						'requires-php'       => '8.3',
						'requires-wordpress' => '7.0',
						'booster-apis'       => array(
							'required' => array(
								'portability'       => 5,
								'admin-interaction' => 3,
							),
						),
					),
				),
			)
		);
		$zip      = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' ),
				'ran-booster-example/composer.json' => $composer,
			)
		);

		$result = $this->run_script(
			$dir,
			array(
				$this->declaration(
					$zip,
					array(
						'RAN_BOOSTER_PORTABILITY_API_VERSION'       => 5,
						'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
					)
				),
			),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0'
		);

		self::assertSame( 0, $result['exit'], $result['stderr'] );
		self::assertStringContainsString( 'PASS ran-booster-example 0.1.0-beta.1', $result['stdout'] );
	}

	public function test_zip_with_both_manifest_and_php_checks_fails_on_disagreement(): void {
		$dir      = $this->create_temp_dir();
		$composer = $this->encode_json(
			array(
				'extra' => array(
					'ran-booster-extension' => array(
						'id'           => 'ran-booster-example',
						'booster-apis' => array(
							'required' => array(
								'portability' => 5,
							),
						),
					),
				),
			)
		);
		$zip      = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.3', '7.0' ),
				'ran-booster-example/composer.json'  => $composer,
				'ran-booster-example/src/Plugin.php' => "<?php\n\$ok = 4 === RAN_BOOSTER_PORTABILITY_API_VERSION;\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'shipped PHP source requires RAN_BOOSTER_PORTABILITY_API_VERSION=4', $result['stderr'] );
	}

	public function test_sha256_mismatch_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => "<?php\n\$ok = 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n",
			)
		);

		$declaration                 = $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) );
		$declaration['asset_sha256'] = str_repeat( '0', 64 );

		$result = $this->run_script(
			$dir,
			array( $declaration ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.54'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'SHA-256 mismatch', $result['stderr'] );
	}

	public function test_api_mismatch_in_zip_composer_manifest_fails_closed(): void {
		$dir      = $this->create_temp_dir();
		$composer = $this->encode_json(
			array(
				'extra' => array(
					'ran-booster-extension' => array(
						'id'           => 'ran-booster-example',
						'booster-apis' => array(
							'required' => array(
								'portability' => 4,
							),
						),
					),
				),
			)
		);
		$zip      = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/composer.json' => $composer,
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.54'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'composer.json requires RAN_BOOSTER_PORTABILITY_API_VERSION=4', $result['stderr'] );
	}

	public function test_api_mismatch_in_zip_php_source_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => "<?php\nfinal class Plugin {\n\tprivate const REQUIRED_PORTABILITY_API_VERSION = 4;\n\tpublic function ok(): bool {\n\t\treturn self::REQUIRED_PORTABILITY_API_VERSION === constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' );\n\t}\n}\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.54'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'shipped PHP source requires RAN_BOOSTER_PORTABILITY_API_VERSION=4', $result['stderr'] );
	}

	public function test_zip_missing_manifest_and_php_api_checks_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.54'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'declares no verifiable Booster API requirements', $result['stderr'] );
	}

	public function test_zip_requiring_higher_php_or_wp_floor_than_core_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.4', '7.1' ),
				'ran-booster-example/src/Plugin.php' => "<?php\n\$ok = 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.54'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'Requires PHP (8.4) exceeds Booster Core floor', $result['stderr'] );
		self::assertStringContainsString( 'Requires at least (7.1) exceeds Booster Core floor', $result['stderr'] );
	}

	public function test_zip_with_version_header_mismatch_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.99', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => "<?php\n\$ok = 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n",
			)
		);

		$result = $this->run_script(
			$dir,
			array( $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) ) ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.54'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( "plugin Version header '0.1.0-beta.99' does not match release_version '0.1.0-beta.1'", $result['stderr'] );
	}

	public function test_non_https_asset_url_fails_closed(): void {
		$dir = $this->create_temp_dir();
		$zip = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => "<?php\n\$ok = 15 === RAN_BOOSTER_PROVIDER_API_VERSION;\n",
			)
		);

		$declaration              = $this->declaration( $zip, array( 'RAN_BOOSTER_PROVIDER_API_VERSION' => 15 ) );
		$declaration['asset_url'] = 'http://github.com/RocketsAreNostalgic/ran-booster-example/releases/download/v0.1.0-beta.1/ran-booster-example-0.1.0-beta.1.zip';

		$result = $this->run_script(
			$dir,
			array( $declaration ),
			array(),
			array( 'ran-booster-example' => $zip ),
			'1.0.0-beta.54'
		);

		self::assertSame( 1, $result['exit'] );
		self::assertStringContainsString( 'non-HTTPS or malformed asset_url', $result['stderr'] );
	}

	public function test_beta_allowlist_skips_during_beta_and_hard_fails_on_rc_and_stable(): void {
		$dir          = $this->create_temp_dir();
		$zip          = $this->build_zip(
			$dir . '/ran-booster-example.zip',
			array(
				'ran-booster-example/ran-booster-example.php' => $this->plugin_header_php( '0.1.0-beta.1', '8.2', '7.0' ),
				'ran-booster-example/src/Plugin.php' => "<?php\n\$ok = 4 === RAN_BOOSTER_PORTABILITY_API_VERSION;\n",
			)
		);
		$declarations = array( $this->declaration( $zip, array( 'RAN_BOOSTER_PORTABILITY_API_VERSION' => 4 ) ) );
		$allowlist    = array(
			array(
				'id'                      => 'ran-booster-example',
				'api_constant'            => 'RAN_BOOSTER_PORTABILITY_API_VERSION',
				'expected_pinned_version' => 4,
				'tracking_issue'          => 'https://github.com/RocketsAreNostalgic/ran-booster/issues/1390',
			),
		);

		$beta_result = $this->run_script( $dir, $declarations, $allowlist, array(), '1.0.0-beta.54' );
		self::assertSame( 0, $beta_result['exit'], $beta_result['stderr'] );
		self::assertStringContainsString( 'SKIP ran-booster-example (beta allowlist:', $beta_result['stdout'] );

		foreach ( array( '1.0.0-rc.1', '1.0.0' ) as $non_beta_version ) {
			$result = $this->run_script( $dir, $declarations, $allowlist, array( 'ran-booster-example' => $zip ), $non_beta_version );
			self::assertSame( 1, $result['exit'], "Expected failure on {$non_beta_version}." );
			self::assertStringContainsString( "must be empty for non-beta Core version {$non_beta_version}", $result['stderr'] );
		}
	}

	public function test_quality_workflow_wires_verifier_only_in_release_candidate_lane(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Inspect local workflow contract offline.
		$workflow = file_get_contents( dirname( __DIR__, 2 ) . '/.github/workflows/quality.yml' );
		self::assertIsString( $workflow );

		self::assertSame( 1, substr_count( $workflow, 'php scripts/verify-listed-extensions.php' ) );
		self::assertSame( 1, preg_match( '/^  wordpress-release-candidate:\n(?:(?!^  [a-z]).)*/ms', $workflow, $candidate_job ) );
		self::assertStringContainsString( "if: \${{ needs.runtime-archive.outputs.lane == 'release-candidate' }}", $candidate_job[0] ?? '' );
		self::assertStringContainsString( 'php scripts/verify-listed-extensions.php', $candidate_job[0] ?? '' );

		self::assertSame( 1, preg_match( '/^  repository-quality:\n(?:(?!^  [a-z]).)*/ms', $workflow, $repo_job ) );
		self::assertStringNotContainsString( 'verify-listed-extensions.php', $repo_job[0] ?? '' );
	}

	/**
	 * @param list<array<string, mixed>>                                                                        $declarations Extension declarations fixture.
	 * @param list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}> $allowlist Allowlist entries fixture.
	 * @param array<string, string>                                                                             $fixture_map Extension id => ZIP path.
	 * @return array{exit: int, stdout: string, stderr: string}
	 */
	private function run_script(
		string $dir,
		array $declarations,
		array $allowlist,
		array $fixture_map,
		string $core_version
	): array {
		$declarations_path = $dir . '/declarations.json';
		$allowlist_path    = $dir . '/allowlist.json';
		$fixture_map_path  = $dir . '/fixture-map.json';
		$core_apis_path    = $dir . '/core-apis.json';

		$this->write_file( $declarations_path, $this->encode_json( $declarations ) );
		$this->write_file(
			$allowlist_path,
			$this->encode_json(
				array(
					'schema'         => 'ran-booster-listed-extension-compat-allowlist',
					'schema_version' => 1,
					'entries'        => $allowlist,
				)
			)
		);
		$this->write_file( $fixture_map_path, $this->encode_json( array() === $fixture_map ? new \stdClass() : $fixture_map ) );
		$this->write_file(
			$core_apis_path,
			$this->encode_json(
				array(
					'RAN_BOOSTER_PROVIDER_API_VERSION'    => 15,
					'RAN_BOOSTER_ADDON_API_VERSION'       => 17,
					'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
					'RAN_BOOSTER_PORTABILITY_API_VERSION' => 5,
				)
			)
		);

		$command = array(
			PHP_BINARY,
			dirname( __DIR__, 2 ) . '/scripts/verify-listed-extensions.php',
			'--allowlist=' . $allowlist_path,
			'--fixture-map=' . $fixture_map_path,
			'--core-version=' . $core_version,
			'--core-apis-json=' . $core_apis_path,
			'--declarations-json=' . $declarations_path,
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Execute the real CLI verifier in an isolated offline subprocess.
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
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated subprocess stdout pipe.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close isolated subprocess stderr pipe.
		fclose( $pipes[2] );
		$exit_code = proc_close( $process );

		self::assertIsString( $stdout );
		self::assertIsString( $stderr );
		return array(
			'exit'   => $exit_code,
			'stdout' => $stdout,
			'stderr' => $stderr,
		);
	}

	/**
	 * @param array<string, int> $required_apis Expected required_apis map.
	 * @return array<string, mixed>
	 */
	private function declaration( string $zip_path, array $required_apis ): array {
		$sha256 = hash_file( 'sha256', $zip_path );
		self::assertIsString( $sha256 );

		return array(
			'id'                   => 'ran-booster-example',
			'plugin'               => 'ran-booster-example/ran-booster-example.php',
			'required_apis'        => $required_apis,
			'release_version'      => '0.1.0-beta.1',
			'asset_url'            => 'https://github.com/RocketsAreNostalgic/ran-booster-example/releases/download/v0.1.0-beta.1/ran-booster-example-0.1.0-beta.1.zip',
			'asset_sha256'         => $sha256,
			'canonical_update_uri' => 'https://github.com/RocketsAreNostalgic/ran-booster-example',
		);
	}

	private function plugin_header_php( string $version, string $requires_php, string $requires_wp ): string {
		return "<?php\n/**\n"
			. " * Plugin Name: RAN Booster Example\n"
			. " * Version: {$version}\n"
			. " * Requires at least: {$requires_wp}\n"
			. " * Requires PHP: {$requires_php}\n"
			. " * Update URI: https://github.com/RocketsAreNostalgic/ran-booster-example\n"
			. " */\n";
	}

	/**
	 * @param array<string, string> $files Archive entry path => file contents.
	 */
	private function build_zip( string $path, array $files ): string {
		$zip = new ZipArchive();
		self::assertTrue( true === $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		foreach ( $files as $entry_name => $contents ) {
			self::assertTrue( $zip->addFromString( $entry_name, $contents ) );
		}
		self::assertTrue( $zip->close() );

		return $path;
	}

	private function create_temp_dir(): string {
		$dir = sys_get_temp_dir() . '/ran-ext-verifier-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create isolated temp directory for offline ZIP fixtures.
		self::assertTrue( mkdir( $dir, 0700, true ) );
		$this->temp_dirs[] = $dir;

		return $dir;
	}

	private function write_file( string $path, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write offline JSON fixture without WordPress filesystem bootstrap.
		self::assertNotFalse( file_put_contents( $path, $contents ) );
	}

	private function encode_json( mixed $value ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Encode deterministic offline JSON test fixtures.
		return json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
	}

	private function remove_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$entries = scandir( $dir );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$full = $dir . '/' . $entry;
				if ( is_dir( $full ) && ! is_link( $full ) ) {
					$this->remove_directory( $full );
				} else {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up offline test fixture file.
					unlink( $full );
				}
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up offline test fixture directory.
		rmdir( $dir );
	}
}
