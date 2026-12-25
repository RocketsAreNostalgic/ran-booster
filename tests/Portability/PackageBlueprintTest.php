<?php
/**
 * Unit tests for PackageBlueprint canonical encoding, validation, and secret-free artifact identity.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\PackageBlueprint;
use RAN\Secrets\SecretsFile;
use RuntimeException;
use Throwable;

#[CoversClass( PackageBlueprint::class )]
#[CoversClass( BlueprintPackage::class )]
#[CoversClass( BlueprintCredential::class )]
final class PackageBlueprintTest extends TestCase {

	public function test_canonical_json_uses_the_exact_v2_schema_and_sorts_packages(): void {
		$json = self::blueprint_json( array( self::package( 'theme', 'example-theme', 'Example Theme' ), self::package() ) );

		self::assertSame( $json, PackageBlueprint::from_json( $json )->canonical_json() );
		self::assertSame( array( 'credentials', 'format', 'packages', 'version' ), array_keys( json_decode( $json, true, flags: JSON_THROW_ON_ERROR ) ) );
		self::assertStringContainsString( '"credentials":[]', $json );
		self::assertLessThan( strpos( $json, '"type":"theme"' ), strpos( $json, '"type":"plugin"' ) );
		self::assertStringContainsString( '"display_name":"Example Plugin"', $json );
		foreach ( array( 'created_at', 'destination_slug', 'private', 'token-canary' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $json );
		}
	}

	/** @return array<string, array{list<array<string, mixed>>, list<array<string, mixed>>, class-string}> */
	public static function provide_unknown_version_cases(): array {
		return array(
			'invalid nested package'    => array( array( array( 'invalid_package' => true ) ), array(), BlueprintPackage::class ),
			'invalid nested credential' => array( array(), array( array( 'invalid_credential' => true ) ), BlueprintCredential::class ),
		);
	}

	/**
	 * @param list<array<string, mixed>> $packages
	 * @param list<array<string, mixed>> $credentials
	 * @param class-string               $unparsed_class
	 */
	#[DataProvider( 'provide_unknown_version_cases' )]
	public function test_unknown_versions_fail_before_nested_package_or_credential_parsing( array $packages, array $credentials, string $unparsed_class ): void {
		$json      = self::encode_json(
			array(
				'format'      => PackageBlueprint::FORMAT,
				'version'     => PackageBlueprint::VERSION + 1,
				'packages'    => $packages,
				'credentials' => $credentials,
			)
		);
		$exception = self::assert_throws(
			InvalidArgumentException::class,
			static fn (): PackageBlueprint => PackageBlueprint::from_json( $json ),
			'The portability blueprint is invalid.'
		);

		self::assertNotContains( $unparsed_class, array_column( $exception->getTrace(), 'class' ) );
	}

	public function test_credentials_are_canonical_and_contain_no_source_id(): void {
		$credential = self::credential(
			label: 'Team token',
			kind: 'fine-grained',
			configuration: array(
				'scope' => 'repo',
				'owner' => 'team',
			),
			secret: 'secret-canary-value'
		);
		$json       = self::blueprint_json( array( self::package() ), array( $credential ) );

		self::assertSame( $json, PackageBlueprint::from_json( $json )->canonical_json() );
		self::assertStringContainsString( '"configuration":{"owner":"team","scope":"repo"}', $json );
		self::assertStringContainsString( '"secret":"secret-canary-value"', $json );
		self::assertStringNotContainsString( 'source_id', $json );
	}

	public function test_credential_keeps_the_secret_private_but_projects_exact_portable_material(): void {
		$secret     = 'private-storage-secret-marker';
		$credential = self::credential(
			label: 'Team token',
			kind: 'fine-grained',
			configuration: array(
				'zeta'  => true,
				'alpha' => array(
					'second' => 2,
					'first'  => 1,
				),
			),
			secret: $secret,
			packages: array( self::identity( 'theme', 'example-theme' ), self::identity() )
		);

		self::assertSame( $secret, $credential->reveal_secret() );
		self::assertSame(
			array(
				'provider'      => 'gh',
				'label'         => 'Team token',
				'kind'          => 'fine-grained',
				'configuration' => array(
					'alpha' => array(
						'first'  => 1,
						'second' => 2,
					),
					'zeta'  => true,
				),
				'secret'        => $secret,
				'packages'      => array( self::identity(), self::identity( 'theme', 'example-theme' ) ),
			),
			$credential->to_array()
		);

		$empty = self::credential( label: 'Empty', kind: 'custom', secret: $secret );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Assert the portable empty-configuration JSON object shape.
		self::assertSame( '{}', json_encode( $empty->to_array()['configuration'], JSON_THROW_ON_ERROR ) );
	}

	public function test_nested_credential_secret_is_absent_from_default_object_inspection(): void {
		$marker     = 'private-storage-secret-marker';
		$credential = self::credential( secret: $marker );
		$blueprint  = new PackageBlueprint( array( self::package() ), array( $credential ) );

		foreach ( array( $credential, $blueprint ) as $value ) {
			foreach ( self::inspection_outputs( $value ) as $output ) {
				self::assertStringNotContainsString( $marker, $output );
			}
		}
	}

	public function test_raw_secret_array_remains_detectable_by_each_object_inspection_control(): void {
		$marker = 'private-storage-secret-marker';
		foreach ( self::inspection_outputs( array( 'secret' => $marker ) ) as $output ) {
			self::assertStringContainsString( $marker, $output );
		}
	}

	public function test_unannotated_forwarding_trace_and_exception_rendering_redact_credential_objects(): void {
		$marker     = 'unannotated-forwarding-secret-marker';
		$credential = self::credential( secret: $marker );
		$blueprint  = new PackageBlueprint( array( self::package() ), array( $credential ) );

		self::with_exception_trace_args(
			static function () use ( $credential, $blueprint, $marker ): void {
				$exception = self::assert_throws(
					RuntimeException::class,
					static fn () => self::throw_from_unannotated_forwarding_frame( $credential, $blueprint )
				);
				$trace     = $exception->getTrace();

				self::assertSame( $credential, $trace[0]['args'][0] ?? null );
				self::assertSame( $blueprint, $trace[0]['args'][1] ?? null );
				self::assertStringNotContainsString( $marker, self::export_trace( $exception ) );
				self::assertStringNotContainsString( $marker, (string) $exception );
			}
		);
	}

	public function test_credential_bearing_blueprint_refuses_php_serialization_without_secret_leakage(): void {
		$marker    = 'private-storage-secret-marker';
		$blueprint = new PackageBlueprint( array( self::package() ), array( self::credential( secret: $marker ) ) );

		self::with_exception_trace_args(
			static function () use ( $blueprint, $marker ): void {
				$exception = self::assert_throws(
					Throwable::class,
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Assert native serialization refuses the private sensitive value.
					static fn (): string => serialize( $blueprint )
				);

				self::assertStringContainsString( 'Serialization', $exception->getMessage() );
				self::assertStringNotContainsString( $marker, $exception->getMessage() );
				self::assertStringNotContainsString( $marker, self::export_trace( $exception ) );
			}
		);
	}

	/** @return array<string, array{'constructor'|'parser'}> */
	public static function provide_secret_trace_redaction_cases(): array {
		return array(
			'constructor trace' => array( 'constructor' ),
			'parser trace'      => array( 'parser' ),
		);
	}

	/** @param 'constructor'|'parser' $source */
	#[DataProvider( 'provide_secret_trace_redaction_cases' )]
	public function test_credential_secret_is_redacted_from_constructor_and_parser_traces( string $source ): void {
		$canary      = 'constructor' === $source ? 'trace-secret-canary' : 'parser-trace-secret-canary';
		$parser_json = 'parser' === $source
			? str_replace( '"kind":"classic"', '"kind":""', self::blueprint_json( array( self::package() ), array( self::credential( secret: $canary ) ) ) )
			: '';

		self::with_exception_trace_args(
			static function () use ( $source, $canary, $parser_json ): void {
				$exception = self::assert_throws(
					InvalidArgumentException::class,
					static fn (): BlueprintCredential|PackageBlueprint => 'constructor' === $source
						? new BlueprintCredential( 'gh', 'Token', 'classic', array(), $canary . "\n", array( self::identity() ) )
						: PackageBlueprint::from_json( $parser_json )
				);

				self::assertStringNotContainsString( $canary, self::export_trace( $exception ) );
			}
		);
	}

	/** @return array<string, array{array<string, mixed>, ?string}> */
	public static function provide_credential_configuration_cases(): array {
		return array(
			'empty configuration'      => array( array(), '"configuration":{}' ),
			'structured configuration' => array(
				array(
					'options' => array(
						'retry'  => 2,
						'scopes' => array( 'read', 'archive' ),
					),
				),
				null,
			),
		);
	}

	/** @param array<string, mixed> $configuration */
	#[DataProvider( 'provide_credential_configuration_cases' )]
	public function test_empty_and_structured_credential_configuration_round_trips( array $configuration, ?string $expected_fragment ): void {
		$json = self::blueprint_json( array( self::package() ), array( self::credential( kind: 'custom', configuration: $configuration ) ) );

		self::assertSame( $json, PackageBlueprint::from_json( $json )->canonical_json() );
		if ( null !== $expected_fragment ) {
			self::assertStringContainsString( $expected_fragment, $json );
		}
	}

	public function test_named_constructor_preserves_validated_properties(): void {
		$package       = self::package();
		$credential    = self::credential();
		$without_creds = new PackageBlueprint( packages: array( $package ), credentials: array() );
		$with_creds    = new PackageBlueprint( packages: array( $package ), credentials: array( $credential ) );

		self::assertSame( array( $package ), $without_creds->packages );
		self::assertSame( array(), $without_creds->credentials );
		self::assertSame( array( $package ), $with_creds->packages );
		self::assertSame( array( $credential ), $with_creds->credentials );
	}

	/** @return array<string, array{array<array-key, mixed>, array<array-key, mixed>}> */
	public static function provide_invalid_blueprint_constructor_inputs(): array {
		$package    = self::package();
		$theme      = self::package( 'theme', 'example-theme', 'Example Theme' );
		$credential = self::credential();

		return array(
			'mismatched credential provider'       => array( array( $package ), array( self::credential( provider: 'bb', kind: 'app-password' ) ) ),
			'missing credential target package'    => array( array( $package ), array( self::credential( packages: array( self::identity( identifier: 'missing/missing.php' ) ) ) ) ),
			'duplicate package association'        => array( array( $package ), array( self::credential( label: 'First', secret: 'secret-one' ), self::credential( label: 'Second', secret: 'secret-two' ) ) ),
			'split equivalent credential material' => array( array( $package, $theme ), array( $credential, self::credential( packages: array( self::identity( 'theme', 'example-theme' ) ) ) ) ),
			'too many credentials'                 => array( array(), array_fill( 0, PackageBlueprint::MAX_CREDENTIALS + 1, $credential ) ),
			'too many packages'                    => array( array_fill( 0, PackageBlueprint::MAX_PACKAGES + 1, $package ), array() ),
			'duplicate packages'                   => array( array( $package, $package ), array() ),
			'foreign package item'                 => array( array( new \stdClass() ), array() ),
			'foreign credential item'              => array( array( $package ), array( new \stdClass() ) ),
			'string-keyed package map'             => array( array( 'unexpected' => $package ), array( $credential ) ),
			'non-zero-indexed package list'        => array( array( 1 => $package ), array( $credential ) ),
			'string-keyed credential map'          => array( array( $package ), array( 'unexpected' => $credential ) ),
			'non-zero-indexed credential list'     => array( array( $package ), array( 1 => $credential ) ),
		);
	}

	/**
	 * @param array<array-key, mixed> $packages
	 * @param array<array-key, mixed> $credentials
	 */
	#[DataProvider( 'provide_invalid_blueprint_constructor_inputs' )]
	public function test_constructor_rejects_invalid_packages_and_credentials( array $packages, array $credentials ): void {
		self::assert_throws(
			InvalidArgumentException::class,
			static fn (): PackageBlueprint => new PackageBlueprint( packages: $packages, credentials: $credentials ),
			'The portability blueprint is invalid.'
		);
	}

	public function test_public_lookup_role_travels_only_when_held_and_only_in_v3(): void {
		$lookup = self::credential( label: 'Lookup token', secret: 'lookup-secret', packages: array(), public_lookup: true );
		$plain  = self::credential( label: 'Package token', secret: 'package-secret' );
		$json   = self::blueprint_json( array( self::package() ), array( $lookup, $plain ) );
		$read   = PackageBlueprint::from_json( $json );

		self::assertStringContainsString( '"version":3', $json );
		self::assertSame( 1, substr_count( $json, '"public_lookup":true' ) );
		self::assertSame( $json, $read->canonical_json() );
		self::assertSame( array( true, false ), array_map( static fn ( BlueprintCredential $credential ): bool => $credential->public_lookup, $read->credentials ) );
		self::assertArrayNotHasKey( 'public_lookup', $plain->to_array() );

		foreach ( array(
			str_replace( '"public_lookup":true', '"public_lookup":false', $json ),
			str_replace( '"public_lookup":true', '"public_lookup":1', $json ),
			str_replace( '"version":3', '"version":2', $json ),
		) as $invalid ) {
			self::assert_throws( InvalidArgumentException::class, static fn (): PackageBlueprint => PackageBlueprint::from_json( $invalid ) );
		}

		$this->expectException( InvalidArgumentException::class );
		self::credential( label: 'Lookup token', secret: 'lookup-secret', packages: array() );
	}

	public function test_v2_documents_keep_their_bytes_and_secret_free_artifact_identity(): void {
		$credential = self::credential();
		$v2         = self::blueprint_json( array( self::package() ), array( $credential ), 2 );
		$read       = PackageBlueprint::from_json( $v2 );
		$read_other = PackageBlueprint::from_json( str_replace( '"secret":"secret"', '"secret":"rotated-secret"', $v2 ) );

		self::assertSame( hash( 'sha256', str_replace( ',"secret":"secret"', '', $v2 ) ), $read->artifact_identity() );
		self::assertSame( $read->artifact_identity(), $read_other->artifact_identity() );
		self::assertNotSame( $read->artifact_identity(), ( new PackageBlueprint( array( self::package() ), array( $credential ) ) )->artifact_identity() );
		self::assertFalse( $read->credentials[0]->public_lookup );
		self::assertStringContainsString( '"version":3', $read->canonical_json() );
	}

	public function test_dual_use_credential_is_one_record_and_one_lookup_per_provider(): void {
		$dual = self::credential( public_lookup: true );

		self::assertSame( array( self::identity() ), PackageBlueprint::from_json( self::blueprint_json( array( self::package() ), array( $dual ) ) )->credentials[0]->packages );
		self::assertCount(
			2,
			( new PackageBlueprint(
				array( self::package() ),
				array( $dual, self::credential( provider: 'bb', label: 'Other', kind: 'app-password', secret: 'other', packages: array(), public_lookup: true ) )
			) )->credentials
		);

		foreach ( array(
			self::credential( packages: array(), public_lookup: true ),
			self::credential( label: 'Second', secret: 'second-secret', packages: array(), public_lookup: true ),
		) as $second ) {
			self::assert_throws( InvalidArgumentException::class, static fn (): PackageBlueprint => new PackageBlueprint( array( self::package() ), array( $dual, $second ) ) );
		}
	}

	/** @return array<string, array{string}> */
	public static function provide_invalid_credential_secrets(): array {
		return array(
			'empty secret'          => array( '' ),
			'newline in secret'     => array( "line\nbreak" ),
			'exceeds 4096-byte cap' => array( str_repeat( 'x', 4097 ) ),
		);
	}

	#[DataProvider( 'provide_invalid_credential_secrets' )]
	public function test_rejects_invalid_credential_secrets( string $secret ): void {
		$this->expectException( InvalidArgumentException::class );
		self::credential( secret: $secret );
	}

	public function test_secret_changes_keep_artifact_identity_while_remaining_distinct_for_canonical_json_and_membership(): void {
		$known     = self::credential( secret: 'first-secret-marker' );
		$different = self::credential( secret: 'second-secret-marker' );
		$blueprint = new PackageBlueprint( array( self::package() ), array( $known ) );
		$changed   = new PackageBlueprint( array( self::package() ), array( $different ) );

		self::assertNotSame( $blueprint->canonical_json(), $changed->canonical_json() );
		self::assertSame( $blueprint->artifact_identity(), $changed->artifact_identity() );
		self::assertSame( $blueprint->artifact_identity(), PackageBlueprint::from_json( $changed->canonical_json() )->artifact_identity() );

		self::assert_throws(
			RuntimeException::class,
			static fn () => ( new SecretsFile( null, array() ) )->import_credentials_if_absent( $blueprint, $different ),
			'The portability credential is not part of this blueprint.'
		);
	}

	public function test_separately_scoped_credentials_with_shared_non_secret_profile_roundtrip_and_keep_secret_free_identity(): void {
		$packages     = array( self::package(), self::package( 'theme', 'example-theme', 'Example Theme' ) );
		$theme_id     = array( self::identity( 'theme', 'example-theme' ) );
		$first        = new PackageBlueprint( $packages, array( self::credential( secret: 'first-secret' ), self::credential( secret: 'second-secret', packages: $theme_id ) ) );
		$rotated      = new PackageBlueprint( $packages, array( self::credential( secret: 'zzz-rotated-first-secret' ), self::credential( secret: 'aaa-rotated-second-secret', packages: $theme_id ) ) );
		$first_read   = PackageBlueprint::from_json( $first->canonical_json() );
		$rotated_read = PackageBlueprint::from_json( $rotated->canonical_json() );

		self::assertCount( 2, $first_read->credentials );
		self::assertSame( $first->canonical_json(), $first_read->canonical_json() );
		self::assertSame( $first->artifact_identity(), $first_read->artifact_identity() );
		self::assertSame( $first_read->artifact_identity(), $rotated_read->artifact_identity() );
		self::assertSame(
			array_map( static fn ( BlueprintCredential $credential ): array => $credential->packages, $first_read->credentials ),
			array_map( static fn ( BlueprintCredential $credential ): array => $credential->packages, $rotated_read->credentials )
		);

		// A lookup-only credential with the same non-secret profile as a package credential also round-trips cleanly.
		$lookup_json = self::blueprint_json(
			array( self::package() ),
			array( self::credential( secret: 'package-secret' ), self::credential( secret: 'lookup-secret', packages: array(), public_lookup: true ) )
		);
		self::assertCount( 2, PackageBlueprint::from_json( $lookup_json )->credentials );
	}

	public function test_numeric_string_labels_and_themes_sort_by_strict_byte_order_without_secret_leakage_across_v2_and_v3(): void {
		$packages = array( self::package( 'theme', '1', 'Theme One' ), self::package( 'theme', '01', 'Theme Zero One' ) );
		$build    = static fn ( string $secret_one, string $secret_zero_one, int $version ): PackageBlueprint => PackageBlueprint::from_json(
			self::blueprint_json(
				$packages,
				array(
					self::credential( label: '1', secret: $secret_one, packages: array( self::identity( 'theme', '1' ) ) ),
					self::credential( label: '01', secret: $secret_zero_one, packages: array( self::identity( 'theme', '01' ) ) ),
				),
				$version
			)
		);

		foreach ( array( 2, 3 ) as $version ) {
			$context         = 'v' . $version;
			$read_original   = $build( 'secret-mmm', 'secret-zzz', $version );
			$read_rotated_01 = $build( 'secret-mmm', 'secret-aaa', $version );
			$read_rotated_1  = $build( 'secret-zzz-2', 'secret-zzz', $version );

			self::assertSame( array( '01', '1' ), array_column( $read_original->packages, 'identifier' ), $context );
			self::assertSame( array( '01', '1' ), array_column( $read_original->credentials, 'label' ), $context );
			self::assertSame( array( '01', '1' ), array_column( $read_rotated_01->credentials, 'label' ), $context );
			self::assertSame( array( '01', '1' ), array_column( $read_rotated_1->credentials, 'label' ), $context );
			self::assertSame( $read_original->artifact_identity(), $read_rotated_01->artifact_identity(), $context );
			self::assertSame( $read_original->artifact_identity(), $read_rotated_1->artifact_identity(), $context );
		}
	}

	public function test_legacy_writer_v2_and_v3_credential_orders_still_import_with_identical_secret_free_identity(): void {
		// 1. Legacy V2: old `<=>` ordered by `provider` (`bb` before `gh`) while canonical JSON `strcmp()` orders by `configuration`.
		$v2_new_json = self::blueprint_json(
			array( self::package(), self::package( 'theme', 'bb-theme', 'Bitbucket Theme', provider: 'bb', provider_repository_id: '456', repository: 'workspace/theme' ) ),
			array(
				self::credential( label: 'GitHub token', kind: 'fine-grained', configuration: array( 'owner' => 'acme' ), secret: 'gh-secret-one' ),
				self::credential( provider: 'bb', label: 'Bitbucket token', kind: 'app-password', configuration: array( 'username' => 'alice' ), secret: 'bb-secret-one', packages: array( self::identity( 'theme', 'bb-theme' ) ) ),
			),
			2
		);
		$v2_decoded  = json_decode( $v2_new_json, true, flags: JSON_THROW_ON_ERROR );
		self::assertSame( array( 'gh', 'bb' ), array_column( $v2_decoded['credentials'], 'provider' ) );
		$v2_decoded['credentials'] = array_reverse( $v2_decoded['credentials'] );
		$v2_read_legacy            = self::assert_legacy_order_identity( $v2_new_json, self::encode_json( $v2_decoded ), 'gh-secret-one', 'gh-secret-rotated' );
		self::assertSame( array( 'bb', 'gh' ), array_column( $v2_read_legacy->credentials, 'provider' ) );

		// 2. Legacy V3: old `<=>` ordered the 6-key package record before the 7-key lookup record (`[false, true]`).
		$v3_new_json = self::blueprint_json(
			array( self::package() ),
			array(
				self::credential( label: 'Lookup token', configuration: array( 'owner' => '' ), secret: 'lookup-secret-one', packages: array(), public_lookup: true ),
				self::credential( label: 'Package token', configuration: array( 'owner' => '' ), secret: 'package-secret-one' ),
			)
		);
		$v3_decoded  = json_decode( $v3_new_json, true, flags: JSON_THROW_ON_ERROR );
		self::assertSame( array( 'Lookup token', 'Package token' ), array_column( $v3_decoded['credentials'], 'label' ) );
		$v3_decoded['credentials'] = array_reverse( $v3_decoded['credentials'] );
		$v3_read_legacy            = self::assert_legacy_order_identity( $v3_new_json, self::encode_json( $v3_decoded ), 'lookup-secret-one', 'lookup-secret-rotated' );
		self::assertSame( array( false, true ), array_map( static fn ( BlueprintCredential $credential ): bool => $credential->public_lookup, $v3_read_legacy->credentials ) );

		// 3. Legacy V2 and V3: theme bindings '1' and '01' in legacy `<=>` order (`['1', '01']`) vs `strcmp()` (`['01', '1']`).
		$numeric_packages = array( self::package( 'theme', '1', 'Theme One' ), self::package( 'theme', '01', 'Theme Zero One' ) );
		$numeric_cred     = self::credential( label: 'Shared theme token', configuration: array( 'owner' => '' ), secret: 'numeric-secret-one', packages: array( self::identity( 'theme', '1' ), self::identity( 'theme', '01' ) ) );
		foreach ( array( 2, 3 ) as $version ) {
			$context  = 'v' . $version;
			$new_json = self::blueprint_json( $numeric_packages, array( $numeric_cred ), $version );
			$decoded  = json_decode( $new_json, true, flags: JSON_THROW_ON_ERROR );
			self::assertSame( array( '01', '1' ), array_column( $decoded['packages'], 'identifier' ), $context );
			self::assertSame( array( '01', '1' ), array_column( $decoded['credentials'][0]['packages'], 'identifier' ), $context );
			$decoded['packages']                   = array_reverse( $decoded['packages'] );
			$decoded['credentials'][0]['packages'] = array_reverse( $decoded['credentials'][0]['packages'] );
			$read_legacy                           = self::assert_legacy_order_identity( $new_json, self::encode_json( $decoded ), 'numeric-secret-one', 'numeric-secret-rotated', $context );
			self::assertSame( array( '1', '01' ), array_column( $read_legacy->credentials[0]->packages, 'identifier' ), $context );
		}
	}

	public function test_artifact_identity_changes_for_every_non_secret_credential_metadata_field(): void {
		$packages = array( self::package(), self::package( 'theme', 'example-theme', 'Example Theme' ) );
		$base     = new PackageBlueprint( $packages, array( self::credential( configuration: array( 'owner' => 'team' ), secret: 'secret-one' ) ) );
		$variants = array(
			'label'         => self::credential( label: 'Renamed', configuration: array( 'owner' => 'team' ), secret: 'secret-one' ),
			'kind'          => self::credential( kind: 'fine-grained', configuration: array( 'owner' => 'team' ), secret: 'secret-one' ),
			'configuration' => self::credential( configuration: array( 'owner' => 'other' ), secret: 'secret-one' ),
			'packages'      => self::credential( configuration: array( 'owner' => 'team' ), secret: 'secret-one', packages: array( self::identity( 'theme', 'example-theme' ) ) ),
			'public_lookup' => self::credential( configuration: array( 'owner' => 'team' ), secret: 'secret-one', public_lookup: true ),
		);

		foreach ( $variants as $field => $credential ) {
			self::assertNotSame( $base->artifact_identity(), ( new PackageBlueprint( $packages, array( $credential ) ) )->artifact_identity(), 'Expected artifact_identity() to change when ' . $field . ' changes.' );
		}
	}

	/** @return array<string, array{string}> */
	public static function provide_invalid_blueprint_json_cases(): array {
		$canonical = self::blueprint_json( array( self::package() ) );

		return array(
			'removed v1 created_at'   => array( str_replace( '"version":3', '"version":3,"created_at":"2026-07-20T00:00:00Z"', $canonical ) ),
			'invalid utf-8'           => array( "\xB1" ),
			'exceeds max bytes'       => array( str_repeat( ' ', PackageBlueprint::MAX_BYTES + 1 ) ),
			'exceeds max nesting'     => array( str_repeat( '{"record":', 17 ) . 'null' . str_repeat( '}', 17 ) ),
			'duplicate top-level key' => array( str_replace( '"format":"ran-booster-package-blueprint"', '"format":"invalid","format":"ran-booster-package-blueprint"', $canonical ) ),
			'non-canonical key order' => array( str_replace( '{"credentials":[],"format":"ran-booster-package-blueprint"', '{"format":"ran-booster-package-blueprint","credentials":[]', $canonical ) ),
		);
	}

	#[DataProvider( 'provide_invalid_blueprint_json_cases' )]
	public function test_rejects_invalid_and_non_canonical_blueprint_json( string $json ): void {
		$this->expectException( InvalidArgumentException::class );
		PackageBlueprint::from_json( $json );
	}

	public function test_package_identity_includes_its_type(): void {
		$result = new PackageBlueprint(
			array( self::package( identifier: 'example.php' ), self::package( 'theme', 'example.php', 'Example Theme' ) ),
			array( self::credential( packages: array( self::identity( identifier: 'example.php' ) ) ) )
		);

		self::assertCount( 2, $result->packages );
	}

	public function test_rejects_constructed_blueprint_when_canonical_encoding_exceeds_the_byte_limit(): void {
		$packages = array();
		for ( $index = 0; $index < PackageBlueprint::MAX_PACKAGES; ++$index ) {
			$packages[] = self::package(
				identifier: 'example-' . $index . '.php',
				display_name: str_repeat( '\\', 191 ),
				provider_repository_id: str_repeat( '\\', 191 ),
				repository: str_repeat( '\\', 512 ),
				branch: str_repeat( '\\', 255 )
			);
		}

		$this->expectException( InvalidArgumentException::class );
		( new PackageBlueprint( $packages ) )->canonical_json();
	}

	/** @return array<string, array{string, string}> */
	public static function provide_invalid_package_array_field_cases(): array {
		return array(
			'secret-adjacent access_token' => array( 'access_token', 'token-canary' ),
			'removed v1 private'           => array( 'private', 'removed' ),
			'removed v1 destination_slug'  => array( 'destination_slug', 'removed' ),
			'https with userinfo'          => array( 'repository', 'https://token-canary@example.test/owner/repository' ),
			'https with query'             => array( 'repository', 'https://example.test/owner/repository?token=token-canary' ),
			'https with fragment'          => array( 'repository', 'https://example.test/owner/repository#token-canary' ),
			'https url'                    => array( 'repository', 'https://evil.example/owner/repository' ),
			'http url'                     => array( 'repository', 'http://evil.example/owner/repository' ),
			'ssh url'                      => array( 'repository', 'ssh://git@evil.example/owner/repository' ),
			'scheme-relative url'          => array( 'repository', '//evil.example/owner/repository' ),
		);
	}

	#[DataProvider( 'provide_invalid_package_array_field_cases' )]
	public function test_rejects_unknown_removed_v1_and_url_locator_package_fields( string $field, string $value ): void {
		$record           = self::package()->to_array();
		$record[ $field ] = $value;

		$this->expectException( InvalidArgumentException::class );
		BlueprintPackage::from_array( $record );
	}

	public function test_management_equality_ignores_display_name_and_checks_every_authoritative_field(): void {
		self::assertTrue( self::package( display_name: 'Old Label' )->same_management_as( self::package( display_name: 'New Label' ) ) );

		$package = self::package();
		foreach ( array(
			self::package( identifier: 'other/other.php' ),
			self::package( provider: 'bb' ),
			self::package( provider_repository_id: '456' ),
			self::package( repository: 'owner/other' ),
			self::package( branch: 'develop' ),
			self::package( subdirectory: 'packages/example' ),
		) as $candidate ) {
			self::assertFalse( $package->same_management_as( $candidate ) );
		}

		self::assertFalse(
			self::package( identifier: 'example.php', display_name: 'Example' )->same_management_as( self::package( 'theme', 'example.php', 'Example' ) )
		);
	}

	/** @return array<string, array{string, string, ?string}> */
	public static function provide_invalid_branch_package_arguments(): array {
		return array(
			'empty display name'      => array( '', 'main', null ),
			'padded display name'     => array( ' padded ', 'main', null ),
			'newline display name'    => array( "line\nbreak", 'main', null ),
			'invalid utf-8 display'   => array( "\xB1", 'main', null ),
			'overlong display name'   => array( str_repeat( 'x', 192 ), 'main', null ),
			'padded subdirectory'     => array( 'Example', 'main', ' packages/example ' ),
			'overlong subdirectory'   => array( 'Example', 'main', str_repeat( 'x', 256 ) ),
			'empty branch on package' => array( 'Example', '', null ),
		);
	}

	#[DataProvider( 'provide_invalid_branch_package_arguments' )]
	public function test_rejects_invalid_branch_package_display_name_subdirectory_and_branch( string $display_name, string $branch, ?string $subdirectory ): void {
		$this->expectException( InvalidArgumentException::class );
		self::package( display_name: $display_name, branch: $branch, subdirectory: $subdirectory );
	}

	public function test_original_v1_bytes_normalize_to_one_current_branch_model(): void {
		$legacy    = '{"format":"ran-booster-package-blueprint","version":1,"packages":[{"type":"plugin","identifier":"example/example.php","display_name":"Example Plugin","provider":"gh","provider_repository_id":"123","repository":"owner/repository","branch":"main","subdirectory":null}],"credentials":[]}';
		$blueprint = PackageBlueprint::from_json( $legacy );
		$exported  = PackageBlueprint::from_json( $blueprint->canonical_json() );

		self::assertSame( self::package()->to_array(), $blueprint->packages[0]->to_array() );
		self::assertStringContainsString( '"version":' . PackageBlueprint::VERSION, $blueprint->canonical_json() );
		self::assertSame( hash( 'sha256', $legacy ), $blueprint->artifact_identity() );
		self::assertSame( hash( 'sha256', $blueprint->canonical_json() ), $exported->artifact_identity() );
		self::assertNotSame( $blueprint->artifact_identity(), $exported->artifact_identity() );
		self::assertSame( $exported->artifact_identity(), ( new PackageBlueprint( $blueprint->packages ) )->artifact_identity() );

		foreach ( array(
			str_replace( '"version":1', '"version":2', $legacy ),
			str_replace( '"branch":"main"', '"branch":""', $legacy ),
			str_replace( '"subdirectory":null', '"subdirectory":null,"selection":null', $legacy ),
			str_replace( '"branch":"main","subdirectory":null', '"subdirectory":null,"branch":"main"', $legacy ),
			$legacy . "\n",
		) as $invalid ) {
			self::assert_throws( InvalidArgumentException::class, static fn (): PackageBlueprint => PackageBlueprint::from_json( $invalid ) );
		}
	}

	public function test_mixed_sources_separate_tracking_selection_and_observations(): void {
		$release                 = self::release_record();
		$release['requirements'] = self::requirements(
			'selected_package',
			array(
				'artifact_sha256' => str_repeat( 'b', 64 ),
				'version'         => '1.2.3',
			),
			array(
				'requires_php'       => '8.2',
				'requires_wordpress' => null,
				'requires_plugins'   => array( 'example' ),
			)
		);
		$package                 = BlueprintPackage::from_array( $release );
		$blueprint               = new PackageBlueprint( array( self::package(), $package ) );
		$roundtrip               = PackageBlueprint::from_json( $blueprint->canonical_json() );

		self::assertSame( $blueprint->canonical_json(), $roundtrip->canonical_json() );
		self::assertSame( 'prerelease', $package->release_configuration?->channel() );
		self::assertSame( '', $package->branch );

		unset( $release['selection'], $release['requirements'] );
		self::assertTrue( $package->same_management_as( BlueprintPackage::from_array( $release ) ) );

		$release['source']['channel'] = 'stable';
		self::assertFalse( $package->same_management_as( BlueprintPackage::from_array( $release ) ) );
	}

	/** @return array<string, array{'source'|'selection'|'requirements', mixed, bool}> */
	public static function provide_v2_release_record_contradictions(): array {
		return array(
			'unknown source kind'                   => array( 'source', array( 'kind' => 'unknown' ), true ),
			'branch field on release source'        => array( 'source', array( 'branch' => 'main' ), true ),
			'mismatched release metadata file'      => array( 'source', array( 'metadata_file' => 'wrong.php' ), true ),
			'mismatched release package root'       => array( 'source', array( 'package_root' => 'wrong' ), true ),
			'invalid release channel'               => array( 'source', array( 'channel' => 'latest' ), true ),
			'null selection'                        => array( 'selection', null, false ),
			'branch commit selection on release'    => array( 'selection', array( 'commit' => str_repeat( 'a', 40 ) ), false ),
			'zero artifact size'                    => array( 'selection', array( 'artifact_size' => 0 ), true ),
			'unknown selection fingerprint field'   => array( 'selection', array( 'fingerprint' => 'local-authority' ), true ),
			'selected package missing release hash' => array( 'requirements', self::requirements( 'selected_package', array( 'commit' => str_repeat( 'a', 40 ) ) ), false ),
			'selected package mismatched digest'    => array( 'requirements', self::requirements( 'selected_package', array( 'artifact_sha256' => str_repeat( 'c', 64 ) ) ), false ),
			'plugin with parent theme declaration'  => array( 'requirements', self::requirements( 'installed_headers', declarations: array( 'parent_theme' => 'parent' ) ), false ),
			'non-version php requirement'           => array( 'requirements', self::requirements( 'installed_headers', declarations: array( 'requires_php' => '>=8.2' ) ), false ),
			'duplicate required plugin slugs'       => array( 'requirements', self::requirements( 'installed_headers', declarations: array( 'requires_plugins' => array( 'same', 'same' ) ) ), false ),
		);
	}

	/** @param 'source'|'selection'|'requirements' $section */
	#[DataProvider( 'provide_v2_release_record_contradictions' )]
	public function test_v2_rejects_source_and_selected_identity_contradictions( string $section, mixed $override, bool $merge ): void {
		$candidate = self::release_record();
		if ( $merge ) {
			self::assertIsArray( $candidate[ $section ] );
			self::assertIsArray( $override );
			$candidate[ $section ] = array_merge( $candidate[ $section ], $override );
		} else {
			$candidate[ $section ] = $override;
		}

		$this->expectException( InvalidArgumentException::class );
		BlueprintPackage::from_array( $candidate );
	}

	public function test_branch_selection_and_empty_observations_roundtrip_without_claiming_identity(): void {
		$record                 = self::package()->to_array();
		$record['selection']    = array( 'commit' => str_repeat( 'a', 64 ) );
		$record['requirements'] = self::requirements( 'installed_headers' );
		$json                   = self::blueprint_json( array( BlueprintPackage::from_array( $record ) ) );

		self::assertStringContainsString( '"declarations":{}', $json );
		self::assertStringContainsString( '"observed_identity":{}', $json );
		self::assertSame( $json, PackageBlueprint::from_json( $json )->canonical_json() );

		$record['requirements']['basis'] = 'selected_package';
		$this->expectException( InvalidArgumentException::class );
		BlueprintPackage::from_array( $record );
	}

	public function test_release_asset_blueprint_accepts_null_commit_for_commitless_providers(): void {
		$record                        = self::release_record();
		$record['selection']['commit'] = null;
		$package                       = BlueprintPackage::from_array( $record );

		self::assertIsArray( $package->selection );
		self::assertArrayHasKey( 'commit', $package->selection );
		self::assertNull( $package->selection['commit'] );

		$json = self::blueprint_json( array( $package ) );
		self::assertSame( $json, PackageBlueprint::from_json( $json )->canonical_json() );
		self::assertStringContainsString( '"commit":null', $json );
	}

	/**
	 * Asserts that $callback throws an instance of $expected_class and returns it.
	 *
	 * @template T of Throwable
	 * @param class-string<T>  $expected_class
	 * @param Closure(): mixed $callback
	 * @return T
	 */
	private static function assert_throws( string $expected_class, Closure $callback, ?string $expected_message = null ): Throwable {
		$caught = null;
		try {
			$callback();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			$caught = $failure;
		}

		self::assertInstanceOf( $expected_class, $caught );
		if ( null !== $expected_message ) {
			self::assertSame( $expected_message, $caught->getMessage() );
		}

		return $caught;
	}

	/** @param Closure(): void $callback */
	private static function with_exception_trace_args( Closure $callback ): void {
		$previous = ini_get( 'zend.exception_ignore_args' );
		self::assertIsString( $previous );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Test-only setting forces exception trace arguments on for redaction assertions.
		self::assertNotFalse( ini_set( 'zend.exception_ignore_args', '0' ) );

		try {
			$callback();
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the test process setting after trace redaction assertions.
			ini_set( 'zend.exception_ignore_args', $previous );
		}

		self::assertSame( $previous, ini_get( 'zend.exception_ignore_args' ) );
	}

	private static function export_trace( Throwable $exception ): string {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test-only inspection proves sensitive values stay redacted in traces.
		return var_export( $exception->getTrace(), true );
	}

	private static function assert_legacy_order_identity(
		string $new_json,
		string $legacy_json,
		string $secret,
		string $rotated_secret,
		string $context = ''
	): PackageBlueprint {
		self::assertNotSame( $new_json, $legacy_json, $context );
		$read_new     = PackageBlueprint::from_json( $new_json );
		$read_legacy  = PackageBlueprint::from_json( $legacy_json );
		$read_rotated = PackageBlueprint::from_json( str_replace( $secret, $rotated_secret, $legacy_json ) );

		self::assertSame( $read_new->artifact_identity(), $read_legacy->artifact_identity(), $context );
		self::assertSame( $read_legacy->artifact_identity(), $read_rotated->artifact_identity(), $context );

		return $read_legacy;
	}

	/**
	 * @param list<BlueprintPackage>         $packages
	 * @param list<BlueprintCredential>|null $credentials
	 */
	private static function blueprint_json( array $packages, ?array $credentials = null, int $version = PackageBlueprint::VERSION ): string {
		$blueprint = null === $credentials ? new PackageBlueprint( $packages ) : new PackageBlueprint( $packages, $credentials );
		$json      = $blueprint->canonical_json();

		return 2 === $version ? str_replace( '"version":3', '"version":2', $json ) : $json;
	}

	/** @param array<string, mixed> $document */
	private static function encode_json( array $document ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure canonical contract fixture outside WordPress.
		return json_encode( $document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * @param array<string, mixed>                            $configuration
	 * @param list<array{type:string,identifier:string}>|null $packages
	 */
	private static function credential(
		string $provider = 'gh',
		string $label = 'Token',
		string $kind = 'classic',
		array $configuration = array(),
		string $secret = 'secret',
		?array $packages = null,
		?bool $public_lookup = null
	): BlueprintCredential {
		$resolved_packages = $packages ?? array( self::identity() );

		return null === $public_lookup
			? new BlueprintCredential( $provider, $label, $kind, $configuration, $secret, $resolved_packages )
			: new BlueprintCredential( $provider, $label, $kind, $configuration, $secret, $resolved_packages, $public_lookup );
	}

	/**
	 * @param array<string, mixed> $observed_identity
	 * @param array<string, mixed> $declarations
	 * @return array{basis:string,observed_identity:array<string,mixed>,declarations:array<string,mixed>}
	 */
	private static function requirements( string $basis, array $observed_identity = array(), array $declarations = array() ): array {
		return array(
			'basis'             => $basis,
			'observed_identity' => $observed_identity,
			'declarations'      => $declarations,
		);
	}

	/** @return array<string, mixed> */
	private static function release_record(): array {
		$record              = self::package( identifier: 'release/release.php' )->to_array();
		$record['source']    = array(
			'kind'          => 'release_asset',
			'channel'       => 'prerelease',
			'package_root'  => 'release',
			'metadata_file' => 'release.php',
		);
		$record['selection'] = array(
			'release_id'      => '123',
			'tag'             => 'v1.2.3',
			'version'         => '1.2.3',
			'commit'          => str_repeat( 'a', 40 ),
			'artifact_id'     => '456',
			'artifact_sha256' => str_repeat( 'b', 64 ),
			'artifact_size'   => 100,
		);

		return $record;
	}

	private static function package(
		string $type = 'plugin',
		string $identifier = 'example/example.php',
		string $display_name = 'Example Plugin',
		string $provider = 'gh',
		string $provider_repository_id = '123',
		string $repository = 'owner/repository',
		string $branch = 'main',
		?string $subdirectory = null
	): BlueprintPackage {
		return new BlueprintPackage( $type, $identifier, $display_name, $provider, $provider_repository_id, $repository, $branch, $subdirectory );
	}

	/** @return array{type:string,identifier:string} */
	private static function identity( string $type = 'plugin', string $identifier = 'example/example.php' ): array {
		return array(
			'type'       => $type,
			'identifier' => $identifier,
		);
	}

	private static function throw_from_unannotated_forwarding_frame( BlueprintCredential $credential, PackageBlueprint $blueprint ): void {
		if ( 'gh' !== $credential->provider || array() === $blueprint->packages ) {
			throw new RuntimeException( 'Synthetic forwarding fixture is invalid.' );
		}
		throw new RuntimeException( 'Synthetic forwarding failure.' );
	}

	/** @return array<string, string> */
	private static function inspection_outputs( mixed $value ): array {
		ob_start();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_dump -- Test-only inspection of default object dumping behavior.
		var_dump( $value );
		$dump = ob_get_clean();
		self::assertIsString( $dump );

		return array(
			'var_dump'        => $dump,
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Test-only inspection of default object printing behavior.
			'print_r'         => print_r( $value, true ),
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test-only inspection of default object export behavior.
			'var_export'      => var_export( $value, true ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test-only inspection of default JSON object projection.
			'json'            => json_encode( $value, JSON_THROW_ON_ERROR ),
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test-only inspection of array casting behavior.
			'array_cast'      => var_export( (array) $value, true ),
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Test-only inspection of public-object-variable behavior.
			'get_object_vars' => var_export( get_object_vars( is_object( $value ) ? $value : (object) $value ), true ),
		);
	}
}
