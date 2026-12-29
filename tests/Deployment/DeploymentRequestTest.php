<?php
/**
 * Unit tests for DeploymentRequest validation and JSON serialization invariants.
 *
 * @package RAN\Booster
 */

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

	private const TEST_ADOPTION_TOKEN = 'gh:42:11111111-1111-4111-8111-111111111111';

	public function test_installed_folder_name_accepts_case_and_191_byte_limit(): void {
		foreach ( array( 'MixedCase', str_repeat( 'A', 100 ), str_repeat( 'A', 101 ), str_repeat( 'A', 191 ) ) as $slug ) {
			self::assertSame( $slug, self::manual_request( package_slug: $slug )->package_slug );
		}
		$this->expectException( InvalidArgumentException::class );
		self::manual_request( package_slug: str_repeat( 'A', 192 ) );
	}

	public function test_explicit_initial_identity_remains_bounded_at_191_bytes(): void {
		$identifier = 'example/' . str_repeat( 'a', 179 ) . '.php';
		self::assertSame( 191, strlen( $identifier ) );
		self::assertSame( $identifier, self::manual_request( expected_identifier: $identifier )->expected_identifier );
		$this->expectException( InvalidArgumentException::class );
		self::manual_request( expected_identifier: 'example/' . str_repeat( 'a', 180 ) . '.php' );
	}

	public function test_initial_identity_round_trip_preserves_historical_selection(): void {
		$request  = self::manual_request( deployment_policy: DeploymentPolicy::DISABLED, selected_commit: str_repeat( 'a', 40 ), expected_identifier: 'example/Main.php' );
		$restored = DeploymentRequest::from_json( $request->to_json() );
		self::assertSame( 'example/Main.php', $restored->expected_identifier );
		self::assertSame( str_repeat( 'a', 40 ), $restored->selected_commit );
		self::assertNull( $restored->installed_identifier );
		self::assertNull( $restored->adoption_token );
	}

	public function test_row_stored_before_1253_drops_the_retired_selection_generation(): void {
		$request = self::manual_request( installed_identifier: 'example/example.php', adoption_token: self::TEST_ADOPTION_TOKEN, selected_commit: str_repeat( 'a', 40 ) );
		$stored  = str_replace( ',"selected_commit":', ',"provider_selection_generation":7,"selected_commit":', $request->to_json() );
		self::assertStringContainsString( '"provider_selection_generation":7', $stored );

		$restored = DeploymentRequest::from_json( $stored );
		self::assertSame( $request->to_json(), $restored->to_json() );
		self::assertArrayNotHasKey( 'provider_selection_generation', $restored->to_array() );

		foreach ( array( '-1', '"7"', 'null', '7.0', '7 ' ) as $malformed ) {
			self::assertSame( 'The stored deployment request is invalid.', self::capture_invalid_argument( static fn (): DeploymentRequest => DeploymentRequest::from_json( str_replace( '"provider_selection_generation":7', '"provider_selection_generation":' . $malformed, $stored ) ), 'A malformed retired selection generation decoded.' )->getMessage() );
		}
	}

	public function test_initial_identity_rejects_noncanonical_or_wrong_slug(): void {
		foreach ( array( '', 'other/main.php', 'example/../main.php', 'example/nested/main.php', 'example/main.PHP', ' example/main.php', 'example/main.php ', 'example/main.php/evil', 'example/\\main.php' ) as $identifier ) {
			self::assertSame( 'The expected initial package identity is invalid.', self::capture_invalid_argument( static fn (): DeploymentRequest => self::manual_request( expected_identifier: $identifier ), 'Unsafe initial identity must refuse.' )->getMessage() );
		}
	}

	public function test_initial_identity_cannot_replace_existing_adoption_snapshot(): void {
		$this->expectException( InvalidArgumentException::class );
		self::manual_request( installed_identifier: 'example/main.php', adoption_token: self::TEST_ADOPTION_TOKEN, expected_identifier: 'example/main.php' );
	}

	public function test_connect_identifier_accepts_supported_mixed_case_valid_punctuation_and_255_byte_targets(): void {
		$long_plugin = 'example/' . str_repeat( 'a', 243 ) . '.php';
		self::assertSame( 255, strlen( $long_plugin ) );

		foreach ( array( array( 'MixedCase', 'MixedCase/Main.php' ), array( 'MixedTheme', 'MixedTheme' ), array( 'my-plugin', 'my-plugin/v1.0_main-file.php' ), array( 'example', $long_plugin ) ) as list( $slug, $identifier ) ) {
			$request  = self::manual_request( package_slug: $slug, connect_identifier: $identifier );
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
			self::assertSame( 'The connect package identity is invalid.', self::capture_invalid_argument( static fn (): DeploymentRequest => self::manual_request( package_slug: $slug, connect_identifier: $invalid ), 'Unsupported connect identifier must refuse: ' . $invalid )->getMessage() );
		}

		$this->expectException( InvalidArgumentException::class );
		self::manual_request( expected_identifier: 'example/main.php', connect_identifier: 'example/main.php' );
	}

	public function test_stored_pre_upgrade_connect_records_decode_while_new_construction_refuses(): void {
		$template = self::manual_request( package_slug: 'my-plugin', connect_identifier: 'my-plugin/my-plugin.php' )->to_json();

		foreach ( array( 'my-plugin/a&b.php', 'my-plugin/m%20ain.php', 'my-plugin/_bootstrap.php' ) as $legacy_identifier ) {
			$stored_json = str_replace( '"connect_identifier":"my-plugin/my-plugin.php"', '"connect_identifier":"' . $legacy_identifier . '"', $template );
			$restored    = DeploymentRequest::from_json( $stored_json );
			self::assertSame( $legacy_identifier, $restored->connect_identifier );
			self::assertSame( $stored_json, $restored->to_json() );

			$running = DeploymentAttempt::from_database( self::attempt_row( $stored_json, 'running' ) );
			self::assertSame( DeploymentState::RUNNING, $running->get_state() );
			self::assertSame( $legacy_identifier, $running->get_request()->connect_identifier );

			$stopped = DeploymentAttempt::from_database( self::attempt_row( $stored_json, 'failed', 'worker_stopped', '2026-07-19 00:01:00' ) );
			self::assertSame( DeploymentState::FAILED, $stopped->get_state() );
			self::assertSame( 'worker_stopped', $stopped->get_outcome()?->get_code() );
			self::assertSame( $legacy_identifier, $stopped->get_request()->connect_identifier );

			self::assertSame( 'The connect package identity is invalid.', self::capture_invalid_argument( static fn (): DeploymentRequest => self::manual_request( package_slug: 'my-plugin', connect_identifier: $legacy_identifier ), 'New connect construction must still refuse pre-upgrade identifier: ' . $legacy_identifier )->getMessage() );
		}

		foreach ( array( 'my-plugin/a<b.php', 'other/a&b.php', 'my-plugin/a&b.txt', 'my-plugin/nested/a&b.php', 'my-plugin/' . str_repeat( 'a', 242 ) . '.php' ) as $malformed ) {
			$bad_json = str_replace( '"connect_identifier":"my-plugin/my-plugin.php"', '"connect_identifier":"' . $malformed . '"', $template );
			self::assertSame( 'The connect package identity is invalid.', self::capture_invalid_argument( static fn (): DeploymentRequest => DeploymentRequest::from_json( $bad_json ), 'Malformed stored connect identifier must remain refused: ' . $malformed )->getMessage() );
		}

		// A failed stored readback must never leave legacy readback enabled for new requests.
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( 'The connect package identity is invalid.' );
		self::manual_request( package_slug: 'my-plugin', connect_identifier: 'my-plugin/a&b.php' );
	}

	public function test_canonical_request_round_trips_with_only_the_nine_allowed_keys(): void {
		$request = self::make();

		self::assertSame( array( 'repository', 'credential_id', 'private', 'configured_branch', 'package_slug', 'subdirectory', 'deployment_policy', 'initiating_user_id', 'maximum_artifact_bytes' ), array_keys( $request->to_array() ) );
		self::assertSame( $request->to_json(), DeploymentRequest::from_json( json: $request->to_json() )->to_json() );
		self::assertSame( '{"repository":"group/subgroup/package","credential_id":"profile_1","private":true,"configured_branch":"main","package_slug":"example-package","subdirectory":"wordpress/plugin","deployment_policy":"automatic","initiating_user_id":7,"maximum_artifact_bytes":52428800}', $request->to_json() );
		self::assertLessThanOrEqual( 4096, strlen( $request->to_json() ) );
	}

	public function test_pre_release_eight_key_request_shape_is_rejected(): void {
		$data = self::make()->to_array();
		unset( $data['maximum_artifact_bytes'] );

		$this->expectException( InvalidArgumentException::class );
		DeploymentRequest::from_json( self::encode_json( $data, JSON_UNESCAPED_SLASHES ) );
	}

	public function test_non_canonical_or_extended_json_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		DeploymentRequest::from_json( self::encode_json( self::make()->to_array() + array( 'token' => 'must-never-be-stored' ) ) );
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
		foreach ( array(
			static fn (): DeploymentRequest => self::make( configured_branch: $ref ),
			static fn (): DeploymentRequest => DeploymentRequest::from_json( str_replace( '"configured_branch":"main"', '"configured_branch":"' . $ref . '"', self::make()->to_json() ) ),
		) as $action ) {
			try {
				$action();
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
		$folder  = self::manual_request( repository: 'group/package' );
		$initial = self::manual_request( repository: 'group/package', expected_identifier: 'example/example.php' );
		foreach ( array(
			static fn (): DeploymentRequest => self::manual_request( repository: 'group/package', package_slug: $token ),
			static fn (): DeploymentRequest => self::manual_request( repository: 'group/package', expected_identifier: 'example/' . $token . '.php' ),
			static fn (): DeploymentRequest => DeploymentRequest::from_json( str_replace( '"package_slug":"example"', '"package_slug":"' . $token . '"', $folder->to_json() ) ),
			static fn (): DeploymentRequest => DeploymentRequest::from_json( str_replace( 'example/example.php', 'example/' . $token . '.php', $initial->to_json() ) ),
		) as $factory ) {
			self::capture_invalid_argument( $factory, 'A token-shaped package identity was accepted.' );
			self::addToAssertionCount( 1 );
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
			$request = self::manual_request( repository: 'group/package', configured_branch: 'task/npm_updateconfiguration', expected_identifier: 'example/' . $name . '.php' );
			self::assertSame( $request->to_json(), DeploymentRequest::from_json( $request->to_json() )->to_json() );
			self::assertSame( $name, self::manual_request( repository: 'group/package', package_slug: $name )->package_slug );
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
			$failure = self::capture_invalid_argument( $factory, 'Unsafe fields must remain refused.' );
			self::assertSame( InvalidArgumentException::class, $failure::class );
			self::assertSame( 'A deployment request field is unsafe.', $failure->getMessage() );
		}
	}

	public function test_ordinary_refs_retain_the_exact_name_and_canonical_storage(): void {
		foreach ( array( 'main', 'release/v2.0', 'feature/token-cleanup', 'secret-fix', 'feature/é' ) as $ref ) {
			self::assertSame( $ref, DeploymentRequest::from_json( self::make( configured_branch: $ref )->to_json() )->configured_branch );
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
		$request  = self::manual_request( installed_identifier: 'example/main.php', adoption_token: $token );
		$restored = DeploymentRequest::from_json( $request->to_json() );
		self::assertSame( $token, $restored->adoption_token );
		self::assertSame( 'example/main.php', $restored->installed_identifier );
		self::assertNull( DeploymentRequest::from_json( self::make()->to_json() )->adoption_token );
	}

	public function test_bound_empty_installed_identifier_is_rejected_at_construction(): void {
		$this->expectException( InvalidArgumentException::class );
		self::manual_request( installed_identifier: '', adoption_token: self::TEST_ADOPTION_TOKEN );
	}

	public function test_bound_empty_installed_identifier_is_rejected_from_stored_json(): void {
		$json = str_replace( '"installed_identifier":"example/main.php"', '"installed_identifier":""', self::manual_request( installed_identifier: 'example/main.php', adoption_token: self::TEST_ADOPTION_TOKEN )->to_json() );

		$this->expectException( InvalidArgumentException::class );
		DeploymentRequest::from_json( $json );
	}

	public function test_duplicate_lifetime_keys_are_not_canonical(): void {
		$json = str_replace( '"adoption_token":', '"adoption_token":"' . self::TEST_ADOPTION_TOKEN . '","adoption_token":', self::manual_request( installed_identifier: 'example/main.php', adoption_token: self::TEST_ADOPTION_TOKEN )->to_json() );
		$this->expectException( InvalidArgumentException::class );
		DeploymentRequest::from_json( $json );
	}

	public function test_token_without_exact_installed_target_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );
		self::manual_request( adoption_token: self::TEST_ADOPTION_TOKEN );
	}

	public function test_credential_generation_round_trips_canonically_and_rejects_negative_values(): void {
		$request  = self::manual_request( credential_id: 'cred-a', is_private: true, installed_identifier: 'example/main.php', adoption_token: self::TEST_ADOPTION_TOKEN, credential_generation: 3 );
		$restored = DeploymentRequest::from_json( $request->to_json() );
		self::assertSame( 3, $restored->credential_generation );
		self::assertSame( $request->to_json(), $restored->to_json() );

		$this->expectException( InvalidArgumentException::class );
		self::manual_request( credential_id: 'cred-a', is_private: true, installed_identifier: 'example/main.php', adoption_token: self::TEST_ADOPTION_TOKEN, credential_generation: -1 );
	}

	private static function manual_request( string $repository = 'owner/example', ?string $credential_id = null, bool $is_private = false, string $configured_branch = 'main', string $package_slug = 'example', DeploymentPolicy $deployment_policy = DeploymentPolicy::MANUAL, ?string $installed_identifier = null, ?string $adoption_token = null, ?string $selected_commit = null, ?string $expected_identifier = null, ?int $credential_generation = null, ?string $connect_identifier = null ): DeploymentRequest {
		return new DeploymentRequest( $repository, $credential_id, $is_private, $configured_branch, $package_slug, null, $deployment_policy, 1, null, $installed_identifier, $adoption_token, $selected_commit, $expected_identifier, $credential_generation, $connect_identifier );
	}

	private static function make( string $repository = 'group/subgroup/package', string $configured_branch = 'main', ?string $subdirectory = 'wordpress/plugin' ): DeploymentRequest {
		return new DeploymentRequest( $repository, 'profile_1', true, $configured_branch, 'example-package', $subdirectory, DeploymentPolicy::AUTOMATIC, 7, 52428800 );
	}

	private static function capture_invalid_argument( callable $action, string $fail_message ): InvalidArgumentException {
		try {
			$action();
		} catch ( InvalidArgumentException $failure ) {
			return $failure;
		}
		self::fail( $fail_message );
	}

	/** @param array<string, mixed> $data */
	private static function encode_json( array $data, int $flags = 0 ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The unit test exercises the runtime JSON boundary.
		return json_encode( $data, JSON_THROW_ON_ERROR | $flags );
	}

	/** @return array<string, int|string|null> */
	private static function attempt_row( string $request_json, string $state, ?string $outcome_code = null, ?string $finished_at = null ): array {
		return array(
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
			'request_json'            => $request_json,
			'created_at'              => '2026-07-19 00:00:00',
			'state'                   => $state,
			'outcome_code'            => $outcome_code,
			'finished_at'             => $finished_at,
		) + array_fill_keys( array( 'resolved_ref', 'delivery_id', 'delivery_digest', 'mutation_started_at', 'resolved_at', 'resolved_by' ), null );
	}
}
