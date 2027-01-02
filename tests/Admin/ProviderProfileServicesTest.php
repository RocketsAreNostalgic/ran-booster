<?php
/**
 * Headless unit tests for provider credential, webhook, and storage collaborators.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RAN\Admin\{CredentialProfileService, CredentialRequestException, ManagedPackageWebhookAuthorityResolver, WebhookProfileService};
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\RepositoryProvider\{CredentialValidationResult, CredentialValidator, ProviderCode, ProviderCredentialPolicy, ProviderCredentialPolicySupplier, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog, ProviderWebhookPolicy, PublicRepositoryBrowseMetadata, RepositoryBrowser, RepositoryProvider, WebhookNormalizer};
use RAN\RepositoryProvider\Admin\{CredentialFieldMetadata, CredentialKindMetadata, ProviderAdminMetadata, WebhookScopeMetadata};
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult, SecretsStorageUnavailable};
use RAN\Storage\{CredentialUsageReader, PluginRepository, ThemeRepository};
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore};
use RAN\Webhook\WebhookStateStore;
use RAN\WordPress\WordPressUpdaterLock;

/** Exercises storage auto-provisioning, webhook profile invalidation, and credential profile security invariants. */
final class ProviderProfileServicesTest extends TestCase {
	use AssertsExceptions;
	use AssertsMarkupStrings;

	public function test_storage_bootstrapper_saves_directly_or_provisions_once_when_unconfigured(): void {
		$secrets     = $this->createMock( SecretsFile::class );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );
		$provisioner->expects( self::never() )->method( 'provision' );
		$secrets->expects( self::never() )->method( 'bind_provisioned_path' );
		self::assertSame(
			array(
				'id'              => 'cred_123',
				'storage_created' => false,
			),
			SecretsStorageProvisioner::save_with_auto_provision( $secrets, static fn (): string => 'cred_123', $provisioner )
		);

		$secrets_boot     = $this->createMock( SecretsFile::class );
		$provisioner_boot = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner_boot->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( '/private/ran-secrets.php' ) );
		$provisioner_boot->expects( self::once() )->method( 'provision' )->willReturn( SecretsStorageProvisioningResult::pending_verification( '/private/ran-secrets.php' ) );
		$secrets_boot->expects( self::once() )->method( 'bind_provisioned_path' )->with( '/private/ran-secrets.php' );

		$attempts = 0;
		$result   = SecretsStorageProvisioner::save_with_auto_provision(
			$secrets_boot,
			static function () use ( &$attempts ): string {
				if ( 1 === ++$attempts ) {
					throw new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
				}
				return 'cred_bootstrapped';
			},
			$provisioner_boot
		);
		self::assertSame( 2, $attempts );
		self::assertSame(
			array(
				'id'              => 'cred_bootstrapped',
				'storage_created' => true,
			),
			$result
		);
	}

	public function test_storage_bootstrapper_rethrows_auth_failures_and_maps_unwritable_wp_config(): void {
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );
		self::assert_throws(
			SecretsStorageUnavailable::class,
			fn () => SecretsStorageProvisioner::save_with_auto_provision(
				$this->createStub( SecretsFile::class ),
				static fn (): never => throw new SecretsStorageUnavailable( 'Auth failed.', SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED ),
				$provisioner
			),
			'Non-unconfigured storage failures must rethrow.'
		);

		$unwritable = $this->createMock( SecretsStorageProvisioner::class );
		$unwritable->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', 'Not writable.' ) );
		$unwritable->expects( self::never() )->method( 'provision' );
		$error = self::assert_throws(
			CredentialRequestException::class,
			fn () => SecretsStorageProvisioner::save_with_auto_provision(
				$this->createStub( SecretsFile::class ),
				static fn (): never => throw new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED ),
				$unwritable,
				on_failure: CredentialRequestException::storage_setup_failed( ... )
			),
			'Unwritable wp-config must map to actionable error.'
		);
		self::assertStringContainsString( 'Nothing was saved. wp-config.php is not writable', $error->getMessage() );
	}

	public function test_webhook_profile_service_enforces_removable_profiles_and_reports_rotation(): void {
		$provider = ProviderCode::parse( 'fixture' );
		$registry = new ProviderRegistry( array( $this->webhook_and_browser_provider( $provider ) ) );
		$secrets  = $this->createMock( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn(
			array(
				'hook_immutable' => array(
					'source'     => 'constant',
					'immutable'  => true,
					'configured' => true,
				),
				'hook_saved'     => array(
					'label'        => 'Owner hook',
					'scope'        => 'owner',
					'target'       => 'acme',
					'authority_id' => '',
					'origin'       => 'manual',
					'source'       => 'file',
					'immutable'    => false,
					'configured'   => true,
				),
			)
		);
		$secrets->expects( self::once() )->method( 'save_webhook' )->willReturnCallback(
			static function ( ProviderCode $code, ?string $id, array $profile, string $secret, ?bool &$value_changed ): string {
				unset( $code, $id, $profile, $secret );
				$value_changed = true;
				return 'hook_saved';
			}
		);

		$service = new WebhookProfileService( $registry, $secrets, new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ) );
		$saved   = $service->save( $provider, null, 'Owner hook', 'owner', 'acme', str_repeat( 's', 32 ) );
		self::assertSame( 'Webhook secret saved.', $saved['message'] );
		self::assertSame( 'hook_saved', $saved['rotated_webhook'] );
		self::assertSame( 'hook_saved', $service->assert_removable( $provider, 'hook_saved' ) );

		self::assert_throws(
			CredentialRequestException::class,
			static fn () => $service->assert_removable( $provider, 'hook_immutable' ),
			'Immutable webhook must not be removable.',
			'Choose a saved webhook secret to remove.'
		);
	}

	/** @return array<string, array{string, string, string, string, bool, bool}> */
	public static function webhook_verification_invalidation_cases(): array {
		return array(
			'label-only edit preserves verification' => array( 'save', 'owner', 'acme', '', false, false ),
			'value rotation clears verification'     => array( 'save', 'owner', 'acme', str_repeat( 'n', 32 ), true, true ),
			'scope change clears verification'       => array( 'save', 'repository', 'acme/site', '', false, true ),
			'target change clears verification'      => array( 'save', 'owner', 'other-org', '', false, true ),
			'profile deletion clears verification'   => array( 'delete', 'owner', 'acme', '', false, true ),
		);
	}

	#[DataProvider( 'webhook_verification_invalidation_cases' )]
	public function test_webhook_profile_service_clears_verified_state_only_on_value_scope_target_or_delete(
		string $operation,
		string $scope,
		string $target,
		string $secret,
		bool $value_changed,
		bool $expect_cleared
	): void {
		$provider = ProviderCode::parse( 'fixture' );
		$registry = new ProviderRegistry( array( $this->webhook_and_browser_provider( $provider ) ) );
		$profiles = array(
			'hook_saved' => array(
				'label'        => 'Owner hook',
				'scope'        => 'owner',
				'target'       => 'acme',
				'authority_id' => '',
				'origin'       => 'manual',
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
			),
		);
		$secrets  = $this->createMock( SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturnCallback(
			static function () use ( &$profiles ): array {
				return $profiles;
			}
		);
		if ( 'save' === $operation ) {
			$secrets->expects( self::once() )->method( 'save_webhook' )->willReturnCallback(
				static function ( ProviderCode $code, ?string $id, array $profile, string $raw_secret, ?bool &$changed ) use ( &$profiles, $value_changed ): string {
					unset( $code, $raw_secret );
					$changed         = $value_changed;
					$profiles[ $id ] = array_merge( $profiles[ $id ], $profile );
					return (string) $id;
				}
			);
		} else {
			$secrets->expects( self::once() )->method( 'delete_webhook' )->with( $provider, 'hook_saved' )->willReturnCallback(
				static function () use ( &$profiles ): bool {
					unset( $profiles['hook_saved'] );
					return true;
				}
			);
		}

		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		$state   = new WebhookStateStore(
			static function ( string $o, mixed $e, mixed $replacement ) use ( &$storage ): bool {
				unset( $o, $e );
				$storage['exists'] = true;
				$storage['value']  = $replacement;
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);
		$state->record_verified( 'fixture', '101', '2026-09-01T00:00:00Z', 'hook_saved' );
		$state->record_upsert( 'fixture', '202', 'wh_0123456789abcdef01234567', 2 );
		$state->record_verified( 'fixture', '202', '2026-09-01T00:00:00Z', 'hook_saved' );
		$state->record_verified( 'fixture', '303', '2026-09-01T00:00:00Z', 'other_hook' );

		$package = $this->createStub( \RAN\Package::class );
		$package->method( 'get_source' )->willReturn( \RAN\PackageSource::BRANCH );
		$package->method( 'get_provider_code' )->willReturn( 'fixture' );
		$package->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( 'fixture', 'acme/site', 'R_site', 'main' ) );
		$package->method( 'get_provider_repository_id' )->willReturn( 'R_site' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'site/site.php' => $package ) );

		$service = new WebhookProfileService( $registry, $secrets, new ManagedPackageWebhookAuthorityResolver( $plugins, $this->createStub( ThemeRepository::class ) ), null, $state );
		'save' === $operation ? $service->save( $provider, 'hook_saved', 'Renamed hook', $scope, $target, $secret ) : $service->delete( $provider, 'hook_saved' );

		self::assertSame( 'other_hook', $state->find( 'fixture', '303' )['last_verified_secret_id'] ?? null );
		$retained = $state->find( 'fixture', '202' );
		self::assertIsArray( $retained );
		self::assertSame( $expect_cleared ? null : '2026-09-01T00:00:00Z', $state->find( 'fixture', '101' )['last_verified_at'] ?? null );
		self::assertSame( $expect_cleared ? null : '2026-09-01T00:00:00Z', $retained['last_verified_at'] );
		self::assertSame( $expect_cleared ? null : 'hook_saved', $retained['last_verified_secret_id'] );
		self::assertSame( 'wh_0123456789abcdef01234567', $retained['created_secret_id'] );
		self::assertSame( 2, $retained['created_secret_revision'] );
	}

	public function test_credential_profile_service_validates_urls_sanitizes_policy_errors_and_saves_lookup(): void {
		foreach ( array(
			'https://git.example.com/api/v3'      => true,
			'https://git.example.com/org%20space' => true,
			'http://git.example.com/api/v3'       => false,
			'https://user:pass@git.example.com'   => false,
			'ftp://git.example.com'               => false,
			''                                    => false,
		) as $url => $expected ) {
			self::assertSame( $expected, CredentialProfileService::is_valid_credential_url( $url ), $url );
		}

		// Normalized URL fields pass host-determining and access-change checks without requiring secret re-entry.
		$self_hosted_code = ProviderCode::parse( 'gl-fixture' );
		$self_hosted_kind = new CredentialKindMetadata( 'self-hosted', 'Self-hosted token', 'Token', fields: array( new CredentialFieldMetadata( 'api_url', 'Instance URL', 'url', true ) ) );
		$policy           = new StandardCredentialPolicy( $self_hosted_code, array( $self_hosted_kind ) );
		$stored_profiles  = array();
		$url_secrets      = $this->in_memory_credential_secrets(
			$stored_profiles,
			static function ( array $metadata, ?string $id ) use ( $policy ): array {
				$normalized = $policy->normalize_credential( $metadata, 'retained-secret' );
				return array(
					$id ?? 'cred_url',
					array(
						'label'         => $normalized['label'],
						'kind'          => $normalized['kind'],
						'configuration' => $normalized['configuration'],
						'source'        => 'file',
						'immutable'     => false,
						'self_destruct' => $metadata['self_destruct'],
						'destroy_on'    => $metadata['destroy_on'],
						'configured'    => true,
					),
				);
			}
		);
		$url_evidence     = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$url_evidence->expects( self::never() )->method( 'bump_profile_generation' );
		$url_service = $this->credential_profile_service(
			new ProviderRegistry( array( $this->provider_with_admin_and_policy( $self_hosted_code, new ProviderAdminMetadata( array( $self_hosted_kind ), array() ), $policy ) ) ),
			$url_secrets,
			evidence: $url_evidence
		);

		self::assertSame( 'cred_url', $url_service->save( $self_hosted_code, null, 'Self-hosted', 'self-hosted', array( 'api_url' => 'https://GIT.EXAMPLE.COM:443/gitlab/' ), 'glpat-secret-value' )['id'] );
		self::assertSame( 'https://git.example.com/gitlab', $stored_profiles['cred_url']['configuration']['api_url'] );
		self::assertSame( 'cred_url', $url_service->save( $self_hosted_code, 'cred_url', 'Self-hosted renamed', 'self-hosted', array( 'api_url' => 'https://Git.Example.Com/gitlab/' ), '' )['id'] );

		// Raw provider exceptions on submitted secrets are replaced with Core's fixed message (zero secret leakage).
		$strict_code   = ProviderCode::parse( 'strict-prefix' );
		$strict_kind   = new CredentialKindMetadata( 'pat', 'Personal token', 'Token', fields: array() );
		$strict_policy = $this->createStub( ProviderCredentialPolicy::class );
		$strict_policy->method( 'get_provider' )->willReturn( $strict_code );
		$strict_policy->method( 'normalize_credential' )->willReturnCallback(
			static fn ( array $metadata, string $secret ): array => str_starts_with( $secret, 'glpat-' )
				? array(
					'label'         => (string) ( $metadata['label'] ?? '' ),
					'kind'          => (string) ( $metadata['kind'] ?? '' ),
					'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
					'secret'        => $secret,
				)
				: throw new \RuntimeException( 'Raw policy failure leaking ' . $secret )
		);
		$strict_profiles = array(
			'cred_strict' => array(
				'label'         => 'Original',
				'kind'          => 'pat',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'self_destruct' => false,
				'destroy_on'    => null,
				'configured'    => true,
			),
		);
		$strict_service  = $this->credential_profile_service(
			new ProviderRegistry( array( $this->provider_with_admin_and_policy( $strict_code, new ProviderAdminMetadata( array( $strict_kind ), array() ), $strict_policy ) ) ),
			$this->in_memory_credential_secrets(
				$strict_profiles,
				static fn ( array $metadata, ?string $id ): array => array( $id ?? 'cred_strict', array_merge( $strict_profiles[ $id ?? 'cred_strict' ], $metadata ) )
			)
		);
		self::assertSame( 'cred_strict', $strict_service->save( $strict_code, 'cred_strict', 'Renamed', 'pat', array(), '' )['id'] );

		$secret_failure = self::assert_throws(
			\RuntimeException::class,
			static fn () => $strict_service->save( $strict_code, null, 'Bad secret', 'pat', array(), 'bad-canary-token' ),
			'Raw provider exception on submitted secret must be replaced with Core fixed text.',
			'Provider credential material could not be validated.'
		);
		self::assertStringNotContainsString( 'bad-canary-token', $secret_failure->getMessage() );

		// Public lookup profile updates bump provider generation; removable/swappable guards reject unknown IDs.
		$provider = ProviderCode::parse( 'fixture' );
		$secrets  = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				'cred_active' => array(
					'source'     => 'file',
					'immutable'  => false,
					'configured' => true,
				),
			)
		);
		$lookup_store = new InMemoryPublicRepositoryLookupProfileStore();
		$evidence     = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::exactly( 2 ) )->method( 'bump_provider_generation' )->with( 'fixture' );
		$service = $this->credential_profile_service( new ProviderRegistry( array( $this->webhook_and_browser_provider( $provider ) ) ), $secrets, lookup_store: $lookup_store, evidence: $evidence );

		self::assertSame( 'Default public repository lookup profile saved.', $service->save_public_lookup_profile( $provider, 'cred_active' ) );
		self::assertSame( 'cred_active', $lookup_store->get( 'fixture' ) );
		self::assertSame( 'Public repository lookup will use anonymous access.', $service->save_public_lookup_profile( $provider, '' ) );
		self::assertNull( $lookup_store->get( 'fixture' ) );
		self::assertSame( 'cred_active', $service->assert_removable( $provider, 'cred_active' ) );
		self::assertSame( 'cred_active', $service->assert_swappable( $provider, 'cred_active' ) );
		self::assert_throws( CredentialRequestException::class, static fn () => $service->assert_swappable( $provider, 'cred_missing' ), 'Unknown credential must not be swappable.', 'Choose a saved repository credential to swap.' );
	}

	/** @return array<string, array{array<string, string>, string}> */
	public static function valid_optional_email_cases(): array {
		return array(
			'omitted'    => array( array(), '' ),
			'empty'      => array( array( 'account_email' => '' ), '' ),
			'whitespace' => array( array( 'account_email' => '   ' ), '' ),
			'valid'      => array( array( 'account_email' => 'ops@example.com' ), 'ops@example.com' ),
		);
	}

	/** @param array<string, string> $submitted_configuration */
	#[DataProvider( 'valid_optional_email_cases' )]
	public function test_credential_profile_service_accepts_blank_and_whitespace_optional_email_fields( array $submitted_configuration, string $expected_email ): void {
		$provider       = ProviderCode::parse( 'fixture' );
		$saved_profiles = array();
		$secrets        = $this->in_memory_credential_secrets(
			$saved_profiles,
			static fn ( array $metadata ): array => array( 'cred_saved', $metadata + array( 'configured' => true ) ),
			expected_save_args: array(
				$provider,
				null,
				array(
					'label'         => 'Fixture token',
					'kind'          => 'api-token',
					'configuration' => array( 'account_email' => $expected_email ),
					'self_destruct' => false,
					'destroy_on'    => null,
				),
				'secret-token',
				true,
				false,
			)
		);

		self::assertSame(
			array(
				'id'      => 'cred_saved',
				'message' => 'Repository credential saved.',
				'warning' => false,
			),
			$this->credential_profile_service( $this->email_field_provider_registry( $provider, false ), $secrets )->save( $provider, null, 'Fixture token', 'api-token', $submitted_configuration, 'secret-token' )
		);
	}

	/** @return array<string, array{bool, string, string}> */
	public static function invalid_email_field_cases(): array {
		return array(
			'invalid non-empty optional email' => array( false, 'not-an-email', 'Enter a valid account email address.' ),
			'empty required email'             => array( true, '', 'Complete every required credential field.' ),
			'whitespace required email'        => array( true, '   ', 'Complete every required credential field.' ),
		);
	}

	#[DataProvider( 'invalid_email_field_cases' )]
	public function test_credential_profile_service_rejects_invalid_or_blank_required_email_fields( bool $required, string $email, string $expected_message ): void {
		$provider = ProviderCode::parse( 'fixture' );
		$secrets  = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'save_credential' );

		$exception = self::assert_throws(
			CredentialRequestException::class,
			fn () => $this->credential_profile_service( $this->email_field_provider_registry( $provider, $required ), $secrets )->save( $provider, null, 'Fixture token', 'api-token', array( 'account_email' => $email ), 'secret-token' ),
			'Invalid or missing email field must fail validation before saving.',
			$expected_message
		);
		self::assertSame( 'configuration.account_email', $exception->field );
	}

	/** @return array<string, array{0: int, 1: bool, 2: ?string}> */
	public static function automatic_removal_date_cases(): array {
		return array(
			'past rejected'         => array( -1, true, null ),
			'today auto-remove ok'  => array( 0, true, 'Repository credential saved with automatic removal enabled.' ),
			'future auto-remove ok' => array( 7, true, 'Repository credential saved with automatic removal enabled.' ),
			'past manual-only ok'   => array( -1, false, 'Repository credential saved.' ),
		);
	}

	#[DataProvider( 'automatic_removal_date_cases' )]
	public function test_credential_profile_service_enforces_utc_floor_for_automatic_removal( int $day_offset, bool $self_destruct, ?string $expected_message ): void {
		$provider       = ProviderCode::parse( 'fixture' );
		$registry       = $this->email_field_provider_registry( $provider, false );
		$submitted_date = gmdate( 'Y-m-d', time() + ( $day_offset * 86400 ) );

		if ( null === $expected_message ) {
			$secrets = $this->createMock( SecretsFile::class );
			$secrets->expects( self::never() )->method( 'save_credential' );
			$exception = self::assert_throws(
				CredentialRequestException::class,
				fn () => $this->credential_profile_service( $registry, $secrets )->save( $provider, null, 'Fixture token', 'api-token', array(), 'secret-token', true, $submitted_date, true ),
				'Past automatic removal date must fail before saving.',
				'The automatic removal date must be today or a future date (UTC).'
			);
			self::assertSame( 'expires_on', $exception->field );
			return;
		}

		$saved_profiles = array();
		$secrets        = $this->in_memory_credential_secrets( $saved_profiles, static fn ( array $metadata ): array => array( 'cred_saved', $metadata + array( 'configured' => true ) ), expect_once: true );
		$saved          = $this->credential_profile_service( $registry, $secrets )->save( $provider, null, 'Fixture token', 'api-token', array(), 'secret-token', true, $submitted_date, $self_destruct );
		self::assertSame( array( 'cred_saved', $expected_message, $self_destruct ? $submitted_date : null ), array( $saved['id'], $saved['message'], $saved_profiles['cred_saved']['destroy_on'] ) );
	}

	public function test_saving_second_credential_has_no_fallback_warning_and_deleting_to_default_warns_private_packages(): void {
		$provider       = ProviderCode::parse( 'fixture' );
		$make_profile   = static fn ( string $id, string $label ): array => array(
			'id'            => $id,
			'label'         => $label,
			'kind'          => 'api-token',
			'configuration' => array( 'account_email' => '' ),
			'source'        => 'file',
			'immutable'     => false,
			'configured'    => true,
			'self_destruct' => false,
			'destroy_on'    => null,
		);
		$saved_profiles = array( 'cred_first' => $make_profile( 'cred_first', 'First token' ) );
		$secrets        = $this->in_memory_credential_secrets( $saved_profiles, static fn (): array => array( 'cred_second', $make_profile( 'cred_second', 'Second token' ) ), allow_delete: true );

		$usage_db                    = new \RAN\Tests\Support\CredentialUsageDatabase();
		$usage_db->count             = '2';
		$usage_db->private_count     = '2';
		$usage_db->rows              = array(
			(object) array(
				'type'    => '1',
				'package' => 'private-one/plugin.php',
			),
			(object) array(
				'type'    => '1',
				'package' => 'private-two/plugin.php',
			),
		);
		$usage_db->update_result     = 2;
		$usage_db->post_update_count = '0';

		$evidence = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::never() )->method( 'bump_provider_generation' );
		$evidence->expects( self::exactly( 2 ) )->method( 'bump_profile_generation' );
		$service = $this->credential_profile_service(
			$this->email_field_provider_registry( $provider, false ),
			$secrets,
			usage_reader: new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ),
			evidence: $evidence
		);

		$second = $service->save( $provider, null, 'Second token', 'api-token', array(), 'second-secret' );
		self::assertFalse( $second['warning'] );
		self::assertSame( 'Repository credential saved.', $second['message'] );

		$deleted = $service->delete( $provider, 'cred_first', CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT );
		self::assertTrue( $deleted['warning'] );
		self::assert_contains_all( $deleted['message'], array( '2 connected packages now use default or public access.', 'Private packages will not authenticate until assigned a saved credential.' ) );

		$usage_db->count         = '0';
		$usage_db->private_count = '0';
		$usage_db->rows          = array();
		$usage_db->update_result = 0;
		$sole_deleted            = $service->delete( $provider, 'cred_second', null );
		self::assertFalse( $sole_deleted['warning'] );
		self::assertSame( 'Repository credential removed.', $sole_deleted['message'] );
	}

	public function test_validate_save_input_normalizes_host_url_casing_and_trailing_slash_on_metadata_edit(): void {
		$provider = ProviderCode::parse( 'fixture' );
		$kind     = new CredentialKindMetadata(
			'pat',
			'Personal access token',
			'Token',
			'',
			array( new CredentialFieldMetadata( 'base_url', 'Host URL', 'url', true, host_determining: true ) )
		);
		$policy   = $this->createStub( ProviderCredentialPolicy::class );
		$policy->method( 'get_provider' )->willReturn( $provider );
		$policy->method( 'normalize_credential' )->willReturnCallback(
			static function ( array $metadata ): array {
				$config             = is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array();
				$config['base_url'] = rtrim( strtolower( (string) ( $config['base_url'] ?? '' ) ), '/' );
				return array(
					'configuration' => $config,
					'secret'        => 'placeholder',
				);
			}
		);
		$registry = new ProviderRegistry( array( $this->provider_with_admin_and_policy( $provider, new ProviderAdminMetadata( array( $kind ), array() ), $policy ) ) );
		$profiles = array(
			'cred_host' => array(
				'id'            => 'cred_host',
				'label'         => 'Saved Host',
				'kind'          => 'pat',
				'configuration' => array( 'base_url' => 'https://git.example.com' ),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
			),
		);
		$secrets  = $this->in_memory_credential_secrets( $profiles, static fn (): array => array( 'cred_host', $profiles['cred_host'] ) );
		$service  = $this->credential_profile_service( $registry, $secrets );

		// Equivalent host URL (different casing + trailing slash) must NOT falsely require re-entering the secret.
		self::assertSame(
			array(),
			$service->validate_save_input( $provider, 'cred_host', 'Renamed Host', 'pat', array( 'base_url' => 'https://GIT.EXAMPLE.COM/' ), '' )
		);

		// A genuinely different host without a secret MUST report a secret error.
		self::assertSame(
			array( 'secret' => 'Enter the credential secret again when changing a host setting.' ),
			$service->validate_save_input( $provider, 'cred_host', 'Renamed Host', 'pat', array( 'base_url' => 'https://other.example.com/' ), '' )
		);
	}

	public function test_pre_validation_rejects_invalid_secret_before_first_time_storage_is_provisioned(): void {
		$provider    = ProviderCode::parse( 'fixture' );
		$policies    = new ProviderSecretPolicyCatalog();
		$secrets     = new SecretsFile( null, array(), $policies );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );
		$provisioner->expects( self::never() )->method( 'provision' );
		$checked_ids = array();
		$kind        = new CredentialKindMetadata( 'api-token', 'API token', 'API token', '', array() );
		/** @var RepositoryProvider&ProviderCredentialPolicySupplier&CredentialValidator&Stub $validator */
		$validator = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class, CredentialValidator::class ) );
		$validator->method( 'get_metadata' )->willReturn( new ProviderMetadata( $provider, 'Fixture', 'https://fixture.example/', 'Owner', new ProviderAdminMetadata( array( $kind ), array() ) ) );
		$validator->method( 'get_credential_policy' )->willReturn( new StandardCredentialPolicy( $provider, array( $kind ) ) );
		$validator->method( 'validate_credential' )->willReturnCallback(
			static function ( string $credential_id ) use ( $provider, $secrets, &$checked_ids ): CredentialValidationResult {
				$checked_ids[] = $credential_id;
				if ( 'invalid-first-secret' !== ( $secrets->credential_material( $provider, $credential_id )['secret'] ?? null ) ) {
					throw new \RuntimeException( 'Temporary secret was unavailable before storage provisioning.' );
				}
				return CredentialValidationResult::invalid();
			}
		);
		$lock = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::never() )->method( 'acquire' );
		$service = $this->credential_profile_service( new ProviderRegistry( array( $validator ), $policies ), $secrets, lock: $lock, evidence: new RepositoryBranchCheckEvidenceStore(), provisioner: $provisioner );

		$exception = self::assert_throws(
			CredentialRequestException::class,
			static fn () => $service->save( $provider, null, 'First token', 'api-token', array(), 'invalid-first-secret' ),
			'Definite provider rejection must abort before storage provisioning.'
		);
		self::assertSame( 'secret', $exception->field );
		self::assertCount( 1, $checked_ids );
		self::assertStringStartsWith( 'tmp_', $checked_ids[0] );
	}

	/**
	 * @param array<string, array<string, mixed>>                                           $profiles
	 * @param callable(array<string, mixed>, ?string): array{0:string,1:array<string, mixed>} $on_save
	 * @param ?list<mixed>                                                                  $expected_save_args
	 * @return SecretsFile&MockObject
	 */
	private function in_memory_credential_secrets(
		array &$profiles,
		callable $on_save,
		?array $expected_save_args = null,
		bool $expect_once = false,
		bool $allow_delete = false
	): SecretsFile {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$profiles ): array {
				return $profiles;
			}
		);

		$save_expectation = ( $expect_once || null !== $expected_save_args )
			? $secrets->expects( self::once() )->method( 'save_credential' )
			: $secrets->method( 'save_credential' );
		if ( null !== $expected_save_args ) {
			$save_expectation->with( ...$expected_save_args );
		}
		$save_expectation->willReturnCallback(
			static function ( ProviderCode $code, ?string $id, array $metadata ) use ( &$profiles, $on_save ): string {
				unset( $code );
				[$saved_id, $stored]   = $on_save( $metadata, $id );
				$profiles[ $saved_id ] = $stored;
				return $saved_id;
			}
		);

		if ( $allow_delete ) {
			$secrets->method( 'delete_credential' )->willReturnCallback(
				static function ( ProviderCode $code, string $id ) use ( &$profiles ): bool {
					unset( $code, $profiles[ $id ] );
					return true;
				}
			);
		}

		return $secrets;
	}

	private function email_field_provider_registry( ProviderCode $provider, bool $required ): ProviderRegistry {
		$kind = new CredentialKindMetadata( 'api-token', 'API token', 'API token', '', array( new CredentialFieldMetadata( 'account_email', 'Account email', 'email', $required ) ) );
		return new ProviderRegistry( array( $this->webhook_and_browser_provider( $provider, array( $kind ) ) ) );
	}

	private function credential_profile_service(
		ProviderRegistry $registry,
		SecretsFile $secrets,
		?WordPressUpdaterLock $lock = null,
		?CredentialUsageReader $usage_reader = null,
		?InMemoryPublicRepositoryLookupProfileStore $lookup_store = null,
		?RepositoryBranchCheckEvidenceStore $evidence = null,
		?SecretsStorageProvisioner $provisioner = null
	): CredentialProfileService {
		if ( null === $lock ) {
			$lock = $this->createStub( WordPressUpdaterLock::class );
			$lock->method( 'acquire' )->willReturn( 'lock-token' );
			$lock->method( 'release' )->willReturn( true );
		}

		return new CredentialProfileService(
			$registry,
			$secrets,
			$lock,
			$usage_reader ?? new CredentialUsageReader(),
			$lookup_store ?? new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$evidence ?? $this->createStub( RepositoryBranchCheckEvidenceStore::class ),
			$provisioner
		);
	}

	private function provider_with_admin_and_policy( ProviderCode $code, ProviderAdminMetadata $admin, ProviderCredentialPolicy $credential_policy ): RepositoryProvider {
		/** @var RepositoryProvider&ProviderCredentialPolicySupplier&Stub $provider */
		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class ) );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( $code, 'GitLab Fixture', 'https://git.example.com', 'Group', $admin ) );
		$provider->method( 'get_credential_policy' )->willReturn( $credential_policy );
		$provider->method( 'prepare_archive' )->willThrowException( new \LogicException( 'Not used in unit test.' ) );
		return $provider;
	}

	/** @param list<CredentialKindMetadata> $credential_kinds */
	private function webhook_and_browser_provider( ProviderCode $code, array $credential_kinds = array() ): RepositoryProvider {
		$admin             = new ProviderAdminMetadata(
			$credential_kinds,
			array(
				new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner', 'acme', 'Owner scope.', false ),
				new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository', 'acme/site', 'Repository scope.', true ),
			)
		);
		$credential_policy = $this->createStub( ProviderCredentialPolicy::class );
		$credential_policy->method( 'get_provider' )->willReturn( $code );
		$policy = $this->createStub( ProviderWebhookPolicy::class );
		$policy->method( 'get_provider' )->willReturn( $code );
		$policy->method( 'repository_target_matches' )->willReturnCallback( static fn ( string $left, string $right ): bool => strtolower( $left ) === strtolower( $right ) );

		/** @var RepositoryProvider&ProviderCredentialPolicySupplier&WebhookNormalizer&RepositoryBrowser&Stub $provider */
		$provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class, WebhookNormalizer::class, RepositoryBrowser::class ) );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( $code, 'Fixture', 'https://fixture.example', 'Owner', $admin ) );
		$provider->method( 'get_credential_policy' )->willReturn( $credential_policy );
		$provider->method( 'prepare_archive' )->willThrowException( new \LogicException( 'Not used in unit test.' ) );
		$provider->method( 'get_webhook_policy' )->willReturn( $policy );
		$provider->method( 'get_public_repository_browse_metadata' )->willReturn( new PublicRepositoryBrowseMetadata( true ) );
		return $provider;
	}
}
