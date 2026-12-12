<?php
/**
 * Contract tests for Booster Provider API value objects, capabilities, and host boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Extension\ExtensionMetadata;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\MetadataRules;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderSetupMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseAcquisitionRejected;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseCandidateListing;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseInspectionRejected;
use RAN\RepositoryProvider\RepositoryReleaseInspector;
use RAN\RepositoryProvider\RepositoryReleaseMetadata;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargets;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquirer;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;

final class ProviderContractsTest extends TestCase {
	public function test_release_native_targets_are_one_exact_typed_capability(): void {
		self::assertTrue( ( new \ReflectionClass( RepositoryReleaseNativeTargets::class ) )->isSubclassOf( \RAN\Provider\ProviderCapability::class ) );
		self::assertSame(
			array( 'has_registered_native_target', 'create_native_target' ),
			get_class_methods( RepositoryReleaseNativeTargets::class )
		);
		$factory = new \ReflectionMethod( RepositoryReleaseNativeTargets::class, 'create_native_target' );
		self::assertSame( RepositoryReleaseNativeTarget::class, (string) $factory->getReturnType() );
		self::assertSame(
			array( 'package_type', 'repository', 'metadata_file', 'package_root', 'installed_identifier', 'channel', 'deployment_policy' ),
			array_map( static fn ( \ReflectionParameter $parameter ): string => $parameter->name, $factory->getParameters() )
		);
		self::assertSame( RepositoryReference::class, (string) $factory->getParameters()[1]->getType() );
		self::assertSame(
			array( 'matches_check_source', 'register', 'status', 'refresh' ),
			get_class_methods( RepositoryReleaseNativeTarget::class )
		);
	}

	public function test_native_check_source_matcher_preserves_named_scalar_contract(): void {
		$method = new \ReflectionMethod( RepositoryReleaseNativeTarget::class, 'matches_check_source' );
		self::assertSame( 'bool', (string) $method->getReturnType() );
		self::assertSame( array( 'runtime_provider', 'repository_identity', 'channel' ), array_map( static fn ( \ReflectionParameter $parameter ): string => $parameter->getName(), $method->getParameters() ) );
		self::assertSame( array( 'string', 'string', 'string' ), array_map( static fn ( \ReflectionParameter $parameter ): string => (string) $parameter->getType(), $method->getParameters() ) );
	}

	public function test_release_native_target_status_is_bounded_and_contains_no_generic_payload(): void {
		$status = new RepositoryReleaseNativeTargetStatus(
			true,
			'2.0.0',
			'newer',
			1_700_000_000,
			1_700_003_600,
			'',
			'release_identity_verified',
			'v2.0.0',
			'2.0.0',
			'2.0.0',
			'42'
		);
		self::assertTrue( $status->active );
		self::assertSame(
			array( 'active', 'offered_version', 'version_relationship', 'last_check', 'next_check', 'failure_code', 'candidate_code', 'candidate_release_tag', 'candidate_release_version', 'candidate_package_header_version', 'candidate_provider_release_id' ),
			array_map(
				static fn ( \ReflectionProperty $property ): string => $property->name,
				( new \ReflectionClass( RepositoryReleaseNativeTargetStatus::class ) )->getProperties( \ReflectionProperty::IS_PUBLIC )
			)
		);
		$this->expectException( \InvalidArgumentException::class );
		new RepositoryReleaseNativeTargetStatus( false, str_repeat( '1', 65 ) );
	}

	#[DataProvider( 'invalid_native_target_provider_release_identity' )]
	public function test_release_native_target_status_rejects_unverified_provider_release_identity(
		string $candidate_code,
		string $candidate_release_tag,
		string $candidate_release_version,
		string $candidate_package_header_version
	): void {
		$this->expectException( \InvalidArgumentException::class );
		new RepositoryReleaseNativeTargetStatus(
			true,
			'2.0.0',
			'newer',
			1_700_000_000,
			1_700_003_600,
			'',
			$candidate_code,
			$candidate_release_tag,
			$candidate_release_version,
			$candidate_package_header_version,
			'42'
		);
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function invalid_native_target_provider_release_identity(): array {
		return array(
			'missing candidate evidence'     => array( '', '', '', '' ),
			'unverified candidate code'      => array( 'release_version_mismatch', 'v2.0.0', '2.0.0', '2.0.0' ),
			'missing package header version' => array( 'release_identity_verified', 'v2.0.0', '2.0.0', '' ),
		);
	}

	public function test_release_candidate_listing_is_one_exact_typed_capability(): void {
		self::assertTrue( ( new \ReflectionClass( RepositoryReleaseCandidateListing::class ) )->isSubclassOf( \RAN\Provider\ProviderCapability::class ) );

		$methods = get_class_methods( RepositoryReleaseCandidateListing::class );
		self::assertSame( array( 'list_release_candidates' ), $methods );

		$method = new \ReflectionMethod( RepositoryReleaseCandidateListing::class, 'list_release_candidates' );
		self::assertSame( RepositoryReleaseCandidateList::class, (string) $method->getReturnType() );
		self::assertSame(
			array( 'package_type', 'repository', 'channel' ),
			array_map( static fn ( \ReflectionParameter $parameter ): string => $parameter->name, $method->getParameters() )
		);
		self::assertSame( RepositoryReference::class, (string) $method->getParameters()[1]->getType() );
	}

	public function test_release_candidate_values_are_bounded_and_typed(): void {
		$long_asset_name = str_repeat( 'a', 216 ) . '.zip';
		$candidate       = new RepositoryReleaseCandidate(
			'42',
			'v1.2.3',
			'1.2.3',
			false,
			'2026-08-17T12:00:00Z',
			array( 'example-1.2.3+build.zip', $long_asset_name )
		);
		$list            = new RepositoryReleaseCandidateList( array( $candidate ) );

		self::assertSame( array( $candidate ), $list->candidates );
		self::assertSame( '42', $candidate->provider_release_id );
		self::assertSame( array( 'example-1.2.3+build.zip', $long_asset_name ), $candidate->expected_asset_names );
		self::assertNull( $candidate->publication_immutable );
		self::assertNull( $candidate->provenance_verified );
	}

	public function test_release_candidate_and_inspection_preserve_nullable_immutability_facts(): void {
		$states = array( null, false, true );
		foreach ( $states as $publication_immutable ) {
			foreach ( $states as $provenance_verified ) {
				$candidate  = new RepositoryReleaseCandidate(
					'42',
					'v1.2.3',
					'1.2.3',
					false,
					'2026-08-17T12:00:00Z',
					array( 'example-1.2.3.zip' ),
					'asset-42',
					str_repeat( 'a', 64 ),
					$publication_immutable,
					$provenance_verified
				);
				$inspection = new RepositoryReleaseInspection(
					'42',
					'v1.2.3',
					'1.2.3',
					str_repeat( 'a', 40 ),
					'example-plugin',
					'example.php',
					'provider:v2:0123456789abcdef',
					'asset-42',
					str_repeat( 'a', 64 ),
					$publication_immutable,
					$provenance_verified
				);

				self::assertSame( $publication_immutable, $candidate->publication_immutable );
				self::assertSame( $provenance_verified, $candidate->provenance_verified );
				self::assertSame( $publication_immutable, $inspection->publication_immutable );
				self::assertSame( $provenance_verified, $inspection->provenance_verified );
			}
		}
	}

	public function test_release_candidate_immutability_facts_agree_with_updater_automatic_eligibility(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/ran/wp-release-updater/runtime.php';

		$updater_class  = new \ReflectionClass( \RAN\WPReleaseUpdater\V1\WordPress\NativePackageUpdater::class );
		$updater_method = $updater_class->getMethod( 'automatic_eligible' );
		$updater        = $updater_class->newInstanceWithoutConstructor();
		$updater_class->getProperty( 'policy' )->setValue( $updater, 'automatic' );

		foreach ( array( false, true ) as $publication_immutable ) {
			foreach ( array( false, true ) as $provenance_verified ) {
				$candidate  = new RepositoryReleaseCandidate(
					'42',
					'v1.2.3',
					'1.2.3',
					false,
					'2026-08-17T12:00:00Z',
					array( 'example-1.2.3.zip' ),
					'asset-42',
					str_repeat( 'a', 64 ),
					$publication_immutable,
					$provenance_verified
				);
				$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
					array(
						'artifact_filename'          => 'example-1.2.3.zip',
						'artifact_identity'          => 'asset-42',
						'artifact_sha256'            => str_repeat( 'a', 64 ),
						'artifact_size'              => 1024,
						'assurance_facts'            => array(
							'exact_artifact_identity'    => true,
							'exact_commit_identity'      => true,
							'exact_reacquisition_supported' => true,
							'exact_release_identity'     => true,
							'provenance_verified'        => (bool) $candidate->provenance_verified,
							'publication_immutable'      => (bool) $candidate->publication_immutable,
							'repository_identity_stable' => true,
							'trusted_digest_source'      => true,
						),
						'canonical_update_uri'       => 'https://github.com/owner/example',
						'channel'                    => 'stable',
						'commit_identity'            => str_repeat( 'b', 40 ),
						'installed_package_identity' => 'example/example.php',
						'prerelease'                 => false,
						'provider_code'              => 'github',
						'release_identity'           => $candidate->provider_release_id,
						'repository_identity'        => '123456',
						'repository_locator'         => 'owner/example',
						'tag'                        => $candidate->tag,
						'target_type'                => 'plugin',
						'version'                    => $candidate->version,
					)
				);

				$updater_eligible = $updater_method->invoke( $updater, $descriptor );
				$expected         = true === $candidate->publication_immutable && true === $candidate->provenance_verified;
				self::assertSame( $expected, $updater_eligible );
			}
		}
	}

	public function test_release_listing_metadata_is_optional_and_preserves_unknown_search_state(): void {
		foreach ( array( new RepositoryReleaseCandidateList( array() ), new RepositoryReleaseCandidateList( candidates: array() ) ) as $legacy ) {
			self::assertNull( $legacy->search_exhausted );
			self::assertNull( $legacy->diagnostics );
		}
		foreach ( array( null, false, true, 0, 1, 'false', array(), new \stdClass() ) as $search ) {
			$list = new RepositoryReleaseCandidateList( candidates: array(), search_exhausted: $search );
			self::assertSame( is_bool( $search ) ? $search : null, $list->search_exhausted );
			self::assertNull( $list->diagnostics );
		}
	}

	public function test_release_listing_observations_project_identity_away_and_survive_repeated_boundaries(): void {
		$report   = array(
			'scanned_count' => 40,
			'dropped_count' => 9,
			'drops'         => array_fill(
				0,
				8,
				array(
					'release_identity' => '42',
					'tag'              => 'V1.2+RC.1',
					'reason'           => 'release_draft',
				)
			),
			'truncated'     => true,
		);
		$expected = array(
			'scanned_count' => 40,
			'dropped_count' => 9,
			'drops'         => array_fill(
				0,
				8,
				array(
					'reason' => 'release_draft',
					'tag'    => 'V1.2+RC.1',
				)
			),
			'truncated'     => true,
		);
		foreach ( array( false, true ) as $search ) {
			$list = new RepositoryReleaseCandidateList( array(), $search, $report );
			self::assertSame( $search, $list->search_exhausted );
			self::assertSame( $expected, $list->diagnostics );
			self::assertSame( $expected, RepositoryReleaseCandidateList::normalize_diagnostics( $list->diagnostics, projected: true ) );
		}
		foreach ( array( array( 8, false ), array( 40, true ) ) as list( $count, $truncated ) ) {
			$report['dropped_count']   = $count;
			$expected['dropped_count'] = $count;
			$report['truncated']       = $truncated;
			$expected['truncated']     = $truncated;
			self::assertSame( $expected, RepositoryReleaseCandidateList::normalize_diagnostics( $report ) );
		}
		$empty = array(
			'scanned_count' => 0,
			'dropped_count' => 0,
			'drops'         => array(),
			'truncated'     => false,
		);
		self::assertSame( $empty, ( new RepositoryReleaseCandidateList( array(), true, $empty ) )->diagnostics );
	}

	public function test_release_listing_preserves_every_closed_reason_and_omits_unknown_samples(): void {
		foreach ( array( 'release_metadata_invalid', 'release_immutable_invalid', 'release_publication_invalid', 'release_page_invalid', 'release_draft', 'tag_not_version', 'prerelease_not_allowed' ) as $reason ) {
			$report = self::listing_report(
				array(
					'release_identity' => null,
					'tag'              => 'v1.2',
					'reason'           => $reason,
				)
			);
			self::assertSame(
				array(
					array(
						'reason' => $reason,
						'tag'    => 'v1.2',
					),
				),
				( new RepositoryReleaseCandidateList( array(), null, $report ) )->diagnostics['drops'] ?? null
			);
		}
		foreach ( array( 'future_reason', 'digest_missing', '<script>remote sentence</script>' ) as $unknown ) {
			$report                  = self::listing_report(
				array(
					'release_identity' => '42',
					'tag'              => 'v1.2',
					'reason'           => $unknown,
				)
			);
			$report['drops'][]       = array(
				'release_identity' => null,
				'tag'              => null,
				'reason'           => 'release_draft',
			);
			$report['scanned_count'] = 3;
			$report['dropped_count'] = 2;
			$expected                = array(
				'scanned_count' => 3,
				'dropped_count' => 2,
				'drops'         => array(
					array(
						'reason' => 'release_draft',
						'tag'    => null,
					),
				),
				'truncated'     => true,
			);
			self::assertSame( $expected, RepositoryReleaseCandidateList::normalize_diagnostics( $report ) );
			self::assertSame( $expected, RepositoryReleaseCandidateList::normalize_diagnostics( $expected, projected: true ) );
			$report['drops']           = array( $report['drops'][0] );
			$report['dropped_count']   = 1;
			$expected['dropped_count'] = 1;
			$expected['drops']         = array();
			self::assertSame( $expected, RepositoryReleaseCandidateList::normalize_diagnostics( $report ) );
			self::assertSame( $expected, RepositoryReleaseCandidateList::normalize_diagnostics( $expected, projected: true ) );
		}
	}

	public function test_display_projection_validation_requires_consistent_incomplete_samples(): void {
		$projection = array(
			'scanned_count' => 3,
			'dropped_count' => 2,
			'drops'         => array(),
			'truncated'     => true,
		);
		self::assertSame( $projection, RepositoryReleaseCandidateList::normalize_diagnostics( $projection, projected: true ) );
		self::assertNull( RepositoryReleaseCandidateList::normalize_diagnostics( $projection ) );
		foreach ( array( array( 'truncated' => false ), array( 'scanned_count' => 41 ), array( 'dropped_count' => 0 ), array( 'message' => 'remote prose' ) ) as $invalid ) {
			self::assertNull( RepositoryReleaseCandidateList::normalize_diagnostics( array_replace( $projection, $invalid ), projected: true ) );
		}
	}

	#[DataProvider( 'listing_tags' )]
	public function test_release_listing_screens_the_original_whole_tag_without_changing_its_reason( mixed $tag, ?string $expected ): void {
		$report = self::listing_report(
			array(
				'release_identity' => '42',
				'tag'              => $tag,
				'reason'           => 'tag_not_version',
			)
		);
		$list   = new RepositoryReleaseCandidateList( array(), null, $report );
		self::assertSame(
			array(
				array(
					'reason' => 'tag_not_version',
					'tag'    => $expected,
				),
			),
			$list->diagnostics['drops'] ?? null
		);
	}

	/** @return iterable<string,array{mixed,?string}> */
	public static function listing_tags(): iterable {
		foreach ( array( '123', 'v1.2', 'v1.2.3', '1.2.3.4', 'release-1.2.3', '01.2.3', 'V1.2+RC.1', str_repeat( 'v.', 60 ) ) as $tag ) {
			yield 'original ' . $tag => array( $tag, $tag );
		}
		foreach ( array( null, false, 123, array(), new \stdClass(), '', ' v1.2', 'v1.2 ', "v1.2\n", "v1.2\0", "v1.2\x7f", 'v1.é', 'v1.2/path', 'C:\\private', 'v1.2%2Fpath', '<b>v1.2</b>', 'https://user:pass@example.test/?token=abc', 'ghp_example', 'client_secret', 'token_expired', 'sha256_abc', str_repeat( 'a', 64 ), 'ZXYabcdefghijklmnopqrstuvw', str_repeat( 'v.', 60 ) . 'x', str_repeat( 'v.', 60 ) . 'ghp_example', str_repeat( 'v.', 58 ) . 'vsecret_value' ) as $index => $tag ) {
			yield 'withheld ' . $index => array( $tag, null );
		}
	}

	#[DataProvider( 'malformed_listing_reports' )]
	public function test_invalid_optional_diagnostics_never_change_valid_candidate_order( mixed $report ): void {
		$newer = new RepositoryReleaseCandidate( '42', 'v1.2.3', '1.2.3', false, '2026-08-17T12:00:00Z', array( 'example.zip' ) );
		$older = new RepositoryReleaseCandidate( '41', 'v1.2.2', '1.2.2', false, '2026-08-16T12:00:00Z', array( 'example.zip' ) );
		$list  = new RepositoryReleaseCandidateList( array( $newer, $older ), true, $report );
		self::assertSame( array( $newer, $older ), $list->candidates );
		self::assertTrue( $list->search_exhausted );
		self::assertNull( $list->diagnostics );
	}

	/** @return iterable<string,array{mixed}> */
	public static function malformed_listing_reports(): iterable {
		$drop   = array(
			'release_identity' => '42',
			'tag'              => 'v1.2',
			'reason'           => 'release_draft',
		);
		$report = self::listing_report( $drop );
		foreach ( array( null, false, 1, 'remote prose', new \stdClass(), array() ) as $index => $value ) {
			yield 'report type ' . $index => array( $value );
		}
		foreach ( array(
			'scanned_count' => array( null, true, '1', 1.0, -1, 0, 41 ),
			'dropped_count' => array( null, false, '1', 1.0, -1, 0, 2 ),
			'drops'         => array( null, false, 'rows', new \stdClass(), array( 1 => $drop ), array( null ), array_fill( 0, 9, $drop ) ),
			'truncated'     => array( null, 0, 'false', true ),
		) as $key => $values ) {
			$missing = $report;
			unset( $missing[ $key ] );
			yield 'missing ' . $key => array( $missing );
			foreach ( $values as $index => $value ) {
				yield $key . ' invalid ' . $index => array( array_replace( $report, array( $key => $value ) ) );
			}
		}
		yield 'extra report field' => array( $report + array( 'message' => 'remote prose' ) );
		foreach ( array( 42, '0', '01', '-1', str_repeat( '9', 20 ), 'private-id' ) as $identity ) {
			yield 'identity ' . $identity => array( self::listing_report( array_replace( $drop, array( 'release_identity' => $identity ) ) ) );
		}
		foreach ( array( 'tag', 'reason' ) as $key ) {
			$missing = $drop;
			unset( $missing[ $key ] );
			yield 'missing row ' . $key => array( self::listing_report( $missing ) );
		}
		yield 'nonstring reason' => array( self::listing_report( array_replace( $drop, array( 'reason' => array() ) ) ) );
		yield 'extra row field' => array( self::listing_report( $drop + array( 'message' => 'remote prose' ) ) );
		yield 'undersampled wire' => array(
			array_replace(
				$report,
				array(
					'scanned_count' => 3,
					'dropped_count' => 2,
					'truncated'     => true,
				)
			),
		);
		yield 'empty undersampled wire' => array(
			array_replace(
				$report,
				array(
					'drops'     => array(),
					'truncated' => true,
				)
			),
		);
		yield 'projection supplied as wire' => array(
			self::listing_report(
				array(
					'reason' => 'release_draft',
					'tag'    => null,
				)
			),
		);
		yield 'contradictory projection' => array(
			array_replace(
				$report,
				array(
					'drops'         => array(
						array(
							'reason' => 'release_draft',
							'tag'    => null,
						),
					),
					'scanned_count' => 3,
					'dropped_count' => 2,
				)
			),
		);
		yield 'mixed wire and projection' => array(
			array_replace(
				$report,
				array(
					'scanned_count' => 3,
					'dropped_count' => 2,
					'drops'         => array(
						$drop,
						array(
							'reason' => 'release_draft',
							'tag'    => null,
						),
					),
				)
			),
		);
	}

	/**
	 * @param array<string,mixed> $drop
	 * @return array{scanned_count:int,dropped_count:int,drops:list<array<string,mixed>>,truncated:bool}
	 */
	private static function listing_report( array $drop ): array {
		return array(
			'scanned_count' => 1,
			'dropped_count' => 1,
			'drops'         => array( $drop ),
			'truncated'     => false,
		);
	}

	public function test_release_candidate_list_rejects_unbounded_lists(): void {
		$candidate = new RepositoryReleaseCandidate(
			'42',
			'v1.2.3',
			'1.2.3',
			false,
			'2026-08-17T12:00:00Z',
			array( 'example-1.2.3.zip' )
		);

		$this->expectException( \InvalidArgumentException::class );
		new RepositoryReleaseCandidateList( array_fill( 0, 9, $candidate ) );
	}

	public function test_release_candidate_list_rejects_duplicate_identities(): void {
		$candidate = new RepositoryReleaseCandidate(
			'42',
			'v1.2.3',
			'1.2.3',
			false,
			'2026-08-17T12:00:00Z',
			array( 'example-1.2.3.zip' )
		);

		$this->expectException( \InvalidArgumentException::class );
		new RepositoryReleaseCandidateList(
			array(
				$candidate,
				new RepositoryReleaseCandidate(
					'42',
					'v1.2.4',
					'1.2.4',
					false,
					'2026-08-18T12:00:00Z',
					array( 'example-1.2.4.zip' )
				),
			)
		);
	}

	public function test_release_candidate_rejects_unbounded_provider_values(): void {
		$this->expectException( \InvalidArgumentException::class );
		new RepositoryReleaseCandidate(
			'42',
			"invalid\ntag",
			'1.2.3',
			false,
			'2026-08-17T12:00:00Z',
			array( 'example-1.2.3.zip' )
		);
	}

	public function test_release_candidate_rejects_invalid_utc_publication_time(): void {
		$this->expectException( \InvalidArgumentException::class );
		new RepositoryReleaseCandidate(
			'42',
			'v1.2.3',
			'1.2.3',
			false,
			'2026-99-99T99:99:99Z',
			array( 'example-1.2.3.zip' )
		);
	}

	public function test_release_inspection_is_one_exact_typed_capability(): void {
		self::assertTrue( ( new \ReflectionClass( RepositoryReleaseInspector::class ) )->isSubclassOf( \RAN\Provider\ProviderCapability::class ) );
		self::assertSame( array( 'inspect_release' ), get_class_methods( RepositoryReleaseInspector::class ) );

		$method     = new \ReflectionMethod( RepositoryReleaseInspector::class, 'inspect_release' );
		$parameters = $method->getParameters();
		self::assertSame( RepositoryReleaseInspection::class, (string) $method->getReturnType() );
		self::assertSame(
			array( 'package_type', 'repository', 'provider_release_id', 'tag', 'channel' ),
			array_map( static fn ( \ReflectionParameter $parameter ): string => $parameter->name, $parameters )
		);
		self::assertSame( 'string', (string) $parameters[0]->getType() );
		self::assertSame( RepositoryReference::class, (string) $parameters[1]->getType() );
		self::assertSame( 'string', (string) $parameters[2]->getType() );
		self::assertSame( 'string', (string) $parameters[3]->getType() );
		self::assertSame( 'string', (string) $parameters[4]->getType() );
	}

	public function test_release_acquisition_is_one_exact_typed_capability(): void {
		self::assertTrue( ( new \ReflectionClass( RepositoryReleaseAcquirer::class ) )->isSubclassOf( \RAN\Provider\ProviderCapability::class ) );
		self::assertSame( array( 'acquire_release' ), get_class_methods( RepositoryReleaseAcquirer::class ) );

		$method     = new \ReflectionMethod( RepositoryReleaseAcquirer::class, 'acquire_release' );
		$parameters = $method->getParameters();
		self::assertSame( RepositoryReleaseArtifact::class, (string) $method->getReturnType() );
		self::assertSame(
			array( 'package_type', 'repository', 'provider_release_id', 'tag', 'expected_fingerprint', 'channel' ),
			array_map( static fn ( \ReflectionParameter $parameter ): string => $parameter->name, $parameters )
		);
		self::assertSame( RepositoryReference::class, (string) $parameters[1]->getType() );
		foreach ( array( 0, 2, 3, 4, 5 ) as $index ) {
			self::assertSame( 'string', (string) $parameters[ $index ]->getType() );
		}
	}

	public function test_release_one_shot_acquisition_is_an_additive_typed_capability_and_readonly_value(): void {
		self::assertTrue( ( new \ReflectionClass( RepositoryReleaseOneShotAcquirer::class ) )->isSubclassOf( \RAN\Provider\ProviderCapability::class ) );
		self::assertSame( array( 'acquire_release_one_shot' ), get_class_methods( RepositoryReleaseOneShotAcquirer::class ) );

		$method     = new \ReflectionMethod( RepositoryReleaseOneShotAcquirer::class, 'acquire_release_one_shot' );
		$parameters = $method->getParameters();
		self::assertSame( RepositoryReleaseOneShotAcquisition::class, (string) $method->getReturnType() );
		self::assertSame(
			array( 'package_type', 'repository', 'provider_release_id', 'tag', 'channel' ),
			array_map( static fn ( \ReflectionParameter $parameter ): string => $parameter->name, $parameters )
		);
		self::assertSame( RepositoryReference::class, (string) $parameters[1]->getType() );
		foreach ( array( 0, 2, 3, 4 ) as $index ) {
			self::assertSame( 'string', (string) $parameters[ $index ]->getType() );
		}

		$value_class = new \ReflectionClass( RepositoryReleaseOneShotAcquisition::class );
		self::assertTrue( $value_class->isFinal() );
		self::assertTrue( $value_class->isReadOnly() );
		self::assertSame(
			array( 'inspection', 'artifact' ),
			array_map(
				static fn ( \ReflectionProperty $property ): string => $property->name,
				$value_class->getProperties( \ReflectionProperty::IS_PUBLIC )
			)
		);
		self::assertSame( RepositoryReleaseInspection::class, (string) $value_class->getProperty( 'inspection' )->getType() );
		self::assertSame( RepositoryReleaseArtifact::class, (string) $value_class->getProperty( 'artifact' )->getType() );

		$inspection = new RepositoryReleaseInspection(
			'42',
			'v1.2.3',
			'1.2.3',
			str_repeat( 'a', 40 ),
			'example',
			'example.php',
			'v2:' . str_repeat( 'b', 64 ),
			'asset-42',
			str_repeat( 'c', 64 ),
			true,
			true
		);
		$artifact   = $this->createStub( RepositoryReleaseArtifact::class );
		$acquired   = new RepositoryReleaseOneShotAcquisition( $inspection, $artifact );
		self::assertSame( $inspection, $acquired->inspection );
		self::assertSame( $artifact, $acquired->artifact );
	}

	public function test_release_artifact_is_one_shot_and_path_free(): void {
		self::assertTrue( interface_exists( RepositoryReleaseArtifact::class ) );
		$methods = get_class_methods( RepositoryReleaseArtifact::class );
		sort( $methods );
		self::assertSame(
			array( 'discard', 'handoff_to_core', 'identifier', 'main_file', 'package_root', 'version' ),
			$methods
		);
		self::assertSame(
			RepositoryReleaseArtifactCustody::class,
			(string) ( new \ReflectionMethod( RepositoryReleaseArtifact::class, 'handoff_to_core' ) )->getReturnType()
		);
	}

	public function test_release_acquisition_rejection_is_bounded(): void {
		$rejection = RepositoryReleaseAcquisitionRejected::invalid_release();

		self::assertSame( RepositoryReleaseAcquisitionRejected::INVALID_RELEASE, $rejection->reason );
		self::assertNull( $rejection->detail );
		self::assertSame(
			RepositoryReleaseAcquisitionRejected::CLEANUP_FAILED,
			RepositoryReleaseAcquisitionRejected::cleanup_failed()->reason
		);
		self::assertNull( RepositoryReleaseAcquisitionRejected::cleanup_failed()->detail );
		self::assertSame( RepositoryReleaseAcquisitionRejected::CHANGED, RepositoryReleaseAcquisitionRejected::changed()->reason );
		self::assertNull( RepositoryReleaseAcquisitionRejected::changed()->detail );
		self::assertSame( RepositoryReleaseAcquisitionRejected::INCOMPATIBLE, RepositoryReleaseAcquisitionRejected::incompatible()->reason );
		self::assertSame(
			array(
				'INVALID_RELEASE' => 'invalid_release',
				'CLEANUP_FAILED'  => 'cleanup_failed',
				'CHANGED'         => 'release_changed',
				'INCOMPATIBLE'    => 'incompatible',
			),
			( new \ReflectionClass( RepositoryReleaseAcquisitionRejected::class ) )->getConstants()
		);
		self::assertTrue(
			( new \ReflectionClass( RepositoryReleaseAcquisitionRejected::class ) )->getConstructor()?->isPrivate()
		);
	}

	public function test_release_acquisition_rejection_detail_is_optional_bounded_and_scoped(): void {
		$release_failure   = new \RAN\RepositoryProvider\ProviderFailure( 'package_asset_missing' );
		$rate_failure      = new \RAN\RepositoryProvider\ProviderFailure( 'rate_limited', 429 );
		$with_release_fail = RepositoryReleaseAcquisitionRejected::incompatible( 'package_header_missing', $release_failure );
		$with_rate_fail    = RepositoryReleaseAcquisitionRejected::incompatible( 'package_header_missing', $rate_failure );

		self::assertNull( RepositoryReleaseAcquisitionRejected::incompatible()->detail );
		self::assertSame( 'package_header_missing', $with_release_fail->detail );
		self::assertSame( $release_failure, $with_release_fail->failure );
		self::assertNull( $with_rate_fail->failure );
		self::assertSame( 'a' . str_repeat( 'b', 63 ), RepositoryReleaseAcquisitionRejected::incompatible( 'a' . str_repeat( 'b', 63 ) )->detail );
		foreach ( array( '', 'Upper', 'package-header', '1abc', "abc\n", 'a' . str_repeat( 'b', 64 ), "caf\u{e9}" ) as $malformed ) {
			self::assertNull( RepositoryReleaseAcquisitionRejected::incompatible( $malformed )->detail, $malformed );
		}
		self::assertSame(
			RepositoryReleaseAcquisitionRejected::INCOMPATIBLE,
			$with_release_fail->reason
		);
	}

	public function test_release_inspection_evidence_is_bounded_typed_and_path_free(): void {
		$inspection = new RepositoryReleaseInspection(
			'release:42',
			'release/v1.2.3',
			'1.2.3',
			'commit:0123456789abcdef',
			'example-plugin',
			'example.php',
			'provider:v2:0123456789abcdef'
		);

		self::assertSame( 'release:42', $inspection->provider_release_id );
		self::assertSame( 'commit:0123456789abcdef', $inspection->provider_commit_id );
		self::assertSame( 'provider:v2:0123456789abcdef', $inspection->fingerprint );
		self::assertNull( $inspection->publication_immutable );
		self::assertNull( $inspection->provenance_verified );
		self::assertSame(
			array( 'provider_release_id', 'tag', 'version', 'provider_commit_id', 'package_root', 'main_file', 'fingerprint', 'artifact_identity', 'artifact_sha256', 'publication_immutable', 'provenance_verified' ),
			array_map(
				static fn ( \ReflectionProperty $property ): string => $property->name,
				( new \ReflectionClass( RepositoryReleaseInspection::class ) )->getProperties( \ReflectionProperty::IS_PUBLIC )
			)
		);
	}

	public function test_release_inspection_rejects_unsafe_or_unbounded_evidence(): void {
		$valid          = array(
			'42',
			'v1.2.3',
			'1.2.3',
			str_repeat( 'a', 40 ),
			'example',
			'example.php',
			'v1:' . str_repeat( 'b', 64 ),
		);
		$invalid_values = array(
			0 => '',
			1 => "invalid\ntag",
			2 => '-1.2.3',
			3 => "commit\0identity",
			4 => '../example',
			5 => 'subdirectory/example.php',
			6 => str_repeat( 'f', 192 ),
		);

		foreach ( $invalid_values as $index => $invalid ) {
			$values           = $valid;
			$values[ $index ] = $invalid;
			try {
				new RepositoryReleaseInspection( ...$values );
				self::fail( 'Unsafe release inspection evidence must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}

		$values    = $valid;
		$values[4] = str_repeat( 'a', 192 );
		$this->expectException( \InvalidArgumentException::class );
		new RepositoryReleaseInspection( ...$values );
	}

	public function test_release_inspection_rejection_has_only_the_bounded_domain_reasons(): void {
		$no_releases  = RepositoryReleaseInspectionRejected::no_releases();
		$invalid      = RepositoryReleaseInspectionRejected::invalid_release();
		$incompatible = RepositoryReleaseInspectionRejected::incompatible();

		self::assertSame( RepositoryReleaseInspectionRejected::NO_RELEASES, $no_releases->reason );
		self::assertSame( RepositoryReleaseInspectionRejected::INVALID_RELEASE, $invalid->reason );
		self::assertSame( RepositoryReleaseInspectionRejected::INCOMPATIBLE, $incompatible->reason );
		self::assertSame( $no_releases->getMessage(), $invalid->getMessage() );
		self::assertSame( $no_releases->getMessage(), $incompatible->getMessage() );
		self::assertTrue(
			( new \ReflectionClass( RepositoryReleaseInspectionRejected::class ) )->getConstructor()?->isPrivate()
		);
	}

	public function test_release_inspection_rejection_detail_is_optional_bounded_and_never_a_new_reason(): void {
		self::assertNull( RepositoryReleaseInspectionRejected::incompatible()->detail );
		self::assertSame( 'package_header_missing', RepositoryReleaseInspectionRejected::incompatible( 'package_header_missing' )->detail );
		self::assertSame( 'a' . str_repeat( 'b', 63 ), RepositoryReleaseInspectionRejected::incompatible( 'a' . str_repeat( 'b', 63 ) )->detail );
		foreach ( array( '', 'Upper', 'package-header', '1abc', "abc\n", 'a' . str_repeat( 'b', 64 ), 'caf\u{e9}' ) as $malformed ) {
			self::assertNull( RepositoryReleaseInspectionRejected::incompatible( $malformed )->detail, $malformed );
		}
		self::assertSame(
			RepositoryReleaseInspectionRejected::INCOMPATIBLE,
			RepositoryReleaseInspectionRejected::incompatible( 'package_header_missing' )->reason
		);
	}

	public function test_release_metadata_is_an_exact_optional_capability(): void {
		self::assertTrue( ( new \ReflectionClass( RepositoryReleaseMetadata::class ) )->isSubclassOf( \RAN\Provider\ProviderCapability::class ) );

		$methods = get_class_methods( RepositoryReleaseMetadata::class );
		sort( $methods );

		self::assertSame( array( 'expected_update_uri', 'release_details_url' ), $methods );
		self::assertSame(
			array( 'repository' ),
			array_map(
				static fn ( \ReflectionParameter $parameter ): string => $parameter->name,
				( new \ReflectionMethod( RepositoryReleaseMetadata::class, 'expected_update_uri' ) )->getParameters()
			)
		);
		self::assertSame(
			array( 'repository', 'tag' ),
			array_map(
				static fn ( \ReflectionParameter $parameter ): string => $parameter->name,
				( new \ReflectionMethod( RepositoryReleaseMetadata::class, 'release_details_url' ) )->getParameters()
			)
		);
	}

	public function test_provider_setup_metadata_supports_optional_bounded_credential_hints(): void {
		$links   = array(
			array(
				'label' => 'Tokens',
				'url'   => 'https://example.test/tokens',
			),
		);
		$default = new ProviderSetupMetadata(
			'Create a read-only token.',
			$links,
			'Repository settings',
			'Push',
			'https://example.test/webhooks',
			'https://example.test/deliveries'
		);

		self::assertNull( $default->credential_example );
		self::assertNull( $default->credential_permission_hint );
		self::assertNull( $default->releases_documentation_url );

		$with_hints = new ProviderSetupMetadata(
			'Create a read-only token.',
			$links,
			'Repository settings',
			'Push',
			'https://example.test/webhooks',
			'https://example.test/deliveries',
			' a personal access token ',
			' Reads the repository. Needs Contents: read. ',
			'HTTPS://example.test/releases?format=zip#guide'
		);

		self::assertSame( 'a personal access token', $with_hints->credential_example );
		self::assertSame( 'Reads the repository. Needs Contents: read.', $with_hints->credential_permission_hint );
		self::assertSame( 'https://example.test/releases?format=zip#guide', $with_hints->releases_documentation_url );

		$base_url     = 'https://example.test/';
		$max_len_url  = $base_url . str_repeat( 'r', MetadataRules::URL_LENGTH - strlen( $base_url ) );
		$with_dns_url = new ProviderSetupMetadata(
			'Create a read-only token.',
			$links,
			'Repository settings',
			'Push',
			'https://docs.github.com/en/webhooks',
			'https://example.test:8443/deliveries',
			null,
			null,
			$max_len_url
		);
		self::assertSame( 'https://docs.github.com/en/webhooks', $with_dns_url->webhook_documentation_url );
		self::assertSame( 'https://example.test:8443/deliveries', $with_dns_url->delivery_documentation_url );
		self::assertSame( $max_len_url, $with_dns_url->releases_documentation_url );

		$has_idna = function_exists( 'idn_to_utf8' )
			&& function_exists( 'idn_to_ascii' )
			&& defined( 'IDNA_CHECK_BIDI' )
			&& defined( 'IDNA_CHECK_CONTEXTJ' )
			&& defined( 'IDNA_USE_STD3_RULES' )
			&& defined( 'IDNA_NONTRANSITIONAL_TO_UNICODE' )
			&& defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' )
			&& defined( 'INTL_IDNA_VARIANT_UTS46' );

		if ( $has_idna ) {
			$with_punycode_urls = new ProviderSetupMetadata(
				'Create a read-only token.',
				$links,
				'Repository settings',
				'Push',
				'https://example.xn--p1ai/docs',
				'https://xn--bcher-kva.example.test/docs',
				null,
				null,
				'https://xn--bcher-kva.example.test/docs'
			);
			self::assertSame( 'https://example.xn--p1ai/docs', $with_punycode_urls->webhook_documentation_url );
			self::assertSame( 'https://xn--bcher-kva.example.test/docs', $with_punycode_urls->delivery_documentation_url );
			self::assertSame( 'https://xn--bcher-kva.example.test/docs', $with_punycode_urls->releases_documentation_url );
		}

		$invalid_values = array(
			'',
			'   ',
			"line one\nline two",
			"bad\x00value",
			str_repeat( 'a', MetadataRules::DETAIL_LENGTH + 1 ),
		);

		foreach ( $invalid_values as $invalid ) {
			try {
				new ProviderSetupMetadata(
					'Create a read-only token.',
					$links,
					'Repository settings',
					'Push',
					'https://example.test/webhooks',
					'https://example.test/deliveries',
					$invalid,
					null
				);
				self::fail( 'Invalid credential_example must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}

			try {
				new ProviderSetupMetadata(
					'Create a read-only token.',
					$links,
					'Repository settings',
					'Push',
					'https://example.test/webhooks',
					'https://example.test/deliveries',
					null,
					$invalid
				);
				self::fail( 'Invalid credential_permission_hint must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}

		foreach ( array(
			'',
			'   ',
			' https://example.test/releases',
			'https://example.test/releases ',
			' https://example.test/releases ',
			' ' . $base_url . str_repeat( 'r', MetadataRules::URL_LENGTH - strlen( $base_url ) ),
			'http://example.test/releases',
			'https://localhost/releases',
			'https://app.localhost/releases',
			'https://site.local/releases',
			'https://service.internal/releases',
			'https://site.invalid/releases',
			'https://intranet/releases',
			'https://example.test./releases',
			'https://.example.test/releases',
			'https://a..b.test/releases',
			'https://-bad.example.test/docs',
			'https://bad-.example.test/docs',
			'https://' . str_repeat( 'a', 64 ) . '.example.test/docs',
			'https://example.123/releases',
			'https://example.xn--9999/docs',
			'https://xn--9999.example.test/docs',
			'https://example.xn--/docs',
			'https://example.xn--a-/docs',
			'https://xn--.example.test/docs',
			'https://xn--a-.example.test/docs',
			'https://xn--a-0hc.example.test/docs',
			'https://xn--ab-j1t.example.test/docs',
			'https://0x7f.0x0.0x0.0x1/releases',
			'https://93.184.216.34/releases',
			'https://1.1.1.1/releases',
			'https://127.0.0.1/releases',
			'https://127.1/releases',
			'https://10.0.0.1/releases',
			'https://100.64.0.1/releases',
			'https://192.0.0.1/releases',
			'https://192.0.2.1/releases',
			'https://192.88.99.1/releases',
			'https://192.168.1.1/releases',
			'https://198.18.0.1/releases',
			'https://198.51.100.1/releases',
			'https://203.0.113.1/releases',
			'https://224.0.0.1/releases',
			'https://240.0.0.1/releases',
			'https://255.255.255.255/releases',
			'https://0.0.0.0/releases',
			'https://[2606:2800:220:1:248:1893:25c8:1946]/releases',
			'https://[2606:4700:4700::1111]/releases',
			'https://[::1]/releases',
			'https://[::]/releases',
			'https://[100::1]/releases',
			'https://[64:ff9b::1]/releases',
			'https://[64:ff9b:1::1]/releases',
			'https://[2001:2::1]/releases',
			'https://[2001:db8::1]/releases',
			'https://[2d00::1]/releases',
			'https://[3000::1]/releases',
			'https://[3ffe::1]/releases',
			'https://[3fff::1]/releases',
			'https://[fec0::1]/releases',
			'https://[ff02::1]/releases',
			'https://[::ffff:127.0.0.1]/releases',
			'https://[::ffff:192.0.2.1]/releases',
			'https://[::ffff:100.64.0.1]/releases',
			'https://[::ffff:224.0.0.1]/releases',
			'https://[0:0:0:0:0:ffff:c000:0201]/releases',
			'https://[::ffff:93.184.216.34]/releases',
			'https://example.test:0/releases',
			'https://example.test/foo\\bar',
			'https://user:pass@example.test/releases',
			'https://user@example.test/releases',
			"https://example.test/releases\n",
			"https://example.test/\0releases",
			$base_url . str_repeat( 'r', MetadataRules::URL_LENGTH - strlen( $base_url ) + 1 ),
		) as $invalid_url ) {
			try {
				new ProviderSetupMetadata(
					'Create a read-only token.',
					$links,
					'Repository settings',
					'Push',
					'https://example.test/webhooks',
					'https://example.test/deliveries',
					null,
					null,
					$invalid_url
				);
				self::fail( 'Invalid releases_documentation_url must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}

		foreach ( array( 'https://93.184.216.34/webhooks', 'https://[2606:2800:220:1:248:1893:25c8:1946]/webhooks' ) as $ip_url ) {
			try {
				new ProviderSetupMetadata(
					'Create a read-only token.',
					$links,
					'Repository settings',
					'Push',
					$ip_url,
					'https://example.test/deliveries'
				);
				self::fail( 'Raw IP webhook_documentation_url must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}

			try {
				new ProviderSetupMetadata(
					'Create a read-only token.',
					$links,
					'Repository settings',
					'Push',
					'https://example.test/webhooks',
					$ip_url
				);
				self::fail( 'Raw IP delivery_documentation_url must be rejected.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	public function test_provider_metadata_supports_optional_extension_metadata_without_changing_to_array(): void {
		$legacy = new ProviderMetadata(
			ProviderCode::parse( 'fixture' ),
			'Fixture',
			'https://example.test',
			'Owner'
		);

		self::assertNull( $legacy->extension );

		$extension = new ExtensionMetadata(
			version: '1.2.3-beta.1',
			homepage_url: 'https://example.test/extension',
			short_label: 'Fixture',
			icon_paths: array( 'M0 0L24 24' ),
			primary_color: '#123456'
		);
		$extended  = new ProviderMetadata(
			ProviderCode::parse( 'fixture' ),
			'Fixture',
			'https://example.test',
			'Owner',
			null,
			2,
			$extension
		);

		self::assertSame( $extension, $extended->extension );
		self::assertSame( $legacy->to_array(), $extended->to_array() );
		self::assertSame(
			array( 'code', 'label', 'repository_url_base', 'owner_label' ),
			array_keys( $extended->to_array() )
		);
	}

	public function test_repository_provider_has_the_exact_mandatory_api_four_surface(): void {
		$methods = get_class_methods( RepositoryProvider::class );
		sort( $methods );

		self::assertSame(
			array( 'get_metadata', 'get_provider_diagnostics', 'prepare_archive', 'resolve_repository' ),
			$methods
		);
	}

	public function test_credentialed_public_browsing_is_an_additive_optional_capability(): void {
		self::assertTrue( ( new \ReflectionClass( CredentialedPublicRepositoryBrowser::class ) )->isSubclassOf( RepositoryBrowser::class ) );

		$methods = get_class_methods( CredentialedPublicRepositoryBrowser::class );
		sort( $methods );

		self::assertSame(
			array( 'browse_repositories', 'get_public_repository_browse_metadata' ),
			$methods
		);
		self::assertTrue( ( new PublicRepositoryBrowseMetadata( true ) )->supports_provider_default_profile );
		self::assertFalse( ( new PublicRepositoryBrowseMetadata( false ) )->supports_provider_default_profile );
	}

	public function test_repository_webhook_lifecycle_has_only_four_callback_matched_actions(): void {
		$lifecycle = new \ReflectionClass( RepositoryWebhookLifecycle::class );
		$methods   = get_class_methods( RepositoryWebhookLifecycle::class );
		sort( $methods );

		self::assertSame( array( 'check', 'delete', 'ping', 'upsert' ), $methods );
		self::assertSame( array( \RAN\Provider\ProviderCapability::class ), $lifecycle->getInterfaceNames() );
		self::assertSame( 'repository-webhook-management', RepositoryWebhookLifecycle::OPERATION );
		self::assertSame( 4, RepositoryWebhookLifecycle::VERSION );

		// No hook ID crosses the contract, and every parameter is required, typed and passed by value.
		$lookup    = array(
			'repository_id'         => 'string',
			'repository'            => 'string',
			'callback_url'          => 'string',
			'credential_profile_id' => '?string',
		);
		$signature = static function ( \ReflectionMethod $method ): array {
			$parameters = array();
			foreach ( $method->getParameters() as $parameter ) {
				self::assertFalse( $parameter->isOptional() || $parameter->isVariadic() || $parameter->isPassedByReference(), $method->name . ' $' . $parameter->name );
				$parameters[ $parameter->name ] = (string) $parameter->getType();
			}

			return $parameters;
		};
		self::assertSame( $lookup + array( 'signing_secret' => 'string' ), $signature( $lifecycle->getMethod( 'upsert' ) ) );
		foreach ( array( 'check', 'ping', 'delete' ) as $method ) {
			self::assertSame( $lookup, $signature( $lifecycle->getMethod( $method ) ) );
		}
		foreach ( $methods as $method ) {
			self::assertSame( RepositoryWebhookOperationResult::class, (string) $lifecycle->getMethod( $method )->getReturnType() );
		}
		self::assertCount( 1, $lifecycle->getMethod( 'upsert' )->getParameters()[4]->getAttributes( \SensitiveParameter::class ) );
	}

	public function test_manual_capability_fixture_resolves_readonly_lookup_values(): void {
		$provider = new class() implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'fixture' ), 'Fixture', 'https://example.test/', 'Owner' );
			}
		};
		$request  = new RepositoryLookupRequest( 'group/subgroup/package', 'credential-one', true );

		$repository = $provider->resolve_repository( $request );

		self::assertTrue( $provider->get_metadata()->code->equals( $repository->provider ) );
		self::assertSame( $request->locator, $repository->locator );
		self::assertSame( 'package', $repository->package_slug );
		self::assertSame( 'test:' . hash( 'sha256', $request->locator ), $repository->provider_repository_id );
		self::assertFalse( $repository->private );
		self::assertSame( 'main', $repository->default_branch );
		self::assertSame( $request->credential_id, $repository->credential_id );
		self::assertTrue( $request->public_only );
	}

	public function test_archive_capability_uses_normalized_requests_and_prepared_archives(): void {
		$archive  = new class() implements PreparedArchive {

			public function get_url(): string {
				return 'https://example.test/archive.zip';
			}

			public function get_resolved_ref(): string {
				return '0123456789abcdef0123456789abcdef01234567';
			}

			public function verify_current_head(): void {
			}

			public function cleanup(): void {
			}
		};
		$provider = new class( $archive ) implements RepositoryProvider {

			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public ?ArchiveRequest $request = null;

			public function __construct( private PreparedArchive $archive ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				$this->request = $request;
				return $this->archive;
			}
		};
		$registry = new ProviderRegistry( array( $provider ) );
		$request  = new ArchiveRequest(
			new RepositoryReference( 'owner/repository', '42', true, 'credential-one' ),
			'abcdef'
		);

		$capability = $registry->get( ProviderCode::parse( 'gh' ) );

		self::assertSame( $provider, $capability );
		self::assertSame( $archive, $capability->prepare_archive( $request ) );
		self::assertSame( $request, $provider->request );
	}

	public function test_credential_field_metadata_supports_url_type_and_optional_host_determining_flag(): void {
		$default_text = new CredentialFieldMetadata( 'owner', 'Resource owner' );
		self::assertSame( 'text', $default_text->type );
		self::assertFalse( $default_text->required );
		self::assertFalse( $default_text->host_determining );

		$email = new CredentialFieldMetadata( 'account_email', 'Account email', 'email', true );
		self::assertSame( 'email', $email->type );
		self::assertFalse( $email->host_determining );

		$url_host = new CredentialFieldMetadata(
			'instance_url',
			'Instance URL',
			'url',
			true,
			'https://git.example.com',
			'Self-hosted instance base URL.',
			true
		);
		self::assertSame( 'instance_url', $url_host->key );
		self::assertSame( 'url', $url_host->type );
		self::assertTrue( $url_host->required );
		self::assertTrue( $url_host->host_determining );

		foreach ( array( 'password', 'select', 'textarea', 'URL', '' ) as $invalid_type ) {
			try {
				new CredentialFieldMetadata( 'field', 'Label', $invalid_type );
				self::fail( 'Unsupported credential field type must be rejected: ' . $invalid_type );
			} catch ( \InvalidArgumentException $failure ) {
				self::assertSame( 'Credential field types must be text, email or url.', $failure->getMessage() );
			}
		}
	}

	public function test_provider_api_host_contract_registers_host_determining_fields_and_keeps_fixed_host_providers_empty(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );

		// 1. A fixed-host provider declares zero host-determining credential fields.
		$fixed_host = new class() implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'fixed' ),
					'Fixed Host',
					'https://fixed.example/',
					'Owner',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata(
								'pat',
								'Personal access token',
								'Token',
								'tok_...',
								array(
									new CredentialFieldMetadata( 'owner', 'Owner', 'text', true ),
								)
							),
						),
						array()
					)
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return new class() implements ProviderCredentialPolicy {
					public function get_provider(): ProviderCode {
						return ProviderCode::parse( 'fixed' );
					}

					public function normalize_credential( array $metadata, mixed $secret ): array {
						return array(
							'label'         => (string) ( $metadata['label'] ?? '' ),
							'kind'          => (string) ( $metadata['kind'] ?? '' ),
							'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
							'secret'        => (string) $secret,
						);
					}

					public function get_constant_names(): array {
						return array();
					}

					public function credential_from_constants( array $constants ): ?array {
						unset( $constants );
						return null;
					}
				};
			}
		};
		$registry->register( $fixed_host );
		self::assertSame( array(), $catalog->host_determining_fields( 'fixed', 'pat' ) );
		self::assertNull( $catalog->host_determining_fields( 'fixed', 'unknown-kind' ) );
		self::assertNull( $catalog->host_determining_fields( 'unregistered', 'pat' ) );

		// 2. A self-hosted provider declaring host_determining fields registers them in the policy catalog.
		$self_hosted = new class() implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( 'gitlab' ),
					'GitLab',
					'https://gitlab.example/',
					'Group',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata(
								'pat',
								'Personal access token',
								'Token',
								'glpat-...',
								array(
									new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', true, 'https://gitlab.example', '', true ),
									new CredentialFieldMetadata( 'namespace', 'Namespace', 'text', false ),
								)
							),
						),
						array()
					)
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return new class() implements ProviderCredentialPolicy {
					public function get_provider(): ProviderCode {
						return ProviderCode::parse( 'gitlab' );
					}

					public function normalize_credential( array $metadata, mixed $secret ): array {
						return array(
							'label'         => (string) ( $metadata['label'] ?? '' ),
							'kind'          => (string) ( $metadata['kind'] ?? '' ),
							'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
							'secret'        => (string) $secret,
						);
					}

					public function get_constant_names(): array {
						return array();
					}

					public function credential_from_constants( array $constants ): ?array {
						unset( $constants );
						return null;
					}
				};
			}
		};
		$registry->register( $self_hosted );
		self::assertSame( array( 'instance_url' ), $catalog->host_determining_fields( 'gitlab', 'pat' ) );
	}
}
