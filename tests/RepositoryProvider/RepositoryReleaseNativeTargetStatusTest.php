<?php

declare(strict_types=1);

namespace RAN\Tests\RepositoryProvider;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\RepositoryProvider\RepositoryReleaseNativeTargetStatus;
use RuntimeException;
use stdClass;

#[CoversClass( RepositoryReleaseNativeTargetStatus::class )]
final class RepositoryReleaseNativeTargetStatusTest extends TestCase {

	public function test_projects_valid_active_statuses_with_and_without_candidate_mapper(): void {
		$empty = RepositoryReleaseNativeTargetStatus::from_broker_status( self::outer_status() );
		self::assertTrue( $empty->active );
		self::assertSame( '', $empty->offered_version );
		self::assertSame( '', $empty->version_relationship );
		self::assertNull( $empty->last_check );
		self::assertNull( $empty->next_check );
		self::assertSame( '', $empty->failure_code );
		self::assertSame( '', $empty->candidate_code );
		self::assertSame( '', $empty->candidate_provider_release_id );

		$advisory = self::outer_status(
			array(
				'candidate_tag'            => 'v1.2.0',
				'candidate_version'        => '1.2.0',
				'installed_version'        => '1.0.0',
				'last_check'               => 1_700_000_000,
				'offered_release_identity' => 'release:42',
				'offered_version'          => '1.2.0',
				'relationship'             => 'newer',
			)
		);
		$mapper   = static fn ( string $code ): string => match ( $code ) {
			'archive_identity_verified' => 'release_identity_verified',
			'archive_version_mismatch'  => 'release_version_mismatch',
			'digest_missing'            => 'digest_missing',
			default                     => 'github_updater_release_incompatible',
		};
		$status   = RepositoryReleaseNativeTargetStatus::from_broker_status( $advisory, $mapper );
		self::assertTrue( $status->active );
		self::assertSame( '1.2.0', $status->offered_version );
		self::assertSame( 'newer', $status->version_relationship );
		self::assertSame( 1_700_000_000, $status->last_check );
		self::assertSame( '', $status->candidate_code );
		self::assertSame( '', $status->candidate_release_tag );
		self::assertSame( '', $status->candidate_release_version );
		self::assertSame( '', $status->candidate_package_header_version );
		self::assertSame( '', $status->candidate_provider_release_id );

		$verified = self::outer_status(
			array(
				'candidate_header_version'  => '1.2.0',
				'candidate_tag'             => 'v1.2.0',
				'candidate_validation_code' => 'archive_identity_verified',
				'candidate_version'         => '1.2.0',
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'offered_release_identity'  => 'provider-release-42',
				'offered_version'           => '1.2.0',
				'relationship'              => 'newer',
			)
		);

		$without_mapper = RepositoryReleaseNativeTargetStatus::from_broker_status( $verified );
		self::assertTrue( $without_mapper->active );
		self::assertSame( '1.2.0', $without_mapper->offered_version );
		self::assertSame( '', $without_mapper->candidate_code );
		self::assertSame( '', $without_mapper->candidate_provider_release_id );

		$with_mapper = RepositoryReleaseNativeTargetStatus::from_broker_status( $verified, $mapper );
		self::assertTrue( $with_mapper->active );
		self::assertSame( '1.2.0', $with_mapper->offered_version );
		self::assertSame( 'release_identity_verified', $with_mapper->candidate_code );
		self::assertSame( 'v1.2.0', $with_mapper->candidate_release_tag );
		self::assertSame( '1.2.0', $with_mapper->candidate_release_version );
		self::assertSame( '1.2.0', $with_mapper->candidate_package_header_version );
		self::assertSame( 'provider-release-42', $with_mapper->candidate_provider_release_id );

		$verified_without_offer = self::outer_status(
			array(
				'candidate_header_version'  => '1.2.0',
				'candidate_tag'             => 'v1.2.0',
				'candidate_validation_code' => 'archive_identity_verified',
				'candidate_version'         => '1.2.0',
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'relationship'              => 'newer',
			)
		);
		$verified_no_offer_core = RepositoryReleaseNativeTargetStatus::from_broker_status( $verified_without_offer );
		self::assertTrue( $verified_no_offer_core->active );
		self::assertSame( '', $verified_no_offer_core->offered_version );
		self::assertSame( '', $verified_no_offer_core->candidate_code );
		$verified_no_offer_mapped = RepositoryReleaseNativeTargetStatus::from_broker_status( $verified_without_offer, $mapper );
		self::assertTrue( $verified_no_offer_mapped->active );
		self::assertSame( '', $verified_no_offer_mapped->offered_version );
		self::assertSame( 'release_identity_verified', $verified_no_offer_mapped->candidate_code );
		self::assertSame( 'v1.2.0', $verified_no_offer_mapped->candidate_release_tag );
		self::assertSame( '1.2.0', $verified_no_offer_mapped->candidate_release_version );
		self::assertSame( '1.2.0', $verified_no_offer_mapped->candidate_package_header_version );
		self::assertSame( '', $verified_no_offer_mapped->candidate_provider_release_id );

		$rejected = RepositoryReleaseNativeTargetStatus::from_broker_status(
			self::outer_status(
				array(
					'candidate_header_version'  => '1.1.0',
					'candidate_tag'             => 'v1.2.0',
					'candidate_validation_code' => 'archive_version_mismatch',
					'candidate_version'         => '1.2.0',
					'installed_version'         => '1.0.0',
					'last_check'                => 1_700_000_000,
					'relationship'              => 'newer',
				)
			),
			$mapper
		);
		self::assertTrue( $rejected->active );
		self::assertSame( '', $rejected->offered_version );
		self::assertSame( 'release_version_mismatch', $rejected->candidate_code );
		self::assertSame( 'v1.2.0', $rejected->candidate_release_tag );
		self::assertSame( '1.2.0', $rejected->candidate_release_version );
		self::assertSame( '1.1.0', $rejected->candidate_package_header_version );
		self::assertSame( '', $rejected->candidate_provider_release_id );

		$consumed = RepositoryReleaseNativeTargetStatus::from_broker_status(
			self::outer_status(
				array(
					'candidate_tag'     => 'v1.2.0',
					'candidate_version' => '1.2.0',
					'failure_code'      => 'download_digest_mismatch',
					'installed_version' => '1.0.0',
					'last_check'        => 1_700_000_000,
					'relationship'      => 'newer',
				)
			)
		);
		self::assertTrue( $consumed->active );
		self::assertSame( '', $consumed->offered_version );
		self::assertSame( 'download_digest_mismatch', $consumed->failure_code );
		self::assertSame( 'newer', $consumed->version_relationship );

		$offer_without_candidate = self::outer_status(
			array(
				'installed_version'        => '1.0.0',
				'last_check'               => 1_700_000_000,
				'offered_release_identity' => 'release:42',
				'offered_version'          => '1.1.0',
				'relationship'             => 'newer',
			)
		);
		foreach ( array( null, $mapper ) as $candidate_mapper ) {
			$projected = RepositoryReleaseNativeTargetStatus::from_broker_status( $offer_without_candidate, $candidate_mapper );
			self::assertTrue( $projected->active );
			self::assertSame( '1.1.0', $projected->offered_version );
			self::assertSame( 'newer', $projected->version_relationship );
			self::assertSame( '', $projected->candidate_code );
			self::assertSame( '', $projected->candidate_provider_release_id );
		}
	}

	/** @return array<string, array{string}> */
	public static function tagless_broker_validation_codes(): array {
		return array(
			'release_list_failed'          => array( 'release_list_failed' ),
			'candidate_list_invalid'       => array( 'candidate_list_invalid' ),
			'candidate_invalid'            => array( 'candidate_invalid' ),
			'candidate_not_newer'          => array( 'candidate_not_newer' ),
			'candidate_admission_rejected' => array( 'candidate_admission_rejected' ),
		);
	}

	#[DataProvider( 'tagless_broker_validation_codes' )]
	public function test_accepts_tagless_broker_validation_codes_and_clears_candidate_fields( string $validation_code ): void {
		$outer  = self::outer_status(
			array(
				'candidate_validation_code' => $validation_code,
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
			)
		);
		$mapper = static fn (): string => 'github_updater_release_incompatible';

		foreach ( array( null, $mapper ) as $candidate_mapper ) {
			$status = RepositoryReleaseNativeTargetStatus::from_broker_status( $outer, $candidate_mapper );
			self::assertTrue( $status->active );
			self::assertSame( '', $status->offered_version );
			self::assertSame( '', $status->version_relationship );
			self::assertSame( 1_700_000_000, $status->last_check );
			self::assertSame( '', $status->failure_code );
			self::assertSame( '', $status->candidate_code );
			self::assertSame( '', $status->candidate_release_tag );
			self::assertSame( '', $status->candidate_release_version );
			self::assertSame( '', $status->candidate_package_header_version );
			self::assertSame( '', $status->candidate_provider_release_id );
		}
	}

	/** @return array<string, array{string, string, string}> */
	public static function tagged_broker_rejection_codes(): array {
		return array(
			'not newer same'               => array( 'candidate_not_newer', 'same', 'github_updater_release_incompatible' ),
			'not newer older'              => array( 'candidate_not_newer', 'older', 'github_updater_release_incompatible' ),
			'invalid candidate'            => array( 'candidate_invalid', 'invalid', 'github_updater_release_incompatible' ),
			'inspection failed'            => array( 'candidate_inspection_failed', 'newer', 'github_updater_release_incompatible' ),
			'admission rejected'           => array( 'candidate_admission_rejected', 'newer', 'github_updater_release_incompatible' ),
			'descriptor mismatch'          => array( 'candidate_descriptor_mismatch', 'newer', 'github_updater_release_incompatible' ),
			'digest missing mapped direct' => array( 'digest_missing', 'newer', 'digest_missing' ),
		);
	}

	#[DataProvider( 'tagged_broker_rejection_codes' )]
	public function test_projects_tagged_broker_rejection_codes_with_and_without_mapper(
		string $validation_code,
		string $relationship,
		string $expected_mapped_code
	): void {
		$outer  = self::outer_status(
			array(
				'candidate_tag'             => 'v1.0.0',
				'candidate_validation_code' => $validation_code,
				'candidate_version'         => '1.0.0',
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'relationship'              => $relationship,
			)
		);
		$mapper = static fn ( string $code ): string => 'digest_missing' === $code ? 'digest_missing' : 'github_updater_release_incompatible';

		$without_mapper = RepositoryReleaseNativeTargetStatus::from_broker_status( $outer );
		self::assertTrue( $without_mapper->active );
		self::assertSame( $relationship, $without_mapper->version_relationship );
		self::assertSame( '', $without_mapper->candidate_code );
		self::assertSame( '', $without_mapper->candidate_release_tag );

		$with_mapper = RepositoryReleaseNativeTargetStatus::from_broker_status( $outer, $mapper );
		self::assertTrue( $with_mapper->active );
		self::assertSame( $relationship, $with_mapper->version_relationship );
		self::assertSame( $expected_mapped_code, $with_mapper->candidate_code );
		self::assertSame( 'v1.0.0', $with_mapper->candidate_release_tag );
		self::assertSame( '1.0.0', $with_mapper->candidate_release_version );
		self::assertSame( '', $with_mapper->candidate_package_header_version );
		self::assertSame( '', $with_mapper->candidate_provider_release_id );
	}

	public function test_accepts_reordered_keys_and_exact_maximum_lengths(): void {
		$max_version = '1' . str_repeat( '.0', 31 ) . 'a';
		$max_code    = 'a' . str_repeat( 'b', 63 );
		$max_tag     = str_repeat( 't', 100 );
		$max_id      = str_repeat( 'i', 191 );
		$reordered   = array(
			'native'               => array(
				'relationship'              => 'newer',
				'offered_version'           => $max_version,
				'offered_release_identity'  => $max_id,
				'last_native_outcome'       => array(),
				'last_check'                => 1,
				'installed_version'         => $max_version,
				'failure_code'              => $max_code,
				'candidate_version'         => $max_version,
				'candidate_validation_code' => 'archive_identity_verified',
				'candidate_tag'             => $max_tag,
				'candidate_header_version'  => $max_version,
			),
			'code'                 => 'target_active',
			'hooks_registered'     => true,
			'declaration_accepted' => true,
			'state'                => 'active',
		);

		$status = RepositoryReleaseNativeTargetStatus::from_broker_status(
			$reordered,
			static fn (): string => 'release_identity_verified'
		);

		self::assertTrue( $status->active );
		self::assertSame( $max_version, $status->offered_version );
		self::assertSame( $max_code, $status->failure_code );
		self::assertSame( $max_tag, $status->candidate_release_tag );
		self::assertSame( $max_id, $status->candidate_provider_release_id );
		self::assertSame( 1, $status->last_check );
	}

	public function test_handles_last_native_outcome_variants_strictly(): void {
		foreach ( array(
			null,
			array(),
			array(
				'outcome'            => 'verified_success',
				'source'             => 'release_updater',
				'wordpress_code'     => null,
				'release_identity'   => '42',
				'version'            => '1.0.0',
				'last_observed_step' => 'completion_observed',
				'recorded_at'        => 1_700_000_000,
			),
			array( 'opaque' => new stdClass() ),
		) as $outcome ) {
			$status = RepositoryReleaseNativeTargetStatus::from_broker_status(
				self::outer_status( array( 'last_native_outcome' => $outcome ) )
			);
			self::assertTrue( $status->active );
			self::assertArrayNotHasKey( 'last_native_outcome', get_object_vars( $status ) );
		}

		foreach ( array( 'invalid', false, 1, new stdClass() ) as $invalid_outcome ) {
			$status = RepositoryReleaseNativeTargetStatus::from_broker_status(
				self::outer_status( array( 'last_native_outcome' => $invalid_outcome ) )
			);
			self::assertFalse( $status->active );
			self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
		}

		$legacy_ten_keys = self::outer_status();
		unset( $legacy_ten_keys['native']['last_native_outcome'] );
		$rejected = RepositoryReleaseNativeTargetStatus::from_broker_status( $legacy_ten_keys );
		self::assertFalse( $rejected->active );
		self::assertSame( 'github_updater_status_unavailable', $rejected->failure_code );
	}

	public function test_projects_non_active_and_malformed_outer_envelopes(): void {
		foreach ( array( 'new', 'queued', 'deferred' ) as $state ) {
			$status = RepositoryReleaseNativeTargetStatus::from_broker_status(
				array(
					'state'                => $state,
					'declaration_accepted' => 'new' !== $state,
					'hooks_registered'     => false,
					'code'                 => 'target_' . $state,
					'native'               => null,
				)
			);
			self::assertFalse( $status->active );
			self::assertSame( '', $status->failure_code );
		}

		$mismatched_active = RepositoryReleaseNativeTargetStatus::from_broker_status(
			array(
				'state'                => 'active',
				'declaration_accepted' => true,
				'hooks_registered'     => false,
				'code'                 => 'target_active',
				'native'               => null,
			)
		);
		self::assertFalse( $mismatched_active->active );
		self::assertSame( '', $mismatched_active->failure_code );

		$inactive = RepositoryReleaseNativeTargetStatus::from_broker_status(
			array(
				'state'                => 'inactive',
				'declaration_accepted' => false,
				'hooks_registered'     => false,
				'code'                 => 'runtime_environment_invalid',
				'native'               => null,
			)
		);
		self::assertFalse( $inactive->active );
		self::assertSame( 'github_updater_runtime_environment_invalid', $inactive->failure_code );

		$truncated = RepositoryReleaseNativeTargetStatus::from_broker_status(
			array(
				'state'                => 'inactive',
				'declaration_accepted' => false,
				'hooks_registered'     => false,
				'code'                 => str_repeat( 'a', 64 ),
				'native'               => null,
			)
		);
		self::assertFalse( $truncated->active );
		self::assertSame( 'github_updater_' . str_repeat( 'a', 48 ), $truncated->failure_code );
		self::assertSame( 63, strlen( $truncated->failure_code ) );

		$invalid_inactive_code = RepositoryReleaseNativeTargetStatus::from_broker_status(
			array(
				'state'                => 'inactive',
				'declaration_accepted' => false,
				'hooks_registered'     => false,
				'code'                 => 'INVALID CODE',
				'native'               => null,
			)
		);
		self::assertFalse( $invalid_inactive_code->active );
		self::assertSame( 'github_updater_status_unavailable', $invalid_inactive_code->failure_code );

		foreach ( array(
			null,
			false,
			'active',
			42,
			new stdClass(),
			array(),
			array( 'state' => 'active' ),
			array(
				'state'                => 'active',
				'declaration_accepted' => true,
				'hooks_registered'     => true,
				'code'                 => 'target_active',
				'native'               => null,
				'extra'                => true,
			),
			array(
				'state'                => 'active',
				'declaration_accepted' => true,
				'hooks_registered'     => true,
				'code'                 => 'target_active',
				0                      => null,
			),
		) as $malformed ) {
			$status = RepositoryReleaseNativeTargetStatus::from_broker_status( $malformed );
			self::assertFalse( $status->active );
			self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
		}
	}

	/** @param array<int|string, mixed> $patch */
	#[DataProvider( 'invalid_native_payloads' )]
	public function test_rejects_malformed_keys_candidate_tuples_and_field_boundaries(
		array $patch,
		?string $missing_key = null,
		mixed $raw_native = null
	): void {
		$outer = self::outer_status( $patch );
		if ( null !== $missing_key ) {
			unset( $outer['native'][ $missing_key ] );
		}
		if ( 3 === func_num_args() ) {
			$outer['native'] = $raw_native;
		}

		$status = RepositoryReleaseNativeTargetStatus::from_broker_status( $outer );
		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
	}

	/** @return array<string, array{0: array<int|string, mixed>, 1?: ?string, 2?: mixed}> */
	public static function invalid_native_payloads(): array {
		$cases = array(
			'non-array native null'              => array( array(), null, null ),
			'non-array native string'            => array( array(), null, 'native' ),
			'extra native key'                   => array( array( 'unexpected' => null ) ),
			'numeric key replacing native key'   => array( array( 0 => null ), 'last_check' ),
			'offered version without identity'   => array(
				array(
					'candidate_tag'     => 'v1.2.0',
					'candidate_version' => '1.2.0',
					'offered_version'   => '1.2.0',
					'relationship'      => 'newer',
				),
			),
			'offered identity without version'   => array(
				array(
					'offered_release_identity' => 'release:42',
				),
			),
			'candidate tag without version'      => array(
				array(
					'candidate_tag' => 'v1.2.0',
				),
			),
			'candidate version without tag'      => array(
				array(
					'candidate_version' => '1.2.0',
				),
			),
			'verified code without candidate'    => array(
				array(
					'candidate_validation_code' => 'archive_identity_verified',
				),
			),
			'tagless rejection code with offer'  => array(
				array(
					'candidate_validation_code' => 'release_list_failed',
					'offered_release_identity'  => 'release:42',
					'offered_version'           => '1.2.0',
					'relationship'              => 'newer',
				),
			),
			'header version without candidate'   => array(
				array(
					'candidate_header_version' => '1.2.0',
				),
			),
			'advisory with header version'       => array(
				array(
					'candidate_header_version' => '1.2.0',
					'candidate_tag'            => 'v1.2.0',
					'candidate_version'        => '1.2.0',
					'offered_release_identity' => 'release:42',
					'offered_version'          => '1.2.0',
					'relationship'             => 'newer',
				),
			),
			'advisory with non-newer relation'   => array(
				array(
					'candidate_tag'            => 'v1.2.0',
					'candidate_version'        => '1.2.0',
					'offered_release_identity' => 'release:42',
					'offered_version'          => '1.2.0',
					'relationship'             => 'older',
				),
			),
			'advisory with mismatched offer'     => array(
				array(
					'candidate_tag'            => 'v1.2.0',
					'candidate_version'        => '1.2.0',
					'offered_release_identity' => 'release:42',
					'offered_version'          => '1.3.0',
					'relationship'             => 'newer',
				),
			),
			'consumed offer missing installed'   => array(
				array(
					'candidate_tag'     => 'v1.2.0',
					'candidate_version' => '1.2.0',
					'last_check'        => 1_700_000_000,
					'relationship'      => 'newer',
				),
			),
			'consumed offer missing last_check'  => array(
				array(
					'candidate_tag'     => 'v1.2.0',
					'candidate_version' => '1.2.0',
					'installed_version' => '1.0.0',
					'relationship'      => 'newer',
				),
			),
			'verified missing header version'    => array(
				array(
					'candidate_tag'             => 'v1.2.0',
					'candidate_validation_code' => 'archive_identity_verified',
					'candidate_version'         => '1.2.0',
				),
			),
			'rejected candidate with offer'      => array(
				array(
					'candidate_tag'             => 'v1.2.0',
					'candidate_validation_code' => 'archive_version_mismatch',
					'candidate_version'         => '1.2.0',
					'offered_release_identity'  => 'release:42',
					'offered_version'           => '1.2.0',
					'relationship'              => 'newer',
				),
			),
			'last_check zero'                    => array( array( 'last_check' => 0 ) ),
			'last_check negative'                => array( array( 'last_check' => -5 ) ),
			'last_check float'                   => array( array( 'last_check' => 1.5 ) ),
			'last_check string'                  => array( array( 'last_check' => '1700000000' ) ),
			'last_check bool'                    => array( array( 'last_check' => true ) ),
			'candidate_tag empty'                => array( array( 'candidate_tag' => '' ) ),
			'candidate_tag too long'             => array( array( 'candidate_tag' => str_repeat( 't', 101 ) ) ),
			'candidate_tag control char'         => array( array( 'candidate_tag' => "v1.0.0\n" ) ),
			'offered_release_identity empty'     => array(
				array(
					'offered_release_identity' => '',
					'offered_version'          => '1.0.0',
				),
			),
			'offered_release_identity too long'  => array(
				array(
					'offered_release_identity' => str_repeat( 'i', 192 ),
					'offered_version'          => '1.0.0',
				),
			),
			'offered_release_identity null byte' => array(
				array(
					'offered_release_identity' => "id\x00x",
					'offered_version'          => '1.0.0',
				),
			),
			'installed_version empty'            => array( array( 'installed_version' => '' ) ),
			'installed_version too long'         => array( array( 'installed_version' => str_repeat( '1', 65 ) ) ),
			'installed_version bad start'        => array( array( 'installed_version' => '-1.0.0' ) ),
			'installed_version whitespace'       => array( array( 'installed_version' => '1.0 0' ) ),
			'failure_code empty'                 => array( array( 'failure_code' => '' ) ),
			'failure_code too long'              => array( array( 'failure_code' => 'a' . str_repeat( 'b', 64 ) ) ),
			'failure_code uppercase'             => array( array( 'failure_code' => 'Bad_Code' ) ),
			'failure_code digit start'           => array( array( 'failure_code' => '1code' ) ),
			'failure_code hyphen'                => array( array( 'failure_code' => 'bad-code' ) ),
			'relationship empty'                 => array( array( 'relationship' => '' ) ),
			'relationship unknown'               => array( array( 'relationship' => 'equal' ) ),
			'relationship uppercase'             => array( array( 'relationship' => 'NEWER' ) ),
		);

		foreach ( array(
			'candidate_header_version',
			'candidate_tag',
			'candidate_validation_code',
			'candidate_version',
			'failure_code',
			'installed_version',
			'last_check',
			'last_native_outcome',
			'offered_release_identity',
			'offered_version',
			'relationship',
		) as $key ) {
			$cases[ 'missing ' . $key ] = array( array(), $key );
			$cases[ 'bool ' . $key ]    = array( array( $key => false ) );
		}

		return $cases;
	}

	public function test_fails_closed_when_candidate_code_mapper_throws_or_returns_invalid_code(): void {
		$verified = self::outer_status(
			array(
				'candidate_header_version'  => '1.2.0',
				'candidate_tag'             => 'v1.2.0',
				'candidate_validation_code' => 'archive_identity_verified',
				'candidate_version'         => '1.2.0',
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'offered_release_identity'  => 'provider-release-42',
				'offered_version'           => '1.2.0',
				'relationship'              => 'newer',
			)
		);

		$throwing = RepositoryReleaseNativeTargetStatus::from_broker_status(
			$verified,
			static function (): string {
				throw new RuntimeException( 'mapper boom' );
			}
		);
		self::assertFalse( $throwing->active );
		self::assertSame( 'github_updater_status_unavailable', $throwing->failure_code );

		foreach ( array( '', 'INVALID', 'release_version_mismatch' ) as $bad_code ) {
			$status = RepositoryReleaseNativeTargetStatus::from_broker_status(
				$verified,
				static fn (): string => $bad_code
			);
			self::assertFalse( $status->active );
			self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
		}
	}

	/**
	 * @param array<int|string, mixed> $native_patch
	 * @return array{state:string,declaration_accepted:bool,hooks_registered:bool,code:string,native:array<int|string, mixed>}
	 */
	private static function outer_status( array $native_patch = array() ): array {
		return array(
			'state'                => 'active',
			'declaration_accepted' => true,
			'hooks_registered'     => true,
			'code'                 => 'target_active',
			'native'               => array_replace(
				array(
					'candidate_header_version'  => null,
					'candidate_tag'             => null,
					'candidate_validation_code' => null,
					'candidate_version'         => null,
					'failure_code'              => null,
					'installed_version'         => null,
					'last_check'                => null,
					'last_native_outcome'       => null,
					'offered_release_identity'  => null,
					'offered_version'           => null,
					'relationship'              => null,
				),
				$native_patch
			),
		);
	}
}
