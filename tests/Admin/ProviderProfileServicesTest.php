<?php
/**
 * Headless unit tests for the extracted provider credential, webhook, and storage collaborators.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\{CredentialProfileService, CredentialRequestException, ManagedPackageWebhookAuthorityResolver, WebhookProfileService};
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive, ProviderCode, ProviderCredentialPolicy, ProviderCredentialPolicySupplier, ProviderDiagnosticResult, ProviderDiagnostics, ProviderMetadata, ProviderRegistry, ProviderWebhookPolicy, PublicRepositoryBrowseMetadata, RepositoryBrowser, RepositoryBrowseRequest, RepositoryBrowseResult, RepositoryDescriptor, RepositoryLookupRequest, RepositoryProvider, WebhookEnvelope, WebhookNormalizer, WebhookRequest};
use RAN\RepositoryProvider\Admin\{CredentialFieldMetadata, CredentialKindMetadata, ProviderAdminMetadata, WebhookScopeMetadata};
use RAN\RepositoryProvider\Support\StandardCredentialPolicy;
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult, SecretsStorageUnavailable};
use RAN\Storage\{CredentialUsageReader, PluginRepository, ThemeRepository};
use RAN\Tests\Support\{InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore};
use RAN\Webhook\WebhookStateStore;
use RAN\WordPress\WordPressUpdaterLock;

final class ProviderProfileServicesTest extends TestCase {
	public function test_storage_bootstrapper_saves_directly_when_storage_is_ready(): void {
		$secrets     = $this->createMock( SecretsFile::class );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );
		$provisioner->expects( self::never() )->method( 'provision' );
		$secrets->expects( self::never() )->method( 'bind_provisioned_path' );

		$result = SecretsStorageProvisioner::save_with_auto_provision(
			$secrets,
			static fn (): string => 'cred_123',
			$provisioner
		);

		self::assertSame(
			array(
				'id'              => 'cred_123',
				'storage_created' => false,
			),
			$result
		);
	}

	public function test_storage_bootstrapper_provisions_once_when_path_is_unconfigured(): void {
		$secrets     = $this->createMock( SecretsFile::class );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::once() )
			->method( 'status' )
			->willReturn( SecretsStorageProvisioningResult::setup_available( '/private/ran-secrets.php' ) );
		$provisioner->expects( self::once() )
			->method( 'provision' )
			->willReturn( SecretsStorageProvisioningResult::pending_verification( '/private/ran-secrets.php' ) );
		$secrets->expects( self::once() )
			->method( 'bind_provisioned_path' )
			->with( '/private/ran-secrets.php' );

		$attempts = 0;
		$result   = SecretsStorageProvisioner::save_with_auto_provision(
			$secrets,
			static function () use ( &$attempts ): string {
				++$attempts;
				if ( 1 === $attempts ) {
					throw new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
				}

				return 'cred_bootstrapped';
			},
			$provisioner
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

	public function test_storage_bootstrapper_rethrows_non_unconfigured_storage_failures(): void {
		$secrets     = $this->createMock( SecretsFile::class );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );

		$this->expectException( SecretsStorageUnavailable::class );
		SecretsStorageProvisioner::save_with_auto_provision(
			$secrets,
			static function (): string {
				throw new SecretsStorageUnavailable( 'Auth failed.', SecretsStorageUnavailable::REASON_AUTHENTICATION_FAILED );
			},
			$provisioner
		);
	}

	public function test_storage_bootstrapper_maps_unwritable_wp_config_status_to_actionable_error(): void {
		$secrets     = $this->createMock( SecretsFile::class );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::once() )
			->method( 'status' )
			->willReturn( SecretsStorageProvisioningResult::manual_required( 'wp_config_not_writable', 'Not writable.' ) );
		$provisioner->expects( self::never() )->method( 'provision' );

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Nothing was saved. wp-config.php is not writable' );
		SecretsStorageProvisioner::save_with_auto_provision(
			$secrets,
			static function (): string {
				throw new SecretsStorageUnavailable( 'Not configured.', SecretsStorageUnavailable::REASON_PATH_NOT_CONFIGURED );
			},
			$provisioner,
			on_failure: CredentialRequestException::storage_setup_failed( ... )
		);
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
		$secrets->expects( self::once() )
			->method( 'save_webhook' )
			->willReturnCallback(
				static function ( ProviderCode $code, ?string $id, array $profile, string $secret, ?bool &$value_changed ): string {
					unset( $code, $id, $profile, $secret );
					$value_changed = true;

					return 'hook_saved';
				}
			);

		$service = new WebhookProfileService(
			$registry,
			$secrets,
			new ManagedPackageWebhookAuthorityResolver(
				$this->createStub( PluginRepository::class ),
				$this->createStub( ThemeRepository::class )
			)
		);

		$saved = $service->save( $provider, null, 'Owner hook', 'owner', 'acme', str_repeat( 's', 32 ) );
		self::assertSame( 'Webhook secret saved.', $saved['message'] );
		self::assertSame( 'hook_saved', $saved['rotated_webhook'] );
		self::assertSame( 'hook_saved', $service->assert_removable( $provider, 'hook_saved' ) );

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Choose a saved webhook secret to remove.' );
		$service->assert_removable( $provider, 'hook_immutable' );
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

	public function test_credential_profile_service_validates_urls_and_saves_public_lookup_headlessly(): void {
		self::assertTrue( CredentialProfileService::is_valid_credential_url( 'https://git.example.com/api/v3' ) );
		self::assertTrue( CredentialProfileService::is_valid_credential_url( 'https://git.example.com/org%20space' ) );
		self::assertFalse( CredentialProfileService::is_valid_credential_url( 'http://git.example.com/api/v3' ) );
		self::assertFalse( CredentialProfileService::is_valid_credential_url( 'https://user:pass@git.example.com' ) );
		self::assertFalse( CredentialProfileService::is_valid_credential_url( 'ftp://git.example.com' ) );
		self::assertFalse( CredentialProfileService::is_valid_credential_url( '' ) );

		// Normalized URL fields must pass host-determining, access-change, and post-save verification checks.
		$self_hosted_code = ProviderCode::parse( 'gl-fixture' );
		$self_hosted_kind = new CredentialKindMetadata(
			'self-hosted',
			'Self-hosted token',
			'Token',
			fields: array( new CredentialFieldMetadata( 'api_url', 'Instance URL', 'url', true ) )
		);
		$policy           = new StandardCredentialPolicy( $self_hosted_code, array( $self_hosted_kind ) );
		$url_admin        = new ProviderAdminMetadata( array( $self_hosted_kind ), array() );
		$url_provider     = $this->provider_with_admin_and_policy( $self_hosted_code, $url_admin, $policy );
		$url_registry     = new ProviderRegistry( array( $url_provider ) );
		$stored_profiles  = array();
		$url_secrets      = $this->createMock( SecretsFile::class );
		$url_secrets->method( 'save_credential' )->willReturnCallback(
			static function ( ProviderCode $code, ?string $id, array $metadata ) use ( &$stored_profiles, $policy ): string {
				unset( $code );
				$saved_id                     = $id ?? 'cred_url';
				$normalized                   = $policy->normalize_credential( $metadata, 'retained-secret' );
				$stored_profiles[ $saved_id ] = array(
					'label'         => $normalized['label'],
					'kind'          => $normalized['kind'],
					'configuration' => $normalized['configuration'],
					'self_destruct' => $metadata['self_destruct'],
					'destroy_on'    => $metadata['destroy_on'],
					'configured'    => true,
				);

				return $saved_id;
			}
		);
		$url_secrets->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$stored_profiles ): array {
				return $stored_profiles;
			}
		);
		$url_evidence = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$url_evidence->expects( self::never() )->method( 'bump_profile_generation' );
		$url_lock = $this->createStub( WordPressUpdaterLock::class );
		$url_lock->method( 'acquire' )->willReturn( 'lock-token' );
		$url_lock->method( 'release' )->willReturn( true );
		$url_service = new CredentialProfileService(
			$url_registry,
			$url_secrets,
			$url_lock,
			new CredentialUsageReader(),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$url_evidence
		);

		$created_url = $url_service->save(
			$self_hosted_code,
			null,
			'Self-hosted',
			'self-hosted',
			array( 'api_url' => 'https://GIT.EXAMPLE.COM:443/gitlab/' ),
			'glpat-secret-value'
		);
		self::assertSame( 'cred_url', $created_url['id'] );
		self::assertSame( 'https://git.example.com/gitlab', $stored_profiles['cred_url']['configuration']['api_url'] );

		// Re-saving with equivalent unnormalized URL and empty secret must not require secret re-entry or bump evidence.
		$updated_url = $url_service->save(
			$self_hosted_code,
			'cred_url',
			'Self-hosted renamed',
			'self-hosted',
			array( 'api_url' => 'https://Git.Example.Com/gitlab/' ),
			''
		);
		self::assertSame( 'cred_url', $updated_url['id'] );

		// Provider policy throwing a non-InvalidCredentialInput exception on blank-secret placeholder must not break label-only edits,
		// and raw provider exceptions on submitted secrets must be replaced with Core's fixed message.
		$strict_code   = ProviderCode::parse( 'strict-prefix' );
		$strict_kind   = new CredentialKindMetadata( 'pat', 'Personal token', 'Token', fields: array() );
		$strict_policy = $this->createStub( ProviderCredentialPolicy::class );
		$strict_policy->method( 'get_provider' )->willReturn( $strict_code );
		$strict_policy->method( 'normalize_credential' )->willReturnCallback(
			static function ( array $metadata, string $secret ): array {
				if ( ! str_starts_with( $secret, 'glpat-' ) ) {
					throw new \RuntimeException( 'Raw policy failure leaking ' . $secret );
				}
				return array(
					'label'         => (string) ( $metadata['label'] ?? '' ),
					'kind'          => (string) ( $metadata['kind'] ?? '' ),
					'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
					'secret'        => $secret,
				);
			}
		);
		$strict_profiles = array(
			'cred_strict' => array(
				'label'         => 'Original',
				'kind'          => 'pat',
				'configuration' => array(),
				'self_destruct' => false,
				'destroy_on'    => null,
				'configured'    => true,
			),
		);
		$strict_secrets  = $this->createMock( SecretsFile::class );
		$strict_secrets->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$strict_profiles ): array {
				return $strict_profiles;
			}
		);
		$strict_secrets->method( 'save_credential' )->willReturnCallback(
			static function ( ProviderCode $code, ?string $id, array $metadata ) use ( &$strict_profiles ): string {
				unset( $code );
				$saved_id                     = $id ?? 'cred_strict';
				$strict_profiles[ $saved_id ] = array_merge( $strict_profiles[ $saved_id ], $metadata );
				return $saved_id;
			}
		);
		$strict_service = $this->credential_profile_service(
			new ProviderRegistry( array( $this->provider_with_admin_and_policy( $strict_code, new ProviderAdminMetadata( array( $strict_kind ), array() ), $strict_policy ) ) ),
			$strict_secrets
		);
		$renamed_strict = $strict_service->save( $strict_code, 'cred_strict', 'Renamed', 'pat', array(), '' );
		self::assertSame( 'cred_strict', $renamed_strict['id'] );
		try {
			$strict_service->save( $strict_code, null, 'Bad secret', 'pat', array(), 'bad-canary-token' );
			self::fail( 'Raw provider exception on submitted secret must be replaced with Core fixed text.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'Provider credential material could not be validated.', $exception->getMessage() );
			self::assertStringNotContainsString( 'bad-canary-token', $exception->getMessage() );
		}

		$provider = ProviderCode::parse( 'fixture' );
		$registry = new ProviderRegistry( array( $this->webhook_and_browser_provider( $provider ) ) );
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

		$service = new CredentialProfileService(
			$registry,
			$secrets,
			$this->createStub( WordPressUpdaterLock::class ),
			new CredentialUsageReader(),
			$lookup_store,
			new InMemoryCredentialExpiryObservationStore(),
			$evidence
		);

		self::assertSame( 'Default public repository lookup profile saved.', $service->save_public_lookup_profile( $provider, 'cred_active' ) );
		self::assertSame( 'cred_active', $lookup_store->get( 'fixture' ) );
		self::assertSame( 'Public repository lookup will use anonymous access.', $service->save_public_lookup_profile( $provider, '' ) );
		self::assertNull( $lookup_store->get( 'fixture' ) );
		self::assertSame( 'cred_active', $service->assert_removable( $provider, 'cred_active' ) );
		self::assertSame( 'cred_active', $service->assert_swappable( $provider, 'cred_active' ) );

		$this->expectException( CredentialRequestException::class );
		$this->expectExceptionMessage( 'Choose a saved repository credential to swap.' );
		$service->assert_swappable( $provider, 'cred_missing' );
	}

	public function test_credential_profile_service_accepts_blank_and_whitespace_optional_email_fields(): void {
		$provider = ProviderCode::parse( 'fixture' );
		$registry = $this->email_field_provider_registry( $provider, false );
		$cases    = array(
			array( array(), '' ),
			array( array( 'account_email' => '' ), '' ),
			array( array( 'account_email' => '   ' ), '' ),
			array( array( 'account_email' => 'ops@example.com' ), 'ops@example.com' ),
		);

		foreach ( $cases as list( $submitted_configuration, $expected_email ) ) {
			$saved_profiles = array();
			$secrets        = $this->createMock( SecretsFile::class );
			$secrets->expects( self::once() )
				->method( 'save_credential' )
				->with(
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
					false
				)
				->willReturnCallback(
					static function ( ProviderCode $code, ?string $id, array $metadata ) use ( &$saved_profiles ): string {
						unset( $code, $id );
						$saved_profiles['cred_saved'] = array(
							'label'         => $metadata['label'],
							'kind'          => $metadata['kind'],
							'configuration' => $metadata['configuration'],
							'self_destruct' => $metadata['self_destruct'],
							'destroy_on'    => $metadata['destroy_on'],
							'configured'    => true,
						);

						return 'cred_saved';
					}
				);
			$secrets->method( 'credential_profiles' )
				->willReturnCallback(
					static function () use ( &$saved_profiles ): array {
						return $saved_profiles;
					}
				);

			$service = $this->credential_profile_service( $registry, $secrets );
			$saved   = $service->save(
				$provider,
				null,
				'Fixture token',
				'api-token',
				$submitted_configuration,
				'secret-token'
			);

			self::assertSame(
				array(
					'id'      => 'cred_saved',
					'message' => 'Repository credential saved.',
					'warning' => false,
				),
				$saved
			);
		}
	}

	public function test_credential_profile_service_rejects_invalid_non_empty_optional_email_field(): void {
		$provider = ProviderCode::parse( 'fixture' );
		$registry = $this->email_field_provider_registry( $provider, false );
		$secrets  = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'save_credential' );

		$service = $this->credential_profile_service( $registry, $secrets );

		try {
			$service->save(
				$provider,
				null,
				'Fixture token',
				'api-token',
				array( 'account_email' => 'not-an-email' ),
				'secret-token'
			);
			self::fail( 'Expected invalid non-empty optional email field to fail validation.' );
		} catch ( CredentialRequestException $exception ) {
			self::assertSame( 'Enter a valid account email address.', $exception->getMessage() );
			self::assertSame( 'configuration.account_email', $exception->field );
		}
	}

	public function test_credential_profile_service_rejects_blank_required_email_field(): void {
		$provider = ProviderCode::parse( 'fixture' );
		$registry = $this->email_field_provider_registry( $provider, true );
		$secrets  = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'save_credential' );

		$service = $this->credential_profile_service( $registry, $secrets );

		foreach ( array( '', '   ' ) as $blank_email ) {
			try {
				$service->save(
					$provider,
					null,
					'Fixture token',
					'api-token',
					array( 'account_email' => $blank_email ),
					'secret-token'
				);
				self::fail( 'Expected blank required email field to fail validation.' );
			} catch ( CredentialRequestException $exception ) {
				self::assertSame( 'Complete every required credential field.', $exception->getMessage() );
				self::assertSame( 'configuration.account_email', $exception->field );
			}
		}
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
		$secrets        = $this->createMock( SecretsFile::class );

		if ( null === $expected_message ) {
			$secrets->expects( self::never() )->method( 'save_credential' );
			try {
				$this->credential_profile_service( $registry, $secrets )->save( $provider, null, 'Fixture token', 'api-token', array(), 'secret-token', false, true, $submitted_date, true );
				self::fail( 'Expected past automatic removal date to fail validation before saving.' );
			} catch ( CredentialRequestException $exception ) {
				self::assertSame( 'The automatic removal date must be today or a future date (UTC).', $exception->getMessage() );
				self::assertSame( 'expires_on', $exception->field );
			}
			return;
		}

		$saved_profiles = array();
		$secrets->expects( self::once() )->method( 'save_credential' )->willReturnCallback(
			static function ( ProviderCode $code, ?string $id, array $metadata ) use ( &$saved_profiles ): string {
				unset( $code, $id );
				$saved_profiles['cred_saved'] = $metadata + array( 'configured' => true );
				return 'cred_saved';
			}
		);
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$saved_profiles ): array {
				return $saved_profiles;
			}
		);

		$saved = $this->credential_profile_service( $registry, $secrets )->save( $provider, null, 'Fixture token', 'api-token', array(), 'secret-token', false, true, $submitted_date, $self_destruct );
		self::assertSame( array( 'cred_saved', $expected_message, $self_destruct ? $submitted_date : null ), array( $saved['id'], $saved['message'], $saved_profiles['cred_saved']['destroy_on'] ) );
	}

	public function test_saving_second_credential_has_no_fallback_warning_and_deleting_one_of_two_to_default_warns_private_packages(): void {
		$provider       = ProviderCode::parse( 'fixture' );
		$registry       = $this->email_field_provider_registry( $provider, false );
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
		$secrets        = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturnCallback(
			static function () use ( &$saved_profiles ): array {
				return $saved_profiles;
			}
		);
		$secrets->method( 'save_credential' )->willReturnCallback(
			static function () use ( &$saved_profiles, $make_profile ): string {
				$saved_profiles['cred_second'] = $make_profile( 'cred_second', 'Second token' );

				return 'cred_second';
			}
		);
		$secrets->method( 'delete_credential' )->willReturnCallback(
			static function ( ProviderCode $code, string $id ) use ( &$saved_profiles ): bool {
				unset( $code, $saved_profiles[ $id ] );

				return true;
			}
		);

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

		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-token' );
		$lock->method( 'release' )->willReturn( true );
		$evidence = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::never() )->method( 'bump_provider_generation' );
		$evidence->expects( self::exactly( 2 ) )->method( 'bump_profile_generation' );
		$service = new CredentialProfileService(
			$registry,
			$secrets,
			$lock,
			new CredentialUsageReader( $usage_db, 'wp_ran_booster_packages', $this->createStub( \RAN\Storage\Database::class ) ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$evidence
		);

		// Saving a second credential emits no retired implicit-fallback warning.
		$second = $service->save( $provider, null, 'Second token', 'api-token', array(), 'second-secret' );
		self::assertFalse( $second['warning'] );
		self::assertSame( 'Repository credential saved.', $second['message'] );

		// Deleting 1 of 2 saved credentials (no constant) with Default / public repository replacement must warn about auth loss.
		$deleted = $service->delete( $provider, 'cred_first', CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT );
		self::assertTrue( $deleted['warning'] );
		self::assertStringContainsString( '2 connected packages now use default or public access.', $deleted['message'] );
		self::assertStringContainsString( 'Private packages will not authenticate until assigned a saved credential.', $deleted['message'] );

		// Deleting the remaining sole saved credential when no package explicitly references it requires no replacement and emits no warning.
		$usage_db->count         = '0';
		$usage_db->private_count = '0';
		$usage_db->rows          = array();
		$usage_db->update_result = 0;
		$sole_deleted            = $service->delete( $provider, 'cred_second', null );
		self::assertFalse( $sole_deleted['warning'] );
		self::assertSame( 'Repository credential removed.', $sole_deleted['message'] );
	}

	public function test_pre_validation_rejects_invalid_secret_before_first_time_storage_is_provisioned(): void {
		$provider    = ProviderCode::parse( 'fixture' );
		$policies    = new \RAN\RepositoryProvider\ProviderSecretPolicyCatalog();
		$secrets     = new SecretsFile( null, array(), $policies );
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::never() )->method( 'status' );
		$provisioner->expects( self::never() )->method( 'provision' );
		$checked_ids = array();
		$kind        = new CredentialKindMetadata( 'api-token', 'API token', 'API token', '', array() );
		/** @var RepositoryProvider&ProviderCredentialPolicySupplier&\RAN\RepositoryProvider\CredentialValidator&\PHPUnit\Framework\MockObject\Stub $validator */
		$validator = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class, \RAN\RepositoryProvider\CredentialValidator::class ) );
		$validator->method( 'get_metadata' )->willReturn(
			new ProviderMetadata(
				$provider,
				'Fixture',
				'https://fixture.example/',
				'Owner',
				new ProviderAdminMetadata( array( $kind ), array() )
			)
		);
		$validator->method( 'get_credential_policy' )->willReturn( new \RAN\RepositoryProvider\Support\StandardCredentialPolicy( $provider, array( $kind ) ) );
		$validator->method( 'validate_credential' )->willReturnCallback(
			static function ( string $credential_id ) use ( $provider, $secrets, &$checked_ids ): \RAN\RepositoryProvider\CredentialValidationResult {
				$checked_ids[] = $credential_id;
				if ( 'invalid-first-secret' !== ( $secrets->credential_material( $provider, $credential_id )['secret'] ?? null ) ) {
					throw new \RuntimeException( 'Temporary secret was unavailable before storage provisioning.' );
				}

				return \RAN\RepositoryProvider\CredentialValidationResult::invalid();
			}
		);
		$lock = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::never() )->method( 'acquire' );
		$service = new CredentialProfileService(
			new ProviderRegistry( array( $validator ), $policies ),
			$secrets,
			$lock,
			new CredentialUsageReader(),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			new RepositoryBranchCheckEvidenceStore(),
			$provisioner
		);

		try {
			$service->save( $provider, null, 'First token', 'api-token', array(), 'invalid-first-secret' );
			self::fail( 'Definite provider rejection must abort before storage provisioning.' );
		} catch ( CredentialRequestException $exception ) {
			self::assertSame( 'secret', $exception->field );
		}
		self::assertCount( 1, $checked_ids );
		self::assertStringStartsWith( 'tmp_', $checked_ids[0] );
	}

	private function email_field_provider_registry( ProviderCode $provider, bool $required ): ProviderRegistry {
		$kind = new CredentialKindMetadata(
			'api-token',
			'API token',
			'API token',
			'',
			array(
				new CredentialFieldMetadata( 'account_email', 'Account email', 'email', $required ),
			)
		);

		return new ProviderRegistry( array( $this->webhook_and_browser_provider( $provider, array( $kind ) ) ) );
	}

	private function credential_profile_service( ProviderRegistry $registry, SecretsFile $secrets ): CredentialProfileService {
		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'lock-token' );
		$lock->method( 'release' )->willReturn( true );

		return new CredentialProfileService(
			$registry,
			$secrets,
			$lock,
			new CredentialUsageReader(),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$this->createStub( RepositoryBranchCheckEvidenceStore::class )
		);
	}

	private function provider_with_admin_and_policy(
		ProviderCode $code,
		ProviderAdminMetadata $admin,
		ProviderCredentialPolicy $credential_policy
	): RepositoryProvider {
		$diagnostics = $this->createStub( ProviderDiagnostics::class );

		return new class( $code, $admin, $credential_policy, $diagnostics ) implements RepositoryProvider, ProviderCredentialPolicySupplier {
			public function __construct(
				private readonly ProviderCode $code,
				private readonly ProviderAdminMetadata $admin,
				private readonly ProviderCredentialPolicy $credential_policy,
				private readonly ProviderDiagnostics $diagnostics
			) {}

			#[\Override]
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'GitLab Fixture', 'https://git.example.com', 'Group', $this->admin );
			}

			#[\Override]
			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this->diagnostics;
			}

			#[\Override]
			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->credential_policy;
			}

			#[\Override]
			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new \LogicException( 'Not used in unit test.' );
			}

			#[\Override]
			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new \LogicException( 'Not used in unit test.' );
			}
		};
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
		$diagnostics       = $this->createStub( ProviderDiagnostics::class );
		$credential_policy = $this->createStub( ProviderCredentialPolicy::class );
		$credential_policy->method( 'get_provider' )->willReturn( $code );
		$policy = $this->createStub( ProviderWebhookPolicy::class );
		$policy->method( 'get_provider' )->willReturn( $code );
		$policy->method( 'repository_target_matches' )->willReturnCallback( static fn ( string $left, string $right ): bool => strtolower( $left ) === strtolower( $right ) );

		return new class( $code, $admin, $diagnostics, $credential_policy, $policy ) implements RepositoryProvider, ProviderCredentialPolicySupplier, WebhookNormalizer, RepositoryBrowser {
			public function __construct(
				private readonly ProviderCode $code,
				private readonly ProviderAdminMetadata $admin,
				private readonly ProviderDiagnostics $diagnostics,
				private readonly ProviderCredentialPolicy $credential_policy,
				private readonly ProviderWebhookPolicy $policy
			) {}

			#[\Override]
			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( $this->code, 'Fixture', 'https://fixture.example', 'Owner', $this->admin );
			}

			#[\Override]
			public function get_provider_diagnostics(): ProviderDiagnostics {
				return $this->diagnostics;
			}

			#[\Override]
			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->credential_policy;
			}

			#[\Override]
			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new \LogicException( 'Not used in unit test.' );
			}

			#[\Override]
			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new \LogicException( 'Not used in unit test.' );
			}

			#[\Override]
			public function get_webhook_policy(): ProviderWebhookPolicy {
				return $this->policy;
			}

			#[\Override]
			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				throw new \LogicException( 'Not used in unit test.' );
			}

			#[\Override]
			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				throw new \LogicException( 'Not used in unit test.' );
			}

			#[\Override]
			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				throw new \LogicException( 'Not used in unit test.' );
			}

			#[\Override]
			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}
		};
	}
}
