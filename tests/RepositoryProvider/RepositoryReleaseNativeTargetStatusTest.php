<?php
/**
 * Unit tests for RepositoryReleaseNativeTargetStatus broker status projection.
 *
 * @package RAN\Booster
 */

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
	private const NATIVE_DEFAULTS = array(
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
	);

	public function test_projects_valid_active_statuses_with_and_without_candidate_mapper(): void {
		$mapper = self::candidate_mapper();
		$base   = array(
			'installed_version' => '1.0.0',
			'last_check'        => 1_700_000_000,
			'relationship'      => 'newer',
		);

		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( self::outer_status() )
		);

		$advisory = self::outer_status(
			$base + array(
				'candidate_tag'            => 'v1.2.0',
				'candidate_version'        => '1.2.0',
				'offered_release_identity' => 'release:42',
				'offered_version'          => '1.2.0',
			)
		);
		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $advisory, $mapper ),
			offered_version: '1.2.0',
			version_relationship: 'newer',
			last_check: 1_700_000_000
		);

		$verified = self::verified_status();
		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $verified ),
			offered_version: '1.2.0',
			version_relationship: 'newer',
			last_check: 1_700_000_000
		);
		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $verified, $mapper ),
			offered_version: '1.2.0',
			version_relationship: 'newer',
			last_check: 1_700_000_000,
			candidate_code: 'release_identity_verified',
			candidate_release_tag: 'v1.2.0',
			candidate_release_version: '1.2.0',
			candidate_package_header_version: '1.2.0',
			candidate_provider_release_id: 'provider-release-42'
		);

		$verified_without_offer = self::verified_status(
			array(
				'offered_release_identity' => null,
				'offered_version'          => null,
			)
		);
		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $verified_without_offer ),
			version_relationship: 'newer',
			last_check: 1_700_000_000
		);
		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $verified_without_offer, $mapper ),
			version_relationship: 'newer',
			last_check: 1_700_000_000,
			candidate_code: 'release_identity_verified',
			candidate_release_tag: 'v1.2.0',
			candidate_release_version: '1.2.0',
			candidate_package_header_version: '1.2.0'
		);

		$rejected = self::verified_status(
			array(
				'candidate_header_version'  => '1.1.0',
				'candidate_validation_code' => 'archive_version_mismatch',
				'offered_release_identity'  => null,
				'offered_version'           => null,
			)
		);
		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $rejected, $mapper ),
			version_relationship: 'newer',
			last_check: 1_700_000_000,
			candidate_code: 'release_version_mismatch',
			candidate_release_tag: 'v1.2.0',
			candidate_release_version: '1.2.0',
			candidate_package_header_version: '1.1.0'
		);

		$consumed = self::outer_status(
			$base + array(
				'candidate_tag'     => 'v1.2.0',
				'candidate_version' => '1.2.0',
				'failure_code'      => 'download_digest_mismatch',
			)
		);
		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $consumed ),
			version_relationship: 'newer',
			last_check: 1_700_000_000,
			failure_code: 'download_digest_mismatch'
		);

		$offer_without_candidate = self::outer_status(
			$base + array(
				'offered_release_identity' => 'release:42',
				'offered_version'          => '1.1.0',
			)
		);
		foreach ( array( null, $mapper ) as $candidate_mapper ) {
			self::assert_active_projection(
				RepositoryReleaseNativeTargetStatus::from_broker_status( $offer_without_candidate, $candidate_mapper ),
				offered_version: '1.1.0',
				version_relationship: 'newer',
				last_check: 1_700_000_000
			);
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
		$outer = self::outer_status(
			array(
				'candidate_validation_code' => $validation_code,
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
			)
		);

		foreach ( array( null, self::candidate_mapper() ) as $candidate_mapper ) {
			self::assert_active_projection(
				RepositoryReleaseNativeTargetStatus::from_broker_status( $outer, $candidate_mapper ),
				last_check: 1_700_000_000
			);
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
		$outer = self::outer_status(
			array(
				'candidate_tag'             => 'v1.0.0',
				'candidate_validation_code' => $validation_code,
				'candidate_version'         => '1.0.0',
				'installed_version'         => '1.0.0',
				'last_check'                => 1_700_000_000,
				'relationship'              => $relationship,
			)
		);

		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $outer ),
			version_relationship: $relationship,
			last_check: 1_700_000_000
		);
		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $outer, self::candidate_mapper() ),
			version_relationship: $relationship,
			last_check: 1_700_000_000,
			candidate_code: $expected_mapped_code,
			candidate_release_tag: 'v1.0.0',
			candidate_release_version: '1.0.0'
		);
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

		self::assert_active_projection(
			RepositoryReleaseNativeTargetStatus::from_broker_status( $reordered, self::candidate_mapper() ),
			offered_version: $max_version,
			version_relationship: 'newer',
			last_check: 1,
			failure_code: $max_code,
			candidate_code: 'release_identity_verified',
			candidate_release_tag: $max_tag,
			candidate_release_version: $max_version,
			candidate_package_header_version: $max_version,
			candidate_provider_release_id: $max_id
		);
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
			self::assert_unavailable(
				RepositoryReleaseNativeTargetStatus::from_broker_status(
					self::outer_status( array( 'last_native_outcome' => $invalid_outcome ) )
				)
			);
		}

		$legacy_ten_keys = self::outer_status();
		unset( $legacy_ten_keys['native']['last_native_outcome'] );
		self::assert_unavailable( RepositoryReleaseNativeTargetStatus::from_broker_status( $legacy_ten_keys ) );
	}

	public function test_projects_non_active_and_malformed_outer_envelopes(): void {
		foreach ( array(
			self::envelope( 'new', false, false, 'target_new' ),
			self::envelope( 'queued', true, false, 'target_queued' ),
			self::envelope( 'deferred', true, false, 'target_deferred' ),
			self::envelope( 'active', true, false, 'target_active' ),
		) as $non_active ) {
			$status = RepositoryReleaseNativeTargetStatus::from_broker_status( $non_active );
			self::assertFalse( $status->active );
			self::assertSame( '', $status->failure_code );
		}

		$inactive = RepositoryReleaseNativeTargetStatus::from_broker_status(
			self::envelope( 'inactive', false, false, 'runtime_environment_invalid' )
		);
		self::assertFalse( $inactive->active );
		self::assertSame( 'github_updater_runtime_environment_invalid', $inactive->failure_code );

		$truncated = RepositoryReleaseNativeTargetStatus::from_broker_status(
			self::envelope( 'inactive', false, false, str_repeat( 'a', 64 ) )
		);
		self::assertFalse( $truncated->active );
		self::assertSame( 'github_updater_' . str_repeat( 'a', 48 ), $truncated->failure_code );
		self::assertSame( 63, strlen( $truncated->failure_code ) );

		foreach ( array(
			self::envelope( 'inactive', false, false, 'INVALID CODE' ),
			null,
			false,
			'active',
			42,
			new stdClass(),
			array(),
			array( 'state' => 'active' ),
			self::envelope( 'active', true, true, 'target_active' ) + array( 'extra' => true ),
			array(
				'state'                => 'active',
				'declaration_accepted' => true,
				'hooks_registered'     => true,
				'code'                 => 'target_active',
				0                      => null,
			),
		) as $malformed ) {
			self::assert_unavailable( RepositoryReleaseNativeTargetStatus::from_broker_status( $malformed ) );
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

		self::assert_unavailable( RepositoryReleaseNativeTargetStatus::from_broker_status( $outer ) );
	}

	/** @return array<string, array{0: array<int|string, mixed>, 1?: ?string, 2?: mixed}> */
	public static function invalid_native_payloads(): array {
		$candidate = array(
			'candidate_tag'     => 'v1.2.0',
			'candidate_version' => '1.2.0',
		);
		$advisory  = $candidate + array(
			'offered_release_identity' => 'release:42',
			'offered_version'          => '1.2.0',
			'relationship'             => 'newer',
		);

		$cases = array(
			'non-array native null'             => array( array(), null, null ),
			'non-array native string'           => array( array(), null, 'native' ),
			'extra native key'                  => array( array( 'unexpected' => null ) ),
			'numeric key replacing native key'  => array( array( 0 => null ), 'last_check' ),
			'offered version without identity'  => array( array_diff_key( $advisory, array( 'offered_release_identity' => true ) ) ),
			'offered identity without version'  => array( array( 'offered_release_identity' => 'release:42' ) ),
			'candidate tag without version'     => array( array( 'candidate_tag' => 'v1.2.0' ) ),
			'candidate version without tag'     => array( array( 'candidate_version' => '1.2.0' ) ),
			'verified code without candidate'   => array( array( 'candidate_validation_code' => 'archive_identity_verified' ) ),
			'tagless rejection code with offer' => array(
				array(
					'candidate_validation_code' => 'release_list_failed',
					'offered_release_identity'  => 'release:42',
					'offered_version'           => '1.2.0',
					'relationship'              => 'newer',
				),
			),
			'header version without candidate'  => array( array( 'candidate_header_version' => '1.2.0' ) ),
			'advisory with header version'      => array( $advisory + array( 'candidate_header_version' => '1.2.0' ) ),
			'advisory with non-newer relation'  => array( array_replace( $advisory, array( 'relationship' => 'older' ) ) ),
			'advisory with mismatched offer'    => array( array_replace( $advisory, array( 'offered_version' => '1.3.0' ) ) ),
			'consumed offer missing installed'  => array(
				$candidate + array(
					'last_check'   => 1_700_000_000,
					'relationship' => 'newer',
				),
			),
			'consumed offer missing last_check' => array(
				$candidate + array(
					'installed_version' => '1.0.0',
					'relationship'      => 'newer',
				),
			),
			'verified missing header version'   => array( $candidate + array( 'candidate_validation_code' => 'archive_identity_verified' ) ),
			'rejected candidate with offer'     => array( $advisory + array( 'candidate_validation_code' => 'archive_version_mismatch' ) ),
			'last_check zero'                   => array( array( 'last_check' => 0 ) ),
			'last_check negative'               => array( array( 'last_check' => -5 ) ),
			'last_check float'                  => array( array( 'last_check' => 1.5 ) ),
			'last_check string'                 => array( array( 'last_check' => '1700000000' ) ),
			'last_check bool'                   => array( array( 'last_check' => true ) ),
			'candidate_tag empty'               => array( array( 'candidate_tag' => '' ) ),
			'candidate_tag too long'            => array( array( 'candidate_tag' => str_repeat( 't', 101 ) ) ),
			'candidate_tag control char'        => array( array( 'candidate_tag' => "v1.0.0\n" ) ),
			'installed_version empty'           => array( array( 'installed_version' => '' ) ),
			'installed_version too long'        => array( array( 'installed_version' => str_repeat( '1', 65 ) ) ),
			'installed_version bad start'       => array( array( 'installed_version' => '-1.0.0' ) ),
			'installed_version whitespace'      => array( array( 'installed_version' => '1.0 0' ) ),
			'failure_code empty'                => array( array( 'failure_code' => '' ) ),
			'failure_code too long'             => array( array( 'failure_code' => 'a' . str_repeat( 'b', 64 ) ) ),
			'failure_code uppercase'            => array( array( 'failure_code' => 'Bad_Code' ) ),
			'failure_code digit start'          => array( array( 'failure_code' => '1code' ) ),
			'failure_code hyphen'               => array( array( 'failure_code' => 'bad-code' ) ),
			'relationship empty'                => array( array( 'relationship' => '' ) ),
			'relationship unknown'              => array( array( 'relationship' => 'equal' ) ),
			'relationship uppercase'            => array( array( 'relationship' => 'NEWER' ) ),
		);

		foreach ( array(
			'empty'     => '',
			'too long'  => str_repeat( 'i', 192 ),
			'null byte' => "id\x00x",
		) as $label => $invalid_id ) {
			$cases[ 'offered_release_identity ' . $label ] = array(
				array(
					'offered_release_identity' => $invalid_id,
					'offered_version'          => '1.0.0',
				),
			);
		}

		foreach ( array_keys( self::NATIVE_DEFAULTS ) as $key ) {
			$cases[ 'missing ' . $key ] = array( array(), $key );
			$cases[ 'bool ' . $key ]    = array( array( $key => false ) );
		}

		return $cases;
	}

	public function test_fails_closed_when_candidate_code_mapper_throws_or_returns_invalid_code(): void {
		$verified = self::verified_status();

		self::assert_unavailable(
			RepositoryReleaseNativeTargetStatus::from_broker_status(
				$verified,
				static function (): string {
					throw new RuntimeException( 'mapper boom' );
				}
			)
		);

		foreach ( array( '', 'INVALID', 'release_version_mismatch' ) as $bad_code ) {
			self::assert_unavailable(
				RepositoryReleaseNativeTargetStatus::from_broker_status(
					$verified,
					static fn (): string => $bad_code
				)
			);
		}
	}

	private static function assert_unavailable( RepositoryReleaseNativeTargetStatus $status ): void {
		self::assertFalse( $status->active );
		self::assertSame( 'github_updater_status_unavailable', $status->failure_code );
	}

	private static function assert_active_projection(
		RepositoryReleaseNativeTargetStatus $status,
		string $offered_version = '',
		string $version_relationship = '',
		?int $last_check = null,
		string $failure_code = '',
		string $candidate_code = '',
		string $candidate_release_tag = '',
		string $candidate_release_version = '',
		string $candidate_package_header_version = '',
		string $candidate_provider_release_id = ''
	): void {
		self::assertTrue( $status->active );
		self::assertSame( $offered_version, $status->offered_version );
		self::assertSame( $version_relationship, $status->version_relationship );
		self::assertSame( $last_check, $status->last_check );
		self::assertSame( $failure_code, $status->failure_code );
		self::assertSame( $candidate_code, $status->candidate_code );
		self::assertSame( $candidate_release_tag, $status->candidate_release_tag );
		self::assertSame( $candidate_release_version, $status->candidate_release_version );
		self::assertSame( $candidate_package_header_version, $status->candidate_package_header_version );
		self::assertSame( $candidate_provider_release_id, $status->candidate_provider_release_id );
	}

	/** @return callable(string):string */
	private static function candidate_mapper(): callable {
		return static fn ( string $code ): string => match ( $code ) {
			'archive_identity_verified' => 'release_identity_verified',
			'archive_version_mismatch'  => 'release_version_mismatch',
			'digest_missing'            => 'digest_missing',
			default                     => 'github_updater_release_incompatible',
		};
	}

	/** @return array{state:string,declaration_accepted:bool,hooks_registered:bool,code:string,native:mixed} */
	private static function envelope( string $state, bool $declaration_accepted, bool $hooks_registered, string $code, mixed $native = null ): array {
		return array(
			'state'                => $state,
			'declaration_accepted' => $declaration_accepted,
			'hooks_registered'     => $hooks_registered,
			'code'                 => $code,
			'native'               => $native,
		);
	}

	/**
	 * @param array<int|string, mixed> $overrides
	 * @return array{state:string,declaration_accepted:bool,hooks_registered:bool,code:string,native:array<int|string, mixed>}
	 */
	private static function verified_status( array $overrides = array() ): array {
		return self::outer_status(
			array_replace(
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
				),
				$overrides
			)
		);
	}

	/**
	 * @param array<int|string, mixed> $native_patch
	 * @return array{state:string,declaration_accepted:bool,hooks_registered:bool,code:string,native:array<int|string, mixed>}
	 */
	private static function outer_status( array $native_patch = array() ): array {
		return self::envelope( 'active', true, true, 'target_active', array_replace( self::NATIVE_DEFAULTS, $native_patch ) );
	}
}
