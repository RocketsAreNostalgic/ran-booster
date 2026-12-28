<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentStorageFailure;

final class DeploymentAttemptTest extends TestCase {

	public function test_persisted_folder_name_uses_shared_case_and_length_contract(): void {
		foreach ( array( 'MixedCase', str_repeat( 'A', 191 ) ) as $slug ) {
			$row                 = $this->row();
			$row['package_slug'] = $slug;
			$row['request_json'] = ( new DeploymentRequest( 'group/package', null, false, 'main', $slug, null, DeploymentPolicy::MANUAL, 1 ) )->to_json();
			self::assertSame( $slug, DeploymentAttempt::from_database( $row )->safe_data()['package_slug'] );
		}
		foreach ( array( str_repeat( 'A', 192 ), array( 'example' ), '../unsafe', '-unsafe', 'Example' ) as $slug ) {
			$row                 = $this->row();
			$row['package_slug'] = $slug;
			try {
				DeploymentAttempt::from_database( $row );
				self::fail( 'Unsafe or mismatched persisted folder accepted.' );
			} catch ( DeploymentStorageFailure ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProviderExternal( CredentialShapedRefTest::class, 'token_shapes' )]
	public function test_persisted_provider_text_refuses_token_shapes( string $token ): void {
		DeploymentAttempt::from_database( $this->provider_text_row() );
		foreach ( array( 'provider_repository_id', 'requested_ref', 'resolved_ref', 'delivery_id' ) as $field ) {
			$row           = $this->provider_text_row();
			$row[ $field ] = $token;
			try {
				DeploymentAttempt::from_database( $row );
				self::fail( 'A token-shaped ' . $field . ' was hydrated.' );
			} catch ( DeploymentStorageFailure ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	public function test_a_token_shaped_package_folder_is_refused_on_readback(): void {
		$folder              = iterator_to_array( CredentialShapedRefTest::token_shapes() )['GitHub classic PAT'][0];
		$row                 = $this->row();
		$row['package_slug'] = $folder;
		$row['request_json'] = str_replace( '"package_slug":"example"', '"package_slug":"' . $folder . '"', (string) $row['request_json'] );
		$this->expectException( DeploymentStorageFailure::class );
		DeploymentAttempt::from_database( $row );
	}

	public function test_persisted_provider_text_keeps_legitimate_refs_and_identities(): void {
		$safe = DeploymentAttempt::from_database( $this->provider_text_row() )->safe_data();
		self::assertSame( 'dependabot/npm_and_yarn/lodash-4.17.21', $safe['requested_ref'] );
		self::assertSame( str_repeat( '0123456789abcdef', 2 ) . '01234567', $safe['resolved_ref'] );
	}

	public function test_persisted_outcome_identifier_remains_lowercase(): void {
		$row                 = $this->row();
		$row['outcome_code'] = 'DEPLOYED';
		$this->expectException( DeploymentStorageFailure::class );
		DeploymentAttempt::from_database( $row );
	}

	public function test_hydrates_the_exact_safe_projection_without_digest_or_request_json(): void {
		$attempt = DeploymentAttempt::from_database( record: $this->row() );

		self::assertSame( DeploymentState::QUEUED, $attempt->get_state() );
		self::assertSame( 'group/package', $attempt->get_request()->repository );
		self::assertArrayNotHasKey( 'delivery_digest', $attempt->safe_data() );
		self::assertArrayNotHasKey( 'request_json', $attempt->safe_data() );
		self::assertNull( $attempt->safe_data()['resolved_at'] );
		self::assertNull( $attempt->safe_data()['resolved_by'] );
	}

	public function test_rejects_terminal_state_without_matching_fixed_outcome(): void {
		$row                 = $this->row();
		$row['state']        = 'succeeded';
		$row['finished_at']  = '2026-07-19 00:01:00';
		$row['outcome_code'] = 'upgrader_failed';

		$this->expectException( DeploymentStorageFailure::class );
		DeploymentAttempt::from_database( $row );
	}

	public function test_resolved_needs_attention_remains_historical_without_blocking_admission(): void {
		$row                        = $this->row();
		$row['state']               = 'needs_attention';
		$row['mutation_started_at'] = '2026-07-19 00:00:30';
		$row['outcome_code']        = 'interrupted';
		$row['finished_at']         = '2026-07-19 00:01:00';
		$row['resolved_at']         = '2026-07-19 00:02:00';
		$row['resolved_by']         = 7;

		$attempt = DeploymentAttempt::from_database( $row );

		self::assertSame( '2026-07-19 00:02:00', $attempt->safe_data()['resolved_at'] );
		self::assertSame( 7, $attempt->safe_data()['resolved_by'] );
		self::assertFalse( $attempt->requires_operator_resolution() );
	}

	public function test_rejects_incomplete_operator_resolution_metadata(): void {
		$row                 = $this->row();
		$row['state']        = 'needs_attention';
		$row['outcome_code'] = 'interrupted';
		$row['finished_at']  = '2026-07-19 00:01:00';
		$row['resolved_at']  = '2026-07-19 00:02:00';

		$this->expectException( DeploymentStorageFailure::class );
		DeploymentAttempt::from_database( $row );
	}

	public function test_validates_delivery_digest_without_exposing_it(): void {
		$row                    = $this->row();
		$row['source']          = 'webhook';
		$row['delivery_id']     = 'delivery-1';
		$row['delivery_digest'] = str_repeat( 'b', 64 );
		self::assertSame( 'delivery-1', DeploymentAttempt::from_database( $row )->safe_data()['delivery_id'] );
		$attempt = DeploymentAttempt::from_database( $row );
		self::assertArrayNotHasKey( 'delivery_digest', $attempt->safe_data() );
		self::assertNotContains( $row['delivery_digest'], $attempt->safe_data() );
		self::assertNotContains( $row['delivery_digest'], $attempt->log_context() );
		foreach ( array( null, 'invalid-digest', str_repeat( 'b', 63 ) ) as $digest ) {
			$row['delivery_digest'] = $digest;
			try {
				DeploymentAttempt::from_database( $row );
				self::fail( 'Malformed or incomplete delivery identity was accepted.' );
			} catch ( DeploymentStorageFailure ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	public function test_non_branch_source_is_rejected_before_attempt_construction(): void {
		$row                   = $this->row();
		$row['package_source'] = 'release_asset';

		$this->expectException( DeploymentStorageFailure::class );
		DeploymentAttempt::from_database( $row );
	}

	public function test_install_cannot_carry_existing_adoption_authority(): void {
		$row                 = $this->row();
		$row['request_json'] = ( new DeploymentRequest( 'group/package', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, 'example/example.php', 'gh:R_123:11111111-1111-4111-8111-111111111111' ) )->to_json();

		$this->expectException( DeploymentStorageFailure::class );
		DeploymentAttempt::from_database( $row );
	}

	public function test_integer_fields_enforce_canonical_bounds_and_reject_overflow_without_warnings(): void {
		$resolved_row                        = $this->row();
		$resolved_row['state']               = 'needs_attention';
		$resolved_row['mutation_started_at'] = '2026-07-19 00:00:30';
		$resolved_row['outcome_code']        = 'interrupted';
		$resolved_row['finished_at']         = '2026-07-19 00:01:00';
		$resolved_row['resolved_at']         = '2026-07-19 00:02:00';
		$resolved_row['resolved_by']         = '1';
		$warnings                            = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert overflowing attempt integers emit zero PHP runtime warnings even without --fail-on-warning.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = $severity . ':' . $message;
				return true;
			}
		);
		try {
			foreach ( array(
				array( '1', '0', '1', 1, 0, 1 ),
				array( (string) PHP_INT_MAX, (string) PHP_INT_MAX, (string) PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX ),
				array( PHP_INT_MAX, 0, PHP_INT_MAX, PHP_INT_MAX, 0, PHP_INT_MAX ),
			) as list( $id, $revision, $resolved_by, $expected_id, $expected_revision, $expected_resolved_by ) ) {
				$row                            = $resolved_row;
				$row['id']                      = $id;
				$row['package_source_revision'] = $revision;
				$row['resolved_by']             = $resolved_by;
				$safe                           = DeploymentAttempt::from_database( $row )->safe_data();

				self::assertSame( $expected_id, $safe['id'] );
				self::assertSame( $expected_revision, $safe['package_source_revision'] );
				self::assertSame( $expected_resolved_by, $safe['resolved_by'] );
			}

			$common_invalid = array( ' 5 ', '+5', '-0', '-1', true, '01', '00', '9223372036854775808', '9999999999999999999' );
			foreach ( array(
				'id'                      => array_merge( array( 0, '0' ), $common_invalid ),
				'resolved_by'             => array_merge( array( 0, '0' ), $common_invalid ),
				'package_source_revision' => $common_invalid,
			) as $field => $invalid_values ) {
				foreach ( $invalid_values as $invalid ) {
					$row           = $resolved_row;
					$row[ $field ] = $invalid;
					try {
						DeploymentAttempt::from_database( $row );
						self::fail( sprintf( 'Invalid %s (%s) was accepted.', $field, get_debug_type( $invalid ) ) );
					} catch ( DeploymentStorageFailure ) {
						self::addToAssertionCount( 1 );
					}
				}
			}
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
	}

	/** @return array<string, mixed> A webhook row carrying every stored provider text field with a legitimate value. */
	private function provider_text_row(): array {
		return array(
			'source'                 => 'webhook',
			'provider_repository_id' => '{a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d}',
			'requested_ref'          => 'dependabot/npm_and_yarn/lodash-4.17.21',
			'resolved_ref'           => str_repeat( '0123456789abcdef', 2 ) . '01234567',
			'delivery_id'            => '72d3162e-cc78-11e3-81ab-4c9367dc0958',
			'delivery_digest'        => str_repeat( 'b', 64 ),
		) + $this->row();
	}

	/** @return array<string, mixed> */
	private function row(): array {
		$request = new DeploymentRequest( 'group/package', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1 );

		return array(
			'id'                      => 1,
			'correlation_id'          => str_repeat( 'a', 32 ),
			'source'                  => 'manual',
			'operation'               => 'install',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_123',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'queued',
			'mutation_started_at'     => null,
			'outcome_code'            => null,
			'request_json'            => $request->to_json(),
			'created_at'              => '2026-07-19 00:00:00',
			'finished_at'             => null,
			'resolved_at'             => null,
			'resolved_by'             => null,
		);
	}
}
