<?php
/**
 * Unit tests for Core-owned signed webhook verification schemes and replay protection.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\WebhookPolicy as GitHubWebhookPolicy;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Storage\AtomicStorage;
use RAN\Tests\Support\OptionsLeaseDatabase;
use RAN\Webhook\SignedWebhookVerifier;

final class SignedWebhookVerifierTest extends TestCase {

	private const SECRET           = 'signed-webhook-verifier-secret-0001';
	private const STANDARD_NOW     = 1700000000;
	private const STANDARD_HEADERS = array( 'webhook-id', 'webhook-timestamp', 'webhook-signature' );

	private OptionsLeaseDatabase $replay_database;
	private mixed $previous_wpdb = null;
	private bool $had_wpdb       = false;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		$this->had_wpdb        = array_key_exists( 'wpdb', $GLOBALS );
		$this->previous_wpdb   = $GLOBALS['wpdb'] ?? null;
		$this->replay_database = new OptionsLeaseDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb'] = $this->replay_database;

		$GLOBALS['ran_booster_dashboard_test_transients']              = array();
		$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = false;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the previous WordPress database double saved in setUp().
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		$GLOBALS['ran_booster_dashboard_test_transients']              = array();
		$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = false;
		parent::tearDown();
	}

	public function test_exact_raw_body_produces_only_safe_matched_profile_data(): void {
		$body         = "{\n\t\"message\": \"José 🚀\"\n}";
		$verification = $this->verifier()->verify( $this->request( $body ), new GitHubWebhookPolicy() );

		self::assertSame(
			array(
				array(
					'id'           => 'profile-one',
					'scope'        => 'repository',
					'target'       => 'owner/repository',
					'authority_id' => 'authority-1001',
				),
			),
			$verification->get_profiles()
		);
		foreach ( $verification->get_profiles() as $profile ) {
			self::assertArrayNotHasKey( 'secret', $profile );
			self::assertNotContains( self::SECRET, $profile );
		}
	}

	public function test_verifier_and_result_do_not_retain_signing_secret_directly(): void {
		$verifier = $this->verifier();
		$result   = $verifier->verify( $this->request( '{}' ), new GitHubWebhookPolicy() );
		foreach ( array( $verifier, $result ) as $object ) {
			foreach ( ( new \ReflectionObject( $object ) )->getProperties() as $property ) {
				$value = $property->getValue( $object );
				if ( $value instanceof SecretsFile ) {
					continue;
				}
				$this->assert_no_secret_in_owned_value( $value );
				self::assertNotSame( 'secret', $property->getName() );
			}
		}
		foreach ( $result->get_profiles() as $profile ) {
			self::assertNotContains( self::SECRET, $profile );
		}
	}

	private function assert_no_secret_in_owned_value( mixed $value ): void {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$this->assert_no_secret_in_owned_value( $item );
			}
		} elseif ( is_string( $value ) ) {
			self::assertStringNotContainsString( self::SECRET, $value );
		}
	}

	public function test_matching_profiles_are_ordered_repository_then_owner_and_by_stable_id(): void {
		$materials = array(
			'owner-profile'    => $this->profile( 'owner', 'owner', '' ),
			'repository-zeta'  => $this->profile( 'repository', 'owner/zeta', '2002' ),
			'repository-alpha' => $this->profile( 'repository', 'owner/alpha', '1001' ),
		);
		$profiles  = $this->verifier( $materials )->verify( $this->request( '{}' ), new GitHubWebhookPolicy() )->get_profiles();

		self::assertSame(
			array( 'repository-alpha', 'repository-zeta', 'owner-profile' ),
			array_column( $profiles, 'id' )
		);
	}

	#[DataProvider( 'invalid_signature_provider' )]
	public function test_missing_malformed_uppercase_and_wrong_signatures_fail_uniformly( ?string $signature, int $expected_secret_reads, string $reason ): void {
		$headers = array();
		if ( null !== $signature ) {
			$headers['X-Hub-Signature-256'] = $signature;
		}
		$secrets  = new class( array( 'profile-one' => $this->profile() ) ) extends SecretsFile {
			public int $calls = 0;

			/** @param array<string, array<string, mixed>> $profiles */
			public function __construct( private array $profiles ) {
				parent::__construct( '/unused/signed-verifier-secrets.php', array() );
			}

			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of webhook_materials retains the production method contract; these inputs do not affect this controlled result.
			public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
				unset( $provider, $intake );
				++$this->calls;

				return $this->profiles;
			}
		};
		$verifier = new SignedWebhookVerifier( $secrets );

		$this->assert_authentication_failed(
			fn () => $verifier->verify(
				new WebhookRequest( ProviderCode::parse( 'gh' ), '{}', $headers, ( new GitHubWebhookPolicy() )->get_retained_headers() ),
				new GitHubWebhookPolicy()
			),
			$reason
		);
		self::assertSame( $expected_secret_reads, $secrets->calls );
	}

	/** @return iterable<string, array{?string, int, string}> */
	public static function invalid_signature_provider(): iterable {
		yield 'missing' => array( null, 0, 'signature_missing' );
		yield 'wrong' => array( 'sha256=' . str_repeat( '0', 64 ), 1, 'signature_mismatch' );
		yield 'uppercase digest' => array( 'sha256=' . str_repeat( 'A', 64 ), 0, 'signature_malformed' );
		yield 'uppercase algorithm' => array( 'SHA256=' . str_repeat( 'a', 64 ), 0, 'signature_malformed' );
	}

	public function test_oversized_and_malformed_profile_sets_fail_closed(): void {
		$profiles = array_fill( 0, 17, $this->profile() );
		$this->assert_authentication_failed(
			fn () => $this->verifier( $profiles )->verify( $this->request( '{}' ), new GitHubWebhookPolicy() )
		);

		$this->assert_authentication_failed(
			fn () => $this->verifier( array( $this->profile() ) )->verify( $this->request( '{}' ), new GitHubWebhookPolicy() )
		);

		$invalid           = $this->profile();
		$invalid['secret'] = 'too-short';
		$this->assert_authentication_failed(
			fn () => $this->verifier( array( 'invalid' => $invalid ) )->verify( $this->request( '{}' ), new GitHubWebhookPolicy() )
		);
	}

	public function test_observed_store_profile_and_secret_failures_keep_uniform_authentication_response(): void {
		$invalid_secret                  = $this->profile();
		$invalid_secret['secret']        = 'short';
		$invalid_profile                 = $this->profile();
		$invalid_profile['authority_id'] = 7;
		foreach ( array(
			array( array(), 'profiles_missing' ),
			array( array_fill( 0, 17, $this->profile() ), 'profiles_over_limit' ),
			array( array( $this->profile() ), 'profile_invalid' ),
			array( array( 'invalid' => $invalid_profile ), 'profile_invalid' ),
			array( array( 'invalid' => $invalid_secret ), 'secret_invalid' ),
		) as [ $materials, $reason ] ) {
			$this->assert_authentication_failed( fn () => $this->verifier( $materials )->verify( $this->request( '{}' ), new GitHubWebhookPolicy() ), $reason );
		}
		foreach ( array(
			array( new \RuntimeException( 'private store path and message' ), 'secret_store_unavailable' ),
			array( new InvalidWebhookInput( InvalidWebhookInput::CAPACITY, 16 ), 'profiles_over_limit' ),
			array( new InvalidWebhookInput( InvalidWebhookInput::INVALID_SECRET ), 'secret_store_unavailable' ),
		) as [ $failure, $reason ] ) {
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->method( 'webhook_materials' )->willThrowException( $failure );
			$this->assert_authentication_failed( fn () => ( new SignedWebhookVerifier( $secrets ) )->verify( $this->request( '{}' ), new GitHubWebhookPolicy() ), $reason );
		}
	}

	public function test_verification_reads_materials_as_delivery_intake(): void {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::once() )
			->method( 'webhook_materials' )
			->with( self::anything(), true )
			->willReturn( array( 'profile-one' => $this->profile() ) );

		$verification = ( new SignedWebhookVerifier( $secrets ) )->verify( $this->request( '{}' ), new GitHubWebhookPolicy() );

		self::assertSame( array( 'profile-one' ), array_column( $verification->get_profiles(), 'id' ) );
	}

	public function test_sixteen_profiles_can_match_the_last_bounded_secret(): void {
		$materials = $this->bounded_materials( 16 );

		self::assertSame( array( 'profile-16' ), $this->matched_ids( $materials, 'profile-16' ) );
	}

	public function test_read_only_constant_profile_sits_outside_the_stored_limit(): void {
		$materials                                  = $this->bounded_materials( 16 );
		$materials[ SecretsFile::CONSTANT_PROFILE ] = $this->profile();
		$materials[ SecretsFile::CONSTANT_PROFILE ]['secret'] = 'signed-webhook-verifier-secret-constant';

		self::assertSame( array( SecretsFile::CONSTANT_PROFILE ), $this->matched_ids( $materials, SecretsFile::CONSTANT_PROFILE ) );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_raised_limit_verifies_up_to_the_configured_count_and_fails_closed_above_it(): void {
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', 20 );

		self::assertSame( array( 'profile-20' ), $this->matched_ids( $this->bounded_materials( 20 ), 'profile-20' ) );
		$this->assert_authentication_failed( fn () => $this->matched_ids( $this->bounded_materials( 21 ), 'profile-21' ), 'profiles_over_limit' );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_ceiling_checks_sixty_four_saved_secrets_plus_the_constant(): void {
		define( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS', SecretsFile::MAXIMUM_WEBHOOK_PROFILES );
		$materials                                  = $this->bounded_materials( SecretsFile::MAXIMUM_WEBHOOK_PROFILES );
		$materials[ SecretsFile::CONSTANT_PROFILE ] = $this->profile();
		$materials[ SecretsFile::CONSTANT_PROFILE ]['secret'] = 'signed-webhook-verifier-secret-constant';

		self::assertCount( 65, $materials );
		self::assertSame( array( 'profile-64' ), $this->matched_ids( $materials, 'profile-64' ) );
		$this->assert_authentication_failed( fn () => $this->matched_ids( $this->bounded_materials( SecretsFile::MAXIMUM_WEBHOOK_PROFILES + 1 ), 'profile-65' ), 'profiles_over_limit' );
	}

	/** @return array<string, array<string, string>> */
	private function bounded_materials( int $count ): array {
		$materials = array();
		foreach ( range( 1, $count ) as $index ) {
			$id                         = sprintf( 'profile-%02d', $index );
			$materials[ $id ]           = $this->profile();
			$materials[ $id ]['secret'] = sprintf( 'signed-webhook-verifier-secret-%04d', $index );
		}

		return $materials;
	}

	/**
	 * @param array<string, array<string, string>> $materials
	 * @return list<string>
	 */
	private function matched_ids( array $materials, string $signing_id ): array {
		$body    = '{"bounded":true}';
		$policy  = new GitHubWebhookPolicy();
		$request = new WebhookRequest(
			ProviderCode::parse( 'gh' ),
			$body,
			array( 'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, $materials[ $signing_id ]['secret'] ) ),
			$policy->get_retained_headers()
		);

		return array_column( $this->verifier( $materials )->verify( $request, $policy )->get_profiles(), 'id' );
	}

	public function test_header_and_body_budgets_reject_before_verification(): void {
		$this->expectException( WebhookRejected::class );
		new WebhookRequest( ProviderCode::parse( 'gh' ), str_repeat( 'x', 262145 ), array(), array() );
	}

	public function test_explicit_hub_hmac_scheme_and_custom_header_keep_existing_behavior(): void {
		$body   = '{"event":"repo:push"}';
		$policy = $this->scheme_policy( 'bb', WebhookVerificationSchemePolicy::HUB_HMAC_SHA256, 'x-hub-signature', array( 'x-hub-signature' ) );
		$req    = new WebhookRequest(
			ProviderCode::parse( 'bb' ),
			$body,
			array( 'X-Hub-Signature' => 'sha256=' . hash_hmac( 'sha256', $body, self::SECRET ) ),
			$policy->get_retained_headers()
		);

		$verification = $this->verifier()->verify( $req, $policy );

		self::assertSame( 'bb', $verification->get_provider()->value );
		self::assertSame( array( 'profile-one' ), array_column( $verification->get_profiles(), 'id' ) );
	}

	#[DataProvider( 'valid_standard_webhooks_secret_provider' )]
	public function test_standard_webhooks_verifies_valid_whsec_and_raw_base64_secrets_case_insensitively( string $secret ): void {
		$body         = "{\n\t\"object_kind\": \"push\",\n\t\"message\": \"José 🚀\"\n}";
		$webhook_id   = 'msg_2KWPBgLlAfxdpx2AI54pPJ85f4W';
		$timestamp    = (string) self::STANDARD_NOW;
		$signature    = $this->standard_signature( $webhook_id, $timestamp, $body, $secret );
		$policy       = $this->standard_policy();
		$request      = new WebhookRequest(
			ProviderCode::parse( 'gl' ),
			$body,
			array(
				'Webhook_Id'        => $webhook_id,
				'WEBHOOK-TIMESTAMP' => $timestamp,
				'Webhook-Signature' => 'v1,' . $signature,
			),
			$policy->get_retained_headers()
		);
		$profile      = $this->profile( 'repository', 'group/subgroup/repo', '42', $secret );
		$verifier     = $this->verifier( array( 'repo-secret' => $profile ), static fn (): int => self::STANDARD_NOW );
		$verification = $verifier->verify( $request, $policy );

		self::assertSame( 'gl', $verification->get_provider()->value );
		self::assertSame(
			array(
				array(
					'id'           => 'repo-secret',
					'scope'        => 'repository',
					'target'       => 'group/subgroup/repo',
					'authority_id' => '42',
				),
			),
			$verification->get_profiles()
		);
		self::assertArrayNotHasKey( 'secret', $verification->get_profiles()[0] );
	}

	/** @return iterable<string, array{string}> */
	public static function valid_standard_webhooks_secret_provider(): iterable {
		yield 'whsec 24-byte key' => array( self::fixture_standard_secret( 'standard-webhook-key-024', true ) );
		yield 'whsec 32-byte key' => array( self::fixture_standard_secret( 'standard-webhook-key-00000000032', true ) );
		yield 'raw base64 32-byte key' => array( self::fixture_standard_secret( 'standard-webhook-key-00000000032', false ) );
	}

	public function test_standard_webhooks_supports_key_rotation_unknown_versions_and_max_sixteen_entries(): void {
		$body         = '{"ref":"refs/heads/main"}';
		$webhook_id   = 'msg_rotation_01';
		$timestamp    = (string) self::STANDARD_NOW;
		$repo_secret  = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$owner_secret = self::fixture_standard_secret( 'standard-webhook-owner-000000032', true );
		$valid_sig    = $this->standard_signature( $webhook_id, $timestamp, $body, $repo_secret );
		$wrong_sig    = $this->standard_signature( $webhook_id, $timestamp, $body, $owner_secret );
		// Fill up to exactly 16 total entries including a duplicate valid signature to verify no duplicate match rows.
		$entries = array_merge(
			array(
				'v2,' . str_repeat( 'B', 64 ),
				'v1a,' . str_repeat( 'C', 88 ),
				'v1,' . $wrong_sig,
			),
			array_fill( 0, 11, 'v1,' . $wrong_sig ),
			array( 'v1,' . $valid_sig, 'v1,' . $valid_sig )
		);
		self::assertCount( 16, $entries );

		$policy   = $this->standard_policy();
		$request  = $this->standard_request( $body, $webhook_id, $timestamp, implode( ' ', $entries ) );
		$profile  = $this->profile( 'repository', 'group/repo', '100', $repo_secret );
		$verifier = $this->verifier( array( 'repo-profile' => $profile ), static fn (): int => self::STANDARD_NOW );

		$profiles = $verifier->verify( $request, $policy )->get_profiles();
		self::assertSame( array( 'repo-profile' ), array_column( $profiles, 'id' ) );
	}

	public function test_standard_webhooks_preserves_repository_before_owner_secret_priority_and_fallback(): void {
		$body         = '{"ref":"refs/heads/main"}';
		$timestamp    = (string) self::STANDARD_NOW;
		$repo_secret  = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$owner_secret = self::fixture_standard_secret( 'standard-webhook-owner-000000032', true );
		$policy       = $this->standard_policy();
		$materials    = array(
			'owner-profile' => $this->profile( 'owner', 'group', '', $owner_secret ),
			'repo-profile'  => $this->profile( 'repository', 'group/repo', '100', $repo_secret ),
		);
		$verifier     = $this->verifier( $materials, static fn (): int => self::STANDARD_NOW );

		// Both secrets match during rotation -> repository scope takes priority over owner scope.
		$both_sig     = 'v1,' . $this->standard_signature( 'msg_both', $timestamp, $body, $owner_secret )
			. ' v1,' . $this->standard_signature( 'msg_both', $timestamp, $body, $repo_secret );
		$both_matches = $verifier->verify( $this->standard_request( $body, 'msg_both', $timestamp, $both_sig ), $policy )->get_profiles();
		self::assertSame( array( 'repo-profile', 'owner-profile' ), array_column( $both_matches, 'id' ) );

		// Owner-only fallback works when repository secret does not match.
		$owner_sig     = 'v1,' . $this->standard_signature( 'msg_owner_only', $timestamp, $body, $owner_secret );
		$owner_matches = $verifier->verify( $this->standard_request( $body, 'msg_owner_only', $timestamp, $owner_sig ), $policy )->get_profiles();
		self::assertSame( array( 'owner-profile' ), array_column( $owner_matches, 'id' ) );
	}

	public function test_standard_webhooks_accepts_exact_timestamp_tolerance_boundaries_and_rejects_outside(): void {
		$body        = '{}';
		$repo_secret = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$policy      = $this->standard_policy();
		$profile     = $this->profile( 'repository', 'group/repo', '100', $repo_secret );
		$verifier    = $this->verifier( array( 'repo' => $profile ), static fn (): int => self::STANDARD_NOW );

		foreach ( array(
			'lower_boundary' => self::STANDARD_NOW - 300,
			'upper_boundary' => self::STANDARD_NOW + 300,
		) as $id => $ts ) {
			$sig    = 'v1,' . $this->standard_signature( $id, (string) $ts, $body, $repo_secret );
			$result = $verifier->verify( $this->standard_request( $body, $id, (string) $ts, $sig ), $policy );
			self::assertSame( array( 'repo' ), array_column( $result->get_profiles(), 'id' ) );
		}

		foreach ( array(
			'expired_301s' => self::STANDARD_NOW - 301,
			'future_301s'  => self::STANDARD_NOW + 301,
		) as $id => $ts ) {
			$calls   = 0;
			$secrets = $this->counting_secrets( array( 'repo' => $profile ), $calls );
			$sig     = 'v1,' . $this->standard_signature( $id, (string) $ts, $body, $repo_secret );
			$v       = new SignedWebhookVerifier( $secrets, static fn (): int => self::STANDARD_NOW );

			$this->assert_authentication_failed(
				fn () => $v->verify( $this->standard_request( $body, $id, (string) $ts, $sig ), $policy ),
				'timestamp_expired'
			);
			self::assertSame( 0, $calls );
		}
	}

	/** @param array<string, string|list<string>> $headers */
	#[DataProvider( 'invalid_standard_webhooks_headers_provider' )]
	public function test_standard_webhooks_rejects_missing_and_malformed_headers_before_secret_reads(
		array $headers,
		string $expected_reason
	): void {
		$policy  = $this->standard_policy();
		$calls   = 0;
		$secrets = $this->counting_secrets(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', self::fixture_standard_secret( 'standard-webhook-key-00000000032', true ) ) ),
			$calls
		);
		$v       = new SignedWebhookVerifier( $secrets, static fn (): int => self::STANDARD_NOW );
		$request = new WebhookRequest( ProviderCode::parse( 'gl' ), '{}', $headers, $policy->get_retained_headers() );

		$this->assert_authentication_failed( fn () => $v->verify( $request, $policy ), $expected_reason );
		self::assertSame( 0, $calls );
	}

	/** @return iterable<string, array{array<string, string|list<string>>, string}> */
	public static function invalid_standard_webhooks_headers_provider(): iterable {
		$ts  = (string) self::STANDARD_NOW;
		$sig = 'v1,' . str_repeat( 'A', 43 ) . '=';

		yield 'missing webhook-id' => array(
			array(
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_missing',
		);
		yield 'missing webhook-timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-signature' => $sig,
			),
			'signature_missing',
		);
		yield 'missing webhook-signature' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
			),
			'signature_missing',
		);
		yield 'webhook-id with dot delimiter' => array(
			array(
				'webhook-id'        => 'msg.1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'webhook-id with spaces' => array(
			array(
				'webhook-id'        => 'msg 1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'webhook-id with control char' => array(
			array(
				'webhook-id'        => "msg\t1",
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'webhook-id over 191 bytes' => array(
			array(
				'webhook-id'        => str_repeat( 'a', 192 ),
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'duplicate raw webhook-id header values' => array(
			array(
				'webhook-id'        => array( 'msg_1', ' msg_1 ' ),
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'empty webhook-id' => array(
			array(
				'webhook-id'        => '',
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'whitespace webhook-id' => array(
			array(
				'webhook-id'        => '   ',
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'empty-array webhook-id' => array(
			array(
				'webhook-id'        => array(),
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'conflicting duplicate webhook-id' => array(
			array(
				'webhook-id'        => array( 'msg_1', 'msg_2' ),
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'empty webhook-timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => '',
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'whitespace webhook-timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => "\t ",
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'conflicting duplicate webhook-timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => array( $ts, (string) ( self::STANDARD_NOW + 1 ) ),
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'empty webhook-signature' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => '',
			),
			'signature_malformed',
		);
		yield 'whitespace webhook-signature' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => '   ',
			),
			'signature_malformed',
		);
		yield 'conflicting duplicate webhook-signature' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => array( $sig, 'v1,' . str_repeat( 'B', 43 ) . '=' ),
			),
			'signature_malformed',
		);
		yield 'float timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts . '.5',
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'hex timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => sprintf( '0x%x', self::STANDARD_NOW ),
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'spaced timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => ' ' . $ts . ' ',
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'negative timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => '-' . $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'plus-signed timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => '+' . $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'leading-zero timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => '0' . $ts,
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'overflow timestamp' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => '9999999999999999999',
				'webhook-signature' => $sig,
			),
			'signature_malformed',
		);
		yield 'signature missing comma' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => 'v1' . str_repeat( 'A', 43 ) . '=',
			),
			'signature_malformed',
		);
		yield 'signature with double space' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => $sig . '  ' . $sig,
			),
			'signature_malformed',
		);
		yield 'signature with only unknown version v2' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => 'v2,' . str_repeat( 'A', 43 ) . '=',
			),
			'signature_malformed',
		);
		yield 'signature with malformed v1 digest' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => 'v1,short-bad-digest',
			),
			'signature_malformed',
		);
		yield 'signature with excessive 17 entries' => array(
			array(
				'webhook-id'        => 'msg_1',
				'webhook-timestamp' => $ts,
				'webhook-signature' => implode( ' ', array_fill( 0, 17, $sig ) ),
			),
			'signature_malformed',
		);
	}

	public function test_standard_webhooks_rejects_wrong_signature_and_tampered_inputs(): void {
		$body         = '{"ref":"refs/heads/main"}';
		$id           = 'msg_tamper_01';
		$timestamp    = (string) self::STANDARD_NOW;
		$repo_secret  = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$owner_secret = self::fixture_standard_secret( 'standard-webhook-owner-000000032', true );
		$valid_sig    = 'v1,' . $this->standard_signature( $id, $timestamp, $body, $repo_secret );
		$wrong_sig    = 'v1,' . $this->standard_signature( $id, $timestamp, $body, $owner_secret );
		$policy       = $this->standard_policy();
		$verifier     = $this->verifier(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', $repo_secret ) ),
			static fn (): int => self::STANDARD_NOW
		);

		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, $id, $timestamp, $wrong_sig ), $policy ), 'signature_mismatch' );
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( '{"ref":"refs/heads/evil"}', $id, $timestamp, $valid_sig ), $policy ), 'signature_mismatch' );
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, 'msg_tamper_02', $timestamp, $valid_sig ), $policy ), 'signature_mismatch' );
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, $id, (string) ( self::STANDARD_NOW + 1 ), $valid_sig ), $policy ), 'signature_mismatch' );
	}

	#[DataProvider( 'malformed_standard_webhooks_secret_provider' )]
	public function test_standard_webhooks_rejects_malformed_whsec_secrets_without_plaintext_fallback( string $bad_secret ): void {
		$body      = '{}';
		$id        = 'msg_bad_secret';
		$timestamp = (string) self::STANDARD_NOW;
		// Even if an attacker signs with the literal plaintext string, Core must never fall back to plaintext.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Deterministic test signature fixture.
		$plaintext_sig = 'v1,' . base64_encode( hash_hmac( 'sha256', $id . '.' . $timestamp . '.' . $body, $bad_secret, true ) );
		$policy        = $this->standard_policy();
		$verifier      = $this->verifier(
			array( 'bad' => $this->profile( 'repository', 'group/repo', '100', $bad_secret ) ),
			static fn (): int => self::STANDARD_NOW
		);

		$this->assert_authentication_failed(
			fn () => $verifier->verify( $this->standard_request( $body, $id, $timestamp, $plaintext_sig ), $policy ),
			'secret_invalid'
		);
	}

	public function test_standard_webhooks_isolates_malformed_sibling_profiles_and_reports_secret_invalid_only_when_none_decode(): void {
		$body         = '{"ref":"refs/heads/main"}';
		$timestamp    = (string) self::STANDARD_NOW;
		$valid_secret = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$other_secret = self::fixture_standard_secret( 'standard-webhook-alt-00000000032', true );
		$bad_secret   = 'plain-text-secret-with-dashes-123456';
		$policy       = $this->standard_policy();

		// 1. Malformed sibling BEFORE valid sibling still verifies cleanly.
		$verifier_bad_first = $this->verifier(
			array(
				'bad'   => $this->profile( 'repository', 'group/broken', '200', $bad_secret ),
				'valid' => $this->profile( 'repository', 'group/repo', '100', $valid_secret ),
			),
			static fn (): int => self::STANDARD_NOW
		);
		$sig_one            = 'v1,' . $this->standard_signature( 'msg_iso_01', $timestamp, $body, $valid_secret );
		$verified           = $verifier_bad_first->verify( $this->standard_request( $body, 'msg_iso_01', $timestamp, $sig_one ), $policy );
		self::assertSame( array( 'valid' ), array_column( $verified->get_profiles(), 'id' ) );

		// 2. Valid sibling BEFORE malformed sibling also verifies cleanly.
		$verifier_valid_first = $this->verifier(
			array(
				'valid' => $this->profile( 'repository', 'group/repo', '100', $valid_secret ),
				'bad'   => $this->profile( 'repository', 'group/broken', '200', $bad_secret ),
			),
			static fn (): int => self::STANDARD_NOW
		);
		$sig_two              = 'v1,' . $this->standard_signature( 'msg_iso_02', $timestamp, $body, $valid_secret );
		$verified_two         = $verifier_valid_first->verify( $this->standard_request( $body, 'msg_iso_02', $timestamp, $sig_two ), $policy );
		self::assertSame( array( 'valid' ), array_column( $verified_two->get_profiles(), 'id' ) );

		// 3. When at least one sibling decoded cleanly, a non-matching signature reports signature_mismatch (not secret_invalid).
		$wrong_sig = 'v1,' . $this->standard_signature( 'msg_iso_03', $timestamp, $body, $other_secret );
		$this->assert_authentication_failed(
			fn () => $verifier_bad_first->verify( $this->standard_request( $body, 'msg_iso_03', $timestamp, $wrong_sig ), $policy ),
			'signature_mismatch'
		);

		// 4. When ALL profiles are unparseable (decoded_count === 0), verification fails closed with secret_invalid.
		$verifier_all_bad = $this->verifier(
			array(
				'bad_one' => $this->profile( 'repository', 'group/broken-1', '201', $bad_secret ),
				'bad_two' => $this->profile( 'owner', 'group', '', 'whsec_not!valid!base64!secret!value!!' ),
			),
			static fn (): int => self::STANDARD_NOW
		);
		$this->assert_authentication_failed(
			fn () => $verifier_all_bad->verify( $this->standard_request( $body, 'msg_iso_04', $timestamp, $wrong_sig ), $policy ),
			'secret_invalid'
		);

		// 5. Shared canonical decoder contract directly accepts valid whsec_ and raw base64 (>= 24 bytes) and rejects invalid encodings.
		self::assertSame( 'standard-webhook-key-00000000032', SignedWebhookVerifier::decode_standard_webhooks_secret( $valid_secret ) );
		self::assertSame( 'standard-webhook-key-024', SignedWebhookVerifier::decode_standard_webhooks_secret( self::fixture_standard_secret( 'standard-webhook-key-024', false ) ) );
		self::assertNull( SignedWebhookVerifier::decode_standard_webhooks_secret( $bad_secret ) );
		self::assertNull( SignedWebhookVerifier::decode_standard_webhooks_secret( str_repeat( 'A', 516 ) ) );
	}

	/** @return iterable<string, array{string}> */
	public static function malformed_standard_webhooks_secret_provider(): iterable {
		$prefix       = 'whsec_';
		$valid_24_b64 = self::fixture_standard_secret( 'standard-webhook-key-024', false );
		$valid_32_b64 = self::fixture_standard_secret( 'standard-webhook-key-00000000032', false );

		yield 'whsec with invalid base64 chars' => array( $prefix . 'not!valid!base64!secret!value!!' );
		yield 'whsec with embedded space' => array( $prefix . substr( $valid_24_b64, 0, 16 ) . ' ' . substr( $valid_24_b64, 16 ) );
		// Flip trailing unused pad bits in the final non-padding base64 character.
		yield 'whsec with non-canonical padding bits' => array( $prefix . substr( $valid_32_b64, 0, 42 ) . 'B=' );
		// 20 raw bytes (< 24-byte minimum) encoded to 28 base64 chars (34 chars total with prefix).
		yield 'whsec decoding to fewer than 24 bytes' => array( self::fixture_standard_secret( 'standard-short-key20', true ) );
		yield 'plaintext non-base64 secret without whsec prefix' => array( 'plain-text-secret-with-dashes-123456' );
	}

	public function test_standard_webhooks_replay_protection_consumes_only_after_authentication_and_scopes_by_provider(): void {
		$body         = '{"ref":"refs/heads/main"}';
		$id           = 'msg_replay_guard_01';
		$timestamp    = (string) self::STANDARD_NOW;
		$repo_secret  = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$owner_secret = self::fixture_standard_secret( 'standard-webhook-owner-000000032', true );
		$valid_sig    = 'v1,' . $this->standard_signature( $id, $timestamp, $body, $repo_secret );
		$wrong_sig    = 'v1,' . $this->standard_signature( $id, $timestamp, $body, $owner_secret );
		$policy       = $this->standard_policy();
		$seen         = array();
		$ttls         = array();
		$guard        = static function ( string $provider, string $webhook_id, int $ttl ) use ( &$seen, &$ttls ): bool {
			$ttls[] = $ttl;
			$key    = $provider . "\0" . $webhook_id;
			if ( isset( $seen[ $key ] ) ) {
				return false;
			}
			$seen[ $key ] = true;

			return true;
		};
		$verifier     = $this->verifier(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', $repo_secret ) ),
			static fn (): int => self::STANDARD_NOW,
			$guard
		);

		// Unauthenticated / invalid-signature and expired attempts with the same webhook-id must NOT poison it.
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, $id, $timestamp, $wrong_sig ), $policy ), 'signature_mismatch' );
		$expired_ts  = (string) ( self::STANDARD_NOW - 301 );
		$expired_sig = 'v1,' . $this->standard_signature( $id, $expired_ts, $body, $repo_secret );
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, $id, $expired_ts, $expired_sig ), $policy ), 'timestamp_expired' );
		self::assertSame( array(), $seen );

		// First genuine signed delivery succeeds and records webhook-id with TTL >= 600s.
		$first = $verifier->verify( $this->standard_request( $body, $id, $timestamp, $valid_sig ), $policy );
		self::assertSame( array( 'repo' ), array_column( $first->get_profiles(), 'id' ) );
		self::assertCount( 1, $ttls );
		self::assertGreaterThanOrEqual( 600, $ttls[0] );

		// Second delivery with the same provider + webhook-id is rejected.
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, $id, $timestamp, $valid_sig ), $policy ), 'delivery_replayed' );

		// Same webhook-id on a different provider is scoped separately and succeeds.
		$other_policy = $this->scheme_policy( 'other', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS, 'webhook-signature', self::STANDARD_HEADERS );
		$other_req    = $this->standard_request( $body, $id, $timestamp, $valid_sig, 'other' );
		self::assertSame( array( 'repo' ), array_column( $verifier->verify( $other_req, $other_policy )->get_profiles(), 'id' ) );
	}

	public function test_standard_webhooks_durable_atomic_replay_claim_ignores_volatile_cache_and_fails_closed_on_db_error(): void {
		$body        = '{}';
		$id          = 'msg_durable_01';
		$timestamp   = (string) self::STANDARD_NOW;
		$repo_secret = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$sig         = 'v1,' . $this->standard_signature( $id, $timestamp, $body, $repo_secret );
		$policy      = $this->standard_policy();
		$verifier    = $this->verifier(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', $repo_secret ) ),
			static fn (): int => self::STANDARD_NOW
		);

		self::assertSame( array( 'repo' ), array_column( $verifier->verify( $this->standard_request( $body, $id, $timestamp, $sig ), $policy )->get_profiles(), 'id' ) );

		$option_name = AtomicStorage::WEBHOOK_REPLAY_PREFIX . substr( hash( 'sha256', "gl\0" . $id ), 0, 40 );
		self::assertLessThanOrEqual( 64, strlen( $option_name ) );
		self::assertArrayHasKey( $option_name, $this->replay_database->rows );
		self::assertSame( 'no', $this->replay_database->rows[ $option_name ]['autoload'] );
		self::assertSame( array(), $GLOBALS['ran_booster_dashboard_test_transients'], 'Replay claims must not rely on transients.' );

		// Flushing volatile transients/cache cannot erase an active durable DB claim.
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, $id, $timestamp, $sig ), $policy ), 'delivery_replayed' );

		// Database write failure fails closed with DeploymentStorageFailure rather than silently bypassing replay protection.
		$this->replay_database->fail_writes = true;
		$sig2                               = 'v1,' . $this->standard_signature( 'msg_durable_02', $timestamp, $body, $repo_secret );
		try {
			$verifier->verify( $this->standard_request( $body, 'msg_durable_02', $timestamp, $sig2 ), $policy );
			self::fail( 'Replay claim storage failure must fail closed.' );
		} catch ( DeploymentStorageFailure ) {
			$this->addToAssertionCount( 1 );
		}
		$this->replay_database->fail_writes = false;
		$this->replay_database->last_error  = '';

		// Missing $wpdb also fails closed.
		unset( $GLOBALS['wpdb'] );
		try {
			$verifier->verify( $this->standard_request( $body, 'msg_durable_02', $timestamp, $sig2 ), $policy );
			self::fail( 'Missing database connection must fail closed.' );
		} catch ( DeploymentStorageFailure ) {
			$this->addToAssertionCount( 1 );
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the isolated wp_options CAS lease database double after the missing-wpdb check.
		$GLOBALS['wpdb'] = $this->replay_database;
	}

	public function test_standard_webhooks_concurrent_atomic_claims_allow_only_one_winner(): void {
		$body        = '{"ref":"refs/heads/main"}';
		$id          = 'msg_concurrent_01';
		$timestamp   = (string) self::STANDARD_NOW;
		$repo_secret = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$sig         = 'v1,' . $this->standard_signature( $id, $timestamp, $body, $repo_secret );
		$policy      = $this->standard_policy();
		$verifier    = $this->verifier(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', $repo_secret ) ),
			static fn (): int => self::STANDARD_NOW
		);
		$request     = $this->standard_request( $body, $id, $timestamp, $sig );

		$nested_winner                        = false;
		$this->replay_database->before_insert = static function () use ( $verifier, $request, $policy, &$nested_winner ): void {
			$verifier->verify( $request, $policy );
			$nested_winner = true;
		};

		// Nested request wins INSERT IGNORE first; the outer concurrent request must fail with delivery_replayed.
		$this->assert_authentication_failed( fn () => $verifier->verify( $request, $policy ), 'delivery_replayed' );
		self::assertTrue( $nested_winner );
	}

	public function test_standard_webhooks_reclaims_expired_claim_atomically_and_prunes_expired_rows(): void {
		$now         = self::STANDARD_NOW;
		$body        = '{"ref":"refs/heads/main"}';
		$id          = 'msg_expire_01';
		$repo_secret = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$policy      = $this->standard_policy();
		$verifier    = $this->verifier(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', $repo_secret ) ),
			static function () use ( &$now ): int {
				return $now;
			}
		);

		$sig1 = 'v1,' . $this->standard_signature( $id, (string) $now, $body, $repo_secret );
		self::assertSame( array( 'repo' ), array_column( $verifier->verify( $this->standard_request( $body, $id, (string) $now, $sig1 ), $policy )->get_profiles(), 'id' ) );

		// At TTL - 1s the existing claim is still active and rejects replay.
		$now  = self::STANDARD_NOW + 659;
		$sig2 = 'v1,' . $this->standard_signature( $id, (string) $now, $body, $repo_secret );
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, $id, (string) $now, $sig2 ), $policy ), 'delivery_replayed' );

		// At TTL (+660s), the expired row is atomically reclaimed; a concurrent reclaim loser fails with delivery_replayed.
		$now            = self::STANDARD_NOW + 660;
		$expired_option = AtomicStorage::WEBHOOK_REPLAY_PREFIX . str_repeat( '1', 40 );
		$active_option  = AtomicStorage::WEBHOOK_REPLAY_PREFIX . str_repeat( '2', 40 );
		$this->replay_database->rows[ $expired_option ]  = array(
			'value'    => ( $now - 10 ) . '|' . str_repeat( 'a', 32 ),
			'autoload' => 'no',
		);
		$this->replay_database->rows[ $active_option ]   = array(
			'value'    => ( $now + 300 ) . '|' . str_repeat( 'b', 32 ),
			'autoload' => 'no',
		);
		$this->replay_database->rows['unrelated_option'] = array(
			'value'    => ( $now - 10 ) . '|' . str_repeat( 'c', 32 ),
			'autoload' => 'no',
		);

		$sig3                                 = 'v1,' . $this->standard_signature( $id, (string) $now, $body, $repo_secret );
		$reclaim_request                      = $this->standard_request( $body, $id, (string) $now, $sig3 );
		$concurrent_reclaim_won               = false;
		$this->replay_database->before_update = static function () use ( $verifier, $reclaim_request, $policy, &$concurrent_reclaim_won ): void {
			$verifier->verify( $reclaim_request, $policy );
			$concurrent_reclaim_won = true;
		};

		$this->assert_authentication_failed( fn () => $verifier->verify( $reclaim_request, $policy ), 'delivery_replayed' );
		self::assertTrue( $concurrent_reclaim_won );
		// Opportunistic sweep deleted the expired replay row while preserving active replay rows and unrelated options.
		self::assertArrayNotHasKey( $expired_option, $this->replay_database->rows );
		self::assertArrayHasKey( $active_option, $this->replay_database->rows );
		self::assertArrayHasKey( 'unrelated_option', $this->replay_database->rows );
	}

	public function test_standard_webhooks_expired_claim_pruned_before_cas_retries_insert_and_succeeds(): void {
		$now                                    = self::STANDARD_NOW;
		$option                                 = AtomicStorage::WEBHOOK_REPLAY_PREFIX . substr( hash( 'sha256', "gl\0msg_pruned_before_cas" ), 0, 40 );
		$this->replay_database->rows[ $option ] = array(
			'value'    => ( $now - 10 ) . '|' . str_repeat( 'd', 32 ),
			'autoload' => 'no',
		);

		// Simulate a concurrent pruner deleting the expired row after SELECT reads it and before CAS UPDATE runs.
		$pruned                               = 0;
		$this->replay_database->before_update = static function () use ( $now, &$pruned ): void {
			$pruned = AtomicStorage::prune_expired_option_leases( AtomicStorage::WEBHOOK_REPLAY_PREFIX, $now );
		};

		$claim = AtomicStorage::claim_option_lease( $option, 660, $now );
		self::assertSame( 1, $pruned );
		self::assertSame( 'claimed', $claim['status'] );
		self::assertIsString( $claim['lease'] );
		self::assertArrayHasKey( $option, $this->replay_database->rows );
		self::assertSame( $claim['lease'], $this->replay_database->rows[ $option ]['value'] );
		// A subsequent claim with the same key now sees the new active lease as contended.
		self::assertSame( 'contended', AtomicStorage::claim_option_lease( $option, 660, $now )['status'] );

		// Exercise the same expired-row-pruned-before-CAS race end-to-end through SignedWebhookVerifier.
		$body        = '{"ref":"refs/heads/main"}';
		$id          = 'msg_pruned_before_cas_verifier';
		$verifier_op = AtomicStorage::WEBHOOK_REPLAY_PREFIX . substr( hash( 'sha256', "gl\0" . $id ), 0, 40 );
		$repo_secret = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$policy      = $this->standard_policy();
		$verifier    = $this->verifier(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', $repo_secret ) ),
			static fn (): int => $now
		);
		$this->replay_database->rows[ $verifier_op ] = array(
			'value'    => ( $now - 5 ) . '|' . str_repeat( 'e', 32 ),
			'autoload' => 'no',
		);
		$this->replay_database->before_update        = static function () use ( $now ): void {
			AtomicStorage::prune_expired_option_leases( AtomicStorage::WEBHOOK_REPLAY_PREFIX, $now );
		};

		$sig     = 'v1,' . $this->standard_signature( $id, (string) $now, $body, $repo_secret );
		$request = $this->standard_request( $body, $id, (string) $now, $sig );
		self::assertSame( array( 'repo' ), array_column( $verifier->verify( $request, $policy )->get_profiles(), 'id' ) );
		$this->assert_authentication_failed( fn () => $verifier->verify( $request, $policy ), 'delivery_replayed' );
	}

	public function test_standard_webhooks_scoped_claim_release_deletes_only_its_own_token(): void {
		$now         = self::STANDARD_NOW;
		$body        = '{}';
		$id          = 'msg_scoped_release_01';
		$repo_secret = self::fixture_standard_secret( 'standard-webhook-key-00000000032', true );
		$policy      = $this->standard_policy();
		$verifier    = $this->verifier(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', $repo_secret ) ),
			static function () use ( &$now ): int {
				return $now;
			}
		);

		$sig1     = 'v1,' . $this->standard_signature( $id, (string) $now, $body, $repo_secret );
		$first    = $verifier->verify_with_claim( $this->standard_request( $body, $id, (string) $now, $sig1 ), $policy );
		$release1 = $first['release_claim'];
		self::assertNotNull( $release1 );

		// Advance past TTL so a second request claims the same key with a new token.
		$now      = self::STANDARD_NOW + 660;
		$sig2     = 'v1,' . $this->standard_signature( $id, (string) $now, $body, $repo_secret );
		$second   = $verifier->verify_with_claim( $this->standard_request( $body, $id, (string) $now, $sig2 ), $policy );
		$release2 = $second['release_claim'];
		self::assertNotNull( $release2 );

		// Request 1's stale release handle must NOT delete Request 2's active claim.
		self::assertFalse( $release1() );
		$this->assert_authentication_failed( fn () => $verifier->verify( $this->standard_request( $body, $id, (string) $now, $sig2 ), $policy ), 'delivery_replayed' );

		// Request 2's own release handle deletes its claim once, allowing a clean retry.
		self::assertTrue( $release2() );
		self::assertFalse( $release2(), 'Release handle must be one-shot.' );
		self::assertSame( array( 'repo' ), array_column( $verifier->verify( $this->standard_request( $body, $id, (string) $now, $sig2 ), $policy )->get_profiles(), 'id' ) );
	}

	public function test_raw_hmac_sha256_verifies_raw_hex_digest_strips_secret_and_sorts_matches(): void {
		$body      = "{\n\t\"ref\": \"refs/heads/main\",\n\t\"message\": \"Forgejo 🚀\"\n}";
		$policy    = $this->scheme_policy( 'fj', WebhookVerificationSchemePolicy::RAW_HMAC_SHA256, 'x-forgejo-signature', array( 'x-forgejo-signature' ) );
		$materials = array(
			'owner-profile'    => $this->profile( 'owner', 'owner', '' ),
			'repository-zeta'  => $this->profile( 'repository', 'owner/zeta', '2002' ),
			'repository-alpha' => $this->profile( 'repository', 'owner/alpha', '1001' ),
		);
		$request   = new WebhookRequest(
			ProviderCode::parse( 'fj' ),
			$body,
			array( 'X-Forgejo-Signature' => hash_hmac( 'sha256', $body, self::SECRET ) ),
			$policy->get_retained_headers()
		);

		$verification = $this->verifier( $materials )->verify( $request, $policy );

		self::assertSame( 'fj', $verification->get_provider()->value );
		self::assertSame(
			array( 'repository-alpha', 'repository-zeta', 'owner-profile' ),
			array_column( $verification->get_profiles(), 'id' )
		);
		foreach ( $verification->get_profiles() as $profile ) {
			self::assertArrayNotHasKey( 'secret', $profile );
			self::assertNotContains( self::SECRET, $profile );
		}
	}

	/** @param string|list<string>|null $signature */
	#[DataProvider( 'invalid_raw_hmac_provider' )]
	public function test_raw_hmac_sha256_rejects_missing_malformed_and_wrong_signatures_uniformly(
		string|array|null $signature,
		int $expected_secret_reads,
		string $reason
	): void {
		$policy  = $this->scheme_policy( 'fj', WebhookVerificationSchemePolicy::RAW_HMAC_SHA256, 'x-forgejo-signature', array( 'x-forgejo-signature' ) );
		$headers = array();
		if ( null !== $signature ) {
			$headers['X-Forgejo-Signature'] = $signature;
		}
		$calls    = 0;
		$secrets  = $this->counting_secrets( array( 'profile-one' => $this->profile() ), $calls );
		$verifier = new SignedWebhookVerifier( $secrets );
		$request  = new WebhookRequest( ProviderCode::parse( 'fj' ), '{}', $headers, $policy->get_retained_headers() );

		$this->assert_authentication_failed( fn () => $verifier->verify( $request, $policy ), $reason );
		self::assertSame( $expected_secret_reads, $calls );
	}

	/** @return iterable<string, array{string|list<string>|null, int, string}> */
	public static function invalid_raw_hmac_provider(): iterable {
		yield 'missing' => array( null, 0, 'signature_missing' );
		yield 'hub-prefixed digest' => array( 'sha256=' . hash_hmac( 'sha256', '{}', self::SECRET ), 0, 'signature_malformed' );
		yield 'uppercase hex' => array( strtoupper( hash_hmac( 'sha256', '{}', self::SECRET ) ), 0, 'signature_malformed' );
		yield 'too short' => array( str_repeat( 'a', 63 ), 0, 'signature_malformed' );
		yield 'too long' => array( str_repeat( 'a', 65 ), 0, 'signature_malformed' );
		yield 'non-hex characters' => array( str_repeat( 'g', 64 ), 0, 'signature_malformed' );
		yield 'whitespace padded' => array( ' ' . hash_hmac( 'sha256', '{}', self::SECRET ) . ' ', 0, 'signature_malformed' );
		yield 'duplicate raw headers' => array(
			array( hash_hmac( 'sha256', '{}', self::SECRET ), hash_hmac( 'sha256', '{}', self::SECRET ) ),
			0,
			'signature_malformed',
		);
		yield 'wrong digest' => array( str_repeat( '0', 64 ), 1, 'signature_mismatch' );
	}

	public function test_shared_token_verifies_exact_secret_strips_secret_and_sorts_matches(): void {
		$policy    = $this->scheme_policy( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN, 'x-gitlab-token', array( 'x-gitlab-token' ) );
		$materials = array(
			'owner-profile'    => $this->profile( 'owner', 'group', '' ),
			'repository-zeta'  => $this->profile( 'repository', 'group/zeta', '2002' ),
			'repository-alpha' => $this->profile( 'repository', 'group/alpha', '1001' ),
		);
		$request   = new WebhookRequest(
			ProviderCode::parse( 'gl' ),
			'{"object_kind":"push"}',
			array( 'X-Gitlab-Token' => self::SECRET ),
			$policy->get_retained_headers()
		);

		$verification = $this->verifier( $materials )->verify( $request, $policy );

		self::assertSame( 'gl', $verification->get_provider()->value );
		self::assertSame(
			array( 'repository-alpha', 'repository-zeta', 'owner-profile' ),
			array_column( $verification->get_profiles(), 'id' )
		);
		foreach ( $verification->get_profiles() as $profile ) {
			self::assertArrayNotHasKey( 'secret', $profile );
			self::assertNotContains( self::SECRET, $profile );
		}
	}

	public function test_shared_token_matches_constant_profile_and_distinct_secret_lengths(): void {
		$long_secret = str_repeat( 'gitlab-shared-token-', 4 );
		$policy      = $this->scheme_policy( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN, 'x-gitlab-token', array( 'x-gitlab-token' ) );
		$materials   = array(
			'other-short'                 => $this->profile( 'repository', 'group/other', '10', self::SECRET ),
			SecretsFile::CONSTANT_PROFILE => $this->profile( 'owner', 'group', '', $long_secret ),
		);
		$request     = new WebhookRequest(
			ProviderCode::parse( 'gl' ),
			'{"object_kind":"push"}',
			array( 'X-Gitlab-Token' => $long_secret ),
			$policy->get_retained_headers()
		);

		$verification = $this->verifier( $materials )->verify( $request, $policy );

		self::assertSame( array( SecretsFile::CONSTANT_PROFILE ), array_column( $verification->get_profiles(), 'id' ) );
	}

	public function test_shared_token_enforces_256_byte_header_and_verifier_boundary(): void {
		$max_token = str_repeat( 't', 256 );
		$policy    = $this->scheme_policy( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN, 'x-gitlab-token', array( 'x-gitlab-token' ) );
		$materials = array(
			'profile-max' => $this->profile( 'repository', 'group/repo', '100', $max_token ),
		);
		$request   = new WebhookRequest(
			ProviderCode::parse( 'gl' ),
			'{"object_kind":"push"}',
			array( 'X-Gitlab-Token' => $max_token ),
			$policy->get_retained_headers()
		);

		$verification = $this->verifier( $materials )->verify( $request, $policy );
		self::assertSame( array( 'profile-max' ), array_column( $verification->get_profiles(), 'id' ) );

		// A 257-byte custom header fails closed at WebhookRequest's 256-byte per-header limit.
		$rejected_at_request = false;
		try {
			new WebhookRequest(
				ProviderCode::parse( 'gl' ),
				'{}',
				array( 'X-Gitlab-Token' => $max_token . 'x' ),
				$policy->get_retained_headers()
			);
		} catch ( \InvalidArgumentException ) {
			$rejected_at_request = true;
		}
		self::assertTrue( $rejected_at_request );

		// Even when a wider header slot reaches the verifier directly, SignedWebhookVerifier enforces the 256-byte cap and rejects whitespace-only >=32-byte tokens before reading secrets.
		$wide_policy = $this->scheme_policy( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN, 'webhook-signature', array( 'webhook-signature' ) );
		foreach ( array(
			'over 256 bytes'         => $max_token . 'x',
			'32 ASCII spaces only'   => str_repeat( ' ', 32 ),
			'spaces and tabs >=32 B' => str_repeat( " \t", 20 ),
		) as $label => $bad_token ) {
			$calls   = 0;
			$secrets = $this->counting_secrets( $materials, $calls );
			$wide    = new WebhookRequest(
				ProviderCode::parse( 'gl' ),
				'{}',
				array( 'webhook-signature' => $bad_token ),
				$wide_policy->get_retained_headers()
			);
			$this->assert_authentication_failed( fn () => ( new SignedWebhookVerifier( $secrets ) )->verify( $wide, $wide_policy ), 'signature_malformed' );
			self::assertSame( 0, $calls, $label );
		}
	}

	/** @param string|list<string>|null $token */
	#[DataProvider( 'invalid_shared_token_provider' )]
	public function test_shared_token_rejects_missing_malformed_and_wrong_tokens_uniformly(
		string|array|null $token,
		int $expected_secret_reads,
		string $reason
	): void {
		$policy  = $this->scheme_policy( 'gl', WebhookVerificationSchemePolicy::SHARED_TOKEN, 'x-gitlab-token', array( 'x-gitlab-token' ) );
		$headers = array();
		if ( null !== $token ) {
			$headers['X-Gitlab-Token'] = $token;
		}
		$calls    = 0;
		$secrets  = $this->counting_secrets( array( 'profile-one' => $this->profile() ), $calls );
		$verifier = new SignedWebhookVerifier( $secrets );
		$request  = new WebhookRequest( ProviderCode::parse( 'gl' ), '{}', $headers, $policy->get_retained_headers() );

		$this->assert_authentication_failed( fn () => $verifier->verify( $request, $policy ), $reason );
		self::assertSame( $expected_secret_reads, $calls );
	}

	/** @return iterable<string, array{string|list<string>|null, int, string}> */
	public static function invalid_shared_token_provider(): iterable {
		yield 'missing' => array( null, 0, 'signature_missing' );
		yield 'too short' => array( str_repeat( 'a', 31 ), 0, 'signature_malformed' );
		yield 'control character newline' => array( self::SECRET . "\n", 0, 'signature_malformed' );
		yield 'control character nul' => array( self::SECRET . "\0", 0, 'signature_malformed' );
		yield 'duplicate raw headers' => array( array( self::SECRET, self::SECRET ), 0, 'signature_malformed' );
		yield 'wrong same-length token' => array( str_repeat( 'x', strlen( self::SECRET ) ), 1, 'signature_mismatch' );
		yield 'wrong different-length token' => array( str_repeat( 'y', 64 ), 1, 'signature_mismatch' );
	}

	public function test_sensitive_parameter_annotations_cover_secret_and_material_helpers(): void {
		$profile_params = ( new \ReflectionMethod( SignedWebhookVerifier::class, 'profile' ) )->getParameters();
		self::assertNotEmpty( $profile_params[1]->getAttributes( \SensitiveParameter::class ) );

		$decode_params = ( new \ReflectionMethod( SignedWebhookVerifier::class, 'decode_standard_webhooks_secret' ) )->getParameters();
		self::assertNotEmpty( $decode_params[0]->getAttributes( \SensitiveParameter::class ) );
	}

	#[DataProvider( 'unsupported_scheme_provider' )]
	public function test_unknown_or_throwing_declared_scheme_fails_closed_before_secret_reads( ?string $scheme ): void {
		$policy  = $this->scheme_policy( 'gl', $scheme, 'webhook-signature', self::STANDARD_HEADERS );
		$calls   = 0;
		$secrets = $this->counting_secrets(
			array( 'repo' => $this->profile( 'repository', 'group/repo', '100', self::fixture_standard_secret( 'standard-webhook-key-00000000032', true ) ) ),
			$calls
		);
		$v       = new SignedWebhookVerifier( $secrets, static fn (): int => self::STANDARD_NOW );
		$request = new WebhookRequest( ProviderCode::parse( 'gl' ), '{}', array(), $policy->get_retained_headers() );

		$this->assert_authentication_failed( fn () => $v->verify( $request, $policy ), 'verification_scheme_unsupported' );
		self::assertSame( 0, $calls );
	}

	/** @return iterable<string, array{?string}> */
	public static function unsupported_scheme_provider(): iterable {
		yield 'unsupported hmac-sha512' => array( 'hmac-sha512' );
		yield 'unknown scheme' => array( 'rsa-sha256' );
		yield 'uppercase scheme' => array( 'STANDARD-WEBHOOKS' );
		yield 'empty scheme' => array( '' );
		yield 'throwing policy' => array( null );
	}

	/**
	 * @param array<int|string, array<string, mixed>>|null $profiles
	 * @param (callable(): int)|null                       $clock
	 * @param (callable(string, string, int): bool)|null   $replay_guard
	 */
	private function verifier(
		?array $profiles = null,
		?callable $clock = null,
		?callable $replay_guard = null
	): SignedWebhookVerifier {
		$profiles ??= array( 'profile-one' => $this->profile() );
		$secrets    = $this->createMock( SecretsFile::class );
		$secrets->method( 'webhook_materials' )->willReturn( $profiles );

		return new SignedWebhookVerifier( $secrets, $clock, $replay_guard );
	}

	/** @param array<string, array<string, mixed>> $profiles */
	private function counting_secrets( array $profiles, int &$calls ): SecretsFile {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'webhook_materials' )->willReturnCallback(
			static function () use ( $profiles, &$calls ): array {
				++$calls;

				return $profiles;
			}
		);

		return $secrets;
	}

	private function standard_policy(): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		return $this->scheme_policy( 'gl', WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS, 'webhook-signature', self::STANDARD_HEADERS );
	}

	/** @param list<string> $retained_headers */
	private function scheme_policy(
		string $provider,
		?string $scheme,
		string $signature_header,
		array $retained_headers
	): ProviderWebhookPolicy&WebhookVerificationSchemePolicy {
		return new class( $provider, $scheme, $signature_header, $retained_headers ) implements ProviderWebhookPolicy, WebhookVerificationSchemePolicy {
			/** @param list<string> $retained_headers */
			public function __construct(
				private string $provider,
				private ?string $scheme,
				private string $signature_header,
				private array $retained_headers
			) {
			}

			public function get_provider(): ProviderCode {
				return ProviderCode::parse( $this->provider );
			}

			public function get_retained_headers(): array {
				return $this->retained_headers;
			}

			public function get_signature_header(): string {
				return $this->signature_header;
			}

			public function get_verification_scheme(): string {
				if ( null === $this->scheme ) {
					throw new \RuntimeException( 'Scheme lookup failed.' );
				}

				return $this->scheme;
			}

			public function normalize_webhook( array $metadata, mixed $secret ): array {
				unset( $metadata, $secret );

				return array(
					'label'        => '',
					'scope'        => 'repository',
					'target'       => '',
					'authority_id' => '',
					'secret'       => '',
				);
			}

			public function get_constant_names(): array {
				return array();
			}

			public function repository_webhook_settings_url( string $locator ): ?string {
				unset( $locator );

				return null;
			}

			public function webhook_from_constants( array $constants ): ?array {
				unset( $constants );

				return null;
			}

			public function authorize_webhook( SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
				unset( $verification, $repository_authority_id, $repository );

				return true;
			}

			public function repository_target_matches( string $target, string $repository_locator ): bool {
				return 0 === strcasecmp( $target, $repository_locator );
			}
		};
	}

	private static function fixture_standard_secret( string $raw_bytes, bool $with_prefix ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Build deterministic synthetic test signing keys at runtime.
		$encoded = base64_encode( $raw_bytes );

		return $with_prefix ? 'whsec_' . $encoded : $encoded;
	}

	private function standard_signature( string $webhook_id, string $timestamp, string $body, string $secret ): string {
		$encoded = str_starts_with( $secret, 'whsec_' ) ? substr( $secret, 6 ) : $secret;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode test signing fixture key.
		$raw_key = base64_decode( $encoded, true );
		self::assertIsString( $raw_key );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Standard Webhooks v1 signature fixture.
		return base64_encode( hash_hmac( 'sha256', $webhook_id . '.' . $timestamp . '.' . $body, $raw_key, true ) );
	}

	private function standard_request(
		string $body,
		string $webhook_id,
		string $timestamp,
		string $signature_header,
		string $provider = 'gl'
	): WebhookRequest {
		return new WebhookRequest(
			ProviderCode::parse( $provider ),
			$body,
			array(
				'webhook-id'        => $webhook_id,
				'webhook-timestamp' => $timestamp,
				'webhook-signature' => $signature_header,
			),
			self::STANDARD_HEADERS
		);
	}

	private function request( string $body ): WebhookRequest {
		$policy = new GitHubWebhookPolicy();

		return new WebhookRequest(
			ProviderCode::parse( 'gh' ),
			$body,
			array( 'X-Hub-Signature-256' => 'sha256=' . hash_hmac( 'sha256', $body, self::SECRET ) ),
			$policy->get_retained_headers()
		);
	}

	/** @return array<string, mixed> */
	private function profile(
		string $scope = 'repository',
		string $target = 'owner/repository',
		string $authority_id = 'authority-1001',
		string $secret = self::SECRET
	): array {
		return array(
			'scope'        => $scope,
			'target'       => $target,
			'authority_id' => $authority_id,
			'secret'       => $secret,
		);
	}

	private function assert_authentication_failed( callable $callback, ?string $reason = null ): void {
		try {
			$callback();
			self::fail( 'Webhook verification should fail closed.' );
		} catch ( WebhookRejected $exception ) {
			self::assertSame( 401, $exception->get_status_code() );
			if ( null !== $reason ) {
				self::assertSame( $reason, $exception->get_reason() );
			}
			self::assertSame( 'Webhook authentication failed.', $exception->getMessage() );
		}
	}
}
