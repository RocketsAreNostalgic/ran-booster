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
use RAN\Webhook\WebhookStateStore;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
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
use RAN\RepositoryProvider\SignedWebhookVerification;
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
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Webhook\SignedWebhookVerifier;

final class WebhookOperationCoordinatorResilienceTest extends WebhookManagementControllerTestCase {
	use CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
	}
	public function test_default_webhook_operation_lease_uses_wp_options_cas_with_busy_rejection_stale_reclaim_and_owner_verified_release(): void {
		$original = $GLOBALS['wpdb'] ?? null;
		try {
			$database = new class() {
				public string $options    = 'wp_options';
				public string $last_error = '';
				/** @var array<string, string> */
				public array $rows = array();
				/** @var list<string> */
				public array $queries = array();

				/** @return array{string, list<mixed>} */
				public function prepare( string $query, mixed ...$args ): array {
					return array( $query, array_values( $args ) );
				}

				/**
				 * @param array{string, list<mixed>} $prepared
				 * @return array{option_value: string}|null
				 */
				public function get_row( array $prepared, string $output = 'OBJECT' ): ?array {
					unset( $output );
					[$sql, $args]    = $prepared;
					$this->queries[] = $sql;
					$option          = is_string( $args[1] ?? null ) ? $args[1] : '';

					return array_key_exists( $option, $this->rows )
						? array( 'option_value' => $this->rows[ $option ] )
						: null;
				}

				/** @param array{string, list<mixed>} $prepared */
				public function query( array $prepared ): int {
					[$sql, $args]    = $prepared;
					$this->queries[] = $sql;
					if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
						$option = is_string( $args[1] ?? null ) ? $args[1] : '';
						if ( isset( $this->rows[ $option ] ) ) {
							return 0;
						}
						$this->rows[ $option ] = (string) ( $args[2] ?? '' );
						return 1;
					}
					if ( str_starts_with( $sql, 'UPDATE' ) ) {
						$option   = is_string( $args[2] ?? null ) ? $args[2] : '';
						$expected = (string) ( $args[3] ?? '' );
						if ( ( $this->rows[ $option ] ?? null ) !== $expected ) {
							return 0;
						}
						$this->rows[ $option ] = (string) ( $args[1] ?? '' );
						return 1;
					}
					if ( str_starts_with( $sql, 'DELETE' ) ) {
						$option   = is_string( $args[1] ?? null ) ? $args[1] : '';
						$expected = (string) ( $args[2] ?? '' );
						if ( ( $this->rows[ $option ] ?? null ) !== $expected ) {
							return 0;
						}
						unset( $this->rows[ $option ] );
						return 1;
					}
					return 0;
				}
			};
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- SQLite-compatible wpdb double without GET_LOCK/RELEASE_LOCK.
			$GLOBALS['wpdb'] = $database;

			$now         = '2026-12-11T06:00:00.000000Z';
			$provider    = new ControllerTestLifecycleProvider();
			$coordinator = $this->coordinator_with_default_lease(
				$provider,
				static function () use ( &$now ): string {
					return $now;
				}
			);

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
			$database->rows[ $lock_option ] = ( strtotime( $now ) + 60 ) . '|' . str_repeat( 'a', 32 );
			$busy                           = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
			self::assertSame( 'operation_busy', $busy['code'] );
			self::assertCount( 2, $provider->calls, 'Busy operation must not call the provider.' );

			// 3. Expired lease is atomically reclaimed via CAST(... AS BINARY) CAS and released cleanly.
			$now       = '2026-12-11T06:02:00.000000Z';
			$reclaimed = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
			self::assertTrue( $reclaimed['successful'] );
			self::assertSame( array(), $database->rows );

			// 3b. Empty-string malformed lease row is distinguished from missing via get_row() and reclaimed cleanly.
			$database->rows[ $lock_option ] = '';
			$reclaimed_empty                = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
			self::assertTrue( $reclaimed_empty['successful'] );
			self::assertSame( array(), $database->rows );

			// 4. Owner-verified release never deletes a replacement worker's lease.
			$new_owner          = ( strtotime( $now ) + 120 ) . '|' . str_repeat( 'b', 32 );
			$reclaimed_provider = new class( $database, $lock_option, $new_owner ) implements RepositoryProvider, RepositoryWebhookLifecycle, WebhookNormalizer {
				use SuppliesProviderDiagnostics;

				public function __construct(
					private readonly object $database,
					private readonly string $lock_option,
					private readonly string $new_owner
				) {}
				public function get_metadata(): ProviderMetadata {
					return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
				}
				public function upsert( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
					unset( $repository_id, $repository, $callback_url, $credential_profile_id, $signing_secret );
					return WebhookManagementControllerTestCase::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' );
				}
				public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
					unset( $repository_id, $repository, $callback_url, $credential_profile_id );
					if ( property_exists( $this->database, 'rows' ) && is_array( $this->database->rows ) ) {
						$this->database->rows[ $this->lock_option ] = $this->new_owner;
					}
					return WebhookManagementControllerTestCase::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' );
				}
				public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
					unset( $repository_id, $repository, $callback_url, $credential_profile_id );
					return WebhookManagementControllerTestCase::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' );
				}
				public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
					unset( $repository_id, $repository, $callback_url, $credential_profile_id );
					return WebhookManagementControllerTestCase::op_result( 'succeeded', 'removed', 'absent', 'unknown', null );
				}
				public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
					unset( $request );
					return WebhookEnvelope::probe( '101' );
				}
				public function get_webhook_policy(): ProviderWebhookPolicy {
					return new InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
				}
				public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
					return new ProviderDiagnosticResult( ProviderDiagnosticResult::WARNING, 'test.webhook.delivery_unverified', 'Unverified.', 'Test.' );
				}
			};
			$stolen_coordinator = $this->coordinator_with_default_lease(
				$reclaimed_provider,
				static function () use ( &$now ): string {
					return $now;
				}
			);
			$release_failed     = $stolen_coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
			self::assertSame( 'operation_lock_release_failed', $release_failed['code'] );
			self::assertSame( array( $lock_option => $new_owner ), $database->rows, 'Delayed release must never delete a replacement owner lease.' );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore database double.
			$GLOBALS['wpdb'] = $original;
		}
	}

	public function test_unexpected_provider_throws_log_secret_free_and_extract_carried_provider_failure(): void {
		$this->start_log_capture();

		// 1. Plain unexpected throws on upsert, validate, remove, and ping log exception metadata without leaking messages.
		$plain_throw = new \RuntimeException( 'Internal provider crash: Bearer secret-webhook-canary', 503 );
		$provider    = new ControllerTestLifecycleProvider(
			upsert_throw: $plain_throw,
			check_throw: $plain_throw,
			delete_throw: $plain_throw,
		);
		$coordinator = $this->coordinator_with_custom_locks( $provider );

		$upsert = $coordinator->execute( 'upsert', 'gh', '101', 'cred_1', self::SECRET_ID );
		self::assertSame( 'setup_outcome_unknown', $upsert['code'] );
		self::assertSame( 'ambiguous', $upsert['state'] );
		self::assertFalse( $upsert['inline_safe'] );

		$validate = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'operation_failed', $validate['code'] );
		self::assertSame( 'failed', $validate['state'] );

		$remove = $coordinator->execute( 'remove', 'gh', '101', 'cred_1', null );
		self::assertSame( 'remove_outcome_unknown', $remove['code'] );
		self::assertSame( 'ambiguous', $remove['state'] );
		self::assertFalse( $remove['inline_safe'] );

		// Ping throw after a succeeded check.
		$ping_provider = new ControllerTestLifecycleProvider( ping_throw: $plain_throw );
		$ping_validate = $this->coordinator_with_custom_locks( $ping_provider )->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'operation_failed', $ping_validate['ping_code'] );
		self::assertSame( 'failed', $ping_validate['ping_state'] );

		// Lock acquire and release throws are logged secret-free without masking the outcome.
		$lock_fail = $this->coordinator_with_custom_locks(
			new ControllerTestLifecycleProvider(),
			acquire_lock: static fn (): bool => throw new \RuntimeException( 'lock acquire boom secret-webhook-canary' )
		)->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'operation_busy', $lock_fail['code'] );

		$unlock_fail = $this->coordinator_with_custom_locks(
			new ControllerTestLifecycleProvider(),
			release_lock: static fn (): bool => throw new \RuntimeException( 'lock release boom secret-webhook-canary' )
		)->execute( 'validate', 'gh', '101', 'cred_1', null );
		self::assertSame( 'operation_lock_release_failed', $unlock_fail['code'] );

		$plain_logs = implode( "\n", $this->captured_log_lines() );
		self::assertStringContainsString( '"step":"provider_upsert"', $plain_logs );
		self::assertStringContainsString( '"step":"provider_check"', $plain_logs );
		self::assertStringContainsString( '"step":"provider_delete"', $plain_logs );
		self::assertStringContainsString( '"step":"provider_ping"', $plain_logs );
		self::assertStringContainsString( '"step":"lock_acquire"', $plain_logs );
		self::assertStringContainsString( '"step":"lock_release"', $plain_logs );
		self::assertStringContainsString( '"exception_class":"RuntimeException"', $plain_logs );
		self::assertStringNotContainsString( 'secret-webhook-canary', $plain_logs );

		// 2. Carried ProviderFailure preserves ambiguous mutation outcome codes while logging closed reasons and reviewed source codes.
		$carried_rate    = new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 60, source_code: 'github.sso_required' ) );
		$carried_timed   = new ProviderRequestFailed( new ProviderFailure( 'http_timeout', 408 ) );
		$carried_denied  = new ProviderRequestFailed( new ProviderFailure( 'permission_denied', 403 ) );
		$carried_invalid = new ProviderRequestFailed( new ProviderFailure( 'response_invalid', 502 ) );
		$carried_dns     = new ProviderRequestFailed( new ProviderFailure( 'dns_failed' ) );
		$display_harness = $this->harness( new ControllerTestLifecycleProvider() );
		$display         = $display_harness['display'];

		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$activity_conn = new InMemoryActivityConnection();
			$activity      = new ActivityStore( $activity_conn );
			$carried_coord = $this->coordinator_with_custom_locks(
				new ControllerTestLifecycleProvider(
					upsert_throw: $carried_rate,
					check_throw: $carried_timed,
					delete_throw: $carried_timed,
				),
				activity: $activity
			);

			$upsert_carried = $carried_coord->execute( 'upsert', 'gh', '101', 'cred_1', self::SECRET_ID );
			self::assertSame( 'setup_outcome_unknown', $upsert_carried['code'] );
			self::assertSame( 'ambiguous', $upsert_carried['state'] );
			self::assertFalse( $upsert_carried['inline_safe'] );
			self::assertNull( $upsert_carried['remediation'] );

			$validate_carried = $carried_coord->execute( 'validate', 'gh', '101', 'cred_1', null );
			self::assertSame( 'http_timeout', $validate_carried['code'] );
			self::assertSame( $carried_timed->failure->message(), $validate_carried['remediation'] );

			$remove_carried = $carried_coord->execute( 'remove', 'gh', '101', 'cred_1', null );
			self::assertSame( 'remove_outcome_unknown', $remove_carried['code'] );
			self::assertSame( 'ambiguous', $remove_carried['state'] );
			self::assertFalse( $remove_carried['inline_safe'] );
			self::assertNull( $remove_carried['remediation'] );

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
				$ambiguous_upsert = $this->coordinator_with_custom_locks(
					new ControllerTestLifecycleProvider( upsert_throw: $upsert_throw )
				)->execute( 'upsert', 'gh', '101', 'cred_1', self::SECRET_ID );
				self::assertSame( 'setup_outcome_unknown', $ambiguous_upsert['code'], $reason );
				self::assertSame( 'ambiguous', $ambiguous_upsert['state'], $reason );
				self::assertFalse( $ambiguous_upsert['inline_safe'], $reason );
				self::assertNull( $ambiguous_upsert['remediation'], $reason );

				$notice = $display->notice( $ambiguous_upsert['code'], 'GitHub', $ambiguous_upsert['remediation'], 'upsert', $ambiguous_upsert['state'] );
				self::assertSame(
					'Webhook management could not confirm whether setup changed the remote hook. Inspect the Git provider before retrying.',
					$notice,
					$reason
				);
				self::assertStringNotContainsString( 'Nothing was changed', $notice, $reason );
			}

			// End-to-end controller + display panel check for ambiguous upsert (permission_denied) and remove (http_timeout).
			$upsert_harness  = $this->harness( new ControllerTestLifecycleProvider( upsert_throw: $carried_denied ) );
			$upsert_redirect = $upsert_harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
				$this->nonce( 'upsert' )
			);
			$_GET            = $this->query_of( $upsert_redirect );
			$upsert_context  = $upsert_harness['controller']->panel_context( 'gh', '101' );
			self::assertSame( 'setup_outcome_unknown', $upsert_context['result'] );
			self::assertSame( 'ambiguous', $upsert_context['state'] );
			$rendered_upsert = $upsert_harness['display']->notice( (string) $upsert_context['result'], 'GitHub', $upsert_context['remediation'], $upsert_context['operation'], $upsert_context['state'] );
			self::assertStringContainsString( 'could not confirm whether setup changed the remote hook', $rendered_upsert );
			self::assertStringNotContainsString( 'Nothing was changed', $rendered_upsert );

			$remove_harness  = $this->harness( new ControllerTestLifecycleProvider( delete_throw: $carried_timed ) );
			$remove_redirect = $remove_harness['controller']->handle_admin_post(
				$this->post_request( 'remove', 'cred_1', '' ),
				$this->nonce( 'remove' )
			);
			$_GET            = $this->query_of( $remove_redirect );
			$remove_context  = $remove_harness['controller']->panel_context( 'gh', '101' );
			self::assertSame( 'remove_outcome_unknown', $remove_context['result'] );
			self::assertSame( 'ambiguous', $remove_context['state'] );
			$rendered_remove = $remove_harness['display']->notice( (string) $remove_context['result'], 'GitHub', $remove_context['remediation'], $remove_context['operation'], $remove_context['state'] );
			self::assertStringContainsString( 'Validate or inspect the hook on GitHub before retrying', $rendered_remove );

			$ping_carried = $this->coordinator_with_custom_locks(
				new ControllerTestLifecycleProvider( ping_throw: $carried_dns )
			)->execute( 'validate', 'gh', '101', 'cred_1', null );
			self::assertSame( 'dns_failed', $ping_carried['ping_code'] );
			self::assertSame( $carried_dns->failure->message(), $ping_carried['ping_remediation'] );

			$carried_logs = implode( "\n", $this->captured_log_lines() );
			self::assertStringContainsString( '"reason":"rate_limited"', $carried_logs );
			self::assertStringContainsString( '"source_code":"github.sso_required"', $carried_logs );
			self::assertStringContainsString( '"reason":"http_timeout"', $carried_logs );
			self::assertStringContainsString( '"reason":"permission_denied"', $carried_logs );
			self::assertStringContainsString( '"reason":"response_invalid"', $carried_logs );
			self::assertStringContainsString( '"reason":"dns_failed"', $carried_logs );
			self::assertStringNotContainsString( 'secret-webhook-canary', $carried_logs );

			$activity_codes = array_map(
				static fn ( array $row ): ?string => json_decode( (string) ( $row['facts'] ?? '' ), true )['webhook_local_code'] ?? null,
				$activity_conn->rows
			);
			self::assertSame( array( 'setup_outcome_unknown', 'http_timeout', 'remove_outcome_unknown' ), $activity_codes );

			// 3. Unreviewed carried source_code values (synthetic hostnames, private slugs, opaque codes) are omitted from webhook logs.
			foreach ( array( 'internal.example.test', 'acme_client_portal', 'opaque_custom_code' ) as $unreviewed_code ) {
				$before = count( $this->captured_log_lines() );
				$this->coordinator_with_custom_locks(
					new ControllerTestLifecycleProvider(
						check_throw: new ProviderRequestFailed(
							new ProviderFailure( 'http_4xx_other', 422, source_code: $unreviewed_code )
						)
					)
				)->execute( 'validate', 'gh', '101', 'cred_1', null );
				$new_lines = array_slice( $this->captured_log_lines(), $before );
				self::assertCount( 1, $new_lines, $unreviewed_code );
				self::assertStringContainsString( '"reason":"http_4xx_other"', $new_lines[0], $unreviewed_code );
				self::assertStringNotContainsString( 'source_code', $new_lines[0], $unreviewed_code );
				self::assertStringNotContainsString( $unreviewed_code, $new_lines[0], $unreviewed_code );
			}
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_state_one_assisted_setup_auto_provisions_storage_saves_secret_and_dispatches_upsert(): void {
		$provisioned_dir    = sys_get_temp_dir() . '/ran-booster-webhook-setup-' . bin2hex( random_bytes( 8 ) );
		$provisioned_path   = $provisioned_dir . '/ran-booster-store.json';
		$previous_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$previous_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary storage fixture.
		self::assertTrue( mkdir( $provisioned_dir, 0700 ) );
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;

			$policies = ShippedSecretPolicyCatalog::create();
			$secrets  = new SecretsFile(
				null,
				array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'a', 36 ) ),
				$policies,
				new InMemorySiteKeyStore( $provisioned_path )
			);
			self::assertNull( $secrets->path() );

			$provisioner = $this->createMock( SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )
				->willReturn( SecretsStorageProvisioningResult::setup_available( $provisioned_path ) );
			$provisioner->expects( self::once() )->method( 'provision' )
				->willReturn( SecretsStorageProvisioningResult::pending_verification( $provisioned_path ) );

			$provider = new ControllerTestLifecycleProvider(
				upsert_result: self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
				ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
			);
			$harness  = $this->fresh_storage_harness( $provider, $secrets, $provisioner );

			self::assertSame( WebhookReadiness::STORAGE_SETUP_AVAILABLE, $harness['readiness']->storage_state( 'gh' ) );

			$redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET ),
				$this->nonce( 'upsert' )
			);
			$query    = $this->query_of( $redirect );

			self::assertSame( $provisioned_path, $secrets->path() );
			self::assertFileExists( $provisioned_path );
			self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
			self::assertSame( 'configured_pending_delivery', $query['webhook_management_result'] ?? null );
			self::assertSame( 'succeeded', $query['webhook_management_state'] ?? null );
			self::assertSame( 'ping_requested', $query['webhook_management_ping'] ?? null );
			self::assertSame( SecretsFile::CONSTANT_PROFILE, $provider->last_upsert['credential_id'] ?? null );

			$saved_profiles = $secrets->webhook_profiles( 'gh' );
			self::assertCount( 1, $saved_profiles );
			$saved_id = array_key_first( $saved_profiles );
			self::assertIsString( $saved_id );
			self::assertSame( 'repository', $saved_profiles[ $saved_id ]['scope'] );
			self::assertSame( '101', $saved_profiles[ $saved_id ]['authority_id'] );
			self::assertSame( 'assisted', $saved_profiles[ $saved_id ]['origin'] );

			$saved_materials = $secrets->webhook_materials( 'gh' );
			self::assertSame( $saved_materials[ $saved_id ]['secret'], $provider->last_upsert['signing_secret'] ?? null );

			$record = $harness['state']->find( 'gh', '101' );
			self::assertIsArray( $record );
			self::assertSame( $saved_id, $record['created_secret_id'] );
			self::assertSame( 1, $record['created_secret_revision'] );
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
			if ( null === $previous_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $previous_diag;
			}
			InMemorySiteKeyStore::reset( $provisioned_path );
			foreach ( array( $provisioned_path, $provisioned_path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated temporary storage fixture.
					unlink( $file );
				}
			}
			if ( is_dir( $provisioned_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated temporary storage fixture.
				rmdir( $provisioned_dir );
			}
		}
	}

	public function test_state_one_assisted_setup_fails_cleanly_when_provisioning_fails(): void {
		$provisioned_dir    = sys_get_temp_dir() . '/ran-booster-webhook-setup-fail-' . bin2hex( random_bytes( 8 ) );
		$provisioned_path   = $provisioned_dir . '/ran-booster-store.json';
		$previous_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$previous_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary storage fixture.
		self::assertTrue( mkdir( $provisioned_dir, 0700 ) );
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;

			$secrets     = new SecretsFile(
				null,
				array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'b', 36 ) ),
				ShippedSecretPolicyCatalog::create(),
				new InMemorySiteKeyStore( $provisioned_path )
			);
			$provisioner = $this->createMock( SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )
				->willReturn( SecretsStorageProvisioningResult::setup_available( $provisioned_path ) );
			$provisioner->expects( self::once() )->method( 'provision' )
				->willReturn( SecretsStorageProvisioningResult::manual_required( 'wp_config_write_failed', 'Could not update wp-config.php.' ) );

			$provider = new ControllerTestLifecycleProvider();
			$harness  = $this->fresh_storage_harness( $provider, $secrets, $provisioner );

			$redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET ),
				$this->nonce( 'upsert' )
			);
			$query    = $this->query_of( $redirect );

			self::assertSame( 'secret_preparation_failed', $query['webhook_management_result'] ?? null );
			self::assertSame( array(), $provider->calls );
			self::assertNull( $secrets->path() );
			self::assertFileDoesNotExist( $provisioned_path );
			self::assertSame( array(), $secrets->webhook_profiles( 'gh' ) );
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
			if ( null === $previous_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $previous_diag;
			}
			InMemorySiteKeyStore::reset( $provisioned_path );
			if ( is_dir( $provisioned_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated temporary storage fixture.
				rmdir( $provisioned_dir );
			}
		}
	}

	public function test_coordinator_refuses_validate_and_remove_when_local_storage_is_unconfigured(): void {
		$previous_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$previous_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		$retained_state     = array(
			'gh:101' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-09-05T12:00:00Z',
				'last_verified_secret_id' => null,
				'created_secret_id'       => null,
				'created_secret_revision' => null,
			),
		);
		$key_scope          = sys_get_temp_dir() . '/ran-booster-webhook-unconfigured-' . bin2hex( random_bytes( 8 ) );
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;

			$secrets = new SecretsFile(
				null,
				array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'c', 36 ) ),
				ShippedSecretPolicyCatalog::create(),
				new InMemorySiteKeyStore( $key_scope )
			);

			// State 1 (STORAGE_SETUP_AVAILABLE): validate and remove (both Branch and Releases-only) are refused before provider dispatch.
			$state_one_provisioner = $this->createMock( SecretsStorageProvisioner::class );
			$state_one_provisioner->method( 'status' )
				->willReturn( SecretsStorageProvisioningResult::setup_available( '/private/.ran-booster/site/ran-booster-store.json' ) );
			$state_one_provisioner->expects( self::never() )->method( 'provision' );

			$branch_provider = new ControllerTestLifecycleProvider();
			$branch_harness  = $this->fresh_storage_harness( $branch_provider, $secrets, $state_one_provisioner, $retained_state );
			self::assertSame( WebhookReadiness::STORAGE_SETUP_AVAILABLE, $branch_harness['readiness']->storage_state( 'gh' ) );

			$validate_state_one = $branch_harness['coordinator']->execute( 'validate', 'gh', '101', SecretsFile::CONSTANT_PROFILE, null );
			self::assertSame( 'invalid_request', $validate_state_one['code'] );
			self::assertFalse( $validate_state_one['successful'] );

			$remove_state_one = $branch_harness['coordinator']->execute( 'remove', 'gh', '101', SecretsFile::CONSTANT_PROFILE, null );
			self::assertSame( 'invalid_request', $remove_state_one['code'] );
			self::assertFalse( $remove_state_one['successful'] );
			self::assertSame( array(), $branch_provider->calls );

			// Releases-only repository with retained verification history also refuses remove in State 1.
			$release_provider = new ControllerTestLifecycleProvider();
			$release_harness  = $this->fresh_storage_harness(
				$release_provider,
				$secrets,
				$state_one_provisioner,
				$retained_state,
				PackageSource::RELEASE_ASSET
			);
			$release_remove   = $release_harness['coordinator']->execute( 'remove', 'gh', '101', SecretsFile::CONSTANT_PROFILE, null );
			self::assertSame( 'invalid_request', $release_remove['code'] );
			self::assertSame( array(), $release_provider->calls );

			// State 2 (STORAGE_NOT_CONFIGURED): validate and remove are also refused before provider dispatch.
			$state_two_provisioner = $this->createMock( SecretsStorageProvisioner::class );
			$state_two_provisioner->method( 'status' )
				->willReturn( SecretsStorageProvisioningResult::manual_required( 'location_unavailable', 'Manual setup required.' ) );
			$state_two_provisioner->expects( self::never() )->method( 'provision' );

			$state_two_provider = new ControllerTestLifecycleProvider();
			$state_two_harness  = $this->fresh_storage_harness( $state_two_provider, $secrets, $state_two_provisioner, $retained_state );
			self::assertSame( WebhookReadiness::STORAGE_NOT_CONFIGURED, $state_two_harness['readiness']->storage_state( 'gh' ) );

			self::assertSame( 'invalid_request', $state_two_harness['coordinator']->execute( 'validate', 'gh', '101', SecretsFile::CONSTANT_PROFILE, null )['code'] );
			self::assertSame( 'invalid_request', $state_two_harness['coordinator']->execute( 'remove', 'gh', '101', SecretsFile::CONSTANT_PROFILE, null )['code'] );
			self::assertSame( array(), $state_two_provider->calls );
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
			if ( null === $previous_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $previous_diag;
			}
			InMemorySiteKeyStore::reset( $key_scope );
		}
	}

	public function test_constant_backed_credential_survives_first_save_auto_provisioning_rollback_retry_validate_and_remove(): void {
		$provisioned_dir    = sys_get_temp_dir() . '/ran-booster-webhook-const-retry-' . bin2hex( random_bytes( 8 ) );
		$provisioned_path   = $provisioned_dir . '/ran-booster-store.json';
		$previous_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;
		$previous_diag      = $GLOBALS['ran_booster_diagnostic_policy_allowed'] ?? null;
		$previous_caps      = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary storage fixture.
		self::assertTrue( mkdir( $provisioned_dir, 0700 ) );
		try {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
			$GLOBALS['ran_booster_diagnostic_policy_allowed']        = true;
			$GLOBALS['ran_booster_test_capabilities']                = array(
				'manage_options'   => true,
				'activate_plugins' => true,
			);

			$secrets     = new SecretsFile(
				null,
				array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'd', 36 ) ),
				ShippedSecretPolicyCatalog::create(),
				new InMemorySiteKeyStore( $provisioned_path )
			);
			$provisioner = $this->createMock( SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )
				->willReturn( SecretsStorageProvisioningResult::setup_available( $provisioned_path ) );
			$provisioner->expects( self::once() )->method( 'provision' )
				->willReturn( SecretsStorageProvisioningResult::pending_verification( $provisioned_path ) );

			$provider = new ControllerTestLifecycleProvider(
				upsert_results: array(
					self::op_result( 'failed', 'operation_failed', 'unknown', 'unknown', null ),
					self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
				),
				check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
				ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' ),
				delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
			);
			$harness  = $this->fresh_storage_harness( $provider, $secrets, $provisioner );

			// 1. Fresh site starts in STORAGE_SETUP_AVAILABLE with the constant-backed credential eligible.
			$before = $harness['readiness']->evaluate( 'gh' );
			self::assertSame( WebhookReadiness::READY, $before['site']['status'] );
			self::assertSame( WebhookReadiness::STORAGE_SETUP_AVAILABLE, $before['site']['storage_state'] ?? null );
			self::assertSame( array( SecretsFile::CONSTANT_PROFILE ), array_column( $harness['readiness']->credential_choices( 'gh' ), 'id' ) );

			// 2. First assisted Set up auto-provisions storage, then transient provider failure rolls back the generated signing secret.
			$first_redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET ),
				$this->nonce( 'upsert' )
			);
			$first_query    = $this->query_of( $first_redirect );
			self::assertSame( 'operation_failed', $first_query['webhook_management_result'] ?? null );
			self::assertSame( 'failed', $first_query['webhook_management_state'] ?? null );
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
			$retry_redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET ),
				$this->nonce( 'upsert' )
			);
			$retry_query    = $this->query_of( $retry_redirect );
			self::assertSame( 'configured_pending_delivery', $retry_query['webhook_management_result'] ?? null );
			self::assertSame( 'succeeded', $retry_query['webhook_management_state'] ?? null );
			self::assertSame( 'ping_requested', $retry_query['webhook_management_ping'] ?? null );

			$saved_profiles = $secrets->webhook_profiles( 'gh' );
			self::assertCount( 1, $saved_profiles );
			$saved_id = array_key_first( $saved_profiles );
			self::assertIsString( $saved_id );
			$record_after_retry = $harness['state']->find( 'gh', '101' );
			self::assertIsArray( $record_after_retry );
			self::assertSame( $saved_id, $record_after_retry['created_secret_id'] );

			// 5. Steady-state Validate succeeds with the constant-backed credential once storage is ready.
			$validate_redirect = $harness['controller']->handle_admin_post(
				$this->post_request( 'validate', SecretsFile::CONSTANT_PROFILE, '' ),
				$this->nonce( 'validate' )
			);
			$validate_query    = $this->query_of( $validate_redirect );
			self::assertSame( 'configuration_confirmed', $validate_query['webhook_management_result'] ?? null );
			self::assertSame( 'succeeded', $validate_query['webhook_management_state'] ?? null );
			self::assertSame( 'ping_requested', $validate_query['webhook_management_ping'] ?? null );

			// 6. Steady-state Remove succeeds with the constant-backed credential, releases the generated secret, and clears local state.
			$remove_request                          = $this->post_request( 'remove', SecretsFile::CONSTANT_PROFILE, '' );
			$remove_request['ran_booster_confirmed'] = '1';
			$remove_redirect                         = $harness['controller']->handle_admin_post(
				$remove_request,
				$this->nonce( 'remove' )
			);
			$remove_query                            = $this->query_of( $remove_redirect );
			self::assertSame( 'removed', $remove_query['webhook_management_result'] ?? null );
			self::assertSame( 'succeeded', $remove_query['webhook_management_state'] ?? null );
			self::assertSame( array(), $secrets->webhook_profiles( 'gh' ) );
			self::assertNull( $harness['state']->find( 'gh', '101' ) );
			self::assertSame( array( 'upsert', 'upsert', 'ping', 'check', 'ping', 'delete' ), $provider->calls );
			self::assertSame(
				array(
					array(
						'operation'     => 'upsert',
						'credential_id' => SecretsFile::CONSTANT_PROFILE,
					),
					array(
						'operation'     => 'upsert',
						'credential_id' => SecretsFile::CONSTANT_PROFILE,
					),
					array(
						'operation'     => 'ping',
						'credential_id' => SecretsFile::CONSTANT_PROFILE,
					),
					array(
						'operation'     => 'check',
						'credential_id' => SecretsFile::CONSTANT_PROFILE,
					),
					array(
						'operation'     => 'ping',
						'credential_id' => SecretsFile::CONSTANT_PROFILE,
					),
					array(
						'operation'     => 'delete',
						'credential_id' => SecretsFile::CONSTANT_PROFILE,
					),
				),
				$provider->call_credentials
			);
		} finally {
			if ( null === $previous_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $previous_file_mods;
			}
			if ( null === $previous_diag ) {
				unset( $GLOBALS['ran_booster_diagnostic_policy_allowed'] );
			} else {
				$GLOBALS['ran_booster_diagnostic_policy_allowed'] = $previous_diag;
			}
			if ( null === $previous_caps ) {
				unset( $GLOBALS['ran_booster_test_capabilities'] );
			} else {
				$GLOBALS['ran_booster_test_capabilities'] = $previous_caps;
			}
			InMemorySiteKeyStore::reset( $provisioned_path );
			foreach ( array( $provisioned_path, $provisioned_path . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated temporary storage fixture.
					unlink( $file );
				}
			}
			if ( is_dir( $provisioned_dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated temporary storage fixture.
				rmdir( $provisioned_dir );
			}
		}
	}

	public function test_assisted_upsert_generates_canonical_whsec_secret_for_standard_webhooks_and_keeps_hex_for_hub_hmac(): void {
		$directory = sys_get_temp_dir() . '/ran-booster-webhook-gen-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary storage fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$standard_path = $directory . '/standard.json';
		$hub_path      = $directory . '/hub.json';

		try {
			$standard_policy   = new class() implements ProviderWebhookPolicy, WebhookVerificationSchemePolicy {
				public function get_provider(): ProviderCode {
					return ProviderCode::parse( 'gh' );
				}

				public function get_retained_headers(): array {
					return array( 'webhook-id', 'webhook-timestamp', 'webhook-signature' );
				}

				public function get_signature_header(): string {
					return 'webhook-signature';
				}

				public function get_verification_scheme(): string {
					return WebhookVerificationSchemePolicy::STANDARD_WEBHOOKS;
				}

				public function normalize_webhook( array $metadata, mixed $secret ): array {
					return array(
						'label'        => is_string( $metadata['label'] ?? null ) ? $metadata['label'] : '',
						'scope'        => is_string( $metadata['scope'] ?? null ) ? $metadata['scope'] : 'repository',
						'target'       => is_string( $metadata['target'] ?? null ) ? $metadata['target'] : '',
						'authority_id' => is_string( $metadata['authority_id'] ?? null ) ? $metadata['authority_id'] : '',
						'secret'       => is_string( $secret ) ? $secret : '',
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
			$credential_policy = new class() implements ProviderCredentialPolicy {
				public function get_provider(): ProviderCode {
					return ProviderCode::parse( 'gh' );
				}

				public function normalize_credential( array $metadata, mixed $secret ): array {
					return array(
						'label'         => is_string( $metadata['label'] ?? null ) ? $metadata['label'] : '',
						'kind'          => is_string( $metadata['kind'] ?? null ) ? $metadata['kind'] : 'pat',
						'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
						'secret'        => is_string( $secret ) ? $secret : '',
					);
				}

				public function get_constant_names(): array {
					return array();
				}

				public function credential_from_constants( array $constants ): array {
					unset( $constants );
					return array(
						'label'         => 'Constant token',
						'kind'          => 'pat',
						'configuration' => array(),
						'secret'        => 'constant-token-value',
					);
				}

				public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
					unset( $metadata, $secret );
				}
			};

			// 1. Standard Webhooks provider receives canonical whsec_ + standard base64 (32 decoded bytes, '=' padded).
			$standard_catalog = new ProviderSecretPolicyCatalog();
			$standard_catalog->register( ProviderCode::parse( 'gh' ), $credential_policy, $standard_policy );
			$standard_secrets  = SecretsFileTestFactory::create( $standard_path, array(), $standard_catalog );
			$standard_provider = new ControllerTestLifecycleProvider( webhook_policy: $standard_policy );
			$provisioner       = $this->createStub( SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::storage_healthy( $standard_path, 'constant' ) );
			$standard_harness = $this->fresh_storage_harness( $standard_provider, $standard_secrets, $provisioner );

			$standard_outcome = $standard_harness['coordinator']->execute(
				'upsert',
				'gh',
				'101',
				SecretsFile::CONSTANT_PROFILE,
				WebhookManagementController::CREATE_REPOSITORY_SECRET
			);
			self::assertTrue( $standard_outcome['successful'] );
			self::assertIsArray( $standard_provider->last_upsert );
			$generated_standard = $standard_provider->last_upsert['signing_secret'];
			self::assertMatchesRegularExpression( '/\Awhsec_[A-Za-z0-9+\/]{43}=\z/', $generated_standard );
			$decoded = SignedWebhookVerifier::decode_standard_webhooks_secret( $generated_standard );
			self::assertIsString( $decoded );
			self::assertSame( 32, strlen( $decoded ) );

			// 2. Default hub-hmac-sha256 provider continues generating 64-character lowercase hex secrets unchanged.
			$hub_catalog = new ProviderSecretPolicyCatalog();
			$hub_catalog->register( ProviderCode::parse( 'gh' ), $credential_policy, ShippedSecretPolicyCatalog::create()->webhook_policy( 'gh' ) );
			$hub_secrets  = SecretsFileTestFactory::create( $hub_path, array(), $hub_catalog );
			$hub_provider = new ControllerTestLifecycleProvider();
			$hub_harness  = $this->fresh_storage_harness( $hub_provider, $hub_secrets, $provisioner );

			$hub_outcome = $hub_harness['coordinator']->execute(
				'upsert',
				'gh',
				'101',
				SecretsFile::CONSTANT_PROFILE,
				WebhookManagementController::CREATE_REPOSITORY_SECRET
			);
			self::assertTrue( $hub_outcome['successful'] );
			self::assertIsArray( $hub_provider->last_upsert );
			self::assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', $hub_provider->last_upsert['signing_secret'] );
		} finally {
			foreach ( array( $standard_path, $hub_path ) as $file ) {
				InMemorySiteKeyStore::reset( $file );
				foreach ( array( $file, $file . '.lock' ) as $entry ) {
					if ( is_file( $entry ) ) {
						// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated temporary storage fixture.
						unlink( $entry );
					}
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated temporary storage fixture.
				rmdir( $directory );
			}
		}
	}

	public function test_assisted_secret_replaces_in_place_with_rollback_and_switch_away_cleanup(): void {
		$directory    = sys_get_temp_dir() . '/ran-booster-webhook-inplace-' . bin2hex( random_bytes( 8 ) );
		$secrets_path = $directory . '/store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary storage fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		try {
			$secrets     = SecretsFileTestFactory::create(
				$secrets_path,
				array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'e', 36 ) ),
				ShippedSecretPolicyCatalog::create()
			);
			$original    = str_repeat( 'a', 64 );
			$assisted_id = $this->seed_assisted_secret( $secrets, $original );
			$owner_id    = $secrets->save_webhook(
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
			$provisioner = $this->createStub( SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::storage_healthy( $secrets_path, 'constant' ) );

			$provider = new ControllerTestLifecycleProvider(
				upsert_results: array(
					self::op_result( 'failed', 'permission_denied', 'unknown', 'unknown', null ),
					self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
					self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
				)
			);
			$harness  = $this->fresh_storage_harness( $provider, $secrets, $provisioner, $this->verified_assisted_state( $assisted_id ) );

			// 1. Definite remote failure rolls back the in-place replacement and keeps provenance/verification consistent.
			$failed = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET );
			self::assertSame( 'permission_denied', $failed['code'] );
			self::assertSame( 'failed', $failed['state'] );
			self::assertSame( $original, $secrets->webhook_materials( 'gh' )[ $assisted_id ]['secret'] ?? null );
			$after_fail = $harness['state']->find( 'gh', '101' );
			self::assertIsArray( $after_fail );
			self::assertSame( '2026-12-10T00:00:00Z', $after_fail['last_verified_at'] );
			self::assertSame( $assisted_id, $after_fail['last_verified_secret_id'] );
			self::assertSame( $assisted_id, $after_fail['created_secret_id'] );
			self::assertSame( $secrets->webhook_profiles( 'gh' )[ $assisted_id ]['revision'] ?? null, $after_fail['created_secret_revision'] );

			// 2. Succeeded Set up replaces the Booster-created secret in place under the same ID and updates provenance revision.
			$replaced = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET );
			self::assertTrue( $replaced['successful'] );
			self::assertIsArray( $provider->last_upsert );
			$new_secret = $provider->last_upsert['signing_secret'];
			self::assertNotSame( $original, $new_secret );
			self::assertSame( $new_secret, $secrets->webhook_materials( 'gh' )[ $assisted_id ]['secret'] ?? null );
			self::assertCount( 2, $secrets->webhook_profiles( 'gh' ) );
			$after_replace = $harness['state']->find( 'gh', '101' );
			self::assertIsArray( $after_replace );
			self::assertNull( $after_replace['last_verified_at'] );
			self::assertSame( $assisted_id, $after_replace['created_secret_id'] );
			self::assertSame( $secrets->webhook_profiles( 'gh' )[ $assisted_id ]['revision'] ?? null, $after_replace['created_secret_revision'] );

			// 3. Switching away to another saved secret releases the unchanged Booster-created secret instead of orphaning it.
			$switched = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, $owner_id );
			self::assertTrue( $switched['successful'] );
			self::assertNull( $harness['state']->find( 'gh', '101' ) );
			self::assertSame( array( $owner_id ), array_keys( $secrets->webhook_profiles( 'gh' ) ) );
		} finally {
			$this->cleanup_temp_secrets_file( $secrets_path, $directory );
		}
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
		$directory    = sys_get_temp_dir() . '/ran-booster-webhook-uncertain-' . bin2hex( random_bytes( 8 ) );
		$secrets_path = $directory . '/store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary storage fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		try {
			$secrets     = SecretsFileTestFactory::create(
				$secrets_path,
				array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'e', 36 ) ),
				ShippedSecretPolicyCatalog::create()
			);
			$original    = str_repeat( 'a', 64 );
			$assisted_id = $this->seed_assisted_secret( $secrets, $original );
			$provisioner = $this->createStub( SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::storage_healthy( $secrets_path, 'constant' ) );
			$provider = match ( $mode ) {
				'throw'     => new ControllerTestLifecycleProvider( upsert_throw: new \RuntimeException( 'timeout' ) ),
				'ambiguous' => new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'ambiguous', 'setup_failed_ambiguous', 'unknown', 'unknown', null ) ),
				'partial'   => new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'partial', 'setup_compensation_incomplete', 'unknown', 'unknown', null ) ),
			};
			$harness = $this->fresh_storage_harness( $provider, $secrets, $provisioner, $this->verified_assisted_state( $assisted_id ) );

			$outcome = $harness['coordinator']->execute( 'upsert', 'gh', '101', SecretsFile::CONSTANT_PROFILE, WebhookManagementController::CREATE_REPOSITORY_SECRET );
			self::assertSame( $expected_code, $outcome['code'] );
			self::assertSame( $expected_state, $outcome['state'] );
			self::assertFalse( $outcome['inline_safe'] );

			$stored_material = $secrets->webhook_materials( 'gh' )[ $assisted_id ] ?? null;
			self::assertIsArray( $stored_material );
			self::assertNotSame( $original, $stored_material['secret'] );
			$state = $harness['state']->find( 'gh', '101' );
			self::assertIsArray( $state );
			self::assertNull( $state['last_verified_at'] );
			self::assertNull( $state['last_verified_secret_id'] );
			self::assertSame( $assisted_id, $state['created_secret_id'] );
			self::assertSame( $stored_material['revision'], $state['created_secret_revision'] );

			// A subsequent Remove finds the synced revision and cleanly releases the secret without orphaning it.
			$removed = $harness['coordinator']->execute( 'remove', 'gh', '101', SecretsFile::CONSTANT_PROFILE, null );
			self::assertTrue( $removed['successful'] );
			self::assertNull( $harness['state']->find( 'gh', '101' ) );
			self::assertSame( array(), $secrets->webhook_profiles( 'gh' ) );
		} finally {
			$this->cleanup_temp_secrets_file( $secrets_path, $directory );
		}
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
		$directory    = sys_get_temp_dir() . '/ran-booster-webhook-prelocal-' . bin2hex( random_bytes( 8 ) );
		$secrets_path = $directory . '/store.json';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary storage fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$secrets = SecretsFileTestFactory::create(
				$secrets_path,
				array( 'RAN_BOOSTER_GITHUB_TOKEN' => 'ghp_' . str_repeat( 'f', 36 ) ),
				ShippedSecretPolicyCatalog::create()
			);
			if ( 'manual_duplicate' === $scenario ) {
				$secrets->save_webhook(
					'gh',
					null,
					array(
						'label'        => 'Manual repository secret',
						'scope'        => 'repository',
						'target'       => 'owner/repo',
						'authority_id' => '101',
						'origin'       => 'manual',
					),
					str_repeat( 'c', 64 )
				);
			} else {
				for ( $i = 0; $i < SecretsFile::DEFAULT_WEBHOOK_PROFILES; ++$i ) {
					$secrets->save_webhook(
						'gh',
						null,
						array(
							'label'        => 'Other repo ' . $i,
							'scope'        => 'repository',
							'target'       => 'owner/other-' . $i,
							'authority_id' => (string) ( 200 + $i ),
							'origin'       => 'manual',
						),
						str_repeat( 'd', 64 )
					);
				}
			}

			$provisioner = $this->createStub( SecretsStorageProvisioner::class );
			$provisioner->method( 'status' )->willReturn( SecretsStorageProvisioningResult::storage_healthy( $secrets_path, 'constant' ) );
			$provider      = new ControllerTestLifecycleProvider();
			$activity_conn = new InMemoryActivityConnection();
			$harness       = $this->fresh_storage_harness( $provider, $secrets, $provisioner, activity: new ActivityStore( $activity_conn ) );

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
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
			$this->cleanup_temp_secrets_file( $secrets_path, $directory );
		}
	}

	private function seed_assisted_secret( SecretsFile $secrets, string $secret ): string {
		return $secrets->save_webhook(
			'gh',
			null,
			array(
				'label'        => 'Repository webhook for owner/repo',
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => '101',
				'origin'       => 'assisted',
			),
			$secret
		);
	}

	/** @return array<string, array<string, mixed>> */
	private function verified_assisted_state( string $assisted_id ): array {
		return array(
			'gh:101' => array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => '2026-12-10T00:00:00Z',
				'last_verified_secret_id' => $assisted_id,
				'created_secret_id'       => $assisted_id,
				'created_secret_revision' => 1,
			),
		);
	}

	private function cleanup_temp_secrets_file( string $secrets_path, string $directory ): void {
		InMemorySiteKeyStore::reset( $secrets_path );
		foreach ( array( $secrets_path, $secrets_path . '.lock' ) as $entry ) {
			if ( is_file( $entry ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up isolated temporary storage fixture.
				unlink( $entry );
			}
		}
		if ( is_dir( $directory ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up isolated temporary storage fixture.
			rmdir( $directory );
		}
	}

	/**
	 * @param (callable(): string)|null     $clock
	 * @param (callable(string): bool)|null $acquire_lock
	 * @param (callable(string): bool)|null $release_lock
	 */
	private function coordinator(
		RepositoryProvider $provider,
		?callable $clock = null,
		?callable $acquire_lock = null,
		?callable $release_lock = null,
		?ActivityStore $activity = null,
		string $identifier = 'owner/one.php'
	): WebhookOperationCoordinator {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( $identifier );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repo', '101', 'main', true, 'cred_1' ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '101' );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( 'cred_1' );

		$plugin_repo = $this->createMock( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$theme_repo = $this->createMock( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$secrets   = new ControllerTestSecretsFile( self::SECRET_ID, '101' );
		$storage   = array(
			'exists' => false,
			'value'  => array(),
		);
		$state     = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage = array(
					'exists' => true,
					'value'  => $replacement,
				);
				return true;
			},
			static fn (): array => $storage
		);
		$readiness = new WebhookReadiness(
			$plugin_repo,
			$theme_repo,
			$secrets,
			$this->createMock( Database::class ),
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		return new WebhookOperationCoordinator(
			$readiness,
			$state,
			$secrets,
			new ProviderRegistry( array( $provider ) ),
			$activity,
			$acquire_lock,
			$release_lock,
			$clock ?? static fn (): string => '2026-09-14T00:00:00Z'
		);
	}

	/** @param callable(): string $clock */
	private function coordinator_with_default_lease( RepositoryProvider $provider, callable $clock ): WebhookOperationCoordinator {
		return $this->coordinator( $provider, clock: $clock, identifier: 'owner/repo.php' );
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
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( 'owner/one.php' );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repo', '101', 'main', true, SecretsFile::CONSTANT_PROFILE ) );
		$package->method( 'get_provider_repository_id' )->willReturn( '101' );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( SecretsFile::CONSTANT_PROFILE );

		$plugin_repo = $this->createMock( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$theme_repo = $this->createMock( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$database = $this->createMock( Database::class );
		$registry = new ProviderRegistry( array( $provider ) );

		$storage = array(
			'exists' => array() !== $state_rows,
			'value'  => $state_rows,
		);
		$state   = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage['exists'] = true;
				$storage['value']  = $replacement;

				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);

		$readiness   = new WebhookReadiness(
			$plugin_repo,
			$theme_repo,
			$secrets,
			$database,
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
			$state,
			$provisioner
		);
		$display     = new WebhookDisplayModel( $readiness, $state );
		$coordinator = new WebhookOperationCoordinator(
			$readiness,
			$state,
			$secrets,
			$registry,
			$activity,
			static fn (): bool => true,
			static fn (): bool => true,
			static fn (): string => '2026-09-14T00:00:00Z',
			$provisioner
		);
		$controller  = new WebhookManagementController(
			$coordinator,
			$display,
			$registry,
			new ManagedPackageWebhookAuthorityResolver( $plugin_repo, $theme_repo )
		);

		return array(
			'controller'  => $controller,
			'coordinator' => $coordinator,
			'readiness'   => $readiness,
			'state'       => $state,
		);
	}

	public function test_ping_unsupported_succeeds_validate_and_records_skipped_ping_activity(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$activity_conn = new InMemoryActivityConnection();
			$activity      = new ActivityStore( $activity_conn );
			$provider      = new ControllerTestLifecycleProvider(
				ping_result: RepositoryWebhookOperationResult::failed( 'ping_unsupported', 'Test pings are not supported.' )
			);
			$coordinator   = $this->coordinator_with_custom_locks( $provider, activity: $activity );

			$validate = $coordinator->execute( 'validate', 'gh', '101', 'cred_1', null );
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
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	/**
	 * @param (callable(string): bool)|null $acquire_lock
	 * @param (callable(string): bool)|null $release_lock
	 */
	private function coordinator_with_custom_locks(
		ControllerTestLifecycleProvider $provider,
		?callable $acquire_lock = null,
		?callable $release_lock = null,
		?ActivityStore $activity = null
	): WebhookOperationCoordinator {
		return $this->coordinator(
			$provider,
			acquire_lock: $acquire_lock ?? static fn (): bool => true,
			release_lock: $release_lock ?? static fn (): bool => true,
			activity: $activity
		);
	}
}
