<?php
/**
 * Unit tests for webhook operation coordinator locking, provider failure handling, and storage provisioning.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

use PHPUnit\Framework\Attributes\DataProvider;
use RAN\Activity\ActivityStore;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\Operation\WebhookOperationCoordinator;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderDiagnosticResult;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryWebhookLifecycle;
use RAN\RepositoryProvider\RepositoryWebhookOperationResult;
use RAN\RepositoryProvider\Support\StandardWebhookPolicy;
use RAN\RepositoryProvider\WebhookEnvelope;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\RepositoryProvider\WebhookRequest;
use RAN\RepositoryProvider\WebhookVerificationSchemePolicy;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\InMemoryActivityConnection;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Webhook\SignedWebhookVerifier;
use RAN\Webhook\WebhookStateStore;

final class WebhookOperationCoordinatorResilienceTest extends WebhookManagementControllerTestCase {
	use CapturesBoosterLog;

	/** @var list<string> */
	private array $temp_directories = array();

	/** @var list<string> */
	private array $temp_secrets_paths = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset(
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_diagnostic_policy_allowed'],
			$GLOBALS['ran_booster_activity_options']
		);

		foreach ( $this->temp_secrets_paths as $path ) {
			InMemorySiteKeyStore::reset( $path );
			foreach ( array( $path, $path . '.lock' ) as $entry ) {
				if ( is_file( $entry ) || is_link( $entry ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated temporary storage fixture.
					unlink( $entry );
				}
			}
		}
		$this->temp_secrets_paths = array();

		foreach ( array_reverse( $this->temp_directories ) as $directory ) {
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated temporary storage fixture.
				rmdir( $directory );
			}
		}
		$this->temp_directories = array();

		parent::tearDown();
	}

	public function test_default_webhook_operation_lease_uses_wp_options_cas_with_busy_rejection_stale_reclaim_and_owner_verified_release(): void {
		$database    = $this->lease_database;
		$provider    = new ControllerTestLifecycleProvider();
		$coordinator = $this->coordinator( $provider, identifier: 'owner/repo.php' );

		// 1. Normal acquire + owner-verified release leaves zero rows and never calls GET_LOCK.
		$ok = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertTrue( $ok['successful'] );
		self::assertSame( array(), $database->rows );
		foreach ( $database->queries as $sql ) {
			self::assertStringNotContainsString( 'GET_LOCK', $sql );
			self::assertStringNotContainsString( 'RELEASE_LOCK', $sql );
		}

		// 2. Unexpired lease rejects concurrent caller non-blockingly as operation_busy.
		$lock_option                    = 'ran_booster_wh_lock_' . substr( hash( 'sha256', "gh\0" . '101' ), 0, 32 );
		$database->rows[ $lock_option ] = ( time() + 60 ) . '|' . str_repeat( 'a', 32 );
		$busy                           = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'operation_busy', $busy['code'] );
		self::assertCount( 2, $provider->calls, 'Busy operation must not call the provider.' );

		// 3. Expired lease and empty-string malformed row are atomically reclaimed and released cleanly.
		foreach ( array( ( time() - 60 ) . '|' . str_repeat( 'a', 32 ), '' ) as $stale_row ) {
			$database->rows[ $lock_option ] = $stale_row;
			$reclaimed                      = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
			self::assertTrue( $reclaimed['successful'] );
			self::assertSame( array(), $database->rows );
		}

		// 4. Owner-verified release never deletes a replacement worker's lease.
		$new_owner      = ( time() + 120 ) . '|' . str_repeat( 'b', 32 );
		$release_failed = $this->coordinator( $this->lease_stealing_provider( $database, $lock_option, $new_owner ), identifier: 'owner/repo.php' )
			->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'operation_lock_release_failed', $release_failed['code'] );
		self::assertSame( array( $lock_option => $new_owner ), $database->rows, 'Delayed release must never delete a replacement owner lease.' );
	}

	public function test_plain_provider_and_lock_throws_log_secret_free_and_preserve_outcomes(): void {
		$this->start_log_capture();

		$plain_throw = new \RuntimeException( 'Internal provider crash: Bearer secret-webhook-canary', 503 );
		$coordinator = $this->coordinator(
			new ControllerTestLifecycleProvider(
				upsert_throw: $plain_throw,
				check_throw: $plain_throw,
				delete_throw: $plain_throw,
			)
		);

		$this->assert_ambiguous_outcome( $coordinator->execute( 'upsert', 'gh', '101', 'cred_1', self::SECRET_ID ), 'setup_outcome_unknown' );

		$validate = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'operation_failed', $validate['code'] );
		self::assertSame( 'failed', $validate['state'] );

		$this->assert_ambiguous_outcome( $coordinator->execute( 'remove', 'gh', '101', 'cred_1', null ), 'remove_outcome_unknown' );

		$ping_validate = $this->coordinator( new ControllerTestLifecycleProvider( ping_throw: $plain_throw ) )
			->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'operation_failed', $ping_validate['ping_code'] );
		self::assertSame( 'failed', $ping_validate['ping_state'] );

		$lock_fail   = $this->validate_with_lease_throw( 'acquire_throw', new \RuntimeException( 'lock acquire boom secret-webhook-canary' ) );
		$unlock_fail = $this->validate_with_lease_throw( 'release_throw', new \RuntimeException( 'lock release boom secret-webhook-canary' ) );
		self::assertSame( 'operation_busy', $lock_fail['code'] );
		self::assertSame( 'operation_lock_release_failed', $unlock_fail['code'] );

		$plain_logs = implode( "\n", $this->captured_log_lines() );
		foreach ( array( 'provider_upsert', 'provider_check', 'provider_delete', 'provider_ping', 'lock_acquire', 'lock_release' ) as $step ) {
			self::assertStringContainsString( '"step":"' . $step . '"', $plain_logs );
		}
		self::assertStringContainsString( '"exception_class":"RuntimeException"', $plain_logs );
		self::assertStringNotContainsString( 'secret-webhook-canary', $plain_logs );
	}

	public function test_carried_provider_failures_preserve_ambiguous_outcomes_logs_and_activity(): void {
		$this->start_log_capture();
		$this->enable_activity_store();

		$carried_rate    = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 60, source_code: 'github.sso_required' ) );
		$carried_timed   = new ProviderRequestFailed( new ProviderFailure( 'http_timeout', 408 ) );
		$carried_denied  = new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
		$carried_invalid = new ProviderRequestFailed( new ProviderFailure( 'response_invalid', 502 ) );
		$carried_dns     = new ProviderRequestFailed( new ProviderFailure( 'dns_failed' ) );
		$display         = $this->harness( new ControllerTestLifecycleProvider() )['display'];

		$activity_conn = new InMemoryActivityConnection();
		$carried_coord = $this->coordinator(
			new ControllerTestLifecycleProvider(
				upsert_throw: $carried_rate,
				check_throw: $carried_timed,
				delete_throw: $carried_timed,
			),
			activity: new ActivityStore( $activity_conn )
		);

		$this->assert_ambiguous_outcome(
			$carried_coord->execute( 'upsert', 'gh', '101', 'cred_1', self::SECRET_ID ),
			'setup_outcome_unknown',
			expect_null_remediation: true
		);

		$validate_carried = $carried_coord->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'http_timeout', $validate_carried['code'] );
		self::assertSame( $carried_timed->failure->message(), $validate_carried['remediation'] );

		$remove_carried = $carried_coord->execute( 'remove', 'gh', '101', 'cred_1', null );
		$this->assert_ambiguous_outcome( $remove_carried, 'remove_outcome_unknown', expect_null_remediation: true );

		$remove_notice = $display->notice( $remove_carried['code'], 'GitHub', $remove_carried['remediation'], 'remove', $remove_carried['state'] );
		self::assertStringContainsString( 'could not confirm whether the remote hook was removed', $remove_notice );
		self::assertStringContainsString( 'Validate or inspect the hook on GitHub before retrying', $remove_notice );

		// Ambiguous upsert throws carrying permission_denied or response_invalid must never claim "Nothing was changed".
		foreach (
			array(
				'permission_denied' => $carried_denied,
				'response_invalid'  => $carried_invalid,
			) as $reason => $upsert_throw
		) {
			$ambiguous_upsert = $this->coordinator( new ControllerTestLifecycleProvider( upsert_throw: $upsert_throw ) )
				->execute( 'upsert', 'gh', '101', 'cred_1', self::SECRET_ID );
			$this->assert_ambiguous_outcome( $ambiguous_upsert, 'setup_outcome_unknown', expect_null_remediation: true, message: $reason );

			$notice = $display->notice( $ambiguous_upsert['code'], 'GitHub', $ambiguous_upsert['remediation'], 'upsert', $ambiguous_upsert['state'] );
			self::assertSame(
				'Webhook management could not confirm whether setup changed the remote hook. Check the webhook on the Git provider, then Validate.',
				$notice,
				$reason
			);
			self::assertStringNotContainsString( 'Nothing was changed', $notice, $reason );
		}

		// End-to-end controller + display panel check for ambiguous upsert (permission_denied) and remove (http_timeout).
		$rendered_upsert = $this->render_post_panel_notice(
			new ControllerTestLifecycleProvider( upsert_throw: $carried_denied ),
			'upsert',
			self::SECRET_ID,
			'setup_outcome_unknown',
			'ambiguous'
		);
		self::assertStringContainsString( 'could not confirm whether setup changed the remote hook', $rendered_upsert );
		self::assertStringNotContainsString( 'Nothing was changed', $rendered_upsert );

		$rendered_remove = $this->render_post_panel_notice(
			new ControllerTestLifecycleProvider( delete_throw: $carried_timed ),
			'remove',
			'',
			'remove_outcome_unknown',
			'ambiguous'
		);
		self::assertStringContainsString( 'Validate or inspect the hook on GitHub before retrying', $rendered_remove );

		$ping_carried = $this->coordinator( new ControllerTestLifecycleProvider( ping_throw: $carried_dns ) )
			->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'dns_failed', $ping_carried['ping_code'] );
		self::assertSame( $carried_dns->failure->message(), $ping_carried['ping_remediation'] );

		$carried_logs = implode( "\n", $this->captured_log_lines() );
		foreach ( array( 'rate_limited', 'http_timeout', 'permission_denied', 'response_invalid', 'dns_failed' ) as $reason ) {
			self::assertStringContainsString( '"reason":"' . $reason . '"', $carried_logs );
		}
		self::assertStringContainsString( '"source_code":"github.sso_required"', $carried_logs );

		$activity_codes = array_map(
			static fn ( array $row ): ?string => json_decode( (string) ( $row['facts'] ?? '' ), true )['webhook_local_code'] ?? null,
			$activity_conn->rows
		);
		self::assertSame( array( 'setup_outcome_unknown', 'http_timeout', 'remove_outcome_unknown' ), $activity_codes );
	}

	/** @return array<string, array{unreviewed_code: string}> */
	public static function unreviewed_carried_source_codes(): array {
		return array(
			'synthetic hostname' => array( 'unreviewed_code' => 'internal.example.test' ),
			'private slug'       => array( 'unreviewed_code' => 'acme_client_portal' ),
			'opaque custom code' => array( 'unreviewed_code' => 'opaque_custom_code' ),
		);
	}

	#[DataProvider( 'unreviewed_carried_source_codes' )]
	public function test_unreviewed_carried_source_codes_are_omitted_from_webhook_logs( string $unreviewed_code ): void {
		$this->start_log_capture();

		$this->coordinator(
			new ControllerTestLifecycleProvider(
				check_throw: new ProviderRequestFailed( new ProviderFailure( 'http_4xx_other', 422, source_code: $unreviewed_code ) )
			)
		)->execute( 'validate', 'gh', '101', 'cred_1', null );

		$lines = $this->captured_log_lines();
		self::assertCount( 1, $lines, $unreviewed_code );
		self::assertStringContainsString( '"reason":"http_4xx_other"', $lines[0], $unreviewed_code );
		self::assertStringNotContainsString( 'source_code', $lines[0], $unreviewed_code );
		self::assertStringNotContainsString( $unreviewed_code, $lines[0], $unreviewed_code );
	}

	public function test_state_one_assisted_setup_auto_provisions_storage_saves_secret_and_dispatches_upsert(): void {
		$this->enable_storage_provisioning_guards();
		$provisioned_path = $this->temp_secrets_path( 'setup' );
		$secrets          = $this->unconfigured_constant_secrets( $provisioned_path, 'a' );
		self::assertNull( $secrets->path() );

		$provisioner = $this->mock_provisioner(
			SecretsStorageProvisioningResult::setup_available( $provisioned_path ),
			SecretsStorageProvisioningResult::pending_verification( $provisioned_path )
		);
		$provider    = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness     = $this->fresh_storage_harness( $provider, $secrets, $provisioner );

		self::assertSame( WebhookReadiness::STORAGE_SETUP_AVAILABLE, $harness['readiness']->storage_state( 'gh' ) );
		$this->assert_post_outcome(
			$harness['controller'],
			'upsert',
			WebhookManagementController::CREATE_REPOSITORY_SECRET,
			'configured_pending_delivery',
			'succeeded',
			'ping_requested'
		);

		self::assertSame( $provisioned_path, $secrets->path() );
		self::assertFileExists( $provisioned_path );
		self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
		self::assertSame( SecretsFile::CONSTANT_PROFILE, $provider->last_upsert['credential_id'] ?? null );

		$saved_profiles = $secrets->webhook_profiles( 'gh' );
		self::assertCount( 1, $saved_profiles );
		$saved_id = array_key_first( $saved_profiles );
		self::assertIsString( $saved_id );
		self::assertSame( 'repository', $saved_profiles[ $saved_id ]['scope'] );
		self::assertSame( '101', $saved_profiles[ $saved_id ]['authority_id'] );
		self::assertSame( 'assisted', $saved_profiles[ $saved_id ]['origin'] );
		self::assertSame( $secrets->webhook_materials( 'gh' )[ $saved_id ]['secret'], $provider->last_upsert['signing_secret'] ?? null );

		$record = $harness['state']->find( 'gh', '101' );
		self::assertIsArray( $record );
		self::assertSame( $saved_id, $record['created_secret_id'] );
		self::assertSame( 1, $record['created_secret_revision'] );
	}

	public function test_state_one_assisted_setup_fails_cleanly_when_provisioning_fails(): void {
		$this->enable_storage_provisioning_guards();
		$provisioned_path = $this->temp_secrets_path( 'setup-fail' );
		$secrets          = $this->unconfigured_constant_secrets( $provisioned_path, 'b' );
		$provisioner      = $this->mock_provisioner(
			SecretsStorageProvisioningResult::setup_available( $provisioned_path ),
			SecretsStorageProvisioningResult::manual_required( 'wp_config_write_failed', 'Could not update wp-config.php.' )
		);
		$provider         = new ControllerTestLifecycleProvider();
		$harness          = $this->fresh_storage_harness( $provider, $secrets, $provisioner );

		$this->assert_post_outcome(
			$harness['controller'],
			'upsert',
			WebhookManagementController::CREATE_REPOSITORY_SECRET,
			'secret_preparation_failed'
		);
		self::assertSame( array(), $provider->calls );
		self::assertNull( $secrets->path() );
		self::assertFileDoesNotExist( $provisioned_path );
		self::assertSame( array(), $secrets->webhook_profiles( 'gh' ) );
	}

	/**
	 * @return array<string, array{
	 *   status: SecretsStorageProvisioningResult,
	 *   expected_storage_state: string,
	 *   source: PackageSource,
	 *   operations: list<'validate'|'remove'>
	 * }>
	 */
	public static function unconfigured_storage_refusal_cases(): array {
		return array(
			'state one branch'        => array(
				'status'                 => SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' ),
				'expected_storage_state' => WebhookReadiness::STORAGE_SETUP_AVAILABLE,
				'source'                 => PackageSource::BRANCH,
				'operations'             => array( 'validate', 'remove' ),
			),
			'state one release asset' => array(
				'status'                 => SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' ),
				'expected_storage_state' => WebhookReadiness::STORAGE_SETUP_AVAILABLE,
				'source'                 => PackageSource::RELEASE_ASSET,
				'operations'             => array( 'remove' ),
			),
			'state two branch'        => array(
				'status'                 => SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual setup required.' ),
				'expected_storage_state' => WebhookReadiness::STORAGE_NOT_CONFIGURED,
				'source'                 => PackageSource::BRANCH,
				'operations'             => array( 'validate', 'remove' ),
			),
		);
	}

	/** @param list<'validate'|'remove'> $operations */
	#[DataProvider( 'unconfigured_storage_refusal_cases' )]
	public function test_coordinator_refuses_validate_and_remove_when_local_storage_is_unconfigured(
		SecretsStorageProvisioningResult $status,
		string $expected_storage_state,
		PackageSource $source,
		array $operations
	): void {
		$this->enable_storage_provisioning_guards();
		$retained_state = array(
			'gh:101' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-09-05T12:00:00Z',
				'last_verified_secret_id' => null,
				'created_secret_id'       => null,
				'created_secret_revision' => null,
			),
		);

		$key_scope                  = sys_get_temp_dir() . '/ran-booster-webhook-unconfigured-' . bin2hex( random_bytes( 8 ) );
		$this->temp_secrets_paths[] = $key_scope;
		$secrets                    = $this->unconfigured_constant_secrets( $key_scope, 'c' );
		$provider                   = new ControllerTestLifecycleProvider();
		$harness                    = $this->fresh_storage_harness( $provider, $secrets, $this->mock_provisioner( $status ), $retained_state, $source );

		self::assertSame( $expected_storage_state, $harness['readiness']->storage_state( 'gh' ) );
		foreach ( $operations as $operation ) {
			$outcome = $harness['coordinator']->execute( $operation, 'gh', '101', SecretsFile::CONSTANT_PROFILE, null );
			self::assertSame( 'invalid_request', $outcome['code'] );
			self::assertFalse( $outcome['successful'] );
		}
		self::assertSame( array(), $provider->calls );
	}

	public function test_constant_backed_credential_survives_first_save_auto_provisioning_rollback_retry_validate_and_remove(): void {
		$this->enable_storage_provisioning_guards();
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);

		$provisioned_path = $this->temp_secrets_path( 'const-retry' );
		$secrets          = $this->unconfigured_constant_secrets( $provisioned_path, 'd' );
		$provisioner      = $this->mock_provisioner(
			SecretsStorageProvisioningResult::setup_available( $provisioned_path ),
			SecretsStorageProvisioningResult::pending_verification( $provisioned_path )
		);
		$provider         = new ControllerTestLifecycleProvider(
			upsert_results: array(
				self::op_result( 'failed', 'operation_failed', 'unknown', 'unknown', null ),
				self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			),
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' ),
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness          = $this->fresh_storage_harness( $provider, $secrets, $provisioner );

		// 1. Fresh site starts in STORAGE_SETUP_AVAILABLE with the constant-backed credential eligible.
		$before = $harness['readiness']->evaluate( 'gh' );
		self::assertSame( WebhookReadiness::READY, $before['site']['status'] );
		self::assertSame( WebhookReadiness::STORAGE_SETUP_AVAILABLE, $before['site']['storage_state'] ?? null );
		self::assertSame( array( SecretsFile::CONSTANT_PROFILE ), array_column( $harness['readiness']->credential_choices( 'gh' ), 'id' ) );

		// 2. First assisted Set up auto-provisions storage, then transient provider failure rolls back the generated signing secret.
		$this->assert_post_outcome(
			$harness['controller'],
			'upsert',
			WebhookManagementController::CREATE_REPOSITORY_SECRET,
			'operation_failed',
			'failed'
		);
		self::assertSame( $provisioned_path, $secrets->path() );
		self::assertFileExists( $provisioned_path );
		$profiles_after_rollback = $secrets->webhook_profiles( 'gh' );
		self::assertSame( array(), $profiles_after_rollback );
		$record_after_rollback = $harness['state']->find( 'gh', '101' );
		self::assertNull( $record_after_rollback );

		// 3. Storage is now STORAGE_READY, and the same constant-backed credential MUST remain eligible for retry.
		$after_rollback = $harness['readiness']->evaluate( 'gh' );
		self::assertSame( WebhookReadiness::READY, $after_rollback['site']['status'] );
		self::assertSame( WebhookReadiness::STORAGE_READY, $after_rollback['site']['storage_state'] ?? null );
		self::assertTrue( $after_rollback['repositories'][0]['eligible'] );
		self::assertSame( array( SecretsFile::CONSTANT_PROFILE ), array_column( $harness['readiness']->credential_choices( 'gh' ), 'id' ) );
		self::assertTrue( $harness['readiness']->credential_profile_available( 'gh', SecretsFile::CONSTANT_PROFILE ) );
		$target_after_rollback = $harness['readiness']->target( 'gh', '101' );
		self::assertIsArray( $target_after_rollback );
		self::assertSame( SecretsFile::CONSTANT_PROFILE, $target_after_rollback['preselected_credential_id'] );

		// 4. Second assisted Set up retry succeeds end-to-end without reprovisioning storage.
		$this->assert_post_outcome(
			$harness['controller'],
			'upsert',
			WebhookManagementController::CREATE_REPOSITORY_SECRET,
			'configured_pending_delivery',
			'succeeded',
			'ping_requested'
		);
		$saved_profiles = $secrets->webhook_profiles( 'gh' );
		self::assertCount( 1, $saved_profiles );
		$saved_id = array_key_first( $saved_profiles );
		self::assertIsString( $saved_id );
		$record_after_retry = $harness['state']->find( 'gh', '101' );
		self::assertIsArray( $record_after_retry );
		self::assertSame( $saved_id, $record_after_retry['created_secret_id'] );

		// 5. Steady-state Validate succeeds with the constant-backed credential once storage is ready.
		$this->assert_post_outcome( $harness['controller'], 'validate', '', 'configuration_confirmed', 'succeeded', 'ping_requested' );

		// 6. Steady-state Remove succeeds with the constant-backed credential, releases the generated secret, and clears local state.
		$this->assert_post_outcome( $harness['controller'], 'remove', '', 'removed', 'succeeded' );
		self::assertSame( array(), $secrets->webhook_profiles( 'gh' ) );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );

		$expected_calls = array( 'upsert', 'upsert', 'ping', 'check', 'ping', 'delete' );
		self::assertSame( $expected_calls, $provider->calls );
		self::assertSame(
			array_map(
				static fn ( string $operation ): array => array(
					'operation'     => $operation,
					'credential_id' => SecretsFile::CONSTANT_PROFILE,
				),
				$expected_calls
			),
			$provider->call_credentials
		);
	}

	/** @return array<string, array{standard_webhooks: bool, expected_pattern: string, expected_decoded_bytes: ?int}> */
	public static function assisted_upsert_secret_generation_schemes(): array {
		return array(
			'standard webhooks whsec base64' => array(
				'standard_webhooks'      => true,
				'expected_pattern'       => '/\Awhsec_[A-Za-z0-9+\/]{43}=\z/',
				'expected_decoded_bytes' => 32,
			),
			'default hub hmac hex'           => array(
				'standard_webhooks'      => false,
				'expected_pattern'       => '/\A[a-f0-9]{64}\z/',
				'expected_decoded_bytes' => null,
			),
		);
	}

	#[DataProvider( 'assisted_upsert_secret_generation_schemes' )]
	public function test_assisted_upsert_generates_canonical_whsec_secret_for_standard_webhooks_and_keeps_hex_for_hub_hmac(
		bool $standard_webhooks,
		string $expected_pattern,
		?int $expected_decoded_bytes
	): void {
		$secrets_path = $this->temp_secrets_path( 'gen' );
		$shipped      = ShippedSecretPolicyCatalog::create();

		if ( $standard_webhooks ) {
			$policy  = new StandardWebhookPolicy(
				ProviderCode::parse( 'gh' ),
				array(),
				'webhook-signature',
				static fn ( string $locator ): bool => '' !== trim( $locator ),
				verification_scheme: WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS
			);
			$catalog = new ProviderSecretPolicyCatalog();
			$catalog->register( ProviderCode::parse( 'gh' ), $shipped->credential_policy( 'gh' ), $policy );
			$provider = new ControllerTestLifecycleProvider( webhook_policy: $policy );
		} else {
			$catalog  = $shipped;
			$provider = new ControllerTestLifecycleProvider();
		}

		$secrets = $this->configured_constant_secrets( $secrets_path, 'a', $catalog );
		$harness = $this->fresh_storage_harness( $provider, $secrets, $this->healthy_provisioner_stub( $secrets_path ) );
		$outcome = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET );

		self::assertTrue( $outcome['successful'] );
		self::assertIsArray( $provider->last_upsert );
		$generated = $provider->last_upsert['signing_secret'];
		self::assertMatchesRegularExpression( $expected_pattern, $generated );
		if ( null !== $expected_decoded_bytes ) {
			$decoded = SignedWebhookVerifier::decode_standard_webhooks_secret( $generated );
			self::assertIsString( $decoded );
			self::assertSame( $expected_decoded_bytes, strlen( $decoded ) );
		}
	}

	public function test_assisted_secret_replaces_in_place_with_rollback_and_switch_away_cleanup(): void {
		$original = str_repeat( 'a', 64 );
		$provider = new ControllerTestLifecycleProvider(
			upsert_results: array(
				self::op_result( 'failed', 'permission_denied', 'unknown', 'unknown', null ),
				self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
				self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			)
		);
		$fixture  = $this->seeded_inplace_fixture( 'inplace', $provider, $original );
		$secrets  = $fixture['secrets'];
		$harness  = $fixture['harness'];
		$id       = $fixture['assisted_id'];
		$owner_id = $secrets->save_webhook(
			'gh',
			null,
			array(
				'label'        => 'Shared owner secret',
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'origin'       => 'manual',
			),
			str_repeat( 'b', 64 )
		);

		// 1. Definite remote failure rolls back the in-place replacement and keeps provenance/verification consistent.
		$failed = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET );
		self::assertSame( 'permission_denied', $failed['code'] );
		self::assertSame( 'failed', $failed['state'] );
		self::assertSame( $original, $secrets->webhook_materials( 'gh' )[ $id ]['secret'] ?? null );
		$after_fail = $harness['state']->find( 'gh', '101' );
		self::assertIsArray( $after_fail );
		self::assertSame( '2026-12-10T00:00:00Z', $after_fail['last_verified_at'] );
		self::assertSame( $id, $after_fail['last_verified_secret_id'] );
		self::assertSame( $id, $after_fail['created_secret_id'] );
		self::assertSame( $secrets->webhook_profiles( 'gh' )[ $id ]['revision'] ?? null, $after_fail['created_secret_revision'] );

		// 2. Succeeded Set up replaces the Booster-created secret in place under the same ID and updates provenance revision.
		$replaced = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET );
		self::assertTrue( $replaced['successful'] );
		self::assertIsArray( $provider->last_upsert );
		$new_secret = $provider->last_upsert['signing_secret'];
		self::assertNotSame( $original, $new_secret );
		self::assertSame( $new_secret, $secrets->webhook_materials( 'gh' )[ $id ]['secret'] ?? null );
		self::assertCount( 2, $secrets->webhook_profiles( 'gh' ) );
		$after_replace = $harness['state']->find( 'gh', '101' );
		self::assertIsArray( $after_replace );
		self::assertNull( $after_replace['last_verified_at'] );
		self::assertSame( $id, $after_replace['created_secret_id'] );
		self::assertSame( $secrets->webhook_profiles( 'gh' )[ $id ]['revision'] ?? null, $after_replace['created_secret_revision'] );

		// 3. Switching away to another saved secret releases the unchanged Booster-created secret instead of orphaning it.
		$switched = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, $owner_id );
		self::assertTrue( $switched['successful'] );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array( $owner_id ), array_keys( $secrets->webhook_profiles( 'gh' ) ) );
	}

	/** @return array<string, array{mode: 'throw'|'ambiguous'|'partial', expected_code: string, expected_state: string}> */
	public static function uncertain_inplace_replacement_outcomes(): array {
		return array(
			'provider throw'   => array(
				'mode'           => 'throw',
				'expected_code'  => 'setup_outcome_unknown',
				'expected_state' => 'ambiguous',
			),
			'ambiguous result' => array(
				'mode'           => 'ambiguous',
				'expected_code'  => 'setup_failed_ambiguous',
				'expected_state' => 'ambiguous',
			),
			'partial result'   => array(
				'mode'           => 'partial',
				'expected_code'  => 'setup_compensation_incomplete',
				'expected_state' => 'partial',
			),
		);
	}

	/** @param 'throw'|'ambiguous'|'partial' $mode */
	#[DataProvider( 'uncertain_inplace_replacement_outcomes' )]
	public function test_uncertain_inplace_replacement_syncs_state_and_allows_clean_remove( string $mode, string $expected_code, string $expected_state ): void {
		$original = str_repeat( 'a', 64 );
		$provider = match ( $mode ) {
			'throw'     => new ControllerTestLifecycleProvider( upsert_throw: new \RuntimeException( 'timeout' ) ),
			'ambiguous' => new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'ambiguous', 'setup_failed_ambiguous', 'unknown', 'unknown', null ) ),
			'partial'   => new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'partial', 'setup_compensation_incomplete', 'unknown', 'unknown', null ) ),
		};
		$fixture = $this->seeded_inplace_fixture( 'uncertain', $provider, $original );
		$secrets = $fixture['secrets'];
		$harness = $fixture['harness'];
		$id      = $fixture['assisted_id'];

		$outcome = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET );
		self::assertSame( $expected_code, $outcome['code'] );
		self::assertSame( $expected_state, $outcome['state'] );
		self::assertFalse( $outcome['inline_safe'] );

		$stored_material = $secrets->webhook_materials( 'gh' )[ $id ] ?? null;
		self::assertIsArray( $stored_material );
		self::assertNotSame( $original, $stored_material['secret'] );
		$state = $harness['state']->find( 'gh', '101' );
		self::assertIsArray( $state );
		self::assertNull( $state['last_verified_at'] );
		self::assertNull( $state['last_verified_secret_id'] );
		self::assertSame( $id, $state['created_secret_id'] );
		self::assertSame( $stored_material['revision'], $state['created_secret_revision'] );

		// A subsequent Remove finds the synced revision and cleanly releases the secret without orphaning it.
		$removed = $harness['coordinator']->execute( 'remove', 'gh', '101', SecretsFile::CONSTANT_PROFILE, null );
		self::assertTrue( $removed['successful'] );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array(), $secrets->webhook_profiles( 'gh' ) );
	}

	/** @return array<string, array{scenario: 'manual_duplicate'|'capacity_limit', expected_code: string}> */
	public static function pre_remote_secret_preparation_failures(): array {
		return array(
			'manual duplicate repository secret' => array(
				'scenario'      => 'manual_duplicate',
				'expected_code' => 'webhook_secret_exists',
			),
			'provider webhook secret capacity'   => array(
				'scenario'      => 'capacity_limit',
				'expected_code' => 'webhook_secret_limit_reached',
			),
		);
	}

	/** @param 'manual_duplicate'|'capacity_limit' $scenario */
	#[DataProvider( 'pre_remote_secret_preparation_failures' )]
	public function test_pre_remote_secret_preparation_failures_never_return_operation_failed( string $scenario, string $expected_code ): void {
		$this->enable_activity_store();
		$secrets_path = $this->temp_secrets_path( 'prelocal' );
		$secrets      = $this->configured_constant_secrets( $secrets_path, 'f' );

		if ( 'manual_duplicate' === $scenario ) {
			$this->save_repository_webhook( $secrets, 'Manual repository secret', 'owner/repo', '101', 'manual', str_repeat( 'c', 64 ) );
		} else {
			for ( $i = 0; $i < SecretsFile::DEFAULT_WEBHOOK_PROFILES; ++$i ) {
				$this->save_repository_webhook( $secrets, 'Other repo ' . $i, 'owner/other-' . $i, (string) ( 200 + $i ), 'manual', str_repeat( 'd', 64 ) );
			}
		}

		$provider      = new ControllerTestLifecycleProvider();
		$activity_conn = new InMemoryActivityConnection();
		$harness       = $this->fresh_storage_harness(
			$provider,
			$secrets,
			$this->healthy_provisioner_stub( $secrets_path ),
			activity: new ActivityStore( $activity_conn )
		);

		$outcome = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET );
		self::assertSame( $expected_code, $outcome['code'] );
		self::assertSame( 'failed', $outcome['state'] );
		self::assertTrue( $outcome['inline_safe'] );
		self::assertSame( array(), $provider->calls );
		self::assertSame( 'webhook.operation_failed', $activity_conn->rows[0]['reason'] ?? null );
		$facts = json_decode( (string) ( $activity_conn->rows[0]['facts'] ?? '{}' ), true );
		self::assertIsArray( $facts );
		self::assertSame( 'failed', $facts['webhook_state'] ?? null );
		self::assertSame( $expected_code, $facts['webhook_local_code'] ?? null );
	}

	public function test_ping_unsupported_succeeds_validate_and_records_skipped_ping_activity(): void {
		$this->enable_activity_store();
		$activity_conn = new InMemoryActivityConnection();
		$provider      = new ControllerTestLifecycleProvider(
			ping_result: RepositoryWebhookOperationResult::failed( 'ping_unsupported', 'Test pings are not supported.' )
		);

		$validate = $this->coordinator( $provider, activity: new ActivityStore( $activity_conn ) )
			->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertTrue( $validate['successful'] );
		self::assertSame( 'configuration_confirmed', $validate['code'] );
		self::assertSame( 'ping_unsupported', $validate['ping_code'] );
		self::assertNull( $validate['listen_since'] );
		self::assertFalse( $validate['inline_safe'] );

		$ping_rows = array_values(
			array_filter(
				$activity_conn->rows,
				static fn ( array $row ): bool => 'ping_unsupported' === ( json_decode( (string) ( $row['facts'] ?? '' ), true )['webhook_local_code'] ?? null )
			)
		);
		self::assertCount( 1, $ping_rows );
		self::assertSame( 'skipped', $ping_rows[0]['status'] );
		self::assertSame( 'webhook.operation_skipped', $ping_rows[0]['reason'] );
	}

	private function enable_storage_provisioning_guards(): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
	}

	private function enable_activity_store(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
	}

	private function temp_secrets_path( string $prefix ): string {
		$directory = sys_get_temp_dir() . '/ran-booster-webhook-' . $prefix . '-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary storage fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->temp_directories[]   = $directory;
		$path                       = $directory . '/ran-booster-store.json';
		$this->temp_secrets_paths[] = $path;

		return $path;
	}

	private function unconfigured_constant_secrets( string $key_scope, string $token_char ): SecretsFile {
		return new SecretsFile(
			null,
			array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( $token_char, 36 ) ),
			ShippedSecretPolicyCatalog::create(),
			new InMemorySiteKeyStore( $key_scope )
		);
	}

	private function configured_constant_secrets( string $secrets_path, string $token_char, ?ProviderSecretPolicyCatalog $catalog = null ): SecretsFile {
		return SecretsFileTestFactory::create(
			$secrets_path,
			array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( $token_char, 36 ) ),
			$catalog ?? ShippedSecretPolicyCatalog::create()
		);
	}

	private function mock_provisioner( SecretsStorageProvisioningResult $status, ?SecretsStorageProvisioningResult $provision_result = null ): SecretsStorageProvisioner {
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( $status );
		if ( null === $provision_result ) {
			$provisioner->expects( self::never() )->method( 'provision' );
		} else {
			$provisioner->expects( self::once() )->method( 'provision' )->willReturn( $provision_result );
		}

		return $provisioner;
	}

	private function healthy_provisioner_stub( string $secrets_path ): SecretsStorageProvisioner {
		$provisioner = $this->createStub( SecretsStorageProvisioner::class );
		$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::storage_healthy( $secrets_path, 'constant' ) );

		return $provisioner;
	}

	/**
	 * @param 'acquire_throw'|'release_throw' $property
	 * @return array<string, mixed>
	 */
	private function validate_with_lease_throw( string $property, \Throwable $failure ): array {
		$this->lease_database->$property = $failure;
		try {
			return $this->coordinator( new ControllerTestLifecycleProvider() )
				->execute( 'validate', 'gh', '101', 'cred_1', null );
		} finally {
			$this->lease_database->$property = null;
			if ( 'release_throw' === $property ) {
				$this->lease_database->rows = array();
			}
		}
	}

	/** @param array<string, mixed> $outcome */
	private function assert_ambiguous_outcome( array $outcome, string $expected_code, bool $expect_null_remediation = false, string $message = '' ): void {
		self::assertSame( $expected_code, $outcome['code'] ?? null, $message );
		self::assertSame( 'ambiguous', $outcome['state'] ?? null, $message );
		self::assertFalse( $outcome['inline_safe'] ?? null, $message );
		if ( $expect_null_remediation ) {
			self::assertNull( $outcome['remediation'] ?? null, $message );
		}
	}

	private function assert_post_outcome(
		WebhookManagementController $controller,
		string $operation,
		string $profile_id,
		string $expected_result,
		?string $expected_state = null,
		?string $expected_ping = null
	): void {
		$redirect = $controller->handle_admin_post(
			$this->post_request( $operation, SecretsFile::CONSTANT_PROFILE, $profile_id ),
			$this->nonce( $operation )
		);
		$query    = $this->query_of( $redirect );
		self::assertSame( $expected_result, $query['webhook_management_result'] ?? null );
		if ( null !== $expected_state ) {
			self::assertSame( $expected_state, $query['webhook_management_state'] ?? null );
		}
		if ( null !== $expected_ping ) {
			self::assertSame( $expected_ping, $query['webhook_management_ping'] ?? null );
		}
	}

	private function render_post_panel_notice(
		ControllerTestLifecycleProvider $provider,
		string $operation,
		string $secret_id,
		string $expected_result,
		string $expected_state
	): string {
		$harness  = $this->harness( $provider );
		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( $operation, 'cred_1', $secret_id ),
			$this->nonce( $operation )
		);
		$_GET     = $this->query_of( $redirect );
		$context  = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( $expected_result, $context['result'] );
		self::assertSame( $expected_state, $context['state'] );

		return $harness['display']->notice( (string) $context['result'], 'GitHub', $context['remediation'], $context['operation'], $context['state'] );
	}

	private function save_repository_webhook(
		SecretsFile $secrets,
		string $label,
		string $target,
		string $authority_id,
		string $origin,
		string $secret
	): string {
		return $secrets->save_webhook(
			'gh',
			null,
			array(
				'label'        => $label,
				'scope'        => 'repository',
				'target'       => $target,
				'authority_id' => $authority_id,
				'origin'       => $origin,
			),
			$secret
		);
	}

	/**
	 * Build a healthy-storage harness pre-seeded with a verified Booster-created repository secret.
	 *
	 * @return array{
	 *   secrets: SecretsFile,
	 *   assisted_id: string,
	 *   harness: array{controller: WebhookManagementController, coordinator: WebhookOperationCoordinator, readiness: WebhookReadiness, state: WebhookStateStore}
	 * }
	 */
	private function seeded_inplace_fixture( string $prefix, ControllerTestLifecycleProvider $provider, string $original_secret ): array {
		$secrets_path = $this->temp_secrets_path( $prefix );
		$secrets      = $this->configured_constant_secrets( $secrets_path, 'e' );
		$assisted_id  = $this->save_repository_webhook( $secrets, 'Repository webhook for owner/repo', 'owner/repo', '101', 'assisted', $original_secret );
		$state_rows   = array(
			'gh:101' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-12-10T00:00:00Z',
				'last_verified_secret_id' => $assisted_id,
				'created_secret_id'       => $assisted_id,
				'created_secret_revision' => 1,
			),
		);

		return array(
			'secrets'     => $secrets,
			'assisted_id' => $assisted_id,
			'harness'     => $this->fresh_storage_harness( $provider, $secrets, $this->healthy_provisioner_stub( $secrets_path ), $state_rows ),
		);
	}

	/** Build a lifecycle provider that simulates another worker replacing the lease row mid-check. */
	private function lease_stealing_provider( WebhookOptionLeaseDatabase $database, string $lock_option, string $new_owner ): RepositoryProvider {
		$inner = new ControllerTestLifecycleProvider();

		return new class( $inner, $database, $lock_option, $new_owner ) implements RepositoryProvider, RepositoryWebhookLifecycle, WebhookNormalizer {
			use SuppliesProviderDiagnostics;

			public function __construct(
				private readonly ControllerTestLifecycleProvider $inner,
				private readonly WebhookOptionLeaseDatabase $database,
				private readonly string $lock_option,
				private readonly string $new_owner
			) {}
			public function get_metadata(): ProviderMetadata {
				return $this->inner->get_metadata();
			}
			public function upsert( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
				return $this->inner->upsert( $repository_id, $repository, $callback_url, $credential_profile_id, $signing_secret );
			}
			public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
				$this->database->rows[ $this->lock_option ] = $this->new_owner;
				return $this->inner->check( $repository_id, $repository, $callback_url, $credential_profile_id );
			}
			public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
				return $this->inner->ping( $repository_id, $repository, $callback_url, $credential_profile_id );
			}
			public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
				return $this->inner->delete( $repository_id, $repository, $callback_url, $credential_profile_id );
			}
			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				return $this->inner->normalize_webhook( $request );
			}
			public function get_webhook_policy(): ProviderWebhookPolicy {
				return $this->inner->get_webhook_policy();
			}
			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				return $this->inner->diagnose_webhook_readiness();
			}
		};
	}

	/** @return array{plugin_repo: PluginRepository, theme_repo: ThemeRepository} */
	private function make_package_repositories( string $credential_id, PackageSource $source = PackageSource::BRANCH, string $identifier = 'owner/one.php' ): array {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repo', '101', 'main', true, $credential_id ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '101' );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( $credential_id );

		$plugin_repo = $this->createMock( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$theme_repo = $this->createMock( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );

		return array(
			'plugin_repo' => $plugin_repo,
			'theme_repo'  => $theme_repo,
		);
	}

	/** @param array<string, array<string, mixed>> $state_rows */
	private function make_state_store( array $state_rows = array() ): WebhookStateStore {
		$storage = array(
			'exists' => array() !== $state_rows,
			'value'  => $state_rows,
		);

		return new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage = array(
					'exists' => true,
					'value'  => $replacement,
				);
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);
	}

	private function coordinator( RepositoryProvider $provider, ?ActivityStore $activity = null, string $identifier = 'owner/one.php' ): WebhookOperationCoordinator {
		$repos     = $this->make_package_repositories( 'cred_1', PackageSource::BRANCH, $identifier );
		$secrets   = new ControllerTestSecretsFile( self::SECRET_ID, '101' );
		$state     = $this->make_state_store();
		$readiness = new WebhookReadiness(
			$repos['plugin_repo'],
			$repos['theme_repo'],
			$secrets,
			$this->createMock( Database::class ),
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		return new WebhookOperationCoordinator( $readiness, $state, $secrets, new ProviderRegistry( array( $provider ) ), $activity );
	}

	/**
	 * Build a real-SecretsFile controller/coordinator harness for fresh-storage provisioning and refusal tests.
	 *
	 * @param array<string, array<string, mixed>> $state_rows
	 * @return array{controller: WebhookManagementController, coordinator: WebhookOperationCoordinator, readiness: WebhookReadiness, state: WebhookStateStore}
	 */
	private function fresh_storage_harness(
		ControllerTestLifecycleProvider $provider,
		SecretsFile $secrets,
		SecretsStorageProvisioner $provisioner,
		array $state_rows = array(),
		PackageSource $source = PackageSource::BRANCH,
		?ActivityStore $activity = null
	): array {
		$repos       = $this->make_package_repositories( SecretsFile::CONSTANT_PROFILE, $source );
		$registry    = new ProviderRegistry( array( $provider ) );
		$state       = $this->make_state_store( $state_rows );
		$readiness   = new WebhookReadiness(
			$repos['plugin_repo'],
			$repos['theme_repo'],
			$secrets,
			$this->createMock( Database::class ),
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
			$state,
			$provisioner
		);
		$display     = new WebhookDisplayModel( $readiness, $state );
		$coordinator = new WebhookOperationCoordinator( $readiness, $state, $secrets, $registry, $activity, $provisioner );
		$controller  = new WebhookManagementController(
			$coordinator,
			$display,
			$registry,
			new ManagedPackageWebhookAuthorityResolver( $repos['plugin_repo'], $repos['theme_repo'] )
		);

		return array(
			'controller'  => $controller,
			'coordinator' => $coordinator,
			'readiness'   => $readiness,
			'state'       => $state,
		);
	}
}
