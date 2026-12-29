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
use RAN\Provider\ProviderCapability;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\MetadataRules;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\ProviderSetupMetadata;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\RepositoryProvider\RepositoryReleaseArtifact;
use RAN\RepositoryProvider\RepositoryReleaseArtifactCustody;
use RAN\RepositoryProvider\RepositoryReleaseCandidate;
use RAN\RepositoryProvider\RepositoryReleaseCandidateList;
use RAN\RepositoryProvider\RepositoryReleaseInspection;
use RAN\RepositoryProvider\RepositoryReleaseNativeTarget;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RAN\RepositoryProvider\RepositoryReleaseOneShotAcquisition;
use RAN\RepositoryProvider\RepositoryReleaseRejected;
use RAN\RepositoryProvider\RepositoryReleaseSupport;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\RepositoryWebUrlResolver;
use RAN\Tests\Support\StubRepositoryProvider;

final class ProviderContractsTest extends TestCase {
	/**
	 * @param class-string $interface_name
	 * @param list<string> $expected_methods
	 */
	#[DataProvider( 'provider_interface_surfaces' )]
	public function test_provider_interface_surfaces_and_capability_boundaries(
		string $interface_name,
		array $expected_methods,
		?bool $is_capability = null
	): void {
		self::assertTrue( interface_exists( $interface_name ) );
		$methods = get_class_methods( $interface_name );
		sort( $methods );
		self::assertSame( $expected_methods, $methods );

		if ( null !== $is_capability ) {
			self::assertSame( $is_capability, ( new \ReflectionClass( $interface_name ) )->isSubclassOf( ProviderCapability::class ) );
		}
	}

	/** @return array<string, array{0: class-string, 1: list<string>, 2?: ?bool}> */
	public static function provider_interface_surfaces(): array {
		return array(
			'release support capability'          => array( RepositoryReleaseSupport::class, array( 'expected_update_uri', 'list_releases', 'release_details_url', 'resolve_release' ), true ),
			'web url resolver capability'         => array( RepositoryWebUrlResolver::class, array( 'repository_web_url', 'repository_webhook_settings_url' ), true ),
			'release native target'               => array( RepositoryReleaseNativeTarget::class, array( 'matches_check_source', 'refresh', 'register', 'status' ) ),
			'one-shot release artifact'           => array( RepositoryReleaseArtifact::class, array( 'discard', 'handoff_to_core', 'identifier', 'main_file', 'package_root', 'version' ) ),
			'mandatory api 4 repository provider' => array( RepositoryProvider::class, array( 'get_metadata', 'get_provider_diagnostics', 'prepare_archive', 'resolve_repository' ) ),
			'repository browser'                  => array( RepositoryBrowser::class, array( 'browse_repositories', 'get_public_repository_browse_metadata' ) ),
			'webhook delivery evidence reader'    => array( AuthenticatedWebhookDeliveryEvidenceReader::class, array( 'has_webhook_profile', 'latest_authenticated_delivery' ) ),
		);
	}

	/**
	 * @param class-string $interface_name
	 * @param list<string> $expected_names
	 * @param list<string> $expected_types
	 */
	#[DataProvider( 'provider_method_signatures' )]
	public function test_provider_method_signatures(
		string $interface_name,
		string $method_name,
		string $return_type,
		array $expected_names,
		array $expected_types,
		?int $optional_null_index = null
	): void {
		$method = new \ReflectionMethod( $interface_name, $method_name );
		$params = $method->getParameters();

		self::assertSame( $return_type, (string) $method->getReturnType() );
		self::assertSame( $expected_names, array_map( static fn ( \ReflectionParameter $p ): string => $p->name, $params ) );
		self::assertSame( $expected_types, array_map( static fn ( \ReflectionParameter $p ): string => (string) $p->getType(), $params ) );

		if ( null !== $optional_null_index ) {
			self::assertTrue( $params[ $optional_null_index ]->isOptional() );
			self::assertNull( $params[ $optional_null_index ]->getDefaultValue() );
		}
	}

	/** @return array<string, array{0: class-string, 1: string, 2: string, 3: list<string>, 4: list<string>, 5?: ?int}> */
	public static function provider_method_signatures(): array {
		return array(
			'native target matches_check_source' => array( RepositoryReleaseNativeTarget::class, 'matches_check_source', 'bool', array( 'runtime_provider', 'repository_identity', 'channel' ), array( 'string', 'string', 'string' ) ),
			'release expected_update_uri'        => array( RepositoryReleaseSupport::class, 'expected_update_uri', 'string', array( 'repository' ), array( RepositoryReference::class ) ),
			'release details_url'                => array( RepositoryReleaseSupport::class, 'release_details_url', 'string', array( 'repository', 'tag' ), array( RepositoryReference::class, 'string' ) ),
			'release list_releases'              => array( RepositoryReleaseSupport::class, 'list_releases', 'array', array( 'repository', 'conditional', 'asset_binding' ), array( RepositoryReference::class, 'array', 'bool' ) ),
			'release resolve_release'            => array( RepositoryReleaseSupport::class, 'resolve_release', 'array', array( 'repository', 'provider_release_id', 'expected_tag' ), array( RepositoryReference::class, 'string', '?string' ), 2 ),
			'artifact handoff_to_core'           => array( RepositoryReleaseArtifact::class, 'handoff_to_core', RepositoryReleaseArtifactCustody::class, array(), array() ),
		);
	}

	public function test_folded_api_sixteen_policy_and_browse_metadata_contracts(): void {
		self::assertTrue( ( new PublicRepositoryBrowseMetadata( true ) )->supports_provider_default_profile );
		self::assertFalse( ( new PublicRepositoryBrowseMetadata( false ) )->supports_provider_default_profile );
		self::assertContains( 'validate_submitted_credential', get_class_methods( ProviderCredentialPolicy::class ) );
		self::assertContains( 'repository_webhook_settings_url', get_class_methods( ProviderWebhookPolicy::class ) );
	}

	public function test_repository_webhook_lifecycle_has_only_four_callback_matched_actions(): void {
		$lifecycle = new \ReflectionClass( RepositoryWebhookLifecycle::class );
		$methods   = get_class_methods( RepositoryWebhookLifecycle::class );
		sort( $methods );

		self::assertSame( array( 'check', 'delete', 'ping', 'upsert' ), $methods );
		self::assertSame( array( ProviderCapability::class ), $lifecycle->getInterfaceNames() );
		self::assertSame( 'repository-webhook-management', RepositoryWebhookLifecycle::OPERATION );
		self::assertSame( 4, RepositoryWebhookLifecycle::VERSION );

		// No hook ID crosses the contract, and every parameter is required, typed, and passed by value.
		$lookup = array(
			'repository_id'         => 'string',
			'repository'            => 'string',
			'callback_url'          => 'string',
			'credential_profile_id' => '?string',
		);
		foreach ( $methods as $method_name ) {
			$method     = $lifecycle->getMethod( $method_name );
			$parameters = array();
			foreach ( $method->getParameters() as $parameter ) {
				self::assertFalse(
					$parameter->isOptional() || $parameter->isVariadic() || $parameter->isPassedByReference(),
					$method->name . ' $' . $parameter->name
				);
				$parameters[ $parameter->name ] = (string) $parameter->getType();
			}

			$expected = 'upsert' === $method_name ? $lookup + array( 'signing_secret' => 'string' ) : $lookup;
			self::assertSame( $expected, $parameters );
			self::assertSame( RepositoryWebhookOperationResult::class, (string) $method->getReturnType() );
		}
		self::assertCount( 1, $lifecycle->getMethod( 'upsert' )->getParameters()[4]->getAttributes( \SensitiveParameter::class ) );
	}

	public function test_release_native_target_status_is_bounded_and_contains_no_generic_payload(): void {
		$status = new RepositoryReleaseNativeTargetStatus( true, '2.0.0', 'newer', 1_700_000_000, '', 'release_identity_verified', 'v2.0.0', '2.0.0', '2.0.0', '42' );
		self::assertTrue( $status->active );
		self::assertSame(
			array( 'active', 'offered_version', 'version_relationship', 'last_check', 'failure_code', 'candidate_code', 'candidate_release_tag', 'candidate_release_version', 'candidate_package_header_version', 'candidate_provider_release_id' ),
			self::public_property_names( RepositoryReleaseNativeTargetStatus::class )
		);
		$this->expectException( \InvalidArgumentException::class );
		new RepositoryReleaseNativeTargetStatus( false, str_repeat( '1', 65 ) );
	}

	public function test_release_candidate_values_and_protocol_13_caps_are_bounded_and_typed(): void {
		$long_asset_name = str_repeat( 'a', 216 ) . '.zip';
		$candidate       = self::release_candidate(
			expected_asset_names: array( 'example-1.2.3+build.zip', $long_asset_name )
		);
		$list            = new RepositoryReleaseCandidateList( array( $candidate ) );

		self::assertSame( array( $candidate ), $list->candidates );
		self::assertSame( '42', $candidate->provider_release_id );
		self::assertSame( array( 'example-1.2.3+build.zip', $long_asset_name ), $candidate->expected_asset_names );
		self::assertNull( $candidate->publication_immutable );
		self::assertNull( $candidate->provenance_verified );

		foreach ( array( array( 65, 'a' ), array( 100, 'b' ) ) as list( $length, $fill ) ) {
			$version = '1.0.0-' . str_repeat( $fill, $length - 6 );
			self::assertSame( $length, strlen( $version ) );

			$capped = self::release_candidate(
				provider_release_id: (string) $length,
				tag: 'v' . $version,
				version: $version,
				prerelease: true,
				expected_asset_names: array( 'example.zip' )
			);
			self::assertSame( 'v' . $version, $capped->tag );
			self::assertSame( $version, $capped->version );
		}
	}

	public function test_release_candidate_and_inspection_preserve_nullable_immutability_facts(): void {
		$sha    = str_repeat( 'a', 64 );
		$states = array( null, false, true );

		foreach ( $states as $publication_immutable ) {
			foreach ( $states as $provenance_verified ) {
				$candidate  = self::release_candidate(
					artifact_identity: 'asset-42',
					artifact_sha256: $sha,
					publication_immutable: $publication_immutable,
					provenance_verified: $provenance_verified
				);
				$inspection = self::release_inspection(
					package_root: 'example-plugin',
					fingerprint: 'v2:' . $sha,
					artifact_identity: 'asset-42',
					artifact_sha256: $sha,
					publication_immutable: $publication_immutable,
					provenance_verified: $provenance_verified
				);

				self::assertSame( $publication_immutable, $candidate->publication_immutable );
				self::assertSame( $provenance_verified, $candidate->provenance_verified );
				self::assertSame( $publication_immutable, $inspection->publication_immutable );
				self::assertSame( $provenance_verified, $inspection->provenance_verified );
			}
		}
	}

	public function test_release_candidate_immutability_facts_agree_with_updater_automatic_eligibility(): void {
		require_once dirname( __DIR__, 2 ) . '/vendor/rocketsarenostalgic/wp-release-updater/runtime.php';

		$sha             = str_repeat( 'a', 64 );
		$base_assurance  = array(
			'exact_artifact_identity'       => true,
			'exact_commit_identity'         => true,
			'exact_reacquisition_supported' => true,
			'exact_release_identity'        => true,
			'repository_identity_stable'    => true,
			'trusted_digest_source'         => true,
		);
		$base_descriptor = array(
			'artifact_filename'          => 'example-1.2.3.zip',
			'artifact_identity'          => 'asset-42',
			'artifact_sha256'            => $sha,
			'artifact_size'              => 1024,
			'canonical_update_uri'       => 'https://github.com/owner/example',
			'channel'                    => 'stable',
			'commit_identity'            => str_repeat( 'b', 40 ),
			'installed_package_identity' => 'example/example.php',
			'prerelease'                 => false,
			'provider_code'              => 'github',
			'repository_identity'        => '123456',
			'repository_locator'         => 'owner/example',
			'target_type'                => 'plugin',
		);
		$policy          = array(
			'allow_mutable_automatic_updates' => false,
			'canonical_repository_locator'    => 'owner/example',
			'canonical_update_uri'            => 'https://github.com/owner/example',
			'installed_package_identity'      => 'example/example.php',
			'maximum_artifact_bytes'          => 52_428_800,
			'network_id'                      => 1,
			'php_runtime_version'             => PHP_VERSION,
			'provider_code'                   => 'github',
			'release_channel'                 => 'stable',
			'stable_repository_identity'      => '123456',
			'target_type'                     => 'plugin',
			'theme_template'                  => '',
			'update_policy'                   => 'automatic',
			'wordpress_runtime_version'       => '6.8.0',
		);

		foreach ( array( false, true ) as $publication_immutable ) {
			foreach ( array( false, true ) as $provenance_verified ) {
				$candidate  = self::release_candidate(
					artifact_identity: 'asset-42',
					artifact_sha256: $sha,
					publication_immutable: $publication_immutable,
					provenance_verified: $provenance_verified
				);
				$descriptor = \RAN\WPReleaseUpdater\V1\Contract\IdentityDescriptor::create(
					$base_descriptor + array(
						'assurance_facts'  => $base_assurance + array(
							'provenance_verified'   => (bool) $candidate->provenance_verified,
							'publication_immutable' => (bool) $candidate->publication_immutable,
						),
						'release_identity' => $candidate->provider_release_id,
						'tag'              => $candidate->tag,
						'version'          => $candidate->version,
					)
				);

				$updater_eligible = \RAN\WPReleaseUpdater\V1\WordPress\NativeTargetValidator::automatic_eligible( $descriptor, 'automatic', $policy );
				self::assertSame( true === $candidate->publication_immutable, $updater_eligible );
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
		$report   = self::listing_diagnostics( array_fill( 0, 8, self::drop_row( 'release_draft', 'V1.2+RC.1', '42' ) ), 40, 9, true );
		$expected = self::listing_diagnostics( array_fill( 0, 8, self::projected_drop( 'release_draft', 'V1.2+RC.1' ) ), 40, 9, true );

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

		$empty = self::listing_diagnostics( array(), 0, 0, false );
		self::assertSame( $empty, ( new RepositoryReleaseCandidateList( array(), true, $empty ) )->diagnostics );
	}

	public function test_release_listing_preserves_every_closed_reason_and_omits_unknown_samples(): void {
		$closed_reasons = array(
			'release_metadata_invalid',
			'release_immutable_invalid',
			'release_publication_invalid',
			'release_page_invalid',
			'release_draft',
			'tag_not_version',
			'prerelease_not_allowed',
		);
		foreach ( $closed_reasons as $reason ) {
			$diagnostics = ( new RepositoryReleaseCandidateList( array(), null, self::listing_diagnostics( array( self::drop_row( $reason, 'v1.2', null ) ) ) ) )->diagnostics;
			self::assertIsArray( $diagnostics );
			self::assertArrayHasKey( 'drops', $diagnostics );
			self::assertSame( array( self::projected_drop( $reason, 'v1.2' ) ), $diagnostics['drops'] );
		}

		foreach ( array( 'future_reason', 'digest_missing', '<script>remote sentence</script>' ) as $unknown ) {
			$unknown_row = self::drop_row( $unknown, 'v1.2', '42' );
			$report      = self::listing_diagnostics( array( $unknown_row, self::drop_row( 'release_draft', null, null ) ), 3, 2, false );
			$expected    = self::listing_diagnostics( array( self::projected_drop( 'release_draft', null ) ), 3, 2, true );

			self::assertSame( $expected, RepositoryReleaseCandidateList::normalize_diagnostics( $report ) );
			self::assertSame( $expected, RepositoryReleaseCandidateList::normalize_diagnostics( $expected, projected: true ) );

			$only_unknown   = self::listing_diagnostics( array( $unknown_row ), 3, 1, false );
			$expected_empty = self::listing_diagnostics( array(), 3, 1, true );
			self::assertSame( $expected_empty, RepositoryReleaseCandidateList::normalize_diagnostics( $only_unknown ) );
			self::assertSame( $expected_empty, RepositoryReleaseCandidateList::normalize_diagnostics( $expected_empty, projected: true ) );
		}
	}

	public function test_display_projection_validation_requires_consistent_incomplete_samples(): void {
		$projection = self::listing_diagnostics( array(), 3, 2, true );
		self::assertSame( $projection, RepositoryReleaseCandidateList::normalize_diagnostics( $projection, projected: true ) );
		self::assertNull( RepositoryReleaseCandidateList::normalize_diagnostics( $projection ) );

		foreach ( array( array( 'truncated' => false ), array( 'scanned_count' => 0 ), array( 'dropped_count' => 0 ), array( 'message' => 'remote prose' ) ) as $invalid ) {
			self::assertNull( RepositoryReleaseCandidateList::normalize_diagnostics( array_replace( $projection, $invalid ), projected: true ) );
		}
		// Larger paginated scanned_count (> 40) is accepted when consistent with dropped_count.
		$large_projection = array_replace( $projection, array( 'scanned_count' => 120 ) );
		self::assertSame( $large_projection, RepositoryReleaseCandidateList::normalize_diagnostics( $large_projection, projected: true ) );
	}

	#[DataProvider( 'listing_tags' )]
	public function test_release_listing_screens_the_original_whole_tag_without_changing_its_reason( mixed $tag, ?string $expected ): void {
		$list = new RepositoryReleaseCandidateList( array(), null, self::listing_diagnostics( array( self::drop_row( 'tag_not_version', $tag, '42' ) ) ) );
		self::assertIsArray( $list->diagnostics );
		self::assertArrayHasKey( 'drops', $list->diagnostics );
		self::assertSame( array( self::projected_drop( 'tag_not_version', $expected ) ), $list->diagnostics['drops'] );
	}

	/** @return iterable<string, array{mixed, ?string}> */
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
		$newer = self::release_candidate( expected_asset_names: array( 'example.zip' ) );
		$older = self::release_candidate(
			provider_release_id: '41',
			tag: 'v1.2.2',
			version: '1.2.2',
			published_at: '2026-08-16T12:00:00Z',
			expected_asset_names: array( 'example.zip' )
		);
		$list  = new RepositoryReleaseCandidateList( array( $newer, $older ), true, $report );
		self::assertSame( array( $newer, $older ), $list->candidates );
		self::assertTrue( $list->search_exhausted );
		self::assertNull( $list->diagnostics );
	}

	/** @return iterable<string, array{mixed}> */
	public static function malformed_listing_reports(): iterable {
		$drop           = self::drop_row( 'release_draft', 'v1.2', '42' );
		$projected_drop = self::projected_drop( 'release_draft', null );
		$report         = self::listing_diagnostics( array( $drop ) );

		foreach ( array( null, false, 1, 'remote prose', new \stdClass(), array() ) as $index => $value ) {
			yield 'report type ' . $index => array( $value );
		}
		foreach ( array(
			'scanned_count' => array( null, true, '1', 1.0, -1, 0 ),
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
		foreach ( array( 42, '', "bad\nid", str_repeat( 'a', 192 ) ) as $identity ) {
			yield 'identity ' . ( is_int( $identity ) ? (string) $identity : strlen( $identity ) ) => array(
				self::listing_diagnostics( array( self::drop_row( 'release_draft', 'v1.2', $identity ) ) ),
			);
		}
		foreach ( array( 'tag', 'reason' ) as $key ) {
			$missing = $drop;
			unset( $missing[ $key ] );
			yield 'missing row ' . $key => array( self::listing_diagnostics( array( $missing ) ) );
		}
		yield 'nonstring reason' => array( self::listing_diagnostics( array( self::drop_row( array(), 'v1.2', '42' ) ) ) );
		yield 'extra row field' => array( self::listing_diagnostics( array( $drop + array( 'message' => 'remote prose' ) ) ) );
		yield 'undersampled wire' => array( self::listing_diagnostics( array( $drop ), 3, 2, true ) );
		yield 'empty undersampled wire' => array( self::listing_diagnostics( array(), 1, 1, true ) );
		yield 'projection supplied as wire' => array( self::listing_diagnostics( array( $projected_drop ) ) );
		yield 'contradictory projection' => array( self::listing_diagnostics( array( $projected_drop ), 3, 2, false ) );
		yield 'mixed wire and projection' => array( self::listing_diagnostics( array( $drop, $projected_drop ), 3, 2, false ) );
	}

	/**
	 * @param callable(): object $factory
	 */
	#[DataProvider( 'invalid_release_contract_inputs' )]
	public function test_release_contracts_reject_invalid_inputs( callable $factory ): void {
		$this->expectException( \InvalidArgumentException::class );
		$factory();
	}

	/** @return array<string, array{callable(): object}> */
	public static function invalid_release_contract_inputs(): array {
		$version_100 = '1.0.0-' . str_repeat( 'b', 94 );
		$version_101 = '1.0.0-' . str_repeat( 'c', 95 );

		return array(
			'native status: missing candidate evidence' => array( static fn (): object => new RepositoryReleaseNativeTargetStatus( true, '2.0.0', 'newer', 1_700_000_000, '', '', '', '', '', '42' ) ),
			'native status: unverified candidate code'  => array( static fn (): object => new RepositoryReleaseNativeTargetStatus( true, '2.0.0', 'newer', 1_700_000_000, '', 'release_version_mismatch', 'v2.0.0', '2.0.0', '2.0.0', '42' ) ),
			'native status: missing package header version' => array( static fn (): object => new RepositoryReleaseNativeTargetStatus( true, '2.0.0', 'newer', 1_700_000_000, '', 'release_identity_verified', 'v2.0.0', '2.0.0', '', '42' ) ),
			'candidate list: unbounded list'            => array( static fn (): object => new RepositoryReleaseCandidateList( array_map( static fn ( int $id ): RepositoryReleaseCandidate => self::release_candidate( provider_release_id: (string) $id ), range( 1, 9 ) ) ) ),
			'candidate list: duplicate identity'        => array( static fn (): object => new RepositoryReleaseCandidateList( array( self::release_candidate(), self::release_candidate( tag: 'v1.2.4', version: '1.2.4', published_at: '2026-08-18T12:00:00Z', expected_asset_names: array( 'example-1.2.4.zip' ) ) ) ) ),
			'candidate: newline in tag'                 => array( static fn (): object => self::release_candidate( tag: "invalid\ntag" ) ),
			'candidate: invalid utc timestamp'          => array( static fn (): object => self::release_candidate( published_at: '2026-99-99T99:99:99Z' ) ),
			'candidate: oversized version 101'          => array( static fn (): object => self::release_candidate( tag: $version_101, version: $version_101, prerelease: true ) ),
			'candidate: oversized tag 102'              => array( static fn (): object => self::release_candidate( tag: 'v' . $version_101, version: $version_100, prerelease: true ) ),
			'inspection: empty release id'              => array( static fn (): object => self::release_inspection( provider_release_id: '' ) ),
			'inspection: newline tag'                   => array( static fn (): object => self::release_inspection( tag: "invalid\ntag" ) ),
			'inspection: leading hyphen version'        => array( static fn (): object => self::release_inspection( version: '-1.2.3' ) ),
			'inspection: nul commit id'                 => array( static fn (): object => self::release_inspection( provider_commit_id: "commit\0identity" ) ),
			'inspection: traversal package root'        => array( static fn (): object => self::release_inspection( package_root: '../example' ) ),
			'inspection: oversized package root'        => array( static fn (): object => self::release_inspection( package_root: str_repeat( 'a', 192 ) ) ),
			'inspection: nested main file'              => array( static fn (): object => self::release_inspection( main_file: 'subdirectory/example.php' ) ),
			'inspection: oversized fingerprint'         => array( static fn (): object => self::release_inspection( fingerprint: str_repeat( 'f', 192 ) ) ),
			'inspection: v1 fingerprint'                => array( static fn (): object => self::release_inspection( fingerprint: 'v1:' . str_repeat( 'a', 64 ) ) ),
			'inspection: uppercase fingerprint'         => array( static fn (): object => self::release_inspection( fingerprint: 'v2:' . str_repeat( 'A', 64 ) ) ),
			'inspection: short fingerprint'             => array( static fn (): object => self::release_inspection( fingerprint: 'v2:' . str_repeat( 'a', 63 ) ) ),
			'inspection: long fingerprint'              => array( static fn (): object => self::release_inspection( fingerprint: 'v2:' . str_repeat( 'a', 65 ) ) ),
			'inspection: prefixed fingerprint'          => array( static fn (): object => self::release_inspection( fingerprint: 'provider:v2:0123456789abcdef' ) ),
			'inspection: newline fingerprint'           => array( static fn (): object => self::release_inspection( fingerprint: 'v2:' . str_repeat( 'a', 64 ) . "\n" ) ),
			'inspection: empty fingerprint'             => array( static fn (): object => self::release_inspection( fingerprint: '' ) ),
		);
	}

	public function test_release_one_shot_acquisition_readonly_value(): void {
		$value_class = new \ReflectionClass( RepositoryReleaseOneShotAcquisition::class );
		self::assertTrue( $value_class->isFinal() );
		self::assertTrue( $value_class->isReadOnly() );
		self::assertSame( array( 'inspection', 'artifact' ), self::public_property_names( RepositoryReleaseOneShotAcquisition::class ) );
		self::assertSame( RepositoryReleaseInspection::class, (string) $value_class->getProperty( 'inspection' )->getType() );
		self::assertSame( RepositoryReleaseArtifact::class, (string) $value_class->getProperty( 'artifact' )->getType() );

		$inspection = self::release_inspection(
			artifact_identity: 'asset-42',
			artifact_sha256: str_repeat( 'c', 64 ),
			publication_immutable: true,
			provenance_verified: true
		);
		$artifact   = $this->createStub( RepositoryReleaseArtifact::class );
		$acquired   = new RepositoryReleaseOneShotAcquisition( $inspection, $artifact );
		self::assertSame( $inspection, $acquired->inspection );
		self::assertSame( $artifact, $acquired->artifact );
	}

	public function test_release_rejection_carries_bounded_release_failures(): void {
		$rejection = RepositoryReleaseRejected::for_reason( 'release_invalid' );

		self::assertSame( 'release_invalid', $rejection->primary_reason() );
		self::assertSame( array( 'release_invalid' ), $rejection->reasons() );
		foreach ( array( 'cleanup_failed', 'release_changed', 'release_incompatible', 'no_releases' ) as $reason ) {
			self::assertSame( $reason, RepositoryReleaseRejected::for_reason( $reason )->primary_reason() );
		}
		self::assertSame(
			array( 'MAX_FAILURES' => 16 ),
			( new \ReflectionClass( RepositoryReleaseRejected::class ) )->getConstants()
		);
	}

	public function test_release_inspection_evidence_is_bounded_typed_and_path_free(): void {
		$fingerprint = 'v2:' . str_repeat( 'a', 64 );
		$inspection  = self::release_inspection(
			provider_release_id: 'release:42',
			tag: 'release/v1.2.3',
			provider_commit_id: 'commit:0123456789abcdef',
			package_root: 'example-plugin',
			fingerprint: $fingerprint
		);

		self::assertSame( 'release:42', $inspection->provider_release_id );
		self::assertSame( 'commit:0123456789abcdef', $inspection->provider_commit_id );
		self::assertSame( $fingerprint, $inspection->fingerprint );
		self::assertNull( $inspection->publication_immutable );
		self::assertNull( $inspection->provenance_verified );
		self::assertSame(
			array( 'provider_release_id', 'tag', 'version', 'provider_commit_id', 'package_root', 'main_file', 'fingerprint', 'artifact_identity', 'artifact_sha256', 'publication_immutable', 'provenance_verified' ),
			self::public_property_names( RepositoryReleaseInspection::class )
		);
	}

	public function test_provider_setup_metadata_supports_optional_bounded_credential_hints(): void {
		$default = self::setup_metadata();
		self::assertNull( $default->credential_example );
		self::assertNull( $default->credential_permission_hint );
		self::assertNull( $default->releases_documentation_url );

		$with_hints = self::setup_metadata(
			credential_example: ' a personal access token ',
			credential_permission_hint: ' Reads the repository. Needs Contents: read. ',
			releases_documentation_url: 'HTTPS://example.test/releases?format=zip#guide'
		);
		self::assertSame( 'a personal access token', $with_hints->credential_example );
		self::assertSame( 'Reads the repository. Needs Contents: read.', $with_hints->credential_permission_hint );
		self::assertSame( 'https://example.test/releases?format=zip#guide', $with_hints->releases_documentation_url );

		$base_url     = 'https://example.test/';
		$max_len_url  = $base_url . str_repeat( 'r', MetadataRules::URL_LENGTH - strlen( $base_url ) );
		$with_dns_url = self::setup_metadata(
			webhook_documentation_url: 'https://docs.github.com/en/webhooks',
			delivery_documentation_url: 'https://example.test:8443/deliveries',
			releases_documentation_url: $max_len_url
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
			$with_punycode_urls = self::setup_metadata(
				webhook_documentation_url: 'https://example.xn--p1ai/docs',
				delivery_documentation_url: 'https://xn--bcher-kva.example.test/docs',
				releases_documentation_url: 'https://xn--bcher-kva.example.test/docs'
			);
			self::assertSame( 'https://example.xn--p1ai/docs', $with_punycode_urls->webhook_documentation_url );
			self::assertSame( 'https://xn--bcher-kva.example.test/docs', $with_punycode_urls->delivery_documentation_url );
			self::assertSame( 'https://xn--bcher-kva.example.test/docs', $with_punycode_urls->releases_documentation_url );
		}
	}

	#[DataProvider( 'invalid_provider_setup_metadata' )]
	public function test_provider_setup_metadata_rejects_invalid_hints_and_urls( string $field, string $value ): void {
		$this->expectException( \InvalidArgumentException::class );
		match ( $field ) {
			'credential_example'         => self::setup_metadata( credential_example: $value ),
			'credential_permission_hint' => self::setup_metadata( credential_permission_hint: $value ),
			'releases_documentation_url' => self::setup_metadata( releases_documentation_url: $value ),
			'webhook_documentation_url'  => self::setup_metadata( webhook_documentation_url: $value ),
			'delivery_documentation_url' => self::setup_metadata( delivery_documentation_url: $value ),
			default                      => self::fail( 'Unknown setup metadata field: ' . $field ),
		};
	}

	/** @return iterable<string, array{string, string}> */
	public static function invalid_provider_setup_metadata(): iterable {
		$invalid_hints = array(
			'empty'     => '',
			'spaces'    => '   ',
			'newline'   => "line one\nline two",
			'nul'       => "bad\x00value",
			'oversized' => str_repeat( 'a', MetadataRules::DETAIL_LENGTH + 1 ),
		);
		foreach ( $invalid_hints as $label => $invalid ) {
			yield 'credential_example ' . $label => array( 'credential_example', $invalid );
			yield 'credential_permission_hint ' . $label => array( 'credential_permission_hint', $invalid );
		}

		$base_url     = 'https://example.test/';
		$invalid_urls = array_merge(
			// Whitespace, scheme, port, credentials, control characters, and length cap.
			array( '', '   ', ' https://example.test/releases', 'https://example.test/releases ', ' https://example.test/releases ', ' ' . $base_url . str_repeat( 'r', MetadataRules::URL_LENGTH - strlen( $base_url ) ), 'http://example.test/releases', 'https://example.test:0/releases', 'https://example.test/foo\\bar', 'https://user:pass@example.test/releases', 'https://user@example.test/releases', "https://example.test/releases\n", "https://example.test/\0releases", $base_url . str_repeat( 'r', MetadataRules::URL_LENGTH - strlen( $base_url ) + 1 ) ),
			// Reserved, local, malformed DNS, and invalid punycode hostnames.
			array( 'https://localhost/releases', 'https://app.localhost/releases', 'https://site.local/releases', 'https://service.internal/releases', 'https://site.invalid/releases', 'https://intranet/releases', 'https://example.test./releases', 'https://.example.test/releases', 'https://a..b.test/releases', 'https://-bad.example.test/docs', 'https://bad-.example.test/docs', 'https://' . str_repeat( 'a', 64 ) . '.example.test/docs', 'https://example.123/releases', 'https://example.xn--9999/docs', 'https://xn--9999.example.test/docs', 'https://example.xn--/docs', 'https://example.xn--a-/docs', 'https://xn--.example.test/docs', 'https://xn--a-.example.test/docs', 'https://xn--a-0hc.example.test/docs', 'https://xn--ab-j1t.example.test/docs' ),
			// IPv4 literals (public, loopback, private, reserved, hex/short forms).
			array( 'https://0x7f.0x0.0x0.0x1/releases', 'https://93.184.216.34/releases', 'https://1.1.1.1/releases', 'https://127.0.0.1/releases', 'https://127.1/releases', 'https://10.0.0.1/releases', 'https://100.64.0.1/releases', 'https://192.0.0.1/releases', 'https://192.0.2.1/releases', 'https://192.88.99.1/releases', 'https://192.168.1.1/releases', 'https://198.18.0.1/releases', 'https://198.51.100.1/releases', 'https://203.0.113.1/releases', 'https://224.0.0.1/releases', 'https://240.0.0.1/releases', 'https://255.255.255.255/releases', 'https://0.0.0.0/releases' ),
			// IPv6 literals (public, loopback, reserved, and IPv4-mapped forms).
			array( 'https://[2606:2800:220:1:248:1893:25c8:1946]/releases', 'https://[2606:4700:4700::1111]/releases', 'https://[::1]/releases', 'https://[::]/releases', 'https://[100::1]/releases', 'https://[64:ff9b::1]/releases', 'https://[64:ff9b:1::1]/releases', 'https://[2001:2::1]/releases', 'https://[2001:db8::1]/releases', 'https://[2d00::1]/releases', 'https://[3000::1]/releases', 'https://[3ffe::1]/releases', 'https://[3fff::1]/releases', 'https://[fec0::1]/releases', 'https://[ff02::1]/releases', 'https://[::ffff:127.0.0.1]/releases', 'https://[::ffff:192.0.2.1]/releases', 'https://[::ffff:100.64.0.1]/releases', 'https://[::ffff:224.0.0.1]/releases', 'https://[0:0:0:0:0:ffff:c000:0201]/releases', 'https://[::ffff:93.184.216.34]/releases' )
		);
		foreach ( $invalid_urls as $index => $invalid_url ) {
			yield 'releases_documentation_url ' . $index => array( 'releases_documentation_url', $invalid_url );
		}

		foreach ( array( 'https://93.184.216.34/webhooks', 'https://[2606:2800:220:1:248:1893:25c8:1946]/webhooks' ) as $index => $ip_url ) {
			yield 'webhook_documentation_url ip ' . $index => array( 'webhook_documentation_url', $ip_url );
			yield 'delivery_documentation_url ip ' . $index => array( 'delivery_documentation_url', $ip_url );
		}
	}

	public function test_provider_metadata_supports_optional_extension_metadata_without_changing_to_array(): void {
		$legacy = new ProviderMetadata( ProviderCode::parse( 'fixture' ), 'Fixture', 'https://example.test', 'Owner' );
		self::assertNull( $legacy->extension );

		$extension = new ExtensionMetadata(
			version: '1.2.3-beta.1',
			homepage_url: 'https://example.test/extension',
			icon_paths: array( 'M0 0L24 24' ),
			primary_color: '#123456'
		);
		$extended  = new ProviderMetadata( ProviderCode::parse( 'fixture' ), 'Fixture', 'https://example.test', 'Owner', null, 2, $extension );

		self::assertSame( $extension, $extended->extension );
		self::assertSame( $legacy->to_array(), $extended->to_array() );
		self::assertSame( array( 'code', 'label', 'repository_url_base', 'owner_label' ), array_keys( $extended->to_array() ) );
	}

	public function test_manual_capability_fixture_resolves_readonly_lookup_values(): void {
		$provider   = new StubRepositoryProvider( new ProviderMetadata( ProviderCode::parse( 'fixture' ), 'Fixture', 'https://example.test/', 'Owner' ) );
		$request    = new RepositoryLookupRequest( 'group/subgroup/package', 'credential-one', true );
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
		$archive          = $this->createStub( PreparedArchive::class );
		$recorded_request = null;
		$provider         = new StubRepositoryProvider(
			new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ),
			prepare_archive: static function ( ArchiveRequest $request ) use ( $archive, &$recorded_request ): PreparedArchive {
				$recorded_request = $request;
				return $archive;
			}
		);
		$registry         = new ProviderRegistry( array( $provider ) );
		$request          = new ArchiveRequest(
			new RepositoryReference( 'owner/repository', '42', true, 'credential-one' ),
			'abcdef'
		);

		$capability = $registry->get( ProviderCode::parse( 'gh' ) );

		self::assertSame( $provider, $capability );
		self::assertSame( $archive, $capability->prepare_archive( $request ) );
		self::assertSame( $request, $recorded_request );
	}

	#[DataProvider( 'valid_credential_field_metadata' )]
	public function test_credential_field_metadata_supports_url_type_and_optional_host_determining_flag(
		CredentialFieldMetadata $field,
		string $expected_key,
		string $expected_type,
		bool $expected_required,
		bool $expected_host_determining
	): void {
		self::assertSame( $expected_key, $field->key );
		self::assertSame( $expected_type, $field->type );
		self::assertSame( $expected_required, $field->required );
		self::assertSame( $expected_host_determining, $field->host_determining );
	}

	/** @return array<string, array{CredentialFieldMetadata, string, string, bool, bool}> */
	public static function valid_credential_field_metadata(): array {
		return array(
			'default text'       => array( new CredentialFieldMetadata( 'owner', 'Resource owner' ), 'owner', 'text', false, false ),
			'required email'     => array( new CredentialFieldMetadata( 'account_email', 'Account email', 'email', true ), 'account_email', 'email', true, false ),
			'default url host'   => array( new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', true, 'https://git.example.com', 'Self-hosted instance base URL.' ), 'instance_url', 'url', true, true ),
			'non-host url'       => array( new CredentialFieldMetadata( 'docs_url', 'Documentation URL', 'url', false, 'https://docs.example.com', 'Informational link that does not determine the API host.', false ), 'docs_url', 'url', false, false ),
			'explicit host url'  => array( new CredentialFieldMetadata( 'api_url', 'API URL', 'url', true, 'https://api.example.com', 'Explicitly host-determining API base URL.', true ), 'api_url', 'url', true, true ),
			'explicit host text' => array( new CredentialFieldMetadata( 'api_host', 'API host', 'text', true, '', '', true ), 'api_host', 'text', true, true ),
		);
	}

	#[DataProvider( 'invalid_credential_field_types' )]
	public function test_credential_field_metadata_rejects_unsupported_types( string $invalid_type ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Credential field types must be text, email or url.' );
		new CredentialFieldMetadata( 'field', 'Label', $invalid_type );
	}

	/** @return array<string, array{string}> */
	public static function invalid_credential_field_types(): array {
		return array(
			'password'  => array( 'password' ),
			'select'    => array( 'select' ),
			'textarea'  => array( 'textarea' ),
			'uppercase' => array( 'URL' ),
			'empty'     => array( '' ),
		);
	}

	public function test_provider_api_host_contract_registers_host_determining_fields_and_keeps_fixed_host_providers_empty(): void {
		$catalog  = new ProviderSecretPolicyCatalog();
		$registry = new ProviderRegistry( array(), $catalog );

		// 1. A fixed-host provider declares zero host-determining credential fields.
		$registry->register(
			$this->provider_with_credential_fields(
				'fixed',
				array( new CredentialFieldMetadata( 'owner', 'Owner', 'text', true ) )
			)
		);
		self::assertSame( array(), $catalog->host_determining_fields( 'fixed', 'pat' ) );
		self::assertNull( $catalog->host_determining_fields( 'fixed', 'unknown-kind' ) );
		self::assertNull( $catalog->host_determining_fields( 'unregistered', 'pat' ) );

		// 2. A self-hosted provider declaring host_determining fields registers them in the policy catalog.
		$registry->register(
			$this->provider_with_credential_fields(
				'gitlab',
				array(
					new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', true, 'https://gitlab.example', '', true ),
					new CredentialFieldMetadata( 'namespace', 'Namespace', 'text', false ),
				)
			)
		);
		self::assertSame( array( 'instance_url' ), $catalog->host_determining_fields( 'gitlab', 'pat' ) );
	}

	/**
	 * @param class-string $class_name
	 * @return list<string>
	 */
	private static function public_property_names( string $class_name ): array {
		return array_map(
			static fn ( \ReflectionProperty $property ): string => $property->name,
			( new \ReflectionClass( $class_name ) )->getProperties( \ReflectionProperty::IS_PUBLIC )
		);
	}

	/**
	 * @return array{release_identity: mixed, tag: mixed, reason: mixed}
	 */
	private static function drop_row( mixed $reason, mixed $tag = 'v1.2', mixed $release_identity = '42' ): array {
		return array(
			'release_identity' => $release_identity,
			'tag'              => $tag,
			'reason'           => $reason,
		);
	}

	/**
	 * @return array{reason: string, tag: ?string}
	 */
	private static function projected_drop( string $reason, ?string $tag ): array {
		return array(
			'reason' => $reason,
			'tag'    => $tag,
		);
	}

	/**
	 * @param list<array<string, mixed>> $drops
	 * @return array{scanned_count: int, dropped_count: int, drops: list<array<string, mixed>>, truncated: bool}
	 */
	private static function listing_diagnostics(
		array $drops,
		int $scanned_count = 1,
		int $dropped_count = 1,
		bool $truncated = false
	): array {
		return array(
			'scanned_count' => $scanned_count,
			'dropped_count' => $dropped_count,
			'drops'         => $drops,
			'truncated'     => $truncated,
		);
	}

	/**
	 * @param list<string> $expected_asset_names
	 */
	private static function release_candidate(
		string $provider_release_id = '42',
		string $tag = 'v1.2.3',
		string $version = '1.2.3',
		bool $prerelease = false,
		string $published_at = '2026-08-17T12:00:00Z',
		array $expected_asset_names = array( 'example-1.2.3.zip' ),
		string $artifact_identity = '',
		string $artifact_sha256 = '',
		?bool $publication_immutable = null,
		?bool $provenance_verified = null
	): RepositoryReleaseCandidate {
		return new RepositoryReleaseCandidate(
			$provider_release_id,
			$tag,
			$version,
			$prerelease,
			$published_at,
			$expected_asset_names,
			$artifact_identity,
			$artifact_sha256,
			$publication_immutable,
			$provenance_verified
		);
	}

	private static function release_inspection(
		string $provider_release_id = '42',
		string $tag = 'v1.2.3',
		string $version = '1.2.3',
		?string $provider_commit_id = null,
		string $package_root = 'example',
		string $main_file = 'example.php',
		?string $fingerprint = null,
		string $artifact_identity = '',
		string $artifact_sha256 = '',
		?bool $publication_immutable = null,
		?bool $provenance_verified = null
	): RepositoryReleaseInspection {
		return new RepositoryReleaseInspection(
			$provider_release_id,
			$tag,
			$version,
			$provider_commit_id ?? str_repeat( 'a', 40 ),
			$package_root,
			$main_file,
			$fingerprint ?? 'v2:' . str_repeat( 'b', 64 ),
			$artifact_identity,
			$artifact_sha256,
			$publication_immutable,
			$provenance_verified
		);
	}

	private static function setup_metadata(
		string $webhook_documentation_url = 'https://example.test/webhooks',
		string $delivery_documentation_url = 'https://example.test/deliveries',
		?string $credential_example = null,
		?string $credential_permission_hint = null,
		?string $releases_documentation_url = null
	): ProviderSetupMetadata {
		return new ProviderSetupMetadata(
			'Create a read-only token.',
			array(
				array(
					'label' => 'Tokens',
					'url'   => 'https://example.test/tokens',
				),
			),
			'Repository settings',
			'Push',
			$webhook_documentation_url,
			$delivery_documentation_url,
			$credential_example,
			$credential_permission_hint,
			$releases_documentation_url
		);
	}

	/**
	 * @param list<CredentialFieldMetadata> $fields
	 */
	private function provider_with_credential_fields( string $code, array $fields ): RepositoryProvider {
		$metadata = new ProviderMetadata(
			ProviderCode::parse( $code ),
			ucfirst( $code ),
			'https://' . $code . '.example/',
			'Owner',
			new ProviderAdminMetadata(
				array( new CredentialKindMetadata( 'pat', 'Personal access token', 'Token', 'tok_...', $fields ) ),
				array()
			)
		);
		$policy   = $this->createConfiguredStub(
			ProviderCredentialPolicy::class,
			array( 'get_provider' => $metadata->code )
		);

		return new class( $metadata, $policy ) extends StubRepositoryProvider implements ProviderCredentialPolicySupplier {
			public function __construct(
				ProviderMetadata $metadata,
				private ProviderCredentialPolicy $policy
			) {
				parent::__construct( $metadata );
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->policy;
			}
		};
	}
}
