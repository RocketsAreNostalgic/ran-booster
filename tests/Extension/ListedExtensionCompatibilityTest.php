<?php
/**
 * Layer 1 deterministic compatibility gate for listed Booster extensions.
 *
 * Verifies offline that every extension declared in RAN\Booster::extension_declarations(false)
 * targets Core's live RAN_BOOSTER_*_API_VERSION constants, while permitting an explicit,
 * tracked temporary allowlist strictly during `-beta.*` prereleases (auto-failing on `-rc.*`,
 * stable releases, or any stale allowlist entry).
 */

declare(strict_types=1);

namespace RAN\Tests\Extension;

use JsonException;
use PHPUnit\Framework\TestCase;
use RAN\AddOn\Portability\PortabilityFacade;
use RAN\Booster;
use RuntimeException;

/**
 * Deterministic unit gate enforcing listed extension API parity and beta-only allowlist hygiene.
 */
final class ListedExtensionCompatibilityTest extends TestCase {
	private const ALLOWLIST_SCHEMA         = 'ran-booster-listed-extension-compat-allowlist';
	private const ALLOWLIST_SCHEMA_VERSION = 1;
	private const API_CONSTANT_PATTERN     = '/\ARAN_BOOSTER_[A-Z0-9_]+_API_VERSION\z/D';
	private const SEMVER_PATTERN           = '/\A[0-9]+\.[0-9]+\.[0-9]+(?:-[0-9A-Za-z.-]+)?\z/D';
	private const BETA_PRERELEASE_PATTERN  = '/\A[0-9]+\.[0-9]+\.[0-9]+-beta\.[0-9A-Za-z.-]+\z/D';
	private const EXTENSION_ID_PATTERN     = '/\A[a-z0-9][a-z0-9-]*\z/D';
	private const TRACKING_ISSUE_PATTERN   = '/\Ahttps:\/\/github\.com\/RocketsAreNostalgic\/[A-Za-z0-9_.-]+\/issues\/[1-9][0-9]*\z/D';

	public function test_live_listed_extensions_match_core_apis_or_valid_beta_allowlist(): void {
		$repo_root    = dirname( __DIR__, 2 );
		$bootstrap    = $this->read_text( $repo_root . '/ran-booster.php' );
		$core_version = $this->parse_plugin_version( $bootstrap );
		$core_apis    = $this->extract_core_api_constants( $bootstrap );
		$declarations = Booster::extension_declarations( false );
		$allowlist    = $this->load_allowlist( $repo_root . '/scripts/listed-extension-compat-allowlist.json' );

		self::assertArrayHasKey( 'RAN_BOOSTER_PORTABILITY_API_VERSION', $core_apis );
		self::assertSame( PortabilityFacade::API_VERSION, $core_apis['RAN_BOOSTER_PORTABILITY_API_VERSION'] );

		$errors = $this->evaluate_compatibility( $core_version, $core_apis, $declarations, $allowlist );
		self::assertSame( array(), $errors, implode( "\n", $errors ) );
	}

	public function test_beta_prerelease_allows_tracked_allowlisted_mismatch(): void {
		$errors = $this->evaluate_compatibility(
			'1.0.0-beta.54',
			$this->sample_core_apis(),
			$this->sample_declarations( 4 ),
			array( $this->sample_allowlist_entry( 4 ) )
		);

		self::assertSame( array(), $errors );
	}

	public function test_unlisted_api_mismatch_fails_even_during_beta_prerelease(): void {
		$errors = $this->evaluate_compatibility(
			'1.0.0-beta.54',
			$this->sample_core_apis(),
			$this->sample_declarations( 4 ),
			array()
		);

		self::assertCount( 1, $errors );
		self::assertStringContainsString( 'RAN_BOOSTER_PORTABILITY_API_VERSION=4', $errors[0] );
		self::assertStringContainsString( 'Core provides 5', $errors[0] );
	}

	public function test_undefined_core_api_constant_fails(): void {
		$declarations                     = $this->sample_declarations( 5 );
		$declarations[0]['required_apis'] = array(
			'RAN_BOOSTER_REMOVED_API_VERSION' => 1,
		);

		$errors = $this->evaluate_compatibility(
			'1.0.0-beta.54',
			$this->sample_core_apis(),
			$declarations,
			array()
		);

		self::assertCount( 1, $errors );
		self::assertStringContainsString( 'undefined Core API constant RAN_BOOSTER_REMOVED_API_VERSION', $errors[0] );
	}

	public function test_stale_allowlist_entry_fails_when_extension_already_matches_core(): void {
		$errors = $this->evaluate_compatibility(
			'1.0.0-beta.54',
			$this->sample_core_apis(),
			$this->sample_declarations( 5 ),
			array( $this->sample_allowlist_entry( 5 ) )
		);

		self::assertCount( 1, $errors );
		self::assertStringContainsString( 'Stale allowlist entry', $errors[0] );
		self::assertStringContainsString( 'already matches Core 5', $errors[0] );
	}

	public function test_stale_allowlist_entry_fails_when_extension_id_no_longer_exists(): void {
		$entry       = $this->sample_allowlist_entry( 4 );
		$entry['id'] = 'ran-booster-removed-addon';

		$errors = $this->evaluate_compatibility(
			'1.0.0-beta.54',
			$this->sample_core_apis(),
			$this->sample_declarations( 5 ),
			array( $entry )
		);

		self::assertCount( 1, $errors );
		self::assertStringContainsString( 'Stale allowlist entry', $errors[0] );
		self::assertStringContainsString( 'ran-booster-removed-addon', $errors[0] );
	}

	public function test_stale_allowlist_entry_fails_when_constant_no_longer_exists(): void {
		$entry                 = $this->sample_allowlist_entry( 4 );
		$entry['api_constant'] = 'RAN_BOOSTER_OBSOLETE_API_VERSION';

		$errors = $this->evaluate_compatibility(
			'1.0.0-beta.54',
			$this->sample_core_apis(),
			$this->sample_declarations( 5 ),
			array( $entry )
		);

		self::assertCount( 1, $errors );
		self::assertStringContainsString( 'Stale allowlist entry', $errors[0] );
		self::assertStringContainsString( 'RAN_BOOSTER_OBSOLETE_API_VERSION', $errors[0] );
	}

	public function test_stale_allowlist_entry_fails_when_expected_pinned_version_drifts(): void {
		$errors = $this->evaluate_compatibility(
			'1.0.0-beta.54',
			$this->sample_core_apis(),
			$this->sample_declarations( 3 ),
			array( $this->sample_allowlist_entry( 4 ) )
		);

		self::assertNotSame( array(), $errors );
		$joined = implode( "\n", $errors );
		self::assertStringContainsString( 'Stale allowlist entry', $joined );
		self::assertStringContainsString( 'expected_pinned_version=4', $joined );
	}

	public function test_release_candidate_hard_fails_with_non_empty_allowlist(): void {
		$errors = $this->evaluate_compatibility(
			'1.0.0-rc.1',
			$this->sample_core_apis(),
			$this->sample_declarations( 4 ),
			array( $this->sample_allowlist_entry( 4 ) )
		);

		self::assertGreaterThanOrEqual( 2, count( $errors ) );
		$joined = implode( "\n", $errors );
		self::assertStringContainsString( 'must be empty for non-beta Core version 1.0.0-rc.1', $joined );
		self::assertStringContainsString( 'RAN_BOOSTER_PORTABILITY_API_VERSION=4, but Core provides 5', $joined );
	}

	public function test_stable_release_hard_fails_with_non_empty_allowlist(): void {
		$errors = $this->evaluate_compatibility(
			'1.0.0',
			$this->sample_core_apis(),
			$this->sample_declarations( 4 ),
			array( $this->sample_allowlist_entry( 4 ) )
		);

		self::assertGreaterThanOrEqual( 2, count( $errors ) );
		$joined = implode( "\n", $errors );
		self::assertStringContainsString( 'must be empty for non-beta Core version 1.0.0', $joined );
		self::assertStringContainsString( 'RAN_BOOSTER_PORTABILITY_API_VERSION=4, but Core provides 5', $joined );
	}

	public function test_release_candidate_and_stable_pass_with_empty_allowlist_and_matching_apis(): void {
		foreach ( array( '1.0.0-rc.1', '1.0.0', '1.2.3' ) as $version ) {
			$errors = $this->evaluate_compatibility(
				$version,
				$this->sample_core_apis(),
				$this->sample_declarations( 5 ),
				array()
			);
			self::assertSame( array(), $errors, "Expected clean pass for {$version}." );
		}
	}

	public function test_duplicate_allowlist_entry_fails(): void {
		$entry  = $this->sample_allowlist_entry( 4 );
		$errors = $this->evaluate_compatibility(
			'1.0.0-beta.54',
			$this->sample_core_apis(),
			$this->sample_declarations( 4 ),
			array( $entry, $entry )
		);

		self::assertCount( 1, $errors );
		self::assertStringContainsString( 'Duplicate allowlist entry', $errors[0] );
	}

	/**
	 * @param array<string, int>                                                                            $core_apis    Core live API constants.
	 * @param list<array<string, mixed>>                                                                    $declarations Listed extension declarations.
	 * @param list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}> $allowlist Allowlist entries.
	 * @return list<string>
	 */
	private function evaluate_compatibility(
		string $core_version,
		array $core_apis,
		array $declarations,
		array $allowlist
	): array {
		$errors = array();
		if ( 1 !== preg_match( self::SEMVER_PATTERN, $core_version ) ) {
			$errors[] = "Core Version header is missing or malformed: '{$core_version}'.";
		}
		if ( array() === $core_apis ) {
			$errors[] = 'No Core RAN_BOOSTER_*_API_VERSION constants were discovered.';
		}
		if ( array() === $declarations ) {
			$errors[] = 'Booster::extension_declarations(false) returned no extensions.';
		}

		$is_beta = 1 === preg_match( self::BETA_PRERELEASE_PATTERN, $core_version );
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
			$validated = array();
			foreach ( $required_apis as $constant_name => $required_version ) {
				if ( ! is_string( $constant_name ) || 1 !== preg_match( self::API_CONSTANT_PATTERN, $constant_name ) ) {
					$errors[] = "Listed extension {$id} has an invalid required_apis constant name.";
					continue;
				}
				if ( ! is_int( $required_version ) || $required_version <= 0 ) {
					$errors[] = "Listed extension {$id} has a non-positive required_apis version for {$constant_name}.";
					continue;
				}
				$validated[ $constant_name ] = $required_version;
			}
			$declared_apis_by_id[ $id ] = $validated;
		}

		/** @var array<string, array<string, int>> $allowlist_index */
		$allowlist_index = array();
		foreach ( $allowlist as $entry ) {
			$id       = $entry['id'];
			$constant = $entry['api_constant'];
			$expected = $entry['expected_pinned_version'];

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

		return $errors;
	}

	/**
	 * @return list<array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}>
	 */
	private function load_allowlist( string $path ): array {
		try {
			$document = json_decode( $this->read_text( $path ), true, 512, JSON_THROW_ON_ERROR );
		} catch ( JsonException $exception ) {
			self::fail( 'Allowlist JSON is invalid: ' . $exception->getMessage() );
		}
		self::assertIsArray( $document );
		$top_keys = array_keys( $document );
		sort( $top_keys );
		self::assertSame( array( 'entries', 'schema', 'schema_version' ), $top_keys );
		self::assertSame( self::ALLOWLIST_SCHEMA, $document['schema'] );
		self::assertSame( self::ALLOWLIST_SCHEMA_VERSION, $document['schema_version'] );
		self::assertIsArray( $document['entries'] );
		self::assertTrue( array_is_list( $document['entries'] ) );

		$entries = array();
		foreach ( $document['entries'] as $raw_entry ) {
			self::assertIsArray( $raw_entry );
			$entry_keys = array_keys( $raw_entry );
			sort( $entry_keys );
			self::assertSame( array( 'api_constant', 'expected_pinned_version', 'id', 'tracking_issue' ), $entry_keys );
			self::assertIsString( $raw_entry['id'] );
			self::assertMatchesRegularExpression( self::EXTENSION_ID_PATTERN, $raw_entry['id'] );
			self::assertIsString( $raw_entry['api_constant'] );
			self::assertMatchesRegularExpression( self::API_CONSTANT_PATTERN, $raw_entry['api_constant'] );
			self::assertIsInt( $raw_entry['expected_pinned_version'] );
			self::assertGreaterThan( 0, $raw_entry['expected_pinned_version'] );
			self::assertIsString( $raw_entry['tracking_issue'] );
			self::assertMatchesRegularExpression( self::TRACKING_ISSUE_PATTERN, $raw_entry['tracking_issue'] );

			$entries[] = array(
				'id'                      => $raw_entry['id'],
				'api_constant'            => $raw_entry['api_constant'],
				'expected_pinned_version' => $raw_entry['expected_pinned_version'],
				'tracking_issue'          => $raw_entry['tracking_issue'],
			);
		}

		return $entries;
	}

	/**
	 * @return array<string, int>
	 */
	private function extract_core_api_constants( string $bootstrap_source ): array {
		$tokens = array();
		foreach ( token_get_all( $bootstrap_source ) as $token ) {
			if ( is_string( $token ) ) {
				$tokens[] = array(
					'id'   => null,
					'text' => $token,
				);
				continue;
			}
			if ( in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) {
				continue;
			}
			$tokens[] = array(
				'id'   => $token[0],
				'text' => $token[1],
			);
		}

		$imports = array();
		$count   = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			if ( T_USE !== $tokens[ $i ]['id'] || ! isset( $tokens[ $i + 1 ] ) ) {
				continue;
			}
			if ( ! in_array( $tokens[ $i + 1 ]['id'], array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ), true ) ) {
				continue;
			}
			$fqcn  = ltrim( $tokens[ $i + 1 ]['text'], '\\' );
			$alias = str_contains( $fqcn, '\\' ) ? substr( $fqcn, (int) strrpos( $fqcn, '\\' ) + 1 ) : $fqcn;
			if ( isset( $tokens[ $i + 3 ] ) && T_AS === $tokens[ $i + 2 ]['id'] && T_STRING === $tokens[ $i + 3 ]['id'] ) {
				$alias = $tokens[ $i + 3 ]['text'];
			}
			$imports[ $alias ] = $fqcn;
		}

		$apis = array();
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
			$constant_name = substr( $tokens[ $i + 2 ]['text'], 1, -1 );
			if ( 1 !== preg_match( self::API_CONSTANT_PATTERN, $constant_name ) ) {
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
				$fqcn        = str_starts_with( $class_ref, '\\' ) ? ltrim( $class_ref, '\\' ) : ( $imports[ $class_ref ] ?? $class_ref );
				$symbol_name = $fqcn . '::' . $tokens[ $val_index + 2 ]['text'];
				self::assertTrue( defined( $symbol_name ), "Undefined Core constant reference {$symbol_name}." );
				$resolved = constant( $symbol_name );
				self::assertIsInt( $resolved );
				$value = $resolved;
			} else {
				throw new RuntimeException( "Unsupported define() expression for {$constant_name}." );
			}
			$apis[ $constant_name ] = $value;
		}

		return $apis;
	}

	private function parse_plugin_version( string $bootstrap_source ): string {
		$head = str_replace( "\r", "\n", substr( $bootstrap_source, 0, 8192 ) );
		self::assertSame( 1, preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', $head, $match ) );
		if ( ! isset( $match[1] ) ) {
			self::fail( 'Core Version header was not found in ran-booster.php.' );
		}
		$cleaned = preg_replace( '/\s*(?:\*\/|\?>).*/', '', $match[1] );
		self::assertIsString( $cleaned );

		return trim( $cleaned );
	}

	/**
	 * @return array<string, int>
	 */
	private function sample_core_apis(): array {
		return array(
			'RAN_BOOSTER_PROVIDER_API_VERSION'          => 15,
			'RAN_BOOSTER_ADDON_API_VERSION'             => 17,
			'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
			'RAN_BOOSTER_PORTABILITY_API_VERSION'       => 5,
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function sample_declarations( int $migrator_portability_version ): array {
		return array(
			array(
				'id'            => 'ran-booster-bitbucket',
				'required_apis' => array(
					'RAN_BOOSTER_PROVIDER_API_VERSION' => 15,
					'RAN_BOOSTER_ADDON_API_VERSION'    => 17,
				),
			),
			array(
				'id'            => 'ran-booster-wp-pusher-migrator',
				'required_apis' => array(
					'RAN_BOOSTER_PORTABILITY_API_VERSION' => $migrator_portability_version,
					'RAN_BOOSTER_ADMIN_INTERACTION_API_VERSION' => 3,
				),
			),
		);
	}

	/**
	 * @return array{id: string, api_constant: string, expected_pinned_version: int, tracking_issue: string}
	 */
	private function sample_allowlist_entry( int $expected_pinned_version ): array {
		return array(
			'id'                      => 'ran-booster-wp-pusher-migrator',
			'api_constant'            => 'RAN_BOOSTER_PORTABILITY_API_VERSION',
			'expected_pinned_version' => $expected_pinned_version,
			'tracking_issue'          => 'https://github.com/RocketsAreNostalgic/ran-booster/issues/1390',
		);
	}

	private function read_text( string $path ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Offline unit gate reads local repository files without WordPress loaded.
		$contents = file_get_contents( $path );
		self::assertIsString( $contents, "Could not read {$path}." );

		return $contents;
	}
}
