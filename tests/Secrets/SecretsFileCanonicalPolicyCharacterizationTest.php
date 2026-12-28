<?php
/**
 * Schema-v2 canonical policy characterization tests for SecretsFile.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Secrets;

// Native temporary files exercise the authenticated encrypted-sidecar contract.

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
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
use RAN\Tests\Support\AssertsExceptions;
use RAN\Webhook\SignedWebhookVerifier;
use RuntimeException;

/**
 * Proves schema-v2 structural validation and exact provider-policy boundaries.
 *
 * Secret values are reduced to booleans at the instrumentation boundary so a
 * failed assertion cannot print them.
 */
final class SecretsFileCanonicalPolicyCharacterizationTest extends TestCase {

	use AssertsExceptions;

	private const DEFAULT_CHANNEL  = 'default';
	private const ISOLATED_CHANNEL = 'isolated';

	private string $directory;
	private string $path;
	private InMemorySiteKeyStore $key_store;
	private EncryptedSecretsEnvelopeCodec $codec;
	private ProviderSecretPolicyCatalog $policies;
	private SecretsFile $secrets;

	/** @var list<string> */
	private array $extra_paths = array();

	/** @var array<string, list<array{provider:string,kind:string,method:string,has_plaintext:bool,lock_held:bool,names:list<string>}>> */
	private array $policy_events = array();

	#[Before]
	protected function set_up_fixture(): void {
		$this->directory     = sys_get_temp_dir() . '/ran-booster-canonical-policy-' . bin2hex( random_bytes( 8 ) );
		$this->path          = $this->directory . '/ran-booster-store.json';
		$this->extra_paths   = array();
		$this->policy_events = array();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create the disposable native directory topology used by the filesystem/security fixture.
		self::assertTrue( mkdir( $this->directory, 0700 ) );
		$this->key_store = new InMemorySiteKeyStore( $this->path );
		$this->codec     = new EncryptedSecretsEnvelopeCodec();
		$this->policies  = $this->catalog();
		$this->secrets   = $this->new_secrets( array(), $this->policies );
	}

	#[After]
	protected function tear_down_fixture(): void {
		foreach ( array_merge( array( $this->path ), $this->extra_paths ) as $path ) {
			$this->remove_store_files( $path );
		}
		if ( is_dir( $this->directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable native filesystem entries owned by this fixture.
			rmdir( $this->directory );
		}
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
		$this->reset_policy_events();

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
		$before       = $existing ? hash_file( 'sha256', $this->path ) : null;
		$replacements = 0;
		$failed       = $this->new_secrets_bridge(
			static function () use ( &$replacements ): bool {
				++$replacements;
				return false;
			}
		);

		self::assert_throws(
			SecretsStorageUnavailable::class,
			fn (): string => $failed->save_credential( 'alpha', 'failed-credential', $this->credential_metadata( 'Failed credential' ), 'synthetic-failed-value' ),
			'A failed replacement must not return a credential ID.'
		);

		self::assertSame( 1, $replacements );
		self::assertSame( $existing, is_file( $this->path ) );
		self::assertSame( $existing, null !== $this->key_store->load( false ) );
		if ( $existing ) {
			self::assertSame( $before, hash_file( 'sha256', $this->path ) );
			self::assertTrue( $this->secrets->has_healthy_managed_storage() );
		}
	}

	/** @return iterable<string, array{bool}> */
	public static function replacement_failure_cases(): iterable {
		yield 'first write' => array( false );
		yield 'replacement' => array( true );
	}

	public function test_failed_replacement_readback_restores_the_previous_ciphertext(): void {
		$this->seed_representative_document();
		$before       = hash_file( 'sha256', $this->path );
		$replacements = 0;
		$failed       = $this->new_secrets_bridge(
			function ( string $source, string $destination, \Closure $parent_replace ) use ( &$replacements ): bool {
				++$replacements;
				$replaced = $parent_replace( $source, $destination );
				if ( $replaced && 1 === $replacements ) {
					self::assertSame( $this->path, $destination );
					$this->write_raw_sidecar( 'invalid synthetic envelope', false );
				}
				return $replaced;
			}
		);

		self::assert_throws(
			SecretsStorageUnavailable::class,
			fn (): string => $failed->save_credential( 'alpha', 'failed-credential', $this->credential_metadata( 'Failed credential' ), 'synthetic-failed-value' ),
			'A failed readback must not return a credential ID.'
		);

		self::assertSame( 2, $replacements );
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
		self::assertTrue( $this->secrets->has_healthy_managed_storage() );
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
			$this->reset_policy_events();
			$operation();
			$this->assert_unlocked_policy_calls( array(), message: $label );
		}
	}

	public function test_display_reads_use_only_the_requested_constant_overlay(): void {
		$this->seed_representative_document();
		$this->reset_policy_events();

		self::assertArrayHasKey( 'alpha-credential', $this->secrets->credential_profiles( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );

		$this->reset_policy_events();
		self::assertCount( 2, $this->secrets->webhook_profiles( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array() );
	}

	public function test_exact_credential_read_revalidates_only_the_selected_record_outside_lock(): void {
		$this->seed_representative_document();
		$this->reset_policy_events();

		$material = $this->secrets->credential_material( 'alpha', 'alpha-credential' );
		self::assertNotNull( $material );
		self::assertSame( 'file', $material['source'] );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ) );

		$this->reset_policy_events();
		self::assertNull( $this->secrets->credential_material( 'alpha', 'missing-credential' ) );
		$this->assert_unlocked_policy_calls( array() );
	}

	public function test_credential_availability_check_preserves_exact_default_constant_expiry_and_policy_drift_semantics(): void {
		$this->seed_representative_document();
		$assert_availability = function ( ?string $id, bool $expected, array $expected_calls, string $label ): void {
			$this->reset_policy_events();
			self::assertSame( $expected, $this->secrets->has_available_credential( 'alpha', $id ), $label );
			$this->assert_unlocked_policy_calls( $expected_calls, message: $label );
		};

		$assert_availability( 'alpha-credential', true, array( 'alpha:credential:normalize' => 1 ), 'explicit stored' );
		$assert_availability( 'missing-credential', false, array(), 'missing credential' );
		$assert_availability( null, false, array( 'alpha:credential:constants' => 1 ), 'sole stored default' );

		$this->secrets->save_credential( 'alpha', 'expired-credential', $this->credential_metadata( 'Expired credential', true ), 'synthetic-expired-value' );
		$assert_availability( 'expired-credential', false, array(), 'expired credential' );

		$this->secrets->save_credential( 'alpha', 'another-credential', $this->credential_metadata( 'Another credential' ), 'synthetic-another-value' );
		$assert_availability( null, false, array( 'alpha:credential:constants' => 1 ), 'multi-record default' );
		self::assertTrue( $this->secrets->has_available_credential( 'alpha', 'alpha-credential' ) );
		self::assertTrue( $this->secrets->has_available_credential( 'alpha', 'another-credential' ) );

		$key_loads        = 0;
		$spy_store        = new class( $this->key_store, $key_loads ) extends SiteKeyStore {
			public function __construct( private readonly InMemorySiteKeyStore $inner, private int &$loads ) {}

			public function load( bool $repair_autoload = true ): ?string {
				++$this->loads;
				return $this->inner->load( $repair_autoload );
			}
		};
		$constant_secrets = new SecretsFile( $this->path, array( 'RAN_BOOSTER_ALPHA_TOKEN' => 'synthetic-alpha-overlay-value' ), $this->policies, $spy_store, $this->codec );
		$this->reset_policy_events();
		self::assertTrue( $constant_secrets->has_available_credential( 'alpha', SecretsFile::CONSTANT_PROFILE ) );
		self::assertTrue( $constant_secrets->has_available_credential( 'alpha' ) );
		self::assertSame( 0, $key_loads );
		$this->assert_unlocked_policy_calls(
			array(
				'alpha:credential:constants' => 2,
				'alpha:credential:normalize' => 2,
			)
		);

		$before  = hash_file( 'sha256', $this->path );
		$drifted = $this->single_provider_secrets( 'alpha', credential: true, reject_stored_material: true );
		self::assert_runtime_failure( fn (): bool => $drifted->has_available_credential( 'alpha', 'alpha-credential' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ), self::ISOLATED_CHANNEL );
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

	public function test_default_credential_does_not_fall_back_to_stored_or_temporary_credentials(): void {
		$this->seed_representative_document();
		$this->reset_policy_events();

		foreach ( array(
			'null'       => null,
			'empty'      => '',
			'whitespace' => '   ',
		) as $label => $id ) {
			self::assertNull( $this->secrets->credential_material( 'alpha', $id ), $label );
		}
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 3 ) );

		$this->secrets->with_temporary_credential(
			'alpha',
			$this->credential_metadata( 'Temporary credential' ),
			'synthetic-temporary-value',
			function ( string $temporary_id ): void {
				self::assertNull( $this->secrets->credential_material( 'alpha' ) );
				$temporary = $this->secrets->credential_material( 'alpha', $temporary_id );
				self::assertSame( $temporary_id, $temporary['id'] ?? null );
				self::assertSame( 'temporary', $temporary['source'] ?? null );
			}
		);

		$sole_explicit = $this->secrets->credential_material( 'alpha', 'alpha-credential' );
		self::assertSame( 'alpha-credential', $sole_explicit['id'] ?? null );
		self::assertSame( 'synthetic-alpha-value', $sole_explicit['secret'] ?? null );

		$this->secrets->save_credential( 'alpha', 'another-credential', $this->credential_metadata( 'Another credential' ), 'synthetic-another-value' );
		$this->reset_policy_events();
		self::assertNull( $this->secrets->credential_material( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );

		foreach ( array(
			'alpha-credential'   => 'synthetic-alpha-value',
			'another-credential' => 'synthetic-another-value',
		) as $id => $expected_secret ) {
			$resolved = $this->secrets->credential_material( 'alpha', $id );
			self::assertSame( $id, $resolved['id'] ?? null, $id );
			self::assertSame( $expected_secret, $resolved['secret'] ?? null, $id );
		}
	}

	public function test_default_constant_credential_precedes_stored_material_without_stored_policy_callbacks(): void {
		$this->seed_representative_document();
		$before        = hash_file( 'sha256', $this->path );
		$this->secrets = $this->new_secrets( array( 'RAN_BOOSTER_ALPHA_TOKEN' => 'synthetic-alpha-overlay-value' ), $this->policies );
		$this->reset_policy_events();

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

	/** @param array<string, mixed> $constants */
	#[DataProvider( 'bounded_webhook_candidate_read_cases' )]
	public function test_requested_webhook_read_revalidates_only_its_bounded_candidates_outside_lock(
		bool $seed_representative,
		int $expected_count,
		array $constants
	): void {
		if ( array() !== $constants ) {
			$this->secrets = $this->new_secrets( $constants, $this->policies );
		}
		if ( $seed_representative ) {
			$this->seed_representative_document();
		} else {
			$this->save_alpha_webhooks( $expected_count );
		}
		$this->reset_policy_events();

		$materials = $this->secrets->webhook_materials( 'alpha' );

		self::assertCount( $expected_count, $materials );
		self::assertArrayNotHasKey( SecretsFile::CONSTANT_PROFILE, $materials );
		$this->assert_unlocked_policy_calls( array( 'alpha:webhook:normalize' => $expected_count ) );
	}

	/** @return array<string, array{bool, int, array<string, mixed>}> */
	public static function bounded_webhook_candidate_read_cases(): array {
		return array(
			'representative subset'               => array( true, 2, array() ),
			'default limit (16)'                  => array( false, SecretsFile::DEFAULT_WEBHOOK_PROFILES, array() ),
			'ceiling limit (64) ignores constant' => array(
				false,
				SecretsFile::MAXIMUM_WEBHOOK_PROFILES,
				array(
					'RAN_BOOSTER_MAX_WEBHOOK_SECRETS'  => SecretsFile::MAXIMUM_WEBHOOK_PROFILES,
					'RAN_BOOSTER_ALPHA_WEBHOOK_SECRET' => str_repeat( 'w', 32 ),
				),
			),
		);
	}

	#[DataProvider( 'replace_normalization_cases' )]
	public function test_replace_normalizes_only_the_changed_record_outside_lock( string $kind, string $id, string $label ): void {
		$this->seed_representative_document();
		$this->reset_policy_events();

		$this->save_alpha_record( $this->secrets, $kind, $id, $label, null );

		$this->assert_unlocked_policy_calls( array( 'alpha:' . $kind . ':normalize' => 1 ), require_plaintext: true );
	}

	/** @return array<string, array{string, string, string}> */
	public static function replace_normalization_cases(): array {
		return array(
			'credential' => array( 'credential', 'alpha-credential', 'Alpha credential renamed' ),
			'webhook'    => array( 'webhook', 'alpha-owner-one', 'Alpha owner renamed' ),
		);
	}

	public function test_empty_reads_call_only_the_requested_overlay_policy_and_do_not_create_storage(): void {
		$this->reset_policy_events();

		self::assertSame( array(), $this->secrets->credential_profiles( 'alpha' ) );
		self::assertSame( array(), $this->secrets->webhook_profiles( 'alpha' ) );
		self::assertFalse( $this->secrets->verify_and_secure() );
		self::assertFalse( $this->secrets->has_healthy_managed_storage() );

		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );
		self::assertFileDoesNotExist( $this->path );
		self::assertFileDoesNotExist( $this->path . '.lock' );
	}

	public function test_over_limit_webhook_candidate_read_refuses_before_any_provider_policy_runs(): void {
		$constant      = array( 'RAN_BOOSTER_ALPHA_WEBHOOK_SECRET' => str_repeat( 'w', 32 ) );
		$this->secrets = $this->new_secrets( array_replace( $constant, array( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' => 20 ) ), $this->policies );
		$this->save_alpha_webhooks( 20 );

		// The limit falls back to 16 and the upgraded policy would reject every stored record.
		$lowered = $this->single_provider_secrets( 'alpha', credential: true, webhook: true, reject_stored_material: true, constants: $constant );

		$failure = self::assert_throws(
			InvalidWebhookInput::class,
			static fn (): array => $lowered->webhook_materials( 'alpha', intake: true ),
			'An over-limit intake candidate set must be refused.'
		);
		self::assertSame( InvalidWebhookInput::CAPACITY, $failure->reason );
		self::assertSame( SecretsFile::DEFAULT_WEBHOOK_PROFILES, $failure->limit );
		$this->assert_unlocked_policy_calls( array(), self::ISOLATED_CHANNEL, 'No provider policy, including the constant overlay, runs for an over-limit set.' );

		$policy    = $this->new_policy( 'alpha', self::ISOLATED_CHANNEL, true );
		$request   = new WebhookRequest( ProviderCode::parse( 'alpha' ), '{}', array( 'x-fixture-signature' => 'sha256=' . str_repeat( 'a', 64 ) ), $policy->get_retained_headers() );
		$rejection = self::assert_throws(
			WebhookRejected::class,
			static fn (): SignedWebhookVerification => ( new SignedWebhookVerifier( $lowered ) )->verify( $request, $policy ),
			'Verification must fail closed above the limit.'
		);
		self::assertSame( 'profiles_over_limit', $rejection->get_reason(), 'The limit outranks secret_store_unavailable from rejected stored material.' );
		self::assertSame( 401, $rejection->get_status_code() );
		$this->assert_unlocked_policy_calls( array(), self::ISOLATED_CHANNEL );

		// Management readers are not intake: they still normalize and resolve every saved profile.
		$this->reset_policy_events();
		self::assertCount( 20, $this->new_secrets( $constant, $this->policies )->webhook_materials( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:webhook:normalize' => 20 ) );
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

		$this->reset_policy_events();
		$material = $this->secrets->credential_material( 'alpha', SecretsFile::CONSTANT_PROFILE );
		self::assertSame( 'constant', $material['source'] ?? null );
		$this->assert_unlocked_policy_calls(
			array(
				'alpha:credential:constants' => 1,
				'alpha:credential:normalize' => 1,
			)
		);
		self::assertSame( array( 'RAN_BOOSTER_ALPHA_TOKEN', 'RAN_BOOSTER_ALPHA_UNUSED' ), $this->policy_constant_names( 'alpha', 'credential' ) );

		$this->reset_policy_events();
		self::assertArrayNotHasKey( SecretsFile::CONSTANT_PROFILE, $this->secrets->webhook_materials( 'alpha' ), 'Webhook secrets are intentionally unsupported in wp-config constants.' );
		$this->assert_unlocked_policy_calls( array( 'alpha:webhook:normalize' => 2 ) );

		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
		$plaintext = $this->decrypted_document();
		foreach ( array(
			'credential overlay' => 'synthetic-alpha-overlay-value',
			'webhook overlay'    => str_repeat( 'w', 32 ),
			'constant profile'   => SecretsFile::CONSTANT_PROFILE,
		) as $label => $forbidden ) {
			self::assertFalse( str_contains( $plaintext, $forbidden ), $label . ' entered the sidecar.' );
		}
	}

	public function test_inactive_provider_records_stay_opaque_and_survive_an_unrelated_canonical_rewrite(): void {
		$this->seed_representative_document();
		$before         = $this->decoded_document();
		$active_secrets = $this->single_provider_secrets( 'beta', credential: true, webhook: true );

		self::assertArrayHasKey( 'beta-credential', $active_secrets->credential_profiles( 'beta' ), 'The active provider could not read its display-safe profile.' );
		$this->assert_unlocked_policy_calls( array( 'beta:credential:constants' => 1 ), self::ISOLATED_CHANNEL );

		$this->reset_policy_events( self::ISOLATED_CHANNEL );
		$active_secrets->save_credential( 'beta', 'beta-credential', $this->credential_metadata( 'Beta credential renamed' ), null );
		$after = $this->decoded_document();

		foreach ( array( SecretsFile::CREDENTIALS, SecretsFile::WEBHOOKS ) as $section ) {
			self::assertSame(
				$this->record_digest( $before[ $section ]['alpha'] ),
				$this->record_digest( $after[ $section ]['alpha'] ),
				$section
			);
		}
		$this->assert_unlocked_policy_calls( array( 'beta:credential:normalize' => 1 ), self::ISOLATED_CHANNEL );
	}

	public function test_self_destruct_filtering_and_purge_remain_core_structural_operations(): void {
		$this->secrets->save_credential( 'alpha', 'expired-credential', $this->credential_metadata( 'Expired credential', true ), 'synthetic-expired-value' );
		$this->secrets->save_credential( 'alpha', 'live-credential', $this->credential_metadata( 'Live credential' ), 'synthetic-live-value' );
		$this->reset_policy_events();

		self::assertArrayNotHasKey( 'expired-credential', $this->secrets->credential_profiles( 'alpha' ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:constants' => 1 ) );

		$this->reset_policy_events();
		self::assertNull( $this->secrets->credential_material( 'alpha', 'expired-credential' ) );
		$this->assert_unlocked_policy_calls( array() );

		$this->reset_policy_events();
		self::assertSame( array( 'alpha' => array( 'expired-credential' ) ), $this->secrets->purge_expired_credentials() );
		$this->assert_unlocked_policy_calls( array() );
	}

	public function test_portability_validates_once_outside_lock_on_first_and_idempotent_import(): void {
		$this->secrets->save_credential( 'alpha', 'alpha-credential', $this->credential_metadata( 'Alpha credential' ), 'synthetic-alpha-value' );
		$credential = $this->portable_credential( array( 'tenant' => 'fixture' ) );
		$blueprint  = $this->portable_blueprint( $credential );
		$this->reset_policy_events();

		$ids = $this->secrets->import_credentials_if_absent( $blueprint, $credential );
		self::assertCount( 1, $ids );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ) );

		$this->reset_policy_events();
		self::assertSame( $ids, $this->secrets->import_credentials_if_absent( $blueprint, $credential ) );
		$this->assert_unlocked_policy_calls( array( 'alpha:credential:normalize' => 1 ) );
	}

	/** @param array<string, mixed> $configuration */
	#[DataProvider( 'idempotent_blueprint_import_cases' )]
	public function test_reimporting_an_unchanged_blueprint_reuses_its_credential_without_a_write( array $configuration ): void {
		$credential = $this->portable_credential( $configuration );
		$blueprint  = $this->portable_blueprint( $credential );
		$ids        = $this->secrets->import_credentials_if_absent( $blueprint, $credential );
		$before     = hash_file( 'sha256', $this->path );
		$reread     = PackageBlueprint::from_json( $blueprint->canonical_json() );

		self::assertCount( 1, $ids );
		self::assertSame( $configuration, $this->decoded_document()[ SecretsFile::CREDENTIALS ]['alpha'][ $ids[0] ]['configuration'] );
		self::assertSame( $ids, $this->secrets->import_credentials_if_absent( $reread, $reread->credentials[0] ) );
		self::assertSame( $ids, $this->secrets->import_credentials_if_absent( $blueprint, $this->portable_credential( $configuration ) ) );
		self::assertSame( $before, hash_file( 'sha256', $this->path ) );
		self::assertCount( 1, $this->secrets->credential_profiles( 'alpha' ) );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function idempotent_blueprint_import_cases(): array {
		return array(
			'configured'          => array( array( 'tenant' => 'fixture' ) ),
			'empty configuration' => array( array() ),
		);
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
		self::assertSame( 'synthetic-portable-value', $this->secrets->credential_material( 'alpha', $original_ids[0] )['secret'] ?? null );
		self::assertSame( $tag_before, $this->secrets->credential_material_tag( 'alpha', $original_ids[0] ) );
		self::assertSame( $hash_before, hash_file( 'sha256', $this->path ) );
	}

	public function test_shared_profile_credentials_with_distinct_blueprint_bindings_project_distinct_ids_even_after_provider_normalization(): void {
		$catalog = new ProviderSecretPolicyCatalog();
		$catalog->register( ProviderCode::parse( 'alpha' ), $this->new_policy( 'alpha', self::DEFAULT_CHANNEL, forced_configuration: array( 'owner' => '' ) ), null );

		$secrets        = $this->new_isolated_secrets( 'distinct-bindings-secrets.json', $catalog );
		$first_package  = new BlueprintPackage( 'plugin', 'fixture/first.php', 'First', 'alpha', 'repo-1', 'fixture/first', 'main', null );
		$second_package = new BlueprintPackage( 'plugin', 'fixture/second.php', 'Second', 'alpha', 'repo-2', 'fixture/second', 'main', null );
		$bind           = static fn ( string $id ): array => array(
			array(
				'type'       => 'plugin',
				'identifier' => $id,
			),
		);
		$first          = $this->portable_credential(
			array(),
			array(
				'secret'   => 'synthetic-first-value',
				'packages' => $bind( 'fixture/first.php' ),
			)
		);
		$second         = $this->portable_credential(
			array( 'owner' => '' ),
			array(
				'secret'   => 'synthetic-second-value',
				'packages' => $bind( 'fixture/second.php' ),
			)
		);
		$first_rotated  = $this->portable_credential(
			array(),
			array(
				'secret'   => 'synthetic-first-rotated-value',
				'packages' => $bind( 'fixture/first.php' ),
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
		$this->reset_policy_events();

		self::assert_throws(
			RuntimeException::class,
			fn (): array => $this->secrets->import_credentials_if_absent( $blueprint, $needle ),
			'A credential outside the blueprint was imported.',
			'The portability credential is not part of this blueprint.'
		);
		$this->assert_unlocked_policy_calls( array() );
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

	#[DataProvider( 'corrupted_sidecar_cases' )]
	public function test_tampered_non_canonical_and_malformed_sidecars_fail_before_policy( string $mode ): void {
		$this->seed_representative_document();
		if ( 'tampered' === $mode ) {
			$tampered = json_decode( $this->read_raw_sidecar(), true, 4, JSON_THROW_ON_ERROR );
			self::assertIsArray( $tampered );
			$tampered['ciphertext'][12] = 'A' === $tampered['ciphertext'][12] ? 'B' : 'A';
			$this->write_raw_sidecar( self::encode_json( $tampered ) );
		} else {
			$document = $this->decoded_document();
			$this->write_authenticated_document(
				'non_canonical' === $mode
					? array(
						SecretsFile::WEBHOOKS    => $document[ SecretsFile::WEBHOOKS ],
						SecretsFile::CREDENTIALS => $document[ SecretsFile::CREDENTIALS ],
						'schema_version'         => SecretsFile::SCHEMA_VERSION,
					)
					: array(
						'schema_version'         => SecretsFile::SCHEMA_VERSION,
						SecretsFile::CREDENTIALS => 'not-a-provider-map',
						SecretsFile::WEBHOOKS    => array(),
					)
			);
		}

		$this->reset_policy_events();
		$failure = self::assert_throws(
			SecretsStorageUnavailable::class,
			fn (): bool => $this->secrets->has_healthy_managed_storage(),
			'The invalid authenticated sidecar must fail closed.'
		);
		self::assertNotSame( '', $failure->reason() );
		$this->assert_unlocked_policy_calls( array() );
	}

	/** @return array<string, array{string}> */
	public static function corrupted_sidecar_cases(): array {
		return array(
			'tampered ciphertext'                   => array( 'tampered' ),
			'authenticated non-canonical key order' => array( 'non_canonical' ),
			'authenticated malformed shape'         => array( 'malformed' ),
		);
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

		$drifted  = $this->single_provider_secrets( 'alpha', credential: 'credential' === $kind, webhook: 'webhook' === $kind, reject_stored_material: true );
		$profiles = 'credential' === $kind ? $drifted->credential_profiles( 'alpha' ) : $drifted->webhook_profiles( 'alpha' );
		self::assertArrayHasKey( $profile_id, $profiles );
		$this->assert_unlocked_policy_calls( $expected_display_calls, self::ISOLATED_CHANNEL );

		$this->reset_policy_events( self::ISOLATED_CHANNEL );
		self::assert_runtime_failure(
			'credential' === $kind
				? static fn (): ?array => $drifted->credential_material( 'alpha', $profile_id )
				: static fn (): array => $drifted->webhook_materials( 'alpha' )
		);
		$this->assert_unlocked_policy_calls( array( 'alpha:' . $kind . ':normalize' => 1 ), self::ISOLATED_CHANNEL );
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
			$this->save_alpha_record( $this->secrets, $kind, $id, $is_credential ? 'Alpha credential' : 'Alpha owner one', $is_credential ? 'synthetic-alpha-value' : str_repeat( 'a', 32 ) );
		}

		$racer = $this->new_secrets( array(), $this->policies );
		$raced = $this->single_provider_secrets(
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
		$this->assert_unlocked_policy_calls( array( 'alpha:' . $kind . ':normalize' => 1 ), self::ISOLATED_CHANNEL );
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
		self::assertSame( hash( 'sha256', self::encode_json( $document ) ), hash( 'sha256', $this->decrypted_document() ) );
	}

	/** @param \Closure(string, string, \Closure(string, string): bool): bool $on_replace */
	private function new_secrets_bridge( \Closure $on_replace ): SecretsFile {
		return new class( $this->path, $this->policies, $this->key_store, $this->codec, $on_replace ) extends SecretsFile {
			/** @param \Closure(string, string, \Closure(string, string): bool): bool $on_replace */
			public function __construct(
				string $path,
				ProviderSecretPolicyCatalog $policies,
				SiteKeyStore $key_store,
				EncryptedSecretsEnvelopeCodec $codec,
				private readonly \Closure $on_replace
			) {
				parent::__construct( $path, array(), $policies, $key_store, $codec );
			}

			protected function replace_file( string $source, string $destination ): bool {
				return ( $this->on_replace )( $source, $destination, parent::replace_file( ... ) );
			}
		};
	}

	private function new_store(): EncryptedSecretsStore {
		$bridge = new class( $this->path, array(), $this->policies, $this->key_store, $this->codec ) extends SecretsFile {
			public function build_store(
				string $path,
				SiteKeyStore $key_store,
				EncryptedSecretsEnvelopeCodec $codec,
				ProviderSecretPolicyCatalog $policies
			): EncryptedSecretsStore {
				return new EncryptedSecretsStore(
					$path,
					false,
					$key_store,
					$codec,
					new PrivateLocationCandidateResolver(),
					new SecretsRuntimeAvailability(),
					new SecretsDocumentCodec( array(), $policies ),
					$this->change_permissions( ... ),
					$this->replace_file( ... ),
					$this->remove_file( ... ),
					$this->write_handle( ... ),
					$this->effective_user_id( ... )
				);
			}
		};

		return $bridge->build_store( $this->path, $this->key_store, $this->codec, $this->policies );
	}

	/** @param array<string, mixed> $constants */
	private function single_provider_secrets(
		string $provider,
		bool $credential = false,
		bool $webhook = false,
		bool $reject_stored_material = false,
		?\Closure $before_normalize = null,
		array $constants = array()
	): SecretsFile {
		$this->reset_policy_events( self::ISOLATED_CHANNEL );
		$policy   = $this->new_policy( $provider, self::ISOLATED_CHANNEL, $reject_stored_material, $before_normalize );
		$policies = new ProviderSecretPolicyCatalog();
		$policies->register( ProviderCode::parse( $provider ), $credential ? $policy : null, $webhook ? $policy : null );

		return $this->new_secrets( $constants, $policies );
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
		return 'credential' === $kind
			? $target->save_credential( 'alpha', $id, $this->credential_metadata( $label ), $secret )
			: $target->save_webhook( 'alpha', $id, $this->webhook_metadata( $label, 'owner-one' ), $secret );
	}

	private function save_alpha_webhooks( int $count ): void {
		foreach ( range( 1, $count ) as $index ) {
			$this->secrets->save_webhook( 'alpha', 'alpha-owner-' . $index, $this->webhook_metadata( 'Alpha owner ' . $index, 'owner-' . $index ), str_repeat( 'k', 31 ) . chr( 47 + $index ) );
		}
	}

	private function seed_representative_document(): void {
		$this->secrets->save_credential( 'alpha', 'alpha-credential', $this->credential_metadata( 'Alpha credential' ), 'synthetic-alpha-value' );
		$this->secrets->save_credential( 'beta', 'beta-credential', $this->credential_metadata( 'Beta credential' ), 'synthetic-beta-value' );
		$this->secrets->save_webhook( 'alpha', 'alpha-owner-one', $this->webhook_metadata( 'Alpha owner one', 'owner-one' ), str_repeat( 'a', 32 ) );
		$this->secrets->save_webhook( 'alpha', 'alpha-owner-two', $this->webhook_metadata( 'Alpha owner two', 'owner-two' ), str_repeat( 'b', 32 ) );
		$this->secrets->save_webhook( 'beta', 'beta-owner-one', $this->webhook_metadata( 'Beta owner one', 'owner-one' ), str_repeat( 'c', 32 ) );
	}

	/** @return array<string, mixed> */
	private function credential_metadata( string $label, bool $expired = false ): array {
		$metadata = array(
			'label'         => $label,
			'kind'          => 'api-key',
			'configuration' => array( 'tenant' => 'fixture' ),
		);

		return $expired ? array_replace(
			$metadata,
			array(
				'self_destruct' => true,
				'destroy_on'    => '2020-01-01',
			)
		) : $metadata;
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
			array_replace(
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

	private function catalog(): ProviderSecretPolicyCatalog {
		$catalog = new ProviderSecretPolicyCatalog();
		foreach ( array( 'alpha', 'beta' ) as $provider ) {
			$policy = $this->new_policy( $provider, self::DEFAULT_CHANNEL );
			$catalog->register( ProviderCode::parse( $provider ), $policy, $policy );
		}

		return $catalog;
	}

	/**
	 * @param array<string, mixed>|null $forced_configuration
	 * @return ProviderCredentialPolicy&ProviderWebhookPolicy
	 */
	private function new_policy(
		string $provider,
		string $channel,
		bool $reject_stored_material = false,
		?\Closure $before_normalize = null,
		?array $forced_configuration = null
	): ProviderCredentialPolicy {
		return new class( $provider, $channel, $this->record_policy_event( ... ), $reject_stored_material, $before_normalize, $forced_configuration ) implements ProviderCredentialPolicy, ProviderWebhookPolicy {
			/**
			 * @param \Closure(string, string, string, string, bool, list<string>=): void $record
			 * @param array<string, mixed>|null                                           $forced_configuration
			 */
			public function __construct(
				private readonly string $provider,
				private readonly string $channel,
				private readonly \Closure $record,
				private readonly bool $reject_stored_material,
				private readonly ?\Closure $before_normalize,
				private readonly ?array $forced_configuration
			) {
			}

			public function get_provider(): ProviderCode {
				return ProviderCode::parse( $this->provider );
			}

			public function normalize_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] mixed $secret ): array {
				$this->record_normalize( 'credential', $secret );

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

			public function credential_from_constants( #[\SensitiveParameter] array $constants ): ?array {
				( $this->record )( $this->channel, $this->provider, 'credential', 'constants', false, array_keys( $constants ) );
				$secret = $constants[ 'RAN_BOOSTER_' . strtoupper( $this->provider ) . '_TOKEN' ] ?? null;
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

			public function validate_submitted_credential( #[\SensitiveParameter] array $metadata, #[\SensitiveParameter] string $secret ): void {
				unset( $metadata, $secret );
			}

			public function get_retained_headers(): array {
				return array( 'x-fixture-signature' );
			}

			public function get_signature_header(): string {
				return 'x-fixture-signature';
			}

			public function normalize_webhook( array $metadata, #[\SensitiveParameter] mixed $secret ): array {
				$this->record_normalize( 'webhook', $secret );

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
				unset( $verification, $repository_authority_id, $repository );
				return false;
			}

			public function repository_target_matches( string $target, string $repository_locator ): bool {
				return $target === $repository_locator;
			}

			private function record_normalize( string $kind, mixed $secret ): void {
				( $this->record )( $this->channel, $this->provider, $kind, 'normalize', is_string( $secret ) && '' !== $secret );
				if ( null !== $this->before_normalize ) {
					( $this->before_normalize )();
				}
				if ( $this->reject_stored_material ) {
					throw new RuntimeException( 'The upgraded synthetic policy rejects the stored ' . $kind . '.' );
				}
			}
		};
	}

	/** @param array<string, mixed> $constants */
	private function new_secrets( array $constants, ProviderSecretPolicyCatalog $policies ): SecretsFile {
		return new SecretsFile( $this->path, $constants, $policies, $this->key_store, $this->codec );
	}

	/** @return array<string, mixed> */
	private function decoded_document(): array {
		$document = json_decode( $this->decrypted_document(), true, 16, JSON_THROW_ON_ERROR );
		self::assertIsArray( $document );

		return $document;
	}

	/** @param array<string, mixed> $records */
	private function record_digest( array $records ): string {
		return hash( 'sha256', self::encode_json( $records, false ) );
	}

	private function decrypted_document(): string {
		$key = $this->key_store->load( false );
		self::assertIsString( $key );

		return $this->codec->decrypt( $this->read_raw_sidecar(), $key );
	}

	private function read_raw_sidecar(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read exact local fixture/source bytes for the boundary assertion without WordPress filesystem indirection.
		return (string) file_get_contents( $this->path );
	}

	private function write_raw_sidecar( string $contents, bool $chmod = true ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write exact disposable fixture bytes to exercise native filesystem boundaries.
		self::assertNotFalse( file_put_contents( $this->path, $contents ) );
		if ( $chmod ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Set native POSIX permission bits required by the private-path security assertion.
			self::assertTrue( chmod( $this->path, 0600 ) );
		}
	}

	/** @param array<string, mixed> $document */
	private function write_authenticated_document( array $document ): void {
		$key = $this->key_store->load( false );
		self::assertIsString( $key );
		$this->write_raw_sidecar( $this->codec->encrypt( self::encode_json( $document ), $key ) );
	}

	/** @param array<array-key, mixed> $data */
	private static function encode_json( array $data, bool $trailing_newline = true ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Preserve native JSON bytes for the isolated fixture/trace assertion without loading WordPress.
		$json = json_encode( $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return $trailing_newline ? $json . "\n" : $json;
	}

	/** @param list<string> $names */
	private function record_policy_event(
		string $channel,
		string $provider,
		string $kind,
		string $method,
		bool $has_plaintext,
		array $names = array()
	): void {
		$this->policy_events[ $channel ][] = array(
			'provider'      => $provider,
			'kind'          => $kind,
			'method'        => $method,
			'has_plaintext' => $has_plaintext,
			'lock_held'     => $this->lock_is_held(),
			'names'         => $names,
		);
	}

	private function reset_policy_events( string $channel = self::DEFAULT_CHANNEL ): void {
		$this->policy_events[ $channel ] = array();
	}

	/** @param array<string, int> $expected_counts */
	private function assert_unlocked_policy_calls(
		array $expected_counts,
		string $channel = self::DEFAULT_CHANNEL,
		string $message = '',
		bool $require_plaintext = false
	): void {
		$counts = array();
		$locked = 0;
		foreach ( $this->policy_events[ $channel ] ?? array() as $event ) {
			$key            = $event['provider'] . ':' . $event['kind'] . ':' . $event['method'];
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			if ( $event['lock_held'] ) {
				++$locked;
			}
			if ( $require_plaintext && 'normalize' === $event['method'] ) {
				self::assertTrue( $event['has_plaintext'], $message );
			}
		}
		ksort( $counts, SORT_STRING );

		self::assertSame( $expected_counts, $counts, $message );
		self::assertSame( 0, $locked, $message );
	}

	/** @return list<string> */
	private function policy_constant_names( string $provider, string $kind ): array {
		foreach ( $this->policy_events[ self::DEFAULT_CHANNEL ] ?? array() as $event ) {
			if ( $provider === $event['provider'] && $kind === $event['kind'] && 'constants' === $event['method'] ) {
				return $event['names'];
			}
		}

		return array();
	}

	private function lock_is_held(): bool {
		$lock_path = $this->path . '.lock';
		if ( ! is_file( $lock_path ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Use the native stream required by the fixture lock-contention contract.
		$handle = fopen( $lock_path, 'r+b' );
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
