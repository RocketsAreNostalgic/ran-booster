<?php

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\CredentialShapedRef;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;

final class DeploymentRequestTest extends TestCase {

	public function test_installed_folder_name_accepts_case_and_191_byte_limit(): void {
		foreach ( array( 'MixedCase', str_repeat( 'A', 100 ), str_repeat( 'A', 101 ), str_repeat( 'A', 191 ) ) as $slug ) {
			$request = new DeploymentRequest( 'owner/example', null, false, 'main', $slug, null, DeploymentPolicy::MANUAL, 1 );
			self::assertSame( $slug, $request->package_slug );
		}
		$this->expectException( InvalidArgumentException::class );
		new DeploymentRequest( 'owner/example', null, false, 'main', str_repeat( 'A', 192 ), null, DeploymentPolicy::MANUAL, 1 );
	}

	public function test_explicit_initial_identity_remains_bounded_at_191_bytes(): void {
		$identifier = 'example/' . str_repeat( 'a', 179 ) . '.php';
		self::assertSame( 191, strlen( $identifier ) );
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, expected_identifier: $identifier );
		self::assertSame( $identifier, $request->expected_identifier );
		$this->expectException( InvalidArgumentException::class );
		new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, expected_identifier: 'example/' . str_repeat( 'a', 180 ) . '.php' );
	}

	public function test_initial_identity_round_trip_preserves_historical_selection(): void {
		$request  = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::DISABLED, 1, selected_commit: str_repeat( 'a', 40 ), expected_identifier: 'example/Main.php' );
		$restored = DeploymentRequest::from_json( $request->to_json() );
		self::assertSame( 'example/Main.php', $restored->expected_identifier );
		self::assertSame( str_repeat( 'a', 40 ), $restored->selected_commit );
		self::assertNull( $restored->installed_identifier );
		self::assertNull( $restored->adoption_token );
	}

	public function test_row_stored_before_1253_drops_the_retired_selection_generation(): void {
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, installed_identifier: 'example/example.php', adoption_token: 'gh:42:11111111-1111-4111-8111-111111111111', selected_commit: str_repeat( 'a', 40 ) );
		$stored  = str_replace( ',"selected_commit":', ',"provider_selection_generation":7,"selected_commit":', $request->to_json() );
		self::assertStringContainsString( '"provider_selection_generation":7', $stored );

		$restored = DeploymentRequest::from_json( $stored );

		self::assertSame( $request->to_json(), $restored->to_json() );
		self::assertArrayNotHasKey( 'provider_selection_generation', $restored->to_array() );

		foreach ( array( '-1', '"7"', 'null', '7.0', '7 ' ) as $malformed ) {
			try {
				DeploymentRequest::from_json( str_replace( '"provider_selection_generation":7', '"provider_selection_generation":' . $malformed, $stored ) );
				self::fail( 'A malformed retired selection generation decoded.' );
			} catch ( InvalidArgumentException $failure ) {
				self::assertSame( 'The stored deployment request is invalid.', $failure->getMessage() );
			}
		}
	}

	public function test_initial_identity_rejects_noncanonical_or_wrong_slug(): void {
		foreach ( array( '', 'other/main.php', 'example/../main.php', 'example/nested/main.php', 'example/main.PHP', ' example/main.php', 'example/main.php ', 'example/main.php/evil', 'example/\\main.php' ) as $identifier ) {
			try {
				new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, expected_identifier: $identifier );
				self::fail( 'Unsafe initial identity must refuse.' );
			} catch ( InvalidArgumentException $failure ) {
				self::assertSame( 'The expected initial package identity is invalid.', $failure->getMessage() );
			}
		}
	}

	public function test_initial_identity_cannot_replace_existing_adoption_snapshot(): void {
		$this->expectException( InvalidArgumentException::class );
		new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, installed_identifier: 'example/main.php', adoption_token: 'gh:42:11111111-1111-4111-8111-111111111111', expected_identifier: 'example/main.php' );
	}

	public function test_connect_identifier_accepts_supported_mixed_case_valid_punctuation_and_255_byte_targets(): void {
		$long_plugin = 'example/' . str_repeat( 'a', 243 ) . '.php';
		self::assertSame( 255, strlen( $long_plugin ) );

		foreach ( array(
			array( 'MixedCase', 'MixedCase/Main.php' ),
			array( 'MixedTheme', 'MixedTheme' ),
			array( 'my-plugin', 'my-plugin/v1.0_main-file.php' ),
			array( 'example', $long_plugin ),
		) as list( $slug, $identifier ) ) {
			$request  = new DeploymentRequest( 'owner/example', null, false, 'main', $slug, null, DeploymentPolicy::MANUAL, 1, connect_identifier: $identifier );
			$restored = DeploymentRequest::from_json( $request->to_json() );
			self::assertSame( $identifier, $restored->connect_identifier );
			self::assertSame( $request->to_json(), $restored->to_json() );
			self::assertNull( $restored->expected_identifier );
		}

		foreach ( array(
			array( 'example', 'example/' . str_repeat( 'a', 244 ) . '.php' ),
			array( 'my-plugin', 'my-plugin/a&b.php' ),
			array( 'my-plugin', 'my-plugin/m%20ain.php' ),
			array( 'my-plugin', 'my-plugin/_bootstrap.php' ),
			array( 'example', 'other/main.php' ),
			array( 'MixedCase', 'mixedcase/main.php' ),
			array( 'example', 'example/nested/main.php' ),
			array( 'example', 'example/main.txt' ),
			array( 'example', '' ),
		) as list( $slug, $invalid ) ) {
			try {
				new DeploymentRequest( 'owner/example', null, false, 'main', $slug, null, DeploymentPolicy::MANUAL, 1, connect_identifier: $invalid );
				self::fail( 'Unsupported connect identifier must refuse: ' . $invalid );
			} catch ( InvalidArgumentException $failure ) {
				self::assertSame( 'The connect package identity is invalid.', $failure->getMessage() );
			}
		}

		$this->expectException( InvalidArgumentException::class );
		new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, expected_identifier: 'example/main.php', connect_identifier: 'example/main.php' );
	}

	public function test_stored_pre_upgrade_connect_records_decode_while_new_construction_refuses(): void {
		$template = ( new DeploymentRequest( 'owner/example', null, false, 'main', 'my-plugin', null, DeploymentPolicy::MANUAL, 1, connect_identifier: 'my-plugin/my-plugin.php' ) )->to_json();

		foreach ( array( 'my-plugin/a&b.php', 'my-plugin/m%20ain.php', 'my-plugin/_bootstrap.php' ) as $legacy_identifier ) {
			$stored_json = str_replace( '"connect_identifier":"my-plugin/my-plugin.php"', '"connect_identifier":"' . $legacy_identifier . '"', $template );
			$restored    = DeploymentRequest::from_json( $stored_json );
			self::assertSame( $legacy_identifier, $restored->connect_identifier );
			self::assertSame( $stored_json, $restored->to_json() );

			$base_row = array(
				'id'                      => 1,
				'correlation_id'          => str_repeat( 'a', 32 ),
				'source'                  => 'manual',
				'operation'               => 'install',
				'package_type'            => 'plugin',
				'package_slug'            => 'my-plugin',
				'package_source'          => 'branch',
				'package_source_revision' => 0,
				'provider'                => 'gh',
				'provider_repository_id'  => 'R_123',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'mutation_started_at'     => null,
				'request_json'            => $stored_json,
				'created_at'              => '2026-07-19 00:00:00',
				'resolved_at'             => null,
				'resolved_by'             => null,
			);

			$running = DeploymentAttempt::from_database(
				$base_row + array(
					'state'        => 'running',
					'outcome_code' => null,
					'finished_at'  => null,
				)
			);
			self::assertSame( DeploymentState::RUNNING, $running->get_state() );
			self::assertSame( $legacy_identifier, $running->get_request()->connect_identifier );

			$stopped = DeploymentAttempt::from_database(
				$base_row + array(
					'state'        => 'failed',
					'outcome_code' => 'worker_stopped',
					'finished_at'  => '2026-07-19 00:01:00',
				)
			);
			self::assertSame( DeploymentState::FAILED, $stopped->get_state() );
			self::assertSame( 'worker_stopped', $stopped->get_outcome()?->get_code() );
			self::assertSame( $legacy_identifier, $stopped->get_request()->connect_identifier );

			try {
				new DeploymentRequest( 'owner/example', null, false, 'main', 'my-plugin', null, DeploymentPolicy::MANUAL, 1, connect_identifier: $legacy_identifier );
				self::fail( 'New connect construction must still refuse pre-upgrade identifier: ' . $legacy_identifier );
			} catch ( InvalidArgumentException $failure ) {
				self::assertSame( 'The connect package identity is invalid.', $failure->getMessage() );
			}
		}

		foreach ( array( 'my-plugin/a<b.php', 'other/a&b.php', 'my-plugin/a&b.txt', 'my-plugin/nested/a&b.php', 'my-plugin/' . str_repeat( 'a', 242 ) . '.php' ) as $malformed ) {
			$bad_json = str_replace( '"connect_identifier":"my-plugin/my-plugin.php"', '"connect_identifier":"' . $malformed . '"', $template );
			try {
				DeploymentRequest::from_json( $bad_json );
				self::fail( 'Malformed stored connect identifier must remain refused: ' . $malformed );
			} catch ( InvalidArgumentException $failure ) {
				self::assertSame( 'The connect package identity is invalid.', $failure->getMessage() );
			}
		}

		// A failed stored readback must never leave legacy readback enabled for new requests.
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'The connect package identity is invalid.' );
		new DeploymentRequest( 'owner/example', null, false, 'main', 'my-plugin', null, DeploymentPolicy::MANUAL, 1, connect_identifier: 'my-plugin/a&b.php' );
	}

	public function test_canonical_request_round_trips_with_only_the_nine_allowed_keys(): void {
		$request = $this->request();

		self::assertSame(
			array( 'repository', 'credential_id', 'private', 'configured_branch', 'package_slug', 'subdirectory', 'deployment_policy', 'initiating_user_id', 'maximum_artifact_bytes' ),
			array_keys( $request->to_array() )
		);
		self::assertSame( $request->to_json(), DeploymentRequest::from_json( json: $request->to_json() )->to_json() );
		self::assertSame(
			'{"repository":"group/subgroup/package","credential_id":"profile_1","private":true,"configured_branch":"main","package_slug":"example-package","subdirectory":"wordpress/plugin","deployment_policy":"automatic","initiating_user_id":7,"maximum_artifact_bytes":52428800}',
			$request->to_json()
		);
		self::assertLessThanOrEqual( 4096, strlen( $request->to_json() ) );
	}

	public function test_pre_release_eight_key_request_shape_is_rejected(): void {
		$data = $this->request()->to_array();
		unset( $data['maximum_artifact_bytes'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The unit test exercises the runtime JSON boundary.
		$json = json_encode( $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );

		$this->expectException( InvalidArgumentException::class );
		DeploymentRequest::from_json( $json );
	}

	public function test_non_canonical_or_extended_json_is_rejected(): void {
		$data          = $this->request()->to_array();
		$data['token'] = 'must-never-be-stored';

		$this->expectException( InvalidArgumentException::class );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The unit test exercises the runtime JSON boundary.
		DeploymentRequest::from_json( json_encode( $data, JSON_THROW_ON_ERROR ) );
	}

	#[DataProvider( 'unsafe_request_provider' )]
	public function test_unsafe_control_path_and_secret_material_is_rejected( callable $factory ): void {
		$this->expectException( InvalidArgumentException::class );
		$factory();
	}

	/** @return iterable<string, array{callable(): DeploymentRequest}> */
	public static function unsafe_request_provider(): iterable {
		yield 'control' => array( static fn (): DeploymentRequest => self::make( repository: "group/repo\nAuthorization: bearer" ) );
		yield 'url credential' => array( static fn (): DeploymentRequest => self::make( repository: 'https://user:pass@example.test/repo' ) );
		yield 'traversal' => array( static fn (): DeploymentRequest => self::make( subdirectory: 'package/../secret' ) );
		yield 'encoded traversal' => array( static fn (): DeploymentRequest => self::make( subdirectory: 'package/%252e%252e/secret' ) );
		yield 'absolute path' => array( static fn (): DeploymentRequest => self::make( subdirectory: '/tmp/package' ) );
		yield 'encoded drive prefix' => array( static fn (): DeploymentRequest => self::make( subdirectory: 'C%3A/packages/example' ) );
		yield 'decode depth exceeded' => array( static fn (): DeploymentRequest => self::make( subdirectory: 'packages/%' . str_repeat( '25', 8 ) . '41' ) );
		yield 'blank subdirectory' => array( static fn (): DeploymentRequest => self::make( subdirectory: '   ' ) );
		yield 'secret assignment' => array( static fn (): DeploymentRequest => self::make( configured_branch: 'token=abcdef' ) );
		yield 'oversized' => array( static fn (): DeploymentRequest => self::make( repository: str_repeat( 'a', 513 ) ) );
	}

	/** @return iterable<string, array{string}> */
	public static function credential_shaped_refs(): iterable {
		foreach ( array( 'token=ref-canary-840', 'feature/BEARER:ref-canary-840', 'authorization=ref-canary-840', 'secret:ref-canary-840', 'password=ref-canary-840', 'signature:ref-canary-840', 'https://ref-canary-840@example.test/repo', 'ssh://ref-canary-840@example.test/repo' ) as $ref ) {
			yield $ref => array( $ref );
		}
		yield from CredentialShapedRefTest::token_shapes();
	}

	#[DataProvider( 'credential_shaped_refs' )]
	public function test_only_credential_shaped_refs_have_a_fixed_typed_refusal( string $ref ): void {
		foreach ( array( false, true ) as $stored ) {
			try {
				if ( $stored ) {
					DeploymentRequest::from_json( str_replace( '"configured_branch":"main"', '"configured_branch":"' . $ref . '"', $this->request()->to_json() ) );
				} else {
					self::make( configured_branch: $ref );
				}
				self::fail( 'Credential-shaped refs must remain refused.' );
			} catch ( CredentialShapedRef $failure ) {
				self::assertSame( 'The configured ref resembles a credential.', $failure->getMessage() );
				self::assertNull( $failure->getPrevious() );
				self::assertStringNotContainsString( 'ref-canary-840', $failure->getMessage() );
			}
		}
	}

	#[DataProvider( 'package_identity_tokens' )]
	public function test_token_shaped_package_identities_are_refused_when_built_and_when_read_back( string $token ): void {
		$folder  = new DeploymentRequest( 'group/package', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1 );
		$initial = new DeploymentRequest( 'group/package', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, expected_identifier: 'example/example.php' );
		foreach ( array(
			static fn (): DeploymentRequest => new DeploymentRequest( 'group/package', null, false, 'main', $token, null, DeploymentPolicy::MANUAL, 1 ),
			static fn (): DeploymentRequest => new DeploymentRequest( 'group/package', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, expected_identifier: 'example/' . $token . '.php' ),
			static fn (): DeploymentRequest => DeploymentRequest::from_json( str_replace( '"package_slug":"example"', '"package_slug":"' . $token . '"', $folder->to_json() ) ),
			static fn (): DeploymentRequest => DeploymentRequest::from_json( str_replace( 'example/example.php', 'example/' . $token . '.php', $initial->to_json() ) ),
		) as $factory ) {
			try {
				$factory();
				self::fail( 'A token-shaped package identity was accepted.' );
			} catch ( InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	/** @return iterable<string, array{string}> Token shapes that are otherwise valid folder and file names. */
	public static function package_identity_tokens(): iterable {
		$tail = str_repeat( 'aB3dE5fG', 4 );
		yield 'GitHub PAT' => array( 'ghp_' . $tail );
		yield 'Bitbucket app password' => array( 'ATBB' . $tail );
		yield 'bare high-entropy token' => array( 'Zq7' . $tail );
	}

	public function test_word_like_package_identities_pass_when_built_and_when_read_back(): void {
		foreach ( array( 'npm_updateconfiguration', 'ReleaseCandidateBuild202612040001' ) as $name ) {
			$request = new DeploymentRequest( 'group/package', null, false, 'task/npm_updateconfiguration', 'example', null, DeploymentPolicy::MANUAL, 1, expected_identifier: 'example/' . $name . '.php' );
			self::assertSame( $request->to_json(), DeploymentRequest::from_json( $request->to_json() )->to_json() );
			self::assertSame( $name, ( new DeploymentRequest( 'group/package', null, false, 'main', $name, null, DeploymentPolicy::MANUAL, 1 ) )->package_slug );
		}
	}

	public function test_other_unsafe_fields_and_malformed_refs_keep_generic_validation(): void {
		foreach ( array(
			static fn (): DeploymentRequest => self::make( repository: 'token=ref-canary-840' ),
			static fn (): DeploymentRequest => self::make( subdirectory: 'secret=ref-canary-840' ),
			static fn (): DeploymentRequest => self::make( configured_branch: '' ),
			static fn (): DeploymentRequest => self::make( configured_branch: str_repeat( 'a', 256 ) ),
			static fn (): DeploymentRequest => self::make( configured_branch: "main\n" ),
			static fn (): DeploymentRequest => self::make( configured_branch: "\xff" ),
		) as $factory ) {
			try {
				$factory();
				self::fail( 'Unsafe fields must remain refused.' );
			} catch ( InvalidArgumentException $failure ) {
				self::assertSame( InvalidArgumentException::class, $failure::class );
				self::assertSame( 'A deployment request field is unsafe.', $failure->getMessage() );
			}
		}
	}

	public function test_ordinary_refs_retain_the_exact_name_and_canonical_storage(): void {
		foreach ( array( 'main', 'release/v2.0', 'feature/token-cleanup', 'secret-fix', 'feature/é' ) as $ref ) {
			$request = self::make( configured_branch: $ref );
			self::assertSame( $ref, DeploymentRequest::from_json( $request->to_json() )->configured_branch );
		}
	}

	public function test_shared_decode_boundary_remains_durable(): void {
		$subdirectory = 'packages/%' . str_repeat( '25', 7 ) . '41';
		$request      = self::make( subdirectory: $subdirectory );

		self::assertSame( $subdirectory, $request->subdirectory );
		self::assertSame( $request->to_json(), DeploymentRequest::from_json( $request->to_json() )->to_json() );
	}

	public function test_bound_request_preserves_exact_lifetime_and_installed_identifier(): void {
		$token    = 'gh:opaque%3A%2Fid:11111111-1111-4111-8111-111111111111';
		$request  = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, 'example/main.php', $token );
		$restored = DeploymentRequest::from_json( $request->to_json() );
		self::assertSame( $token, $restored->adoption_token );
		self::assertSame( 'example/main.php', $restored->installed_identifier );
		self::assertNull( DeploymentRequest::from_json( $this->request()->to_json() )->adoption_token );
	}

	public function test_bound_empty_installed_identifier_is_rejected_at_construction(): void {
		$this->expectException( InvalidArgumentException::class );
		new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, '', 'gh:42:11111111-1111-4111-8111-111111111111' );
	}

	public function test_bound_empty_installed_identifier_is_rejected_from_stored_json(): void {
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, 'example/main.php', 'gh:42:11111111-1111-4111-8111-111111111111' );
		$json    = str_replace( '"installed_identifier":"example/main.php"', '"installed_identifier":""', $request->to_json() );

		$this->expectException( InvalidArgumentException::class );
		DeploymentRequest::from_json( $json );
	}

	public function test_duplicate_lifetime_keys_are_not_canonical(): void {
		$token   = 'gh:42:11111111-1111-4111-8111-111111111111';
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, 'example/main.php', $token );
		$json    = str_replace( '"adoption_token":', '"adoption_token":"' . $token . '","adoption_token":', $request->to_json() );
		$this->expectException( InvalidArgumentException::class );
		DeploymentRequest::from_json( $json );
	}

	public function test_token_without_exact_installed_target_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, null, 'gh:42:11111111-1111-4111-8111-111111111111' );
	}

	public function test_credential_generation_round_trips_canonically_and_rejects_negative_values(): void {
		$request  = new DeploymentRequest( 'owner/example', 'cred-a', true, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, 'example/main.php', 'gh:42:11111111-1111-4111-8111-111111111111', credential_generation: 3 );
		$restored = DeploymentRequest::from_json( $request->to_json() );
		self::assertSame( 3, $restored->credential_generation );
		self::assertSame( $request->to_json(), $restored->to_json() );

		$this->expectException( InvalidArgumentException::class );
		new DeploymentRequest( 'owner/example', 'cred-a', true, 'main', 'example', null, DeploymentPolicy::MANUAL, 1, null, 'example/main.php', 'gh:42:11111111-1111-4111-8111-111111111111', credential_generation: -1 );
	}

	private function request(): DeploymentRequest {
		return self::make();
	}

	private static function make(
		string $repository = 'group/subgroup/package',
		string $configured_branch = 'main',
		?string $subdirectory = 'wordpress/plugin'
	): DeploymentRequest {
		return new DeploymentRequest(
			repository: $repository,
			credential_id: 'profile_1',
			is_private: true,
			configured_branch: $configured_branch,
			package_slug: 'example-package',
			subdirectory: $subdirectory,
			deployment_policy: DeploymentPolicy::AUTOMATIC,
			initiating_user_id: 7,
			maximum_artifact_bytes: 52428800
		);
	}
}
