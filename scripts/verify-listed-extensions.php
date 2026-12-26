<?php
/**
 * Release-PR verifier for official extensions listed in RAN\Booster::extension_declarations().
 *
 * Enforces Layer 1 (Core API constant parity + beta-only temporary allowlist with strict
 * SemVer 2.0 validation and RC/stable auto-expiry) and Layer 2 (bounded HTTPS release
 * archive download with transient retries, SHA-256 verification, Booster ArchiveSafety
 * validation, strict WordPress plugin header and Composer floor checks, and authoritative
 * manifest / bootstrap-reachable PHP API requirement verification).
 *
 * Standalone CLI tool: runs without WordPress or Composer dev dependencies; uses Composer 2's
 * bundled Composer\Semver implementation when evaluating require.php constraints.
 */

declare(strict_types=1);

namespace RAN\Tooling;

use JsonException;
use Phar;
use RAN\PackageArtifactLimit;
use RAN\UpdaterSupport\V1\ArchiveSafety;
use RAN\UpdaterSupport\V1\WordPressHeaders;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Verifies listed extension declarations, beta allowlist hygiene, and shipped release ZIPs.
 */
final class ListedExtensionVerifier {
	private const ALLOWLIST_SCHEMA          = 'ran-booster-listed-extension-compat-allowlist';
	private const ALLOWLIST_SCHEMA_VERSION  = 1;
	public const MAX_METADATA_ENTRY_BYTES   = 1048576;
	private const DOWNLOAD_MAX_ATTEMPTS     = 3;
	private const DOWNLOAD_RETRY_DELAY_USEC = 500000;
	private const STREAM_CHUNK_BYTES        = 65536;
	private const API_CONSTANT_PATTERN      = '/\ARAN_BOOSTER_[A-Z0-9_]+_API_VERSION\z/D';
	private const SEMVER_PATTERN            = '/\A(?P<major>0|[1-9][0-9]*)\.(?P<minor>0|[1-9][0-9]*)\.(?P<patch>0|[1-9][0-9]*)(?:-(?P<prerelease>(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9][0-9]*|[0-9]*[A-Za-z-][0-9A-Za-z-]*))*))?(?:\+(?P<build>[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?\z/D';
	private const NUMERIC_ID_PATTERN        = '/\A(?:0|[1-9][0-9]*)\z/D';
	private const FLOOR_VERSION_PATTERN     = '/\A(?:0|[1-9][0-9]*)\.(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*))?\z/D';
	private const SHA256_PATTERN            = '/\A[0-9a-f]{64}\z/D';
	private const EXTENSION_ID_PATTERN      = '/\A[a-z0-9][a-z0-9-]*\z/D';
	private const TRACKING_ISSUE_PATTERN    = '/\Ahttps:\/\/github\.com\/RocketsAreNostalgic\/[A-Za-z0-9_.-]+\/issues\/[1-9][0-9]*\z/D';
	private const PLUGIN_BASENAME_PATTERN   = '/\A([a-z0-9][a-z0-9_-]*)\/([a-z0-9][a-z0-9_-]*\.php)\z/D';
	private const PLUGIN_HEADER_LABELS      = array(
		'Plugin Name'       => 'Plugin Name',
		'Version'           => 'Version',
		'Requires at least' => 'Requires at least',
		'Requires PHP'      => 'Requires PHP',
		'Update URI'        => 'Update URI',
		'Requires Plugins'  => 'Requires Plugins',
	);

	private static bool $composer_semver_loaded = false;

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
			self::write_stderr( $exception->getMessage() . "\n" . self::usage() );
			return 2;
		}

		try {
			self::register_core_autoloader( $repo_root );
			$bootstrap      = self::read_file_bytes( $repo_root . '/ran-booster.php', 'Core bootstrap file' );
			$core_headers   = self::parse_plugin_headers( $bootstrap );
			$core_version   = $options['core_version'] ?? self::single_header_value( $core_headers, 'Version' );
			$core_php_floor = self::normalize_floor_version( self::single_header_value( $core_headers, 'Requires PHP' ), 'Core Requires PHP' );
			$core_wp_floor  = self::normalize_floor_version( self::single_header_value( $core_headers, 'Requires at least' ), 'Core Requires at least' );
			$maximum_bytes  = PackageArtifactLimit::DEFAULT_MAXIMUM_ARTIFACT_BYTES;

			$core_apis    = null !== $options['core_apis_json']
				? self::load_core_apis_json( $options['core_apis_json'] )
				: self::extract_core_api_constants( $bootstrap );
			$declarations = null !== $options['declarations_json']
				? self::load_declarations_json( $options['declarations_json'] )
				: self::load_core_declarations( $repo_root );
			$allowlist    = self::load_allowlist( $options['allowlist_path'] );
			$fixture_map  = null !== $options['fixture_map_path']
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
					self::write_stdout( 'SKIP ' . $id . ' (beta allowlist: ' . implode( '; ', $evaluation['allowlisted_ids'][ $id ] ) . ")\n" );
					continue;
				}

				$extension_errors = self::verify_extension_archive( $extension, $core_apis, $core_php_floor, $core_wp_floor, $maximum_bytes, $fixture_map );
				if ( array() !== $extension_errors ) {
					array_push( $errors, ...$extension_errors );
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
	 * Strictly parse a SemVer 2.0 version once and classify beta-prerelease admission.
	 *
	 * Admits `is_beta` only after full SemVer 2.0 validation succeeds and the prerelease
	 * starts with exact `beta` followed by a numeric prerelease identifier (e.g. `1.0.0-beta.55`).
	 *
	 * @return array{major: int, minor: int, patch: int, prerelease: list<string>, build: list<string>, is_beta: bool}|null
	 */
	public static function parse_semver( string $version ): ?array {
		if ( 1 !== preg_match( self::SEMVER_PATTERN, $version, $matches ) ) {
			return null;
		}

		$prerelease = isset( $matches['prerelease'] ) && '' !== $matches['prerelease'] ? explode( '.', $matches['prerelease'] ) : array();
		$build      = isset( $matches['build'] ) ? explode( '.', $matches['build'] ) : array();
		$is_beta    = count( $prerelease ) >= 2
			&& 'beta' === $prerelease[0]
			&& 1 === preg_match( self::NUMERIC_ID_PATTERN, $prerelease[1] );

		return array(
			'major'      => (int) $matches['major'],
			'minor'      => (int) $matches['minor'],
			'patch'      => (int) $matches['patch'],
			'prerelease' => $prerelease,
			'build'      => $build,
			'is_beta'    => $is_beta,
		);
	}

	/** Return true strictly for valid SemVer 2.0 `-beta.<numeric>` prereleases. */
	public static function is_beta_prerelease( string $version ): bool {
		$parsed = self::parse_semver( $version );

		return null !== $parsed && $parsed['is_beta'];
	}

	/**
	 * Evaluate Layer 1 compatibility and beta-only allowlist invariants.
	 *
	 * @param array<string, int>                                                                                $core_apis    Core API constants map.
	 * @param list<array<string, mixed>>                                                                        $declarations Listed extension declarations.
	 * @param list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}> $allowlist  Parsed allowlist entries.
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

		$parsed_core_version = self::parse_semver( $core_version );
		if ( null === $parsed_core_version ) {
			$errors[] = "Core Version header is missing or malformed: '{$core_version}'.";
		}
		if ( array() === $core_apis ) {
			$errors[] = 'No Core RAN_BOOSTER_*_API_VERSION constants were discovered.';
		}
		if ( array() === $declarations ) {
			$errors[] = 'Booster::extension_declarations(false) returned no extensions.';
		}

		// Beta allowlist admission requires strict SemVer validation to succeed first.
		$is_beta = null !== $parsed_core_version && $parsed_core_version['is_beta'];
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

		/** @var array<string, array<string, int>> $allowlist_index */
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
			$allowlist_index[ $id ][ $constant ] = $expected;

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
				if ( $is_beta && ( $allowlist_index[ $id ][ $constant ] ?? null ) === $declared_version ) {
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
	 * Classify whether a failed HTTPS download attempt is transient and eligible for retry.
	 *
	 * Never retries byte-limit aborts or deterministic HTTP 4xx client errors (except 408/429),
	 * even when cURL also reports a transfer error (e.g. truncated 403/404 response body).
	 * Retries transport errors, HTTP 408/429, and HTTP 5xx responses.
	 */
	public static function is_retryable_download_failure( bool $exec_ok, int $status, bool $exceeded_byte_limit, int $curl_errno = 0 ): bool {
		if ( $exceeded_byte_limit ) {
			return false;
		}
		if ( $status >= 400 && $status < 500 && 408 !== $status && 429 !== $status ) {
			return false;
		}

		return ! $exec_ok || 0 !== $curl_errno || 408 === $status || 429 === $status || ( $status >= 500 && $status <= 599 );
	}

	/**
	 * Evaluate whether a normalized `X.Y.Z` version satisfies a Composer version constraint
	 * using Composer's own `Composer\Semver\Semver::satisfies()` implementation.
	 *
	 * @throws RuntimeException When the version or constraint syntax is invalid or Composer\Semver is unavailable.
	 */
	public static function satisfies_composer_version_constraint( string $version, string $constraint ): bool {
		$normalized_version = self::normalize_floor_version( $version, 'Target PHP' );
		$trimmed            = trim( $constraint );
		if ( '' === $trimmed ) {
			throw new RuntimeException( 'Composer version constraint must be non-empty.' );
		}

		self::ensure_composer_semver_loaded();
		$callable = array( 'Composer\\Semver\\Semver', 'satisfies' );
		if ( ! is_callable( $callable ) ) {
			throw new RuntimeException( 'Composer\\Semver\\Semver::satisfies() is not callable.' );
		}

		try {
			$satisfied = $callable( $normalized_version, $trimmed );
		} catch ( Throwable $exception ) {
			throw new RuntimeException(
				"Malformed Composer version constraint '{$constraint}': {$exception->getMessage()}",
				0,
				$exception
			);
		}
		if ( ! is_bool( $satisfied ) ) {
			throw new RuntimeException( "Composer\\Semver\\Semver::satisfies() returned a non-boolean result for '{$constraint}'." );
		}

		return $satisfied;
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
				! self::is_global_function_token( $tokens[ $i ], 'define' )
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
				&& self::is_class_name_token( $tokens[ $val_index ] )
				&& T_DOUBLE_COLON === $tokens[ $val_index + 1 ]['id']
				&& T_STRING === $tokens[ $val_index + 2 ]['id']
				&& ')' === $tokens[ $val_index + 3 ]['text']
			) {
				$class_ref   = $tokens[ $val_index ]['text'];
				$fqcn        = str_starts_with( $class_ref, '\\' ) ? ltrim( $class_ref, '\\' ) : ( $imports[ $class_ref ] ?? $class_ref );
				$symbol_name = $fqcn . '::' . $tokens[ $val_index + 2 ]['text'];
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
	 * Parse standard WordPress plugin headers via Booster's shared WordPressHeaders parser.
	 *
	 * @return array<string, non-empty-list<string>>
	 */
	public static function parse_plugin_headers( string $file_contents ): array {
		return WordPressHeaders::parse( $file_contents, self::PLUGIN_HEADER_LABELS );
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
				! is_string( $id ) || 1 !== preg_match( self::EXTENSION_ID_PATTERN, $id )
				|| ! is_string( $api_constant ) || 1 !== preg_match( self::API_CONSTANT_PATTERN, $api_constant )
				|| ! is_int( $expected_pinned_version ) || $expected_pinned_version <= 0
				|| ! is_string( $tracking_issue ) || 1 !== preg_match( self::TRACKING_ISSUE_PATTERN, $tracking_issue )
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
	 * @param array<string, mixed>       $extension   Listed extension declaration.
	 * @param array<string, int>         $core_apis   Core live API constants.
	 * @param array<string, string>|null $fixture_map Optional offline map (id or asset_url => local ZIP path).
	 * @return list<string>
	 */
	private static function verify_extension_archive(
		array $extension,
		array $core_apis,
		string $core_php_floor,
		string $core_wp_floor,
		int $maximum_bytes,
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
		if ( ! is_string( $release_version ) || null === self::parse_semver( $release_version ) ) {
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
		$temp_zip_path = null;
		try {
			if ( null !== $fixture_map ) {
				$zip_path = $fixture_map[ $id ] ?? $fixture_map[ $asset_url ] ?? null;
				if ( ! is_string( $zip_path ) || '' === $zip_path || ! is_file( $zip_path ) ) {
					return array( "Extension {$id} has no readable ZIP fixture in --fixture-map." );
				}
			} else {
				$temp_zip_path = self::download_https_archive( $id, $asset_url, $maximum_bytes );
				$zip_path      = $temp_zip_path;
			}

			$archive_size = filesize( $zip_path );
			if ( false === $archive_size || $archive_size <= 0 || $archive_size > $maximum_bytes ) {
				return array( "Extension {$id} archive size exceeds Booster's {$maximum_bytes}-byte limit or is empty." );
			}

			$actual_sha256 = hash_file( 'sha256', $zip_path );
			if ( ! is_string( $actual_sha256 ) || ! hash_equals( $expected_sha256, $actual_sha256 ) ) {
				$reported = is_string( $actual_sha256 ) ? $actual_sha256 : '<unreadable>';
				return array( "Extension {$id} SHA-256 mismatch: expected {$expected_sha256}, got {$reported}." );
			}

			return self::inspect_zip_contents(
				$id,
				$zip_path,
				$plugin_parts[1],
				$plugin_basename,
				$release_version,
				is_string( $canonical_update_uri ) ? $canonical_update_uri : null,
				$declared_apis,
				$core_apis,
				$core_php_floor,
				$core_wp_floor,
				$maximum_bytes
			);
		} finally {
			if ( null !== $temp_zip_path && file_exists( $temp_zip_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove temporary downloaded extension archive in standalone CLI verifier.
				unlink( $temp_zip_path );
			}
		}
	}

	/**
	 * Validate a verified ZIP against Booster's ArchiveSafety policy, then check headers, floors, and APIs.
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
		string $core_wp_floor,
		int $maximum_bytes
	): array {
		$zip    = new ZipArchive();
		$opened = $zip->open( $zip_path, ZipArchive::RDONLY );
		if ( true !== $opened ) {
			return array( "Extension {$id} archive could not be opened as a valid ZIP (ZipArchive error {$opened})." );
		}

		try {
			$inventory = self::validate_and_read_zip_inventory( $id, $zip, $plugin_dir, $plugin_basename, $maximum_bytes );
		} catch ( RuntimeException $exception ) {
			return array( $exception->getMessage() );
		} finally {
			$zip->close();
		}

		$errors = null === $inventory['plugin_header_bytes']
			? array( "Extension {$id} ZIP is missing main plugin file {$plugin_basename}." )
			: self::validate_plugin_headers( $id, $inventory['plugin_header_bytes'], $release_version, $canonical_update_uri, $core_php_floor, $core_wp_floor );

		$php_analysis = self::analyze_shipped_php_api_guards( $id, $plugin_basename, $inventory['php_files'], $inventory['composer_bytes'] );
		array_push( $errors, ...$php_analysis['errors'] );

		if ( null !== $inventory['composer_bytes'] ) {
			$manifest_result = self::extract_composer_manifest_requirements( $id, $plugin_basename, $inventory['composer_bytes'], $core_php_floor, $core_wp_floor );
			array_push( $errors, ...$manifest_result['errors'] );
			if ( null !== $manifest_result['required_apis'] ) {
				array_push( $errors, ...self::compare_api_maps( $id, 'composer.json', $manifest_result['required_apis'], $declared_apis, $core_apis ) );
			}
			// Never let a disagreeing shipped PHP guard pass silently alongside composer.json.
			if ( array() !== $php_analysis['all_apis'] ) {
				array_push( $errors, ...self::verify_php_guards_agree( $id, $php_analysis['all_apis'], $declared_apis, $core_apis ) );
			}
		} elseif ( array() === $php_analysis['reachable_apis'] ) {
			if ( array() !== $php_analysis['all_apis'] ) {
				array_push( $errors, ...self::verify_php_guards_agree( $id, $php_analysis['all_apis'], $declared_apis, $core_apis ) );
			}
			$hint     = array() !== $php_analysis['all_apis'] ? ' (only uncalled/unreachable PHP checks were found)' : '';
			$errors[] = "Extension {$id} ZIP declares no authoritative Booster API requirements{$hint}; ship composer.json extra.ran-booster-extension.booster-apis.required or bootstrap-reachable PHP RAN_BOOSTER_*_API_VERSION guards.";
		} else {
			array_push( $errors, ...self::compare_api_maps( $id, 'shipped PHP source', $php_analysis['reachable_apis'], $declared_apis, $core_apis ) );
			$unreachable_apis = array_diff_key( $php_analysis['all_apis'], $php_analysis['reachable_apis'] );
			if ( array() !== $unreachable_apis ) {
				array_push( $errors, ...self::verify_php_guards_agree( $id, $unreachable_apis, $declared_apis, $core_apis ) );
			}
		}

		return $errors;
	}

	/**
	 * Enforce Booster's ExtensionInstaller ArchiveSafety policy while streaming bounded metadata entries.
	 *
	 * @return array{plugin_header_bytes: string|null, composer_bytes: string|null, php_files: array<string, string>}
	 * @throws RuntimeException On any ArchiveSafety, stream, or metadata size-limit violation.
	 */
	private static function validate_and_read_zip_inventory(
		string $id,
		ZipArchive $zip,
		string $plugin_dir,
		string $plugin_basename,
		int $maximum_bytes
	): array {
		// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native ZipArchive property.
		$entry_count = $zip->numFiles;
		if ( null !== ArchiveSafety::entry_count_failure( $entry_count ) ) {
			throw new RuntimeException( "Extension {$id} archive violates entry count policy ({$entry_count} entries)." );
		}

		$prefix              = $plugin_dir . '/';
		$composer_entry      = $prefix . 'composer.json';
		$entries             = array();
		$total_expanded      = 0;
		$plugin_header_bytes = null;
		$composer_bytes      = null;
		$php_files           = array();

		for ( $i = 0; $i < $entry_count; ++$i ) {
			$name  = $zip->getNameIndex( $i );
			$entry = is_string( $name ) ? ArchiveSafety::normalize_path( $name ) : null;
			if ( null === $entry || ! str_starts_with( $name, $prefix ) ) {
				$reason = is_string( $name ) ? ( ArchiveSafety::path_failure( $name ) ?? 'outside_plugin_root' ) : 'path_unreadable';
				throw new RuntimeException( "Extension {$id} archive contains an unsafe or out-of-root entry ({$reason})." );
			}
			$entries[] = $entry;

			$opsys      = 0;
			$attributes = 0;
			$type_issue = ! $zip->getExternalAttributesIndex( $i, $opsys, $attributes )
				? 'entry_metadata_unavailable'
				: ArchiveSafety::entry_type_reason( $opsys, $attributes, $entry['directory'] );
			if ( null !== $type_issue ) {
				throw new RuntimeException( "Extension {$id} archive contains a rejected entry type ({$type_issue}) at {$entry['path']}." );
			}

			$stat   = $zip->statIndex( $i );
			$policy = is_array( $stat )
				? ArchiveSafety::entry_policy_failure( $stat, $entry['directory'], $maximum_bytes - $total_expanded )
				: 'entry_policy_metadata_invalid';
			if ( ! is_array( $stat ) || ! is_int( $stat['size'] ?? null ) || null !== $policy ) {
				throw new RuntimeException( "Extension {$id} archive violates entry size/compression policy ({$policy}) at {$entry['path']}." );
			}

			if ( $entry['directory'] ) {
				continue;
			}

			$declared_size   = $stat['size'];
			$total_expanded += $declared_size;
			$is_plugin_file  = $entry['path'] === $plugin_basename;
			$is_composer     = $entry['path'] === $composer_entry;
			$is_php_file     = str_ends_with( $entry['path'], '.php' );

			if ( ( $is_composer || $is_php_file ) && $declared_size > self::MAX_METADATA_ENTRY_BYTES ) {
				throw new RuntimeException( "Extension {$id} archive entry {$entry['path']} expanded size ({$declared_size} bytes) exceeds metadata inspection limit (" . self::MAX_METADATA_ENTRY_BYTES . ' bytes).' );
			}

			$stream = $zip->getStreamIndex( $i );
			if ( ! is_resource( $stream ) ) {
				throw new RuntimeException( "Extension {$id} archive entry {$entry['path']} could not be streamed." );
			}

			$buffer        = '';
			$header_buffer = '';
			$capture_full  = $is_composer || $is_php_file;
			try {
				$read = 0;
				while ( ! feof( $stream ) && $read <= $declared_size ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Stream ZIP entry in bounded chunks to enforce exact expanded size.
					$chunk = fread( $stream, self::STREAM_CHUNK_BYTES );
					if ( false === $chunk ) {
						throw new RuntimeException( "Extension {$id} archive entry {$entry['path']} failed during stream read." );
					}
					$read += strlen( $chunk );
					if ( $read > $declared_size ) {
						break;
					}
					if ( $capture_full ) {
						$buffer .= $chunk;
					}
					if ( $is_plugin_file && strlen( $header_buffer ) < WordPressHeaders::MAX_BYTES ) {
						$header_buffer .= substr( $chunk, 0, WordPressHeaders::MAX_BYTES - strlen( $header_buffer ) );
					}
				}
				if ( $read !== $declared_size ) {
					throw new RuntimeException( "Extension {$id} archive entry {$entry['path']} actual expanded size does not match ZIP header ({$declared_size} bytes)." );
				}
			} finally {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close ZIP entry stream cleanly.
				fclose( $stream );
			}

			if ( $is_plugin_file ) {
				$plugin_header_bytes = $header_buffer;
			}
			if ( $is_composer ) {
				$composer_bytes = $buffer;
			}
			if ( $is_php_file ) {
				$php_files[ $entry['path'] ] = $buffer;
			}
		}

		$collision = ArchiveSafety::collision_failure( $entries );
		if ( null !== $collision ) {
			throw new RuntimeException( "Extension {$id} archive contains colliding or duplicate entries ({$collision})." );
		}

		return array(
			'plugin_header_bytes' => $plugin_header_bytes,
			'composer_bytes'      => $composer_bytes,
			'php_files'           => $php_files,
		);
	}

	/**
	 * @return list<string>
	 */
	private static function validate_plugin_headers(
		string $id,
		string $header_bytes,
		string $release_version,
		?string $canonical_update_uri,
		string $core_php_floor,
		string $core_wp_floor
	): array {
		$headers = self::parse_plugin_headers( $header_bytes );
		$errors  = array();

		$plugin_names = $headers['Plugin Name'] ?? array();
		if ( 1 !== count( $plugin_names ) || '' === $plugin_names[0] ) {
			$errors[] = "Extension {$id} plugin main file is missing a single non-empty Plugin Name header.";
		}

		$versions = $headers['Version'] ?? array();
		if ( array( $release_version ) !== $versions ) {
			$reported = $versions[0] ?? '';
			$errors[] = "Extension {$id} plugin Version header '{$reported}' does not match release_version '{$release_version}'.";
		}

		if ( null !== $canonical_update_uri ) {
			$update_uris = $headers['Update URI'] ?? array();
			if ( array( $canonical_update_uri ) !== $update_uris ) {
				$reported = $update_uris[0] ?? '';
				$errors[] = "Extension {$id} plugin Update URI header '{$reported}' does not match canonical_update_uri '{$canonical_update_uri}'.";
			}
		}

		$floor_headers = array(
			'Requires PHP'      => $core_php_floor,
			'Requires at least' => $core_wp_floor,
		);
		foreach ( $floor_headers as $header_name => $core_floor ) {
			$values = $headers[ $header_name ] ?? array();
			if ( 1 !== count( $values ) || '' === $values[0] ) {
				$errors[] = "Extension {$id} plugin main file is missing a single non-empty {$header_name} header.";
				continue;
			}
			array_push( $errors, ...self::check_floor_compatibility( $id, "plugin header {$header_name}", $values[0], $core_floor ) );
		}

		return $errors;
	}

	/**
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

		$errors = array();
		if ( array_key_exists( 'require', $document ) ) {
			if ( ! is_array( $document['require'] ) ) {
				$errors[] = "Extension {$id} composer.json require field must be a JSON object.";
			} elseif ( array_key_exists( 'php', $document['require'] ) ) {
				$php_constraint = $document['require']['php'];
				if ( ! is_string( $php_constraint ) || '' === trim( $php_constraint ) ) {
					$errors[] = "Extension {$id} composer.json require.php must be a non-empty version constraint string.";
				} else {
					try {
						if ( ! self::satisfies_composer_version_constraint( $core_php_floor, $php_constraint ) ) {
							$errors[] = "Extension {$id} composer.json require.php ({$php_constraint}) is not satisfied by Booster Core PHP floor ({$core_php_floor}).";
						}
					} catch ( RuntimeException $exception ) {
						$errors[] = "Extension {$id} composer.json require.php is invalid: {$exception->getMessage()}";
					}
				}
			}
		}

		$extra = $document['extra']['ran-booster-extension'] ?? null;
		if ( ! is_array( $extra ) ) {
			$errors[] = "Extension {$id} shipped composer.json is missing extra.ran-booster-extension metadata.";
			return array(
				'required_apis' => null,
				'errors'        => $errors,
			);
		}

		$identity_fields = array(
			'id'              => $id,
			'plugin-basename' => $plugin_basename,
		);
		foreach ( $identity_fields as $field => $expected_value ) {
			if ( array_key_exists( $field, $extra ) && $expected_value !== $extra[ $field ] ) {
				$errors[] = "Extension {$id} composer.json extra.ran-booster-extension.{$field} does not match '{$expected_value}'.";
			}
		}
		$floor_fields = array(
			'requires-php'       => $core_php_floor,
			'requires-wordpress' => $core_wp_floor,
		);
		foreach ( $floor_fields as $field => $core_floor ) {
			if ( ! array_key_exists( $field, $extra ) ) {
				continue;
			}
			if ( ! is_string( $extra[ $field ] ) ) {
				$errors[] = "Extension {$id} composer.json extra.ran-booster-extension.{$field} must be a version string.";
				continue;
			}
			array_push( $errors, ...self::check_floor_compatibility( $id, "composer.json {$field}", $extra[ $field ], $core_floor ) );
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
			if ( isset( $required_apis[ $constant_name ] ) && $required_apis[ $constant_name ] !== $version ) {
				$errors[] = "Extension {$id} composer.json declares conflicting versions for {$constant_name}.";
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
	 * Analyze shipped PHP files for both whole-archive mismatches and bootstrap-reachable guards.
	 *
	 * Named functions are resolved strictly from PHP files actually loaded by the bootstrap
	 * (main plugin file, transitive static requires/includes, or Composer `autoload.files`
	 * when an executed Composer autoloader file invokes a file-loading loop/helper), never
	 * from unreferenced archive files or map-only `autoload_files.php` reads.
	 *
	 * @param array<string, string> $php_files      Normalized archive path => PHP source bytes.
	 * @param string|null           $composer_bytes Shipped composer.json bytes, if present.
	 * @return array{reachable_apis: array<string, int>, all_apis: array<string, int>, errors: list<string>}
	 */
	private static function analyze_shipped_php_api_guards(
		string $id,
		string $plugin_basename,
		array $php_files,
		?string $composer_bytes = null
	): array {
		$all_apis       = array();
		$reachable_apis = array();
		$errors         = array();

		/** @var array<string, array{path: string, short_name: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, methods: array<string, list<array{id: int|null, text: string}>>}> $classes */
		$classes = array();
		/** @var array<string, list<array{id: int|null, text: string}>> $tokens_by_path */
		$tokens_by_path = array();

		foreach ( $php_files as $path => $source ) {
			$needs_tokens = ( str_contains( $source, 'RAN_BOOSTER_' ) && str_contains( $source, '_API_VERSION' ) )
				|| str_contains( $source, 'class ' )
				|| $path === $plugin_basename;
			if ( ! $needs_tokens ) {
				continue;
			}
			$tokens                  = self::significant_tokens( $source );
			$tokens_by_path[ $path ] = $tokens;
			if ( str_contains( $source, 'RAN_BOOSTER_' ) && str_contains( $source, '_API_VERSION' ) ) {
				$file_checks = self::extract_api_checks_from_tokens( $tokens, self::extract_integer_constants( $tokens ) );
				foreach ( $file_checks['conflicts'] as $conflict ) {
					$errors[] = "Extension {$id} ({$path}): {$conflict}";
				}
				self::merge_api_map( $all_apis, $errors, $id, $path, $file_checks['apis'] );
			}
			foreach ( self::extract_class_definitions( $path, $tokens ) as $fqcn_lower => $class_def ) {
				$classes[ $fqcn_lower ] = $class_def;
			}
		}

		$plugin_dir                     = dirname( $plugin_basename );
		$composer_autoloader_paths      = array(
			$plugin_dir . '/vendor/autoload.php' => true,
			$plugin_dir . '/vendor/composer/autoload_real.php' => true,
		);
		$composer_autoload_files_loaded = false;

		// Seed reachability strictly from the plugin main file, loaded files/functions, and called class methods.
		/** @var array<string, array{path: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, params: array<int, string>, tokens: list<array{id: int|null, text: string}>}> $loaded_functions */
		$loaded_functions = array();
		/** @var list<string> $file_queue */
		$file_queue = isset( $php_files[ $plugin_basename ] ) ? array( $plugin_basename ) : array();
		/** @var list<string> $function_queue */
		$function_queue = array();
		/** @var array<string, non-empty-list<string>> $pending_function_calls */
		$pending_function_calls = array();
		/** @var list<array{0: string, 1: string}> $method_queue */
		$method_queue = array();
		/** @var array<string, bool> $visited_files */
		$visited_files = array();
		/** @var array<string, bool> $visited_functions */
		$visited_functions = array();
		/** @var array<string, bool> $visited_methods */
		$visited_methods = array();

		$process_executable = static function (
			string $source_path,
			array $executable,
			string $namespace_prefix,
			array $imports,
			array $function_imports,
			array $constants,
			?string $self_fqcn = null,
			?string $self_short = null,
			?array $scope_raw_tokens = null,
			bool $is_file_scope = false
		) use (
			$id,
			$plugin_dir,
			$php_files,
			$composer_bytes,
			$composer_autoloader_paths,
			&$composer_autoload_files_loaded,
			&$loaded_functions,
			&$reachable_apis,
			&$errors,
			&$file_queue,
			&$pending_function_calls,
			&$method_queue,
			&$visited_files,
			&$visited_methods
		): void {
			/** @var list<array{id: int|null, text: string}> $executable */
			/** @var array<string, string> $imports */
			/** @var array<string, string> $function_imports */
			/** @var array<string, int> $constants */
			/** @var list<array{id: int|null, text: string}>|null $scope_raw_tokens */
			$checks = self::extract_api_checks_from_tokens( $executable, $constants );
			foreach ( $checks['conflicts'] as $conflict ) {
				$errors[] = "Extension {$id} ({$source_path}): {$conflict}";
			}
			self::merge_api_map( $reachable_apis, $errors, $id, $source_path, $checks['apis'] );

			if (
				! $composer_autoload_files_loaded
				&& isset( $composer_autoloader_paths[ $source_path ] )
				&& self::invokes_composer_autoload_files_loader(
					$scope_raw_tokens ?? $executable,
					$loaded_functions,
					$is_file_scope ? '' : $namespace_prefix,
					$imports,
					$is_file_scope ? array() : $function_imports
				)
			) {
				$composer_autoload_files_loaded = true;
				foreach ( self::extract_composer_autoload_files( $plugin_dir, $php_files, $composer_bytes ) as $autoload_file ) {
					if ( isset( $php_files[ $autoload_file ] ) && ! isset( $visited_files[ $autoload_file ] ) ) {
						$file_queue[] = $autoload_file;
					}
				}
			}

			foreach ( self::extract_called_methods( $executable, $namespace_prefix, $imports, $self_fqcn, $self_short ) as $call ) {
				if ( ! isset( $visited_methods[ $call[0] . '::' . $call[1] ] ) ) {
					$method_queue[] = $call;
				}
			}
			foreach ( self::extract_called_functions( $executable, $namespace_prefix, $imports, $function_imports ) as $candidates ) {
				$pending_function_calls[ implode( '|', $candidates ) ] = $candidates;
			}
			foreach ( self::extract_static_dir_requires( $executable, dirname( $source_path ), $plugin_dir ) as $required_path ) {
				if ( isset( $php_files[ $required_path ] ) && ! isset( $visited_files[ $required_path ] ) ) {
					$file_queue[] = $required_path;
				}
			}
		};

		while ( array() !== $file_queue || array() !== $function_queue || array() !== $method_queue ) {
			while ( array() !== $file_queue ) {
				$current_path = array_shift( $file_queue );
				if ( isset( $visited_files[ $current_path ] ) || ! isset( $php_files[ $current_path ] ) ) {
					continue;
				}
				$visited_files[ $current_path ] = true;

				$tokens = $tokens_by_path[ $current_path ] ?? self::significant_tokens( $php_files[ $current_path ] );
				foreach ( self::extract_function_definitions( $current_path, $tokens ) as $fqfn_lower => $function_def ) {
					$loaded_functions[ $fqfn_lower ] = $function_def;
				}

				$executable = self::extract_executable_tokens( $tokens, true );
				$process_executable(
					$current_path,
					$executable,
					self::extract_namespace( $tokens ),
					self::extract_use_imports( $tokens ),
					self::extract_use_function_imports( $tokens ),
					self::extract_integer_constants( $executable ),
					null,
					null,
					$tokens,
					true
				);
			}

			foreach ( $pending_function_calls as $call_key => $candidates ) {
				foreach ( $candidates as $candidate ) {
					if ( isset( $loaded_functions[ $candidate ] ) ) {
						unset( $pending_function_calls[ $call_key ] );
						if ( ! isset( $visited_functions[ $candidate ] ) ) {
							$function_queue[] = $candidate;
						}
						break;
					}
				}
			}

			if ( array() !== $function_queue ) {
				$fqfn_lower = array_shift( $function_queue );
				if ( isset( $visited_functions[ $fqfn_lower ] ) || ! isset( $loaded_functions[ $fqfn_lower ] ) ) {
					continue;
				}
				$visited_functions[ $fqfn_lower ] = true;

				$function_def = $loaded_functions[ $fqfn_lower ];
				$process_executable(
					$function_def['path'],
					self::extract_executable_tokens( $function_def['tokens'], false ),
					$function_def['namespace'],
					$function_def['imports'],
					$function_def['function_imports'],
					$function_def['constants'],
					null,
					null,
					$function_def['tokens']
				);
				continue;
			}

			if ( array() !== $method_queue ) {
				list( $fqcn_lower, $method_lower ) = array_shift( $method_queue );
				$visit_key                         = $fqcn_lower . '::' . $method_lower;
				if ( isset( $visited_methods[ $visit_key ] ) || ! isset( $classes[ $fqcn_lower ]['methods'][ $method_lower ] ) ) {
					continue;
				}
				$visited_methods[ $visit_key ] = true;

				$class_def    = $classes[ $fqcn_lower ];
				$method_slice = $class_def['methods'][ $method_lower ];
				$process_executable(
					$class_def['path'],
					self::extract_executable_tokens( $method_slice, false ),
					$class_def['namespace'],
					$class_def['imports'],
					$class_def['function_imports'],
					$class_def['constants'],
					$fqcn_lower,
					$class_def['short_name'],
					$method_slice
				);
			}
		}

		return array(
			'reachable_apis' => $reachable_apis,
			'all_apis'       => $all_apis,
			'errors'         => array_values( array_unique( $errors ) ),
		);
	}

	/**
	 * @param array<string, int> $target   Accumulated API map.
	 * @param list<string>       $errors   Accumulated error list.
	 * @param array<string, int> $incoming Newly extracted API map.
	 */
	private static function merge_api_map( array &$target, array &$errors, string $id, string $path, array $incoming ): void {
		foreach ( $incoming as $constant_name => $version ) {
			if ( isset( $target[ $constant_name ] ) && $target[ $constant_name ] !== $version ) {
				$errors[] = "Extension {$id} ({$path}) checks conflicting versions for {$constant_name}: {$target[ $constant_name ]} vs {$version}.";
				continue;
			}
			$target[ $constant_name ] = $version;
		}
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens    Significant tokens.
	 * @param array<string, int>                      $constants Local integer constants.
	 * @return array{apis: array<string, int>, conflicts: list<string>}
	 */
	private static function extract_api_checks_from_tokens( array $tokens, array $constants ): array {
		$apis      = array();
		$conflicts = array();
		$count     = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( self::is_comparison_operator( $tokens[ $i ] ) || T_SPACESHIP === $tokens[ $i ]['id'] ) {
				$lhs       = self::extract_comparison_expression_before( $tokens, $i );
				$rhs       = self::extract_comparison_expression_after( $tokens, $i );
				$operator  = $tokens[ $i ]['text'];
				$is_strict = in_array( $tokens[ $i ]['id'], array( T_IS_IDENTICAL, T_IS_NOT_IDENTICAL ), true );

				if ( T_SPACESHIP !== $tokens[ $i ]['id'] && array() !== $lhs && array() !== $rhs ) {
					$lhs_const = self::match_api_constant_tokens( $lhs );
					$rhs_val   = self::match_version_operand_tokens( $rhs, $constants );
					if ( null !== $lhs_const && null !== $rhs_val ) {
						self::record_comparison_api_check( $apis, $conflicts, $lhs_const, $rhs_val, $operator, $is_strict );
						continue;
					}

					$lhs_val   = self::match_version_operand_tokens( $lhs, $constants );
					$rhs_const = self::match_api_constant_tokens( $rhs );
					if ( null !== $lhs_val && null !== $rhs_const ) {
						self::record_comparison_api_check( $apis, $conflicts, $rhs_const, $lhs_val, $operator, $is_strict );
						continue;
					}
				}

				$lhs_ref = self::find_direct_api_constant_reference_in_tokens( $lhs, $constants );
				$rhs_ref = self::find_direct_api_constant_reference_in_tokens( $rhs, $constants );
				if ( null !== $lhs_ref || null !== $rhs_ref ) {
					$involved    = $lhs_ref ?? $rhs_ref;
					$conflicts[] = "unsupported comparison '{$operator}' involving {$involved}; only direct integer or numeric-string comparisons (with optional (int)/(string) casts) are verifiable.";
				}
				continue;
			}

			if (
				self::is_global_function_token( $tokens[ $i ], 'version_compare' )
				&& ( 0 === $i || ! in_array( $tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION ), true ) )
				&& isset( $tokens[ $i + 1 ] )
				&& '(' === $tokens[ $i + 1 ]['text']
			) {
				$close = self::find_matching_delimiter( $tokens, $i + 1, '(', ')' );
				if ( null === $close ) {
					continue;
				}
				$args = self::split_top_level_arguments( array_slice( $tokens, $i + 2, $close - $i - 2 ) );
				if ( count( $args ) < 2 ) {
					continue;
				}
				$arg0_const = self::match_api_constant_tokens( $args[0] );
				$arg1_val   = self::match_version_operand_tokens( $args[1], $constants );
				if ( null !== $arg0_const && null !== $arg1_val ) {
					self::record_api_check( $apis, $conflicts, $arg0_const['name'], $arg1_val['value'] );
					continue;
				}
				$arg0_val   = self::match_version_operand_tokens( $args[0], $constants );
				$arg1_const = self::match_api_constant_tokens( $args[1] );
				if ( null !== $arg0_val && null !== $arg1_const ) {
					self::record_api_check( $apis, $conflicts, $arg1_const['name'], $arg0_val['value'] );
					continue;
				}

				$arg0_ref = self::find_api_constant_reference_in_tokens( $args[0] );
				$arg1_ref = self::find_api_constant_reference_in_tokens( $args[1] );
				if ( null !== $arg0_ref || null !== $arg1_ref ) {
					$involved    = $arg0_ref ?? $arg1_ref;
					$conflicts[] = "unsupported version_compare() check involving {$involved}; only direct integer or numeric-string comparisons (with optional (int)/(string) casts) are verifiable.";
				}
			}
		}

		return array(
			'apis'      => $apis,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return array<string, int>
	 */
	private static function extract_integer_constants( array $tokens ): array {
		$constants = array();
		$ambiguous = array();
		$count     = count( $tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_CONST !== $tokens[ $i ]['id'] ) {
				continue;
			}
			$cursor = $i + 1;
			if ( isset( $tokens[ $cursor + 1 ] ) && T_STRING === $tokens[ $cursor ]['id'] && T_STRING === $tokens[ $cursor + 1 ]['id'] ) {
				++$cursor;
			}
			if ( ! isset( $tokens[ $cursor + 2 ] ) || T_STRING !== $tokens[ $cursor ]['id'] || '=' !== $tokens[ $cursor + 1 ]['text'] || T_LNUMBER !== $tokens[ $cursor + 2 ]['id'] ) {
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

		return $constants;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return array<string, array{path: string, short_name: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, methods: array<string, list<array{id: int|null, text: string}>>}>
	 */
	private static function extract_class_definitions( string $path, array $tokens ): array {
		$count            = count( $tokens );
		$scope            = self::create_scope_state();
		$namespace_prefix = '';
		$imports          = self::extract_use_imports( $tokens );
		/** @var array<string, string> $function_imports */
		$function_imports = array();
		$classes          = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$id = $tokens[ $i ]['id'];
			if ( self::is_namespace_top_level( $scope ) && T_NAMESPACE === $id ) {
				$namespace_prefix = isset( $tokens[ $i + 1 ] ) && self::is_class_name_token( $tokens[ $i + 1 ] )
					? ltrim( $tokens[ $i + 1 ]['text'], '\\' )
					: '';
				$function_imports = array();
				continue;
			}
			if ( self::is_namespace_top_level( $scope ) && T_USE === $id ) {
				$parsed_use = self::parse_use_function_imports_statement( $tokens, $i );
				if ( null !== $parsed_use ) {
					$function_imports = array_merge( $function_imports, $parsed_use['imports'] );
					$i                = $parsed_use['end_index'];
					continue;
				}
			}
			if ( T_CLASS === $id && ( ! isset( $tokens[ $i - 1 ] ) || ! in_array( $tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_NEW ), true ) ) ) {
				if ( isset( $tokens[ $i + 1 ] ) && T_STRING === $tokens[ $i + 1 ]['id'] ) {
					$short_name  = $tokens[ $i + 1 ]['text'];
					$open_brace  = self::find_next_char( $tokens, $i + 2, '{' );
					$close_brace = null !== $open_brace ? self::find_matching_delimiter( $tokens, $open_brace, '{', '}' ) : null;
					if ( null !== $open_brace && null !== $close_brace ) {
						$body_tokens                    = array_slice( $tokens, $open_brace + 1, $close_brace - $open_brace - 1 );
						$fqcn                           = '' !== $namespace_prefix ? $namespace_prefix . '\\' . $short_name : $short_name;
						$classes[ strtolower( $fqcn ) ] = array(
							'path'             => $path,
							'short_name'       => $short_name,
							'namespace'        => $namespace_prefix,
							'imports'          => $imports,
							'function_imports' => $function_imports,
							'constants'        => self::extract_integer_constants( $body_tokens ),
							'methods'          => self::extract_class_methods( $body_tokens ),
						);
						$i                              = $close_brace;
						continue;
					}
				}
			}
			$popped_brace = self::advance_scope_state( $tokens, $i, $scope );
			if ( 'namespace' === $popped_brace ) {
				$namespace_prefix = '';
				$function_imports = array();
			}
		}

		return $classes;
	}

	/**
	 * Index top-level and namespaced named `function` declarations outside class/trait/interface/enum bodies.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return array<string, array{path: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, params: array<int, string>, tokens: list<array{id: int|null, text: string}>}>
	 */
	private static function extract_function_definitions( string $path, array $tokens ): array {
		$count            = count( $tokens );
		$scope            = self::create_scope_state();
		$namespace_prefix = '';
		$imports          = self::extract_use_imports( $tokens );
		/** @var array<string, string> $function_imports */
		$function_imports = array();
		$file_constants   = self::extract_integer_constants( $tokens );
		$functions        = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$id = $tokens[ $i ]['id'];
			if ( self::is_namespace_top_level( $scope ) && T_NAMESPACE === $id ) {
				$namespace_prefix = isset( $tokens[ $i + 1 ] ) && self::is_class_name_token( $tokens[ $i + 1 ] )
					? ltrim( $tokens[ $i + 1 ]['text'], '\\' )
					: '';
				$function_imports = array();
				continue;
			}
			if ( self::is_namespace_top_level( $scope ) && T_USE === $id ) {
				$parsed_use = self::parse_use_function_imports_statement( $tokens, $i );
				if ( null !== $parsed_use ) {
					$function_imports = array_merge( $function_imports, $parsed_use['imports'] );
					$i                = $parsed_use['end_index'];
					continue;
				}
			}
			if ( in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true )
				&& ( ! isset( $tokens[ $i - 1 ] ) || ! in_array( $tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_NEW ), true ) )
			) {
				$open  = self::find_next_char( $tokens, $i + 1, '{' );
				$close = null !== $open ? self::find_matching_delimiter( $tokens, $open, '{', '}' ) : null;
				if ( null !== $close ) {
					$i = $close;
					continue;
				}
			}
			if ( T_FUNCTION === $id && ( ! isset( $tokens[ $i - 1 ] ) || T_USE !== $tokens[ $i - 1 ]['id'] ) ) {
				$name_index = $i + 1;
				if ( isset( $tokens[ $name_index ] ) && '&' === $tokens[ $name_index ]['text'] ) {
					++$name_index;
				}
				if (
					isset( $tokens[ $name_index ], $tokens[ $name_index + 1 ] )
					&& T_STRING === $tokens[ $name_index ]['id']
					&& '(' === $tokens[ $name_index + 1 ]['text']
				) {
					$short_name = $tokens[ $name_index ]['text'];
					$open_paren = $name_index + 1;
					$end_paren  = self::find_matching_delimiter( $tokens, $open_paren, '(', ')' );
					$open_brace = null !== $end_paren ? self::find_next_char( $tokens, $end_paren + 1, '{' ) : null;
					$close      = null !== $open_brace ? self::find_matching_delimiter( $tokens, $open_brace, '{', '}' ) : null;
					if ( null !== $end_paren && null !== $open_brace && null !== $close ) {
						$fqfn                             = '' !== $namespace_prefix ? $namespace_prefix . '\\' . $short_name : $short_name;
						$functions[ strtolower( $fqfn ) ] = array(
							'path'             => $path,
							'namespace'        => $namespace_prefix,
							'imports'          => $imports,
							'function_imports' => $function_imports,
							'constants'        => $file_constants,
							'params'           => self::extract_parameter_names( array_slice( $tokens, $open_paren + 1, $end_paren - $open_paren - 1 ) ),
							'tokens'           => array_slice( $tokens, $open_brace + 1, $close - $open_brace - 1 ),
						);
						$i                                = $close;
						continue;
					}
				}
			}
			$popped_brace = self::advance_scope_state( $tokens, $i, $scope );
			if ( 'namespace' === $popped_brace ) {
				$namespace_prefix = '';
				$function_imports = array();
			}
		}

		return $functions;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $body_tokens Tokens inside a class body.
	 * @return array<string, list<array{id: int|null, text: string}>>
	 */
	private static function extract_class_methods( array $body_tokens ): array {
		$methods = array();
		$count   = count( $body_tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_FUNCTION !== $body_tokens[ $i ]['id'] ) {
				continue;
			}
			$name_index = $i + 1;
			if ( isset( $body_tokens[ $name_index ] ) && '&' === $body_tokens[ $name_index ]['text'] ) {
				++$name_index;
			}
			if ( ! isset( $body_tokens[ $name_index ] ) || T_STRING !== $body_tokens[ $name_index ]['id'] ) {
				continue;
			}
			$method_name = strtolower( $body_tokens[ $name_index ]['text'] );
			$cursor      = $name_index + 1;
			while ( $cursor < $count && '{' !== $body_tokens[ $cursor ]['text'] && ';' !== $body_tokens[ $cursor ]['text'] ) {
				++$cursor;
			}
			if ( $cursor >= $count || '{' !== $body_tokens[ $cursor ]['text'] ) {
				$i = $cursor;
				continue;
			}
			$close = self::find_matching_delimiter( $body_tokens, $cursor, '{', '}' );
			if ( null === $close ) {
				break;
			}
			$methods[ $method_name ] = array_slice( $body_tokens, $cursor + 1, $close - $cursor - 1 );
			$i                       = $close;
		}

		return $methods;
	}

	/**
	 * Extract executable tokens while excluding declarations, dead branches, short-circuited
	 * expressions, statements after unconditional `return`/`throw`/`exit`, generator closures,
	 * and unregistered closures/arrow functions.
	 *
	 * Anonymous `function (...) { ... }` and `fn(...) => ...` bodies are retained ONLY when
	 * non-generator and passed directly as a WordPress hook callback (`add_action`/`add_filter`)
	 * or immediately invoked (`(function(){...})()` / `(fn()=>...)()`).
	 *
	 * @param list<array{id: int|null, text: string}> $tokens            Significant tokens.
	 * @param bool                                    $skip_declarations Skip class/interface/trait/enum declarations.
	 * @return list<array{id: int|null, text: string}>
	 */
	private static function extract_executable_tokens( array $tokens, bool $skip_declarations ): array {
		$executable = array();
		$scope      = self::create_scope_state();
		$count      = count( $tokens );
		$separator  = array(
			'id'   => null,
			'text' => ';',
		);

		for ( $i = 0; $i < $count; $i++ ) {
			$false_branch_end = self::skip_constant_false_conditional_branch( $tokens, $i, $scope );
			if ( null !== $false_branch_end ) {
				$executable[] = $separator;
				$i            = $false_branch_end;
				continue;
			}

			$short_circuit_end = self::skip_short_circuited_rhs( $tokens, $i );
			if ( null !== $short_circuit_end ) {
				$i = $short_circuit_end;
				continue;
			}

			$id = $tokens[ $i ]['id'];
			if (
				self::is_unconditional_scope( $scope )
				&& in_array( $id, array( T_RETURN, T_THROW, T_EXIT ), true )
				&& self::is_standalone_statement_start( $tokens, $i )
			) {
				$stmt_end     = self::find_simple_statement_end( $tokens, $i + 1 );
				$executable[] = $tokens[ $i ];
				if ( $stmt_end >= $i + 1 ) {
					array_push(
						$executable,
						...self::extract_executable_tokens( array_slice( $tokens, $i + 1, $stmt_end - $i ), false )
					);
				}
				$executable[] = $separator;
				break;
			}

			// Retain non-generator closure callbacks passed directly to add_action() / add_filter().
			if ( self::is_hook_registration_call( $tokens, $i ) ) {
				$close = self::find_matching_delimiter( $tokens, $i + 1, '(', ')' );
				if ( null !== $close ) {
					$args         = self::split_top_level_arguments( array_slice( $tokens, $i + 2, $close - $i - 2 ) );
					$closure_body = isset( $args[1] ) ? self::extract_closure_body_tokens( $args[1] ) : null;
					if ( null !== $closure_body ) {
						foreach ( $args as $arg_idx => $arg_tokens ) {
							if ( 1 === $arg_idx ) {
								continue;
							}
							$executable[] = $separator;
							array_push( $executable, ...self::extract_executable_tokens( $arg_tokens, false ) );
						}
						if ( ! self::scope_contains_yield( $closure_body ) ) {
							$executable[] = $separator;
							array_push( $executable, ...self::extract_executable_tokens( $closure_body, false ) );
							$executable[] = $separator;
						}
					} else {
						$executable[] = $tokens[ $i ];
						$executable[] = $tokens[ $i + 1 ];
						foreach ( $args as $arg_idx => $arg_tokens ) {
							if ( $arg_idx > 0 ) {
								$executable[] = array(
									'id'   => null,
									'text' => ',',
								);
							}
							array_push( $executable, ...self::extract_executable_tokens( $arg_tokens, false ) );
						}
						$executable[] = $tokens[ $close ];
					}
					$i = $close;
					continue;
				}
			}

			// Retain non-generator immediately invoked closures/arrow functions: `(function(){...})()` / `(fn()=>...)()`.
			if ( '(' === $tokens[ $i ]['text'] && self::is_grouping_open_paren( $tokens, $i ) ) {
				$close = self::find_matching_delimiter( $tokens, $i, '(', ')' );
				if ( null !== $close && isset( $tokens[ $close + 1 ] ) && '(' === $tokens[ $close + 1 ]['text'] && ! self::is_first_class_callable_parens( $tokens, $close + 1 ) ) {
					$closure_body = self::extract_closure_body_tokens( array_slice( $tokens, $i + 1, $close - $i - 1 ) );
					$call_close   = null !== $closure_body ? self::find_matching_delimiter( $tokens, $close + 1, '(', ')' ) : null;
					if ( null !== $closure_body && null !== $call_close ) {
						$executable[] = $separator;
						if ( ! self::scope_contains_yield( $closure_body ) ) {
							array_push( $executable, ...self::extract_executable_tokens( $closure_body, false ) );
							$executable[] = $separator;
						}
						array_push( $executable, ...self::extract_executable_tokens( array_slice( $tokens, $close + 2, $call_close - $close - 2 ), false ) );
						$executable[] = $separator;
						$i            = $call_close;
						continue;
					}
				}
			}

			$skip_end = self::skip_non_executed_declaration_end( $tokens, $i, $skip_declarations );
			if ( null !== $skip_end ) {
				$i = $skip_end;
				continue;
			}

			self::advance_scope_state( $tokens, $i, $scope );
			$executable[] = $tokens[ $i ];
		}

		return $executable;
	}

	/**
	 * Extract invoked or WordPress hook-registered named functions from an executable token slice.
	 *
	 * First-class callable expressions (`foo(...)`) are excluded unless passed directly as an
	 * `add_action()` / `add_filter()` callback or immediately invoked (`(foo(...))()` / `foo(...)()`).
	 *
	 * @param list<array{id: int|null, text: string}> $tokens           Executable tokens.
	 * @param array<string, string>                   $imports          Class/namespace use-import map.
	 * @param array<string, string>                   $function_imports Function use-import map.
	 * @return list<non-empty-list<string>> Ordered lowercased FQFN candidate lists.
	 */
	private static function extract_called_functions(
		array $tokens,
		string $namespace_prefix,
		array $imports,
		array $function_imports
	): array {
		$calls             = array();
		$count             = count( $tokens );
		$record_candidates = static function ( array $candidates ) use ( &$calls ): void {
			/** @var non-empty-list<string> $candidates */
			$calls[ implode( '|', $candidates ) ] = $candidates;
		};
		$record_single     = static function ( string $fqfn ) use ( $record_candidates ): void {
			$normalized = strtolower( ltrim( $fqfn, '\\' ) );
			if ( '' !== $normalized && ! str_contains( $normalized, '::' ) ) {
				$record_candidates( array( $normalized ) );
			}
		};

		for ( $i = 0; $i < $count; $i++ ) {
			// Detect string, `__NAMESPACE__ . '\\fn'`, and first-class callable callbacks registered via add_action/add_filter.
			if ( self::is_hook_registration_call( $tokens, $i ) ) {
				$close = self::find_matching_delimiter( $tokens, $i + 1, '(', ')' );
				if ( null !== $close ) {
					$args = self::split_top_level_arguments( array_slice( $tokens, $i + 2, $close - $i - 2 ) );
					if ( isset( $args[1] ) ) {
						$cb = self::unwrap_parenthesized_tokens( $args[1] );
						if ( 1 === count( $cb ) && T_CONSTANT_ENCAPSED_STRING === $cb[0]['id'] ) {
							$callable_name = self::unquote_php_callable_string( $cb[0]['text'] );
							if ( null !== $callable_name ) {
								$record_single( $callable_name );
							}
						} elseif (
							3 === count( $cb )
							&& T_NS_C === $cb[0]['id']
							&& '.' === $cb[1]['text']
							&& T_CONSTANT_ENCAPSED_STRING === $cb[2]['id']
						) {
							$suffix = self::unquote_php_callable_string( $cb[2]['text'] );
							if ( null !== $suffix ) {
								$record_single( $namespace_prefix . $suffix );
							}
						} elseif (
							4 === count( $cb )
							&& in_array( $cb[0]['id'], array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE ), true )
							&& self::is_first_class_callable_parens( $cb, 1 )
						) {
							$candidates = self::resolve_function_call_candidates( $cb[0], $namespace_prefix, $imports, $function_imports );
							if ( null !== $candidates ) {
								$record_candidates( $candidates );
							}
						}
					}
				}
			}

			$tok = $tokens[ $i ];
			if (
				! in_array( $tok['id'], array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE ), true )
				|| ! isset( $tokens[ $i + 1 ] )
				|| '(' !== $tokens[ $i + 1 ]['text']
			) {
				continue;
			}
			if ( $i > 0 && in_array( $tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_NEW, T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_EXTENDS, T_IMPLEMENTS, T_USE, T_CONST ), true ) ) {
				continue;
			}
			if ( $i >= 2 && '&' === $tokens[ $i - 1 ]['text'] && T_FUNCTION === $tokens[ $i - 2 ]['id'] ) {
				continue;
			}
			if (
				self::is_first_class_callable_parens( $tokens, $i + 1 )
				&& ! self::is_immediately_invoked_first_class_callable( $tokens, $i, $i + 1 )
			) {
				continue;
			}

			$candidates = self::resolve_function_call_candidates( $tok, $namespace_prefix, $imports, $function_imports );
			if ( null !== $candidates ) {
				$record_candidates( $candidates );
			}
		}

		return array_values( $calls );
	}

	/**
	 * Resolve a function-name token into ordered lowercased FQFN lookup candidates.
	 *
	 * @param array{id: int|null, text: string} $token            Function-name token.
	 * @param array<string, string>             $imports          Class/namespace use-import map.
	 * @param array<string, string>             $function_imports Function use-import map.
	 * @return non-empty-list<string>|null
	 */
	private static function resolve_function_call_candidates(
		array $token,
		string $namespace_prefix,
		array $imports,
		array $function_imports
	): ?array {
		$raw = $token['text'];
		if ( T_NAME_FULLY_QUALIFIED === $token['id'] ) {
			$normalized = strtolower( ltrim( $raw, '\\' ) );
			return '' !== $normalized ? array( $normalized ) : null;
		}
		if ( T_NAME_RELATIVE === $token['id'] ) {
			$relative   = substr( $raw, strlen( 'namespace\\' ) );
			$fqfn       = '' !== $namespace_prefix ? $namespace_prefix . '\\' . $relative : $relative;
			$normalized = strtolower( ltrim( $fqfn, '\\' ) );
			return '' !== $normalized ? array( $normalized ) : null;
		}
		if ( T_NAME_QUALIFIED === $token['id'] ) {
			$first      = substr( $raw, 0, (int) strpos( $raw, '\\' ) );
			$rest       = substr( $raw, (int) strpos( $raw, '\\' ) );
			$fqfn       = isset( $imports[ $first ] )
				? $imports[ $first ] . $rest
				: ( '' !== $namespace_prefix ? $namespace_prefix . '\\' . $raw : $raw );
			$normalized = strtolower( ltrim( $fqfn, '\\' ) );
			return '' !== $normalized ? array( $normalized ) : null;
		}
		if ( T_STRING !== $token['id'] ) {
			return null;
		}

		$lower = strtolower( $raw );
		if ( '' === $lower ) {
			return null;
		}
		if ( isset( $function_imports[ $lower ] ) ) {
			return array( $function_imports[ $lower ] );
		}
		if ( '' !== $namespace_prefix ) {
			return array( strtolower( $namespace_prefix . '\\' . $raw ), $lower );
		}

		return array( $lower );
	}

	/**
	 * Extract invoked or hook-registered class methods from a token slice (top-level or intra-class).
	 *
	 * First-class callable expressions (`Cls::bar(...)`, `$obj->bar(...)`) are excluded unless
	 * passed directly as an `add_action()` / `add_filter()` callback or immediately invoked.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens  Significant tokens.
	 * @param array<string, string>                   $imports Use-import alias map.
	 * @return list<array{0: string, 1: string}> Pairs of `[lowercased_fqcn, lowercased_method]`.
	 */
	private static function extract_called_methods(
		array $tokens,
		string $namespace_prefix,
		array $imports,
		?string $self_fqcn = null,
		?string $self_short = null
	): array {
		$calls         = array();
		$instance_vars = null !== $self_fqcn ? array( '$this' => $self_fqcn ) : array();
		$count         = count( $tokens );
		$record        = static function ( string $fqcn, string $method ) use ( &$calls ): void {
			$calls[ $fqcn . '::' . $method ] = array( $fqcn, $method );
		};

		for ( $i = 0; $i < $count; $i++ ) {
			$tok = $tokens[ $i ];

			// Detect first-class callable method callbacks passed directly to add_action/add_filter.
			if ( self::is_hook_registration_call( $tokens, $i ) ) {
				$close = self::find_matching_delimiter( $tokens, $i + 1, '(', ')' );
				if ( null !== $close ) {
					$args = self::split_top_level_arguments( array_slice( $tokens, $i + 2, $close - $i - 2 ) );
					if ( isset( $args[1] ) ) {
						$cb       = self::unwrap_parenthesized_tokens( $args[1] );
						$cb_count = count( $cb );
						if (
							6 === $cb_count
							&& self::is_class_reference_token( $cb[0] )
							&& T_DOUBLE_COLON === $cb[1]['id']
							&& T_STRING === $cb[2]['id']
							&& self::is_first_class_callable_parens( $cb, 3 )
						) {
							$fqcn = self::resolve_class_fqcn( $cb[0]['text'], $namespace_prefix, $imports, $self_fqcn, $self_short );
							if ( null !== $fqcn ) {
								$record( $fqcn, strtolower( $cb[2]['text'] ) );
							}
						} elseif (
							6 === $cb_count
							&& T_VARIABLE === $cb[0]['id']
							&& isset( $instance_vars[ $cb[0]['text'] ] )
							&& in_array( $cb[1]['id'], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true )
							&& T_STRING === $cb[2]['id']
							&& self::is_first_class_callable_parens( $cb, 3 )
						) {
							$record( $instance_vars[ $cb[0]['text'] ], strtolower( $cb[2]['text'] ) );
						} elseif (
							$cb_count >= 7
							&& in_array( $cb[ $cb_count - 5 ]['id'], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true )
							&& T_STRING === $cb[ $cb_count - 4 ]['id']
							&& self::is_first_class_callable_parens( $cb, $cb_count - 3 )
						) {
							$receiver = self::unwrap_parenthesized_tokens( array_slice( $cb, 0, $cb_count - 5 ) );
							if (
								count( $receiver ) >= 2
								&& T_NEW === $receiver[0]['id']
								&& self::is_class_reference_token( $receiver[1] )
							) {
								$receiver_valid = 2 === count( $receiver )
									|| ( '(' === $receiver[2]['text'] && self::find_matching_delimiter( $receiver, 2, '(', ')' ) === count( $receiver ) - 1 );
								if ( $receiver_valid ) {
									$fqcn = self::resolve_class_fqcn( $receiver[1]['text'], $namespace_prefix, $imports, $self_fqcn, $self_short );
									if ( null !== $fqcn ) {
										$record( $fqcn, strtolower( $cb[ $cb_count - 4 ]['text'] ) );
									}
								}
							}
						}
					}
				}
			}

			// Track object instantiations assigned to local variables.
			if (
				T_VARIABLE === $tok['id']
				&& isset( $tokens[ $i + 3 ] )
				&& '=' === $tokens[ $i + 1 ]['text']
				&& T_NEW === $tokens[ $i + 2 ]['id']
				&& self::is_class_reference_token( $tokens[ $i + 3 ] )
			) {
				$fqcn = self::resolve_class_fqcn( $tokens[ $i + 3 ]['text'], $namespace_prefix, $imports, $self_fqcn, $self_short );
				if ( null !== $fqcn ) {
					$instance_vars[ $tok['text'] ] = $fqcn;
					$record( $fqcn, '__construct' );
				}
			}

			// Detect direct instantiations and optional chained method calls.
			if ( T_NEW === $tok['id'] && isset( $tokens[ $i + 1 ] ) && self::is_class_reference_token( $tokens[ $i + 1 ] ) ) {
				$fqcn = self::resolve_class_fqcn( $tokens[ $i + 1 ]['text'], $namespace_prefix, $imports, $self_fqcn, $self_short );
				if ( null !== $fqcn ) {
					$record( $fqcn, '__construct' );
					$expr_start = $i;
					$cursor     = $i + 2;
					if ( isset( $tokens[ $cursor ] ) && '(' === $tokens[ $cursor ]['text'] ) {
						$close_paren = self::find_matching_delimiter( $tokens, $cursor, '(', ')' );
						if ( null !== $close_paren ) {
							$cursor = $close_paren + 1;
						}
					}
					while ( isset( $tokens[ $cursor ] ) && ')' === $tokens[ $cursor ]['text'] ) {
						$matched_open = self::find_matching_open_delimiter( $tokens, $cursor, '(', ')' );
						if ( null === $matched_open || $matched_open >= $expr_start ) {
							break;
						}
						$expr_start = $matched_open;
						++$cursor;
					}
					if (
						isset( $tokens[ $cursor + 2 ] )
						&& in_array( $tokens[ $cursor ]['id'], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true )
						&& T_STRING === $tokens[ $cursor + 1 ]['id']
						&& '(' === $tokens[ $cursor + 2 ]['text']
						&& (
							! self::is_first_class_callable_parens( $tokens, $cursor + 2 )
							|| self::is_immediately_invoked_first_class_callable( $tokens, $expr_start, $cursor + 2 )
						)
					) {
						$record( $fqcn, strtolower( $tokens[ $cursor + 1 ]['text'] ) );
					}
				}
			}

			// Detect static calls and class-name callable arrays.
			if ( self::is_class_reference_token( $tok ) && isset( $tokens[ $i + 3 ] ) && T_DOUBLE_COLON === $tokens[ $i + 1 ]['id'] ) {
				$fqcn = self::resolve_class_fqcn( $tok['text'], $namespace_prefix, $imports, $self_fqcn, $self_short );
				if ( null !== $fqcn ) {
					if (
						T_STRING === $tokens[ $i + 2 ]['id']
						&& '(' === $tokens[ $i + 3 ]['text']
						&& (
							! self::is_first_class_callable_parens( $tokens, $i + 3 )
							|| self::is_immediately_invoked_first_class_callable( $tokens, $i, $i + 3 )
						)
					) {
						$record( $fqcn, strtolower( $tokens[ $i + 2 ]['text'] ) );
					} elseif (
						T_CLASS === $tokens[ $i + 2 ]['id']
						&& isset( $tokens[ $i + 4 ] )
						&& ',' === $tokens[ $i + 3 ]['text']
						&& T_CONSTANT_ENCAPSED_STRING === $tokens[ $i + 4 ]['id']
					) {
						$method = self::unquote_php_string( $tokens[ $i + 4 ]['text'] );
						if ( null !== $method && '' !== $method ) {
							$record( $fqcn, strtolower( $method ) );
						}
					}
				}
			}

			// Detect magic class-constant callable pairs inside a class method.
			if (
				null !== $self_fqcn
				&& T_CLASS_C === $tok['id']
				&& isset( $tokens[ $i + 2 ] )
				&& ',' === $tokens[ $i + 1 ]['text']
				&& T_CONSTANT_ENCAPSED_STRING === $tokens[ $i + 2 ]['id']
			) {
				$method = self::unquote_php_string( $tokens[ $i + 2 ]['text'] );
				if ( null !== $method && '' !== $method ) {
					$record( $self_fqcn, strtolower( $method ) );
				}
			}

			// Detect instance method calls and instance callable pairs for tracked variables.
			if ( T_VARIABLE === $tok['id'] && isset( $instance_vars[ $tok['text'] ], $tokens[ $i + 2 ] ) ) {
				$target_fqcn = $instance_vars[ $tok['text'] ];
				if (
					in_array( $tokens[ $i + 1 ]['id'], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true )
					&& T_STRING === $tokens[ $i + 2 ]['id']
					&& isset( $tokens[ $i + 3 ] )
					&& '(' === $tokens[ $i + 3 ]['text']
					&& (
						! self::is_first_class_callable_parens( $tokens, $i + 3 )
						|| self::is_immediately_invoked_first_class_callable( $tokens, $i, $i + 3 )
					)
				) {
					$record( $target_fqcn, strtolower( $tokens[ $i + 2 ]['text'] ) );
				} elseif ( ',' === $tokens[ $i + 1 ]['text'] && T_CONSTANT_ENCAPSED_STRING === $tokens[ $i + 2 ]['id'] ) {
					$method = self::unquote_php_string( $tokens[ $i + 2 ]['text'] );
					if ( null !== $method && '' !== $method ) {
						$record( $target_fqcn, strtolower( $method ) );
					}
				}
			}
		}

		return array_values( $calls );
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens     Top-level or executable tokens.
	 * @param string                                  $base_dir   Archive directory containing the file.
	 * @param string                                  $plugin_dir Archive root plugin directory.
	 * @return list<string>
	 */
	private static function extract_static_dir_requires( array $tokens, string $base_dir, string $plugin_dir ): array {
		$paths = array();
		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( ! in_array( $tokens[ $i ]['id'], array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
				continue;
			}
			$cursor = $i + 1;
			if ( isset( $tokens[ $cursor ] ) && '(' === $tokens[ $cursor ]['text'] ) {
				++$cursor;
			}
			$root = null;
			if ( isset( $tokens[ $cursor ] ) && T_DIR === $tokens[ $cursor ]['id'] ) {
				$root = $base_dir;
				++$cursor;
			} elseif (
				isset( $tokens[ $cursor + 3 ] )
				&& self::is_global_function_token( $tokens[ $cursor ], 'dirname' )
				&& '(' === $tokens[ $cursor + 1 ]['text']
				&& T_FILE === $tokens[ $cursor + 2 ]['id']
				&& ')' === $tokens[ $cursor + 3 ]['text']
			) {
				$root    = $base_dir;
				$cursor += 4;
			}
			if ( null === $root ) {
				continue;
			}

			$relative = '';
			while ( isset( $tokens[ $cursor + 1 ] ) && '.' === $tokens[ $cursor ]['text'] && T_CONSTANT_ENCAPSED_STRING === $tokens[ $cursor + 1 ]['id'] ) {
				$piece = self::unquote_php_string( $tokens[ $cursor + 1 ]['text'] );
				if ( null === $piece ) {
					$relative = '';
					break;
				}
				$relative .= $piece;
				$cursor   += 2;
			}
			if ( '' !== $relative && str_starts_with( $relative, '/' ) ) {
				$resolved = self::resolve_archive_path( $root, $relative, $plugin_dir );
				if ( null !== $resolved ) {
					$paths[] = $resolved;
				}
			}
		}

		return $paths;
	}

	/**
	 * Extract PHP file paths registered via Composer `autoload.files` or `vendor/composer/autoload_files.php`.
	 *
	 * @param array<string, string> $php_files      Normalized archive path => PHP source bytes.
	 * @param string|null           $composer_bytes Shipped composer.json bytes, if present.
	 * @return list<string>
	 */
	private static function extract_composer_autoload_files( string $plugin_dir, array $php_files, ?string $composer_bytes ): array {
		$paths               = array();
		$autoload_files_path = $plugin_dir . '/vendor/composer/autoload_files.php';
		if ( isset( $php_files[ $autoload_files_path ] ) ) {
			$tokens = self::significant_tokens( $php_files[ $autoload_files_path ] );
			$count  = count( $tokens );
			$roots  = array(
				'$baseDir'   => $plugin_dir,
				'$vendorDir' => $plugin_dir . '/vendor',
			);
			for ( $i = 0; $i < $count; $i++ ) {
				$root = null;
				if ( T_VARIABLE === $tokens[ $i ]['id'] && isset( $roots[ $tokens[ $i ]['text'] ] ) ) {
					$root = $roots[ $tokens[ $i ]['text'] ];
				} elseif ( T_DIR === $tokens[ $i ]['id'] ) {
					$root = $plugin_dir . '/vendor/composer';
				}
				if ( null === $root ) {
					continue;
				}
				$cursor   = $i + 1;
				$relative = '';
				while ( isset( $tokens[ $cursor + 1 ] ) && '.' === $tokens[ $cursor ]['text'] && T_CONSTANT_ENCAPSED_STRING === $tokens[ $cursor + 1 ]['id'] ) {
					$piece = self::unquote_php_string( $tokens[ $cursor + 1 ]['text'] );
					if ( null === $piece ) {
						$relative = '';
						break;
					}
					$relative .= $piece;
					$cursor   += 2;
				}
				if ( '' !== $relative && str_starts_with( $relative, '/' ) ) {
					$resolved = self::resolve_archive_path( $root, $relative, $plugin_dir );
					if ( null !== $resolved ) {
						$paths[ $resolved ] = $resolved;
					}
				}
			}
		}

		if ( null !== $composer_bytes ) {
			try {
				$decoded = json_decode( $composer_bytes, true, 512, JSON_THROW_ON_ERROR );
			} catch ( JsonException ) {
				$decoded = null;
			}
			if ( is_array( $decoded ) && isset( $decoded['autoload']['files'] ) && is_array( $decoded['autoload']['files'] ) ) {
				foreach ( $decoded['autoload']['files'] as $relative ) {
					if ( ! is_string( $relative ) || '' === trim( $relative ) ) {
						continue;
					}
					$resolved = self::resolve_archive_path( $plugin_dir, '/' . ltrim( $relative, '/' ), $plugin_dir );
					if ( null !== $resolved ) {
						$paths[ $resolved ] = $resolved;
					}
				}
			}
		}

		return array_values( $paths );
	}

	/**
	 * Return true when an executed scope in `vendor/autoload.php` or `vendor/composer/autoload_real.php`
	 * runs a `foreach` file-loading loop over an active Composer `autoload.files` source and passes
	 * the loop's file value variable to `require`/`include`, a bound requiring closure, or a loaded
	 * `composerRequire*` function.
	 *
	 * @param list<array{id: int|null, text: string}>                                                                                                                                                              $scope_raw_tokens                Raw tokens of the active scope (retaining closure bodies).
	 * @param array<string, array{path: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, params: array<int, string>, tokens: list<array{id: int|null, text: string}>}> $loaded_functions                Currently loaded named functions.
	 * @param array<string, string>                                                                                                                                                                                $imports                         Class/namespace use-import map.
	 * @param array<string, string>                                                                                                                                                                                $function_imports                Function use-import map.
	 * @param array<string, bool>                                                                                                                                                                                  $initial_composer_map_vars       Captured/passed Composer file-map variable bindings.
	 * @param array<string, list<int>>                                                                                                                                                                             $initial_callable_require_params Captured/passed requiring closure parameter bindings.
	 */
	private static function invokes_composer_autoload_files_loader(
		array $scope_raw_tokens,
		array $loaded_functions,
		string $namespace_prefix,
		array $imports,
		array $function_imports,
		array $initial_composer_map_vars = array(),
		array $initial_callable_require_params = array()
	): bool {
		/** @var array<string, bool> $composer_map_vars */
		$composer_map_vars = $initial_composer_map_vars;
		/** @var array<string, list<int>> $callable_require_params */
		$callable_require_params = $initial_callable_require_params;
		$scope                   = self::create_scope_state();
		$effective_namespace     = $namespace_prefix;
		$effective_fn_imports    = $function_imports;
		$count                   = count( $scope_raw_tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$false_branch_end = self::skip_constant_false_conditional_branch( $scope_raw_tokens, $i, $scope );
			if ( null !== $false_branch_end ) {
				$i = $false_branch_end;
				continue;
			}

			$short_circuit_end = self::skip_short_circuited_rhs( $scope_raw_tokens, $i );
			if ( null !== $short_circuit_end ) {
				$i = $short_circuit_end;
				continue;
			}

			$is_unconditional = self::is_unconditional_scope( $scope );
			$iife             = $is_unconditional
				? self::extract_immediately_invoked_closure( $scope_raw_tokens, $i, $effective_namespace, $effective_fn_imports )
				: null;
			if ( null !== $iife ) {
				/** @var array<string, bool> $child_map_vars */
				$child_map_vars = $iife['is_arrow'] ? $composer_map_vars : array();
				/** @var array<string, list<int>> $child_callable_params */
				$child_callable_params = $iife['is_arrow'] ? $callable_require_params : array();
				if ( ! $iife['is_arrow'] ) {
					foreach ( $iife['use_vars'] as $use_var ) {
						if ( ! empty( $composer_map_vars[ $use_var ] ) ) {
							$child_map_vars[ $use_var ] = true;
						}
						if ( ! empty( $callable_require_params[ $use_var ] ) ) {
							$child_callable_params[ $use_var ] = $callable_require_params[ $use_var ];
						}
					}
				}
				foreach ( $iife['params'] as $param_idx => $param_name ) {
					if ( isset( $iife['call_args'][ $param_idx ] ) ) {
						$arg_tokens                           = $iife['call_args'][ $param_idx ];
						$child_map_vars[ $param_name ]        = self::rhs_is_composer_files_source( $arg_tokens, $composer_map_vars );
						$arg_var                              = self::extract_single_variable_name( $arg_tokens );
						$child_callable_params[ $param_name ] = null !== $arg_var
							? ( $callable_require_params[ $arg_var ] ?? array() )
							: self::extract_callable_required_param_indices( $arg_tokens );
					} else {
						$child_map_vars[ $param_name ]        = false;
						$child_callable_params[ $param_name ] = array();
					}
				}

				if (
					self::invokes_composer_autoload_files_loader(
						$iife['body'],
						$loaded_functions,
						$effective_namespace,
						$imports,
						$effective_fn_imports,
						$child_map_vars,
						$child_callable_params
					)
				) {
					return true;
				}

				$i = $iife['end_index'];
				continue;
			}

			$skip_end = self::skip_non_executed_declaration_end( $scope_raw_tokens, $i );
			if ( null !== $skip_end ) {
				$i = $skip_end;
				continue;
			}

			$id = $scope_raw_tokens[ $i ]['id'];
			if (
				$is_unconditional
				&& in_array( $id, array( T_RETURN, T_THROW, T_EXIT ), true )
				&& self::is_standalone_statement_start( $scope_raw_tokens, $i )
			) {
				break;
			}

			if ( self::is_namespace_top_level( $scope ) && T_NAMESPACE === $id ) {
				$effective_namespace  = isset( $scope_raw_tokens[ $i + 1 ] ) && self::is_class_name_token( $scope_raw_tokens[ $i + 1 ] )
					? ltrim( $scope_raw_tokens[ $i + 1 ]['text'], '\\' )
					: '';
				$effective_fn_imports = array();
				continue;
			}

			if ( self::is_namespace_top_level( $scope ) && T_USE === $id ) {
				$parsed_use = self::parse_use_function_imports_statement( $scope_raw_tokens, $i );
				if ( null !== $parsed_use ) {
					$effective_fn_imports = array_merge( $effective_fn_imports, $parsed_use['imports'] );
					$i                    = $parsed_use['end_index'];
					continue;
				}
			}

			$popped_brace = self::advance_scope_state( $scope_raw_tokens, $i, $scope );
			if ( 'namespace' === $popped_brace ) {
				$effective_namespace  = '';
				$effective_fn_imports = array();
				continue;
			}

			if ( T_UNSET === $id && isset( $scope_raw_tokens[ $i + 1 ] ) && '(' === $scope_raw_tokens[ $i + 1 ]['text'] ) {
				$unset_close = self::find_matching_delimiter( $scope_raw_tokens, $i + 1, '(', ')' );
				if ( null !== $unset_close ) {
					foreach ( self::split_top_level_arguments( array_slice( $scope_raw_tokens, $i + 2, $unset_close - $i - 2 ) ) as $arg_tokens ) {
						$unset_var = self::extract_single_variable_name( $arg_tokens );
						if ( null !== $unset_var ) {
							$composer_map_vars[ $unset_var ]       = false;
							$callable_require_params[ $unset_var ] = array();
						}
					}
					$i = $unset_close;
				}
				continue;
			}

			if (
				T_VARIABLE === $id
				&& ( ! isset( $scope_raw_tokens[ $i - 1 ] ) || ! in_array( $scope_raw_tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true ) )
				&& isset( $scope_raw_tokens[ $i + 1 ] )
			) {
				$var_name = $scope_raw_tokens[ $i ]['text'];
				if ( '=' === $scope_raw_tokens[ $i + 1 ]['text'] ) {
					$rhs_end                              = self::find_assignment_rhs_end( $scope_raw_tokens, $i + 2 );
					$rhs                                  = $rhs_end >= $i + 2 ? array_slice( $scope_raw_tokens, $i + 2, $rhs_end - ( $i + 2 ) + 1 ) : array();
					$composer_map_vars[ $var_name ]       = self::rhs_is_composer_files_source( $rhs, $composer_map_vars );
					$rhs_var                              = self::extract_single_variable_name( $rhs );
					$callable_require_params[ $var_name ] = null !== $rhs_var
						? ( $callable_require_params[ $rhs_var ] ?? array() )
						: self::extract_callable_required_param_indices( $rhs );
					$i                                    = $rhs_end;
					continue;
				}
				if ( self::is_compound_assignment_operator( $scope_raw_tokens[ $i + 1 ] ) ) {
					$composer_map_vars[ $var_name ]       = false;
					$callable_require_params[ $var_name ] = array();
					continue;
				}
			}

			if ( T_FOREACH !== $id || ! isset( $scope_raw_tokens[ $i + 1 ] ) || '(' !== $scope_raw_tokens[ $i + 1 ]['text'] ) {
				continue;
			}
			$header_close = self::find_matching_delimiter( $scope_raw_tokens, $i + 1, '(', ')' );
			if ( null === $header_close ) {
				continue;
			}
			$parsed = self::parse_foreach_header( array_slice( $scope_raw_tokens, $i + 2, $header_close - $i - 2 ) );
			if ( null === $parsed || ! self::rhs_is_composer_files_source( $parsed['iterable'], $composer_map_vars ) ) {
				continue;
			}
			$body_tokens = self::extract_foreach_body_tokens( $scope_raw_tokens, $header_close + 1 );
			if ( null === $body_tokens ) {
				continue;
			}
			if (
				self::foreach_body_executes_file_require(
					$body_tokens,
					$parsed['value_var'],
					$callable_require_params,
					$loaded_functions,
					$effective_namespace,
					$imports,
					$effective_fn_imports
				)
			) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Parse a `foreach (...)` header into its iterable expression tokens and value variable name.
	 *
	 * @param list<array{id: int|null, text: string}> $header_tokens Tokens inside `foreach (...)`.
	 * @return array{iterable: list<array{id: int|null, text: string}>, value_var: string}|null
	 */
	private static function parse_foreach_header( array $header_tokens ): ?array {
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$count   = count( $header_tokens );
		$as_idx  = null;
		for ( $i = 0; $i < $count; $i++ ) {
			$text = $header_tokens[ $i ]['text'];
			$id   = $header_tokens[ $i ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				$paren = max( 0, $paren - 1 );
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				$bracket = max( 0, $bracket - 1 );
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				$brace = max( 0, $brace - 1 );
			} elseif ( T_AS === $id && 0 === $paren && 0 === $bracket && 0 === $brace ) {
				$as_idx = $i;
				break;
			}
		}

		if ( null === $as_idx || 0 === $as_idx ) {
			return null;
		}

		$iterable = array_slice( $header_tokens, 0, $as_idx );
		$target   = array_slice( $header_tokens, $as_idx + 1 );
		$arrow    = null;
		$paren    = 0;
		$bracket  = 0;
		$brace    = 0;
		$t_count  = count( $target );
		for ( $i = 0; $i < $t_count; $i++ ) {
			$text = $target[ $i ]['text'];
			$id   = $target[ $i ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				$paren = max( 0, $paren - 1 );
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				$bracket = max( 0, $bracket - 1 );
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				$brace = max( 0, $brace - 1 );
			} elseif ( T_DOUBLE_ARROW === $id && 0 === $paren && 0 === $bracket && 0 === $brace ) {
				$arrow = $i;
				break;
			}
		}

		$value_tokens = null !== $arrow ? array_slice( $target, $arrow + 1 ) : $target;
		if ( isset( $value_tokens[0] ) && '&' === $value_tokens[0]['text'] ) {
			$value_tokens = array_slice( $value_tokens, 1 );
		}
		if ( 1 !== count( $value_tokens ) || T_VARIABLE !== $value_tokens[0]['id'] ) {
			return null;
		}

		return array(
			'iterable'  => $iterable,
			'value_var' => $value_tokens[0]['text'],
		);
	}

	/**
	 * Extract the body token slice of a `foreach` statement starting immediately after `)`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens     Executable tokens.
	 * @param int                                     $body_start Token index immediately after `foreach (...)`.
	 * @return list<array{id: int|null, text: string}>|null
	 */
	private static function extract_foreach_body_tokens( array $tokens, int $body_start ): ?array {
		if ( ! isset( $tokens[ $body_start ] ) ) {
			return null;
		}
		if ( '{' === $tokens[ $body_start ]['text'] ) {
			$close = self::find_matching_delimiter( $tokens, $body_start, '{', '}' );
			return null !== $close ? array_slice( $tokens, $body_start + 1, $close - $body_start - 1 ) : null;
		}
		$count = count( $tokens );
		if ( ':' === $tokens[ $body_start ]['text'] ) {
			$depth = 1;
			for ( $i = $body_start + 1; $i < $count; $i++ ) {
				if ( T_FOREACH === $tokens[ $i ]['id'] ) {
					$header_close = isset( $tokens[ $i + 1 ] ) && '(' === $tokens[ $i + 1 ]['text']
						? self::find_matching_delimiter( $tokens, $i + 1, '(', ')' )
						: null;
					if ( null !== $header_close && isset( $tokens[ $header_close + 1 ] ) && ':' === $tokens[ $header_close + 1 ]['text'] ) {
						++$depth;
					}
				} elseif ( T_ENDFOREACH === $tokens[ $i ]['id'] ) {
					--$depth;
					if ( 0 === $depth ) {
						return array_slice( $tokens, $body_start + 1, $i - $body_start - 1 );
					}
				}
			}

			return null;
		}

		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		for ( $i = $body_start; $i < $count; $i++ ) {
			$text = $tokens[ $i ]['text'];
			$id   = $tokens[ $i ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				$paren = max( 0, $paren - 1 );
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				$bracket = max( 0, $bracket - 1 );
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				$brace = max( 0, $brace - 1 );
			} elseif ( ';' === $text && 0 === $paren && 0 === $bracket && 0 === $brace ) {
				return array_slice( $tokens, $body_start, $i - $body_start + 1 );
			}
		}

		return null;
	}

	/**
	 * Return true when an expression directly reads Composer's `autoload_files.php` / `autoload_static.php`
	 * / `::$files` map or aliases an active Composer map variable.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens            Expression tokens.
	 * @param array<string, bool>                     $composer_map_vars Active variable map.
	 */
	private static function rhs_is_composer_files_source( array $tokens, array $composer_map_vars ): bool {
		if ( self::token_slice_references_composer_files_source( $tokens ) ) {
			return true;
		}
		$var_name = self::extract_single_variable_name( $tokens );

		return null !== $var_name && ! empty( $composer_map_vars[ $var_name ] );
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Token slice.
	 */
	private static function token_slice_references_composer_files_source( array $tokens ): bool {
		$has_require    = false;
		$has_files_path = false;
		$count          = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$id = $tokens[ $i ]['id'];
			if ( T_DOUBLE_COLON === $id && isset( $tokens[ $i + 1 ] ) && T_VARIABLE === $tokens[ $i + 1 ]['id'] && '$files' === $tokens[ $i + 1 ]['text'] ) {
				return true;
			}
			if ( in_array( $id, array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
				$has_require = true;
			} elseif ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$str = self::unquote_php_string( $tokens[ $i ]['text'] );
				if ( null !== $str && ( str_contains( $str, 'autoload_files.php' ) || str_contains( $str, 'autoload_static.php' ) ) ) {
					$has_files_path = true;
				}
			}
		}

		return $has_require && $has_files_path;
	}

	/**
	 * Return true when a `foreach` body actually loads `$value_var` via direct `require`/`include`,
	 * an active bound requiring closure variable, or a loaded function whose corresponding parameter
	 * is directly required/included.
	 *
	 * @param list<array{id: int|null, text: string}>                                                                                                                                                              $body_tokens             Foreach body tokens.
	 * @param array<string, list<int>>                                                                                                                                                                             $callable_require_params Active variable => requiring parameter indices.
	 * @param array<string, array{path: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, params: array<int, string>, tokens: list<array{id: int|null, text: string}>}> $loaded_functions        Currently loaded named functions.
	 * @param array<string, string>                                                                                                                                                                                $imports                 Class/namespace use-import map.
	 * @param array<string, string>                                                                                                                                                                                $function_imports        Function use-import map.
	 */
	private static function foreach_body_executes_file_require(
		array $body_tokens,
		string $value_var,
		array $callable_require_params,
		array $loaded_functions,
		string $namespace_prefix,
		array $imports,
		array $function_imports,
		bool $allow_iife = true
	): bool {
		$loop_callable_params = $callable_require_params;
		$value_var_active     = true;
		$scope                = self::create_scope_state();
		$count                = count( $body_tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$false_branch_end = self::skip_constant_false_conditional_branch( $body_tokens, $i, $scope );
			if ( null !== $false_branch_end ) {
				$i = $false_branch_end;
				continue;
			}

			$short_circuit_end = self::skip_short_circuited_rhs( $body_tokens, $i );
			if ( null !== $short_circuit_end ) {
				$i = $short_circuit_end;
				continue;
			}

			$is_unconditional = self::is_unconditional_scope( $scope );
			$iife             = $allow_iife && $is_unconditional
				? self::extract_immediately_invoked_closure( $body_tokens, $i, $namespace_prefix, $function_imports )
				: null;
			if ( null !== $iife ) {
				if ( $value_var_active ) {
					/** @var array<string, list<int>> $child_callable_params */
					$child_callable_params = $iife['is_arrow'] ? $loop_callable_params : array();
					if ( ! $iife['is_arrow'] ) {
						foreach ( $iife['use_vars'] as $use_var ) {
							if ( ! empty( $loop_callable_params[ $use_var ] ) ) {
								$child_callable_params[ $use_var ] = $loop_callable_params[ $use_var ];
							}
						}
					}
					/** @var array<string, bool> $bound_value_vars */
					$bound_value_vars = array();
					/** @var array<string, bool> $shadowed_by_param */
					$shadowed_by_param = array();
					foreach ( $iife['params'] as $param_idx => $param_name ) {
						$shadowed_by_param[ $param_name ] = true;
						if ( isset( $iife['call_args'][ $param_idx ] ) ) {
							$arg_tokens = $iife['call_args'][ $param_idx ];
							$arg_var    = self::extract_single_variable_name( $arg_tokens );
							if ( $arg_var === $value_var ) {
								$bound_value_vars[ $param_name ] = true;
							}
							$child_callable_params[ $param_name ] = null !== $arg_var
								? ( $loop_callable_params[ $arg_var ] ?? array() )
								: self::extract_callable_required_param_indices( $arg_tokens );
						} else {
							$child_callable_params[ $param_name ] = array();
						}
					}
					if (
						( $iife['is_arrow'] || in_array( $value_var, $iife['use_vars'], true ) )
						&& ! isset( $shadowed_by_param[ $value_var ] )
					) {
						$bound_value_vars[ $value_var ] = true;
					}
					foreach ( array_keys( $bound_value_vars ) as $child_value_var ) {
						if (
							self::foreach_body_executes_file_require(
								$iife['body'],
								$child_value_var,
								$child_callable_params,
								$loaded_functions,
								$namespace_prefix,
								$imports,
								$function_imports
							)
						) {
							return true;
						}
					}
				}
				$i = $iife['end_index'];
				continue;
			}

			$skip_end = self::skip_non_executed_declaration_end( $body_tokens, $i );
			if ( null !== $skip_end ) {
				$i = $skip_end;
				continue;
			}

			$id = $body_tokens[ $i ]['id'];
			if (
				$allow_iife
				&& $is_unconditional
				&& in_array( $id, array( T_RETURN, T_THROW, T_EXIT, T_BREAK, T_CONTINUE ), true )
				&& self::is_standalone_statement_start( $body_tokens, $i )
			) {
				break;
			}

			self::advance_scope_state( $body_tokens, $i, $scope );

			if ( T_UNSET === $id && isset( $body_tokens[ $i + 1 ] ) && '(' === $body_tokens[ $i + 1 ]['text'] ) {
				$unset_close = self::find_matching_delimiter( $body_tokens, $i + 1, '(', ')' );
				if ( null !== $unset_close ) {
					foreach ( self::split_top_level_arguments( array_slice( $body_tokens, $i + 2, $unset_close - $i - 2 ) ) as $arg_tokens ) {
						$unset_var = self::extract_single_variable_name( $arg_tokens );
						if ( null !== $unset_var ) {
							$loop_callable_params[ $unset_var ] = array();
							if ( $unset_var === $value_var ) {
								$value_var_active = false;
							}
						}
					}
					$i = $unset_close;
				}
				continue;
			}

			if (
				T_VARIABLE === $id
				&& ( ! isset( $body_tokens[ $i - 1 ] ) || ! in_array( $body_tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true ) )
				&& isset( $body_tokens[ $i + 1 ] )
			) {
				$var_name = $body_tokens[ $i ]['text'];
				if ( '=' === $body_tokens[ $i + 1 ]['text'] ) {
					$rhs_end = self::find_assignment_rhs_end( $body_tokens, $i + 2 );
					$rhs     = $rhs_end >= $i + 2 ? array_slice( $body_tokens, $i + 2, $rhs_end - ( $i + 2 ) + 1 ) : array();
					if (
						$value_var_active
						&& array() !== $rhs
						&& self::foreach_body_executes_file_require(
							$rhs,
							$value_var,
							$loop_callable_params,
							$loaded_functions,
							$namespace_prefix,
							$imports,
							$function_imports,
							false
						)
					) {
						return true;
					}
					$rhs_var                           = self::extract_single_variable_name( $rhs );
					$loop_callable_params[ $var_name ] = null !== $rhs_var
						? ( $loop_callable_params[ $rhs_var ] ?? array() )
						: self::extract_callable_required_param_indices( $rhs );
					if ( $var_name === $value_var ) {
						$value_var_active = false;
					}
					$i = $rhs_end;
					continue;
				}
				if ( self::is_compound_assignment_operator( $body_tokens[ $i + 1 ] ) ) {
					$loop_callable_params[ $var_name ] = array();
					if ( $var_name === $value_var ) {
						$value_var_active = false;
					}
					continue;
				}
			}

			if ( ! $value_var_active ) {
				continue;
			}

			if ( in_array( $id, array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
				$arg_tokens = self::extract_require_argument_tokens( $body_tokens, $i + 1 );
				if ( self::extract_single_variable_name( $arg_tokens ) === $value_var ) {
					return true;
				}
				continue;
			}

			if (
				T_VARIABLE === $id
				&& ( ! isset( $body_tokens[ $i - 1 ] ) || ! in_array( $body_tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true ) )
				&& isset( $body_tokens[ $i + 1 ] )
				&& '(' === $body_tokens[ $i + 1 ]['text']
				&& ! self::is_first_class_callable_parens( $body_tokens, $i + 1 )
			) {
				$fn_name          = $body_tokens[ $i ]['text'];
				$required_indices = $loop_callable_params[ $fn_name ] ?? array();
				$close            = self::find_matching_delimiter( $body_tokens, $i + 1, '(', ')' );
				if ( array() !== $required_indices && null !== $close ) {
					$call_args = self::split_top_level_arguments( array_slice( $body_tokens, $i + 2, $close - $i - 2 ) );
					foreach ( $required_indices as $param_idx ) {
						if ( isset( $call_args[ $param_idx ] ) && self::extract_single_variable_name( $call_args[ $param_idx ] ) === $value_var ) {
							return true;
						}
					}
				}
				continue;
			}

			if (
				in_array( $id, array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE ), true )
				&& ( ! isset( $body_tokens[ $i - 1 ] ) || ! in_array( $body_tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_NEW, T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_EXTENDS, T_IMPLEMENTS, T_USE, T_CONST ), true ) )
				&& isset( $body_tokens[ $i + 1 ] )
				&& '(' === $body_tokens[ $i + 1 ]['text']
				&& ! self::is_first_class_callable_parens( $body_tokens, $i + 1 )
			) {
				$close      = self::find_matching_delimiter( $body_tokens, $i + 1, '(', ')' );
				$candidates = null !== $close ? self::resolve_function_call_candidates( $body_tokens[ $i ], $namespace_prefix, $imports, $function_imports ) : null;
				if ( null === $close || null === $candidates ) {
					continue;
				}
				$call_args = self::split_top_level_arguments( array_slice( $body_tokens, $i + 2, $close - $i - 2 ) );
				foreach ( $candidates as $candidate ) {
					if ( ! isset( $loaded_functions[ $candidate ] ) ) {
						continue;
					}
					$required_indices = self::function_required_parameter_indices(
						$loaded_functions[ $candidate ]['params'],
						$loaded_functions[ $candidate ]['tokens']
					);
					foreach ( $required_indices as $param_idx ) {
						if ( isset( $call_args[ $param_idx ] ) && self::extract_single_variable_name( $call_args[ $param_idx ] ) === $value_var ) {
							return true;
						}
					}
					break;
				}
			}
		}

		return false;
	}

	/**
	 * Return the closing token index when `$tokens[$index]` starts a class/interface/trait/enum,
	 * named function declaration, or unassigned anonymous closure/arrow function.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens     Significant tokens.
	 * @param bool                                    $skip_types Whether to skip class/interface/trait/enum declarations.
	 */
	private static function skip_non_executed_declaration_end( array $tokens, int $index, bool $skip_types = true ): ?int {
		$id = $tokens[ $index ]['id'];
		if (
			$skip_types
			&& in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true )
			&& ( ! isset( $tokens[ $index - 1 ] ) || ! in_array( $tokens[ $index - 1 ]['id'], array( T_DOUBLE_COLON, T_NEW ), true ) )
		) {
			$open = self::find_next_char( $tokens, $index + 1, '{' );
			return null !== $open ? self::find_matching_delimiter( $tokens, $open, '{', '}' ) : null;
		}

		$fn_index = $index;
		if ( T_STATIC === $id && isset( $tokens[ $index + 1 ] ) && in_array( $tokens[ $index + 1 ]['id'], array( T_FUNCTION, T_FN ), true ) ) {
			$fn_index = $index + 1;
		}

		if ( T_FUNCTION === $tokens[ $fn_index ]['id'] && ( ! isset( $tokens[ $fn_index - 1 ] ) || T_USE !== $tokens[ $fn_index - 1 ]['id'] ) ) {
			$name_idx = $fn_index + 1;
			if ( isset( $tokens[ $name_idx ] ) && '&' === $tokens[ $name_idx ]['text'] ) {
				++$name_idx;
			}
			if ( isset( $tokens[ $name_idx ] ) && T_STRING === $tokens[ $name_idx ]['id'] ) {
				if ( ! isset( $tokens[ $name_idx + 1 ] ) || '(' !== $tokens[ $name_idx + 1 ]['text'] ) {
					return null;
				}
				$end_paren = self::find_matching_delimiter( $tokens, $name_idx + 1, '(', ')' );
				$open      = null !== $end_paren ? self::find_next_char( $tokens, $end_paren + 1, '{' ) : null;
				return null !== $open ? self::find_matching_delimiter( $tokens, $open, '{', '}' ) : null;
			}

			return self::skip_anonymous_closure_end( $tokens, $fn_index );
		}

		if ( T_FN === $tokens[ $fn_index ]['id'] ) {
			return self::skip_arrow_function_end( $tokens, $fn_index );
		}

		return null;
	}

	/**
	 * Extract 0-based parameter variable names from a function/closure parameter list.
	 *
	 * @param list<array{id: int|null, text: string}> $param_list_tokens Tokens inside `(...)`.
	 * @return array<int, string>
	 */
	private static function extract_parameter_names( array $param_list_tokens ): array {
		$params = array();
		foreach ( self::split_top_level_arguments( $param_list_tokens ) as $index => $param_tokens ) {
			$paren    = 0;
			$bracket  = 0;
			$brace    = 0;
			$variadic = false;
			foreach ( $param_tokens as $token ) {
				$text = $token['text'];
				$id   = $token['id'];
				if ( '(' === $text ) {
					++$paren;
				} elseif ( ')' === $text ) {
					$paren = max( 0, $paren - 1 );
				} elseif ( '[' === $text ) {
					++$bracket;
				} elseif ( ']' === $text ) {
					$bracket = max( 0, $bracket - 1 );
				} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
					++$brace;
				} elseif ( '}' === $text ) {
					$brace = max( 0, $brace - 1 );
				} elseif ( 0 === $paren && 0 === $bracket && 0 === $brace ) {
					if ( '=' === $text ) {
						break;
					}
					if ( T_ELLIPSIS === $id ) {
						$variadic = true;
					} elseif ( T_VARIABLE === $id ) {
						if ( ! $variadic ) {
							$params[ $index ] = $text;
						}
						break;
					}
				}
			}
		}

		return $params;
	}

	/**
	 * Extract 0-based parameter indices of a closure/arrow-function expression (including
	 * `Closure::bind(...)` and `(...)->bindTo(...)`) whose parameter is directly passed to
	 * `require`/`require_once`/`include`/`include_once`.
	 *
	 * @param list<array{id: int|null, text: string}> $rhs Assignment RHS expression tokens.
	 * @return list<int>
	 */
	private static function extract_callable_required_param_indices( array $rhs ): array {
		$closure = self::extract_closure_definition( $rhs );
		if ( null === $closure ) {
			return array();
		}

		return self::function_required_parameter_indices( $closure['params'], $closure['body'] );
	}

	/**
	 * Extract a standalone immediately-invoked anonymous closure statement at `$tokens[$index]`,
	 * supporting `( [static] function (...) [use (...)] { ... } )(...)` and builtin
	 * `call_user_func( [static] function (...) [use (...)] { ... }, ... )`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens           Significant tokens.
	 * @param array<string, string>                   $function_imports Function use-import map.
	 * @return array{
	 *     params: array<int, string>,
	 *     use_vars: list<string>,
	 *     is_arrow: bool,
	 *     body: list<array{id: int|null, text: string}>,
	 *     call_args: list<list<array{id: int|null, text: string}>>,
	 *     end_index: int
	 * }|null
	 */
	private static function extract_immediately_invoked_closure(
		array $tokens,
		int $index,
		string $namespace_prefix,
		array $function_imports
	): ?array {
		if ( ! isset( $tokens[ $index ] ) || ! self::is_standalone_statement_start( $tokens, $index ) ) {
			return null;
		}

		if ( '(' === $tokens[ $index ]['text'] && self::is_grouping_open_paren( $tokens, $index ) ) {
			$group_close = self::find_matching_delimiter( $tokens, $index, '(', ')' );
			if (
				null !== $group_close
				&& isset( $tokens[ $group_close + 1 ] )
				&& '(' === $tokens[ $group_close + 1 ]['text']
				&& ! self::is_first_class_callable_parens( $tokens, $group_close + 1 )
			) {
				$call_close = self::find_matching_delimiter( $tokens, $group_close + 1, '(', ')' );
				$closure    = null !== $call_close && self::is_standalone_statement_end( $tokens, $call_close )
					? self::extract_closure_definition( array_slice( $tokens, $index + 1, $group_close - $index - 1 ) )
					: null;
				if ( null !== $call_close && null !== $closure ) {
					return array(
						'params'    => $closure['params'],
						'use_vars'  => $closure['use_vars'],
						'is_arrow'  => $closure['is_arrow'],
						'body'      => $closure['body'],
						'call_args' => self::split_top_level_arguments( array_slice( $tokens, $group_close + 2, $call_close - $group_close - 2 ) ),
						'end_index' => $call_close,
					);
				}
			}
		}

		if (
			self::is_builtin_call_user_func_token( $tokens[ $index ], $namespace_prefix, $function_imports )
			&& isset( $tokens[ $index + 1 ] )
			&& '(' === $tokens[ $index + 1 ]['text']
			&& ! self::is_first_class_callable_parens( $tokens, $index + 1 )
		) {
			$call_close = self::find_matching_delimiter( $tokens, $index + 1, '(', ')' );
			if ( null !== $call_close && self::is_standalone_statement_end( $tokens, $call_close ) ) {
				$all_args = self::split_top_level_arguments( array_slice( $tokens, $index + 2, $call_close - $index - 2 ) );
				$closure  = isset( $all_args[0] ) ? self::extract_closure_definition( $all_args[0] ) : null;
				if ( null !== $closure ) {
					return array(
						'params'    => $closure['params'],
						'use_vars'  => $closure['use_vars'],
						'is_arrow'  => $closure['is_arrow'],
						'body'      => $closure['body'],
						'call_args' => array_slice( $all_args, 1 ),
						'end_index' => $call_close,
					);
				}
			}
		}

		return null;
	}

	/**
	 * Return true when `$tokens[$index]` begins a standalone statement (start-of-scope or
	 * immediately after `;`, a statement-block `{` or `}`, or `T_OPEN_TAG`).
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function is_standalone_statement_start( array $tokens, int $index ): bool {
		if ( 0 === $index ) {
			return true;
		}
		if ( ! isset( $tokens[ $index - 1 ] ) ) {
			return false;
		}
		$prev = $tokens[ $index - 1 ];
		if ( ';' === $prev['text'] || T_OPEN_TAG === $prev['id'] ) {
			return true;
		}
		if ( '{' === $prev['text'] && null === $prev['id'] ) {
			return ! self::is_expression_brace_open( $tokens, $index - 1 );
		}
		if ( '}' === $prev['text'] ) {
			$open = self::find_matching_open_delimiter( $tokens, $index - 1, '{', '}' );
			if ( null === $open ) {
				return false;
			}

			return ! self::is_expression_brace_open( $tokens, $open );
		}

		return false;
	}

	/**
	 * Return true when `{` at `$open_index` opens an expression, string interpolation, `match`,
	 * or group-`use` brace rather than a statement block.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function is_expression_brace_open( array $tokens, int $open_index ): bool {
		if ( in_array( $tokens[ $open_index ]['id'], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
			return true;
		}
		if ( 0 === $open_index || ! isset( $tokens[ $open_index - 1 ] ) ) {
			return false;
		}
		$prev = $tokens[ $open_index - 1 ];
		if (
			'$' === $prev['text']
			|| in_array( $prev['id'], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NS_SEPARATOR ), true )
		) {
			return true;
		}
		if ( ')' === $prev['text'] ) {
			$paren_open = self::find_matching_open_delimiter( $tokens, $open_index - 1, '(', ')' );
			if ( null !== $paren_open && $paren_open > 0 && T_MATCH === $tokens[ $paren_open - 1 ]['id'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return true when `$tokens[$end_index]` terminates a standalone statement (end-of-scope or
	 * immediately followed by `;` or `T_CLOSE_TAG`).
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function is_standalone_statement_end( array $tokens, int $end_index ): bool {
		if ( ! isset( $tokens[ $end_index + 1 ] ) ) {
			return true;
		}
		$next = $tokens[ $end_index + 1 ];

		return ';' === $next['text'] || T_CLOSE_TAG === $next['id'];
	}

	/**
	 * Create initial scope-tracking state separating bracketed `namespace` blocks and bare
	 * sequential `{ ... }` blocks from conditional control-flow and expression braces.
	 *
	 * @return array{paren: int, bracket: int, alt: int, braces: list<'namespace'|'bare_block'|'control_flow'|'other'>}
	 */
	private static function create_scope_state(): array {
		return array(
			'paren'   => 0,
			'bracket' => 0,
			'alt'     => 0,
			'braces'  => array(),
		);
	}

	/**
	 * Return true when execution at `$scope` is unconditionally sequential relative to its
	 * enclosing scope (top-level, bracketed `namespace { ... }`, or bare `{ ... }` blocks).
	 *
	 * @param array{paren: int, bracket: int, alt: int, braces: list<'namespace'|'bare_block'|'control_flow'|'other'>} $scope Current scope state.
	 */
	private static function is_unconditional_scope( array $scope ): bool {
		if ( 0 !== $scope['paren'] || 0 !== $scope['bracket'] || 0 !== $scope['alt'] ) {
			return false;
		}
		foreach ( $scope['braces'] as $kind ) {
			if ( 'namespace' !== $kind && 'bare_block' !== $kind ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Return true when `$scope` is at file or bracketed-namespace declaration top-level.
	 *
	 * @param array{paren: int, bracket: int, alt: int, braces: list<'namespace'|'bare_block'|'control_flow'|'other'>} $scope Current scope state.
	 */
	private static function is_namespace_top_level( array $scope ): bool {
		if ( 0 !== $scope['paren'] || 0 !== $scope['bracket'] || 0 !== $scope['alt'] ) {
			return false;
		}
		foreach ( $scope['braces'] as $kind ) {
			if ( 'namespace' !== $kind ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Classify an opening `{` token as `'namespace'`, `'bare_block'`, `'control_flow'`, or `'other'`.
	 *
	 * @param list<array{id: int|null, text: string}>                                                                  $tokens Significant tokens.
	 * @param array{paren: int, bracket: int, alt: int, braces: list<'namespace'|'bare_block'|'control_flow'|'other'>} $scope  Current scope state.
	 * @return 'namespace'|'bare_block'|'control_flow'|'other'
	 */
	private static function classify_open_brace( array $tokens, int $index, array $scope ): string {
		if ( self::is_expression_brace_open( $tokens, $index ) ) {
			return 'other';
		}
		if ( 0 === $scope['paren'] && 0 === $scope['bracket'] && 0 === $scope['alt'] ) {
			if (
				( $index >= 1 && T_NAMESPACE === $tokens[ $index - 1 ]['id'] )
				|| ( $index >= 2 && self::is_class_name_token( $tokens[ $index - 1 ] ) && T_NAMESPACE === $tokens[ $index - 2 ]['id'] )
			) {
				return 'namespace';
			}
		}
		if ( self::is_standalone_statement_start( $tokens, $index ) ) {
			return 'bare_block';
		}

		return 'control_flow';
	}

	/**
	 * Advance scope delimiter/brace/alternative-syntax state for `$tokens[$index]` and return
	 * the popped brace kind when `$tokens[$index]` is a closing `}`.
	 *
	 * @param list<array{id: int|null, text: string}>                                                                  $tokens Significant tokens.
	 * @param array{paren: int, bracket: int, alt: int, braces: list<'namespace'|'bare_block'|'control_flow'|'other'>} $scope  Current scope state.
	 * @return 'namespace'|'bare_block'|'control_flow'|'other'|null
	 */
	private static function advance_scope_state( array $tokens, int $index, array &$scope ): ?string {
		$text = $tokens[ $index ]['text'];
		$id   = $tokens[ $index ]['id'];
		if ( '(' === $text ) {
			++$scope['paren'];
		} elseif ( ')' === $text ) {
			$scope['paren'] = max( 0, $scope['paren'] - 1 );
		} elseif ( '[' === $text ) {
			++$scope['bracket'];
		} elseif ( ']' === $text ) {
			$scope['bracket'] = max( 0, $scope['bracket'] - 1 );
		} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
			$scope['braces'][] = self::classify_open_brace( $tokens, $index, $scope );
		} elseif ( '}' === $text ) {
			return array_pop( $scope['braces'] );
		} elseif (
			in_array( $id, array( T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE ), true )
			&& isset( $tokens[ $index + 1 ] )
			&& '(' === $tokens[ $index + 1 ]['text']
		) {
			$close = self::find_matching_delimiter( $tokens, $index + 1, '(', ')' );
			if ( null !== $close && isset( $tokens[ $close + 1 ] ) && ':' === $tokens[ $close + 1 ]['text'] ) {
				++$scope['alt'];
			}
		} elseif ( in_array( $id, array( T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE ), true ) ) {
			$scope['alt'] = max( 0, $scope['alt'] - 1 );
		}

		return null;
	}

	/**
	 * Statically evaluate a side-effect-free constant boolean expression (`false`, `true`, `null`,
	 * numeric/string/empty-array literals, unary `!`, `(bool)` casts, and short-circuit `&&`/`||`/`and`/`or`),
	 * returning null when runtime evaluation is required.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Expression tokens.
	 */
	private static function evaluate_constant_boolean_expr( array $tokens ): ?bool {
		$expr  = self::unwrap_parenthesized_tokens( $tokens );
		$count = count( $expr );
		if ( 0 === $count ) {
			return null;
		}

		// Split on lowest-precedence top-level logical operators (left-to-right short-circuit semantics).
		foreach ( array( T_LOGICAL_OR, T_LOGICAL_AND, T_BOOLEAN_OR, T_BOOLEAN_AND ) as $op_id ) {
			$paren   = 0;
			$bracket = 0;
			$brace   = 0;
			for ( $i = 0; $i < $count; $i++ ) {
				$text = $expr[ $i ]['text'];
				$id   = $expr[ $i ]['id'];
				if ( '(' === $text ) {
					++$paren;
				} elseif ( ')' === $text ) {
					$paren = max( 0, $paren - 1 );
				} elseif ( '[' === $text ) {
					++$bracket;
				} elseif ( ']' === $text ) {
					$bracket = max( 0, $bracket - 1 );
				} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
					++$brace;
				} elseif ( '}' === $text ) {
					$brace = max( 0, $brace - 1 );
				} elseif ( 0 === $paren && 0 === $bracket && 0 === $brace && $op_id === $id ) {
					$left = self::evaluate_constant_boolean_expr( array_slice( $expr, 0, $i ) );
					if ( null === $left ) {
						return null;
					}
					$is_or = in_array( $op_id, array( T_BOOLEAN_OR, T_LOGICAL_OR ), true );
					if ( $is_or && $left ) {
						return true;
					}
					if ( ! $is_or && ! $left ) {
						return false;
					}

					return self::evaluate_constant_boolean_expr( array_slice( $expr, $i + 1 ) );
				}
			}
		}

		if ( '!' === $expr[0]['text'] ) {
			$inner = self::evaluate_constant_boolean_expr( array_slice( $expr, 1 ) );
			return null === $inner ? null : ! $inner;
		}
		if ( T_BOOL_CAST === $expr[0]['id'] ) {
			return self::evaluate_constant_boolean_expr( array_slice( $expr, 1 ) );
		}

		if ( 1 === $count ) {
			$id = $expr[0]['id'];
			if ( T_STRING === $id ) {
				$lower = strtolower( $expr[0]['text'] );
				if ( 'false' === $lower || 'null' === $lower ) {
					return false;
				}
				if ( 'true' === $lower ) {
					return true;
				}
				return null;
			}
			if ( T_LNUMBER === $id ) {
				$raw = strtolower( str_replace( '_', '', $expr[0]['text'] ) );
				if ( 1 === preg_match( '/\A(?:0|0[xbo]0+|0+)\z/', $raw ) ) {
					return false;
				}
				if ( 1 === preg_match( '/\A(?:[1-9][0-9]*|0[0-7]*[1-7][0-7]*|0x[0-9a-f]*[1-9a-f][0-9a-f]*|0b[01]*1[01]*|0o[0-7]*[1-7][0-7]*)\z/', $raw ) ) {
					return true;
				}
				return null;
			}
			if ( T_DNUMBER === $id ) {
				return 0.0 !== (float) str_replace( '_', '', $expr[0]['text'] );
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$str = self::unquote_php_string( $expr[0]['text'] );
				return null === $str ? null : ( '' !== $str && '0' !== $str );
			}

			return null;
		}

		if ( 2 === $count && '[' === $expr[0]['text'] && ']' === $expr[1]['text'] ) {
			return false;
		}
		if ( 3 === $count && T_ARRAY === $expr[0]['id'] && '(' === $expr[1]['text'] && ')' === $expr[2]['text'] ) {
			return false;
		}

		return null;
	}

	/**
	 * When `$tokens[$index]` starts an `if`/`elseif`/`while` whose condition statically evaluates
	 * to `false`, return the last token index of its dead body (preserving any subsequent `else`/`elseif`).
	 *
	 * @param list<array{id: int|null, text: string}>                                                                  $tokens Significant tokens.
	 * @param array{paren: int, bracket: int, alt: int, braces: list<'namespace'|'bare_block'|'control_flow'|'other'>} $scope  Current scope state.
	 */
	private static function skip_constant_false_conditional_branch( array $tokens, int $index, array &$scope ): ?int {
		$id = $tokens[ $index ]['id'];
		if (
			! in_array( $id, array( T_IF, T_ELSEIF, T_WHILE ), true )
			|| ! isset( $tokens[ $index + 1 ] )
			|| '(' !== $tokens[ $index + 1 ]['text']
		) {
			return null;
		}
		$cond_close = self::find_matching_delimiter( $tokens, $index + 1, '(', ')' );
		if ( null === $cond_close ) {
			return null;
		}
		$cond_tokens = array_slice( $tokens, $index + 2, $cond_close - $index - 2 );
		if ( false !== self::evaluate_constant_boolean_expr( $cond_tokens ) ) {
			return null;
		}
		$body_start = $cond_close + 1;
		if ( ! isset( $tokens[ $body_start ] ) ) {
			return $cond_close;
		}

		if ( '{' === $tokens[ $body_start ]['text'] ) {
			return self::find_matching_delimiter( $tokens, $body_start, '{', '}' ) ?? $cond_close;
		}

		if ( ':' === $tokens[ $body_start ]['text'] ) {
			$count     = count( $tokens );
			$alt_depth = 0;
			for ( $j = $body_start + 1; $j < $count; $j++ ) {
				$tok_id = $tokens[ $j ]['id'];
				if (
					in_array( $tok_id, array( T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE ), true )
					&& isset( $tokens[ $j + 1 ] )
					&& '(' === $tokens[ $j + 1 ]['text']
				) {
					$inner_close = self::find_matching_delimiter( $tokens, $j + 1, '(', ')' );
					if ( null !== $inner_close && isset( $tokens[ $inner_close + 1 ] ) && ':' === $tokens[ $inner_close + 1 ]['text'] ) {
						++$alt_depth;
					}
					continue;
				}
				if ( 0 === $alt_depth ) {
					if ( T_WHILE === $id && T_ENDWHILE === $tok_id ) {
						return $j;
					}
					if ( in_array( $id, array( T_IF, T_ELSEIF ), true ) ) {
						if ( in_array( $tok_id, array( T_ELSEIF, T_ELSE ), true ) ) {
							if ( T_IF === $id ) {
								++$scope['alt'];
							}
							return $j - 1;
						}
						if ( T_ENDIF === $tok_id ) {
							return T_IF === $id ? $j : $j - 1;
						}
					}
				}
				if ( in_array( $tok_id, array( T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE ), true ) ) {
					$alt_depth = max( 0, $alt_depth - 1 );
				}
			}

			return $count - 1;
		}

		return self::find_single_statement_end( $tokens, $body_start );
	}

	/**
	 * Find the last token index of a single statement starting at `$start` (block, control construct, or `;`-terminated statement).
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function find_single_statement_end( array $tokens, int $start ): int {
		$count = count( $tokens );
		if ( $start >= $count ) {
			return max( 0, $count - 1 );
		}
		if ( '{' === $tokens[ $start ]['text'] ) {
			return self::find_matching_delimiter( $tokens, $start, '{', '}' ) ?? ( $count - 1 );
		}
		$id = $tokens[ $start ]['id'];
		if (
			in_array( $id, array( T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_DECLARE ), true )
			&& isset( $tokens[ $start + 1 ] )
			&& '(' === $tokens[ $start + 1 ]['text']
		) {
			$header_close = self::find_matching_delimiter( $tokens, $start + 1, '(', ')' );
			if ( null !== $header_close && isset( $tokens[ $header_close + 1 ] ) ) {
				if ( '{' === $tokens[ $header_close + 1 ]['text'] ) {
					$end = self::find_matching_delimiter( $tokens, $header_close + 1, '{', '}' ) ?? ( $count - 1 );
				} elseif ( ':' === $tokens[ $header_close + 1 ]['text'] ) {
					$end_tok = match ( $id ) {
						T_IF      => T_ENDIF,
						T_WHILE   => T_ENDWHILE,
						T_FOR     => T_ENDFOR,
						T_FOREACH => T_ENDFOREACH,
						T_SWITCH  => T_ENDSWITCH,
						default   => T_ENDDECLARE,
					};
					$depth = 1;
					$end   = $count - 1;
					for ( $j = $header_close + 2; $j < $count; $j++ ) {
						if ( $id === $tokens[ $j ]['id'] && isset( $tokens[ $j + 1 ] ) && '(' === $tokens[ $j + 1 ]['text'] ) {
							$inner = self::find_matching_delimiter( $tokens, $j + 1, '(', ')' );
							if ( null !== $inner && isset( $tokens[ $inner + 1 ] ) && ':' === $tokens[ $inner + 1 ]['text'] ) {
								++$depth;
							}
						} elseif ( $end_tok === $tokens[ $j ]['id'] ) {
							--$depth;
							if ( 0 === $depth ) {
								$end = $j;
								break;
							}
						}
					}
				} else {
					$end = self::find_single_statement_end( $tokens, $header_close + 1 );
				}

				if ( T_IF === $id ) {
					while ( isset( $tokens[ $end + 1 ] ) && in_array( $tokens[ $end + 1 ]['id'], array( T_ELSEIF, T_ELSE ), true ) ) {
						if ( T_ELSE === $tokens[ $end + 1 ]['id'] ) {
							$end = self::find_single_statement_end( $tokens, $end + 2 );
							break;
						}
						$elif_close = isset( $tokens[ $end + 2 ] ) && '(' === $tokens[ $end + 2 ]['text']
							? self::find_matching_delimiter( $tokens, $end + 2, '(', ')' )
							: null;
						if ( null === $elif_close ) {
							break;
						}
						$end = self::find_single_statement_end( $tokens, $elif_close + 1 );
					}
				}

				return $end;
			}
		}

		return self::find_simple_statement_end( $tokens, $start );
	}

	/**
	 * Find the terminating `;` or `T_CLOSE_TAG` index of a simple statement starting at `$start`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function find_simple_statement_end( array $tokens, int $start ): int {
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$count   = count( $tokens );
		for ( $i = $start; $i < $count; $i++ ) {
			$text = $tokens[ $i ]['text'];
			$id   = $tokens[ $i ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				$paren = max( 0, $paren - 1 );
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				$bracket = max( 0, $bracket - 1 );
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				if ( 0 === $brace ) {
					return $i - 1;
				}
				--$brace;
			} elseif ( 0 === $paren && 0 === $bracket && 0 === $brace && ( ';' === $text || T_CLOSE_TAG === $id ) ) {
				return $i;
			}
		}

		return max( 0, $count - 1 );
	}

	/**
	 * When `$tokens[$op_index]` is a short-circuiting logical operator (`&&`/`and` with statically
	 * false LHS, or `||`/`or` with statically true LHS), return the last token index of the
	 * skipped right-hand operand expression (respecting PHP operator precedence).
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function skip_short_circuited_rhs( array $tokens, int $op_index ): ?int {
		$op_id = $tokens[ $op_index ]['id'];
		if ( ! in_array( $op_id, array( T_BOOLEAN_AND, T_LOGICAL_AND, T_BOOLEAN_OR, T_LOGICAL_OR ), true ) ) {
			return null;
		}
		$is_or = in_array( $op_id, array( T_BOOLEAN_OR, T_LOGICAL_OR ), true );

		// Scan backward to extract the LHS operand bounded by same-or-lower precedence delimiters.
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$start   = 0;
		for ( $i = $op_index - 1; $i >= 0; $i-- ) {
			$text = $tokens[ $i ]['text'];
			$id   = $tokens[ $i ]['id'];
			if ( ')' === $text ) {
				++$paren;
			} elseif ( '(' === $text ) {
				if ( 0 === $paren ) {
					$start = $i + 1;
					break;
				}
				--$paren;
			} elseif ( ']' === $text ) {
				++$bracket;
			} elseif ( '[' === $text ) {
				if ( 0 === $bracket ) {
					$start = $i + 1;
					break;
				}
				--$bracket;
			} elseif ( '}' === $text ) {
				++$brace;
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				if ( 0 === $brace ) {
					$start = $i + 1;
					break;
				}
				--$brace;
			} elseif ( 0 === $paren && 0 === $bracket && 0 === $brace && self::is_short_circuit_lhs_delimiter( $tokens[ $i ], $op_id ) ) {
				$start = $i + 1;
				break;
			}
		}

		$lhs  = $op_index > $start ? array_slice( $tokens, $start, $op_index - $start ) : array();
		$eval = self::evaluate_constant_boolean_expr( $lhs );
		if ( ( $is_or && true !== $eval ) || ( ! $is_or && false !== $eval ) ) {
			return null;
		}

		// Scan forward to skip the entire short-circuited RHS up to the first strictly-lower-precedence token.
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$count   = count( $tokens );
		for ( $i = $op_index + 1; $i < $count; $i++ ) {
			$text = $tokens[ $i ]['text'];
			$id   = $tokens[ $i ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				if ( 0 === $paren ) {
					return $i - 1;
				}
				--$paren;
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				if ( 0 === $bracket ) {
					return $i - 1;
				}
				--$bracket;
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				if ( 0 === $brace ) {
					return $i - 1;
				}
				--$brace;
			} elseif ( 0 === $paren && 0 === $bracket && 0 === $brace && self::is_short_circuit_rhs_terminator( $tokens[ $i ], $op_id ) ) {
				return $i - 1;
			}
		}

		return $count - 1;
	}

	/**
	 * Return true when `$token` has precedence less than or equal to `$op_id` (bounding the LHS of a short-circuit operator).
	 *
	 * @param array{id: int|null, text: string} $token Token record.
	 */
	private static function is_short_circuit_lhs_delimiter( array $token, int $op_id ): bool {
		$text = $token['text'];
		$id   = $token['id'];
		if ( in_array( $text, array( ';', ',', '{', '}' ), true ) ) {
			return true;
		}
		if (
			in_array(
				$id,
				array(
					T_OPEN_TAG,
					T_OPEN_TAG_WITH_ECHO,
					T_CLOSE_TAG,
					T_INLINE_HTML,
					T_DOUBLE_ARROW,
					T_RETURN,
					T_ECHO,
					T_PRINT,
					T_THROW,
					T_YIELD,
					T_YIELD_FROM,
					T_CASE,
					T_DEFAULT,
					T_ELSE,
					T_DO,
					T_TRY,
					T_FINALLY,
					T_IF,
					T_ELSEIF,
					T_WHILE,
					T_FOR,
					T_FOREACH,
					T_SWITCH,
					T_ENDIF,
					T_ENDWHILE,
					T_ENDFOR,
					T_ENDFOREACH,
					T_ENDSWITCH,
					T_BREAK,
					T_CONTINUE,
					T_REQUIRE,
					T_REQUIRE_ONCE,
					T_INCLUDE,
					T_INCLUDE_ONCE,
					T_LOGICAL_OR,
				),
				true
			)
		) {
			return true;
		}
		if ( T_LOGICAL_OR === $op_id ) {
			return false;
		}
		if ( in_array( $id, array( T_LOGICAL_AND, T_LOGICAL_XOR ), true ) ) {
			return true;
		}
		if ( T_LOGICAL_AND === $op_id ) {
			return false;
		}
		if ( in_array( $text, array( '?', ':', '=' ), true ) || T_BOOLEAN_OR === $id || self::is_compound_assignment_operator( $token ) ) {
			return true;
		}

		return T_BOOLEAN_AND === $op_id && T_BOOLEAN_AND === $id;
	}

	/**
	 * Return true when `$token` has strictly lower precedence than `$op_id` (terminating the skipped RHS).
	 *
	 * @param array{id: int|null, text: string} $token Token record.
	 */
	private static function is_short_circuit_rhs_terminator( array $token, int $op_id ): bool {
		$text = $token['text'];
		$id   = $token['id'];
		if ( in_array( $text, array( ';', ',' ), true ) || in_array( $id, array( T_CLOSE_TAG, T_DOUBLE_ARROW ), true ) ) {
			return true;
		}
		if ( T_LOGICAL_OR === $op_id ) {
			return false;
		}
		if ( in_array( $id, array( T_LOGICAL_OR, T_LOGICAL_XOR ), true ) ) {
			return true;
		}
		if ( T_LOGICAL_AND === $op_id ) {
			return false;
		}
		if ( in_array( $text, array( '?', ':' ), true ) || T_LOGICAL_AND === $id ) {
			return true;
		}

		return T_BOOLEAN_AND === $op_id && T_BOOLEAN_OR === $id;
	}

	/**
	 * Return true when `$body_tokens` contains `yield` or `yield from` at its own function scope
	 * (skipping nested declarations and closures).
	 *
	 * @param list<array{id: int|null, text: string}> $body_tokens Function or closure body tokens.
	 */
	private static function scope_contains_yield( array $body_tokens ): bool {
		$count = count( $body_tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$skip_end = self::skip_non_executed_declaration_end( $body_tokens, $i );
			if ( null !== $skip_end ) {
				$i = $skip_end;
				continue;
			}
			if ( in_array( $body_tokens[ $i ]['id'], array( T_YIELD, T_YIELD_FROM ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return true when `$token` unambiguously resolves to PHP's builtin `call_user_func`:
	 * explicitly `\call_user_func`, unqualified in the global namespace without an overriding
	 * `use function ... as call_user_func`, or explicitly imported via `use function call_user_func;`.
	 *
	 * @param array{id: int|null, text: string} $token            Function-name token.
	 * @param array<string, string>             $function_imports Function use-import map.
	 */
	private static function is_builtin_call_user_func_token(
		array $token,
		string $namespace_prefix,
		array $function_imports
	): bool {
		$lower = strtolower( $token['text'] );
		if ( T_NAME_FULLY_QUALIFIED === $token['id'] ) {
			return '\\call_user_func' === $lower;
		}
		if ( T_STRING !== $token['id'] || 'call_user_func' !== $lower ) {
			return false;
		}
		if ( isset( $function_imports['call_user_func'] ) ) {
			return 'call_user_func' === $function_imports['call_user_func'];
		}

		return '' === $namespace_prefix;
	}

	/**
	 * Extract parameter names, captured `use (...)` variables, and body tokens from a
	 * closure/arrow-function expression, unwrapping outer parentheses, `Closure::bind(...)`,
	 * and `(...)->bindTo(...)`.
	 *
	 * @param list<array{id: int|null, text: string}> $expr_tokens Expression tokens.
	 * @return array{params: array<int, string>, use_vars: list<string>, is_arrow: bool, body: list<array{id: int|null, text: string}>}|null
	 */
	private static function extract_closure_definition( array $expr_tokens ): ?array {
		$expr  = self::unwrap_parenthesized_tokens( $expr_tokens );
		$count = count( $expr );
		if ( 0 === $count ) {
			return null;
		}

		// Unwrap `Closure::bind( <closure>, ... )` / `\Closure::bind( <closure>, ... )`.
		if (
			$count >= 5
			&& in_array( $expr[0]['id'], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true )
			&& 'closure' === strtolower( ltrim( $expr[0]['text'], '\\' ) )
			&& T_DOUBLE_COLON === $expr[1]['id']
			&& T_STRING === $expr[2]['id']
			&& 'bind' === strtolower( $expr[2]['text'] )
			&& '(' === $expr[3]['text']
			&& self::find_matching_delimiter( $expr, 3, '(', ')' ) === $count - 1
		) {
			$args = self::split_top_level_arguments( array_slice( $expr, 4, $count - 5 ) );
			return isset( $args[0] ) ? self::extract_closure_definition( $args[0] ) : null;
		}

		// Unwrap `( <closure> )->bindTo( ... )`.
		if ( '(' === $expr[0]['text'] ) {
			$group_close = self::find_matching_delimiter( $expr, 0, '(', ')' );
			if (
				null !== $group_close
				&& isset( $expr[ $group_close + 1 ], $expr[ $group_close + 2 ], $expr[ $group_close + 3 ] )
				&& T_OBJECT_OPERATOR === $expr[ $group_close + 1 ]['id']
				&& T_STRING === $expr[ $group_close + 2 ]['id']
				&& 'bindto' === strtolower( $expr[ $group_close + 2 ]['text'] )
				&& '(' === $expr[ $group_close + 3 ]['text']
				&& self::find_matching_delimiter( $expr, $group_close + 3, '(', ')' ) === $count - 1
			) {
				return self::extract_closure_definition( array_slice( $expr, 1, $group_close - 1 ) );
			}
		}

		$idx = T_STATIC === $expr[0]['id'] ? 1 : 0;
		if ( ! isset( $expr[ $idx ] ) ) {
			return null;
		}

		if ( T_FUNCTION === $expr[ $idx ]['id'] ) {
			$cursor = $idx + 1;
			if ( isset( $expr[ $cursor ] ) && '&' === $expr[ $cursor ]['text'] ) {
				++$cursor;
			}
			if ( ! isset( $expr[ $cursor ] ) || '(' !== $expr[ $cursor ]['text'] ) {
				return null;
			}
			$params_close = self::find_matching_delimiter( $expr, $cursor, '(', ')' );
			$braces       = self::find_anonymous_closure_braces( $expr, $idx );
			if ( null === $params_close || null === $braces || $count - 1 !== $braces[1] ) {
				return null;
			}

			/** @var list<string> $use_vars */
			$use_vars = array();
			$use_idx  = $params_close + 1;
			if ( isset( $expr[ $use_idx ], $expr[ $use_idx + 1 ] ) && T_USE === $expr[ $use_idx ]['id'] && '(' === $expr[ $use_idx + 1 ]['text'] ) {
				$use_close = self::find_matching_delimiter( $expr, $use_idx + 1, '(', ')' );
				if ( null !== $use_close ) {
					for ( $j = $use_idx + 2; $j < $use_close; $j++ ) {
						if ( T_VARIABLE === $expr[ $j ]['id'] ) {
							$use_vars[] = $expr[ $j ]['text'];
						}
					}
				}
			}

			$body = array_slice( $expr, $braces[0] + 1, $braces[1] - $braces[0] - 1 );
			if ( self::scope_contains_yield( $body ) ) {
				return null;
			}

			return array(
				'params'   => self::extract_parameter_names( array_slice( $expr, $cursor + 1, $params_close - $cursor - 1 ) ),
				'use_vars' => $use_vars,
				'is_arrow' => false,
				'body'     => $body,
			);
		}

		if ( T_FN === $expr[ $idx ]['id'] ) {
			$cursor = $idx + 1;
			if ( isset( $expr[ $cursor ] ) && '&' === $expr[ $cursor ]['text'] ) {
				++$cursor;
			}
			if ( ! isset( $expr[ $cursor ] ) || '(' !== $expr[ $cursor ]['text'] ) {
				return null;
			}
			$params_close = self::find_matching_delimiter( $expr, $cursor, '(', ')' );
			if ( null === $params_close ) {
				return null;
			}
			for ( $j = $params_close + 1; $j < $count; $j++ ) {
				if ( T_DOUBLE_ARROW === $expr[ $j ]['id'] ) {
					$body = array_slice( $expr, $j + 1 );
					if ( self::scope_contains_yield( $body ) ) {
						return null;
					}
					return array(
						'params'   => self::extract_parameter_names( array_slice( $expr, $cursor + 1, $params_close - $cursor - 1 ) ),
						'use_vars' => array(),
						'is_arrow' => true,
						'body'     => $body,
					);
				}
			}
		}

		return null;
	}

	/**
	 * Return 0-based parameter indices whose parameter variable is directly passed to
	 * `require`/`require_once`/`include`/`include_once` inside `$body_tokens` before reassignment.
	 *
	 * @param array<int, string>                      $params      Parameter index => variable name.
	 * @param list<array{id: int|null, text: string}> $body_tokens Function/closure body tokens.
	 * @return list<int>
	 */
	private static function function_required_parameter_indices( array $params, array $body_tokens ): array {
		if ( array() === $params || self::scope_contains_yield( $body_tokens ) ) {
			return array();
		}

		/** @var array<string, int> $param_index_by_name */
		$param_index_by_name = array();
		foreach ( $params as $idx => $name ) {
			$param_index_by_name[ $name ] = $idx;
		}

		/** @var array<string, bool> $overwritten */
		$overwritten = array();
		/** @var array<int, bool> $required */
		$required = array();
		$scope    = self::create_scope_state();
		$count    = count( $body_tokens );

		for ( $i = 0; $i < $count; $i++ ) {
			$false_branch_end = self::skip_constant_false_conditional_branch( $body_tokens, $i, $scope );
			if ( null !== $false_branch_end ) {
				$i = $false_branch_end;
				continue;
			}

			$short_circuit_end = self::skip_short_circuited_rhs( $body_tokens, $i );
			if ( null !== $short_circuit_end ) {
				$i = $short_circuit_end;
				continue;
			}

			$skip_end = self::skip_non_executed_declaration_end( $body_tokens, $i );
			if ( null !== $skip_end ) {
				$i = $skip_end;
				continue;
			}

			$id = $body_tokens[ $i ]['id'];
			if (
				self::is_unconditional_scope( $scope )
				&& in_array( $id, array( T_RETURN, T_THROW, T_EXIT ), true )
				&& self::is_standalone_statement_start( $body_tokens, $i )
			) {
				break;
			}

			self::advance_scope_state( $body_tokens, $i, $scope );
			if ( T_UNSET === $id && isset( $body_tokens[ $i + 1 ] ) && '(' === $body_tokens[ $i + 1 ]['text'] ) {
				$unset_close = self::find_matching_delimiter( $body_tokens, $i + 1, '(', ')' );
				if ( null !== $unset_close ) {
					foreach ( self::split_top_level_arguments( array_slice( $body_tokens, $i + 2, $unset_close - $i - 2 ) ) as $arg_tokens ) {
						$unset_var = self::extract_single_variable_name( $arg_tokens );
						if ( null !== $unset_var ) {
							$overwritten[ $unset_var ] = true;
						}
					}
					$i = $unset_close;
				}
				continue;
			}

			if (
				T_VARIABLE === $id
				&& ( ! isset( $body_tokens[ $i - 1 ] ) || ! in_array( $body_tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true ) )
				&& isset( $body_tokens[ $i + 1 ] )
				&& ( '=' === $body_tokens[ $i + 1 ]['text'] || self::is_compound_assignment_operator( $body_tokens[ $i + 1 ] ) )
			) {
				$overwritten[ $body_tokens[ $i ]['text'] ] = true;
				continue;
			}

			if ( in_array( $id, array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
				$arg_var = self::extract_single_variable_name( self::extract_require_argument_tokens( $body_tokens, $i + 1 ) );
				if ( null !== $arg_var && isset( $param_index_by_name[ $arg_var ] ) && empty( $overwritten[ $arg_var ] ) ) {
					$required[ $param_index_by_name[ $arg_var ] ] = true;
				}
			}
		}

		return array_keys( $required );
	}

	/**
	 * Extract the argument expression tokens immediately following a `require`/`include` construct.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @param int                                     $start  First token index after the construct.
	 * @return list<array{id: int|null, text: string}>
	 */
	private static function extract_require_argument_tokens( array $tokens, int $start ): array {
		$arg     = array();
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$count   = count( $tokens );
		for ( $i = $start; $i < $count; $i++ ) {
			$text = $tokens[ $i ]['text'];
			$id   = $tokens[ $i ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				if ( 0 === $paren ) {
					break;
				}
				--$paren;
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				if ( 0 === $bracket ) {
					break;
				}
				--$bracket;
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				if ( 0 === $brace ) {
					break;
				}
				--$brace;
			} elseif (
				0 === $paren && 0 === $bracket && 0 === $brace
				&& (
					in_array( $text, array( ';', ',', '?', ':' ), true )
					|| in_array( $id, array( T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR, T_COALESCE, T_CLOSE_TAG ), true )
				)
			) {
				break;
			}
			$arg[] = $tokens[ $i ];
		}

		return $arg;
	}

	/**
	 * Return the variable name when `$tokens` (ignoring outer grouping parentheses) is a single variable.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Token slice.
	 */
	private static function extract_single_variable_name( array $tokens ): ?string {
		$unwrapped = self::unwrap_parenthesized_tokens( $tokens );

		return 1 === count( $unwrapped ) && T_VARIABLE === $unwrapped[0]['id']
			? $unwrapped[0]['text']
			: null;
	}

	/**
	 * @param array{id: int|null, text: string} $token Token record.
	 */
	private static function is_compound_assignment_operator( array $token ): bool {
		return in_array(
			$token['id'],
			array(
				T_PLUS_EQUAL,
				T_MINUS_EQUAL,
				T_MUL_EQUAL,
				T_DIV_EQUAL,
				T_CONCAT_EQUAL,
				T_MOD_EQUAL,
				T_AND_EQUAL,
				T_OR_EQUAL,
				T_XOR_EQUAL,
				T_SL_EQUAL,
				T_SR_EQUAL,
				T_POW_EQUAL,
				T_COALESCE_EQUAL,
			),
			true
		);
	}

	/**
	 * Find the last token index belonging to an assignment RHS starting at `$start`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Tokens.
	 * @param int                                     $start  First token index after `=`.
	 */
	private static function find_assignment_rhs_end( array $tokens, int $start ): int {
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$count   = count( $tokens );
		for ( $i = $start; $i < $count; $i++ ) {
			$text = $tokens[ $i ]['text'];
			$id   = $tokens[ $i ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				if ( 0 === $paren ) {
					return $i - 1;
				}
				--$paren;
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				if ( 0 === $bracket ) {
					return $i - 1;
				}
				--$bracket;
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				if ( 0 === $brace ) {
					return $i - 1;
				}
				--$brace;
			} elseif ( 0 === $paren && 0 === $bracket && 0 === $brace && ( ';' === $text || ',' === $text || T_CLOSE_TAG === $id ) ) {
				return $i - 1;
			}
		}

		return $count - 1;
	}

	/**
	 * Normalize a static archive-relative require path while enforcing confinement inside `$plugin_dir`.
	 */
	private static function resolve_archive_path( string $base_dir, string $relative, string $plugin_dir ): ?string {
		$combined = rtrim( $base_dir, '/' ) . '/' . ltrim( $relative, '/' );
		$stack    = array();
		foreach ( explode( '/', $combined ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( array() === $stack ) {
					return null;
				}
				array_pop( $stack );
				continue;
			}
			$stack[] = $segment;
		}
		$normalized = implode( '/', $stack );

		return str_starts_with( $normalized, $plugin_dir . '/' ) ? $normalized : null;
	}

	/**
	 * @param array<string, int> $php_apis      API checks discovered in shipped PHP.
	 * @param array<string, int> $declared_apis APIs declared in Booster::extension_declarations().
	 * @param array<string, int> $core_apis     Live Core APIs.
	 * @return list<string>
	 */
	private static function verify_php_guards_agree(
		string $id,
		array $php_apis,
		array $declared_apis,
		array $core_apis
	): array {
		$errors = array();
		foreach ( $php_apis as $constant => $actual_version ) {
			if ( ! array_key_exists( $constant, $declared_apis ) ) {
				$errors[] = "Extension {$id} shipped PHP source requires undeclared API {$constant}={$actual_version} missing from Booster::extension_declarations().";
			} elseif ( $declared_apis[ $constant ] !== $actual_version ) {
				$errors[] = "Extension {$id} shipped PHP source requires {$constant}={$actual_version}, but Booster::extension_declarations() claims {$declared_apis[ $constant ]}.";
			}
			if ( ! array_key_exists( $constant, $core_apis ) ) {
				$errors[] = "Extension {$id} shipped PHP source requires undefined Core API {$constant}={$actual_version}.";
			} elseif ( $core_apis[ $constant ] !== $actual_version ) {
				$errors[] = "Extension {$id} shipped PHP source requires {$constant}={$actual_version}, but Core provides {$core_apis[ $constant ]}.";
			}
		}

		return $errors;
	}

	/**
	 * @param array<string, int> $actual_apis   Authoritative APIs extracted from the artifact.
	 * @param array<string, int> $declared_apis APIs declared in Booster::extension_declarations().
	 * @param array<string, int> $core_apis     Live Core APIs.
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

		return version_compare( $normalized, $core_floor, '>' )
			? array( "Extension {$id} {$label} ({$raw_version}) exceeds Booster Core floor ({$core_floor})." )
			: array();
	}

	/**
	 * Ensure Composer's real `Composer\Semver\Semver` class is autoloadable from vendor or Composer's PHAR.
	 *
	 * @throws RuntimeException When Composer\Semver cannot be located.
	 */
	private static function ensure_composer_semver_loaded(): void {
		if ( self::$composer_semver_loaded || class_exists( 'Composer\\Semver\\Semver' ) ) {
			self::$composer_semver_loaded = true;
			return;
		}

		$repo_root = dirname( __DIR__ );
		$dir_roots = array(
			$repo_root . '/vendor/composer/semver/src/',
			'/usr/share/php/Composer/Semver/',
		);
		foreach ( $dir_roots as $base_dir ) {
			if ( is_file( $base_dir . 'Semver.php' ) ) {
				self::register_composer_semver_autoloader( $base_dir );
				self::$composer_semver_loaded = true;
				return;
			}
		}

		foreach ( self::discover_composer_binaries() as $binary_path ) {
			$real_path = realpath( $binary_path );
			if ( false === $real_path || ! is_file( $real_path ) || ! is_readable( $real_path ) ) {
				continue;
			}
			try {
				Phar::loadPhar( $real_path );
			} catch ( Throwable ) {
				continue;
			}
			$phar_src = 'phar://' . $real_path . '/vendor/composer/semver/src/';
			if ( is_file( $phar_src . 'Semver.php' ) ) {
				self::register_composer_semver_autoloader( $phar_src );
				self::$composer_semver_loaded = true;
				return;
			}
		}

		throw new RuntimeException( 'Composer\\Semver could not be loaded from vendor or a Composer PHAR on PATH.' );
	}

	/**
	 * Discover candidate Composer PHAR executable paths from `COMPOSER_BINARY` and `PATH`.
	 *
	 * @return list<string>
	 */
	private static function discover_composer_binaries(): array {
		$candidates = array();
		$explicit   = getenv( 'COMPOSER_BINARY' );
		if ( is_string( $explicit ) && '' !== trim( $explicit ) ) {
			$candidates[] = trim( $explicit );
		}

		$path_env = getenv( 'PATH' );
		if ( is_string( $path_env ) && '' !== $path_env ) {
			foreach ( explode( PATH_SEPARATOR, $path_env ) as $dir ) {
				$dir = rtrim( trim( $dir ), '/\\' );
				if ( '' === $dir ) {
					continue;
				}
				$candidates[] = $dir . '/composer';
				$candidates[] = $dir . '/composer.phar';
			}
		}

		return $candidates;
	}

	private static function register_composer_semver_autoloader( string $base_dir ): void {
		spl_autoload_register(
			static function ( string $class_name ) use ( $base_dir ): void {
				$prefix = 'Composer\\Semver\\';
				if ( ! str_starts_with( $class_name, $prefix ) ) {
					return;
				}
				$relative = str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';
				$file     = $base_dir . $relative;
				if ( is_file( $file ) ) {
					require_once $file;
				}
			}
		);
	}

	/**
	 * Download an HTTPS archive into a temporary file, enforcing Booster's byte ceiling and bounded retries.
	 *
	 * @throws RuntimeException When download fails after retries, exceeds byte limit, or returns non-200.
	 */
	private static function download_https_archive( string $id, string $url, int $maximum_bytes ): string {
		if ( ! function_exists( 'curl_init' ) ) {
			throw new RuntimeException( 'PHP cURL extension is required to fetch listed extension release archives.' );
		}

		$last_error = "Extension {$id} archive download failed from {$url}.";
		for ( $attempt = 1; $attempt <= self::DOWNLOAD_MAX_ATTEMPTS; ++$attempt ) {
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

			$bytes_written       = 0;
			$exceeded_byte_limit = false;
			$write_failed        = false;
			try {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt_array -- Standalone CLI verifier enforces HTTPS-only download and byte ceiling directly.
				curl_setopt_array(
					$ch,
					array(
						CURLOPT_FOLLOWLOCATION   => true,
						CURLOPT_MAXREDIRS        => 5,
						CURLOPT_PROTOCOLS        => CURLPROTO_HTTPS,
						CURLOPT_REDIR_PROTOCOLS  => CURLPROTO_HTTPS,
						CURLOPT_CONNECTTIMEOUT   => 15,
						CURLOPT_TIMEOUT          => 120,
						CURLOPT_SSL_VERIFYPEER   => true,
						CURLOPT_SSL_VERIFYHOST   => 2,
						CURLOPT_USERAGENT        => 'ran-booster-listed-extension-verifier',
						CURLOPT_NOPROGRESS       => false,
						CURLOPT_XFERINFOFUNCTION => static function ( mixed $curl_handle, int $download_total, int $downloaded, int $upload_total, int $uploaded ) use ( $maximum_bytes, &$exceeded_byte_limit ): int {
							unset( $curl_handle, $upload_total, $uploaded );
							if ( $download_total > $maximum_bytes || $downloaded > $maximum_bytes ) {
								$exceeded_byte_limit = true;
								return 1;
							}
							return 0;
						},
						CURLOPT_WRITEFUNCTION    => static function ( mixed $curl_handle, string $chunk ) use ( $handle, $maximum_bytes, &$bytes_written, &$exceeded_byte_limit, &$write_failed ): int {
							unset( $curl_handle );
							$length = strlen( $chunk );
							if ( 0 === $length ) {
								return 0;
							}
							if ( $bytes_written + $length > $maximum_bytes ) {
								$exceeded_byte_limit = true;
								return 0;
							}
							// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Stream verified HTTPS payload to private temporary archive file.
							$written = fwrite( $handle, $chunk );
							if ( false === $written || $written !== $length ) {
								$write_failed = true;
								return 0;
							}
							$bytes_written += $written;
							return $written;
						},
					)
				);

				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_exec -- Standalone CLI verifier fetches public release archive.
				$exec_ok = curl_exec( $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- Read exact HTTP status code for fail-closed verification.
				$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_errno -- Capture transport error code for fail-closed retry classification.
				$curl_errno = curl_errno( $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_error -- Capture transport error message without printing credentials.
				$curl_error = curl_error( $ch );
			} finally {
				unset( $ch );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Flush and close temp archive before hashing.
				fclose( $handle );
			}

			if ( true === $exec_ok && ! $exceeded_byte_limit && ! $write_failed && 200 === $status && $bytes_written > 0 ) {
				return $temp_path;
			}
			if ( file_exists( $temp_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove failed or oversized download artifact.
				unlink( $temp_path );
			}
			if ( $exceeded_byte_limit ) {
				throw new RuntimeException( "Extension {$id} archive download exceeded Booster's {$maximum_bytes}-byte limit." );
			}

			$detail     = '' !== $curl_error ? " ({$curl_error})" : '';
			$last_error = "Extension {$id} archive download failed from {$url} with HTTP {$status}{$detail}.";
			if ( $attempt < self::DOWNLOAD_MAX_ATTEMPTS && self::is_retryable_download_failure( true === $exec_ok, $status, false, $curl_errno ) ) {
				usleep( self::DOWNLOAD_RETRY_DELAY_USEC * $attempt );
				continue;
			}

			throw new RuntimeException( $last_error );
		}

		throw new RuntimeException( $last_error );
	}

	/**
	 * Record an API constant comparison check, failing closed on strict `===`/`!==` operand type mismatches.
	 *
	 * @param array<string, int>                       $apis      Accumulated API map.
	 * @param list<string>                             $conflicts Accumulated conflict messages.
	 * @param array{name: string, type: 'int'|'string'}  $api_const Matched API constant and effective type.
	 * @param array{value: int, type: 'int'|'string'}    $operand   Matched version operand and effective type.
	 */
	private static function record_comparison_api_check(
		array &$apis,
		array &$conflicts,
		array $api_const,
		array $operand,
		string $operator,
		bool $is_strict
	): void {
		if ( $is_strict && $api_const['type'] !== $operand['type'] ) {
			$conflicts[] = "strict comparison '{$operator}' for {$api_const['name']} has mismatched operand types ({$api_const['type']} vs {$operand['type']}); strict check cannot match Core's integer constant.";
			return;
		}
		self::record_api_check( $apis, $conflicts, $api_const['name'], $operand['value'] );
	}

	/**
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
	 * @param list<string> $arguments CLI arguments after script name.
	 * @return array{allowlist_path: string, core_apis_json: string|null, core_version: string|null, declarations_json: string|null, fixture_map_path: string|null}
	 */
	private static function parse_arguments( array $arguments, string $repo_root ): array {
		$options = array(
			'allowlist_path'    => $repo_root . '/scripts/listed-extension-compat-allowlist.json',
			'core_apis_json'    => null,
			'core_version'      => null,
			'declarations_json' => null,
			'fixture_map_path'  => null,
		);
		$flags   = array(
			'--allowlist='         => 'allowlist_path',
			'--fixture-map='       => 'fixture_map_path',
			'--core-version='      => 'core_version',
			'--core-apis-json='    => 'core_apis_json',
			'--declarations-json=' => 'declarations_json',
		);

		foreach ( $arguments as $argument ) {
			$matched = false;
			foreach ( $flags as $prefix => $key ) {
				if ( str_starts_with( $argument, $prefix ) ) {
					$options[ $key ] = substr( $argument, strlen( $prefix ) );
					$matched         = true;
					break;
				}
			}
			if ( ! $matched ) {
				throw new RuntimeException( "Unsupported argument: {$argument}" );
			}
		}
		if ( '' === $options['allowlist_path'] ) {
			throw new RuntimeException( '--allowlist requires a non-empty file path.' );
		}

		return $options;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function load_core_declarations( string $repo_root ): array {
		require_once $repo_root . '/RAN/Booster.php';
		return \RAN\Booster::extension_declarations( false );
	}

	/**
	 * Register minimal PSR-4 autoloaders for Core `RAN\` and bundled `RAN\UpdaterSupport\V1\`.
	 *
	 * Probes both a Composer checkout and the installed release-candidate archive paths used in CI.
	 */
	private static function register_core_autoloader( string $repo_root ): void {
		$support_roots = array(
			$repo_root . '/vendor/rocketsarenostalgic/updater-support/src/',
			$repo_root . '/build/wordpress/wp-content/plugins/ran-booster/vendor/rocketsarenostalgic/updater-support/src/',
			$repo_root . '/build/ran-booster-installed-readback/ran-booster/vendor/rocketsarenostalgic/updater-support/src/',
		);

		spl_autoload_register(
			static function ( string $class_name ) use ( $repo_root, $support_roots ): void {
				$support_prefix = 'RAN\\UpdaterSupport\\V1\\';
				if ( str_starts_with( $class_name, $support_prefix ) ) {
					$relative = str_replace( '\\', '/', substr( $class_name, strlen( $support_prefix ) ) ) . '.php';
					foreach ( $support_roots as $base_dir ) {
						if ( is_file( $base_dir . $relative ) ) {
							require_once $base_dir . $relative;
							return;
						}
					}
					return;
				}
				if ( str_starts_with( $class_name, 'RAN\\' ) ) {
					$file = $repo_root . '/RAN/' . str_replace( '\\', '/', substr( $class_name, 4 ) ) . '.php';
					if ( is_file( $file ) ) {
						require_once $file;
					}
				}
			}
		);

		if ( ! class_exists( ArchiveSafety::class ) || ! class_exists( WordPressHeaders::class ) || ! class_exists( PackageArtifactLimit::class ) ) {
			throw new RuntimeException( 'Required Booster archive-safety classes (ArchiveSafety, WordPressHeaders, PackageArtifactLimit) could not be loaded.' );
		}
	}

	/**
	 * @param array<string, non-empty-list<string>> $headers Parsed header map.
	 */
	private static function single_header_value( array $headers, string $key ): string {
		$values = $headers[ $key ] ?? array();

		return 1 === count( $values ) ? $values[0] : '';
	}

	/**
	 * @return array<string, string>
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
	 * @return array<string, int>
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
	 * @return list<array<string, mixed>>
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

	private static function decode_json_file( string $path, string $label ): mixed {
		$bytes = self::read_file_bytes( $path, $label );
		try {
			return json_decode( $bytes, true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			throw new RuntimeException( "Invalid JSON in {$label}: {$exception->getMessage()}." );
		}
	}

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
		return is_array( $parts ) && 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) && is_string( $parts['host'] ?? null ) && '' !== $parts['host'];
	}

	/**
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
			} elseif ( ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				$result[] = array(
					'id'   => $token[0],
					'text' => $token[1],
				);
			}
		}

		return $result;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function extract_namespace( array $tokens ): string {
		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_NAMESPACE === $tokens[ $i ]['id'] && isset( $tokens[ $i + 1 ] ) && self::is_class_name_token( $tokens[ $i + 1 ] ) ) {
				return ltrim( $tokens[ $i + 1 ]['text'], '\\' );
			}
		}

		return '';
	}

	/**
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
			if ( null === $next || '(' === $next['text'] || ! self::is_class_name_token( $next ) ) {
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
	 * Parse a single top-level `use` statement at `$tokens[$use_index]` for function imports,
	 * supporting `use function ...;`, `use function Prefix\{...};`, and mixed group
	 * `use Prefix\{function ...};` declarations.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens    Significant tokens.
	 * @param int                                     $use_index Index of the `T_USE` token.
	 * @return array{imports: array<string, string>, end_index: int}|null
	 */
	private static function parse_use_function_imports_statement( array $tokens, int $use_index ): ?array {
		$count = count( $tokens );
		if ( ! isset( $tokens[ $use_index ] ) || T_USE !== $tokens[ $use_index ]['id'] ) {
			return null;
		}
		$next = $tokens[ $use_index + 1 ] ?? null;
		if ( null === $next || '(' === $next['text'] ) {
			return null;
		}

		/** @var array<string, string> $imports */
		$imports = array();
		if ( T_FUNCTION === $next['id'] ) {
			$cursor = $use_index + 2;
			while ( $cursor < $count && ';' !== $tokens[ $cursor ]['text'] ) {
				if ( ! self::is_class_name_token( $tokens[ $cursor ] ) ) {
					++$cursor;
					continue;
				}
				$name       = ltrim( $tokens[ $cursor ]['text'], '\\' );
				$group_open = null;
				if ( isset( $tokens[ $cursor + 1 ] ) && '{' === $tokens[ $cursor + 1 ]['text'] ) {
					$group_open = $cursor + 1;
				} elseif (
					isset( $tokens[ $cursor + 1 ], $tokens[ $cursor + 2 ] )
					&& T_NS_SEPARATOR === $tokens[ $cursor + 1 ]['id']
					&& '{' === $tokens[ $cursor + 2 ]['text']
				) {
					$group_open = $cursor + 2;
				}
				if ( null !== $group_open ) {
					$group_close = self::find_matching_delimiter( $tokens, $group_open, '{', '}' );
					if ( null === $group_close ) {
						break;
					}
					$prefix = rtrim( $name, '\\' ) . '\\';
					for ( $g = $group_open + 1; $g < $group_close; $g++ ) {
						if ( ! self::is_class_name_token( $tokens[ $g ] ) ) {
							continue;
						}
						$fqfn  = $prefix . ltrim( $tokens[ $g ]['text'], '\\' );
						$alias = str_contains( $fqfn, '\\' ) ? substr( $fqfn, (int) strrpos( $fqfn, '\\' ) + 1 ) : $fqfn;
						if ( $g + 2 < $group_close && T_AS === $tokens[ $g + 1 ]['id'] && T_STRING === $tokens[ $g + 2 ]['id'] ) {
							$alias = $tokens[ $g + 2 ]['text'];
							$g    += 2;
						}
						$imports[ strtolower( $alias ) ] = strtolower( $fqfn );
					}
					$cursor = $group_close + 1;
					continue;
				}

				$alias = str_contains( $name, '\\' ) ? substr( $name, (int) strrpos( $name, '\\' ) + 1 ) : $name;
				if ( isset( $tokens[ $cursor + 2 ] ) && T_AS === $tokens[ $cursor + 1 ]['id'] && T_STRING === $tokens[ $cursor + 2 ]['id'] ) {
					$alias   = $tokens[ $cursor + 2 ]['text'];
					$cursor += 2;
				}
				$imports[ strtolower( $alias ) ] = strtolower( $name );
				++$cursor;
			}

			return array(
				'imports'   => $imports,
				'end_index' => min( $cursor, $count - 1 ),
			);
		}

		// Mixed group `use Prefix\{function foo [as bar], const BAZ, Qux};`.
		if (
			self::is_class_name_token( $next )
			&& isset( $tokens[ $use_index + 2 ], $tokens[ $use_index + 3 ] )
			&& T_NS_SEPARATOR === $tokens[ $use_index + 2 ]['id']
			&& '{' === $tokens[ $use_index + 3 ]['text']
		) {
			$group_open  = $use_index + 3;
			$group_close = self::find_matching_delimiter( $tokens, $group_open, '{', '}' );
			if ( null !== $group_close ) {
				$prefix = rtrim( ltrim( $next['text'], '\\' ), '\\' ) . '\\';
				for ( $g = $group_open + 1; $g < $group_close; $g++ ) {
					if ( T_FUNCTION !== $tokens[ $g ]['id'] || $g + 1 >= $group_close || ! self::is_class_name_token( $tokens[ $g + 1 ] ) ) {
						continue;
					}
					$fqfn  = $prefix . ltrim( $tokens[ $g + 1 ]['text'], '\\' );
					$alias = str_contains( $fqfn, '\\' ) ? substr( $fqfn, (int) strrpos( $fqfn, '\\' ) + 1 ) : $fqfn;
					++$g;
					if ( $g + 2 < $group_close && T_AS === $tokens[ $g + 1 ]['id'] && T_STRING === $tokens[ $g + 2 ]['id'] ) {
						$alias = $tokens[ $g + 2 ]['text'];
						$g    += 2;
					}
					$imports[ strtolower( $alias ) ] = strtolower( $fqfn );
				}
				$end_index = isset( $tokens[ $group_close + 1 ] ) && ';' === $tokens[ $group_close + 1 ]['text']
					? $group_close + 1
					: $group_close;

				return array(
					'imports'   => $imports,
					'end_index' => $end_index,
				);
			}
		}

		return null;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return array<string, string> Lowercased alias => lowercased FQFN.
	 */
	private static function extract_use_function_imports( array $tokens ): array {
		$imports = array();
		$scope   = self::create_scope_state();
		$count   = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$skip_end = self::skip_non_executed_declaration_end( $tokens, $i );
			if ( null !== $skip_end ) {
				$i = $skip_end;
				continue;
			}
			if ( self::is_namespace_top_level( $scope ) && T_USE === $tokens[ $i ]['id'] ) {
				$parsed = self::parse_use_function_imports_statement( $tokens, $i );
				if ( null !== $parsed ) {
					$imports = array_merge( $imports, $parsed['imports'] );
					$i       = $parsed['end_index'];
					continue;
				}
			}
			self::advance_scope_state( $tokens, $i, $scope );
		}

		return $imports;
	}

	/**
	 * @param array{id: int|null, text: string} $token Token record.
	 */
	private static function is_class_name_token( array $token ): bool {
		return in_array( $token['id'], array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ), true );
	}

	/**
	 * @param array{id: int|null, text: string} $token Token record.
	 */
	private static function is_class_reference_token( array $token ): bool {
		return self::is_class_name_token( $token ) || T_STATIC === $token['id'];
	}

	/**
	 * @param array{id: int|null, text: string} $token Token record.
	 */
	private static function is_global_function_token( array $token, string $name ): bool {
		$lower = strtolower( $token['text'] );
		return ( T_STRING === $token['id'] && $name === $lower )
			|| ( T_NAME_FULLY_QUALIFIED === $token['id'] && '\\' . $name === $lower );
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function is_hook_registration_call( array $tokens, int $index ): bool {
		if ( ! isset( $tokens[ $index ], $tokens[ $index + 1 ] ) || '(' !== $tokens[ $index + 1 ]['text'] ) {
			return false;
		}
		if ( self::is_first_class_callable_parens( $tokens, $index + 1 ) ) {
			return false;
		}
		if ( ! self::is_global_function_token( $tokens[ $index ], 'add_action' ) && ! self::is_global_function_token( $tokens[ $index ], 'add_filter' ) ) {
			return false;
		}

		return 0 === $index || ! in_array( $tokens[ $index - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION ), true );
	}

	/**
	 * Return true when `(` at `$open_index` begins PHP's first-class callable syntax `(...)`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function is_first_class_callable_parens( array $tokens, int $open_index ): bool {
		return isset( $tokens[ $open_index ], $tokens[ $open_index + 1 ], $tokens[ $open_index + 2 ] )
			&& '(' === $tokens[ $open_index ]['text']
			&& T_ELLIPSIS === $tokens[ $open_index + 1 ]['id']
			&& ')' === $tokens[ $open_index + 2 ]['text'];
	}

	/**
	 * Return true when a first-class callable expression spanning `$expr_start .. ($fcc_open + 2)`
	 * is immediately invoked via `(...)()` or `((...))()`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function is_immediately_invoked_first_class_callable( array $tokens, int $expr_start, int $fcc_open ): bool {
		if ( ! self::is_first_class_callable_parens( $tokens, $fcc_open ) ) {
			return false;
		}
		$left  = $expr_start;
		$right = $fcc_open + 2;
		while (
			$left > 0
			&& '(' === $tokens[ $left - 1 ]['text']
			&& self::is_grouping_open_paren( $tokens, $left - 1 )
			&& isset( $tokens[ $right + 1 ] )
			&& ')' === $tokens[ $right + 1 ]['text']
		) {
			--$left;
			++$right;
		}

		return isset( $tokens[ $right + 1 ] )
			&& '(' === $tokens[ $right + 1 ]['text']
			&& ! self::is_first_class_callable_parens( $tokens, $right + 1 );
	}

	/**
	 * @param array<string, string> $imports Use-import map.
	 */
	private static function resolve_class_fqcn(
		string $raw_name,
		string $namespace_prefix,
		array $imports,
		?string $self_fqcn = null,
		?string $self_short = null
	): ?string {
		$lower = strtolower( $raw_name );
		if ( in_array( $lower, array( 'self', 'static' ), true ) || ( null !== $self_short && strtolower( $self_short ) === $lower ) ) {
			return $self_fqcn;
		}
		if ( 'parent' === $lower ) {
			return null;
		}
		if ( str_starts_with( $raw_name, '\\' ) ) {
			return strtolower( ltrim( $raw_name, '\\' ) );
		}
		$first = str_contains( $raw_name, '\\' ) ? substr( $raw_name, 0, (int) strpos( $raw_name, '\\' ) ) : $raw_name;
		if ( isset( $imports[ $first ] ) ) {
			$rest = str_contains( $raw_name, '\\' ) ? substr( $raw_name, (int) strpos( $raw_name, '\\' ) ) : '';
			return strtolower( $imports[ $first ] . $rest );
		}

		return strtolower( '' !== $namespace_prefix ? $namespace_prefix . '\\' . $raw_name : $raw_name );
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function find_next_char( array $tokens, int $start, string $target ): ?int {
		$count = count( $tokens );
		for ( $i = $start; $i < $count; $i++ ) {
			if ( $target === $tokens[ $i ]['text'] ) {
				return $i;
			}
		}

		return null;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function find_matching_delimiter( array $tokens, int $open_index, string $open_char, string $close_char ): ?int {
		$depth = 0;
		$count = count( $tokens );
		for ( $i = $open_index; $i < $count; $i++ ) {
			$text = $tokens[ $i ]['text'];
			if ( $open_char === $text || ( '{' === $open_char && in_array( $tokens[ $i ]['id'], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				++$depth;
			} elseif ( $close_char === $text ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}

		return null;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function find_matching_open_delimiter( array $tokens, int $close_index, string $open_char, string $close_char ): ?int {
		$depth = 0;
		for ( $i = $close_index; $i >= 0; --$i ) {
			$text = $tokens[ $i ]['text'];
			if ( $close_char === $text ) {
				++$depth;
			} elseif ( $open_char === $text || ( '{' === $open_char && in_array( $tokens[ $i ]['id'], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
				--$depth;
				if ( 0 === $depth ) {
					return $i;
				}
			}
		}

		return null;
	}

	/**
	 * Split a call argument token slice by top-level commas (outside nested `()`, `[]`, `{}`).
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Tokens inside a call's `(...)`.
	 * @return list<list<array{id: int|null, text: string}>>
	 */
	private static function split_top_level_arguments( array $tokens ): array {
		$args    = array();
		$current = array();
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;

		foreach ( $tokens as $token ) {
			$text = $token['text'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				$paren = max( 0, $paren - 1 );
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				$bracket = max( 0, $bracket - 1 );
			} elseif ( '{' === $text || in_array( $token['id'], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				$brace = max( 0, $brace - 1 );
			} elseif ( ',' === $text && 0 === $paren && 0 === $bracket && 0 === $brace ) {
				$args[]  = $current;
				$current = array();
				continue;
			}
			$current[] = $token;
		}
		if ( array() !== $current ) {
			$args[] = $current;
		}

		return $args;
	}

	/**
	 * Extract the executable body tokens of an anonymous `function` or `fn` expression slice, or null if not a closure.
	 *
	 * @param list<array{id: int|null, text: string}> $expr_tokens Expression tokens.
	 * @return list<array{id: int|null, text: string}>|null
	 */
	private static function extract_closure_body_tokens( array $expr_tokens ): ?array {
		$expr = self::unwrap_parenthesized_tokens( $expr_tokens );
		$idx  = isset( $expr[0] ) && T_STATIC === $expr[0]['id'] ? 1 : 0;
		if ( ! isset( $expr[ $idx ] ) ) {
			return null;
		}

		$count = count( $expr );
		if ( T_FUNCTION === $expr[ $idx ]['id'] ) {
			$braces = self::find_anonymous_closure_braces( $expr, $idx );
			if ( null === $braces || $count - 1 !== $braces[1] ) {
				return null;
			}

			return array_slice( $expr, $braces[0] + 1, $braces[1] - $braces[0] - 1 );
		}

		if ( T_FN === $expr[ $idx ]['id'] ) {
			$cursor = $idx + 1;
			if ( isset( $expr[ $cursor ] ) && '&' === $expr[ $cursor ]['text'] ) {
				++$cursor;
			}
			if ( ! isset( $expr[ $cursor ] ) || '(' !== $expr[ $cursor ]['text'] ) {
				return null;
			}
			$params_close = self::find_matching_delimiter( $expr, $cursor, '(', ')' );
			if ( null === $params_close ) {
				return null;
			}
			for ( $j = $params_close + 1; $j < $count; $j++ ) {
				if ( T_DOUBLE_ARROW === $expr[ $j ]['id'] ) {
					return array_slice( $expr, $j + 1 );
				}
			}
		}

		return null;
	}

	/**
	 * Find `[open_brace_index, close_brace_index]` of an anonymous `function (...) { ... }` closure.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens   Significant tokens.
	 * @param int                                     $fn_index Index of the `T_FUNCTION` token.
	 * @return array{0: int, 1: int}|null
	 */
	private static function find_anonymous_closure_braces( array $tokens, int $fn_index ): ?array {
		$cursor = $fn_index + 1;
		if ( isset( $tokens[ $cursor ] ) && '&' === $tokens[ $cursor ]['text'] ) {
			++$cursor;
		}
		if ( ! isset( $tokens[ $cursor ] ) || '(' !== $tokens[ $cursor ]['text'] ) {
			return null;
		}
		$params_close = self::find_matching_delimiter( $tokens, $cursor, '(', ')' );
		if ( null === $params_close ) {
			return null;
		}
		$cursor = $params_close + 1;
		if ( isset( $tokens[ $cursor ], $tokens[ $cursor + 1 ] ) && T_USE === $tokens[ $cursor ]['id'] && '(' === $tokens[ $cursor + 1 ]['text'] ) {
			$use_close = self::find_matching_delimiter( $tokens, $cursor + 1, '(', ')' );
			if ( null === $use_close ) {
				return null;
			}
			$cursor = $use_close + 1;
		}
		$open_brace  = self::find_next_char( $tokens, $cursor, '{' );
		$close_brace = null !== $open_brace ? self::find_matching_delimiter( $tokens, $open_brace, '{', '}' ) : null;

		return null !== $open_brace && null !== $close_brace ? array( $open_brace, $close_brace ) : null;
	}

	/**
	 * Find the closing `}` index of an anonymous `function (...) { ... }` closure.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens   Significant tokens.
	 * @param int                                     $fn_index Index of the `T_FUNCTION` token.
	 */
	private static function skip_anonymous_closure_end( array $tokens, int $fn_index ): ?int {
		$braces = self::find_anonymous_closure_braces( $tokens, $fn_index );

		return null !== $braces ? $braces[1] : null;
	}

	/**
	 * Find the last token index belonging to an arrow function `fn (...) => <expr>`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens   Significant tokens.
	 * @param int                                     $fn_index Index of the `T_FN` token.
	 */
	private static function skip_arrow_function_end( array $tokens, int $fn_index ): ?int {
		$count  = count( $tokens );
		$cursor = $fn_index + 1;
		if ( isset( $tokens[ $cursor ] ) && '&' === $tokens[ $cursor ]['text'] ) {
			++$cursor;
		}
		if ( ! isset( $tokens[ $cursor ] ) || '(' !== $tokens[ $cursor ]['text'] ) {
			return null;
		}
		$params_close = self::find_matching_delimiter( $tokens, $cursor, '(', ')' );
		if ( null === $params_close ) {
			return null;
		}
		$arrow_idx = null;
		for ( $j = $params_close + 1; $j < $count; $j++ ) {
			if ( T_DOUBLE_ARROW === $tokens[ $j ]['id'] ) {
				$arrow_idx = $j;
				break;
			}
		}
		if ( null === $arrow_idx ) {
			return null;
		}

		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$ternary = 0;
		for ( $j = $arrow_idx + 1; $j < $count; $j++ ) {
			$text = $tokens[ $j ]['text'];
			$id   = $tokens[ $j ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				if ( 0 === $paren ) {
					return $j - 1;
				}
				--$paren;
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				if ( 0 === $bracket ) {
					return $j - 1;
				}
				--$bracket;
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				if ( 0 === $brace ) {
					return $j - 1;
				}
				--$brace;
			} elseif ( 0 === $paren && 0 === $bracket && 0 === $brace ) {
				if ( '?' === $text ) {
					++$ternary;
				} elseif ( ':' === $text ) {
					if ( $ternary > 0 ) {
						--$ternary;
					} else {
						return $j - 1;
					}
				} elseif ( ';' === $text || ',' === $text || T_CLOSE_TAG === $id ) {
					return $j - 1;
				}
			}
		}

		return $count - 1;
	}

	/**
	 * Return true when `(` at `$open_index` begins a grouping parenthesis rather than a call or control construct.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 */
	private static function is_grouping_open_paren( array $tokens, int $open_index ): bool {
		if ( ! isset( $tokens[ $open_index ] ) || '(' !== $tokens[ $open_index ]['text'] ) {
			return false;
		}
		if ( 0 === $open_index ) {
			return true;
		}
		$prev = $tokens[ $open_index - 1 ];
		if ( in_array( $prev['text'], array( ')', ']', '+', '-', '*', '/', '%', '.' ), true ) ) {
			return false;
		}

		return ! in_array(
			$prev['id'],
			array(
				T_STRING,
				T_NAME_QUALIFIED,
				T_NAME_FULLY_QUALIFIED,
				T_NAME_RELATIVE,
				T_VARIABLE,
				T_ARRAY,
				T_ISSET,
				T_EMPTY,
				T_UNSET,
				T_EVAL,
				T_FN,
				T_FUNCTION,
				T_LIST,
				T_MATCH,
				T_IF,
				T_ELSEIF,
				T_WHILE,
				T_FOR,
				T_FOREACH,
				T_SWITCH,
				T_CATCH,
				T_DECLARE,
				T_POW,
			),
			true
		);
	}

	/**
	 * Strip arbitrary balanced outer grouping parentheses `(...)` from an expression token slice.
	 *
	 * @param list<array{id: int|null, text: string}> $slice Expression tokens.
	 * @return list<array{id: int|null, text: string}>
	 */
	private static function unwrap_parenthesized_tokens( array $slice ): array {
		$length = count( $slice );
		while ( $length >= 2 && '(' === $slice[0]['text'] && ')' === $slice[ $length - 1 ]['text'] ) {
			$close = self::find_matching_delimiter( $slice, 0, '(', ')' );
			if ( $length - 1 !== $close ) {
				break;
			}
			$slice  = array_slice( $slice, 1, -1 );
			$length = count( $slice );
		}

		return $slice;
	}

	/**
	 * @param array{id: int|null, text: string} $token Token record.
	 */
	private static function is_comparison_operator( array $token ): bool {
		return in_array(
			$token['id'],
			array( T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL ),
			true
		) || in_array( $token['text'], array( '<', '>' ), true );
	}

	/**
	 * Return true when `$token` terminates a top-level comparison operand expression.
	 *
	 * @param array{id: int|null, text: string} $token Token record.
	 */
	private static function is_comparison_expression_delimiter( array $token ): bool {
		if ( in_array( $token['text'], array( ';', '{', '}', ',', '?', ':', '=', '<', '>' ), true ) ) {
			return true;
		}

		return in_array(
			$token['id'],
			array(
				T_OPEN_TAG,
				T_OPEN_TAG_WITH_ECHO,
				T_CLOSE_TAG,
				T_INLINE_HTML,
				T_BOOLEAN_AND,
				T_BOOLEAN_OR,
				T_LOGICAL_AND,
				T_LOGICAL_OR,
				T_LOGICAL_XOR,
				T_COALESCE,
				T_DOUBLE_ARROW,
				T_RETURN,
				T_ECHO,
				T_PRINT,
				T_THROW,
				T_YIELD,
				T_YIELD_FROM,
				T_CASE,
				T_DEFAULT,
				T_IF,
				T_ELSEIF,
				T_ELSE,
				T_WHILE,
				T_FOR,
				T_FOREACH,
				T_SWITCH,
				T_DO,
				T_TRY,
				T_CATCH,
				T_FINALLY,
				T_ENDIF,
				T_ENDWHILE,
				T_ENDFOR,
				T_ENDFOREACH,
				T_ENDSWITCH,
				T_BREAK,
				T_CONTINUE,
				T_IS_IDENTICAL,
				T_IS_NOT_IDENTICAL,
				T_IS_EQUAL,
				T_IS_NOT_EQUAL,
				T_IS_SMALLER_OR_EQUAL,
				T_IS_GREATER_OR_EQUAL,
				T_SPACESHIP,
			),
			true
		) || self::is_compound_assignment_operator( $token );
	}

	/**
	 * Extract the full left-hand expression preceding comparison operator `$op`, bounded by
	 * statement, block, logical, ternary, assignment, or unmatched grouping delimiters.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return list<array{id: int|null, text: string}>
	 */
	private static function extract_comparison_expression_before( array $tokens, int $op ): array {
		$paren   = 0;
		$bracket = 0;
		$start   = 0;

		for ( $i = $op - 1; $i >= 0; $i-- ) {
			$text = $tokens[ $i ]['text'];
			if ( ')' === $text ) {
				++$paren;
			} elseif ( '(' === $text ) {
				if ( 0 === $paren ) {
					$start = $i + 1;
					break;
				}
				--$paren;
			} elseif ( ']' === $text ) {
				++$bracket;
			} elseif ( '[' === $text ) {
				if ( 0 === $bracket ) {
					$start = $i + 1;
					break;
				}
				--$bracket;
			} elseif ( 0 === $paren && 0 === $bracket && self::is_comparison_expression_delimiter( $tokens[ $i ] ) ) {
				$start = $i + 1;
				break;
			}
		}

		return $op > $start ? array_slice( $tokens, $start, $op - $start ) : array();
	}

	/**
	 * Extract the full right-hand expression following comparison operator `$op`, bounded by
	 * statement, logical, ternary, assignment, or unmatched grouping delimiters.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return list<array{id: int|null, text: string}>
	 */
	private static function extract_comparison_expression_after( array $tokens, int $op ): array {
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$count   = count( $tokens );
		$end     = $count - 1;

		for ( $i = $op + 1; $i < $count; $i++ ) {
			$text = $tokens[ $i ]['text'];
			$id   = $tokens[ $i ]['id'];
			if ( '(' === $text ) {
				++$paren;
			} elseif ( ')' === $text ) {
				if ( 0 === $paren ) {
					$end = $i - 1;
					break;
				}
				--$paren;
			} elseif ( '[' === $text ) {
				++$bracket;
			} elseif ( ']' === $text ) {
				if ( 0 === $bracket ) {
					$end = $i - 1;
					break;
				}
				--$bracket;
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				if ( 0 === $brace ) {
					$end = $i - 1;
					break;
				}
				--$brace;
			} elseif ( 0 === $paren && 0 === $bracket && 0 === $brace && self::is_comparison_expression_delimiter( $tokens[ $i ] ) ) {
				$end = $i - 1;
				break;
			}
		}

		return $end > $op ? array_slice( $tokens, $op + 1, $end - $op ) : array();
	}

	/**
	 * Return the API constant name when `$slice` directly references a `RAN_BOOSTER_*_API_VERSION`
	 * constant outside any inner comparison sub-expression or verifiable `version_compare(...)` call
	 * that is validated independently by `extract_api_checks_from_tokens()`.
	 *
	 * @param list<array{id: int|null, text: string}> $slice     Expression tokens.
	 * @param array<string, int>                      $constants Local integer constants.
	 */
	private static function find_direct_api_constant_reference_in_tokens( array $slice, array $constants ): ?string {
		$count = count( $slice );
		if ( 0 === $count ) {
			return null;
		}

		/** @var array<int, bool> $covered */
		$covered = array();

		for ( $i = 0; $i < $count; $i++ ) {
			if ( self::is_comparison_operator( $slice[ $i ] ) || T_SPACESHIP === $slice[ $i ]['id'] ) {
				$lhs_len = count( self::extract_comparison_expression_before( $slice, $i ) );
				$rhs_len = count( self::extract_comparison_expression_after( $slice, $i ) );
				$start   = $i - $lhs_len;
				$end     = $i + $rhs_len;
				for ( $j = $start; $j <= $end; $j++ ) {
					$covered[ $j ] = true;
				}
				continue;
			}

			if (
				self::is_global_function_token( $slice[ $i ], 'version_compare' )
				&& ( 0 === $i || ! in_array( $slice[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION ), true ) )
				&& isset( $slice[ $i + 1 ] )
				&& '(' === $slice[ $i + 1 ]['text']
			) {
				$close = self::find_matching_delimiter( $slice, $i + 1, '(', ')' );
				if (
					null !== $close
					&& self::is_verifiable_version_compare_call( array_slice( $slice, $i, $close - $i + 1 ), $constants )
				) {
					for ( $j = $i; $j <= $close; $j++ ) {
						$covered[ $j ] = true;
					}
				}
			}
		}

		if ( array() === $covered ) {
			return self::find_api_constant_reference_in_tokens( $slice );
		}

		$uncovered = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$uncovered[] = isset( $covered[ $i ] )
				? array(
					'id'   => null,
					'text' => ';',
				)
				: $slice[ $i ];
		}

		return self::find_api_constant_reference_in_tokens( $uncovered );
	}

	/**
	 * Return the API constant name when `$slice` contains any bare, qualified, or `constant(...)`
	 * reference to a `RAN_BOOSTER_*_API_VERSION` constant.
	 *
	 * @param list<array{id: int|null, text: string}> $slice Expression tokens.
	 */
	private static function find_api_constant_reference_in_tokens( array $slice ): ?string {
		$count = count( $slice );
		for ( $i = 0; $i < $count; $i++ ) {
			$prev = $i > 0 ? $slice[ $i - 1 ] : null;
			$next = $slice[ $i + 1 ] ?? null;
			$bare = self::match_bare_api_constant( $slice[ $i ], $prev );
			if (
				null !== $bare
				&& ( null === $next || '(' !== $next['text'] )
				&& ( null === $prev || T_CONST !== $prev['id'] )
			) {
				return $bare;
			}

			if (
				in_array( $slice[ $i ]['id'], array( T_NAME_QUALIFIED, T_NAME_RELATIVE ), true )
				&& ( null === $next || '(' !== $next['text'] )
				&& ( null === $prev || T_CONST !== $prev['id'] )
			) {
				$slash_pos = strrpos( $slice[ $i ]['text'], '\\' );
				$tail      = false !== $slash_pos ? substr( $slice[ $i ]['text'], $slash_pos + 1 ) : $slice[ $i ]['text'];
				if ( 1 === preg_match( self::API_CONSTANT_PATTERN, $tail ) ) {
					return $tail;
				}
			}

			if (
				self::is_global_function_token( $slice[ $i ], 'constant' )
				&& ( null === $prev || ! in_array( $prev['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION ), true ) )
				&& null !== $next
				&& '(' === $next['text']
			) {
				$close = self::find_matching_delimiter( $slice, $i + 1, '(', ')' );
				if ( null !== $close ) {
					for ( $j = $i + 2; $j < $close; $j++ ) {
						if ( T_CONSTANT_ENCAPSED_STRING === $slice[ $j ]['id'] ) {
							$name = self::unquote_php_string( $slice[ $j ]['text'] );
							if ( null !== $name && 1 === preg_match( self::API_CONSTANT_PATTERN, $name ) ) {
								return $name;
							}
						}
					}
				}
			}
		}

		return null;
	}

	/**
	 * Return true when `$slice` is a standalone `version_compare(...)` call whose first two arguments
	 * resolve to a verifiable API constant and version literal pair.
	 *
	 * @param list<array{id: int|null, text: string}> $slice     Expression tokens.
	 * @param array<string, int>                      $constants Local integer constants.
	 */
	private static function is_verifiable_version_compare_call( array $slice, array $constants ): bool {
		$expr  = self::unwrap_parenthesized_tokens( $slice );
		$count = count( $expr );
		if (
			$count < 4
			|| ! self::is_global_function_token( $expr[0], 'version_compare' )
			|| '(' !== $expr[1]['text']
			|| self::find_matching_delimiter( $expr, 1, '(', ')' ) !== $count - 1
		) {
			return false;
		}
		$args = self::split_top_level_arguments( array_slice( $expr, 2, $count - 3 ) );
		if ( count( $args ) < 2 ) {
			return false;
		}

		return ( null !== self::match_api_constant_tokens( $args[0] ) && null !== self::match_version_operand_tokens( $args[1], $constants ) )
			|| ( null !== self::match_version_operand_tokens( $args[0], $constants ) && null !== self::match_api_constant_tokens( $args[1] ) );
	}

	/**
	 * Strip balanced outer parentheses and scalar casts `(int)`/`(string)` from an operand slice,
	 * preserving the outermost effective cast type (`'int'` or `'string'`), if any.
	 *
	 * @param list<array{id: int|null, text: string}> $slice Operand tokens.
	 * @return array{tokens: list<array{id: int|null, text: string}>, cast: 'int'|'string'|null}
	 */
	private static function normalize_operand_tokens( array $slice ): array {
		$outermost_cast = null;
		$after          = count( $slice );
		do {
			$before = $after;
			$slice  = self::unwrap_parenthesized_tokens( $slice );
			while ( isset( $slice[0] ) && in_array( $slice[0]['id'], array( T_INT_CAST, T_STRING_CAST ), true ) ) {
				if ( null === $outermost_cast ) {
					$outermost_cast = T_STRING_CAST === $slice[0]['id'] ? 'string' : 'int';
				}
				$slice = array_slice( $slice, 1 );
			}
			$after = count( $slice );
		} while ( $after < $before && $after > 0 );

		return array(
			'tokens' => $slice,
			'cast'   => $outermost_cast,
		);
	}

	/**
	 * Match an API constant reference (`RAN_BOOSTER_*_API_VERSION` or `constant('RAN_BOOSTER_*_API_VERSION')`)
	 * and its effective scalar type (`'int'` by default or `'string'` when cast with `(string)`).
	 *
	 * @param list<array{id: int|null, text: string}> $slice Operand tokens.
	 * @return array{name: string, type: 'int'|'string'}|null
	 */
	private static function match_api_constant_tokens( array $slice ): ?array {
		$normalized     = self::normalize_operand_tokens( $slice );
		$tokens         = $normalized['tokens'];
		$effective_type = $normalized['cast'] ?? 'int';
		$count          = count( $tokens );
		if ( 1 === $count ) {
			$name = self::match_bare_api_constant( $tokens[0], null );
			return null !== $name ? array(
				'name' => $name,
				'type' => $effective_type,
			) : null;
		}
		if (
			$count >= 4
			&& self::is_global_function_token( $tokens[0], 'constant' )
			&& '(' === $tokens[1]['text']
			&& ')' === $tokens[ $count - 1 ]['text']
			&& self::find_matching_delimiter( $tokens, 1, '(', ')' ) === $count - 1
		) {
			$arg = self::unwrap_parenthesized_tokens( array_slice( $tokens, 2, -1 ) );
			if ( 1 === count( $arg ) && T_CONSTANT_ENCAPSED_STRING === $arg[0]['id'] ) {
				$name = self::unquote_php_string( $arg[0]['text'] );
				return null !== $name && 1 === preg_match( self::API_CONSTANT_PATTERN, $name ) ? array(
					'name' => $name,
					'type' => $effective_type,
				) : null;
			}
		}

		return null;
	}

	/**
	 * @param array{id: int|null, text: string}      $token      Candidate constant token.
	 * @param array{id: int|null, text: string}|null $prev_token Immediately preceding token, if any.
	 */
	private static function match_bare_api_constant( array $token, ?array $prev_token ): ?string {
		if ( ! in_array( $token['id'], array( T_STRING, T_NAME_FULLY_QUALIFIED ), true ) ) {
			return null;
		}
		if ( T_STRING === $token['id'] && null !== $prev_token && in_array( $prev_token['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
			return null;
		}
		$candidate = ltrim( $token['text'], '\\' );

		return 1 === preg_match( self::API_CONSTANT_PATTERN, $candidate ) ? $candidate : null;
	}

	/**
	 * Match a positive integer literal, `self::CONST`, or quoted non-negative integer string literal
	 * along with its effective scalar type (`'int'` vs `'string'`) after unwrapping parentheses and casts.
	 *
	 * @param list<array{id: int|null, text: string}> $slice     Operand tokens.
	 * @param array<string, int>                      $constants Local integer constants.
	 * @return array{value: int, type: 'int'|'string'}|null
	 */
	private static function match_version_operand_tokens( array $slice, array $constants ): ?array {
		$normalized = self::normalize_operand_tokens( $slice );
		$tokens     = $normalized['tokens'];
		$count      = count( $tokens );
		if ( 1 === $count ) {
			if ( T_LNUMBER === $tokens[0]['id'] ) {
				$value = (int) $tokens[0]['text'];
				return $value > 0 ? array(
					'value' => $value,
					'type'  => $normalized['cast'] ?? 'int',
				) : null;
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $tokens[0]['id'] ) {
				$raw = self::unquote_php_string( $tokens[0]['text'] );
				return null !== $raw && 1 === preg_match( self::NUMERIC_ID_PATTERN, $raw ) ? array(
					'value' => (int) $raw,
					'type'  => $normalized['cast'] ?? 'string',
				) : null;
			}
			return null;
		}
		if (
			3 === $count
			&& in_array( $tokens[0]['id'], array( T_STRING, T_STATIC ), true )
			&& T_DOUBLE_COLON === $tokens[1]['id']
			&& T_STRING === $tokens[2]['id']
			&& isset( $constants[ $tokens[2]['text'] ] )
		) {
			return array(
				'value' => $constants[ $tokens[2]['text'] ],
				'type'  => $normalized['cast'] ?? 'int',
			);
		}

		return null;
	}

	private static function unquote_php_string( string $literal ): ?string {
		if ( strlen( $literal ) < 2 ) {
			return null;
		}
		$quote = $literal[0];
		return ( "'" === $quote || '"' === $quote ) && $literal[ strlen( $literal ) - 1 ] === $quote
			? substr( $literal, 1, -1 )
			: null;
	}

	private static function unquote_php_callable_string( string $literal ): ?string {
		$unquoted = self::unquote_php_string( $literal );
		if ( null === $unquoted ) {
			return null;
		}

		return str_replace( '\\\\', '\\', $unquoted );
	}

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
