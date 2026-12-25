<?php
/**
 * Schema-v2 canonical policy characterization tests for SecretsFile.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Native temporary files exercise the authenticated encrypted-sidecar contract.

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\PackageBlueprint;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\SignedWebhookVerification;
use RAN\RepositoryProvider\WebhookRejected;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\Secrets\EncryptedSecretsEnvelopeCodec;
use RAN\Secrets\EncryptedSecretsStore;
use RAN\Secrets\PrivateLocationCandidateResolver;
use RAN\Secrets\SecretsDocumentCodec;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsRuntimeAvailability;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Secrets\SiteKeyStore;
use RAN\Webhook\SignedWebhookVerifier;
use RuntimeException;

/**
 * Proves schema-v2 structural validation and exact provider-policy boundaries.
 *
 * Secret values are reduced to booleans at the instrumentation boundary so a
 * failed assertion cannot print them.
 */
final class SecretsFileCanonicalPolicyCharacterizationTest extends TestCase {

	private string $directory;
	private string $path;
	private InMemorySiteKeyStore $key_store;
	private EncryptedSecretsEnvelopeCodec $codec;
	private CanonicalPolicyCallRecorder $calls;
	private ProviderSecretPolicyCatalog $policies;
	private SecretsFile $secrets;

	/** @var list<string> */
	private array $extra_paths = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		$this->directory   = sys_get_temp_dir() . '/ran-booster-canonical-policy-' . bin2hex( random_bytes( 8 ) );
		$this->path        = $this->directory . '/ran-booster-store.json';
		$this->extra_paths = array();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
		$this->key_store = new InMemorySiteKeyStore( $this->path );
		$this->codec     = new EncryptedSecretsEnvelopeCodec();
		$this->calls     = new CanonicalPolicyCallRecorder( $this->path . '.lock' );
		$this->policies  = $this->catalog( $this->calls );
		$this->secrets   = $this->new_secrets( array(), $this->policies );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		foreach ( array_merge( array( $this->path ), $this->extra_paths ) as $path ) {
			$this->remove_store_files( $path );
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
			rmdir( $this->directory );
		}

		parent::tearDown();
	}

	#[DataProvider( 'mutation_result_cases' )]
	public function test_mutation_preserves_result_and_optional_write_flag( mixed $result, mixed $write, bool $include_flag ): void {
		$this->seed_representative_document();
		$before = hash_file( 'sha256', $this->path );
		$calls  = 0;
		$actual = $this->new_store()->mutate(
			static function ( array $document ) use ( $result, $write, $include_flag, &$calls ): array {
				++$calls;
				return $include_flag ? array( $document, $result, $write ) : array( $document, $result );
			}
		);

		self::assertSame( $result, $actual );
		self::assertSame( 1, $calls );
		self::assertSame( ! $include_flag || true === $write, hash_file( 'sha256', $this->path ) !== $before );
		self::assertTrue( $this->secrets->has_healthy_managed_storage() );
	}

	/** @return iterable<string, array{mixed, mixed, bool}> */
	public static function mutation_result_cases(): iterable {
		foreach ( array(
			'false'  => false,
			'null'   => null,
			'list'   => array( 'synthetic-id' ),
			'scalar' => 'synthetic-id',
		) as $name => $result ) {
			yield $name . '-default-write' => array( $result, null, false );
			yield $name . '-write' => array( $result, true, true );
			yield $name . '-no-write' => array( $result, false, true );
			// Deliberately probe the runtime null-slot behavior beyond the bool-only PHPDoc contract.
			yield $name . '-null-write' => array( $result, null, true );
		}
	}

	public function test_deleting_a_missing_credential_returns_false_without_rewriting_storage(): void {
		$this->seed_representative_document();
		$before = hash_file( 'sha256', $this->path );
		$this->calls->reset();

		self::assertFalse( $this->secrets->delete_credential( 'alpha', 'missing-credential' ) );
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
		self::assertTrue( $this->secrets->has_healthy_managed_storage() );
		$this->assert_unlocked_policy_calls( array() );
	}

	#[DataProvider( 'replacement_failure_cases' )]
	public function test_failed_mutation_preserves_existing_storage_or_removes_the_new_key( bool $existing ): void {
		if ( $existing ) {
			$this->seed_representative_document();
		}
		$before = $existing ? hash_file( 'sha256', $this->path ) : null;
		$failed = $this->secrets_mock_for_replace_file();
		$failed->expects( self::once() )->method( 'replace_file' )->willReturn( false );

		self::assert_throws(
			SecretsStorageUnavailable::class,
			fn (): string => $failed->save_credential( 'alpha', 'failed-credential', $this->credential_metadata( 'Failed credential' ), 'synthetic-failed-value' ),
			'A failed replacement must not return a credential ID.'
		);

		self::assertSame( $existing, is_file( $this->path ) );
		self::assertSame( $existing, null !== $this->key_store->load( false ) );
		if ( $existing ) {
			self::assertSame( $before, hash_file( 'sha256', $this->path ) );
			self::assertTrue( $this->secrets->has_healthy_managed_storage() );
		}
	}

	public function test_failed_replacement_readback_restores_the_previous_ciphertext(): void {
		$this->seed_representative_document();
		$before       = hash_file( 'sha256', $this->path );
		$replacements = 0;
		$failed       = $this->secrets_mock_for_replace_file();
		$failed->expects( self::exactly( 2 ) )->method( 'replace_file' )->willReturnCallback(
			static function ( string $source, string $destination ) use ( &$replacements ): bool {
				++$replacements;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replace only disposable fixture ciphertext to exercise production readback rollback.
				$replaced = rename( $source, $destination );
				if ( $replaced && 1 === $replacements ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Corrupt only the newly replaced disposable fixture ciphertext before production readback.
					self::assertNotFalse( file_put_contents( $destination, 'invalid synthetic envelope' ) );
				}
				return $replaced;
			}
		);

		self::assert_throws(
			SecretsStorageUnavailable::class,
			fn (): string => $failed->save_credential( 'alpha', 'failed-credential', $this->credential_metadata( 'Failed credential' ), 'synthetic-failed-value' ),
			'A failed readback must not return a credential ID.'
		);

		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
		self::assertTrue( $this->secrets->has_healthy_managed_storage() );
	}

	/** @return iterable<string, array{bool}> */
	public static function replacement_failure_cases(): iterable {
		yield 'first write' => array( false );
		yield 'replacement' => array( true );
	}

	public function test_structural_storage_reads_never_invoke_provider_policy(): void {
		$this->seed_representative_document();

		$operations = array(
			'managed-storage readiness' => function (): void {
				$this->secrets->assert_managed_storage_ready();
			},
			'healthy-storage check'     => fn (): bool => $this->secrets->has_healthy_managed_storage(),
			'storage verification'      => fn (): bool => $this->secrets->verify_and_secure(),
			'deletion preflight'        => function (): void {
				$this->secrets->assert_managed_storage_deletable();
			},
		);

		foreach ( $operations as $label => $operation ) {
			$this->calls->reset();
			$operation();
			$this->assert_unlocked_policy_calls( array(), message: $label );
		}
	}

	public function test_display_reads_use_only_the_requested_constant_overlay(): void {
		$this->seed_representative_document();
		$this->calls->reset();

		self::assertArrayHasKey( 'alpha-credential', $this->secrets->credential_profiles( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );

		$this->calls->reset();
		self::assertCount( 2, $this->secrets->webhook_profiles( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array() );
	}

	public function test_exact_credential_read_revalidates_only_the_selected_record_outside_lock(): void {
		$this->seed_representative_document();
		$this->calls->reset();

		$material = $this->secrets->credential_material( 'alpha', 'alpha-credential' );
		self::assertNotNull( $material );
		self::assertSame( 'file', $material['source'] );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ) );

		$this->calls->reset();
		self::assertNull( $this->secrets->credential_material( 'alpha', 'missing-credential' ) );
		self::assertSame( array(), $this->calls->counts() );
	}

	public function test_credential_availability_check_preserves_exact_default_constant_expiry_and_policy_drift_semantics(): void {
		$this->seed_representative_document();
		$this->calls->reset();

		self::assertTrue( $this->secrets->has_available_credential( 'alpha', 'alpha-credential' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ) );

		$this->calls->reset();
		self::assertFalse( $this->secrets->has_available_credential( 'alpha', 'missing-credential' ) );
		self::assertSame( array(), $this->calls->counts() );

		$this->calls->reset();
		self::assertFalse( $this->secrets->has_available_credential( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );

		$this->secrets->save_credential(
			'alpha',
			'expired-credential',
			$this->credential_metadata(
				'Expired credential',
				array(
					'self_destruct' => true,
					'destroy_on'    => '2020-01-01',
				)
			),
			'synthetic-expired-value'
		);
		$this->calls->reset();
		self::assertFalse( $this->secrets->has_available_credential( 'alpha', 'expired-credential' ) );
		self::assertSame( array(), $this->calls->counts() );

		$this->secrets->save_credential( 'alpha', 'another-credential', $this->credential_metadata( 'Another credential' ), 'synthetic-another-value' );
		$this->calls->reset();
		self::assertFalse( $this->secrets->has_available_credential( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );
		self::assertTrue( $this->secrets->has_available_credential( 'alpha', 'alpha-credential' ) );
		self::assertTrue( $this->secrets->has_available_credential( 'alpha', 'another-credential' ) );

		$key_loads        = 0;
		$spy_store        = new class( $this->key_store, $key_loads ) extends SiteKeyStore {
			/** @param int $loads */
			public function __construct(
				private InMemorySiteKeyStore $inner,
				private int &$loads
			) {
			}

			public function load( bool $repair_autoload = true ): ?string {
				++$this->loads;
				return $this->inner->load( $repair_autoload );
			}
		};
		$constant_secrets = new SecretsFile(
			$this->path,
			array( 'RAN_BOOSTER_ALPHA_TOKEN' => 'synthetic-alpha-overlay-value' ),
			$this->policies,
			$spy_store,
			$this->codec
		);
		$this->calls->reset();
		self::assertTrue( $constant_secrets->has_available_credential( 'alpha', SecretsFile::CONSTANT_PROFILE ) );
		self::assertTrue( $constant_secrets->has_available_credential( 'alpha' ) );
		self::assertSame( 0, $key_loads );
		$this->assert_unlocked_policy_calls(
			array(
				'alpha:credential:constants' => 2,
				'alpha:credential:normalize' => 2,
			)
		);

		$before                  = hash_file( 'sha256', $this->path );
		[$drifted, $drift_calls] = $this->single_provider_secrets( 'alpha', credential: true, reject_stored_material: true );
		self::assert_runtime_failure( fn (): bool => $drifted->has_available_credential( 'alpha', 'alpha-credential' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ), $drift_calls );
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
	}

	public function test_provider_bound_store_cannot_select_or_enumerate_another_provider(): void {
		$this->seed_representative_document();
		$store    = $this->secrets->credentials_for( 'alpha' );
		$material = $store->credential_material( 'alpha-credential' );
		$profiles = $store->credential_profiles();

		self::assertSame( 'alpha', $material['provider'] ?? null );
		self::assertNull( $store->credential_material() );
		self::assertNull( $store->credential_material( 'beta-credential' ) );
		self::assertSame( array( 'alpha-credential' ), array_keys( $profiles ) );
		self::assertArrayNotHasKey( 'secret', $profiles['alpha-credential'] );
	}

	public function test_default_credential_does_not_fall_back_to_sole_stored_or_temporary_credential(): void {
		$this->seed_representative_document();
		$this->calls->reset();

		self::assertNull( $this->secrets->credential_material( 'alpha' ) );
		self::assertNull( $this->secrets->credential_material( 'alpha', '' ) );
		self::assertNull( $this->secrets->credential_material( 'alpha', '   ' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 3 ) );

		$this->secrets->with_temporary_credential(
			'alpha',
			$this->credential_metadata( 'Temporary credential' ),
			'synthetic-temporary-value',
			function ( string $temporary_id ): void {
				self::assertNull( $this->secrets->credential_material( 'alpha' ) );
				$temporary = $this->secrets->credential_material( 'alpha', $temporary_id );
				self::assertNotNull( $temporary );
				self::assertSame( $temporary_id, $temporary['id'] );
				self::assertSame( 'temporary', $temporary['source'] );
			}
		);

		$sole_explicit = $this->secrets->credential_material( 'alpha', 'alpha-credential' );
		self::assertNotNull( $sole_explicit );
		self::assertSame( 'alpha-credential', $sole_explicit['id'] );
		self::assertSame( 'synthetic-alpha-value', $sole_explicit['secret'] );
	}

	public function test_explicit_credentials_still_resolve_with_multiple_stored_records_while_null_returns_null(): void {
		$this->seed_representative_document();
		$this->secrets->save_credential( 'alpha', 'another-credential', $this->credential_metadata( 'Another credential' ), 'synthetic-another-value' );
		$this->calls->reset();

		self::assertNull( $this->secrets->credential_material( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );

		$first  = $this->secrets->credential_material( 'alpha', 'alpha-credential' );
		$second = $this->secrets->credential_material( 'alpha', 'another-credential' );
		self::assertSame( 'alpha-credential', $first['id'] ?? null );
		self::assertSame( 'synthetic-alpha-value', $first['secret'] ?? null );
		self::assertSame( 'another-credential', $second['id'] ?? null );
		self::assertSame( 'synthetic-another-value', $second['secret'] ?? null );
	}

	public function test_default_constant_credential_precedes_stored_material_without_stored_policy_callbacks(): void {
		$this->seed_representative_document();
		$before        = hash_file( 'sha256', $this->path );
		$this->secrets = $this->new_secrets( array( 'RAN_BOOSTER_ALPHA_TOKEN' => 'synthetic-alpha-overlay-value' ), $this->policies );
		$this->calls->reset();

		$material = $this->secrets->credential_material( 'alpha' );
		self::assertNotNull( $material );
		self::assertSame( SecretsFile::CONSTANT_PROFILE, $material['id'] );
		self::assertSame( 'constant', $material['source'] );
		self::assertSame( 'synthetic-alpha-overlay-value', $material['secret'] );
		$this->assert_unlocked_policy_calls(
			array(
				'alpha:credential:constants' => 1,
				'alpha:credential:normalize' => 1,
			)
		);
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
	}

	public function test_requested_webhook_read_revalidates_only_its_bounded_candidates_outside_lock(): void {
		$this->seed_representative_document();
		$this->calls->reset();

		self::assertCount( 2, $this->secrets->webhook_materials( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:webhook:normalize' => 2 ) );
	}

	#[DataProvider( 'replace_normalization_cases' )]
	public function test_replace_normalizes_only_the_changed_record_outside_lock( string $kind, string $id, string $label ): void {
		$this->seed_representative_document();
		$this->calls->reset();

		$this->save_alpha_record( $this->secrets, $kind, $id, $label, null );

		$this->assert_unlocked_policy_calls( array( 'alpha:' . $kind . ':normalize' => 1 ) );
		self::assertTrue( $this->calls->all_normalizations_saw_plaintext() );
	}

	/** @return array<string, array{string, string, string}> */
	public static function replace_normalization_cases(): array {
		return array(
			'credential' => array( 'credential', 'alpha-credential', 'Alpha credential renamed' ),
			'webhook'    => array( 'webhook', 'alpha-owner-one', 'Alpha owner renamed' ),
		);
	}

	public function test_empty_reads_call_only_the_requested_overlay_policy_and_do_not_create_storage(): void {
		$this->calls->reset();

		self::assertSame( array(), $this->secrets->credential_profiles( 'alpha' ) );
		self::assertSame( array(), $this->secrets->webhook_profiles( 'alpha' ) );
		self::assertFalse( $this->secrets->verify_and_secure() );
		self::assertFalse( $this->secrets->has_healthy_managed_storage() );

		self::assertSame( array( 'alpha:credential:constants' => 1 ), $this->calls->counts() );
		self::assertTrue( $this->calls->all_events_ran_outside_lock() );
		self::assertFileDoesNotExist( $this->path );
		self::assertFileDoesNotExist( $this->path . '.lock' );
	}

	public function test_maximum_webhook_candidate_read_revalidates_sixteen_requested_records_outside_lock(): void {
		$this->save_alpha_webhooks( SecretsFile::DEFAULT_WEBHOOK_PROFILES );
		$this->calls->reset();

		self::assertCount( SecretsFile::DEFAULT_WEBHOOK_PROFILES, $this->secrets->webhook_materials( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:webhook:normalize' => SecretsFile::DEFAULT_WEBHOOK_PROFILES ) );
		self::assertSame( SecretsFile::DEFAULT_WEBHOOK_PROFILES, $this->calls->normalizations_outside_lock() );
	}

	public function test_ceiling_webhook_candidate_read_is_sixty_four_saved_records_without_constants(): void {
		$this->secrets = $this->new_secrets(
			array(
				'RAN_BOOSTER_MAX_WEBHOOK_SECRETS'  => SecretsFile::MAXIMUM_WEBHOOK_PROFILES,
				'RAN_BOOSTER_ALPHA_WEBHOOK_SECRET' => str_repeat( 'w', 32 ),
			),
			$this->policies
		);
		$this->save_alpha_webhooks( SecretsFile::MAXIMUM_WEBHOOK_PROFILES );
		$this->calls->reset();

		$materials = $this->secrets->webhook_materials( 'alpha' );

		self::assertCount( SecretsFile::MAXIMUM_WEBHOOK_PROFILES, $materials, 'Webhook secrets are never read from wp-config constants; the ceiling is 64 saved records.' );
		self::assertArrayNotHasKey( SecretsFile::CONSTANT_PROFILE, $materials );
		self::assertSame( array( 'alpha:webhook:normalize' => SecretsFile::MAXIMUM_WEBHOOK_PROFILES ), $this->calls->counts() );
	}

	public function test_over_limit_webhook_candidate_read_refuses_before_any_provider_policy_runs(): void {
		$constant      = array( 'RAN_BOOSTER_ALPHA_WEBHOOK_SECRET' => str_repeat( 'w', 32 ) );
		$this->secrets = $this->new_secrets( $constant + array( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' => 20 ), $this->policies );
		$this->save_alpha_webhooks( 20 );

		// The limit falls back to 16 and the upgraded policy would reject every stored record.
		[$lowered, $drift_calls] = $this->single_provider_secrets(
			'alpha',
			credential: true,
			webhook: true,
			reject_stored_material: true,
			constants: $constant
		);

		$failure = self::assert_throws(
			InvalidWebhookInput::class,
			static fn (): array => $lowered->webhook_materials( 'alpha', intake: true ),
			'An over-limit intake candidate set must be refused.'
		);
		self::assertSame( InvalidWebhookInput::CAPACITY, $failure->reason );
		self::assertSame( SecretsFile::DEFAULT_WEBHOOK_PROFILES, $failure->limit );
		self::assertSame( array(), $drift_calls->counts(), 'No provider policy, including the constant overlay, runs for an over-limit set.' );

		$policy    = new RecordingWebhookPolicy( 'alpha', $drift_calls, true );
		$request   = new WebhookRequest( ProviderCode::parse( 'alpha' ), '{}', array( 'x-fixture-signature' => 'sha256=' . str_repeat( 'a', 64 ) ), $policy->get_retained_headers() );
		$rejection = self::assert_throws(
			WebhookRejected::class,
			static fn (): SignedWebhookVerification => ( new SignedWebhookVerifier( $lowered ) )->verify( $request, $policy ),
			'Verification must fail closed above the limit.'
		);
		self::assertSame( 'profiles_over_limit', $rejection->get_reason(), 'The limit outranks secret_store_unavailable from rejected stored material.' );
		self::assertSame( 401, $rejection->get_status_code() );
		self::assertSame( array(), $drift_calls->counts() );

		// Management readers are not intake: they still normalize and resolve every saved profile.
		$this->calls->reset();
		self::assertCount( 20, $this->new_secrets( $constant, $this->policies )->webhook_materials( 'alpha' ) );
		self::assertSame( array( 'alpha:webhook:normalize' => 20 ), $this->calls->counts() );
	}

	public function test_constant_overlays_receive_only_requested_declared_names_outside_the_lock_and_never_persist(): void {
		$this->seed_representative_document();
		$before = hash_file( 'sha256', $this->path );
		self::assertIsString( $before );

		$this->secrets = $this->new_secrets(
			array(
				'RAN_BOOSTER_ALPHA_TOKEN'          => 'synthetic-alpha-overlay-value',
				'RAN_BOOSTER_ALPHA_UNUSED'         => 'synthetic-alpha-unused-value',
				'RAN_BOOSTER_ALPHA_WEBHOOK_SECRET' => str_repeat( 'w', 32 ),
				'RAN_BOOSTER_BETA_TOKEN'           => 'synthetic-beta-overlay-value',
				'RAN_BOOSTER_UNDECLARED'           => 'synthetic-undeclared-overlay-value',
			),
			$this->policies
		);

		$this->calls->reset();
		$material = $this->secrets->credential_material( 'alpha', SecretsFile::CONSTANT_PROFILE );
		self::assertNotNull( $material );
		self::assertSame( 'constant', $material['source'] );
		self::assertSame(
			array(
				'alpha:credential:constants' => 1,
				'alpha:credential:normalize' => 1,
			),
			$this->calls->counts()
		);
		self::assertSame( array( 'RAN_BOOSTER_ALPHA_TOKEN', 'RAN_BOOSTER_ALPHA_UNUSED' ), $this->calls->constant_names( 'alpha', 'credential' ) );
		self::assertTrue( $this->calls->all_events_ran_outside_lock() );

		$this->calls->reset();
		self::assertFalse(
			array_key_exists( SecretsFile::CONSTANT_PROFILE, $this->secrets->webhook_materials( 'alpha' ) ),
			'Webhook secrets are intentionally unsupported in wp-config constants.'
		);
		$this->assert_unlocked_policy_calls( array( 'alpha:webhook:normalize' => 2 ) );
		self::assertFalse( $this->calls->provider_was_called( 'beta', 'constants' ) );

		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
		$plaintext = $this->decrypted_document();
		self::assertFalse( str_contains( $plaintext, 'synthetic-alpha-overlay-value' ), 'Credential overlay entered the sidecar.' );
		self::assertFalse( str_contains( $plaintext, str_repeat( 'w', 32 ) ), 'Webhook overlay entered the sidecar.' );
		self::assertFalse( str_contains( $plaintext, SecretsFile::CONSTANT_PROFILE ), 'A constant profile entered the sidecar.' );
	}

	public function test_inactive_provider_records_stay_opaque_and_survive_an_unrelated_canonical_rewrite(): void {
		$this->seed_representative_document();
		$before                          = $this->decoded_document();
		[$active_secrets, $active_calls] = $this->single_provider_secrets( 'beta', credential: true, webhook: true );

		self::assertTrue(
			array_key_exists( 'beta-credential', $active_secrets->credential_profiles( 'beta' ) ),
			'The active provider could not read its display-safe profile.'
		);
		self::assertSame( array( 'beta:credential:constants' => 1 ), $active_calls->counts() );

		$active_calls->reset();
		$active_secrets->save_credential( 'beta', 'beta-credential', $this->credential_metadata( 'Beta credential renamed' ), null );
		$after = $this->decoded_document();

		self::assertSame(
			$this->record_digest( $before[ SecretsFile::CREDENTIALS ]['alpha'] ),
			$this->record_digest( $after[ SecretsFile::CREDENTIALS ]['alpha'] )
		);
		self::assertSame(
			$this->record_digest( $before[ SecretsFile::WEBHOOKS ]['alpha'] ),
			$this->record_digest( $after[ SecretsFile::WEBHOOKS ]['alpha'] )
		);
		$this->assert_unlocked_policy_calls( array( 'beta:credential:normalize' => 1 ), $active_calls );
	}

	public function test_self_destruct_filtering_and_purge_remain_core_structural_operations(): void {
		$this->secrets->save_credential(
			'alpha',
			'expired-credential',
			$this->credential_metadata(
				'Expired credential',
				array(
					'self_destruct' => true,
					'destroy_on'    => '2020-01-01',
				)
			),
			'synthetic-expired-value'
		);
		$this->secrets->save_credential( 'alpha', 'live-credential', $this->credential_metadata( 'Live credential' ), 'synthetic-live-value' );
		$this->calls->reset();

		self::assertArrayNotHasKey( 'expired-credential', $this->secrets->credential_profiles( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );

		$this->calls->reset();
		self::assertNull( $this->secrets->credential_material( 'alpha', 'expired-credential' ) );
		$this->assert_unlocked_policy_calls( array() );

		$this->calls->reset();
		self::assertSame( array( 'alpha' => array( 'expired-credential' ) ), $this->secrets->purge_expired_credentials() );
		$this->assert_unlocked_policy_calls( array() );
	}

	public function test_portability_validates_once_outside_lock_on_first_and_idempotent_import(): void {
		$this->secrets->save_credential( 'alpha', 'alpha-credential', $this->credential_metadata( 'Alpha credential' ), 'synthetic-alpha-value' );
		$credential = $this->portable_credential( array( 'tenant' => 'fixture' ) );
		$blueprint  = $this->portable_blueprint( $credential );
		$this->calls->reset();

		$ids = $this->secrets->import_credentials_if_absent( $blueprint, $credential );
		self::assertCount( 1, $ids );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ) );
		self::assertSame( 1, $this->calls->normalizations_outside_lock() );

		$this->calls->reset();
		self::assertSame( $ids, $this->secrets->import_credentials_if_absent( $blueprint, $credential ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ) );
		self::assertSame( 1, $this->calls->normalizations_outside_lock() );
	}

	public function test_a_re_import_of_the_same_file_reuses_its_credential_without_a_write(): void {
		$credential = $this->portable_credential( array( 'tenant' => 'fixture' ) );
		$blueprint  = $this->portable_blueprint( $credential );
		$ids        = $this->secrets->import_credentials_if_absent( $blueprint, $credential );
		$before     = hash_file( 'sha256', $this->path );
		$reread     = PackageBlueprint::from_json( $blueprint->canonical_json() );

		self::assertSame( $ids, $this->secrets->import_credentials_if_absent( $reread, $reread->credentials[0] ) );
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
		self::assertCount( 1, $this->secrets->credential_profiles( 'alpha' ) );
	}

	public function test_a_credential_with_empty_configuration_imports_from_its_blueprint(): void {
		$credential = $this->portable_credential( array() );
		$blueprint  = $this->portable_blueprint( $credential );

		$ids = $this->secrets->import_credentials_if_absent( $blueprint, $credential );
		self::assertCount( 1, $ids );
		self::assertSame( array(), $this->decoded_document()['credentials']['alpha'][ $ids[0] ]['configuration'] );

		$reread = PackageBlueprint::from_json( $blueprint->canonical_json() );
		self::assertSame( $ids, $this->secrets->import_credentials_if_absent( $reread, $reread->credentials[0] ) );
		self::assertSame( $ids, $this->secrets->import_credentials_if_absent( $blueprint, $this->portable_credential( array() ) ) );
		self::assertCount( 1, $this->secrets->credential_profiles( 'alpha' ) );
	}

	public function test_portable_credential_id_does_not_depend_on_secret_and_rotated_secret_fails_closed(): void {
		$original_credential = $this->portable_credential( array( 'tenant' => 'fixture' ) );
		$rotated_credential  = $this->portable_credential( array( 'tenant' => 'fixture' ), array( 'secret' => 'synthetic-rotated-portable-value' ) );
		$original_blueprint  = $this->portable_blueprint( $original_credential );
		$rotated_blueprint   = $this->portable_blueprint( $rotated_credential );

		self::assertSame( $original_blueprint->artifact_identity(), $rotated_blueprint->artifact_identity() );

		$original_ids = $this->secrets->import_credentials_if_absent( $original_blueprint, $original_credential );
		self::assertCount( 1, $original_ids );
		self::assertMatchesRegularExpression( '/\Aportable_[0-9a-f]{55}\z/', $original_ids[0] );

		$tag_before  = $this->secrets->credential_material_tag( 'alpha', $original_ids[0] );
		$hash_before = hash_file( 'sha256', $this->path );

		// Importing the rotated-secret blueprint into a fresh store proves the derived ID is completely independent of the secret.
		$other_secrets = $this->new_isolated_secrets( 'other-secrets.json' );
		self::assertSame( $original_ids, $other_secrets->import_credentials_if_absent( $rotated_blueprint, $rotated_credential ) );

		// Re-importing the unchanged blueprint remains idempotent without rewriting the store.
		self::assertSame( $original_ids, $this->secrets->import_credentials_if_absent( $original_blueprint, $original_credential ) );
		self::assertSame( $tag_before, $this->secrets->credential_material_tag( 'alpha', $original_ids[0] ) );
		self::assertSame( $hash_before, hash_file( 'sha256', $this->path ) );

		// Importing the rotated secret over the existing profile fails closed and leaves the stored credential untouched.
		self::assert_throws(
			RuntimeException::class,
			fn (): array => $this->secrets->import_credentials_if_absent( $rotated_blueprint, $rotated_credential ),
			'Expected a rotated secret with the same portable credential ID to fail closed as a conflict.',
			'A portability credential conflicts with an existing target credential.'
		);

		$stored = $this->secrets->credential_material( 'alpha', $original_ids[0] );
		self::assertNotNull( $stored );
		self::assertSame( 'synthetic-portable-value', $stored['secret'] );
		self::assertSame( $tag_before, $this->secrets->credential_material_tag( 'alpha', $original_ids[0] ) );
		self::assertSame( $hash_before, hash_file( 'sha256', $this->path ) );
	}

	public function test_shared_profile_credentials_with_distinct_blueprint_bindings_project_distinct_ids_even_after_provider_normalization(): void {
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register(
			ProviderCode::parse( 'alpha' ),
			new RecordingCredentialPolicy( 'alpha', $this->calls, forced_configuration: array( 'owner' => '' ) ),
			null
		);

		$secrets        = $this->new_isolated_secrets( 'distinct-bindings-secrets.json', $catalog );
		$first_package  = new BlueprintPackage( 'plugin', 'fixture/first.php', 'First', 'alpha', 'repo-1', 'fixture/first', 'main', null );
		$second_package = new BlueprintPackage( 'plugin', 'fixture/second.php', 'Second', 'alpha', 'repo-2', 'fixture/second', 'main', null );
		$first_binding  = array(
			array(
				'type'       => 'plugin',
				'identifier' => 'fixture/first.php',
			),
		);
		$second_binding = array(
			array(
				'type'       => 'plugin',
				'identifier' => 'fixture/second.php',
			),
		);
		$first          = $this->portable_credential(
			array(),
			array(
				'secret'   => 'synthetic-first-value',
				'packages' => $first_binding,
			)
		);
		$second         = $this->portable_credential(
			array( 'owner' => '' ),
			array(
				'secret'   => 'synthetic-second-value',
				'packages' => $second_binding,
			)
		);
		$first_rotated  = $this->portable_credential(
			array(),
			array(
				'secret'   => 'synthetic-first-rotated-value',
				'packages' => $first_binding,
			)
		);
		$blueprint      = new PackageBlueprint( array( $first_package, $second_package ), array( $first, $second ) );
		$rotated        = new PackageBlueprint( array( $first_package, $second_package ), array( $first_rotated, $second ) );

		$imported_ids = $secrets->import_credentials_if_absent( $blueprint, $first, $second );
		self::assertCount( 2, $imported_ids );
		self::assertNotSame( $imported_ids[0], $imported_ids[1] );
		self::assertSame( 'synthetic-first-value', $secrets->credential_material( 'alpha', $imported_ids[0] )['secret'] ?? null );
		self::assertSame( 'synthetic-second-value', $secrets->credential_material( 'alpha', $imported_ids[1] )['secret'] ?? null );

		$tag_first = $secrets->credential_material_tag( 'alpha', $imported_ids[0] );
		self::assert_throws(
			RuntimeException::class,
			static fn (): array => $secrets->import_credentials_if_absent( $rotated, $first_rotated ),
			'Expected rotated secret for first normalized credential to fail closed.',
			'A portability credential conflicts with an existing target credential.'
		);
		self::assertSame( 'synthetic-first-value', $secrets->credential_material( 'alpha', $imported_ids[0] )['secret'] ?? null );
		self::assertSame( $tag_first, $secrets->credential_material_tag( 'alpha', $imported_ids[0] ) );
	}

	/**
	 * @param array<string, mixed> $blueprint_configuration
	 * @param array<string, mixed> $needle_overrides
	 */
	#[DataProvider( 'credentials_outside_the_blueprint' )]
	public function test_a_credential_that_differs_from_every_blueprint_record_is_refused( array $blueprint_configuration, array $needle_overrides ): void {
		$blueprint = $this->portable_blueprint( $this->portable_credential( $blueprint_configuration ) );
		$needle    = $this->portable_credential( $blueprint_configuration, $needle_overrides );
		$this->calls->reset();

		self::assert_throws(
			RuntimeException::class,
			fn (): array => $this->secrets->import_credentials_if_absent( $blueprint, $needle ),
			'A credential outside the blueprint was imported.',
			'The portability credential is not part of this blueprint.'
		);
		self::assertSame( array(), $this->calls->counts() );
		self::assertFileDoesNotExist( $this->path );
	}

	/** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
	public static function credentials_outside_the_blueprint(): array {
		$other_package = array(
			'type'       => 'theme',
			'identifier' => 'fixture',
		);

		return array(
			'empty configuration, different provider' => array( array(), array( 'provider' => 'beta' ) ),
			'empty configuration, different label'    => array( array(), array( 'label' => 'Other credential' ) ),
			'empty configuration, different kind'     => array( array(), array( 'kind' => 'deploy-key' ) ),
			'empty configuration, different value'    => array( array(), array( 'secret' => 'synthetic-other-value' ) ),
			'empty configuration, different packages' => array( array(), array( 'packages' => array( $other_package ) ) ),
			'empty against a configured record'       => array( array(), array( 'configuration' => array( 'tenant' => 'fixture' ) ) ),
			'configured against an empty record'      => array( array( 'tenant' => 'fixture' ), array( 'configuration' => array() ) ),
			'empty against a null setting'            => array( array(), array( 'configuration' => array( 'tenant' => null ) ) ),
			'different configuration value'           => array( array( 'tenant' => 'fixture' ), array( 'configuration' => array( 'tenant' => 'other' ) ) ),
			'integer against numeric string'          => array( array( 'flag' => 1 ), array( 'configuration' => array( 'flag' => '1' ) ) ),
			'integer against boolean'                 => array( array( 'flag' => 1 ), array( 'configuration' => array( 'flag' => true ) ) ),
			'integer against float'                   => array( array( 'flag' => 1 ), array( 'configuration' => array( 'flag' => 1.0 ) ) ),
			'empty string against null'               => array( array( 'tenant' => '' ), array( 'configuration' => array( 'tenant' => null ) ) ),
		);
	}

	/**
	 * @param array<string, mixed> $blueprint_configuration
	 * @param array<string, mixed> $needle_configuration
	 */
	#[DataProvider( 'matching_blueprint_configuration_cases' )]
	public function test_equal_blueprint_configuration_imports_credential( array $blueprint_configuration, array $needle_configuration ): void {
		$blueprint = $this->portable_blueprint( $this->portable_credential( $blueprint_configuration ) );

		self::assertCount( 1, $this->secrets->import_credentials_if_absent( $blueprint, $this->portable_credential( $needle_configuration ) ) );
	}

	/** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
	public static function matching_blueprint_configuration_cases(): array {
		$configuration = array(
			'flag'   => 1,
			'ratio'  => 1.5,
			'tenant' => 'fixture',
		);

		return array(
			'reordered keys'       => array( $configuration, array_reverse( $configuration ) ),
			'negative zero equals' => array( array( 'ratio' => -0.0 ), array( 'ratio' => 0.0 ) ),
		);
	}

	public function test_distinct_floats_stay_distinct_under_reduced_serialize_precision(): void {
		$blueprint = $this->portable_blueprint( $this->portable_credential( array( 'ratio' => 1.000001 ) ) );
		$needle    = $this->portable_credential( array( 'ratio' => 1.000002 ) );
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Prove membership never depends on float serialization; restored in finally.
		$precision = ini_set( 'serialize_precision', '5' );

		try {
			self::assert_throws(
				RuntimeException::class,
				fn (): array => $this->secrets->import_credentials_if_absent( $blueprint, $needle ),
				'A credential with a different float setting was imported.',
				'The portability credential is not part of this blueprint.'
			);
		} finally {
			// phpcs:ignore WordPress.PHP.IniSet.Risky -- Restore the setting changed above.
			ini_set( 'serialize_precision', false === $precision ? '-1' : $precision );
		}
		self::assertFileDoesNotExist( $this->path );
	}

	public function test_tampered_and_authenticated_non_canonical_documents_fail_before_policy(): void {
		$this->seed_representative_document();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		$canonical_envelope = (string) file_get_contents( $this->path );
		$tampered           = json_decode( $canonical_envelope, true, 4, JSON_THROW_ON_ERROR );
		self::assertIsArray( $tampered );
		$tampered['ciphertext'][12] = 'A' === $tampered['ciphertext'][12] ? 'B' : 'A';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		$this->write_raw_sidecar( json_encode( $tampered, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n" );
		$this->calls->reset();

		self::assert_storage_failure( fn (): bool => $this->secrets->has_healthy_managed_storage() );
		$this->assert_unlocked_policy_calls( array() );

		$this->write_raw_sidecar( $canonical_envelope );
		$document = $this->decoded_document();
		$this->write_authenticated_document(
			array(
				SecretsFile::WEBHOOKS    => $document[ SecretsFile::WEBHOOKS ],
				SecretsFile::CREDENTIALS => $document[ SecretsFile::CREDENTIALS ],
				'schema_version'         => SecretsFile::SCHEMA_VERSION,
			)
		);
		$this->calls->reset();

		self::assert_storage_failure( fn (): bool => $this->secrets->has_healthy_managed_storage() );
		$this->assert_unlocked_policy_calls( array() );
	}

	public function test_authenticated_malformed_shape_fails_before_any_policy_callback(): void {
		$this->seed_representative_document();
		$this->write_authenticated_document(
			array(
				'schema_version'         => SecretsFile::SCHEMA_VERSION,
				SecretsFile::CREDENTIALS => 'not-a-provider-map',
				SecretsFile::WEBHOOKS    => array(),
			)
		);
		$this->calls->reset();

		self::assert_storage_failure( fn (): bool => $this->secrets->has_healthy_managed_storage() );
		$this->assert_unlocked_policy_calls( array() );
	}

	/** @param array<string, int> $expected_display_calls */
	#[DataProvider( 'policy_drift_cases' )]
	public function test_policy_drift_fails_only_at_material_use_without_rewriting(
		string $kind,
		string $profile_id,
		string $label,
		string $secret,
		array $expected_display_calls
	): void {
		$this->save_alpha_record( $this->secrets, $kind, $profile_id, $label, $secret );
		$before = hash_file( 'sha256', $this->path );
		self::assertIsString( $before );

		[$drifted, $drift_calls] = $this->single_provider_secrets(
			'alpha',
			credential: 'credential' === $kind,
			webhook: 'webhook' === $kind,
			reject_stored_material: true
		);

		$profiles = 'credential' === $kind ? $drifted->credential_profiles( 'alpha' ) : $drifted->webhook_profiles( 'alpha' );
		self::assertArrayHasKey( $profile_id, $profiles );
		$this->assert_unlocked_policy_calls( $expected_display_calls, $drift_calls );

		$drift_calls->reset();
		self::assert_runtime_failure(
			'credential' === $kind
				? static fn (): ?array => $drifted->credential_material( 'alpha', $profile_id )
				: static fn (): array => $drifted->webhook_materials( 'alpha' )
		);
		$this->assert_unlocked_policy_calls( array( 'alpha:' . $kind . ':normalize' => 1 ), $drift_calls );
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
	}

	/** @return array<string, array{string, string, string, string, array<string, int>}> */
	public static function policy_drift_cases(): array {
		return array(
			'credential' => array( 'credential', 'alpha-credential', 'Alpha credential', 'synthetic-alpha-value', array( 'alpha:credential:constants' => 1 ) ),
			'webhook'    => array( 'webhook', 'alpha-owner-one', 'Alpha owner one', str_repeat( 'a', 32 ), array() ),
		);
	}

	#[DataProvider( 'exact_target_race_cases' )]
	public function test_exact_target_race_is_rejected_without_holding_the_lock(
		string $kind,
		string $id,
		bool $seed_existing,
		string $raced_label,
		string $outer_label
	): void {
		$is_credential = 'credential' === $kind;
		if ( $seed_existing ) {
			$this->save_alpha_record(
				$this->secrets,
				$kind,
				$id,
				$is_credential ? 'Alpha credential' : 'Alpha owner one',
				$is_credential ? 'synthetic-alpha-value' : str_repeat( 'a', 32 )
			);
		}

		$racer           = $this->new_secrets( array(), $this->policies );
		[$raced, $calls] = $this->single_provider_secrets(
			'alpha',
			credential: $is_credential,
			webhook: ! $is_credential,
			before_normalize: function () use ( $kind, $is_credential, $racer, $id, $raced_label ): void {
				$this->save_alpha_record( $racer, $kind, $id, $raced_label, $is_credential ? 'synthetic-raced-value' : str_repeat( 'r', 32 ) );
			}
		);

		self::assert_runtime_failure(
			fn (): string => $this->save_alpha_record( $raced, $kind, $id, $outer_label, $is_credential ? 'synthetic-outer-value' : str_repeat( 'o', 32 ) )
		);

		$section = $is_credential ? SecretsFile::CREDENTIALS : SecretsFile::WEBHOOKS;
		self::assertSame( $raced_label, $this->decoded_document()[ $section ]['alpha'][ $id ]['label'] );
		$this->assert_unlocked_policy_calls( array( 'alpha:' . $kind . ':normalize' => 1 ), $calls );
	}

	/** @return array<string, array{string, string, bool, string, string}> */
	public static function exact_target_race_cases(): array {
		return array(
			'credential replacement' => array( 'credential', 'alpha-credential', true, 'Raced credential', 'Outer credential' ),
			'credential creation'    => array( 'credential', 'new-credential', false, 'Raced creation', 'Outer creation' ),
			'webhook replacement'    => array( 'webhook', 'alpha-owner-one', true, 'Raced owner', 'Outer owner' ),
		);
	}

	public function test_canonical_writes_sort_providers_and_ids_and_replace_the_ciphertext_atomically(): void {
		$this->secrets->save_credential( 'beta', 'z-credential', $this->credential_metadata( 'Z credential' ), 'synthetic-z-value' );
		$before = lstat( $this->path );
		self::assertIsArray( $before );

		$this->secrets->save_credential( 'alpha', 'a-credential', $this->credential_metadata( 'A credential' ), 'synthetic-a-value' );
		$after = lstat( $this->path );
		self::assertIsArray( $after );
		$document = $this->decoded_document();

		self::assertSame( array( 'alpha', 'beta' ), array_keys( $document[ SecretsFile::CREDENTIALS ] ) );
		self::assertNotSame( $before['ino'], $after['ino'] );
		self::assertSame( 0600, $after['mode'] & 0777 );
		self::assertSame( 1, $after['nlink'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture/trace assertion without loading WordPress.
		$canonical = json_encode( $document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		self::assertSame( hash( 'sha256', $canonical ), hash( 'sha256', $this->decrypted_document() ) );
	}

	/** @return SecretsFile&MockObject */
	private function secrets_mock_for_replace_file(): SecretsFile {
		return $this->getMockBuilder( SecretsFile::class )
			->setConstructorArgs( array( $this->path, array(), $this->policies, $this->key_store, $this->codec ) )
			->onlyMethods( array( 'replace_file' ) )
			->getMock();
	}

	private function new_store(): EncryptedSecretsStore {
		return new EncryptedSecretsStore(
			$this->path,
			false,
			$this->key_store,
			$this->codec,
			new PrivateLocationCandidateResolver(),
			new SecretsRuntimeAvailability(),
			new SecretsDocumentCodec( array(), $this->policies ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Mirror SecretsFile native POSIX mode update for EncryptedSecretsStore::mutate().
			static fn ( string $path, int $mode ): bool => chmod( $path, $mode ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Mirror SecretsFile native atomic rename for EncryptedSecretsStore::mutate().
			static fn ( string $source, string $destination ): bool => rename( $source, $destination ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Mirror SecretsFile native unlink for EncryptedSecretsStore::mutate().
			static fn ( string $path ): bool => unlink( $path ),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Mirror SecretsFile native stream write for EncryptedSecretsStore::mutate().
			static fn ( mixed $handle, string $contents ): int|false => fwrite( $handle, $contents ),
			static fn (): ?int => function_exists( 'posix_geteuid' ) ? posix_geteuid() : null
		);
	}

	/**
	 * @param array<string, mixed> $constants
	 * @return array{0: SecretsFile, 1: CanonicalPolicyCallRecorder}
	 */
	private function single_provider_secrets(
		string $provider,
		bool $credential = false,
		bool $webhook = false,
		bool $reject_stored_material = false,
		?\Closure $before_normalize = null,
		array $constants = array()
	): array {
		$calls    = new CanonicalPolicyCallRecorder( $this->path . '.lock' );
		$policies = new ProviderSecretPolicyCatalog();
		$policies->register(
			ProviderCode::parse( $provider ),
			$credential ? new RecordingCredentialPolicy( $provider, $calls, $reject_stored_material, $before_normalize ) : null,
			$webhook ? new RecordingWebhookPolicy( $provider, $calls, $reject_stored_material, $before_normalize ) : null
		);

		return array( $this->new_secrets( $constants, $policies ), $calls );
	}

	private function new_isolated_secrets( string $filename, ?ProviderSecretPolicyCatalog $policies = null ): SecretsFile {
		$path                = $this->directory . '/' . $filename;
		$this->extra_paths[] = $path;

		return new SecretsFile( $path, array(), $policies ?? $this->policies, new InMemorySiteKeyStore( $path ), $this->codec );
	}

	private function remove_store_files( string $path ): void {
		InMemorySiteKeyStore::reset( $path );
		foreach ( array( $path, $path . '.lock' ) as $file ) {
			if ( is_file( $file ) || is_link( $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable native filesystem entries owned by this fixture.
				unlink( $file );
			}
		}
	}

	private function save_alpha_record( SecretsFile $target, string $kind, string $id, string $label, ?string $secret ): string {
		if ( 'credential' === $kind ) {
			return $target->save_credential( 'alpha', $id, $this->credential_metadata( $label ), $secret );
		}

		return $target->save_webhook( 'alpha', $id, $this->webhook_metadata( $label, 'owner-one' ), $secret );
	}

	private function save_alpha_webhooks( int $count ): void {
		foreach ( range( 1, $count ) as $index ) {
			$this->secrets->save_webhook(
				'alpha',
				'alpha-owner-' . $index,
				$this->webhook_metadata( 'Alpha owner ' . $index, 'owner-' . $index ),
				str_repeat( 'k', 31 ) . chr( 47 + $index )
			);
		}
	}

	private function seed_representative_document(): void {
		$this->secrets->save_credential( 'alpha', 'alpha-credential', $this->credential_metadata( 'Alpha credential' ), 'synthetic-alpha-value' );
		$this->secrets->save_credential( 'beta', 'beta-credential', $this->credential_metadata( 'Beta credential' ), 'synthetic-beta-value' );
		$this->secrets->save_webhook( 'alpha', 'alpha-owner-one', $this->webhook_metadata( 'Alpha owner one', 'owner-one' ), str_repeat( 'a', 32 ) );
		$this->secrets->save_webhook( 'alpha', 'alpha-owner-two', $this->webhook_metadata( 'Alpha owner two', 'owner-two' ), str_repeat( 'b', 32 ) );
		$this->secrets->save_webhook( 'beta', 'beta-owner-one', $this->webhook_metadata( 'Beta owner one', 'owner-one' ), str_repeat( 'c', 32 ) );
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function credential_metadata( string $label, array $extra = array() ): array {
		return array(
			'label'         => $label,
			'kind'          => 'api-key',
			'configuration' => array( 'tenant' => 'fixture' ),
		) + $extra;
	}

	/** @return array<string, mixed> */
	private function webhook_metadata( string $label, string $owner ): array {
		return array(
			'label'        => $label,
			'scope'        => 'owner',
			'target'       => $owner,
			'authority_id' => '',
			'origin'       => 'manual',
		);
	}

	/**
	 * @param array<string, mixed> $configuration
	 * @param array<string, mixed> $overrides
	 */
	private function portable_credential( array $configuration, array $overrides = array() ): BlueprintCredential {
		return BlueprintCredential::from_array(
			array_merge(
				array(
					'provider'      => 'alpha',
					'label'         => 'Portable credential',
					'kind'          => 'api-key',
					'configuration' => $configuration,
					'secret'        => 'synthetic-portable-value',
					'packages'      => array(
						array(
							'type'       => 'plugin',
							'identifier' => 'fixture/fixture.php',
						),
					),
				),
				$overrides
			)
		);
	}

	private function portable_blueprint( BlueprintCredential $credential ): PackageBlueprint {
		return new PackageBlueprint( array( new BlueprintPackage( 'plugin', 'fixture/fixture.php', 'Fixture', 'alpha', 'fixture-repository-id', 'fixture/repository', 'main', null ) ), array( $credential ) );
	}

	private function catalog( CanonicalPolicyCallRecorder $calls ): ProviderSecretPolicyCatalog {
		$catalog = new ProviderSecretPolicyCatalog();
		foreach ( array( 'alpha', 'beta' ) as $provider ) {
			$catalog->register(
				ProviderCode::parse( $provider ),
				new RecordingCredentialPolicy( $provider, $calls ),
				new RecordingWebhookPolicy( $provider, $calls )
			);
		}

		return $catalog;
	}

	/** @param array<string, mixed> $constants */
	private function new_secrets( array $constants, ProviderSecretPolicyCatalog $policies ): SecretsFile {
		return new SecretsFile( $this->path, $constants, $policies, $this->key_store, $this->codec );
	}

	/** @return array<string, mixed> */
	private function decoded_document(): array {
		$document = json_decode( $this->decrypted_document(), true, 16, JSON_THROW_ON_ERROR );
		if ( ! is_array( $document ) ) {
			throw new RuntimeException( 'The synthetic encrypted document did not decode to an array.' );
		}

		return $document;
	}

	/** @param array<string, mixed> $records */
	private function record_digest( array $records ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture/trace assertion without loading WordPress.
		return hash( 'sha256', json_encode( $records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	private function decrypted_document(): string {
		$key = $this->key_store->load( false );
		self::assertIsString( $key );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		return $this->codec->decrypt( (string) file_get_contents( $this->path ), $key );
	}

	private function write_raw_sidecar( string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->path, $contents ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
		self::assertTrue( chmod( $this->path, 0600 ) );
	}

	/** @param array<string, mixed> $document */
	private function write_authenticated_document( array $document ): void {
		$key = $this->key_store->load( false );
		self::assertIsString( $key );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture/trace assertion without loading WordPress.
		$plaintext = json_encode( $document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
		$this->write_raw_sidecar( $this->codec->encrypt( $plaintext, $key ) );
	}

	/** @param array<string, int> $expected_counts */
	private function assert_unlocked_policy_calls(
		array $expected_counts,
		?CanonicalPolicyCallRecorder $calls = null,
		string $message = ''
	): void {
		$recorder = $calls ?? $this->calls;
		self::assertSame( $expected_counts, $recorder->counts(), $message );
		self::assertSame( 0, $recorder->events_under_lock(), $message );
	}

	/**
	 * Assert that an operation throws the exact expected exception class (and optional exact message).
	 *
	 * @template TException of \Throwable
	 * @param class-string<TException> $expected_class
	 * @param callable(): mixed        $operation
	 * @return TException
	 */
	private static function assert_throws(
		string $expected_class,
		callable $operation,
		string $failure_message,
		?string $expected_message = null
	): \Throwable {
		try {
			$operation();
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			if ( null !== $expected_message ) {
				self::assertSame( $expected_message, $failure->getMessage() );
			}

			return $failure;
		}

		self::fail( $failure_message );
	}

	/** @param callable(): mixed $operation */
	private static function assert_storage_failure( callable $operation ): void {
		$failure = self::assert_throws(
			SecretsStorageUnavailable::class,
			$operation,
			'The invalid authenticated sidecar must fail closed.'
		);
		self::assertNotSame( '', $failure->reason() );
	}

	/** @param callable(): mixed $operation */
	private static function assert_runtime_failure( callable $operation ): void {
		$failure = self::assert_throws(
			RuntimeException::class,
			$operation,
			'The bounded operation must fail closed.'
		);
		self::assertNotSame( '', $failure->getMessage() );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final class CanonicalPolicyCallRecorder {

	/** @var list<array{provider:string,kind:string,method:string,has_plaintext:bool,lock_held:bool,names:list<string>}> */
	private array $events = array();

	public function __construct( private readonly string $lock_path ) {
	}

	/** @param list<string> $names */
	public function record( string $provider, string $kind, string $method, bool $has_plaintext, array $names = array() ): void {
		$this->events[] = array(
			'provider'      => $provider,
			'kind'          => $kind,
			'method'        => $method,
			'has_plaintext' => $has_plaintext,
			'lock_held'     => $this->lock_is_held(),
			'names'         => $names,
		);
	}

	public function reset(): void {
		$this->events = array();
	}

	/** @return array<string, int> */
	public function counts(): array {
		$counts = array();
		foreach ( $this->events as $event ) {
			$key            = $event['provider'] . ':' . $event['kind'] . ':' . $event['method'];
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		}
		ksort( $counts, SORT_STRING );

		return $counts;
	}

	/** @return list<string> */
	public function constant_names( string $provider, string $kind ): array {
		foreach ( $this->events as $event ) {
			if ( $provider === $event['provider'] && $kind === $event['kind'] && 'constants' === $event['method'] ) {
				return $event['names'];
			}
		}

		return array();
	}

	public function provider_was_called( string $provider, string $method ): bool {
		foreach ( $this->events as $event ) {
			if ( $provider === $event['provider'] && $method === $event['method'] ) {
				return true;
			}
		}

		return false;
	}

	public function all_normalizations_saw_plaintext(): bool {
		$seen = false;
		foreach ( $this->events as $event ) {
			if ( 'normalize' !== $event['method'] ) {
				continue;
			}
			if ( ! $event['has_plaintext'] ) {
				return false;
			}
			$seen = true;
		}

		return $seen;
	}

	public function all_events_ran_outside_lock(): bool {
		return array() !== $this->events && 0 === $this->events_under_lock();
	}

	public function events_under_lock(): int {
		$count = 0;
		foreach ( $this->events as $event ) {
			if ( $event['lock_held'] ) {
				++$count;
			}
		}

		return $count;
	}

	public function normalizations_outside_lock(): int {
		$count = 0;
		foreach ( $this->events as $event ) {
			if ( 'normalize' === $event['method'] && ! $event['lock_held'] ) {
				++$count;
			}
		}

		return $count;
	}

	private function lock_is_held(): bool {
		if ( ! is_file( $this->lock_path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Use the native stream required by the fixture lock-contention contract.
		$handle = fopen( $this->lock_path, 'r+b' );
		if ( false === $handle ) {
			return true;
		}

		try {
			$acquired = flock( $handle, LOCK_EX | LOCK_NB );
			if ( $acquired ) {
				flock( $handle, LOCK_UN );
			}

			return ! $acquired;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Use the native stream required by the fixture lock-contention contract.
			fclose( $handle );
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final readonly class RecordingCredentialPolicy implements ProviderCredentialPolicy {

	/** @param array<string, mixed>|null $forced_configuration */
	public function __construct(
		private string $provider,
		private CanonicalPolicyCallRecorder $calls,
		private bool $reject_stored_material = false,
		private ?\Closure $before_normalize = null,
		private ?array $forced_configuration = null
	) {
	}

	public function get_provider(): ProviderCode {
		return ProviderCode::parse( $this->provider );
	}

	public function normalize_credential( array $metadata, mixed $secret ): array {
		$this->calls->record( $this->provider, 'credential', 'normalize', is_string( $secret ) && '' !== $secret );
		if ( null !== $this->before_normalize ) {
			( $this->before_normalize )();
		}
		if ( $this->reject_stored_material ) {
			throw new RuntimeException( 'The upgraded synthetic policy rejects the stored record.' );
		}

		return array(
			'label'         => is_string( $metadata['label'] ?? null ) ? trim( $metadata['label'] ) : '',
			'kind'          => is_string( $metadata['kind'] ?? null ) ? $metadata['kind'] : '',
			'configuration' => $this->forced_configuration ?? ( is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array() ),
			'secret'        => is_string( $secret ) ? trim( $secret ) : '',
		);
	}

	public function get_constant_names(): array {
		return array(
			'RAN_BOOSTER_' . strtoupper( $this->provider ) . '_TOKEN',
			'RAN_BOOSTER_' . strtoupper( $this->provider ) . '_UNUSED',
		);
	}

	public function credential_from_constants( array $constants ): ?array {
		$this->calls->record( $this->provider, 'credential', 'constants', false, array_keys( $constants ) );
		$name   = 'RAN_BOOSTER_' . strtoupper( $this->provider ) . '_TOKEN';
		$secret = $constants[ $name ] ?? null;
		if ( ! is_string( $secret ) || '' === trim( $secret ) ) {
			return null;
		}

		return array(
			'label'         => ucfirst( $this->provider ) . ' constant',
			'kind'          => 'api-key',
			'configuration' => array( 'tenant' => 'constant' ),
			'secret'        => $secret,
		);
	}

	public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
		unset( $metadata, $secret );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Keep this private fixture beside the only test/provider double that consumes it.
final readonly class RecordingWebhookPolicy implements ProviderWebhookPolicy {

	public function __construct(
		private string $provider,
		private CanonicalPolicyCallRecorder $calls,
		private bool $reject_stored_material = false,
		private ?\Closure $before_normalize = null
	) {
	}

	public function get_provider(): ProviderCode {
		return ProviderCode::parse( $this->provider );
	}

	public function get_retained_headers(): array {
		return array( 'x-fixture-signature' );
	}

	public function get_signature_header(): string {
		return 'x-fixture-signature';
	}

	public function normalize_webhook( array $metadata, mixed $secret ): array {
		$this->calls->record( $this->provider, 'webhook', 'normalize', is_string( $secret ) && '' !== $secret );
		if ( null !== $this->before_normalize ) {
			( $this->before_normalize )();
		}
		if ( $this->reject_stored_material ) {
			throw new RuntimeException( 'The upgraded synthetic policy rejects the stored webhook.' );
		}

		return array(
			'label'        => is_string( $metadata['label'] ?? null ) ? trim( $metadata['label'] ) : '',
			'scope'        => is_string( $metadata['scope'] ?? null ) ? $metadata['scope'] : '',
			'target'       => is_string( $metadata['target'] ?? null ) ? $metadata['target'] : '',
			'authority_id' => is_string( $metadata['authority_id'] ?? null ) ? $metadata['authority_id'] : '',
			'secret'       => is_string( $secret ) ? $secret : '',
		);
	}

	public function repository_webhook_settings_url( string $locator ): ?string {
		unset( $locator );
		return null;
	}

	public function authorize_webhook( SignedWebhookVerification $verification, string $repository_authority_id, string $repository ): bool {
		return false;
	}

	public function repository_target_matches( string $target, string $repository_locator ): bool {
		return $target === $repository_locator;
	}
}
