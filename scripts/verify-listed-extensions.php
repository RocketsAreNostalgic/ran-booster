<?php
/**
 * Release-PR verifier for official extensions listed in RAN\Booster::extension_declarations().
 *
 * Enforces Layer 1 (Core API constant parity + beta-only temporary allowlist with RC/stable
 * auto-expiry) and Layer 2 (HTTPS release archive download, SHA-256 verification, WordPress
 * plugin header floor checks, and shipped manifest/PHP API requirement verification).
 *
 * Standalone CLI tool: runs without WordPress or Composer dev dependencies.
 */

declare(strict_types=1);

namespace RAN\Tooling;

use JsonException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Verifies listed extension declarations, beta allowlist hygiene, and shipped release ZIPs.
 */
final class ListedExtensionVerifier {
	private const ALLOWLIST_SCHEMA         = 'ran-booster-listed-extension-compat-allowlist';
	private const ALLOWLIST_SCHEMA_VERSION = 1;
	private const API_CONSTANT_PATTERN     = '/\ARAN_BOOSTER_[A-Z0-9_]+_API_VERSION\z/D';
	private const SEMVER_PATTERN           = '/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?\z/D';
	private const BETA_PRERELEASE_PATTERN  = '/\A[0-9]+\.[0-9]+\.[0-9]+-beta\.[0-9A-Za-z.-]+\z/D';
	private const FLOOR_VERSION_PATTERN    = '/\A[0-9]+\.[0-9]+(?:\.[0-9]+)?\z/D';
	private const SHA256_PATTERN           = '/\A[0-9a-f]{64}\z/D';
	private const EXTENSION_ID_PATTERN     = '/\A[a-z0-9][a-z0-9-]*\z/D';
	private const TRACKING_ISSUE_PATTERN   = '/\Ahttps:\/\/github\.com\/RocketsAreNostalgic\/[A-Za-z0-9_.-]+\/issues\/[1-9][0-9]*\z/D';
	private const PLUGIN_BASENAME_PATTERN  = '/\A([a-z0-9][a-z0-9_-]*)\/([a-z0-9][a-z0-9_-]*\.php)\z/D';

	/**
	 * Run the CLI verifier from argv and return an exit status code (0 pass, 1 fail, 2 usage).
	 *
	 * @param list<string> $argv Command-line arguments including script name.
	 */
	public static function main( array $argv ): int {
		$repo_root = dirname( __DIR__ );
		try {
			$options = self::parse_arguments( array_slice( $argv, 1 ), $repo_root );
		} catch ( RuntimeException $exception ) {
			self::write_stderr( $exception->getMessage() . "\n" );
			self::write_stderr( self::usage() );
			return 2;
		}

		try {
			self::register_core_autoloader( $repo_root );
			$bootstrap_path = $repo_root . '/ran-booster.php';
			$bootstrap      = self::read_file_bytes( $bootstrap_path, 'Core bootstrap file' );
			$core_headers   = self::parse_plugin_headers( $bootstrap );
			$core_version   = $options['core_version'] ?? ( $core_headers['Version'] ?? '' );
			$core_php_floor = self::normalize_floor_version( $core_headers['Requires PHP'] ?? '', 'Core Requires PHP' );
			$core_wp_floor  = self::normalize_floor_version( $core_headers['Requires at least'] ?? '', 'Core Requires at least' );

			$core_apis = null !== $options['core_apis_json']
				? self::load_core_apis_json( $options['core_apis_json'] )
				: self::extract_core_api_constants( $bootstrap );

			$declarations = null !== $options['declarations_json']
				? self::load_declarations_json( $options['declarations_json'] )
				: self::load_core_declarations( $repo_root );

			$allowlist   = self::load_allowlist( $options['allowlist_path'] );
			$fixture_map = null !== $options['fixture_map_path']
				? self::load_fixture_map( $options['fixture_map_path'] )
				: null;

			$evaluation = self::evaluate_layer_one( $core_version, $core_apis, $declarations, $allowlist );
			if ( array() !== $evaluation['errors'] ) {
				foreach ( $evaluation['errors'] as $error ) {
					self::write_stderr( 'ERROR: ' . $error . "\n" );
				}
				return 1;
			}

			$errors = array();
			foreach ( $declarations as $extension ) {
				$id = is_string( $extension['id'] ?? null ) ? $extension['id'] : '<unknown>';
				if ( isset( $evaluation['allowlisted_ids'][ $id ] ) ) {
					$reasons = implode( '; ', $evaluation['allowlisted_ids'][ $id ] );
					self::write_stdout( "SKIP {$id} (beta allowlist: {$reasons})\n" );
					continue;
				}

				$extension_errors = self::verify_extension_archive(
					$extension,
					$core_apis,
					$core_php_floor,
					$core_wp_floor,
					$fixture_map
				);
				if ( array() !== $extension_errors ) {
					foreach ( $extension_errors as $error ) {
						$errors[] = $error;
					}
					continue;
				}

				$release_version = is_string( $extension['release_version'] ?? null ) ? $extension['release_version'] : '';
				$sha_prefix      = is_string( $extension['asset_sha256'] ?? null ) ? substr( $extension['asset_sha256'], 0, 12 ) : '';
				self::write_stdout( "PASS {$id} {$release_version} ({$sha_prefix})\n" );
			}

			if ( array() !== $errors ) {
				foreach ( $errors as $error ) {
					self::write_stderr( 'ERROR: ' . $error . "\n" );
				}
				return 1;
			}

			return 0;
		} catch ( Throwable $exception ) {
			self::write_stderr( 'ERROR: ' . $exception->getMessage() . "\n" );
			return 1;
		}
	}

	/**
	 * Return true strictly for `-beta.*` prereleases; `-rc.*` and stable releases return false.
	 */
	public static function is_beta_prerelease( string $version ): bool {
		return 1 === preg_match( self::BETA_PRERELEASE_PATTERN, $version );
	}

	/**
	 * Evaluate Layer 1 compatibility and beta-only allowlist invariants.
	 *
	 * @param array<string, int>                                                                            $core_apis Core API constants map.
	 * @param list<array<string, mixed>>                                                                    $declarations Listed extension declarations.
	 * @param list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}> $allowlist Parsed allowlist entries.
	 * @return array{errors: list<string>, allowlisted_ids: array<string, list<string>>}
	 */
	public static function evaluate_layer_one(
		string $core_version,
		array $core_apis,
		array $declarations,
		array $allowlist
	): array {
		$errors          = array();
		$allowlisted_ids = array();

		if ( 1 !== preg_match( self::SEMVER_PATTERN, $core_version ) ) {
			$errors[] = "Core Version header is missing or malformed: '{$core_version}'.";
		}
		if ( array() === $core_apis ) {
			$errors[] = 'No Core RAN_BOOSTER_*_API_VERSION constants were discovered.';
		}
		if ( array() === $declarations ) {
			$errors[] = 'Booster::extension_declarations(false) returned no extensions.';
		}

		$is_beta = self::is_beta_prerelease( $core_version );
		if ( ! $is_beta && array() !== $allowlist ) {
			$count    = count( $allowlist );
			$errors[] = "Temporary listed-extension compatibility allowlist must be empty for non-beta Core version {$core_version} (found {$count} entry/entries).";
		}

		/** @var array<string, array<string, int>> $declared_apis_by_id */
		$declared_apis_by_id = array();
		foreach ( $declarations as $index => $extension ) {
			$id = $extension['id'] ?? null;
			if ( ! is_string( $id ) || 1 !== preg_match( self::EXTENSION_ID_PATTERN, $id ) ) {
				$errors[] = "Listed extension at index {$index} has an invalid or missing id.";
				continue;
			}
			if ( isset( $declared_apis_by_id[ $id ] ) ) {
				$errors[] = "Duplicate listed extension id: {$id}.";
				continue;
			}
			$required_apis = $extension['required_apis'] ?? null;
			if ( ! is_array( $required_apis ) || array() === $required_apis ) {
				$errors[] = "Listed extension {$id} must declare a non-empty required_apis map.";
				continue;
			}
			$validated_apis = array();
			foreach ( $required_apis as $constant_name => $required_version ) {
				if ( ! is_string( $constant_name ) || 1 !== preg_match( self::API_CONSTANT_PATTERN, $constant_name ) ) {
					$errors[] = "Listed extension {$id} has an invalid required_apis constant name.";
					continue;
				}
				if ( ! is_int( $required_version ) || $required_version <= 0 ) {
					$errors[] = "Listed extension {$id} has a non-positive required_apis version for {$constant_name}.";
					continue;
				}
				$validated_apis[ $constant_name ] = $required_version;
			}
			$declared_apis_by_id[ $id ] = $validated_apis;
		}

		/** @var array<string, array<string, array{expected_pinned_version: int, tracking_issue: string}>> $allowlist_index */
		$allowlist_index = array();
		foreach ( $allowlist as $entry ) {
			$id       = $entry['id'];
			$constant = $entry['api_constant'];
			$expected = $entry['expected_pinned_version'];
			$issue    = $entry['tracking_issue'];

			if ( isset( $allowlist_index[ $id ][ $constant ] ) ) {
				$errors[] = "Duplicate allowlist entry for {$id} / {$constant}.";
				continue;
			}
			$allowlist_index[ $id ][ $constant ] = array(
				'expected_pinned_version' => $expected,
				'tracking_issue'          => $issue,
			);

			if ( ! isset( $declared_apis_by_id[ $id ] ) ) {
				$errors[] = "Stale allowlist entry: extension {$id} is not listed in Booster::extension_declarations().";
				continue;
			}
			if ( ! array_key_exists( $constant, $core_apis ) ) {
				$errors[] = "Stale allowlist entry: Core no longer defines {$constant} (referenced by {$id}).";
				continue;
			}
			if ( ! array_key_exists( $constant, $declared_apis_by_id[ $id ] ) ) {
				$errors[] = "Stale allowlist entry: extension {$id} no longer requires {$constant}.";
				continue;
			}

			$declared_version = $declared_apis_by_id[ $id ][ $constant ];
			$live_version     = $core_apis[ $constant ];
			if ( $declared_version === $live_version ) {
				$errors[] = "Stale allowlist entry: {$id} {$constant}={$declared_version} already matches Core {$live_version}; remove it from the allowlist.";
				continue;
			}
			if ( $declared_version !== $expected ) {
				$errors[] = "Stale allowlist entry: {$id} {$constant} is pinned at {$declared_version}, not expected_pinned_version={$expected}.";
				continue;
			}

			if ( $is_beta ) {
				$allowlisted_ids[ $id ][] = "{$constant}={$declared_version} vs Core {$live_version} ({$issue})";
			}
		}

		foreach ( $declared_apis_by_id as $id => $required_apis ) {
			foreach ( $required_apis as $constant => $declared_version ) {
				if ( ! array_key_exists( $constant, $core_apis ) ) {
					$errors[] = "Listed extension {$id} requires undefined Core API constant {$constant}.";
					continue;
				}
				$live_version = $core_apis[ $constant ];
				if ( $declared_version === $live_version ) {
					continue;
				}
				$entry = $allowlist_index[ $id ][ $constant ] ?? null;
				if ( $is_beta && null !== $entry && $entry['expected_pinned_version'] === $declared_version ) {
					continue;
				}
				$errors[] = "Listed extension {$id} pins {$constant}={$declared_version}, but Core provides {$live_version}.";
			}
		}

		return array(
			'errors'          => $errors,
			'allowlisted_ids' => $allowlisted_ids,
		);
	}

	/**
	 * Verify a single listed extension's release ZIP bytes, headers, floors, and API checks.
	 *
	 * @param array<string, mixed>       $extension Listed extension declaration.
	 * @param array<string, int>         $core_apis Core live API constants.
	 * @param array<string, string>|null $fixture_map Optional offline map (id or asset_url => local ZIP path).
	 * @return list<string>
	 */
	private static function verify_extension_archive(
		array $extension,
		array $core_apis,
		string $core_php_floor,
		string $core_wp_floor,
		?array $fixture_map
	): array {
		$id                   = is_string( $extension['id'] ?? null ) ? $extension['id'] : '<unknown>';
		$asset_url            = $extension['asset_url'] ?? null;
		$expected_sha256      = $extension['asset_sha256'] ?? null;
		$plugin_basename      = $extension['plugin'] ?? null;
		$release_version      = $extension['release_version'] ?? null;
		$canonical_update_uri = $extension['canonical_update_uri'] ?? null;
		$required_apis        = $extension['required_apis'] ?? null;

		$errors       = array();
		$plugin_parts = array();
		if ( ! is_string( $asset_url ) || ! self::is_valid_https_url( $asset_url ) ) {
			$errors[] = "Extension {$id} has a non-HTTPS or malformed asset_url.";
		}
		if ( ! is_string( $expected_sha256 ) || 1 !== preg_match( self::SHA256_PATTERN, $expected_sha256 ) ) {
			$errors[] = "Extension {$id} has a malformed asset_sha256.";
		}
		if ( ! is_string( $plugin_basename ) || 1 !== preg_match( self::PLUGIN_BASENAME_PATTERN, $plugin_basename, $plugin_parts ) ) {
			$errors[] = "Extension {$id} has a malformed plugin basename.";
		}
		if ( ! is_string( $release_version ) || 1 !== preg_match( self::SEMVER_PATTERN, $release_version ) ) {
			$errors[] = "Extension {$id} has a malformed release_version.";
		}
		if ( null !== $canonical_update_uri && ( ! is_string( $canonical_update_uri ) || ! self::is_valid_https_url( $canonical_update_uri ) ) ) {
			$errors[] = "Extension {$id} has a malformed canonical_update_uri.";
		}
		if ( ! is_array( $required_apis ) || array() === $required_apis ) {
			$errors[] = "Extension {$id} has an empty required_apis declaration.";
		}
		if ( array() !== $errors || ! isset( $plugin_parts[1] ) ) {
			return $errors;
		}

		/** @var string $asset_url */
		/** @var string $expected_sha256 */
		/** @var string $plugin_basename */
		/** @var string $release_version */
		/** @var array<string, int> $declared_apis */
		$declared_apis = $required_apis;
		$plugin_dir    = $plugin_parts[1];

		$temp_zip_path = null;
		try {
			if ( null !== $fixture_map ) {
				$zip_path = $fixture_map[ $id ] ?? $fixture_map[ $asset_url ] ?? null;
				if ( ! is_string( $zip_path ) || '' === $zip_path || ! is_file( $zip_path ) ) {
					return array( "Extension {$id} has no readable ZIP fixture in --fixture-map." );
				}
			} else {
				$temp_zip_path = self::download_https_archive( $id, $asset_url );
				$zip_path      = $temp_zip_path;
			}

			$actual_sha256 = hash_file( 'sha256', $zip_path );
			if ( ! is_string( $actual_sha256 ) || ! hash_equals( $expected_sha256, $actual_sha256 ) ) {
				$reported = is_string( $actual_sha256 ) ? $actual_sha256 : '<unreadable>';
				return array( "Extension {$id} SHA-256 mismatch: expected {$expected_sha256}, got {$reported}." );
			}

			return self::inspect_zip_contents(
				$id,
				$zip_path,
				$plugin_dir,
				$plugin_basename,
				$release_version,
				is_string( $canonical_update_uri ) ? $canonical_update_uri : null,
				$declared_apis,
				$core_apis,
				$core_php_floor,
				$core_wp_floor
			);
		} finally {
			if ( null !== $temp_zip_path && file_exists( $temp_zip_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove temporary downloaded extension archive in standalone CLI verifier.
				unlink( $temp_zip_path );
			}
		}
	}

	/**
	 * Inspect a verified ZIP archive's plugin headers, composer manifest (if shipped), and PHP API guards.
	 *
	 * @param array<string, int> $declared_apis Expected API map from Booster::extension_declarations().
	 * @param array<string, int> $core_apis     Live Core API map.
	 * @return list<string>
	 */
	private static function inspect_zip_contents(
		string $id,
		string $zip_path,
		string $plugin_dir,
		string $plugin_basename,
		string $release_version,
		?string $canonical_update_uri,
		array $declared_apis,
		array $core_apis,
		string $core_php_floor,
		string $core_wp_floor
	): array {
		$zip    = new ZipArchive();
		$opened = $zip->open( $zip_path );
		if ( true !== $opened ) {
			return array( "Extension {$id} archive could not be opened as a valid ZIP (ZipArchive error {$opened})." );
		}

		$errors = array();
		try {
			$plugin_file_bytes = $zip->getFromName( $plugin_basename );
			if ( ! is_string( $plugin_file_bytes ) ) {
				$errors[] = "Extension {$id} ZIP is missing main plugin file {$plugin_basename}.";
			} else {
				$headers        = self::parse_plugin_headers( $plugin_file_bytes );
				$header_version = $headers['Version'] ?? '';
				if ( $release_version !== $header_version ) {
					$errors[] = "Extension {$id} plugin Version header '{$header_version}' does not match release_version '{$release_version}'.";
				}
				if ( null !== $canonical_update_uri ) {
					$header_update_uri = $headers['Update URI'] ?? '';
					if ( $canonical_update_uri !== $header_update_uri ) {
						$errors[] = "Extension {$id} plugin Update URI header '{$header_update_uri}' does not match canonical_update_uri '{$canonical_update_uri}'.";
					}
				}
				if ( isset( $headers['Requires PHP'] ) && '' !== $headers['Requires PHP'] ) {
					$errors = array_merge(
						$errors,
						self::check_floor_compatibility( $id, 'plugin header Requires PHP', $headers['Requires PHP'], $core_php_floor )
					);
				}
				if ( isset( $headers['Requires at least'] ) && '' !== $headers['Requires at least'] ) {
					$errors = array_merge(
						$errors,
						self::check_floor_compatibility( $id, 'plugin header Requires at least', $headers['Requires at least'], $core_wp_floor )
					);
				}
			}

			$verified_api_sources = 0;

			$composer_entry = $plugin_dir . '/composer.json';
			$composer_bytes = $zip->getFromName( $composer_entry );
			if ( is_string( $composer_bytes ) ) {
				$manifest_result = self::extract_composer_manifest_requirements( $id, $plugin_basename, $composer_bytes, $core_php_floor, $core_wp_floor );
				$errors          = array_merge( $errors, $manifest_result['errors'] );
				if ( null !== $manifest_result['required_apis'] ) {
					++$verified_api_sources;
					$errors = array_merge(
						$errors,
						self::compare_api_maps( $id, 'composer.json', $manifest_result['required_apis'], $declared_apis, $core_apis )
					);
				}
			}

			$php_result = self::extract_zip_php_api_requirements( $id, $zip, $plugin_dir );
			$errors     = array_merge( $errors, $php_result['errors'] );
			if ( array() !== $php_result['required_apis'] ) {
				++$verified_api_sources;
				$errors = array_merge(
					$errors,
					self::compare_api_maps( $id, 'shipped PHP source', $php_result['required_apis'], $declared_apis, $core_apis )
				);
			}

			if ( 0 === $verified_api_sources ) {
				$errors[] = "Extension {$id} ZIP declares no verifiable Booster API requirements (neither {$composer_entry} extra.ran-booster-extension.booster-apis.required nor PHP RAN_BOOSTER_*_API_VERSION checks).";
			}
		} finally {
			$zip->close();
		}

		return $errors;
	}

	/**
	 * Parse `composer.json` shipped inside an extension ZIP when present.
	 *
	 * @return array{required_apis: array<string, int>|null, errors: list<string>}
	 */
	private static function extract_composer_manifest_requirements(
		string $id,
		string $plugin_basename,
		string $composer_bytes,
		string $core_php_floor,
		string $core_wp_floor
	): array {
		try {
			$document = json_decode( $composer_bytes, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			return array(
				'required_apis' => null,
				'errors'        => array( "Extension {$id} shipped composer.json is invalid JSON: {$exception->getMessage()}." ),
			);
		}
		if ( ! is_array( $document ) ) {
			return array(
				'required_apis' => null,
				'errors'        => array( "Extension {$id} shipped composer.json must decode to an object." ),
			);
		}

		$extra = $document['extra']['ran-booster-extension'] ?? null;
		if ( ! is_array( $extra ) ) {
			return array(
				'required_apis' => null,
				'errors'        => array( "Extension {$id} shipped composer.json is missing extra.ran-booster-extension metadata." ),
			);
		}

		$errors = array();
		if ( isset( $extra['id'] ) && $id !== $extra['id'] ) {
			$errors[] = "Extension {$id} composer.json extra.ran-booster-extension.id does not match '{$id}'.";
		}
		if ( isset( $extra['plugin-basename'] ) && $plugin_basename !== $extra['plugin-basename'] ) {
			$errors[] = "Extension {$id} composer.json extra.ran-booster-extension.plugin-basename does not match '{$plugin_basename}'.";
		}
		if ( isset( $extra['requires-php'] ) && is_string( $extra['requires-php'] ) ) {
			$errors = array_merge( $errors, self::check_floor_compatibility( $id, 'composer.json requires-php', $extra['requires-php'], $core_php_floor ) );
		}
		if ( isset( $extra['requires-wordpress'] ) && is_string( $extra['requires-wordpress'] ) ) {
			$errors = array_merge( $errors, self::check_floor_compatibility( $id, 'composer.json requires-wordpress', $extra['requires-wordpress'], $core_wp_floor ) );
		}

		$raw_required = $extra['booster-apis']['required'] ?? null;
		if ( ! is_array( $raw_required ) || array() === $raw_required ) {
			$errors[] = "Extension {$id} composer.json is missing a non-empty extra.ran-booster-extension.booster-apis.required map.";
			return array(
				'required_apis' => null,
				'errors'        => $errors,
			);
		}

		$required_apis = array();
		foreach ( $raw_required as $key => $version ) {
			if ( ! is_string( $key ) || '' === $key ) {
				$errors[] = "Extension {$id} composer.json booster-apis.required contains a non-string key.";
				continue;
			}
			if ( ! is_int( $version ) || $version <= 0 ) {
				$errors[] = "Extension {$id} composer.json booster-apis.required.{$key} must be a positive integer.";
				continue;
			}
			if ( 1 === preg_match( self::API_CONSTANT_PATTERN, $key ) ) {
				$constant_name = $key;
			} elseif ( 1 === preg_match( '/\A[a-z][a-z0-9-]*\z/D', $key ) ) {
				$constant_name = 'RAN_BOOSTER_' . strtoupper( str_replace( '-', '_', $key ) ) . '_API_VERSION';
			} else {
				$errors[] = "Extension {$id} composer.json booster-apis.required key '{$key}' cannot be mapped to a Core API constant.";
				continue;
			}
			$required_apis[ $constant_name ] = $version;
		}

		return array(
			'required_apis' => $required_apis,
			'errors'        => $errors,
		);
	}

	/**
	 * Scan shipped PHP files inside the ZIP for exact RAN_BOOSTER_*_API_VERSION checks.
	 *
	 * Supports direct integer comparisons (`15 === RAN_BOOSTER_PROVIDER_API_VERSION`) and
	 * class-constant comparisons (`self::REQUIRED_PORTABILITY_API_VERSION !== constant( 'RAN_BOOSTER_PORTABILITY_API_VERSION' )`).
	 *
	 * @return array{required_apis: array<string, int>, errors: list<string>}
	 */
	private static function extract_zip_php_api_requirements( string $id, ZipArchive $zip, string $plugin_dir ): array {
		$prefix        = $plugin_dir . '/';
		$required_apis = array();
		$errors        = array();

		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles is a native PHP extension property.
		$entry_count = $zip->numFiles;
		for ( $i = 0; $i < $entry_count; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( ! is_string( $name ) || ! str_starts_with( $name, $prefix ) || ! str_ends_with( $name, '.php' ) ) {
				continue;
			}
			$source = $zip->getFromIndex( $i );
			if ( ! is_string( $source ) || ! str_contains( $source, 'RAN_BOOSTER_' ) || ! str_contains( $source, '_API_VERSION' ) ) {
				continue;
			}

			$file_checks = self::extract_php_source_api_checks( $source );
			foreach ( $file_checks['conflicts'] as $conflict ) {
				$errors[] = "Extension {$id} ({$name}): {$conflict}";
			}
			foreach ( $file_checks['apis'] as $constant_name => $version ) {
				if ( isset( $required_apis[ $constant_name ] ) && $required_apis[ $constant_name ] !== $version ) {
					$errors[] = "Extension {$id} ({$name}) checks conflicting versions for {$constant_name}: {$required_apis[ $constant_name ]} vs {$version}.";
					continue;
				}
				$required_apis[ $constant_name ] = $version;
			}
		}

		return array(
			'required_apis' => $required_apis,
			'errors'        => $errors,
		);
	}

	/**
	 * Extract `RAN_BOOSTER_*_API_VERSION` integer comparisons from a single PHP file's tokens.
	 *
	 * @return array{apis: array<string, int>, conflicts: list<string>}
	 */
	private static function extract_php_source_api_checks( string $source ): array {
		$tokens    = self::significant_tokens( $source );
		$count     = count( $tokens );
		$constants = array();
		$ambiguous = array();

		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_CONST !== $tokens[ $i ]['id'] ) {
				continue;
			}
			$cursor = $i + 1;
			// Skip optional PHP 8.3 typed class constant type hint (e.g. `const int FOO = 5`).
			if ( isset( $tokens[ $cursor + 1 ] ) && T_STRING === $tokens[ $cursor ]['id'] && T_STRING === $tokens[ $cursor + 1 ]['id'] ) {
				++$cursor;
			}
			if (
				! isset( $tokens[ $cursor + 2 ] )
				|| T_STRING !== $tokens[ $cursor ]['id']
				|| '=' !== $tokens[ $cursor + 1 ]['text']
				|| T_LNUMBER !== $tokens[ $cursor + 2 ]['id']
			) {
				continue;
			}
			$const_name = $tokens[ $cursor ]['text'];
			$value      = (int) $tokens[ $cursor + 2 ]['text'];
			if ( $value <= 0 ) {
				continue;
			}
			if ( isset( $constants[ $const_name ] ) && $constants[ $const_name ] !== $value ) {
				$ambiguous[ $const_name ] = true;
				unset( $constants[ $const_name ] );
			} elseif ( ! isset( $ambiguous[ $const_name ] ) ) {
				$constants[ $const_name ] = $value;
			}
		}

		$apis        = array();
		$conflicts   = array();
		$comparators = array( T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! in_array( $tokens[ $i ]['id'], $comparators, true ) ) {
				continue;
			}
			$lhs_const = self::match_api_constant_before( $tokens, $i );
			$rhs_int   = self::match_int_after( $tokens, $i, $constants );
			if ( null !== $lhs_const && null !== $rhs_int ) {
				self::record_api_check( $apis, $conflicts, $lhs_const, $rhs_int );
				continue;
			}

			$lhs_int   = self::match_int_before( $tokens, $i, $constants );
			$rhs_const = self::match_api_constant_after( $tokens, $i );
			if ( null !== $lhs_int && null !== $rhs_const ) {
				self::record_api_check( $apis, $conflicts, $rhs_const, $lhs_int );
			}
		}

		return array(
			'apis'      => $apis,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * Record a discovered API version check, capturing any contradiction.
	 *
	 * @param array<string, int> $apis      Accumulated API map.
	 * @param list<string>       $conflicts Accumulated conflict messages.
	 */
	private static function record_api_check( array &$apis, array &$conflicts, string $constant_name, int $version ): void {
		if ( isset( $apis[ $constant_name ] ) && $apis[ $constant_name ] !== $version ) {
			$conflicts[] = "conflicting checks for {$constant_name} ({$apis[ $constant_name ]} vs {$version}).";
			return;
		}
		$apis[ $constant_name ] = $version;
	}

	/**
	 * Compare a verified artifact API map against both Booster::extension_declarations() and live Core APIs.
	 *
	 * @param array<string, int> $actual_apis   APIs extracted from the artifact.
	 * @param array<string, int> $declared_apis APIs declared in Booster::extension_declarations().
	 * @param array<string, int> $core_apis     Live Core APIs from ran-booster.php.
	 * @return list<string>
	 */
	private static function compare_api_maps(
		string $id,
		string $source_label,
		array $actual_apis,
		array $declared_apis,
		array $core_apis
	): array {
		ksort( $actual_apis );
		ksort( $declared_apis );

		$errors = array();
		foreach ( $declared_apis as $constant => $declared_version ) {
			if ( ! array_key_exists( $constant, $actual_apis ) ) {
				$errors[] = "Extension {$id} {$source_label} does not require declared API {$constant}={$declared_version}.";
				continue;
			}
			if ( $actual_apis[ $constant ] !== $declared_version ) {
				$errors[] = "Extension {$id} {$source_label} requires {$constant}={$actual_apis[ $constant ]}, but Booster::extension_declarations() claims {$declared_version}.";
			}
		}
		foreach ( $actual_apis as $constant => $actual_version ) {
			if ( ! array_key_exists( $constant, $declared_apis ) ) {
				$errors[] = "Extension {$id} {$source_label} requires undeclared API {$constant}={$actual_version} missing from Booster::extension_declarations().";
			}
			if ( ! array_key_exists( $constant, $core_apis ) ) {
				$errors[] = "Extension {$id} {$source_label} requires undefined Core API {$constant}={$actual_version}.";
			} elseif ( $core_apis[ $constant ] !== $actual_version ) {
				$errors[] = "Extension {$id} {$source_label} requires {$constant}={$actual_version}, but Core provides {$core_apis[ $constant ]}.";
			}
		}

		return $errors;
	}

	/**
	 * Validate that an extension's PHP or WordPress floor does not exceed Core's floor.
	 *
	 * @return list<string>
	 */
	private static function check_floor_compatibility(
		string $id,
		string $label,
		string $raw_version,
		string $core_floor
	): array {
		try {
			$normalized = self::normalize_floor_version( $raw_version, "{$id} {$label}" );
		} catch ( RuntimeException $exception ) {
			return array( $exception->getMessage() );
		}
		if ( version_compare( $normalized, $core_floor, '>' ) ) {
			return array( "Extension {$id} {$label} ({$raw_version}) exceeds Booster Core floor ({$core_floor})." );
		}

		return array();
	}

	/**
	 * Download an HTTPS archive into a temporary file, enforcing HTTPS-only redirects and HTTP 200.
	 *
	 * @throws RuntimeException When curl fails, returns non-200, or produces an empty archive.
	 */
	private static function download_https_archive( string $id, string $url ): string {
		if ( ! function_exists( 'curl_init' ) ) {
			throw new RuntimeException( 'PHP cURL extension is required to fetch listed extension release archives.' );
		}

		$temp_path = tempnam( sys_get_temp_dir(), 'ran-booster-ext-' );
		if ( false === $temp_path ) {
			throw new RuntimeException( "Could not create a temporary file for extension {$id}." );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Stream HTTPS download directly to a private temp file in standalone CLI verifier.
		$handle = fopen( $temp_path, 'wb' );
		if ( false === $handle ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up unused temporary file path.
			unlink( $temp_path );
			throw new RuntimeException( "Could not open temporary file for extension {$id}." );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_init -- Standalone CLI verifier runs outside WordPress HTTP API.
		$ch = curl_init( $url );
		if ( false === $ch ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close temp handle on init failure.
			fclose( $handle );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up unused temporary file path.
			unlink( $temp_path );
			throw new RuntimeException( "Could not initialize cURL for extension {$id}." );
		}

		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Standalone CLI verifier enforces HTTPS-only download options directly.
			curl_setopt_array(
				$ch,
				array(
					CURLOPT_FILE            => $handle,
					CURLOPT_FOLLOWLOCATION  => true,
					CURLOPT_MAXREDIRS       => 5,
					CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
					CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
					CURLOPT_CONNECTTIMEOUT  => 15,
					CURLOPT_TIMEOUT         => 120,
					CURLOPT_SSL_VERIFYPEER  => true,
					CURLOPT_SSL_VERIFYHOST  => 2,
					CURLOPT_USERAGENT       => 'ran-booster-listed-extension-verifier',
				)
			);

			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- Standalone CLI verifier fetches public release archive.
			$ok = curl_exec( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Read exact HTTP status code for fail-closed verification.
			$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- Capture transport error message without printing credentials.
			$curl_error = curl_error( $ch );
		} finally {
			unset( $ch );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Flush and close temp archive before hashing.
			fclose( $handle );
		}

		if ( true !== $ok || 200 !== $status || ! is_file( $temp_path ) || 0 === filesize( $temp_path ) ) {
			if ( file_exists( $temp_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove failed download artifact.
				unlink( $temp_path );
			}
			$detail = '' !== $curl_error ? " ({$curl_error})" : '';
			throw new RuntimeException( "Extension {$id} archive download failed from {$url} with HTTP {$status}{$detail}." );
		}

		return $temp_path;
	}

	/**
	 * Extract live `RAN_BOOSTER_*_API_VERSION` definitions from `ran-booster.php`.
	 *
	 * @return array<string, int>
	 * @throws RuntimeException When a constant definition cannot be resolved to a positive integer.
	 */
	public static function extract_core_api_constants( string $bootstrap_source ): array {
		$tokens  = self::significant_tokens( $bootstrap_source );
		$count   = count( $tokens );
		$imports = self::extract_use_imports( $tokens );
		$apis    = array();

		for ( $i = 0; $i < $count; $i++ ) {
			if (
				T_STRING !== $tokens[ $i ]['id']
				|| 'define' !== strtolower( $tokens[ $i ]['text'] )
				|| ! isset( $tokens[ $i + 4 ] )
				|| '(' !== $tokens[ $i + 1 ]['text']
				|| T_CONSTANT_ENCAPSED_STRING !== $tokens[ $i + 2 ]['id']
				|| ',' !== $tokens[ $i + 3 ]['text']
			) {
				continue;
			}
			$constant_name = self::unquote_php_string( $tokens[ $i + 2 ]['text'] );
			if ( null === $constant_name || 1 !== preg_match( self::API_CONSTANT_PATTERN, $constant_name ) ) {
				continue;
			}

			$val_index = $i + 4;
			if ( T_LNUMBER === $tokens[ $val_index ]['id'] && isset( $tokens[ $val_index + 1 ] ) && ')' === $tokens[ $val_index + 1 ]['text'] ) {
				$value = (int) $tokens[ $val_index ]['text'];
			} elseif (
				isset( $tokens[ $val_index + 3 ] )
				&& in_array( $tokens[ $val_index ]['id'], array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ), true )
				&& T_DOUBLE_COLON === $tokens[ $val_index + 1 ]['id']
				&& T_STRING === $tokens[ $val_index + 2 ]['id']
				&& ')' === $tokens[ $val_index + 3 ]['text']
			) {
				$class_ref   = $tokens[ $val_index ]['text'];
				$const_ref   = $tokens[ $val_index + 2 ]['text'];
				$fqcn        = str_starts_with( $class_ref, '\\' ) ? ltrim( $class_ref, '\\' ) : ( $imports[ $class_ref ] ?? $class_ref );
				$symbol_name = $fqcn . '::' . $const_ref;
				if ( ! defined( $symbol_name ) ) {
					throw new RuntimeException( "Core API constant {$constant_name} references undefined class constant {$symbol_name}." );
				}
				$resolved = constant( $symbol_name );
				if ( ! is_int( $resolved ) ) {
					throw new RuntimeException( "Core API constant {$constant_name} resolved to a non-integer via {$symbol_name}." );
				}
				$value = $resolved;
			} else {
				throw new RuntimeException( "Core API constant {$constant_name} uses an unsupported define() expression." );
			}

			if ( $value <= 0 ) {
				throw new RuntimeException( "Core API constant {$constant_name} must be a positive integer." );
			}
			if ( isset( $apis[ $constant_name ] ) && $apis[ $constant_name ] !== $value ) {
				throw new RuntimeException( "Core API constant {$constant_name} has conflicting definitions." );
			}
			$apis[ $constant_name ] = $value;
		}

		return $apis;
	}

	/**
	 * Parse standard WordPress plugin headers from the first 8 KiB of a plugin file.
	 *
	 * @return array<string, string>
	 */
	public static function parse_plugin_headers( string $file_contents ): array {
		$head    = str_replace( "\r", "\n", substr( $file_contents, 0, 8192 ) );
		$headers = array();
		foreach ( array( 'Version', 'Requires at least', 'Requires PHP', 'Update URI', 'Requires Plugins' ) as $header_name ) {
			if ( 1 === preg_match( '/^[ \t\/*#@]*' . preg_quote( $header_name, '/' ) . ':(.*)$/mi', $head, $match ) ) {
				$cleaned                 = preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] );
				$headers[ $header_name ] = trim( is_string( $cleaned ) ? $cleaned : '' );
			}
		}

		return $headers;
	}

	/**
	 * Load and strictly validate the beta-only compatibility allowlist JSON file.
	 *
	 * @return list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}>
	 * @throws RuntimeException When the file is unreadable or violates the allowlist schema.
	 */
	public static function load_allowlist( string $path ): array {
		$document = self::decode_json_file( $path, 'listed-extension compatibility allowlist' );
		if ( ! is_array( $document ) ) {
			throw new RuntimeException( 'Allowlist must decode to a JSON object.' );
		}

		$top_keys = array_keys( $document );
		sort( $top_keys );
		if ( array( 'entries', 'schema', 'schema_version' ) !== $top_keys ) {
			throw new RuntimeException( 'Allowlist top-level fields must be exactly schema, schema_version, and entries.' );
		}
		if (
			self::ALLOWLIST_SCHEMA !== ( $document['schema'] ?? null )
			|| self::ALLOWLIST_SCHEMA_VERSION !== ( $document['schema_version'] ?? null )
			|| ! is_array( $document['entries'] ?? null )
			|| ! array_is_list( $document['entries'] )
		) {
			throw new RuntimeException( 'Allowlist schema or schema_version is invalid.' );
		}

		$entries = array();
		foreach ( $document['entries'] as $index => $raw_entry ) {
			if ( ! is_array( $raw_entry ) ) {
				throw new RuntimeException( "Allowlist entry at index {$index} must be an object." );
			}
			$entry_keys = array_keys( $raw_entry );
			sort( $entry_keys );
			if ( array( 'api_constant', 'expected_pinned_version', 'id', 'tracking_issue' ) !== $entry_keys ) {
				throw new RuntimeException( "Allowlist entry at index {$index} has unsupported or missing fields." );
			}
			$id                      = $raw_entry['id'];
			$api_constant            = $raw_entry['api_constant'];
			$expected_pinned_version = $raw_entry['expected_pinned_version'];
			$tracking_issue          = $raw_entry['tracking_issue'];
			if (
				! is_string( $id )
				|| 1 !== preg_match( self::EXTENSION_ID_PATTERN, $id )
				|| ! is_string( $api_constant )
				|| 1 !== preg_match( self::API_CONSTANT_PATTERN, $api_constant )
				|| ! is_int( $expected_pinned_version )
				|| $expected_pinned_version <= 0
				|| ! is_string( $tracking_issue )
				|| 1 !== preg_match( self::TRACKING_ISSUE_PATTERN, $tracking_issue )
			) {
				throw new RuntimeException( "Allowlist entry at index {$index} contains invalid field values." );
			}
			$entries[] = array(
				'id'                      => $id,
				'api_constant'            => $api_constant,
				'expected_pinned_version' => $expected_pinned_version,
				'tracking_issue'          => $tracking_issue,
			);
		}

		return $entries;
	}

	/**
	 * Parse CLI arguments into an explicit options structure.
	 *
	 * @param list<string> $arguments CLI arguments after the script name.
	 * @return array{
	 *     allowlist_path: string,
	 *     core_apis_json: string|null,
	 *     core_version: string|null,
	 *     declarations_json: string|null,
	 *     fixture_map_path: string|null
	 * }
	 * @throws RuntimeException On unknown or incomplete options.
	 */
	private static function parse_arguments( array $arguments, string $repo_root ): array {
		$options = array(
			'allowlist_path'    => $repo_root . '/scripts/listed-extension-compat-allowlist.json',
			'core_apis_json'    => null,
			'core_version'      => null,
			'declarations_json' => null,
			'fixture_map_path'  => null,
		);

		foreach ( $arguments as $argument ) {
			if ( str_starts_with( $argument, '--allowlist=' ) ) {
				$options['allowlist_path'] = substr( $argument, strlen( '--allowlist=' ) );
			} elseif ( str_starts_with( $argument, '--fixture-map=' ) ) {
				$options['fixture_map_path'] = substr( $argument, strlen( '--fixture-map=' ) );
			} elseif ( str_starts_with( $argument, '--core-version=' ) ) {
				$options['core_version'] = substr( $argument, strlen( '--core-version=' ) );
			} elseif ( str_starts_with( $argument, '--core-apis-json=' ) ) {
				$options['core_apis_json'] = substr( $argument, strlen( '--core-apis-json=' ) );
			} elseif ( str_starts_with( $argument, '--declarations-json=' ) ) {
				$options['declarations_json'] = substr( $argument, strlen( '--declarations-json=' ) );
			} else {
				throw new RuntimeException( "Unsupported argument: {$argument}" );
			}
		}

		if ( '' === $options['allowlist_path'] ) {
			throw new RuntimeException( '--allowlist requires a non-empty file path.' );
		}

		return $options;
	}

	/**
	 * Load Core's live listed extension declarations without requiring WordPress.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function load_core_declarations( string $repo_root ): array {
		require_once $repo_root . '/RAN/Booster.php';
		return \RAN\Booster::extension_declarations( false );
	}

	/**
	 * Register a minimal PSR-4 autoloader for Core's `RAN\` classes when running standalone.
	 */
	private static function register_core_autoloader( string $repo_root ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $repo_root ): void {
				$prefix = 'RAN\\';
				if ( ! str_starts_with( $class_name, $prefix ) ) {
					return;
				}
				$relative = substr( $class_name, strlen( $prefix ) );
				$file     = $repo_root . '/RAN/' . str_replace( '\\', '/', $relative ) . '.php';
				if ( is_file( $file ) ) {
					require_once $file;
				}
			}
		);
	}

	/**
	 * Load an offline JSON map of extension id or asset_url => local ZIP path.
	 *
	 * @return array<string, string>
	 * @throws RuntimeException When the JSON is invalid.
	 */
	private static function load_fixture_map( string $path ): array {
		$decoded = self::decode_json_file( $path, 'fixture map' );
		if ( ! is_array( $decoded ) ) {
			throw new RuntimeException( 'Fixture map must decode to a JSON object.' );
		}
		$result = array();
		foreach ( $decoded as $key => $value ) {
			if ( ! is_string( $key ) || ! is_string( $value ) || '' === $key || '' === $value ) {
				throw new RuntimeException( 'Fixture map entries must map non-empty strings to local ZIP file paths.' );
			}
			$result[ $key ] = $value;
		}

		return $result;
	}

	/**
	 * Load an override Core API map from JSON (for offline CLI tests).
	 *
	 * @return array<string, int>
	 * @throws RuntimeException When the JSON is invalid.
	 */
	private static function load_core_apis_json( string $path ): array {
		$decoded = self::decode_json_file( $path, 'core APIs override' );
		if ( ! is_array( $decoded ) ) {
			throw new RuntimeException( 'Core APIs override must decode to an object.' );
		}
		$result = array();
		foreach ( $decoded as $key => $value ) {
			if ( ! is_string( $key ) || ! is_int( $value ) ) {
				throw new RuntimeException( 'Core APIs override must map constant names to integers.' );
			}
			$result[ $key ] = $value;
		}

		return $result;
	}

	/**
	 * Load an override extension declarations list from JSON (for offline CLI tests).
	 *
	 * @return list<array<string, mixed>>
	 * @throws RuntimeException When the JSON is invalid.
	 */
	private static function load_declarations_json( string $path ): array {
		$decoded = self::decode_json_file( $path, 'declarations override' );
		if ( ! is_array( $decoded ) || ! array_is_list( $decoded ) ) {
			throw new RuntimeException( 'Declarations override must decode to a JSON list.' );
		}
		$result = array();
		foreach ( $decoded as $item ) {
			if ( ! is_array( $item ) ) {
				throw new RuntimeException( 'Each declaration override entry must be a JSON object.' );
			}
			$result[] = $item;
		}

		return $result;
	}

	/**
	 * Read and strictly decode a local JSON file.
	 *
	 * @throws RuntimeException When the file cannot be read or contains invalid JSON.
	 */
	private static function decode_json_file( string $path, string $label ): mixed {
		$bytes = self::read_file_bytes( $path, $label );
		try {
			return json_decode( $bytes, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			throw new RuntimeException( "Invalid JSON in {$label}: {$exception->getMessage()}." );
		}
	}

	/**
	 * Normalize a `X.Y` or `X.Y.Z` floor version to `X.Y.Z`.
	 *
	 * @throws RuntimeException When the version string is empty or malformed.
	 */
	private static function normalize_floor_version( string $version, string $label ): string {
		if ( 1 !== preg_match( self::FLOOR_VERSION_PATTERN, $version ) ) {
			throw new RuntimeException( "{$label} version is missing or malformed: '{$version}'." );
		}

		return 1 === substr_count( $version, '.' ) ? $version . '.0' : $version;
	}

	private static function is_valid_https_url( string $url ): bool {
		if ( '' === $url || 1 === preg_match( '/[\s\x00-\x1f]/', $url ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Standalone CLI verifier validates HTTPS scheme without WordPress loaded.
		$parts = parse_url( $url );
		return is_array( $parts )
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& is_string( $parts['host'] ?? null )
			&& '' !== $parts['host'];
	}

	/**
	 * Return non-whitespace, non-comment tokens as uniform `{id: int|null, text: string}` records.
	 *
	 * @return list<array{id: int|null, text: string}>
	 */
	private static function significant_tokens( string $source ): array {
		$result = array();
		foreach ( token_get_all( $source ) as $token ) {
			if ( is_string( $token ) ) {
				$result[] = array(
					'id'   => null,
					'text' => $token,
				);
				continue;
			}
			if ( in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$result[] = array(
				'id'   => $token[0],
				'text' => $token[1],
			);
		}

		return $result;
	}

	/**
	 * Extract `use Foo\Bar;` and `use Foo\Bar as Baz;` imports from tokens.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return array<string, string>
	 */
	private static function extract_use_imports( array $tokens ): array {
		$imports = array();
		$count   = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_USE !== $tokens[ $i ]['id'] ) {
				continue;
			}
			$next = $tokens[ $i + 1 ] ?? null;
			if ( null === $next || '(' === $next['text'] ) {
				continue;
			}
			if ( ! in_array( $next['id'], array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}
			$fqcn  = ltrim( $next['text'], '\\' );
			$alias = str_contains( $fqcn, '\\' ) ? substr( $fqcn, (int) strrpos( $fqcn, '\\' ) + 1 ) : $fqcn;
			if ( isset( $tokens[ $i + 3 ] ) && T_AS === $tokens[ $i + 2 ]['id'] && T_STRING === $tokens[ $i + 3 ]['id'] ) {
				$alias = $tokens[ $i + 3 ]['text'];
			}
			$imports[ $alias ] = $fqcn;
		}

		return $imports;
	}

	/**
	 * Match a `RAN_BOOSTER_*_API_VERSION` bare constant or `constant('...')` immediately before index `$op`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function match_api_constant_before( array $tokens, int $op ): ?string {
		if (
			$op >= 1
			&& T_STRING === $tokens[ $op - 1 ]['id']
			&& 1 === preg_match( self::API_CONSTANT_PATTERN, $tokens[ $op - 1 ]['text'] )
			&& ( $op < 2 || ! in_array( $tokens[ $op - 2 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR ), true ) )
		) {
			return $tokens[ $op - 1 ]['text'];
		}
		if (
			$op >= 4
			&& ')' === $tokens[ $op - 1 ]['text']
			&& T_CONSTANT_ENCAPSED_STRING === $tokens[ $op - 2 ]['id']
			&& '(' === $tokens[ $op - 3 ]['text']
			&& T_STRING === $tokens[ $op - 4 ]['id']
			&& 'constant' === strtolower( $tokens[ $op - 4 ]['text'] )
		) {
			$name = self::unquote_php_string( $tokens[ $op - 2 ]['text'] );
			return null !== $name && 1 === preg_match( self::API_CONSTANT_PATTERN, $name ) ? $name : null;
		}

		return null;
	}

	/**
	 * Match a `RAN_BOOSTER_*_API_VERSION` bare constant or `constant('...')` immediately after index `$op`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function match_api_constant_after( array $tokens, int $op ): ?string {
		if (
			isset( $tokens[ $op + 1 ] )
			&& T_STRING === $tokens[ $op + 1 ]['id']
			&& 1 === preg_match( self::API_CONSTANT_PATTERN, $tokens[ $op + 1 ]['text'] )
		) {
			return $tokens[ $op + 1 ]['text'];
		}
		if (
			isset( $tokens[ $op + 4 ] )
			&& T_STRING === $tokens[ $op + 1 ]['id']
			&& 'constant' === strtolower( $tokens[ $op + 1 ]['text'] )
			&& '(' === $tokens[ $op + 2 ]['text']
			&& T_CONSTANT_ENCAPSED_STRING === $tokens[ $op + 3 ]['id']
			&& ')' === $tokens[ $op + 4 ]['text']
		) {
			$name = self::unquote_php_string( $tokens[ $op + 3 ]['text'] );
			return null !== $name && 1 === preg_match( self::API_CONSTANT_PATTERN, $name ) ? $name : null;
		}

		return null;
	}

	/**
	 * Match a positive integer literal or `self::CONST` immediately before index `$op`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens    Significant tokens.
	 * @param array<string, int>                      $constants Local class integer constants.
	 */
	private static function match_int_before( array $tokens, int $op, array $constants ): ?int {
		if ( $op >= 1 && T_LNUMBER === $tokens[ $op - 1 ]['id'] ) {
			$value = (int) $tokens[ $op - 1 ]['text'];
			return $value > 0 ? $value : null;
		}
		if (
			$op >= 3
			&& T_STRING === $tokens[ $op - 1 ]['id']
			&& T_DOUBLE_COLON === $tokens[ $op - 2 ]['id']
			&& in_array( $tokens[ $op - 3 ]['id'], array( T_STRING, T_STATIC ), true )
			&& isset( $constants[ $tokens[ $op - 1 ]['text'] ] )
		) {
			return $constants[ $tokens[ $op - 1 ]['text'] ];
		}

		return null;
	}

	/**
	 * Match a positive integer literal or `self::CONST` immediately after index `$op`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens    Significant tokens.
	 * @param array<string, int>                      $constants Local class integer constants.
	 */
	private static function match_int_after( array $tokens, int $op, array $constants ): ?int {
		if ( isset( $tokens[ $op + 1 ] ) && T_LNUMBER === $tokens[ $op + 1 ]['id'] ) {
			$value = (int) $tokens[ $op + 1 ]['text'];
			return $value > 0 ? $value : null;
		}
		if (
			isset( $tokens[ $op + 3 ] )
			&& in_array( $tokens[ $op + 1 ]['id'], array( T_STRING, T_STATIC ), true )
			&& T_DOUBLE_COLON === $tokens[ $op + 2 ]['id']
			&& T_STRING === $tokens[ $op + 3 ]['id']
			&& isset( $constants[ $tokens[ $op + 3 ]['text'] ] )
		) {
			return $constants[ $tokens[ $op + 3 ]['text'] ];
		}

		return null;
	}

	private static function unquote_php_string( string $literal ): ?string {
		if ( strlen( $literal ) < 2 ) {
			return null;
		}
		$quote = $literal[0];
		if ( ( "'" !== $quote && '"' !== $quote ) || $literal[ strlen( $literal ) - 1 ] !== $quote ) {
			return null;
		}

		return substr( $literal, 1, -1 );
	}

	/**
	 * Read an exact local file or throw a clear exception.
	 *
	 * @throws RuntimeException When the file does not exist or cannot be read.
	 */
	private static function read_file_bytes( string $path, string $label ): string {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new RuntimeException( "Cannot read {$label} at {$path}." );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Standalone CLI verifier reads local repo/fixture files before WordPress is loaded.
		$bytes = file_get_contents( $path );
		if ( false === $bytes ) {
			throw new RuntimeException( "Cannot read {$label} at {$path}." );
		}

		return $bytes;
	}

	private static function write_stdout( string $message ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI reports verification progress to STDOUT.
		fwrite( STDOUT, $message );
	}

	private static function write_stderr( string $message ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Standalone CLI reports verification errors to STDERR.
		fwrite( STDERR, $message );
	}

	private static function usage(): string {
		return 'Usage: php scripts/verify-listed-extensions.php '
			. '[--allowlist=<path>] [--fixture-map=<path>] '
			. '[--core-version=<semver>] [--core-apis-json=<path>] [--declarations-json=<path>]' . "\n";
	}
}

if ( PHP_SAPI === 'cli' ) {
	$ran_booster_script_filename = $_SERVER['SCRIPT_FILENAME'] ?? '';
	if ( is_string( $ran_booster_script_filename ) && '' !== $ran_booster_script_filename && realpath( $ran_booster_script_filename ) === realpath( __FILE__ ) ) {
		$ran_booster_raw_argv  = $GLOBALS['argv'] ?? array();
		$ran_booster_argv      = is_array( $ran_booster_raw_argv )
			? array_values( array_filter( $ran_booster_raw_argv, 'is_string' ) )
			: array();
		$ran_booster_exit_code = ListedExtensionVerifier::main( $ran_booster_argv );
		exit( (int) $ran_booster_exit_code );
	}
}
