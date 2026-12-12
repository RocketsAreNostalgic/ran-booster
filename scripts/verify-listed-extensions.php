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
		/** @var array<string, array{path: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, tokens: list<array{id: int|null, text: string}>}> $loaded_functions */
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
			?array $scope_raw_tokens = null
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
					$executable,
					$scope_raw_tokens ?? $executable,
					$loaded_functions,
					$namespace_prefix,
					$imports,
					$function_imports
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
					$tokens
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
			if ( self::is_comparison_operator( $tokens[ $i ] ) ) {
				$lhs = self::extract_operand_before( $tokens, $i );
				$rhs = self::extract_operand_after( $tokens, $i );
				if ( null === $lhs || null === $rhs ) {
					continue;
				}
				$is_strict = in_array( $tokens[ $i ]['id'], array( T_IS_IDENTICAL, T_IS_NOT_IDENTICAL ), true );

				$lhs_const = self::match_api_constant_tokens( $lhs );
				$rhs_val   = self::match_version_operand_tokens( $rhs, $constants );
				if ( null !== $lhs_const && null !== $rhs_val ) {
					self::record_comparison_api_check( $apis, $conflicts, $lhs_const, $rhs_val, $tokens[ $i ]['text'], $is_strict );
					continue;
				}

				$lhs_val   = self::match_version_operand_tokens( $lhs, $constants );
				$rhs_const = self::match_api_constant_tokens( $rhs );
				if ( null !== $lhs_val && null !== $rhs_const ) {
					self::record_comparison_api_check( $apis, $conflicts, $rhs_const, $lhs_val, $tokens[ $i ]['text'], $is_strict );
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
		$namespace_prefix = '';
		$imports          = self::extract_use_imports( $tokens );
		$function_imports = self::extract_use_function_imports( $tokens );
		$classes          = array();

		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_NAMESPACE === $tokens[ $i ]['id'] ) {
				$namespace_prefix = isset( $tokens[ $i + 1 ] ) && self::is_class_name_token( $tokens[ $i + 1 ] )
					? ltrim( $tokens[ $i + 1 ]['text'], '\\' )
					: '';
				continue;
			}
			if ( T_CLASS !== $tokens[ $i ]['id'] || ( $i > 0 && in_array( $tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_NEW ), true ) ) ) {
				continue;
			}
			if ( ! isset( $tokens[ $i + 1 ] ) || T_STRING !== $tokens[ $i + 1 ]['id'] ) {
				continue;
			}
			$short_name  = $tokens[ $i + 1 ]['text'];
			$open_brace  = self::find_next_char( $tokens, $i + 2, '{' );
			$close_brace = null !== $open_brace ? self::find_matching_delimiter( $tokens, $open_brace, '{', '}' ) : null;
			if ( null === $open_brace || null === $close_brace ) {
				continue;
			}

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
		}

		return $classes;
	}

	/**
	 * Index top-level and namespaced named `function` declarations outside class/trait/interface/enum bodies.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return array<string, array{path: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, tokens: list<array{id: int|null, text: string}>}>
	 */
	private static function extract_function_definitions( string $path, array $tokens ): array {
		$count            = count( $tokens );
		$namespace_prefix = '';
		$imports          = self::extract_use_imports( $tokens );
		$function_imports = self::extract_use_function_imports( $tokens );
		$file_constants   = self::extract_integer_constants( $tokens );
		$functions        = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$id = $tokens[ $i ]['id'];
			if ( T_NAMESPACE === $id ) {
				$namespace_prefix = isset( $tokens[ $i + 1 ] ) && self::is_class_name_token( $tokens[ $i + 1 ] )
					? ltrim( $tokens[ $i + 1 ]['text'], '\\' )
					: '';
				continue;
			}
			if ( in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true )
				&& ( ! isset( $tokens[ $i - 1 ] ) || ! in_array( $tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_NEW ), true ) )
			) {
				$open  = self::find_next_char( $tokens, $i + 1, '{' );
				$close = null !== $open ? self::find_matching_delimiter( $tokens, $open, '{', '}' ) : null;
				if ( null !== $close ) {
					$i = $close;
				}
				continue;
			}
			if ( T_FUNCTION !== $id || ( $i > 0 && T_USE === $tokens[ $i - 1 ]['id'] ) ) {
				continue;
			}
			$name_index = $i + 1;
			if ( isset( $tokens[ $name_index ] ) && '&' === $tokens[ $name_index ]['text'] ) {
				++$name_index;
			}
			if ( ! isset( $tokens[ $name_index ] ) || T_STRING !== $tokens[ $name_index ]['id'] ) {
				continue;
			}
			$short_name = $tokens[ $name_index ]['text'];
			$open_paren = self::find_next_char( $tokens, $name_index + 1, '(' );
			$end_paren  = null !== $open_paren ? self::find_matching_delimiter( $tokens, $open_paren, '(', ')' ) : null;
			$open_brace = null !== $end_paren ? self::find_next_char( $tokens, $end_paren + 1, '{' ) : null;
			$close      = null !== $open_brace ? self::find_matching_delimiter( $tokens, $open_brace, '{', '}' ) : null;
			if ( null === $open_brace || null === $close ) {
				continue;
			}

			$fqfn                             = '' !== $namespace_prefix ? $namespace_prefix . '\\' . $short_name : $short_name;
			$functions[ strtolower( $fqfn ) ] = array(
				'path'             => $path,
				'namespace'        => $namespace_prefix,
				'imports'          => $imports,
				'function_imports' => $function_imports,
				'constants'        => $file_constants,
				'tokens'           => array_slice( $tokens, $open_brace + 1, $close - $open_brace - 1 ),
			);
			$i                                = $close;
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
	 * Extract executable tokens while excluding declarations and unregistered closures/arrow functions.
	 *
	 * Anonymous `function (...) { ... }` and `fn(...) => ...` bodies are retained ONLY when
	 * passed directly as a WordPress hook callback (`add_action`/`add_filter`) or immediately
	 * invoked (`(function(){...})()` / `(fn()=>...)()`).
	 *
	 * @param list<array{id: int|null, text: string}> $tokens            Significant tokens.
	 * @param bool                                    $skip_declarations Skip class/interface/trait/enum declarations.
	 * @return list<array{id: int|null, text: string}>
	 */
	private static function extract_executable_tokens( array $tokens, bool $skip_declarations ): array {
		$executable = array();
		$count      = count( $tokens );
		$separator  = array(
			'id'   => null,
			'text' => ';',
		);

		for ( $i = 0; $i < $count; $i++ ) {
			$id = $tokens[ $i ]['id'];

			// Skip top-level type declarations when requested.
			if ( $skip_declarations
				&& in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true )
				&& ( ! isset( $tokens[ $i - 1 ] ) || ! in_array( $tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_NEW ), true ) )
			) {
				$open  = self::find_next_char( $tokens, $i + 1, '{' );
				$close = null !== $open ? self::find_matching_delimiter( $tokens, $open, '{', '}' ) : null;
				if ( null !== $close ) {
					$i = $close;
					continue;
				}
			}

			// Retain closure callbacks passed directly to add_action() / add_filter().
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
						$executable[] = $separator;
						array_push( $executable, ...self::extract_executable_tokens( $closure_body, false ) );
						$executable[] = $separator;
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

			// Retain immediately invoked function/arrow expressions: `(function(){...})()` / `(fn()=>...)()`.
			if ( '(' === $tokens[ $i ]['text'] && self::is_grouping_open_paren( $tokens, $i ) ) {
				$close = self::find_matching_delimiter( $tokens, $i, '(', ')' );
				if ( null !== $close && isset( $tokens[ $close + 1 ] ) && '(' === $tokens[ $close + 1 ]['text'] && ! self::is_first_class_callable_parens( $tokens, $close + 1 ) ) {
					$closure_body = self::extract_closure_body_tokens( array_slice( $tokens, $i + 1, $close - $i - 1 ) );
					$call_close   = null !== $closure_body ? self::find_matching_delimiter( $tokens, $close + 1, '(', ')' ) : null;
					if ( null !== $closure_body && null !== $call_close ) {
						$executable[] = $separator;
						array_push( $executable, ...self::extract_executable_tokens( $closure_body, false ) );
						$executable[] = $separator;
						array_push( $executable, ...self::extract_executable_tokens( array_slice( $tokens, $close + 2, $call_close - $close - 2 ), false ) );
						$executable[] = $separator;
						$i            = $call_close;
						continue;
					}
				}
			}

			// Skip `static` modifier immediately preceding an unregistered closure or arrow function.
			$closure_index = $i;
			if ( T_STATIC === $id && isset( $tokens[ $i + 1 ] ) && in_array( $tokens[ $i + 1 ]['id'], array( T_FUNCTION, T_FN ), true ) ) {
				$closure_index = $i + 1;
			}

			// Skip named function declarations and unregistered anonymous `function (...) { ... }` closures.
			if ( T_FUNCTION === $tokens[ $closure_index ]['id'] && ( ! isset( $tokens[ $closure_index - 1 ] ) || T_USE !== $tokens[ $closure_index - 1 ]['id'] ) ) {
				$name_index = $closure_index + 1;
				if ( isset( $tokens[ $name_index ] ) && '&' === $tokens[ $name_index ]['text'] ) {
					++$name_index;
				}
				if ( isset( $tokens[ $name_index ] ) && T_STRING === $tokens[ $name_index ]['id'] ) {
					$open_paren = self::find_next_char( $tokens, $name_index + 1, '(' );
					$end_paren  = null !== $open_paren ? self::find_matching_delimiter( $tokens, $open_paren, '(', ')' ) : null;
					$open       = null !== $end_paren ? self::find_next_char( $tokens, $end_paren + 1, '{' ) : null;
					$close      = null !== $open ? self::find_matching_delimiter( $tokens, $open, '{', '}' ) : null;
					if ( null !== $close ) {
						$i = $close;
						continue;
					}
				} else {
					$close = self::skip_anonymous_closure_end( $tokens, $closure_index );
					if ( null !== $close ) {
						$i = $close;
						continue;
					}
				}
			}

			// Skip unregistered arrow functions `fn (...) => ...`.
			if ( T_FN === $tokens[ $closure_index ]['id'] ) {
				$end = self::skip_arrow_function_end( $tokens, $closure_index );
				if ( null !== $end ) {
					$i = $end;
					continue;
				}
			}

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
	 * runs a `foreach` file-loading loop/helper over Composer's `autoload.files` map.
	 *
	 * @param list<array{id: int|null, text: string}>                                                                                                                                      $executable       Executable tokens of the active scope.
	 * @param list<array{id: int|null, text: string}>                                                                                                                                      $scope_raw_tokens Raw tokens of the active scope (retaining closure bodies).
	 * @param array<string, array{path: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, tokens: list<array{id: int|null, text: string}>}> $loaded_functions Currently loaded named functions.
	 * @param array<string, string>                                                                                                                                                        $imports          Class/namespace use-import map.
	 * @param array<string, string>                                                                                                                                                        $function_imports Function use-import map.
	 */
	private static function invokes_composer_autoload_files_loader(
		array $executable,
		array $scope_raw_tokens,
		array $loaded_functions,
		string $namespace_prefix,
		array $imports,
		array $function_imports
	): bool {
		$count = count( $executable );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_FOREACH !== $executable[ $i ]['id'] || ! isset( $executable[ $i + 1 ] ) || '(' !== $executable[ $i + 1 ]['text'] ) {
				continue;
			}
			$header_close = self::find_matching_delimiter( $executable, $i + 1, '(', ')' );
			if ( null === $header_close ) {
				continue;
			}
			$iterable_tokens = self::extract_foreach_iterable_tokens( array_slice( $executable, $i + 2, $header_close - $i - 2 ) );
			if ( null === $iterable_tokens || ! self::foreach_iterable_targets_composer_files( $iterable_tokens, $executable ) ) {
				continue;
			}
			$body_tokens = self::extract_foreach_body_tokens( $executable, $header_close + 1 );
			if ( null === $body_tokens ) {
				continue;
			}
			if ( self::foreach_body_executes_file_require( $body_tokens, $scope_raw_tokens, $loaded_functions, $namespace_prefix, $imports, $function_imports ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract the iterable expression tokens before top-level `as` inside a `foreach (...)` header.
	 *
	 * @param list<array{id: int|null, text: string}> $header_tokens Tokens inside `foreach (...)`.
	 * @return list<array{id: int|null, text: string}>|null
	 */
	private static function extract_foreach_iterable_tokens( array $header_tokens ): ?array {
		$paren   = 0;
		$bracket = 0;
		$brace   = 0;
		$count   = count( $header_tokens );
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
				return $i > 0 ? array_slice( $header_tokens, 0, $i ) : null;
			}
		}

		return null;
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
	 * Return true when a `foreach` iterable references Composer's `autoload_files.php` / `autoload_static.php`
	 * map directly or via an assigned variable in the same executable scope.
	 *
	 * @param list<array{id: int|null, text: string}> $iterable_tokens Foreach iterable expression tokens.
	 * @param list<array{id: int|null, text: string}> $executable      Executable tokens of the active scope.
	 */
	private static function foreach_iterable_targets_composer_files( array $iterable_tokens, array $executable ): bool {
		if ( self::token_slice_references_composer_files_source( $iterable_tokens ) ) {
			return true;
		}
		foreach ( $iterable_tokens as $token ) {
			if ( T_VARIABLE === $token['id'] && self::variable_assignment_matches_composer_source( $executable, $token['text'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Token slice.
	 */
	private static function token_slice_references_composer_files_source( array $tokens ): bool {
		$count = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$id = $tokens[ $i ]['id'];
			if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
				$str = self::unquote_php_string( $tokens[ $i ]['text'] );
				if ( null !== $str && ( str_contains( $str, 'autoload_files.php' ) || str_contains( $str, 'autoload_static.php' ) ) ) {
					return true;
				}
			} elseif ( T_VARIABLE === $id && in_array( $tokens[ $i ]['text'], array( '$includeFiles', '$filesToLoad' ), true ) ) {
				return true;
			} elseif ( T_DOUBLE_COLON === $id && isset( $tokens[ $i + 1 ] ) && T_VARIABLE === $tokens[ $i + 1 ]['id'] && '$files' === $tokens[ $i + 1 ]['text'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $executable Executable tokens of the active scope.
	 */
	private static function variable_assignment_matches_composer_source( array $executable, string $var_name ): bool {
		$count = count( $executable );
		for ( $i = 0; $i < $count - 2; $i++ ) {
			if ( T_VARIABLE !== $executable[ $i ]['id'] || $var_name !== $executable[ $i ]['text'] || '=' !== $executable[ $i + 1 ]['text'] ) {
				continue;
			}
			$rhs = self::extract_assignment_rhs_tokens( $executable, $i + 2 );
			if ( self::token_slice_references_composer_files_source( $rhs ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return true when a `foreach` body directly executes `require`/`include` or invokes a helper
	 * closure (`$requireFile`) or loaded function (`composerRequire*`) that executes `require`/`include`.
	 *
	 * @param list<array{id: int|null, text: string}>                                                                                                                                      $body_tokens      Foreach body tokens.
	 * @param list<array{id: int|null, text: string}>                                                                                                                                      $scope_raw_tokens Raw tokens of the active scope.
	 * @param array<string, array{path: string, namespace: string, imports: array<string, string>, function_imports: array<string, string>, constants: array<string, int>, tokens: list<array{id: int|null, text: string}>}> $loaded_functions Currently loaded named functions.
	 * @param array<string, string>                                                                                                                                                        $imports          Class/namespace use-import map.
	 * @param array<string, string>                                                                                                                                                        $function_imports Function use-import map.
	 */
	private static function foreach_body_executes_file_require(
		array $body_tokens,
		array $scope_raw_tokens,
		array $loaded_functions,
		string $namespace_prefix,
		array $imports,
		array $function_imports
	): bool {
		if ( self::tokens_contain_require_construct( $body_tokens ) ) {
			return true;
		}

		$body_count = count( $body_tokens );
		for ( $i = 0; $i < $body_count - 1; $i++ ) {
			if (
				T_VARIABLE === $body_tokens[ $i ]['id']
				&& '(' === $body_tokens[ $i + 1 ]['text']
				&& ! self::is_first_class_callable_parens( $body_tokens, $i + 1 )
				&& self::variable_callable_contains_require( $scope_raw_tokens, $body_tokens[ $i ]['text'] )
			) {
				return true;
			}
		}

		foreach ( self::extract_called_functions( $body_tokens, $namespace_prefix, $imports, $function_imports ) as $candidates ) {
			foreach ( $candidates as $candidate ) {
				if ( isset( $loaded_functions[ $candidate ] ) ) {
					if ( self::tokens_contain_require_construct( $loaded_functions[ $candidate ]['tokens'] ) ) {
						return true;
					}
					break;
				}
			}
		}

		return false;
	}

	/**
	 * @param list<array{id: int|null, text: string}> $tokens Token slice.
	 */
	private static function tokens_contain_require_construct( array $tokens ): bool {
		foreach ( $tokens as $token ) {
			if ( in_array( $token['id'], array( T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ), true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check whether `$var_name` is assigned a callable/closure containing a `require`/`include`
	 * construct in the active scope (ignoring nested class and named-function declarations).
	 *
	 * @param list<array{id: int|null, text: string}> $scope_raw_tokens Raw tokens of the active scope.
	 */
	private static function variable_callable_contains_require( array $scope_raw_tokens, string $var_name ): bool {
		$count = count( $scope_raw_tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$id = $scope_raw_tokens[ $i ]['id'];
			if (
				in_array( $id, array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ), true )
				&& ( ! isset( $scope_raw_tokens[ $i - 1 ] ) || ! in_array( $scope_raw_tokens[ $i - 1 ]['id'], array( T_DOUBLE_COLON, T_NEW ), true ) )
			) {
				$open  = self::find_next_char( $scope_raw_tokens, $i + 1, '{' );
				$close = null !== $open ? self::find_matching_delimiter( $scope_raw_tokens, $open, '{', '}' ) : null;
				if ( null !== $close ) {
					$i = $close;
					continue;
				}
			}
			if ( T_FUNCTION === $id && ( ! isset( $scope_raw_tokens[ $i - 1 ] ) || T_USE !== $scope_raw_tokens[ $i - 1 ]['id'] ) ) {
				$name_idx = $i + 1;
				if ( isset( $scope_raw_tokens[ $name_idx ] ) && '&' === $scope_raw_tokens[ $name_idx ]['text'] ) {
					++$name_idx;
				}
				if ( isset( $scope_raw_tokens[ $name_idx ] ) && T_STRING === $scope_raw_tokens[ $name_idx ]['id'] ) {
					$open_paren = self::find_next_char( $scope_raw_tokens, $name_idx + 1, '(' );
					$end_paren  = null !== $open_paren ? self::find_matching_delimiter( $scope_raw_tokens, $open_paren, '(', ')' ) : null;
					$open       = null !== $end_paren ? self::find_next_char( $scope_raw_tokens, $end_paren + 1, '{' ) : null;
					$close      = null !== $open ? self::find_matching_delimiter( $scope_raw_tokens, $open, '{', '}' ) : null;
					if ( null !== $close ) {
						$i = $close;
						continue;
					}
				} else {
					$close = self::skip_anonymous_closure_end( $scope_raw_tokens, $i );
					if ( null !== $close ) {
						$i = $close;
						continue;
					}
				}
			}
			if ( T_VARIABLE === $id && $var_name === $scope_raw_tokens[ $i ]['text'] && isset( $scope_raw_tokens[ $i + 1 ] ) && '=' === $scope_raw_tokens[ $i + 1 ]['text'] ) {
				$rhs = self::extract_assignment_rhs_tokens( $scope_raw_tokens, $i + 2 );
				if ( self::tokens_contain_require_construct( $rhs ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Extract the right-hand side token slice of an assignment up to the matching top-level `;` or `)`.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Tokens.
	 * @param int                                     $start  First token index after `=`.
	 * @return list<array{id: int|null, text: string}>
	 */
	private static function extract_assignment_rhs_tokens( array $tokens, int $start ): array {
		$rhs     = array();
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
				$bracket = max( 0, $bracket - 1 );
			} elseif ( '{' === $text || in_array( $id, array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) {
				++$brace;
			} elseif ( '}' === $text ) {
				$brace = max( 0, $brace - 1 );
			} elseif ( ';' === $text && 0 === $paren && 0 === $bracket && 0 === $brace ) {
				break;
			}
			$rhs[] = $tokens[ $i ];
		}

		return $rhs;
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
			$repo_root . '/vendor/ran/updater-support/src/',
			$repo_root . '/build/wordpress/wp-content/plugins/ran-booster/vendor/ran/updater-support/src/',
			$repo_root . '/build/ran-booster-installed-readback/ran-booster/vendor/ran/updater-support/src/',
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
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return array<string, string> Lowercased alias => lowercased FQFN.
	 */
	private static function extract_use_function_imports( array $tokens ): array {
		$imports = array();
		$count   = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_USE !== $tokens[ $i ]['id'] || ! isset( $tokens[ $i + 2 ] ) || T_FUNCTION !== $tokens[ $i + 1 ]['id'] ) {
				continue;
			}
			$cursor = $i + 2;
			while ( $cursor < $count && ';' !== $tokens[ $cursor ]['text'] ) {
				if ( ! self::is_class_name_token( $tokens[ $cursor ] ) ) {
					++$cursor;
					continue;
				}
				$name = ltrim( $tokens[ $cursor ]['text'], '\\' );
				if ( isset( $tokens[ $cursor + 1 ] ) && '{' === $tokens[ $cursor + 1 ]['text'] ) {
					$group_close = self::find_matching_delimiter( $tokens, $cursor + 1, '{', '}' );
					if ( null === $group_close ) {
						break;
					}
					$prefix = rtrim( $name, '\\' ) . '\\';
					for ( $g = $cursor + 2; $g < $group_close; $g++ ) {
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
			$i = $cursor;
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
	 * Extract the left-hand operand token slice immediately preceding comparison operator `$op`,
	 * preserving any leading `(int)`/`(string)` scalar casts.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return list<array{id: int|null, text: string}>|null
	 */
	private static function extract_operand_before( array $tokens, int $op ): ?array {
		$end = $op - 1;
		if ( $end < 0 ) {
			return null;
		}

		$start = null;
		if ( ')' === $tokens[ $end ]['text'] ) {
			$open = self::find_matching_open_delimiter( $tokens, $end, '(', ')' );
			if ( null === $open ) {
				return null;
			}
			if ( self::is_grouping_open_paren( $tokens, $open ) ) {
				$start = $open;
			} elseif (
				$open >= 1
				&& self::is_global_function_token( $tokens[ $open - 1 ], 'constant' )
				&& ( $open < 2 || ! in_array( $tokens[ $open - 2 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true ) )
			) {
				$start = $open - 1;
			} else {
				return null;
			}
		} elseif (
			$end >= 2
			&& T_DOUBLE_COLON === $tokens[ $end - 1 ]['id']
			&& in_array( $tokens[ $end - 2 ]['id'], array( T_STRING, T_STATIC ), true )
			&& T_STRING === $tokens[ $end ]['id']
		) {
			$start = $end - 2;
		} else {
			if ( $end >= 1 && in_array( $tokens[ $end - 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true ) ) {
				return null;
			}
			$start = $end;
		}

		while ( $start > 0 && in_array( $tokens[ $start - 1 ]['id'], array( T_INT_CAST, T_STRING_CAST ), true ) ) {
			--$start;
		}
		if (
			$start > 0
			&& (
				in_array(
					$tokens[ $start - 1 ]['id'],
					array(
						T_DOUBLE_COLON,
						T_OBJECT_OPERATOR,
						T_NULLSAFE_OBJECT_OPERATOR,
						T_POW,
						T_DOUBLE_CAST,
						T_BOOL_CAST,
						T_ARRAY_CAST,
						T_OBJECT_CAST,
						T_UNSET_CAST,
					),
					true
				)
				|| in_array( $tokens[ $start - 1 ]['text'], array( '+', '-', '*', '/', '%', '.' ), true )
			)
		) {
			return null;
		}

		return array_slice( $tokens, $start, $end - $start + 1 );
	}

	/**
	 * Extract the right-hand operand token slice immediately following comparison operator `$op`,
	 * preserving any leading `(int)`/`(string)` scalar casts.
	 *
	 * @param list<array{id: int|null, text: string}> $tokens Significant tokens.
	 * @return list<array{id: int|null, text: string}>|null
	 */
	private static function extract_operand_after( array $tokens, int $op ): ?array {
		$cast_start = $op + 1;
		$start      = $cast_start;
		while ( isset( $tokens[ $start ] ) && in_array( $tokens[ $start ]['id'], array( T_INT_CAST, T_STRING_CAST ), true ) ) {
			++$start;
		}
		if ( ! isset( $tokens[ $start ] ) ) {
			return null;
		}

		$end = null;
		if ( '(' === $tokens[ $start ]['text'] ) {
			$end = self::find_matching_delimiter( $tokens, $start, '(', ')' );
		} elseif (
			self::is_global_function_token( $tokens[ $start ], 'constant' )
			&& isset( $tokens[ $start + 1 ] )
			&& '(' === $tokens[ $start + 1 ]['text']
		) {
			$end = self::find_matching_delimiter( $tokens, $start + 1, '(', ')' );
		} elseif (
			isset( $tokens[ $start + 2 ] )
			&& in_array( $tokens[ $start ]['id'], array( T_STRING, T_STATIC ), true )
			&& T_DOUBLE_COLON === $tokens[ $start + 1 ]['id']
			&& T_STRING === $tokens[ $start + 2 ]['id']
		) {
			$end = $start + 2;
		} else {
			if (
				isset( $tokens[ $start + 1 ] )
				&& (
					'(' === $tokens[ $start + 1 ]['text']
					|| in_array( $tokens[ $start + 1 ]['id'], array( T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR ), true )
				)
			) {
				return null;
			}
			$end = $start;
		}

		if ( null === $end ) {
			return null;
		}
		if (
			isset( $tokens[ $end + 1 ] )
			&& (
				T_POW === $tokens[ $end + 1 ]['id']
				|| in_array( $tokens[ $end + 1 ]['text'], array( '+', '-', '*', '/', '%', '.' ), true )
			)
		) {
			return null;
		}

		return array_slice( $tokens, $cast_start, $end - $cast_start + 1 );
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
