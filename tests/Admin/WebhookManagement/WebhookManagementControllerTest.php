<?php
/**
 * Unit tests for stateless repository webhook management controller and operation coordinator behavior.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin\WebhookManagement;

require_once dirname( __DIR__, 2 ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/Activity/InMemoryActivityConnection.php';
require_once __DIR__ . '/RepositoryWebhookManagementControlsWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\WebhookManagement\Display\WebhookDisplayModel;
use RAN\Admin\WebhookManagement\Operation\WebhookOperationCoordinator;
use RAN\Admin\WebhookManagement\WebhookManagementController;
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Admin\WebhookManagement\WebhookStateStore;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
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
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\RepositoryProvider\Support\ShippedSecretPolicyCatalog;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Webhook\SignedWebhookVerifier;

require_once dirname( __DIR__, 2 ) . '/Support/WordPressTestStubs.php';

final class WebhookManagementControllerTest extends TestCase {
	use CapturesBoosterLog;

	private const SECRET_ID = 'wh_0123456789abcdef01234567';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_GET = array();
		unset( $GLOBALS['ran_booster_repository_webhook_management_nonce_tick'] );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
	}

	/** @return iterable<string, array{string}> */
	public static function webhook_request_repository_ids(): iterable {
		yield 'padded id' => array( 'repo-id ' );
		yield 'query characters' => array( 'repo+id%20&view#part' );
	}

	#[DataProvider( 'webhook_request_repository_ids' )]
	public function test_webhook_action_uses_the_exact_id_for_nonce_and_branch_return( string $repository_id ): void {
		$provider                 = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$controller               = $this->harness( $provider, repository_id: $repository_id )['controller'];
		$request                  = $this->post_request( 'upsert', 'cred_1', self::SECRET_ID );
		$request['repository_id'] = $repository_id;
		$request['return_url']    = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=' . rawurlencode( $repository_id );
		$query                    = $this->query_of( $controller->handle_admin_post( $request, 'nonce:ran_booster_repository_webhook_upsert_gh_' . $repository_id ) );

		self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
		self::assertSame( $repository_id, $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
		$_GET = $query;
		self::assertSame( 'configured_pending_delivery', $controller->panel_context( 'gh', $repository_id )['result'] );

		$since = $query['webhook_management_since'] ?? null;
		self::assertIsString( $since );
		self::assertFalse(
			$controller->delivery_status(
				array(
					'provider_code' => 'gh',
					'repository_id' => $repository_id,
					'since'         => $since,
					'_wpnonce'      => 'nonce:' . WebhookManagementController::delivery_nonce_action( 'gh', $repository_id, $since ),
				)
			)
		);
	}

	public function test_upsert_runs_explicit_ping_and_records_state_and_listen_since(): void {
		$provider = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness  = $this->harness( $provider );

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
			$this->nonce( 'upsert' )
		);
		$query    = $this->query_of( $redirect );

		self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
		self::assertSame( 'upsert', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'configured_pending_delivery', $query['webhook_management_result'] ?? null );
		self::assertSame( 'succeeded', $query['webhook_management_state'] ?? null );
		self::assertSame( 'ping_requested', $query['webhook_management_ping'] ?? null );
		self::assertSame( 'succeeded', $query['webhook_management_ping_state'] ?? null );
		self::assertNotEmpty( $query['webhook_management_since'] ?? '' );

		// Redirect query verifies cleanly via panel_context().
		$_GET    = $query;
		$context = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( 'configured_pending_delivery', $context['result'] );
		self::assertSame( 'upsert', $context['operation'] );
		self::assertSame( 'ping_requested', $context['ping'] );
		self::assertSame( $query['webhook_management_since'], $context['since'] );
	}

	public function test_upsert_with_missing_secret_selection_is_rejected_without_remote_calls(): void {
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness( $provider );

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'upsert', 'cred_1', '' ),
			$this->nonce( 'upsert' )
		);
		$query    = $this->query_of( $redirect );

		self::assertSame( array(), $provider->calls );
		self::assertSame( 'invalid_request', $query['webhook_management_result'] ?? null );
	}

	/** @return array<string, array{string, string, bool}> */
	public static function missing_credential_operations(): array {
		return array(
			'upsert with blank secret' => array( 'upsert', '', true ),
			'validate'                 => array( 'validate', '', true ),
			'unconfirmed remove'       => array( 'remove', '', false ),
		);
	}

	#[DataProvider( 'missing_credential_operations' )]
	public function test_missing_credential_returns_invalid_token_redirect_across_operations_without_remote_calls_or_boxed_inline_notice(
		string $operation,
		string $profile_id,
		bool $confirmed
	): void {
		$responses = array();
		$facade    = new class( $responses ) implements \RAN\Admin\Interaction\AdminInteractionFacade {
			/** @param list<\RAN\Admin\Interaction\AdminInteractionOutcome> $responses */
			public function __construct( public array &$responses ) {
			}

			public function render_form_attributes( \RAN\Admin\Interaction\AdminInteractionRequest $request ): void {
				unset( $request );
			}

			public function is_enhanced_request( \RAN\Admin\Interaction\AdminInteractionRequest $request ): bool {
				unset( $request );

				return true;
			}

			public function respond( \RAN\Admin\Interaction\AdminInteractionOutcome $outcome ): never {
				$this->responses[] = $outcome;
				throw new \RuntimeException( 'responded' );
			}
		};

		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness( $provider );
		$harness['controller']->use_admin_interaction_facade( $facade );

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( $operation, '', $profile_id, $confirmed ),
			$this->nonce( $operation )
		);
		$query    = $this->query_of( $redirect );

		self::assertSame( array(), $provider->calls );
		self::assertSame( array(), $responses );
		self::assertSame( 'invalid_token', $query['webhook_management_result'] ?? null );
		self::assertArrayNotHasKey( 'ran_booster_confirm', $query );

		// Capability and nonce checks still take precedence over missing credential.
		$native_harness = $this->harness( new ControllerTestLifecycleProvider() );
		$forged_query   = $this->query_of(
			$native_harness['controller']->handle_admin_post(
				$this->post_request( $operation, '', $profile_id, $confirmed ),
				'forged-nonce'
			)
		);
		self::assertSame( 'invalid_request', $forged_query['webhook_management_result'] ?? null );
	}

	public function test_validate_runs_check_then_ping_on_confirmed_and_skips_ping_on_drift_or_absence(): void {
		// Confirmed -> calls check then ping, sets listen_since bumped past previous last_verified_at.
		$confirmed = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness   = $this->harness(
			$confirmed,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => gmdate( 'Y-m-d\TH:i:s\Z', time() + 60 ),
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			)
		);
		$redirect  = $harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$query     = $this->query_of( $redirect );

		self::assertSame( array( 'check', 'ping' ), $confirmed->calls );
		self::assertSame( 'validate', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'configuration_confirmed', $query['webhook_management_result'] ?? null );
		self::assertSame( 'ping_requested', $query['webhook_management_ping'] ?? null );
		self::assertNotEmpty( $query['webhook_management_since'] ?? '' );
		// Prior verification timestamp is strictly older than listen_since so delivery_status starts false.
		self::assertFalse( $harness['display']->delivery_confirmed( 'gh', '101', (string) $query['webhook_management_since'] ) );

		// Drift -> calls check only, skips ping.
		$drift          = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_drift', 'unverified', 'mismatched' )
		);
		$drift_harness  = $this->harness( $drift );
		$drift_redirect = $drift_harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$drift_query    = $this->query_of( $drift_redirect );

		self::assertSame( array( 'check' ), $drift->calls );
		self::assertSame( 'configuration_drift', $drift_query['webhook_management_result'] ?? null );
		self::assertSame( 'skipped', $drift_query['webhook_management_ping'] ?? null );

		// Hook absent -> calls check only, skips ping.
		$absent          = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'hook_absent', 'absent', 'unknown', null )
		);
		$absent_harness  = $this->harness( $absent );
		$absent_redirect = $absent_harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$absent_query    = $this->query_of( $absent_redirect );

		self::assertSame( array( 'check' ), $absent->calls );
		self::assertSame( 'hook_absent', $absent_query['webhook_management_result'] ?? null );
		self::assertSame( 'skipped', $absent_query['webhook_management_ping'] ?? null );
	}

	public function test_remove_deletes_remote_hook_local_state_and_created_secret_at_matching_revision(): void {
		$provider = new ControllerTestLifecycleProvider(
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00Z',
					'last_verified_secret_id' => self::SECRET_ID,
					'created_secret_id'       => self::SECRET_ID,
					'created_secret_revision' => 3,
				),
			)
		);

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'remove', 'cred_1', '' ),
			$this->nonce( 'remove' )
		);
		$query    = $this->query_of( $redirect );

		self::assertSame( array( 'delete' ), $provider->calls );
		self::assertSame( 'remove', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'removed', $query['webhook_management_result'] ?? null );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array( array( 'gh', self::SECRET_ID, 3 ) ), $harness['secrets']->deleted_revisions );
	}

	public function test_releases_only_repository_allows_confirmed_remove_and_rejects_upsert_and_validate(): void {
		$provider = new ControllerTestLifecycleProvider(
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00Z',
					'last_verified_secret_id' => self::SECRET_ID,
					'created_secret_id'       => self::SECRET_ID,
					'created_secret_revision' => 3,
				),
			),
			source: PackageSource::RELEASE_ASSET
		);

		// Upsert and validate stay rejected on Releases-only repositories.
		$upsert_query = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
				$this->nonce( 'upsert' )
			)
		);
		self::assertSame( 'invalid_request', $upsert_query['webhook_management_result'] ?? null );

		$validate_query = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'validate', 'cred_1', '' ),
				$this->nonce( 'validate' )
			)
		);
		self::assertSame( 'invalid_request', $validate_query['webhook_management_result'] ?? null );
		self::assertSame( array(), $provider->calls );

		// Confirmed remove cleans up remote hook, local verification state, and unchanged Booster-created secret.
		$remove_query = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'remove', 'cred_1', '' ),
				$this->nonce( 'remove' )
			)
		);
		self::assertSame( array( 'delete' ), $provider->calls );
		self::assertSame( 'remove', $remove_query['webhook_management_operation'] ?? null );
		self::assertSame( 'removed', $remove_query['webhook_management_result'] ?? null );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array( array( 'gh', self::SECRET_ID, 3 ) ), $harness['secrets']->deleted_revisions );
	}

	public function test_validate_confirms_fresh_same_second_delivery_without_skipping_a_full_second(): void {
		$provider = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' ),
			ping_result: self::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' )
		);
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00.100000Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			),
			static fn (): string => '2026-09-05T12:00:00.100000Z'
		);

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$query    = $this->query_of( $redirect );
		$since    = (string) ( $query['webhook_management_since'] ?? '' );

		self::assertSame( '2026-09-05T12:00:00.100001Z', $since );
		self::assertFalse( $harness['display']->delivery_confirmed( 'gh', '101', $since ) );

		// A fresh ping arriving later in the same second is recorded and immediately confirmed.
		self::assertSame(
			WebhookStateStore::WRITE_APPLIED,
			$harness['state']->record_verified( 'gh', '101', '2026-09-05T12:00:00.250000Z' )
		);
		self::assertTrue( $harness['display']->delivery_confirmed( 'gh', '101', $since ) );
	}

	public function test_remove_retains_secret_provenance_when_local_secret_deletion_fails_and_cleans_up_on_retry(): void {
		$provider = new ControllerTestLifecycleProvider(
			delete_result: self::op_result( 'succeeded', 'removed', 'absent', 'unknown', null )
		);
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:00.000000Z',
					'last_verified_secret_id' => self::SECRET_ID,
					'created_secret_id'       => self::SECRET_ID,
					'created_secret_revision' => 3,
				),
			)
		);

		$harness['secrets']->fail_delete = true;
		$first_redirect                  = $harness['controller']->handle_admin_post(
			$this->post_request( 'remove', 'cred_1', '' ),
			$this->nonce( 'remove' )
		);
		$first_query                     = $this->query_of( $first_redirect );

		self::assertSame( 'local_profile_release_failed', $first_query['webhook_management_result'] ?? null );
		self::assertSame( 'partial', $first_query['webhook_management_state'] ?? null );
		self::assertSame(
			array(
				'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
				'last_verified_at'        => null,
				'last_verified_secret_id' => null,
				'created_secret_id'       => self::SECRET_ID,
				'created_secret_revision' => 3,
			),
			$harness['state']->find( 'gh', '101' )
		);

		// Once secret storage recovers, a retry Remove deletes the unchanged secret and clears state.
		$harness['secrets']->fail_delete = false;
		$retry_redirect                  = $harness['controller']->handle_admin_post(
			$this->post_request( 'remove', 'cred_1', '' ),
			$this->nonce( 'remove' )
		);
		$retry_query                     = $this->query_of( $retry_redirect );

		self::assertSame( 'removed', $retry_query['webhook_management_result'] ?? null );
		self::assertSame( 'succeeded', $retry_query['webhook_management_state'] ?? null );
		self::assertNull( $harness['state']->find( 'gh', '101' ) );
		self::assertSame( array( array( 'gh', self::SECRET_ID, 3 ) ), $harness['secrets']->deleted_revisions );
	}

	#[DataProvider( 'failure_mapping_cases' )]
	public function test_provider_failure_codes_round_trip_through_signed_redirect_and_render_option_a_copy(
		string $operation,
		string $code,
		string $state,
		string $expected_message
	): void {
		$result   = self::op_result( $state, $code, 'unknown', 'unknown', null );
		$provider = new ControllerTestLifecycleProvider(
			upsert_result: $result,
			check_result: $result,
			delete_result: $result
		);
		$harness  = $this->harness( $provider );

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( $operation, 'cred_1', 'upsert' === $operation ? self::SECRET_ID : '' ),
			$this->nonce( $operation )
		);
		$query    = $this->query_of( $redirect );
		$_GET     = $query;
		$context  = $harness['controller']->panel_context( 'gh', '101' );

		self::assertSame( $code, $context['result'] );
		self::assertSame( $operation, $context['operation'] );
		self::assertSame( $state, $context['state'] );
		self::assertSame(
			$expected_message,
			$harness['display']->notice( (string) $context['result'], 'GitHub', $context['remediation'], $context['operation'], $context['state'] )
		);
	}

	/** @return array<string, array{string, string, string, string}> */
	public static function failure_mapping_cases(): array {
		return array(
			'classic scope on upsert'       => array( 'upsert', 'classic_scope_insufficient', 'failed', 'This classic token needs the admin:repo_hook scope. Nothing was changed.' ),
			'classic scope on remove'       => array( 'remove', 'classic_scope_insufficient', 'failed', 'This classic token needs the admin:repo_hook scope. Nothing was changed.' ),
			'fine-grained denied on remove' => array( 'remove', 'fine_grained_permission_denied', 'failed', 'This fine-grained token needs the Webhooks permission (read and write) on this repository, or remove the webhook by hand on GitHub.' ),
			'identity mismatch on validate' => array( 'validate', 'repository_identity_mismatch', 'failed', 'This credential is for a different repository. Nothing was changed.' ),
			'transport_other pre-mutation'  => array( 'upsert', 'transport_other', 'failed', 'Couldn\'t reach GitHub. Nothing was changed; try again.' ),
			'transport_other post-mutation' => array( 'upsert', 'transport_other', 'ambiguous', 'Couldn\'t reach GitHub; the outcome is unknown. Validate or inspect the webhook on GitHub before retrying.' ),
			'matching hooks ambiguous'      => array( 'upsert', 'matching_hooks_ambiguous', 'failed', 'More than one webhook for this site exists on GitHub. Remove the duplicates there, then try again.' ),
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_file_mods_disabled_refuses_remove_and_secret_creating_upsert_before_remote_calls(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Defines WordPress core DISALLOW_FILE_MODS inside an isolated test process.
		define( 'DISALLOW_FILE_MODS', true );
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness( $provider );

		$remove = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'remove', 'cred_1', '' ),
				$this->nonce( 'remove' )
			)
		);
		self::assertSame( 'forbidden', $remove['webhook_management_result'] ?? null );

		$create_secret = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', WebhookManagementController::CREATE_REPOSITORY_SECRET ),
				$this->nonce( 'upsert' )
			)
		);
		self::assertSame( 'forbidden', $create_secret['webhook_management_result'] ?? null );
		self::assertSame( array(), $provider->calls );

		// Reusing an existing secret on upsert is still permitted when file_mods_disabled is true.
		$reuse = $this->query_of(
			$harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
				$this->nonce( 'upsert' )
			)
		);
		self::assertSame( 'configured_pending_delivery', $reuse['webhook_management_result'] ?? null );
		self::assertSame( array( 'upsert', 'ping' ), $provider->calls );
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

	public function test_delivery_status_verifies_capability_nonce_and_since_without_remote_calls(): void {
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness(
			$provider,
			array(
				'gh:101' => array(
					'schema_version'          => WebhookStateStore::SCHEMA_VERSION,
					'last_verified_at'        => '2026-09-05T12:00:05Z',
					'last_verified_secret_id' => null,
					'created_secret_id'       => null,
					'created_secret_revision' => null,
				),
			)
		);

		$since = '2026-09-05T12:00:00Z';
		$nonce = 'nonce:' . WebhookManagementController::delivery_nonce_action( 'gh', '101', $since );
		self::assertTrue(
			$harness['controller']->delivery_status(
				array(
					'provider_code' => 'gh',
					'repository_id' => '101',
					'since'         => $since,
					'_wpnonce'      => $nonce,
				)
			)
		);
		self::assertNull(
			$harness['controller']->delivery_status(
				array(
					'provider_code' => 'gh',
					'repository_id' => '101',
					'since'         => $since,
					'_wpnonce'      => 'bad-nonce',
				)
			)
		);
		self::assertSame( array(), $provider->calls );
	}

	public function test_remediation_never_enters_redirect_url_and_is_claimed_once_behind_signed_marker_and_capability(): void {
		$provider   = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'ambiguous', 'custom_provider_code', 'unknown', 'unknown', null, 'Check webhook delivery logs on GitHub.' )
		);
		$can_manage = true;
		$harness    = $this->harness(
			$provider,
			can_manage: static function () use ( &$can_manage ): bool {
				return $can_manage;
			}
		);

		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
			$this->nonce( 'upsert' )
		);
		$query    = $this->query_of( $redirect );

		self::assertArrayNotHasKey( 'webhook_management_remediation', $query );
		self::assertStringNotContainsString( 'Check', $redirect );
		self::assertMatchesRegularExpression( '/\A[a-f0-9]{32}\z/', $query['webhook_management_marker'] ?? '' );

		// Spoofed URL remediation is ignored and missing capability cannot claim the held row.
		$_GET       = array_merge( $query, array( 'webhook_management_remediation' => 'Spoofed text.' ) );
		$can_manage = false;
		$refused    = $harness['controller']->panel_context( 'gh', '101' );
		self::assertNull( $refused['result'] );
		self::assertNull( $refused['remediation'] );

		// Authorized read claims the held remediation once and deletes it on read.
		$can_manage = true;
		$first      = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( 'custom_provider_code', $first['result'] );
		self::assertSame( 'Check webhook delivery logs on GitHub.', $first['remediation'] );

		$second = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( 'custom_provider_code', $second['result'] );
		self::assertNull( $second['remediation'] );
	}

	/** @return array<string, array{int}> */
	public static function valid_nonce_ticks(): array {
		return array(
			'current tick'  => array( 1 ),
			'previous tick' => array( 2 ),
		);
	}

	#[DataProvider( 'valid_nonce_ticks' )]
	public function test_default_nonce_check_accepts_both_valid_ticks_and_rejects_an_invalid_nonce( int $tick ): void {
		$GLOBALS['ran_booster_repository_webhook_management_nonce_tick'] = $tick;
		$provider = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'ambiguous', 'custom_provider_code', 'unknown', 'unknown', null, 'Check webhook delivery logs on GitHub.' )
		);
		$harness  = $this->harness( $provider, native_nonce: true );
		$native   = static fn ( string $action ): string => 'nonce-for-' . hash( 'sha256', $action );

		// Mutation.
		$harness['controller']->handle_admin_post( $this->post_request( 'upsert', 'cred_1', self::SECRET_ID ), 'forged' );
		self::assertCount( 0, $provider->calls );
		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
			$native( 'ran_booster_repository_webhook_upsert_gh_101' )
		);
		self::assertSame( 'upsert', $provider->calls[0] ?? null );

		// Signed result and remediation verification.
		$query = $this->query_of( $redirect );
		$_GET  = array_merge( $query, array( '_ran_booster_webhook_result_nonce' => 'forged' ) );
		self::assertNull( $harness['controller']->panel_context( 'gh', '101' )['result'] );
		$_GET    = $query;
		$context = $harness['controller']->panel_context( 'gh', '101' );
		self::assertSame( 'custom_provider_code', $context['result'] );
		self::assertSame( 'Check webhook delivery logs on GitHub.', $context['remediation'] );

		// Delivery polling.
		$since = '2026-09-05T12:00:00Z';
		$poll  = array(
			'provider_code' => 'gh',
			'repository_id' => '101',
			'since'         => $since,
			'_wpnonce'      => 'forged',
		);
		self::assertNull( $harness['controller']->delivery_status( $poll ) );
		$poll['_wpnonce'] = $native( WebhookManagementController::delivery_nonce_action( 'gh', '101', $since ) );
		self::assertIsBool( $harness['controller']->delivery_status( $poll ) );
	}

	public function test_validate_failures_bypass_single_paragraph_interaction_responder_while_upsert_failures_stay_inline(): void {
		$responses = array();
		$facade    = new class( $responses ) implements \RAN\Admin\Interaction\AdminInteractionFacade {
			/** @param list<\RAN\Admin\Interaction\AdminInteractionOutcome> $responses */
			public function __construct( public array &$responses ) {
			}

			public function render_form_attributes( \RAN\Admin\Interaction\AdminInteractionRequest $request ): void {
				unset( $request );
			}

			public function is_enhanced_request( \RAN\Admin\Interaction\AdminInteractionRequest $request ): bool {
				unset( $request );

				return true;
			}

			public function respond( \RAN\Admin\Interaction\AdminInteractionOutcome $outcome ): never {
				$this->responses[] = $outcome;
				throw new \RuntimeException( 'responded' );
			}
		};

		// Failed Validate check redirects so panel.php renders Settings and Ping as two labelled lines.
		$validate_provider = new ControllerTestLifecycleProvider(
			check_result: self::op_result( 'failed', 'permission_denied', 'unknown', 'unknown', null )
		);
		$validate_harness  = $this->harness( $validate_provider );
		$validate_harness['controller']->use_admin_interaction_facade( $facade );
		$redirect = $validate_harness['controller']->handle_admin_post(
			$this->post_request( 'validate', 'cred_1', '' ),
			$this->nonce( 'validate' )
		);
		$query    = $this->query_of( $redirect );
		self::assertSame( array(), $responses );
		self::assertSame( 'validate', $query['webhook_management_operation'] ?? null );
		self::assertSame( 'permission_denied', $query['webhook_management_result'] ?? null );
		self::assertSame( 'skipped', $query['webhook_management_ping'] ?? null );

		// Failed inline-safe Upsert still uses the AdminInteractionFacade responder.
		$upsert_provider = new ControllerTestLifecycleProvider(
			upsert_result: self::op_result( 'failed', 'classic_scope_insufficient', 'unknown', 'unknown', null )
		);
		$upsert_harness  = $this->harness( $upsert_provider );
		$upsert_harness['controller']->use_admin_interaction_facade( $facade );
		try {
			$upsert_harness['controller']->handle_admin_post(
				$this->post_request( 'upsert', 'cred_1', self::SECRET_ID ),
				$this->nonce( 'upsert' )
			);
			self::fail( 'Expected inline-safe upsert failure to respond via AdminInteractionFacade.' );
		} catch ( \RuntimeException $responded ) {
			self::assertSame( 'responded', $responded->getMessage() );
		}
		self::assertCount( 1, $responses );
	}

	public function test_an_inline_response_announces_the_stored_outcome_before_it_ends_the_request(): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$events                                  = new \ArrayObject();
		$facade                                  = new class( $events ) implements \RAN\Admin\Interaction\AdminInteractionFacade {
			/** @param \ArrayObject<int, string> $events */
			public function __construct( private \ArrayObject $events ) {
			}

			public function render_form_attributes( \RAN\Admin\Interaction\AdminInteractionRequest $request ): void {
				unset( $request );
			}

			public function is_enhanced_request( \RAN\Admin\Interaction\AdminInteractionRequest $request ): bool {
				unset( $request );

				return true;
			}

			public function respond( \RAN\Admin\Interaction\AdminInteractionOutcome $outcome ): never {
				unset( $outcome );
				// The real responder exits, so nothing held past this point ever runs.
				$this->events->append( 'response' );
				throw new \LogicException( 'exited' );
			}
		};
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $events ): void {
			$events->append( $record['operation'] . ' ' . $record['status'] . ' ' . $record['reason'] );
		};
		$harness = $this->harness(
			new ControllerTestLifecycleProvider( upsert_result: self::op_result( 'failed', 'classic_scope_insufficient', 'unknown', 'unknown', null ) ),
			activity: new \RAN\Activity\ActivityStore( new \RAN\Tests\Activity\InMemoryActivityConnection() )
		);
		$harness['controller']->use_admin_interaction_facade( $facade );
		try {
			// The admin-post entry point holds the action for the whole operation, as the controls do.
			\RAN\Activity\ActivityStore::announce_after(
				fn (): string => $harness['controller']->handle_admin_post( $this->post_request( 'upsert', 'cred_1', self::SECRET_ID ), $this->nonce( 'upsert' ) )
			);
			self::fail( 'The inline-safe failure must end the request through the responder.' );
		} catch ( \LogicException $exited ) {
			self::assertSame( 'exited', $exited->getMessage() );
		} finally {
			unset( $GLOBALS['ran_booster_activity_listeners'], $GLOBALS['ran_booster_activity_options'] );
		}

		self::assertSame( array( 'webhook.upsert failed webhook.operation_failed', 'response' ), $events->getArrayCopy() );
	}

	public static function op_result(
		string $state,
		string $code,
		string $delivery = 'unknown',
		string $config = 'unknown',
		?string $hook_id = '77',
		string $remediation = ''
	): RepositoryWebhookOperationResult {
		return new RepositoryWebhookOperationResult(
			$state,
			$code,
			'2026-09-05T12:00:00Z',
			$hook_id,
			array(
				'endpoint'     => $config,
				'events'       => $config,
				'content_type' => $config,
				'active'       => $config,
			),
			$delivery,
			$remediation
		);
	}

	/**
	 * @param array<string, array<string, mixed>> $state_rows
	 * @param (callable(): string)|null           $clock
	 * @param (callable(): bool)|null             $can_manage
	 * @return array{
	 *   controller: WebhookManagementController,
	 *   display: WebhookDisplayModel,
	 *   state: WebhookStateStore,
	 *   secrets: ControllerTestSecretsFile
	 * }
	 */
	private function harness( ControllerTestLifecycleProvider $provider, array $state_rows = array(), ?callable $clock = null, ?callable $can_manage = null, ?\RAN\Activity\ActivityStore $activity = null, string $repository_id = '101', bool $native_nonce = false, PackageSource $source = PackageSource::BRANCH ): array {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( 'owner/one.php' );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repo', $repository_id, 'main', true, 'cred_1' ) );
		$package->method( 'get_provider_repository_id' )->willReturn( $repository_id );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( 'cred_1' );

		$plugin_repo = $this->createMock( PluginRepository::class );
		$plugin_repo->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$theme_repo = $this->createMock( ThemeRepository::class );
		$theme_repo->method( 'all_deployment_themes' )->willReturn( array() );
		$database = $this->createMock( Database::class );
		$secrets  = new ControllerTestSecretsFile( self::SECRET_ID, $repository_id );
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
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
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
			$clock
		);
		/** @var array<string, string> $held_remediation */
		$held_remediation = array();
		$controller       = new WebhookManagementController(
			$coordinator,
			$display,
			$registry,
			new ManagedPackageWebhookAuthorityResolver( $plugin_repo, $theme_repo ),
			$can_manage ?? static fn (): bool => true,
			$native_nonce ? null : static fn ( string $nonce, string $action ): bool => hash_equals( 'nonce:' . $action, $nonce ),
			$native_nonce ? static fn ( string $action ): string => 'nonce-for-' . hash( 'sha256', $action ) : static fn ( string $action ): string => 'nonce:' . $action,
			static function ( string $action, string $payload ) use ( &$held_remediation ): void {
				$held_remediation = array( $action => $payload );
			},
			static function ( string $action ) use ( &$held_remediation ): ?string {
				if ( ! array_key_exists( $action, $held_remediation ) ) {
					return null;
				}
				$value = $held_remediation[ $action ];
				unset( $held_remediation[ $action ] );

				return $value;
			}
		);

		return array(
			'controller' => $controller,
			'display'    => $display,
			'state'      => $state,
			'secrets'    => $secrets,
		);
	}

	public function test_unconfirmed_remove_refuses_execution_and_redirects_to_signed_confirm_step(): void {
		$provider = new ControllerTestLifecycleProvider();
		$harness  = $this->harness( $provider );
		// Even with the AdminInteractionFacade registered (as in production), a plain no-JS POST redirects to confirm.
		$harness['controller']->use_admin_interaction_facade(
			new class() implements \RAN\Admin\Interaction\AdminInteractionFacade {
				public function render_form_attributes( \RAN\Admin\Interaction\AdminInteractionRequest $request ): void {
					unset( $request );
				}

				public function is_enhanced_request( \RAN\Admin\Interaction\AdminInteractionRequest $request ): bool {
					unset( $request );

					return false;
				}

				public function respond( \RAN\Admin\Interaction\AdminInteractionOutcome $outcome ): never {
					unset( $outcome );
					throw new \RuntimeException( 'Non-enhanced unconfirmed remove must redirect instead of responding inline.' );
				}
			}
		);
		$redirect = $harness['controller']->handle_admin_post(
			$this->post_request( 'remove', 'cred_1', '', false ),
			$this->nonce( 'remove' )
		);

		self::assertSame( array(), $provider->calls, 'Unconfirmed remove must never invoke provider delete.' );
		$query = $this->query_of( $redirect );
		self::assertSame( 'ran-booster', $query['page'] ?? null );
		self::assertSame( 'gh', $query['tab'] ?? null );
		self::assertSame( 'repositories', $query['panel'] ?? null );
		self::assertSame( '101', $query['repository'] ?? null );
		self::assertArrayNotHasKey( 'repository_view', $query );
		self::assertSame( 'remove-webhook', $query['ran_booster_confirm'] ?? null );
		self::assertSame( 'cred_1', $query['confirm_credential'] ?? null );
		self::assertNotEmpty( $query['_ran_booster_confirm_nonce'] ?? '' );

		$previous_get = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test saves and restores $_GET around signed confirm verification.
		$_GET         = $query;
		try {
			$context = $harness['controller']->confirm_remove_context( 'gh', '101' );
			self::assertNotNull( $context );
			self::assertSame( 'gh', $context['provider_code'] );
			self::assertSame( '101', $context['repository_id'] );
			self::assertSame( 'cred_1', $context['credential_id'] );
			self::assertStringContainsString( 'page=ran-booster&tab=gh&panel=repositories&repository=101', $context['return_url'] );

			$_GET['_ran_booster_confirm_nonce'] = 'tampered';
			self::assertNull( $harness['controller']->confirm_remove_context( 'gh', '101' ) );
		} finally {
			$_GET = $previous_get;
		}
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
				use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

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
					return WebhookManagementControllerTest::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' );
				}
				public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
					unset( $repository_id, $repository, $callback_url, $credential_profile_id );
					if ( property_exists( $this->database, 'rows' ) && is_array( $this->database->rows ) ) {
						$this->database->rows[ $this->lock_option ] = $this->new_owner;
					}
					return WebhookManagementControllerTest::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' );
				}
				public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
					unset( $repository_id, $repository, $callback_url, $credential_profile_id );
					return WebhookManagementControllerTest::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' );
				}
				public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
					unset( $repository_id, $repository, $callback_url, $credential_profile_id );
					return WebhookManagementControllerTest::op_result( 'succeeded', 'removed', 'absent', 'unknown', null );
				}
				public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
					unset( $request );
					return WebhookEnvelope::probe( '101' );
				}
				public function get_webhook_policy(): ProviderWebhookPolicy {
					return new \RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
				}
				public function diagnose_webhook_readiness(): \RAN\RepositoryProvider\ProviderDiagnosticResult {
					return new \RAN\RepositoryProvider\ProviderDiagnosticResult( \RAN\RepositoryProvider\ProviderDiagnosticResult::WARNING, 'test.webhook.delivery_unverified', 'Unverified.', 'Test.' );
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

	/** @param callable(): string $clock */
	private function coordinator_with_default_lease( RepositoryProvider $provider, callable $clock ): WebhookOperationCoordinator {
		$package = $this->createMock( \RAN\Package::class );
		$package->method( 'get_identifier' )->willReturn( 'owner/repo.php' );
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
			null,
			null,
			null,
			$clock
		);
	}

	/** @return array<string, string> */
	private function post_request( string $operation, string $credential_id, string $profile_id, bool $confirmed = true ): array {
		return array(
			'repository_webhook_management_operation' => $operation,
			'provider_code'                           => 'gh',
			'repository_id'                           => '101',
			'booster_credential_id'                   => $credential_id,
			'webhook_profile_id'                      => $profile_id,
			'return_url'                              => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&panel=repositories&repository=101',
			'ran_booster_confirmed'                   => $confirmed ? '1' : '0',
		);
	}

	private function nonce( string $operation ): string {
		return 'nonce:ran_booster_repository_webhook_' . $operation . '_gh_101';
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

		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		try {
			$activity_conn = new \RAN\Tests\Activity\InMemoryActivityConnection();
			$activity      = new \RAN\Activity\ActivityStore( $activity_conn );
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

			self::assertSame( 'operation_failed', $query['webhook_management_result'] ?? null );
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
		PackageSource $source = PackageSource::BRANCH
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
			null,
			static fn (): bool => true,
			static fn (): bool => true,
			static fn (): string => '2026-09-14T00:00:00Z',
			$provisioner
		);
		$controller  = new WebhookManagementController(
			$coordinator,
			$display,
			$registry,
			new ManagedPackageWebhookAuthorityResolver( $plugin_repo, $theme_repo ),
			static fn (): bool => true,
			static fn ( string $nonce, string $action ): bool => hash_equals( 'nonce:' . $action, $nonce ),
			static fn ( string $action ): string => 'nonce:' . $action
		);

		return array(
			'controller'  => $controller,
			'coordinator' => $coordinator,
			'readiness'   => $readiness,
			'state'       => $state,
		);
	}

	/**
	 * @param (callable(string): bool)|null $acquire_lock
	 * @param (callable(string): bool)|null $release_lock
	 */
	private function coordinator_with_custom_locks(
		ControllerTestLifecycleProvider $provider,
		?callable $acquire_lock = null,
		?callable $release_lock = null,
		?\RAN\Activity\ActivityStore $activity = null
	): WebhookOperationCoordinator {
		$package = $this->createMock( Package::class );
		$package->method( 'get_identifier' )->willReturn( 'owner/one.php' );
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
		$database  = $this->createMock( Database::class );
		$secrets   = new ControllerTestSecretsFile( self::SECRET_ID, '101' );
		$registry  = new ProviderRegistry( array( $provider ) );
		$storage   = array(
			'exists' => false,
			'value'  => array(),
		);
		$state     = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement, bool $was_present ) use ( &$storage ): bool {
				unset( $option, $expected, $was_present );
				$storage['exists'] = true;
				$storage['value']  = $replacement;

				return true;
			},
			static fn (): array => $storage
		);
		$readiness = new WebhookReadiness(
			$plugin_repo,
			$theme_repo,
			$secrets,
			$database,
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);

		return new WebhookOperationCoordinator(
			$readiness,
			$state,
			$secrets,
			$registry,
			$activity,
			$acquire_lock ?? static fn (): bool => true,
			$release_lock ?? static fn (): bool => true,
			static fn (): string => '2026-09-14T00:00:00Z'
		);
	}

	/** @return array<string, string> */
	private function query_of( string $url ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Inspecting redirect query parameters in unit test.
		$query = parse_url( $url, PHP_URL_QUERY );
		parse_str( is_string( $query ) ? $query : '', $parsed );
		$result = array();
		foreach ( $parsed as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) ) {
				$result[ $key ] = $value;
			}
		}

		return $result;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Private test double beside WebhookManagementControllerTest.
final class ControllerTestLifecycleProvider implements RepositoryProvider, RepositoryWebhookLifecycle, WebhookNormalizer {
	use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

	/** @var list<string> */
	public array $calls = array();

	/** @var list<array{operation:string,credential_id:?string}> */
	public array $call_credentials = array();

	/** @var array{credential_id:?string,signing_secret:string}|null */
	public ?array $last_upsert = null;

	/** @var list<RepositoryWebhookOperationResult> */
	private array $upsert_results;

	/**
	 * @param list<RepositoryWebhookOperationResult> $upsert_results
	 */
	public function __construct(
		private readonly ?RepositoryWebhookOperationResult $upsert_result = null,
		private readonly ?RepositoryWebhookOperationResult $check_result = null,
		private readonly ?RepositoryWebhookOperationResult $ping_result = null,
		private readonly ?RepositoryWebhookOperationResult $delete_result = null,
		private readonly ?\Throwable $upsert_throw = null,
		private readonly ?\Throwable $check_throw = null,
		private readonly ?\Throwable $ping_throw = null,
		private readonly ?\Throwable $delete_throw = null,
		array $upsert_results = array(),
		private readonly ?ProviderWebhookPolicy $webhook_policy = null
	) {
		$this->upsert_results = $upsert_results;
	}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
	}

	public function upsert( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id, #[\SensitiveParameter] string $signing_secret ): RepositoryWebhookOperationResult {
		unset( $repository_id, $repository, $callback_url );
		$this->calls[]            = 'upsert';
		$this->call_credentials[] = array(
			'operation'     => 'upsert',
			'credential_id' => $credential_profile_id,
		);
		$this->last_upsert        = array(
			'credential_id'  => $credential_profile_id,
			'signing_secret' => $signing_secret,
		);
		if ( null !== $this->upsert_throw ) {
			throw $this->upsert_throw;
		}
		if ( array() !== $this->upsert_results ) {
			return array_shift( $this->upsert_results );
		}

		return $this->upsert_result ?? WebhookManagementControllerTest::op_result( 'succeeded', 'configured_pending_delivery', 'configured_pending_delivery', 'matched' );
	}

	public function check( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		unset( $repository_id, $repository, $callback_url );
		$this->calls[]            = 'check';
		$this->call_credentials[] = array(
			'operation'     => 'check',
			'credential_id' => $credential_profile_id,
		);
		if ( null !== $this->check_throw ) {
			throw $this->check_throw;
		}

		return $this->check_result ?? WebhookManagementControllerTest::op_result( 'succeeded', 'configuration_confirmed', 'unverified', 'matched' );
	}

	public function ping( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		unset( $repository_id, $repository, $callback_url );
		$this->calls[]            = 'ping';
		$this->call_credentials[] = array(
			'operation'     => 'ping',
			'credential_id' => $credential_profile_id,
		);
		if ( null !== $this->ping_throw ) {
			throw $this->ping_throw;
		}

		return $this->ping_result ?? WebhookManagementControllerTest::op_result( 'succeeded', 'ping_requested', 'unverified', 'unknown' );
	}

	public function delete( string $repository_id, string $repository, string $callback_url, ?string $credential_profile_id ): RepositoryWebhookOperationResult {
		unset( $repository_id, $repository, $callback_url );
		$this->calls[]            = 'delete';
		$this->call_credentials[] = array(
			'operation'     => 'delete',
			'credential_id' => $credential_profile_id,
		);
		if ( null !== $this->delete_throw ) {
			throw $this->delete_throw;
		}

		return $this->delete_result ?? WebhookManagementControllerTest::op_result( 'succeeded', 'removed', 'absent', 'unknown', null );
	}

	public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
		unset( $request );

		return WebhookEnvelope::probe( '101' );
	}

	public function get_webhook_policy(): ProviderWebhookPolicy {
		return $this->webhook_policy ?? new \RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
	}

	public function diagnose_webhook_readiness(): \RAN\RepositoryProvider\ProviderDiagnosticResult {
		return new \RAN\RepositoryProvider\ProviderDiagnosticResult(
			\RAN\RepositoryProvider\ProviderDiagnosticResult::WARNING,
			'test.webhook.delivery_unverified',
			'Test webhook delivery is not verified.',
			'Use a provider test delivery.'
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Private test double beside WebhookManagementControllerTest.
final class ControllerTestSecretsFile extends SecretsFile {
	/** @var list<array{string, string, int}> */
	public array $deleted_revisions = array();
	public bool $fail_delete        = false;

	public function __construct( private readonly string $secret_id, private readonly string $repository_id ) {
		parent::__construct( '/unused/controller-secrets.php', array() );
	}

	public function assert_managed_storage_ready(): void {
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed credential profiles.
	public function credential_profiles( ProviderCode|string $provider ): array {
		return array(
			'cred_1' => array(
				'id'            => 'cred_1',
				'provider'      => 'gh',
				'label'         => 'Primary token',
				'kind'          => 'fine_grained',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
				'self_destruct' => false,
				'destroy_on'    => null,
			),
		);
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed webhook profiles.
	public function webhook_profiles( ProviderCode|string $provider ): array {
		return array(
			$this->secret_id => array(
				'label'        => 'Repository secret',
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => $this->repository_id,
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
			),
		);
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- Test double returns fixed webhook secret material.
	public function webhook_materials( ProviderCode|string $provider, bool $intake = false ): array {
		unset( $provider, $intake );
		return array(
			$this->secret_id => array(
				'label'        => 'Repository secret',
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => $this->repository_id,
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
				'revision'     => 3,
				'origin'       => 'assisted',
				'secret'       => 'signed-secret-value-0123456789abcdef',
			),
		);
	}

	public function delete_webhook_if_revision( ProviderCode|string $provider, string $profile_id, int $expected_revision ): bool {
		if ( $this->fail_delete ) {
			throw new \RuntimeException( 'Secrets file is not writable.' );
		}
		$code                      = $provider instanceof ProviderCode ? $provider->value : $provider;
		$this->deleted_revisions[] = array( $code, $profile_id, $expected_revision );

		return true;
	}
}
