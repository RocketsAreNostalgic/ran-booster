<?php
/**
 * Dispatcher and controller tests for provider credential and webhook profile interactions.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once __DIR__ . '/Interaction/AdminInteractionWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use PHPUnit\Framework\Attributes\{After, Before, DataProvider, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\{Booster, Dashboard, Dispatcher, ManagedRepository, Package, PackageRepositoryRequestResolver, PackageSource};
use RAN\Activity\ActivityStore;
use RAN\Admin\{AdminTabRegistry, CredentialProfileService, CredentialRequestException, ManagedPackageWebhookAuthorityResolver, PackageAdminController, PackageStatusProjection, ProviderProfileAdminController, ProviderSettingsPresenter};
use RAN\Admin\Interaction\{CoreAdminInteractionFacade, SignedAdminInteractionFlow};
use RAN\Admin\WebhookManagement\WebhookReadiness;
use RAN\Deployment\{DeploymentPolicy, RepositoryBranchCheckEvidenceStore};
use RAN\RepositoryProvider\{CredentialExpiryReport, CredentialValidationResult, CredentialValidator, InvalidCredentialInput, ProviderCode, ProviderCredentialPolicySupplier, ProviderFailure, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog, ProviderWebhookPolicy, RepositoryProvider, WebhookNormalizer};
use RAN\RepositoryProvider\Admin\{CredentialFieldMetadata, CredentialKindMetadata, ProviderAdminMetadata, ProviderSetupMetadata, WebhookScopeMetadata};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult, SecretsStorageUnavailable};
use RAN\Storage\{CredentialUsageReader, Database, PluginRepository, ThemeRepository};
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\Secrets\{InMemorySiteKeyStore, SecretsFileTestFactory};
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, CapturesBoosterLog, CredentialUsageDatabase, HtmxResponseCapture, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore, TempDirectoryTrait};
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RAN\Webhook\WebhookStateStore;
use RAN\WordPress\WordPressUpdaterLock;

/**
 * Verifies security gates, lock ownership, pre-save validation, CAS races, and redaction for provider profile mutations.
 */
final class CredentialProfileInteractionDispatcherTest extends TestCase {

	use AssertsExceptions;
	use AssertsMarkupStrings;
	use CapturesBoosterLog;
	use TempDirectoryTrait;

	/** @var array<string, string> */
	private const array STORAGE_MUTATION_METHODS = array(
		'save-access-profile'    => 'save_credential',
		'delete-access-profile'  => 'delete_credential',
		'save-webhook-profile'   => 'save_webhook',
		'delete-webhook-profile' => 'delete_webhook',
	);

	private const string BINARY_CREDENTIAL_SQL = 'UPDATE %i SET credential_id = %s, source_revision = source_revision + 1 WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)';

	private ?string $path         = null;
	private ?SecretsFile $secrets = null;
	private ProviderSecretPolicyCatalog $policies;
	private ProviderRegistry $providers;
	private WordPressUpdaterLock $updater_lock;
	private ?InMemoryPublicRepositoryLookupProfileStore $lookup = null;
	private ?InMemoryCredentialExpiryObservationStore $expiry   = null;
	private ?RepositoryBranchCheckEvidenceStore $evidence       = null;
	private ?ActivityStore $activity                            = null;
	private ?CredentialUsageDatabase $usage_db                  = null;
	private ?SecretsStorageProvisioner $provisioner             = null;
	private ?WebhookStateStore $webhook_state                   = null;
	private mixed $previous_database                            = null;
	private bool $had_database                                  = false;
	private bool $replaced_database                             = false;
	private ?Dashboard $last_dashboard                          = null;
	private ?string $last_url                                   = null;
	private mixed $last_held_row                                = null;
	/** @var list<string> */
	private array $temp_sidecars = array();

	#[Before]
	protected function set_up(): void {
		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$this->path                = null;
		$this->secrets             = null;
		$this->last_dashboard      = null;
		$this->last_url            = null;
		$this->last_held_row       = null;
		$this->replaced_database   = false;
		$this->reset_overrides();
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_checks']      = array();
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = true;
		$this->policies                                = new ProviderSecretPolicyCatalog();
		$this->providers                               = new ProviderRegistry( array( $this->provider() ), $this->policies );
		$this->updater_lock                            = $this->allowing_updater_lock();
	}

	#[After]
	protected function tear_down(): void {
		$this->stop_log_capture();
		WordPressUpdaterLock::take_refusal();
		ProviderProfileAdminController::take_field_errors( 'fixture' );
		ProviderProfileAdminController::take_pending_confirm( 'fixture' );
		ProviderProfileAdminController::take_webhook_failure( 'fixture' );
		$this->restore_wpdb();
		$_GET  = array();
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'], $GLOBALS['ran_booster_interaction_test_actions'], $GLOBALS['ran_booster_interaction_test_nonce_tick'], $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_test_nonce_checks'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_nonce_valid'], $GLOBALS['ran_booster_repository_admin_translations'], $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
		array_map( InMemorySiteKeyStore::reset( ... ), $this->temp_sidecars );
		$this->temp_sidecars = array();
	}

	// Security & fail-closed gates.

	/** @return array<string, array{string, string}> */
	public static function unauthorized_actions(): array {
		$cred = 'You do not have sufficient permissions to manage Booster credentials.';
		return array(
			'save access'        => array( 'save-access-profile', $cred ),
			'swap access'        => array( 'swap-access-profile', $cred ),
			'delete access'      => array( 'delete-access-profile', $cred ),
			'save webhook'       => array( 'save-webhook-profile', $cred ),
			'delete webhook'     => array( 'delete-webhook-profile', $cred ),
			'validate access'    => array( 'validate-access-profile', $cred ),
			'save public lookup' => array( 'save-public-lookup-profile', 'You do not have sufficient permissions to manage Booster Git provider settings.' ),
		);
	}

	#[DataProvider( 'unauthorized_actions' )]
	public function test_every_profile_action_enforces_method_capability_and_exact_nonce_before_reading_secrets( string $action, string $denial ): void {
		$payload = array(
			'action'     => $action,
			'provider'   => 'fixture',
			'id'         => 'credential_existing',
			'label'      => 'Updated label',
			'confirmed'  => '1',
			'secret'     => 'secret-canary-must-not-be-read',
			'profile_id' => 'credential_existing',
		);
		$run     = function (): void {
			$secrets    = $this->secret_blocking_mock();
			$dispatcher = $this->dispatcher( $this->dashboard( $secrets ), $secrets, new CoreAdminInteractionFacade() );
			HtmxResponseCapture::capture( static fn () => $dispatcher->dispatch_post_requests() );
		};

		// 1. Non-POST fails closed on both dispatcher and direct controller before capability/nonce/secret checks.
		$secrets                   = $this->secret_blocking_mock();
		$dashboard                 = $this->dashboard( $secrets );
		$this->lookup              = $this->lookup_store( 'credential_existing' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST['ran_booster']      = $payload;
		$this->dispatcher( $dashboard, $secrets, new CoreAdminInteractionFacade() )->dispatch_post_requests();
		self::assertSame( array( array(), null, array( 'fixture' => 'credential_existing' ) ), array( $dashboard->messages, $this->last_url, $this->lookup->profiles ) );

		$controller = $this->controller( $dashboard, $secrets );
		foreach ( array( 'GET', null ) as $method ) {
			if ( null === $method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $method;
			}
			self::assert_throws( \RuntimeException::class, fn () => $this->invoke_controller_action( $controller, $action, $payload ), 'Direct non-POST must fail closed.', 'Invalid request method.' );
		}
		self::assertSame( array( array(), array() ), array( $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_test_nonce_checks'] ) );

		// 2. Missing manage_options or activate_plugins terminates before nonce check or secret read.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		foreach ( array( 'manage_options', 'activate_plugins' ) as $missing ) {
			$GLOBALS['ran_booster_test_capabilities']      = array( $missing => false );
			$GLOBALS['ran_booster_test_capability_checks'] = array();
			self::assert_throws( \RuntimeException::class, $run, 'Unauthorized action must terminate.', $denial );
			self::assertSame( 'manage_options' === $missing ? array( 'manage_options' ) : array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		}

		// 3. Invalid nonce stops at the action's exact nonce name before reading secrets.
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = false;
		self::assert_throws( \RuntimeException::class, $run, 'Invalid nonce must terminate.', 'Invalid nonce.' );
		$expected_nonce = 'save-public-lookup-profile' === $action
			? ProviderProfileAdminController::public_lookup_nonce_action( 'fixture' )
			: ProviderProfileAdminController::nonce_action( $action, 'fixture', 'credential_existing' );
		self::assertSame( array( array( 'manage_options', 'activate_plugins' ), array( $expected_nonce ) ), array( $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_test_nonce_checks'] ) );
	}

	#[TestWith( array( 'save-access-profile', 'ran-booster-access-profile-error' ), 'save access' )]
	#[TestWith( array( 'save-public-lookup-profile', 'ran-booster-public-lookup-profile-error' ), 'save public lookup' )]
	#[TestWith( array( 'validate-access-profile', 'ran-booster-credential-validation-error-credential_existing' ), 'validate access' )]
	public function test_htmx_expired_nonce_names_expired_session_while_capability_failure_keeps_permission_denial( string $action, string $expected_region ): void {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'credential_profiles' );
		$secrets->expects( self::never() )->method( 'save_credential' );
		$payload                    = array(
			'action'   => $action,
			'provider' => 'fixture',
			'id'       => 'credential_existing',
		);
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = 'expired-nonce';
		$_POST['ran_booster']       = $payload;
		$controller                 = $this->htmx_terminating_controller( $this->dashboard( $secrets ), $secrets );
		$invoke                     = fn () => $this->invoke_controller_action( $controller, $action, $payload, true );
		$body                       = '';
		$capture                    = HtmxResponseCapture::observe(
			function () use ( $invoke, &$body ): void {
				ob_start();
				try {
					self::assert_throws( \RuntimeException::class, $invoke, 'Expired HTMX nonce must terminate.', 'HTMX_EXPIRED_TERMINATED' );
				} finally {
					$body = (string) ob_get_clean();
				}
			}
		);

		self::assertSame( array( 422, array() ), array( $capture->status, $GLOBALS['ran_booster_test_nonce_checks'] ) );
		self::assert_contains_all( $body, array( 'id="' . $expected_region . '"', 'Your session expired. Reload the page and try again.' ) );
		if ( 'validate-access-profile' !== $action ) {
			self::assertSame( array( '#' . $expected_region, 'unset', 'outerHTML' ), array( $capture->header( 'HX-Retarget' ), $capture->header( 'HX-Reselect' ), $capture->header( 'HX-Reswap' ) ) );
		}
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		$denied                                   = self::assert_throws( \RuntimeException::class, $invoke, 'Capability failure must terminate before nonce check.' );
		self::assertStringNotContainsString( 'Your session expired', $denied->getMessage() );
		self::assertStringContainsString( 'do not have sufficient permissions', $denied->getMessage() );
	}

	#[TestWith( array( 'save-access-profile' ) )]
	#[TestWith( array( 'delete-access-profile' ) )]
	#[TestWith( array( 'save-webhook-profile' ) )]
	#[TestWith( array( 'delete-webhook-profile' ) )]
	public function test_every_material_change_is_refused_when_the_site_disallows_file_changes( string $action ): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$secrets      = $this->secrets();
		$before_bytes = $this->sidecar_bytes();
		$before       = array( $secrets->credential_profiles( 'fixture' ), $secrets->webhook_profiles( 'fixture' ) );
		$expected     = 'This site does not allow file changes, so Booster cannot change saved credentials.';

		if ( 'save-access-profile' === $action ) {
			self::assertSame( $expected, $this->dispatch_native_failure( self::req( $action ) ) );
		} else {
			$response = $this->dispatch_profile( self::req( $action ) );
			self::assertSame( array( 'validation_failure', $expected ), array( $response['kind'], $response['message'] ) );
		}
		self::assertSame( array( $before_bytes, $before ), array( $this->sidecar_bytes(), array( $secrets->credential_profiles( 'fixture' ), $secrets->webhook_profiles( 'fixture' ) ) ) );
	}

	public function test_edit_credential_rejects_deleted_cross_provider_or_constant_targets_with_or_without_secret(): void {
		$secrets = $this->secrets();
		$this->seed_credential( 'credential_deleted', 'Deleted credential', 'old', 'fixture-deleted-access-secret' );
		self::assertTrue( $secrets->delete_credential( 'fixture', 'credential_deleted' ) );
		$secrets->save_credential(
			'gh',
			'credential_other_provider',
			array(
				'label'         => 'GitHub key',
				'kind'          => 'classic',
				'configuration' => array( 'owner' => '' ),
			),
			'ghp_' . str_repeat( 'b', 36 )
		);

		foreach ( array( 'credential_deleted', 'credential_other_provider', SecretsFile::CONSTANT_PROFILE ) as $refused_id ) {
			foreach ( array( 'new-replacement-secret-value', '' ) as $candidate_secret ) {
				self::assertSame(
					'That repository credential is no longer available to edit. Reload the page and choose a saved credential.',
					$this->dispatch_native_failure( self::edit_access( id: $refused_id, label: 'Attempted hijack', tenant: 'old', secret: $candidate_secret ) )
				);
				self::assertArrayNotHasKey( $refused_id, $secrets->credential_profiles( 'fixture' ) );
			}
		}
	}

	public function test_a_lock_owner_renders_only_from_an_intact_marker_while_that_token_holds_the_lock(): void {
		$this->replace_wpdb( new AttemptRepositoryDatabase() );
		WordPressUpdaterLock::take_refusal();
		$token              = ( new WordPressUpdaterLock() )->acquire();
		$this->updater_lock = new WordPressUpdaterLock();
		$this->dispatch_profile( self::del_access() );
		$url      = (string) $this->last_url;
		$other    = time() . '.' . str_repeat( '7', 27 );
		$lock_arg = 'ran_booster_interaction_lock=' . rawurlencode( $token );
		self::assertNotSame( $token, $other );
		self::assertNull( WordPressUpdaterLock::take_refusal() );

		// Intact marker renders release form with exact nonce/token; tampered markers invalidate the whole outcome.
		$GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] = $this->last_held_row;
		self::assert_contains_all( $this->land_on( $url ), array( 'We could not complete that request. Please try again.', 'id="ran-booster-updater-lock-owner"', 'name="_wpnonce" value="ran-booster-release-updater-lock|' . $token . '"', 'name="ran_booster[action]" value="release-updater-lock"', 'name="ran_booster[lock_token]" value="' . $token . '"', 'name="ran_booster[confirm_stopped]" value="1" required' ) );
		foreach ( array(
			'another token'   => str_replace( $lock_arg, 'ran_booster_interaction_lock=' . rawurlencode( $other ), $url ),
			'malformed token' => str_replace( $lock_arg, 'ran_booster_interaction_lock=1.2', $url ),
			'padded token'    => str_replace( $lock_arg, 'ran_booster_interaction_lock=' . rawurlencode( ' ' . $token . ' ' ), $url ),
			'removed token'   => str_replace( '&' . $lock_arg, '', $url ),
			'array token'     => str_replace( $lock_arg, 'ran_booster_interaction_lock%5B%5D=1.2', $url ),
			'oversized token' => str_replace( $lock_arg, 'ran_booster_interaction_lock=' . str_repeat( '1', 2049 ), $url ),
		) as $label => $tampered ) {
			self::assertNotSame( $url, $tampered, $label );
			self::assertSame( '', $this->land_on( $tampered ), $label . ' must invalidate the whole signed outcome.' );
		}

		// Adding invalid tokens to a tokenless marker also fails verification.
		$this->updater_lock        = $this->allowing_updater_lock();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET                      = array();
		$this->dispatch_profile( self::del_access( 'missing_profile' ) );
		$tokenless = (string) $this->last_url;
		self::assertStringNotContainsString( 'ran_booster_interaction_lock', $tokenless );
		self::assertNotSame( '', $this->land_on( $tokenless ) );
		foreach ( array( 'ran_booster_interaction_lock%5B%5D=1.2', 'ran_booster_interaction_lock=' . str_repeat( '1', 2049 ) ) as $added ) {
			self::assertSame( '', $this->land_on( $tokenless . '&' . $added ), $added );
		}

		// WordPress accepts a nonce from either tick; a superseded lock omits the release form.
		$GLOBALS['ran_booster_interaction_test_nonce_tick'] = 2;
		self::assertStringContainsString( 'name="ran_booster[lock_token]" value="' . $token . '"', $this->land_on( $url ) );
		$db = $GLOBALS['wpdb'];
		self::assertInstanceOf( AttemptRepositoryDatabase::class, $db );
		$db->option_rows = array(
			'auto_updater.lock'                => $other,
			WordPressUpdaterLock::OWNER_OPTION => $other . '|package_operation|' . time(),
		);
		$landing         = $this->land_on( $url );
		self::assertStringContainsString( 'The result details are not available.', $landing );
		self::assert_omits_all( $landing, array( 'ran-booster-updater-lock-owner', 'release-updater-lock' ) );
	}

	public function test_credential_deletion_records_activity_and_secret_free_logs_on_success_and_failure(): void {
		$connection                              = new ActivityConnection();
		$this->activity                          = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->start_log_capture();

		self::assertSame( array( 'success', 'validation_failure' ), array( $this->dispatch_profile( self::del_access() )['kind'], $this->dispatch_profile( self::del_access() )['kind'] ) );
		self::assertSame( array( 'credential.delete', 'credential.delete' ), array_column( $connection->inserted, 'operation' ) );
		$logs = implode( "\n", $this->captured_log_lines() );
		self::assert_contains_all( $logs, array( '"outcome_code":"credential_deleted"', '"outcome_code":"credential_delete_failed"' ) );
		self::assertStringNotContainsString( 'fixture-existing-access-secret', $logs );
	}

	public function test_webhook_controller_preserves_verification_on_label_edit_and_clears_on_rotation_and_delete(): void {
		$storage             = array(
			'exists' => false,
			'value'  => array(),
		);
		$state               = new WebhookStateStore(
			static function ( string $option, mixed $expected, mixed $replacement ) use ( &$storage ): bool {
				unset( $option, $expected );
				$storage['exists'] = true;
				$storage['value']  = $replacement;
				return true;
			},
			static function () use ( &$storage ): array {
				return $storage;
			}
		);
		$this->webhook_state = $state;
		$state->record_verified( 'fixture', '101', '2026-09-01T00:00:00Z', 'webhook_existing' );
		$state->record_verified( 'fixture', '303', '2026-09-01T00:00:00Z', 'other_hook' );

		self::assertSame( 'success', $this->dispatch_profile( self::save_webhook( id: 'webhook_existing', label: 'Renamed hook', target: 'existing-workspace', secret: '' ) )['kind'] );
		self::assertSame( '2026-09-01T00:00:00Z', $state->find( 'fixture', '101' )['last_verified_at'] ?? null );

		self::assertSame( 'success', $this->dispatch_profile( self::save_webhook( id: 'webhook_existing', label: 'Renamed hook', target: 'existing-workspace', secret: 'rotated-webhook-secret-value-0123456789abcdef' ) )['kind'] );
		self::assertSame( array( null, 'other_hook' ), array( $state->find( 'fixture', '101' ), $state->find( 'fixture', '303' )['last_verified_secret_id'] ?? null ) );

		$state->record_verified( 'fixture', '101', '2026-09-02T00:00:00Z', 'webhook_existing' );
		self::assertSame( 'success', $this->dispatch_profile( self::req( 'delete-webhook-profile' ) )['kind'] );
		self::assertNull( $state->find( 'fixture', '101' ) );
	}

	// Pre-save validation ordering & expiry / automatic-removal invariants.

	/** @return array<string, array{string, \Closure(): CredentialValidationResult, string, string, ?string, string}> */
	public static function pre_save_validation_cases(): array {
		$known = '2027-11-13T08:30:00Z';
		return array(
			'new known expiry'      => array( 'new', static fn (): CredentialValidationResult => CredentialValidationResult::valid( CredentialExpiryReport::known( $known ) ), 'success', 'Repository credential saved. It expires on November 13, 2027.', $known, 'succeeded' ),
			'new unknown expiry'    => array( 'new', static fn (): CredentialValidationResult => CredentialValidationResult::valid( CredentialExpiryReport::unknown() ), 'success', 'Repository credential saved. Fixture accepted it but did not report an expiry date.', null, 'succeeded' ),
			'new omitted expiry'    => array( 'new', static fn (): CredentialValidationResult => CredentialValidationResult::valid(), 'success', 'Repository credential saved. Fixture accepted it but did not report an expiry date.', null, 'succeeded' ),
			'replace known expiry'  => array( 'replace', static fn (): CredentialValidationResult => CredentialValidationResult::valid( CredentialExpiryReport::known( $known ) ), 'success', 'Repository credential replaced. It expires on November 13, 2027.', $known, 'succeeded' ),
			'transient rate limit'  => array( 'new', static fn (): CredentialValidationResult => CredentialValidationResult::rate_limited( new ProviderFailure( 'rate_limited', 429, 180 ) ), 'warning', 'Repository credential saved. The Git provider rate limit has been reached. Try again in about 3 minutes.', null, 'failed' ),
			'transient unavailable' => array( 'new', static fn (): CredentialValidationResult => CredentialValidationResult::unavailable(), 'warning', 'Repository credential saved. The repository provider could not validate this credential. Try again later.', null, 'failed' ),
			'transient bad payload' => array( 'new', static fn (): CredentialValidationResult => CredentialValidationResult::invalid_response(), 'warning', 'Repository credential saved. The repository provider returned an invalid credential-validation response.', null, 'failed' ),
			'transient exception'   => array( 'new', static fn (): CredentialValidationResult => throw new \RuntimeException( 'Authorization: Bearer confidential-fixture-secret' ), 'warning', 'Repository credential saved. Booster could not check it with the Git provider. Use Validate to try again.', null, 'failed' ),
			'reject new 401'        => array( 'reject_new', static fn (): CredentialValidationResult => CredentialValidationResult::invalid(), 'rejected', 'The repository provider rejected this credential.', null, 'rejected' ),
			'reject replace 401'    => array( 'reject_replace', static fn (): CredentialValidationResult => CredentialValidationResult::invalid(), 'rejected', 'The repository provider rejected this credential.', null, 'rejected' ),
		);
	}

	/** @param \Closure(): CredentialValidationResult $validator */
	#[DataProvider( 'pre_save_validation_cases' )]
	public function test_pre_save_validation_ordering_and_outcome_handling( string $mode, \Closure $validator, string $expected_kind, string $expected_message, ?string $expected_expiry, string $expected_activity_status ): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$database                                = new ActivityConnection();
		$this->activity                          = new ActivityStore( $database, 'test_activity' );
		$events                                  = $this->recording_lock();
		$checked                                 = array();
		$this->start_log_capture();
		$this->use_checking_provider(
			function ( string $id ) use ( $events, &$checked, $validator ): CredentialValidationResult {
				$events->append( 'check' );
				$material  = $this->secrets()->credential_material( 'fixture', $id );
				$checked[] = is_array( $material ) ? ( $material['source'] ?? null ) : null;
				self::assertStringStartsWith( 'tmp_', $id );
				self::assertArrayNotHasKey( $id, $this->secrets()->credential_profiles( 'fixture' ) );
				$this->assert_secrets_lock_is_free();
				return $validator();
			}
		);

		if ( str_starts_with( $mode, 'reject_' ) ) {
			$before_bytes = $this->sidecar_bytes();
			$error        = $this->dispatch_native_failure( self::save_access( id: 'reject_replace' === $mode ? 'credential_existing' : '', secret: 'rejected-secret-canary' ) );
			self::assertSame( array( $expected_message, array( 'secret' => $expected_message ), array( 'check' ), $before_bytes, 'fixture-existing-access-secret' ), array( $error, ProviderProfileAdminController::take_field_errors( 'fixture' ), $events->getArrayCopy(), $this->sidecar_bytes(), $this->secrets()->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null ) );
			$completion = end( $database->prepared );
			self::assertIsArray( $completion );
			self::assertSame( array( 'rejected', 'credential.invalid' ), array_slice( $completion['args'], 0, 2 ) );
			return;
		}

		$is_replace   = 'replace' === $mode;
		$this->expiry = $is_replace ? $this->observed_expiry() : new InMemoryCredentialExpiryObservationStore();
		$before_tag   = $is_replace ? $this->secrets()->credential_material_tag( 'fixture', 'credential_existing' ) : null;
		$response     = $this->dispatch_profile( $is_replace ? self::edit_access( label: 'Replacement credential', secret: 'replacement-secret-canary', expires_on: '' ) : self::save_access() );
		self::assertSame( array( array(), $expected_kind, $expected_message, array( 'check', 'lock', 'unlock' ), array( 'temporary' ) ), array( $this->last_dashboard?->messages, $response['kind'], $response['message'], $events->getArrayCopy(), $checked ) );
		$saved_id = $is_replace ? 'credential_existing' : $this->single_credential_by_label( 'Deployment access' )['id'];
		self::assertNotSame( $before_tag, $this->secrets()->credential_material_tag( 'fixture', $saved_id ) );
		$completion = end( $database->prepared );
		self::assertIsArray( $completion );
		self::assertSame( array( $expected_expiry, 'credential.validate', $expected_activity_status ), array( $this->expiry->get( 'fixture', $saved_id )['provider_expires_at'] ?? null, $database->inserted[0]['operation'] ?? null, $completion['args'][0] ) );
		self::assert_omits_all( implode( "\n", $this->captured_log_lines() ) . $response['message'], array( 'confidential', 'secret-canary-access', 'replacement-secret-canary' ) );
	}

	public function test_metadata_only_edits_skip_pre_save_validation_and_preserve_expiry_and_self_destruct_invariants(): void {
		$calls = 0;
		$this->use_checking_provider(
			static function () use ( &$calls ): CredentialValidationResult {
				++$calls;
				return CredentialValidationResult::valid();
			}
		);

		// 1. Metadata-only edits never call validate_credential() and keep stored secret.
		foreach ( array(
			array( self::edit_access( label: 'Renamed credential' ), 'Repository credential saved.' ),
			array( self::edit_access( expires_on: '2027-08-01', self_destruct: true ), 'Repository credential saved with automatic removal enabled.' ),
			array( self::edit_access( label: 'Another label', secret: '   ' ), 'Repository credential saved.' ),
		) as [ $edit_req, $expected_message ] ) {
			$this->expiry = new InMemoryCredentialExpiryObservationStore();
			$response     = $this->dispatch_profile( $edit_req );
			self::assertSame( array( 'success', $expected_message ), array( $response['kind'], $response['message'] ) );
		}
		self::assertSame( array( 0, 'fixture-existing-access-secret' ), array( $calls, $this->secrets()->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null ) );

		// 2. Past UTC removal date is rejected on expires_on without overwriting existing label or secret.
		$past_error = 'The automatic removal date must be today or a future date (UTC).';
		self::assertSame( $past_error, $this->dispatch_native_failure( self::edit_access( label: 'Replaced label', secret: 'replacement-secret-must-not-write', expires_on: gmdate( 'Y-m-d', time() - 86400 ), self_destruct: true ) ) );
		$stored = $this->secrets()->credential_material( 'fixture', 'credential_existing' );
		self::assertSame( array( array( 'expires_on' => $past_error ), 'Another label', 'fixture-existing-access-secret' ), array( ProviderProfileAdminController::take_field_errors( 'fixture' ), $stored['label'] ?? null, $stored['secret'] ?? null ) );

		// 3. Known provider expiry rejects later date; matching fallback does not become manual.
		$observed     = $this->observed_expiry();
		$this->expiry = $observed;
		self::assertSame( 'The expiry / removal date cannot be later than the expiry reported by the Git provider.', $this->dispatch_native_failure( self::edit_access( label: 'Changed label', expires_on: '2026-09-11' ) ) );
		self::assertSame( array( 'Another label', 'success' ), array( $this->secrets()->credential_profiles( 'fixture' )['credential_existing']['label'], $this->dispatch_profile( self::edit_access( expires_on: '2026-09-10' ) )['kind'] ) );
		self::assertArrayNotHasKey( 'manual_expires_on', $observed->get( 'fixture', 'credential_existing' ) );

		// 4. Replacement without validator clears prior provider expiry; automatic removal caps destroy_on at earlier provider expiry.
		$manual   = gmdate( 'Y-m-d', time() + 60 * 86400 );
		$provider = gmdate( 'Y-m-d', time() + 30 * 86400 );
		$this->use_checking_provider( null );
		self::assertSame( 'success', $this->dispatch_profile( self::edit_access( label: 'Replaced without check', secret: 'replacement-secret-no-validator', expires_on: '' ) )['kind'] );
		self::assertSame( array( 'event_generation' => 1 ), $observed->get( 'fixture', 'credential_existing' ) );

		// 5. Native no-JS secret replacement ignores unchanged prefilled expiry (provider, manual, or cleared self-destruct) while keeping explicit new dates.
		$new_provider_expiry = '2027-11-13T08:30:00Z';
		$this->use_checking_provider( static fn (): CredentialValidationResult => CredentialValidationResult::valid( CredentialExpiryReport::known( $new_provider_expiry ) ) );
		$observed_provider = $this->observed_expiry();
		$this->expiry      = $observed_provider;
		self::assertSame( 'success', $this->dispatch_profile( self::edit_access( label: 'Renewed provider expiry', secret: 'replacement-secret-provider-expiry', expires_on: '2026-09-10' ) )['kind'] );
		self::assertArrayNotHasKey( 'manual_expires_on', $observed_provider->get( 'fixture', 'credential_existing' ) );
		self::assertSame( $new_provider_expiry, $observed_provider->get( 'fixture', 'credential_existing' )['provider_expires_at'] ?? null );

		$observed_manual = new InMemoryCredentialExpiryObservationStore();
		$observed_manual->set_manual_expiry( 'fixture', 'credential_existing', '2026-09-10' );
		$this->expiry = $observed_manual;
		self::assertSame( 'success', $this->dispatch_profile( self::edit_access( label: 'Renewed manual expiry', secret: 'replacement-secret-manual-expiry', expires_on: '2026-09-10' ) )['kind'] );
		self::assertArrayNotHasKey( 'manual_expires_on', $observed_manual->get( 'fixture', 'credential_existing' ) );

		$observed_explicit = new InMemoryCredentialExpiryObservationStore();
		$observed_explicit->set_manual_expiry( 'fixture', 'credential_existing', '2026-09-10' );
		$this->expiry = $observed_explicit;
		self::assertSame( 'success', $this->dispatch_profile( self::edit_access( label: 'Renewed with new expiry', secret: 'replacement-secret-new-expiry', expires_on: '2027-10-01' ) )['kind'] );
		self::assertSame( '2027-10-01', $observed_explicit->get( 'fixture', 'credential_existing' )['manual_expires_on'] ?? null );

		$this->use_checking_provider( null );
		$observed_destruct = new InMemoryCredentialExpiryObservationStore();
		$this->expiry      = $observed_destruct;
		self::assertSame( 'success', $this->dispatch_profile( self::edit_access( label: 'Auto-remove enabled', expires_on: $manual, self_destruct: true ) )['kind'] );
		self::assertSame( 'success', $this->dispatch_profile( self::edit_access( label: 'Auto-remove cleared on rotate', secret: 'replacement-secret-clear-destruct', expires_on: $manual, self_destruct: false ) )['kind'] );
		self::assertArrayNotHasKey( 'manual_expires_on', $observed_destruct->get( 'fixture', 'credential_existing' ) );
		self::assertSame( array( false, null ), array( $this->secrets()->credential_profiles( 'fixture' )['credential_existing']['self_destruct'] ?? null, $this->secrets()->credential_profiles( 'fixture' )['credential_existing']['destroy_on'] ?? null ) );

		$manual_expiry = new InMemoryCredentialExpiryObservationStore();
		$this->expiry  = $manual_expiry;
		self::assertSame( 'success', $this->dispatch_profile( self::save_access( label: 'Manual temporary', expires_on: $provider, self_destruct: true ) )['kind'] );
		$manual_saved = $this->single_credential_by_label( 'Manual temporary' );
		self::assertSame( array( true, $provider, $provider ), array( $manual_saved['self_destruct'], $manual_saved['destroy_on'], $manual_expiry->get( 'fixture', $manual_saved['id'] )['manual_expires_on'] ?? null ) );

		$this->use_checking_provider( static fn (): CredentialValidationResult => CredentialValidationResult::valid( CredentialExpiryReport::known( $provider . 'T00:00:00Z' ) ) );
		$this->expiry = new InMemoryCredentialExpiryObservationStore();
		$capped       = $this->dispatch_profile( self::save_access( label: 'Provider capped', expires_on: $manual, self_destruct: true ) );
		self::assertSame( array( 'Repository credential saved with automatic removal enabled. It expires on ' . PackageStatusProjection::format_site_date( $provider . 'T00:00:00Z', true ) . '.', $provider ), array( $capped['message'], $this->secrets()->credential_material( 'fixture', $this->single_credential_by_label( 'Provider capped' )['id'] )['destroy_on'] ?? null ) );
	}

	// Evidence invalidation & updater lock boundaries.

	public function test_credential_evidence_invalidation_ordering_for_edit_and_delete(): void {
		$secrets  = $this->secrets();
		$throwing = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$throwing->method( 'bump_profile_generation' )->willThrowException( new \RuntimeException( 'Evidence failed.' ) );

		// 1. Secret replacement and configuration edits invalidate evidence BEFORE persisting and abort if invalidation throws.
		foreach ( array(
			array( self::edit_access( label: 'Replacement credential', secret: 'replacement-secret-canary' ), 'secret', 'replacement-secret-canary' ),
			array( self::edit_access( tenant: 'changed' ), 'tenant', 'changed' ),
		) as [ $req, $field, $expected ] ) {
			$before         = array( $secrets->credential_profiles( 'fixture' )['credential_existing'], $secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null );
			$this->evidence = $throwing;
			$this->dispatch_native_failure( $req );
			self::assertSame( $before, array( $secrets->credential_profiles( 'fixture' )['credential_existing'], $secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null ) );

			$recorded       = array();
			$this->evidence = $this->evidence_recorder(
				static function () use ( $secrets, $field, $expected ): bool {
					$material = $secrets->credential_material( 'fixture', 'credential_existing' );
					$actual   = 'secret' === $field ? ( $material['secret'] ?? null ) : ( $material['configuration']['tenant'] ?? null );
					return $expected === $actual;
				},
				$recorded
			);
			self::assertSame( array( 'success', array( array( 'fixture:credential_existing', false ) ) ), array( $this->dispatch_profile( $req )['kind'], $recorded ) );
		}

		// 2. Deletion invalidates evidence AFTER removing secret material and clears default lookup even when invalidation throws.
		$delete_recorded = array();
		$this->lookup    = $this->lookup_store( 'credential_existing' );
		$this->evidence  = $this->evidence_recorder( static fn (): bool => null === $secrets->credential_material( 'fixture', 'credential_existing' ), $delete_recorded );
		self::assertSame( array( 'success', array( array( 'fixture:credential_existing', true ) ) ), array( $this->dispatch_profile( self::del_access() )['kind'], $delete_recorded ) );

		$this->seed_credential( 'credential_second', 'Second credential' );
		$this->lookup   = $this->lookup_store( 'credential_second' );
		$this->evidence = $throwing;
		self::assertSame( 'success', $this->dispatch_profile( self::del_access( 'credential_second' ) )['kind'] );
		self::assertArrayNotHasKey( 'credential_second', $secrets->credential_profiles( 'fixture' ) );
		self::assertSame( array(), $this->lookup->profiles );
	}

	public function test_updater_lock_distinction_invalid_host_contention_and_release_failure(): void {
		$secrets = $this->secrets();

		// 1. Access mutations acquire/release the updater lock; webhook mutations never acquire it.
		foreach ( array_keys( self::STORAGE_MUTATION_METHODS ) as $action ) {
			$this->updater_lock = str_contains( $action, 'access' ) ? $this->lock_mock( 'credential-lock', true ) : $this->lock_mock( null, null );
			self::assertSame( 'success', $this->dispatch_profile( self::req( $action ) )['kind'], $action );
		}
		$this->seed_stored_profiles();

		// 2. Real updater lock rejects invalid options host before mutating sidecar bytes.
		$this->updater_lock = new WordPressUpdaterLock();
		$before_bytes       = $this->sidecar_bytes();
		$this->replace_wpdb( new \stdClass() );
		try {
			self::assertSame( array( 'Booster could not complete the credential request.', $before_bytes ), array( $this->dispatch_native_failure( self::save_access( label: 'Rejected before sidecar mutation', secret: 'test-only-rejected-profile' ) ), $this->sidecar_bytes() ) );
			self::assertNotContains( 'Rejected before sidecar mutation', array_column( $secrets->credential_profiles( 'fixture' ), 'label' ) );
		} finally {
			$this->restore_wpdb();
		}

		// 3. Contention fails before deletion without leaking a lock-owner marker; release failure does not report success.
		$this->lookup       = $this->lookup_store( 'credential_existing' );
		$this->updater_lock = $this->lock_mock( new \RuntimeException( 'busy' ), null );
		self::assertSame( 'unexpected_failure', $this->dispatch_profile( self::del_access() )['kind'] );
		self::assertArrayHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );
		self::assertSame( array( 'fixture' => 'credential_existing' ), $this->lookup->profiles );
		self::assertStringNotContainsString( 'ran_booster_interaction_lock', (string) $this->last_url );

		$this->updater_lock = $this->lock_mock( 'credential-lock', false );
		self::assertSame( 'Booster could not complete the credential request.', $this->dispatch_native_failure( self::save_access( label: 'Contended credential', secret: 'secret-canary-release-failure' ) ) );
		self::assertContains( 'Contended credential', array_column( $secrets->credential_profiles( 'fixture' ), 'label' ) );
	}

	// Unavailable storage, UTF-8 bounds, redaction & unconfigured setup gate.

	/** @return array<string, array{string, string, bool}> */
	public static function multibyte_storage_translations(): array {
		$source = 'Encrypted credential storage is unavailable. Open Secure credential storage to set it up or repair it.';
		return array(
			'padded valid within 255 bytes' => array( ' Secure storage hint. ', ' Secure storage hint. ', false ),
			'short within 255 bytes'        => array( 'एन्क्रिप्टेड क्रेडेंशियल संग्रहण उपलब्ध नहीं है। सेटिंग्स खोलें।', 'एन्क्रिप्टेड क्रेडेंशियल संग्रहण उपलब्ध नहीं है। सेटिंग्स खोलें।', false ),
			'long over 255 bytes'           => array( 'एन्क्रिप्टेड क्रेडेंशियल संग्रहण इस समय उपलब्ध नहीं है। इसे सेट अप करने या ठीक करने के लिए सेटिंग्स में सुरक्षित क्रेडेंशियल संग्रहण अनुभाग खोलें और जांचें।', $source, false ),
			'ascii whitespace only'         => array( "   \t ", $source, true ),
			'unicode whitespace only'       => array( "\u{00A0}\u{3000}", $source, true ),
		);
	}

	#[DataProvider( 'multibyte_storage_translations' )]
	public function test_unavailable_storage_redaction_and_utf8_255_byte_bounds( string $translated, string $expected_signed, bool $check_native_save ): void {
		$gettext_key = 'Encrypted credential storage is unavailable. Open %1$sSecure credential storage%2$s to set it up or repair it.';
		$source      = 'Encrypted credential storage is unavailable. Open Secure credential storage to set it up or repair it.';
		$exception   = new SecretsStorageUnavailable( 'fixture-host /private/fixture/store.json secret-canary' );
		$facade      = new CoreAdminInteractionFacade();

		$check_storage_failure = function ( string $expected, bool $check_region_link ) use ( $exception, $facade ): void {
			foreach ( self::STORAGE_MUTATION_METHODS as $action => $method ) {
				if ( 'save-access-profile' !== $action ) {
					$res = $this->dispatch_profile( self::req( $action ), $this->failing_secrets_mock( $method, $exception ) );
					self::assertSame( array( 'validation_failure', $expected ), array( $res['kind'], $res['message'] ), $action );
					self::assertLessThanOrEqual( 255, strlen( $res['message'] ) );
					self::assert_omits_all( $res['message'], array( 'secret-canary', '/private/fixture/' ) );
				}
				$capture = $this->dispatch_htmx_422( self::req( $action ), $this->failing_secrets_mock( $method, $exception ) );
				self::assertStringContainsString( $expected, wp_strip_all_tags( $capture->body ) );
				self::assert_omits_all( $capture->body, array( 'fixture-host', '/private/fixture/', 'secret-canary' ) );
				if ( $check_region_link ) {
					$region = $facade->provider_profile_request( $action, 'fixture' )->error_region_id;
					self::assertSame( '#' . $region, $capture->header( 'HX-Retarget' ) );
					self::assert_contains_all( $capture->body, array( 'id="' . $region . '"', '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>' ) );
				}
			}
		};

		if ( 'padded valid within 255 bytes' === $this->dataName() ) {
			self::assertSame( $source, $this->dispatch_native_failure( self::save_access(), $this->failing_secrets_mock( 'save_credential', $exception ) ) );
			$check_storage_failure( $source, true );
		}

		$GLOBALS['ran_booster_repository_admin_translations'] = array( 'ran-booster' => array( $gettext_key => $translated ) );
		if ( $check_native_save ) {
			self::assertSame( $source, $this->dispatch_native_failure( self::save_access(), $this->failing_secrets_mock( 'save_credential', $exception ) ) );
		}
		$check_storage_failure( $expected_signed, false );

		if ( 'long over 255 bytes' === $this->dataName() ) {
			$long_message = 'a' . str_repeat( 'क', 153 ) . 'z';
			self::assertSame( 461, strlen( $long_message ) );
			foreach ( array( new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, $long_message ), new CredentialRequestException( $long_message ) ) as $long_exc ) {
				foreach ( self::STORAGE_MUTATION_METHODS as $action => $method ) {
					if ( 'save-access-profile' !== $action ) {
						$res = $this->dispatch_profile( self::req( $action ), $this->failing_secrets_mock( $method, $long_exc ) );
						self::assertSame( 1, preg_match( '//u', $res['message'] ), $action );
						self::assertLessThanOrEqual( 255, strlen( $res['message'] ) );
						self::assertStringStartsWith( 'aक', $res['message'] );
						self::assertStringEndsWith( '...', $res['message'] );
					}
					$capture = $this->dispatch_htmx_422( self::req( $action ), $this->failing_secrets_mock( $method, $long_exc ) );
					self::assertSame( 1, preg_match( '//u', $capture->body ) );
					self::assert_contains_all( $capture->body, array( 'aक', '...' ) );
				}
			}
		}
	}

	public function test_unexpected_failures_and_closed_input_errors_never_reflect_secrets(): void {
		// 1. Expected validation & unexpected storage faults omit secret canaries.
		self::assertSame( 'Enter a label for this credential.', $this->dispatch_native_failure( self::save_access( label: '' ) ) );
		self::assertSame( 'Booster could not complete the credential request.', $this->dispatch_native_failure( self::save_access( secret: 'secret-canary-unexpected' ), $this->failing_secrets_mock( 'save_credential', new \RuntimeException( 'secret-canary-storage-fault' ), false ) ) );

		$webhook_fault = $this->dispatch_profile( self::save_webhook( label: 'Storage failure', target: 'new-workspace', secret: 'secret-canary-webhook-value-that-must-not-render' ), $this->failing_secrets_mock( 'save_webhook', new \RuntimeException( 'secret-canary-webhook-storage-fault' ), false ) );
		self::assertNotNull( $this->last_dashboard );
		self::assertSame( array( 1, 'unexpected_failure', 'We could not complete that request. Please try again.' ), array( count( $this->last_dashboard->messages ), $webhook_fault['kind'], $webhook_fault['message'] ) );

		// 2. Closed credential kind mismatch keeps actionable copy, omits secret, and preserves expiry observations.
		$kind_copy    = 'The submitted credential does not match the selected credential kind. Choose the matching kind or enter another credential secret.';
		$kind_secrets = $this->failing_secrets_mock( 'save_credential', new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $kind_copy ) );
		$this->expiry = $this->observed_expiry();
		$this->expiry->set_manual_expiry( 'fixture', 'credential_existing', '2026-09-01' );
		$before_obs   = $this->expiry->document;
		$kind_message = $this->dispatch_native_failure( self::edit_access( secret: 'credential-secret-value-must-not-render', expires_on: '' ), $kind_secrets );
		self::assertSame( array( $kind_copy, $before_obs ), array( $kind_message, $this->expiry->document ) );
		self::assertStringNotContainsString( 'secret-value', $kind_message );

		// 3. Closed duplicate webhook target attaches target field error and omits secret from failure draft.
		$before_hooks = $this->secrets()->webhook_profiles( 'fixture' );
		$dup_message  = $this->dispatch_native_failure( self::save_webhook( label: 'Duplicate hook', target: 'existing-workspace', secret: 'secret-canary-webhook-value-that-must-not-render' ) );
		$pending      = ProviderProfileAdminController::take_webhook_failure( 'fixture' );
		self::assertIsArray( $pending );
		self::assertSame( array( 'A webhook secret already exists for this owner or repository. Edit the existing secret instead.', array( 'target' => $dup_message ), $before_hooks ), array( $dup_message, $pending['field_errors'], $this->secrets()->webhook_profiles( 'fixture' ) ) );
		self::assertStringNotContainsString( 'secret-canary', $dup_message . (string) wp_json_encode( $pending ) );
	}

	#[TestWith( array( 'wp_config_not_writable', false, 'Nothing was saved. wp-config.php is not writable, so Booster cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.' ), 'wp-config not writable native' )]
	#[TestWith( array( 'wp_config_not_writable', true, 'Nothing was saved. wp-config.php is not writable, so Booster cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.' ), 'wp-config not writable enhanced' )]
	#[TestWith( array( 'wp_config_unavailable', false, 'Nothing was saved. Booster could not safely identify wp-config.php, so it cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.' ), 'wp-config unavailable native' )]
	#[TestWith( array( 'file_mods_disabled', false, 'Nothing was saved. This site does not allow file changes, so Booster cannot set up encrypted storage. Open Secure credential storage for manual setup instructions.' ), 'file changes disallowed native' )]
	#[TestWith( array( 'file_mods_disabled', true, 'Nothing was saved. This site does not allow file changes, so Booster cannot set up encrypted storage. Open Secure credential storage for manual setup instructions.' ), 'file changes disallowed enhanced' )]
	public function test_unconfigured_storage_setup_failures_and_invalid_input_guard( string $reason, bool $enhanced, string $expected ): void {
		$secrets = $this->unconfigured_secrets( 'unconfigured-storage-setup-' . $reason );
		if ( 'file_mods_disabled' === $reason ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			$this->provisioner                                       = $this->provisioner_mock( null );
		} else {
			$this->provisioner = $this->provisioner_mock( SecretsStorageProvisioningResult::manual_required( $reason, 'Fixture setup failure.' ) );
		}
		$request = self::save_access( label: 'Blocked token', secret: 'fixture-blocked-secret' );

		if ( ! $enhanced ) {
			self::assertSame( $expected, $this->dispatch_native_failure( $request, $secrets ) );
		} else {
			$capture = $this->dispatch_htmx_422( $request, $secrets );
			self::assertSame( '#ran-booster-access-profile-error', $capture->header( 'HX-Retarget' ) );
			self::assertStringContainsString( $expected, wp_strip_all_tags( $capture->body ) );
			if ( 'file_mods_disabled' === $reason ) {
				self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>', $capture->body );
			}
			self::assertStringNotContainsString( 'Encrypted storage created.', $capture->body );
		}
		self::assertSame( array(), $secrets->credential_profiles( 'fixture' ) );

		// Invalid input never invokes provisioner; replace_failed on webhook save saves nothing.
		if ( 'wp_config_unavailable' === $reason ) {
			$provisioned_path      = $this->make_temp_dir( 'ran-booster-provisioned-wh-' ) . '/ran-booster-store.json';
			$this->temp_sidecars[] = $provisioned_path;
			$wh_secrets            = $this->unconfigured_secrets( $provisioned_path );
			$this->provisioner     = $this->provisioner_mock( null );
			self::assertSame( 'Enter a label for this credential.', $this->dispatch_native_failure( self::save_access( label: '' ), $wh_secrets ) );

			$this->provisioner = $this->provisioner_mock( SecretsStorageProvisioningResult::setup_available( $provisioned_path ), SecretsStorageProvisioningResult::manual_required( 'replace_failed', 'Could not atomically replace wp-config.php.' ) );
			$write_fail        = $this->dispatch_profile( self::save_webhook(), $wh_secrets );
			self::assertSame( array( 'validation_failure', array() ), array( $write_fail['kind'], $wh_secrets->webhook_profiles( 'fixture' ) ) );
			self::assertStringContainsString( 'wp-config.php is not writable', $write_fail['message'] );
		}
	}

	// In-use credential consumer swap & delete CAS / rollback guards.

	public function test_swap_credential_consumers_reassigns_packages_handles_cas_races_rollback_and_rejects_default(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$secrets = $this->secrets();

		// 1. Happy-path swap reassigns packages (binary-safe SQL + COMMIT), transfers lookup, and keeps source; 0-package lookup-only swap also succeeds.
		$swap_res = $this->dispatch_with_usage( self::swap_req(), 2, 2, lookup: 'credential_existing' );
		self::assertSame( array( 'success', '2 connected packages now use Backup credential. The previous credential was kept. Public repository lookup now uses Backup credential.', 'credential_backup', '0' ), array( $swap_res['kind'], $swap_res['message'], $this->last_lookup()->get( 'fixture' ), $this->last_usage()->count ) );
		self::assertArrayHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );
		self::assertContains( 'COMMIT', $this->last_usage()->queries );
		self::assertContains( self::BINARY_CREDENTIAL_SQL, $this->last_usage()->queries );

		$this->usage_db = $this->usage_database( 0 );
		self::assertSame( array( 'success', 'credential_existing' ), array( $this->dispatch_profile( self::swap_req( 'credential_backup', 'credential_existing' ) )['kind'], $this->last_lookup()->get( 'fixture' ) ) );

		// 2. Unconfirmed, missing, :default, and unknown replacements fail closed with zero DB queries.
		$swap_usage     = $this->usage_database( 1 );
		$this->usage_db = $swap_usage;
		$swap_lookup    = $this->lookup_store( 'credential_existing' );
		$this->lookup   = $swap_lookup;
		$this->assert_unconfirmed_stages( self::swap_req( confirmed: false, transfer: false ), 'swap-credential' );

		$missing_swap = 'Choose a replacement credential before swapping.';
		self::assertSame( $missing_swap, $this->dispatch_native_failure( self::swap_req( replacement: '', transfer: false ) ) );
		$this->assert_pending_confirm( 'swap-credential' );
		self::assertSame( array( 'replacement_id' => $missing_swap ), ProviderProfileAdminController::take_field_errors( 'fixture' ) );

		self::assertSame( 'Choose a different saved repository credential as the replacement.', $this->dispatch_native_failure( self::swap_req( replacement: CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT ) ) );
		self::assertSame( array( array(), 'credential_existing' ), array( $swap_usage->queries, $swap_lookup->get( 'fixture' ) ) );
		ProviderProfileAdminController::take_pending_confirm( 'fixture' );
		ProviderProfileAdminController::take_field_errors( 'fixture' );

		$capture = $this->dispatch_htmx_422( self::swap_req( replacement: 'cred_missing', transfer: false ) );
		self::assertSame( array( '#ran-booster-swap-access-profile-error', array() ), array( $capture->header( 'HX-Retarget' ), $swap_usage->queries ) );
		self::assertStringContainsString( 'The chosen replacement credential is no longer available.', $capture->body );
		self::assertStringNotContainsString( 'role="alert"', $capture->body );

		// 3. Concurrent CAS preserves winner; lookup-only CAS loss fails cleanly; throwing transfer still invalidates evidence; DB failure rolls back.
		$cas_res = $this->dispatch_with_usage( self::swap_req(), 1, 1, lookup: 'credential_existing', winner: 'credential_other', evidence: $this->expect_single_profile_invalidation( 'fixture', 'credential_existing' ) );
		self::assertSame( array( 'success', 'credential_other' ), array( $cas_res['kind'], $this->last_lookup()->get( 'fixture' ) ) );
		self::assertStringContainsString( 'Default public repository lookup had already changed in another request and was left unchanged.', $cas_res['message'] );

		$no_bump = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$no_bump->expects( self::never() )->method( 'bump_profile_generation' );
		$no_bump->expects( self::never() )->method( 'bump_provider_generation' );
		self::assertSame( array( 'validation_failure', 'credential_other' ), array( $this->dispatch_with_usage( self::swap_req(), 0, lookup: 'credential_existing', winner: 'credential_other', evidence: $no_bump )['kind'], $this->last_lookup()->get( 'fixture' ) ) );

		$throw_res = $this->dispatch_with_usage( self::swap_req(), 1, 1, lookup: 'credential_existing', write_fail: new \RuntimeException( 'Simulated option write failure.' ), evidence: $this->expect_single_profile_invalidation( 'fixture', 'credential_existing' ) );
		self::assertStringContainsString( 'Default public repository lookup could not be updated and must be checked separately.', $throw_res['message'] );

		self::assertSame( 'unexpected_failure', $this->dispatch_with_usage( self::swap_req(), 1, fail_on: 'UPDATE ', lookup: 'credential_existing' )['kind'] );
		$fail_queries = $this->last_usage()->queries;
		self::assertSame( array( 'ROLLBACK', 'credential_existing' ), array( end( $fail_queries ), $this->last_lookup()->get( 'fixture' ) ) );
	}

	public function test_delete_in_use_credential_guards_unconfirmed_validation_cas_races_default_replacement_and_storage(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$secrets = $this->secrets();

		// 1. Fail-closed: confirmed=0 refuses both access and webhook deletes without mutating stored profiles.
		$this->assert_unconfirmed_stages( self::del_access( confirmed: false ), 'delete-credential' );
		$this->assert_unconfirmed_stages( self::req( 'delete-webhook-profile', array( 'confirmed' => '0' ) ), 'delete-webhook-secret', 'webhook_existing' );
		self::assertArrayHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );
		self::assertArrayHasKey( 'webhook_existing', $secrets->webhook_profiles( 'fixture' ) );

		// 2. Missing, self, or unknown replacement fails without mutating DB or deleting credential; DB error rolls back; unavailable storage blocks BEFORE any DB query.
		$del_usage      = $this->usage_database( 2 );
		$this->usage_db = $del_usage;
		$missing_msg    = $this->dispatch_native_failure( self::del_access( replacement: '' ) );
		self::assertSame( 'This repository credential is used by 2 managed packages. Choose a replacement before deleting it.', $missing_msg );
		$this->assert_pending_confirm( 'delete-credential' );
		self::assertSame( array( 'replacement_id' => $missing_msg ), ProviderProfileAdminController::take_field_errors( 'fixture' ) );

		foreach ( array(
			'credential_existing' => 'Choose a different saved repository credential as the replacement.',
			'cred_missing'        => 'The chosen replacement credential is no longer available. Choose another replacement.',
		) as $bad_id => $expected_error ) {
			self::assertStringContainsString( $expected_error, $this->dispatch_htmx_422( self::del_access( replacement: $bad_id ) )->body );
			self::assertSame( array(), $del_usage->queries );
		}

		$del_usage->fail_query_on = 'UPDATE ';
		self::assertSame( array( 'unexpected_failure', 'ROLLBACK' ), array( $this->dispatch_profile( self::del_access( replacement: 'credential_backup' ) )['kind'], end( $del_usage->queries ) ) );
		self::assertArrayHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );

		$this->usage_db = $this->usage_database( 2 );
		$broken_secrets = $this->createMock( SecretsFile::class );
		$broken_secrets->method( 'credential_profiles' )->willReturn( $secrets->credential_profiles( 'fixture' ) );
		$broken_secrets->expects( self::once() )->method( 'assert_managed_storage_ready' )->willThrowException( new SecretsStorageUnavailable( 'storage unavailable' ) );
		$broken_secrets->expects( self::never() )->method( 'delete_credential' );
		self::assertSame( array( 'validation_failure', array() ), array( $this->dispatch_profile( self::del_access( replacement: 'credential_backup' ), $broken_secrets )['kind'], $this->usage_db->queries ) );

		// 3. Happy-path delete resets lookup when not transferred, or transfers/respects CAS/handles throwing write when requested.
		$this->seed_credential( 'credential_third', 'Third credential', 'third', 'fixture-third-access-secret' );
		$plain_del = $this->dispatch_with_usage( self::del_access( replacement: 'credential_backup' ), 2, 2, lookup: 'credential_existing' );
		self::assertSame( array( 'success', 'Repository credential removed. 2 connected packages now use Backup credential. Public repository lookup now uses anonymous access.', null, '0' ), array( $plain_del['kind'], $plain_del['message'], $this->last_lookup()->get( 'fixture' ), $this->last_usage()->count ) );
		self::assertArrayNotHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );
		self::assertContains( 'COMMIT', $this->last_usage()->queries );

		$transfer_res = $this->dispatch_with_usage( self::del_access( 'credential_backup', 'credential_third', transfer: true ), 2, 2, lookup: 'credential_backup', evidence: $this->expect_single_profile_invalidation( 'fixture', 'credential_backup' ) );
		self::assertSame( array( 'Repository credential removed. 2 connected packages now use Third credential. Public repository lookup now uses Third credential.', 'credential_third' ), array( $transfer_res['message'], $this->last_lookup()->get( 'fixture' ) ) );

		$this->seed_credential( 'credential_fourth', 'Fourth credential', 'fourth', 'fixture-fourth-access-secret' );
		$cas_res = $this->dispatch_with_usage( self::del_access( 'credential_third', 'credential_fourth', transfer: true ), 1, 1, lookup: 'credential_third', winner: 'credential_concurrent' );
		self::assertSame( 'credential_concurrent', $this->last_lookup()->get( 'fixture' ) );
		self::assertStringContainsString( 'Default public repository lookup had already changed in another request and was left unchanged.', $cas_res['message'] );

		$this->seed_credential( 'credential_fifth', 'Fifth credential', 'fifth', 'fixture-fifth-access-secret' );
		$throw_res = $this->dispatch_with_usage( self::del_access( 'credential_fourth', 'credential_fifth', transfer: true ), 1, 1, lookup: 'credential_fourth', write_fail: new \RuntimeException( 'Simulated delete lookup write failure.' ), evidence: $this->expect_single_profile_invalidation( 'fixture', 'credential_fourth' ) );
		self::assertSame( 'success', $throw_res['kind'] );
		self::assertStringContainsString( 'Default public repository lookup could not be updated and must be checked separately.', $throw_res['message'] );

		// 4. Sole remaining in-use credential supports :default replacement with secret-free logging.
		$this->reset_overrides();
		$this->start_log_capture();
		$sole_res = $this->dispatch_with_usage( self::del_access( 'credential_fifth', CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT ), 1, 1 );
		self::assertSame( array( 'success', 'Repository credential removed. 1 connected package now uses default or public access.' ), array( $sole_res['kind'], $sole_res['message'] ) );
		self::assertArrayNotHasKey( 'credential_fifth', $secrets->credential_profiles( 'fixture' ) );
		self::assertContains( str_replace( 'SET credential_id = %s', 'SET credential_id = NULL', self::BINARY_CREDENTIAL_SQL ), $this->last_usage()->queries );
		self::assertContains( 'COMMIT', $this->last_usage()->queries );
		$logged = $this->captured_log_lines();
		self::assertContains( '[ran-booster] Reassigned 1 managed packages before credential removal. {"source":"admin","operation":"credential_profile","step":"credential_reassignment","provider":"fixture","outcome_code":"default_public"}', $logged );
		self::assert_omits_all( implode( "\n", $logged ), array( 'fixture-fifth-access-secret', 'credential_fifth' ) );
	}

	// Test harness helpers.

	private function reset_overrides(): void {
		$this->lookup        = null;
		$this->expiry        = null;
		$this->evidence      = null;
		$this->activity      = null;
		$this->usage_db      = null;
		$this->provisioner   = null;
		$this->webhook_state = null;
	}

	private function set_wpdb( mixed $database, bool $remove = false ): void {
		if ( $remove ) {
			unset( $GLOBALS['wpdb'] );
			return;
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Supply/restore an isolated database boundary for updater-lock tests.
		$GLOBALS['wpdb'] = $database;
	}

	private function replace_wpdb( mixed $database ): void {
		if ( ! $this->replaced_database ) {
			$this->had_database      = array_key_exists( 'wpdb', $GLOBALS );
			$this->previous_database = $GLOBALS['wpdb'] ?? null;
			$this->replaced_database = true;
		}
		$this->set_wpdb( $database );
	}

	private function restore_wpdb(): void {
		if ( $this->replaced_database ) {
			$this->set_wpdb( $this->previous_database, ! $this->had_database );
			$this->replaced_database = false;
		}
	}

	private function sidecar_path(): string {
		if ( null === $this->path ) {
			$this->path            = $this->make_temp_dir( 'ran-booster-provider-profile-' ) . '/secrets.php';
			$this->temp_sidecars[] = $this->path;
		}
		return $this->path;
	}

	private function secrets(): SecretsFile {
		if ( null === $this->secrets ) {
			$secrets       = SecretsFileTestFactory::create( $this->sidecar_path(), array(), $this->policies );
			$this->secrets = $secrets;
			$this->seed_stored_profiles();
			return $secrets;
		}
		return $this->secrets;
	}

	private function sidecar_bytes(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Compare encrypted fixture bytes without exposing credential material.
		$bytes = file_get_contents( $this->sidecar_path() );
		self::assertIsString( $bytes );
		return $bytes;
	}

	private function last_usage(): CredentialUsageDatabase {
		self::assertNotNull( $this->usage_db );
		return $this->usage_db;
	}

	private function last_lookup(): InMemoryPublicRepositoryLookupProfileStore {
		self::assertNotNull( $this->lookup );
		return $this->lookup;
	}

	private function allowing_updater_lock(): WordPressUpdaterLock {
		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturn( 'credential-fixture-lock' );
		$lock->method( 'release' )->willReturn( true );
		return $lock;
	}

	private function lock_mock( string|\Throwable|null $acquire_outcome, ?bool $release_outcome ): WordPressUpdaterLock {
		$lock = $this->createMock( WordPressUpdaterLock::class );
		if ( null === $acquire_outcome ) {
			$lock->expects( self::never() )->method( 'acquire' );
			$lock->expects( self::never() )->method( 'release' );
		} elseif ( $acquire_outcome instanceof \Throwable ) {
			$lock->expects( self::once() )->method( 'acquire' )->willThrowException( $acquire_outcome );
			$lock->expects( self::never() )->method( 'release' );
		} else {
			$lock->expects( self::once() )->method( 'acquire' )->willReturn( $acquire_outcome );
			$lock->expects( self::once() )->method( 'release' )->with( $acquire_outcome )->willReturn( (bool) $release_outcome );
		}
		return $lock;
	}

	/**
	 * @param \Closure(): bool                $was_persisted
	 * @param list<array{0: string, 1: bool}> $recorded
	 */
	private function evidence_recorder( \Closure $was_persisted, array &$recorded ): RepositoryBranchCheckEvidenceStore {
		$store = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$store->method( 'bump_profile_generation' )->willReturnCallback(
			static function ( string $provider, string $profile_id ) use ( $was_persisted, &$recorded ): void {
				$recorded[] = array( $provider . ':' . $profile_id, $was_persisted() );
			}
		);
		return $store;
	}

	private function dashboard( ?SecretsFile $secrets = null ): Dashboard {
		$resolved  = $secrets ?? $this->secrets();
		$database  = $this->createStub( Database::class );
		$presenter = new ProviderSettingsPresenter( $this->providers, $resolved, new CredentialUsageReader( $this->usage_db ?? new CredentialUsageDatabase(), 'wp_ran_booster_packages', $database ), $this->lookup ?? new InMemoryPublicRepositoryLookupProfileStore(), $this->expiry ?? new InMemoryCredentialExpiryObservationStore() );
		return new Dashboard( $database, $this->createStub( PluginRepository::class ), $this->createStub( Booster::class ), $this->createStub( ThemeRepository::class ), $presenter, new TroubleshootingService( $this->createStub( LocalTroubleshootingService::class ), $this->providers ), admin_tabs: new AdminTabRegistry( $this->providers ), providers: $this->providers );
	}

	private function secret_blocking_mock(): SecretsFile {
		$secrets = $this->createMock( SecretsFile::class );
		foreach ( array( 'credential_profiles', 'webhook_profiles', 'save_credential', 'delete_credential', 'save_webhook', 'delete_webhook' ) as $method ) {
			$secrets->expects( self::never() )->method( $method );
		}
		return $secrets;
	}

	private function failing_secrets_mock( string $method, \Throwable $exception, bool $include_profiles = true ): SecretsFile {
		$secrets = $this->createMock( SecretsFile::class );
		if ( $include_profiles ) {
			$seeded = $this->secrets();
			$secrets->method( 'credential_profiles' )->willReturn( $seeded->credential_profiles( 'fixture' ) );
			$secrets->method( 'webhook_profiles' )->willReturn( $seeded->webhook_profiles( 'fixture' ) );
		}
		$secrets->expects( self::once() )->method( $method )->willThrowException( $exception );
		return $secrets;
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array{Dashboard, Dispatcher}
	 */
	private function prepare_post( #[\SensitiveParameter] array $request, ?SecretsFile $secrets = null ): array {
		$resolved             = $secrets ?? $this->secrets();
		$dashboard            = $this->dashboard( $resolved );
		$_GET['view']         = str_contains( is_string( $request['action'] ?? null ) ? $request['action'] : '', 'webhook' ) ? 'signing-secrets' : 'credentials';
		$_POST['ran_booster'] = $request;
		$this->last_dashboard = $dashboard;
		$this->last_url       = null;
		$this->last_held_row  = null;
		return array( $dashboard, $this->dispatcher( $dashboard, $resolved, new CoreAdminInteractionFacade() ) );
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array{kind: string, message: string, url: string}
	 */
	private function dispatch_profile( #[\SensitiveParameter] array $request, ?SecretsFile $secrets = null ): array {
		[ , $dispatcher ] = $this->prepare_post( $request, $secrets );
		$capture          = HtmxResponseCapture::capture( static fn () => $dispatcher->dispatch_post_requests() );
		$url              = $capture->header( 'HX-Redirect' ) ?? ( $capture->redirects[0] ?? null );
		self::assertTrue( $capture->terminated && is_string( $url ), 'Provider profile response was not captured.' );
		$this->last_url = $url;
		$parsed         = wp_parse_url( $url );
		parse_str( is_array( $parsed ) ? (string) ( $parsed['query'] ?? '' ) : '', $args );
		self::assertArrayNotHasKey( 'ran_booster_interaction_message', $args );
		$this->last_held_row = $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] ?? null;
		$held                = $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ]['message'] ?? '';
		unset( $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] );
		$kind = $args['ran_booster_interaction_outcome'] ?? '';
		self::assertIsString( $kind );
		return array(
			'kind'    => $kind,
			'message' => is_string( $held ) ? $held : '',
			'url'     => $url,
		);
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array{kind: string, message: string, url: string}
	 */
	private function dispatch_with_usage( #[\SensitiveParameter] array $request, int $count, ?int $updated = null, ?string $fail_on = null, ?string $lookup = null, ?string $winner = null, ?\Throwable $write_fail = null, ?RepositoryBranchCheckEvidenceStore $evidence = null ): array {
		$this->usage_db = $this->usage_database( $count, $updated, $fail_on );
		if ( null !== $lookup ) {
			$this->lookup = $this->lookup_store( $lookup, $winner, $write_fail );
		}
		$this->evidence = $evidence;
		return $this->dispatch_profile( $request );
	}

	/** @param array<string, mixed> $request */
	private function dispatch_native_failure( #[\SensitiveParameter] array $request, ?SecretsFile $secrets = null ): string {
		[ $dashboard, $dispatcher ] = $this->prepare_post( $request, $secrets );
		$capture                    = HtmxResponseCapture::capture( static fn () => $dispatcher->dispatch_post_requests() );
		self::assertSame( array( false, array(), 1 ), array( $capture->terminated, $capture->redirects, count( $dashboard->messages ) ) );
		$message = $dashboard->messages[0];
		self::assertIsArray( $message );
		self::assertSame( 'ran_booster_credentials_error', $message['code'] );
		self::assertIsString( $message['message'] );
		return $message['message'];
	}

	/** @param array<string, mixed> $request */
	private function dispatch_htmx_422( #[\SensitiveParameter] array $request, ?SecretsFile $secrets = null ): HtmxResponseCapture {
		[ , $dispatcher ]                 = $this->prepare_post( $request, $secrets );
		$action                           = is_string( $request['action'] ?? null ) ? $request['action'] : '';
		$_POST['_wpnonce']                = wp_create_nonce( ProviderProfileAdminController::nonce_action( $action, is_string( $request['provider'] ?? null ) ? $request['provider'] : 'fixture', is_string( $request['id'] ?? null ) ? $request['id'] : null ) );
		$_SERVER['HTTP_HX_REQUEST']       = 'true';
		$_SERVER['HTTP_HX_TARGET']        = 'ran-booster-provider-profile-region';
		$_POST['ran_booster_interaction'] = array(
			'operation' => 'core:' . $action,
			'target'    => ProviderProfileAdminController::TARGET_KEY,
		);
		try {
			$capture = HtmxResponseCapture::capture( static fn () => $dispatcher->dispatch_post_requests() );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'], $_POST['ran_booster_interaction'] );
		}
		self::assertSame( array( true, 422 ), array( $capture->terminated, $capture->status ) );
		return $capture;
	}

	/** @param array<string, mixed> $request */
	private function assert_unconfirmed_stages( #[\SensitiveParameter] array $request, string $expected_kind, string $id = 'credential_existing' ): void {
		[ , $dispatcher ] = $this->prepare_post( $request );
		self::assertFalse( HtmxResponseCapture::capture( static fn () => $dispatcher->dispatch_post_requests() )->terminated );
		$this->assert_pending_confirm( $expected_kind, $id );
	}

	/** @param array<string, mixed> $payload */
	private function invoke_controller_action( ProviderProfileAdminController $controller, string $action, #[\SensitiveParameter] array $payload, bool $htmx = false ): void {
		match ( $action ) {
			'save-public-lookup-profile' => $controller->manage_public_lookup_profile( $payload, $htmx ),
			'validate-access-profile'    => $controller->manage_credential_validation( $payload, $htmx ),
			default                      => $controller->manage_credential_profiles( $payload ),
		};
	}

	/** @return array<string, mixed> */
	private function single_credential_by_label( string $label ): array {
		$matches = array_values( array_filter( $this->secrets()->credential_profiles( 'fixture' ), static fn ( array $p ): bool => $label === $p['label'] ) );
		self::assertCount( 1, $matches );
		return $matches[0];
	}

	private function assert_pending_confirm( string $kind, string $id = 'credential_existing' ): void {
		self::assertSame(
			array(
				'kind' => $kind,
				'id'   => $id,
			),
			ProviderProfileAdminController::take_pending_confirm( 'fixture' )
		);
	}

	private function unconfigured_secrets( string $key_id ): SecretsFile {
		$policies        = new ProviderSecretPolicyCatalog();
		$this->providers = new ProviderRegistry( array( $this->provider() ), $policies );
		return new SecretsFile( null, array(), $policies, new InMemorySiteKeyStore( $key_id ) );
	}

	private function provisioner_mock( ?SecretsStorageProvisioningResult $status, ?SecretsStorageProvisioningResult $provision = null ): SecretsStorageProvisioner {
		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( null === $status ? self::never() : self::once() )->method( 'status' )->willReturn( $status ?? SecretsStorageProvisioningResult::setup_available( '' ) );
		$provisioner->expects( null === $provision ? self::never() : self::once() )->method( 'provision' )->willReturn( $provision ?? SecretsStorageProvisioningResult::setup_available( '' ) );
		return $provisioner;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private static function non_null( #[\SensitiveParameter] array $fields ): array {
		return array_filter( $fields, static fn ( mixed $v ): bool => null !== $v );
	}

	/** @return array<string, mixed> */
	private static function save_access( ?string $id = null, string $label = 'Deployment access', string $tenant = 'deployment', #[\SensitiveParameter] string $secret = 'secret-canary-access', ?string $expires_on = null, bool $self_destruct = false ): array {
		return self::non_null(
			array(
				'action'        => 'save-access-profile',
				'provider'      => 'fixture',
				'id'            => $id,
				'label'         => $label,
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => $tenant ),
				'secret'        => $secret,
				'expires_on'    => $expires_on,
				'self_destruct' => $self_destruct ? '1' : null,
			)
		);
	}

	/** @return array<string, mixed> */
	private static function edit_access( string $id = 'credential_existing', string $label = 'Existing credential', string $tenant = 'existing', #[\SensitiveParameter] string $secret = '', ?string $expires_on = null, bool $self_destruct = false ): array {
		return self::save_access( $id, $label, $tenant, $secret, $expires_on, $self_destruct );
	}

	/** @return array<string, mixed> */
	private static function del_access( string $id = 'credential_existing', ?string $replacement = null, bool $confirmed = true, bool $transfer = false ): array {
		return self::non_null(
			array(
				'action'                 => 'delete-access-profile',
				'provider'               => 'fixture',
				'id'                     => $id,
				'confirmed'              => $confirmed ? '1' : '0',
				'replacement_id'         => $replacement,
				'transfer_public_lookup' => $transfer ? '1' : null,
			)
		);
	}

	/** @return array<string, mixed> */
	private static function swap_req( string $id = 'credential_existing', string $replacement = 'credential_backup', bool $confirmed = true, bool $transfer = true ): array {
		return array(
			'action'                 => 'swap-access-profile',
			'provider'               => 'fixture',
			'id'                     => $id,
			'confirmed'              => $confirmed ? '1' : '0',
			'replacement_id'         => $replacement,
			'transfer_public_lookup' => $transfer ? '1' : '0',
		);
	}

	/** @return array<string, mixed> */
	private static function save_webhook( ?string $id = null, string $label = 'Owner hook', string $target = 'workspace', #[\SensitiveParameter] string $secret = 'secret-canary-webhook-secret-value' ): array {
		return self::non_null(
			array(
				'action'   => 'save-webhook-profile',
				'provider' => 'fixture',
				'id'       => $id,
				'label'    => $label,
				'scope'    => 'owner',
				'target'   => $target,
				'secret'   => $secret,
			)
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function req( string $action, #[\SensitiveParameter] array $overrides = array() ): array {
		return $overrides + match ( $action ) {
			'save-access-profile'    => self::save_access(),
			'delete-access-profile'  => self::del_access(),
			'swap-access-profile'    => self::swap_req(),
			'save-webhook-profile'   => self::save_webhook(),
			'delete-webhook-profile' => array(
				'action'    => 'delete-webhook-profile',
				'provider'  => 'fixture',
				'id'        => 'webhook_existing',
				'confirmed' => '1',
			),
			default                  => array(
				'action'   => $action,
				'provider' => 'fixture',
			),
		};
	}

	private function seed_credential( string $id, string $label, string $tenant = 'backup', #[\SensitiveParameter] string $secret = 'fixture-backup-access-secret' ): void {
		$this->secrets()->save_credential(
			'fixture',
			$id,
			array(
				'label'         => $label,
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => $tenant ),
			),
			$secret
		);
	}

	private function usage_database( int $count, ?int $update_result = null, ?string $fail_on = null ): CredentialUsageDatabase {
		$db                = new CredentialUsageDatabase();
		$db->count         = (string) $count;
		$db->update_result = $update_result ?? $db->update_result;
		$db->fail_query_on = $fail_on ?? $db->fail_query_on;
		$db->rows          = array_slice(
			array(
				(object) array(
					'type'    => '1',
					'package' => 'acme/plugin-one.php',
				),
				(object) array(
					'type'    => '2',
					'package' => 'acme-theme-two',
				),
			),
			0,
			$count
		);
		return $db;
	}

	private function lookup_store( ?string $current = null, ?string $concurrent_winner = null, ?\Throwable $write_failure = null ): InMemoryPublicRepositoryLookupProfileStore {
		$lookup = new InMemoryPublicRepositoryLookupProfileStore();
		if ( null !== $current ) {
			$lookup->set( 'fixture', $current );
		}
		if ( null !== $concurrent_winner ) {
			$lookup->after_fresh_read = static function () use ( $lookup, $concurrent_winner ): void {
				$lookup->profiles['fixture'] = $concurrent_winner;
			};
		}
		if ( null !== $write_failure ) {
			$lookup->before_write = static fn () => throw $write_failure;
		}
		return $lookup;
	}

	private function expect_single_profile_invalidation( string $provider, string $profile_id ): RepositoryBranchCheckEvidenceStore {
		$evidence = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::once() )->method( 'bump_profile_generation' )->with( $provider, $profile_id );
		$evidence->expects( self::never() )->method( 'bump_provider_generation' );
		return $evidence;
	}

	/** @param ((\Closure(string): CredentialValidationResult)|(\Closure(): CredentialValidationResult))|null $validate */
	private function use_checking_provider( ?\Closure $validate ): void {
		$this->secrets();
		$policies        = new ProviderSecretPolicyCatalog();
		$this->secrets   = SecretsFileTestFactory::create( $this->sidecar_path(), array(), $policies );
		$this->providers = new ProviderRegistry( array( $this->provider( validate: $validate ) ), $policies );
	}

	/** @return \ArrayObject<int, string> */
	private function recording_lock(): \ArrayObject {
		$events = new \ArrayObject();
		$lock   = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturnCallback(
			static function () use ( $events ): string {
				$events->append( 'lock' );
				return 'credential-fixture-lock';
			}
		);
		$lock->method( 'release' )->willReturnCallback(
			static function () use ( $events ): bool {
				$events->append( 'unlock' );
				return true;
			}
		);
		$this->updater_lock = $lock;
		return $events;
	}

	private function assert_secrets_lock_is_free(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock needs a native handle on the fixture's lock file.
		$handle = fopen( $this->sidecar_path() . '.lock', 'c' );
		self::assertIsResource( $handle );
		try {
			self::assertTrue( flock( $handle, LOCK_EX | LOCK_NB ) );
			flock( $handle, LOCK_UN );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the native handle opened above.
			fclose( $handle );
		}
	}

	private function land_on( string $url ): string {
		$parsed = wp_parse_url( $url );
		parse_str( is_array( $parsed ) ? (string) ( $parsed['query'] ?? '' ) : '', $query );
		$_GET                      = $query;
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'] );
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		( new CoreAdminInteractionFacade() )->prepare_pending_feedback();
		ob_start();
		foreach ( $GLOBALS['ran_booster_interaction_test_actions']['admin_notices'] ?? array() as $notice ) {
			$notice['callback']();
		}
		return (string) ob_get_clean();
	}

	private function observed_expiry(): InMemoryCredentialExpiryObservationStore {
		$secrets = $this->secrets();
		$store   = new InMemoryCredentialExpiryObservationStore();
		$store->read_material_tags_with( $secrets->credential_material_tag( ... ) );
		$store->record_provider_expiry( 'fixture', 'credential_existing', CredentialExpiryReport::known( '2026-09-10T12:00:00Z' ), '2026-08-08T12:00:00Z', $secrets->credential_material_tag( 'fixture', 'credential_existing' ) ?? '' );
		return $store;
	}

	private function seed_stored_profiles(): void {
		$this->seed_credential( 'credential_existing', 'Existing credential', 'existing', 'fixture-existing-access-secret' );
		$this->secrets()->save_webhook(
			'fixture',
			'webhook_existing',
			array(
				'label'        => 'Existing webhook',
				'scope'        => 'owner',
				'target'       => 'existing-workspace',
				'authority_id' => '',
				'origin'       => 'manual',
			),
			'fixture-existing-webhook-secret-value'
		);
	}

	/** @param (\Closure(string): CredentialValidationResult)|null $validate */
	private function provider( ?\Closure $validate = null ): RepositoryProvider {
		$code           = ProviderCode::parse( 'fixture' );
		$webhook_policy = $this->createStub( ProviderWebhookPolicy::class );
		$webhook_policy->method( 'get_provider' )->willReturn( $code );
		$webhook_policy->method( 'repository_target_matches' )->willReturnCallback( static fn ( string $target, string $locator ): bool => $target === $locator );
		$webhook_policy->method( 'normalize_webhook' )->willReturnCallback(
			static fn ( array $metadata, #[\SensitiveParameter] mixed $secret ): array => array(
				'label'        => (string) ( $metadata['label'] ?? '' ),
				'scope'        => (string) ( $metadata['scope'] ?? '' ),
				'target'       => (string) ( $metadata['target'] ?? '' ),
				'authority_id' => (string) ( $metadata['authority_id'] ?? '' ),
				'secret'       => (string) $secret,
			)
		);
		$provider = $this->createStubForIntersectionOfInterfaces( array_merge( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class, WebhookNormalizer::class ), null === $validate ? array() : array( CredentialValidator::class ) ) );
		if ( null !== $validate ) {
			$provider->method( 'validate_credential' )->willReturnCallback( $validate );
		}
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( $code, 'Fixture', 'https://example.test/', 'Owner', new ProviderAdminMetadata( array( new CredentialKindMetadata( 'api-key', 'API key', 'API key', '', array( new CredentialFieldMetadata( 'tenant', 'Tenant', 'text', true ) ) ) ), array( new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner' ) ) ) ) );
		$provider->method( 'get_credential_policy' )->willReturn( new ExternalFixtureCredentialPolicy( $code ) );
		$provider->method( 'get_webhook_policy' )->willReturn( $webhook_policy );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		return $provider;
	}

	public function test_htmx_multi_field_422_emits_oob_validity_slots_without_echoing_form_or_secret(): void {
		$secrets                    = $this->secrets();
		$controller                 = $this->controller( $this->createStub( Dashboard::class ), $secrets );
		$canary                     = 'ghp_CanaryNeverEcho1234567890abcdef';
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-access-profile', 'fixture' ) );
		try {
			$capture = HtmxResponseCapture::capture(
				static function () use ( $controller, $canary ): void {
					$controller->manage_credential_profiles(
						self::save_access( label: '', tenant: '', secret: $canary )
					);
				}
			);
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'], $_POST['_wpnonce'] );
		}

		self::assertSame( 422, $capture->status );
		self::assertSame( 'no-store, no-cache, must-revalidate, max-age=0', $capture->header( 'Cache-Control' ) );
		self::assertSame( '#ran-booster-access-profile-error', $capture->header( 'HX-Retarget' ) );
		self::assertStringContainsString( 'data-ran-booster-validation-summary="1"', $capture->body );
		self::assertStringContainsString( 'id="ran-booster-access-label-error"', $capture->body );
		self::assertStringContainsString( 'id="ran-booster-access-config-tenant-error"', $capture->body );
		self::assertStringContainsString( 'hx-swap-oob="outerHTML"', $capture->body );
		self::assertStringNotContainsString( '<form', $capture->body );
		self::assertStringNotContainsString( $canary, $capture->body );
	}

	public function test_modal_fragment_manual_setup_resolves_target_and_is_read_only_without_credential_authority(): void {
		$secrets = $this->secrets();
		$secrets->save_webhook(
			ProviderCode::parse( 'fixture' ),
			null,
			array(
				'label'        => 'Repo hook',
				'scope'        => 'repository',
				'target'       => 'acme/repo',
				'authority_id' => '101',
				'origin'       => 'manual',
			),
			str_repeat( 'r', 40 )
		);
		$secrets->save_webhook(
			ProviderCode::parse( 'fixture' ),
			null,
			array(
				'label'        => 'Owner hook',
				'scope'        => 'owner',
				'target'       => 'acme',
				'authority_id' => '',
				'origin'       => 'manual',
			),
			str_repeat( 'o', 40 )
		);
		$package = $this->createStub( Package::class );
		$package->method( 'get_provider_code' )->willReturn( 'fixture' );
		$package->method( 'get_provider_repository_id' )->willReturn( '101' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'fixture', 'acme/repo', '101', 'main' ) );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'get_credential_id' )->willReturn( '' );
		$package->method( 'get_identifier' )->willReturn( 'acme-repo/acme-repo.php' );
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( $package ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$readiness      = new WebhookReadiness(
			$plugins,
			$themes,
			$secrets,
			$this->createStub( Database::class ),
			can_manage: static fn (): bool => \current_user_can( 'manage_options' ),
			endpoint: static fn (): string => 'https://site.example/wp-json/ran-booster/v1/webhook',
			state: $this->webhook_state,
			secrets_storage: $this->provisioner
		);
		$code           = ProviderCode::parse( 'fixture' );
		$webhook_policy = $this->createStub( ProviderWebhookPolicy::class );
		$webhook_policy->method( 'get_provider' )->willReturn( $code );
		$webhook_policy->method( 'repository_target_matches' )->willReturnCallback( static fn ( string $left, string $right ): bool => strtolower( $left ) === strtolower( $right ) );
		$setup           = new ProviderSetupMetadata(
			'Create a token.',
			array(
				array(
					'label' => 'Tokens',
					'url'   => 'https://docs.example.com/tokens',
				),
			),
			'Repository settings -> Webhooks',
			'Just the push event',
			'https://docs.example.com/webhooks',
			'https://docs.example.com/deliveries'
		);
		$manual_provider = $this->createStubForIntersectionOfInterfaces( array( RepositoryProvider::class, ProviderCredentialPolicySupplier::class, WebhookNormalizer::class ) );
		$manual_provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( $code, 'Fixture', 'https://example.test/', 'Owner', new ProviderAdminMetadata( array(), array( new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner' ), new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository' ) ), $setup ) ) );
		$manual_provider->method( 'get_credential_policy' )->willReturn( new ExternalFixtureCredentialPolicy( $code ) );
		$manual_provider->method( 'get_webhook_policy' )->willReturn( $webhook_policy );
		self::assertInstanceOf( RepositoryProvider::class, $manual_provider );
		$controller = $this->controller( $this->createStub( Dashboard::class ), $secrets, webhook_readiness: $readiness, providers: new ProviderRegistry( array( $manual_provider ) ) );
		$nonce      = wp_create_nonce( ProviderProfileAdminController::modal_nonce_action( 'fixture' ) );

		$prev_file_mods = $GLOBALS['ran_booster_package_mutation_guard_file_mods'] ?? null;

		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_test_capabilities']                = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		try {
			// Unresolved repository_id returns 404.
			self::assertSame(
				404,
				$controller->modal_fragment_response(
					array(
						'provider'      => 'fixture',
						'_wpnonce'      => $nonce,
						'modal'         => 'manual-setup',
						'repository_id' => '999',
					),
					'GET',
					true
				)['status']
			);

			// With CredentialAuthority: resolves repository_id -> locator and matches both repo-scoped and owner-scoped secrets.
			$rw = $controller->modal_fragment_response(
				array(
					'provider'      => 'fixture',
					'_wpnonce'      => $nonce,
					'modal'         => 'manual-setup',
					'repository_id' => '101',
				),
				'GET',
				true
			);
			self::assertSame( 200, $rw['status'] );
			self::assertStringContainsString( 'id="ran-booster-manual-webhook-secret-form"', $rw['html'] );
			self::assertStringContainsString( 'hx-history="false"', $rw['html'] );
			self::assertStringContainsString( 'Repo hook (Repository)', $rw['html'] );
			self::assertStringContainsString( 'Owner hook (Owner)', $rw['html'] );
			self::assertStringContainsString( 'Just the push event', $rw['html'] );
			self::assertStringContainsString( 'value="acme/repo"', $rw['html'] );

			// Without CredentialAuthority: read-only 200 with NO_STORE_HEADERS, zero <form>, and zero saved secret labels.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
			);

			$ro = $controller->modal_fragment_response(
				array(
					'provider'      => 'fixture',
					'_wpnonce'      => $nonce,
					'modal'         => 'manual-setup',
					'repository_id' => '101',
				),
				'GET',
				true
			);
			self::assertSame( 200, $ro['status'] );
			self::assertSame( 'no-store, no-cache, must-revalidate, max-age=0', $ro['headers']['Cache-Control'] ?? null );
			self::assertSame( 'no-cache', $ro['headers']['Pragma'] ?? null );
			self::assertStringContainsString( 'data-provider-modal="manual-setup"', $ro['html'] );
			self::assertStringContainsString( 'hx-history="false"', $ro['html'] );
			self::assertStringContainsString( 'https://site.example/wp-json/ran-booster/v1/webhook', $ro['html'] );
			self::assertStringNotContainsString( '<form', $ro['html'] );
			self::assertStringNotContainsString( 'Repo hook', $ro['html'] );
			self::assertStringNotContainsString( 'Owner hook', $ro['html'] );

			self::assertSame(
				400,
				$controller->modal_fragment_response(
					array(
						'provider' => 'fixture',
						'_wpnonce' => $nonce,
						'modal'    => 'manual-setup',
					),
					'GET',
					true
				)['status']
			);
			self::assertSame(
				403,
				$controller->modal_fragment_response(
					array(
						'provider' => 'fixture',
						'_wpnonce' => $nonce,
						'modal'    => 'access',
					),
					'GET',
					true
				)['status']
			);
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			if ( null === $prev_file_mods ) {
				unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'] );
			} else {
				$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = $prev_file_mods;
			}
		}
	}

	private function controller( Dashboard $dashboard, SecretsFile $secrets, ?CoreAdminInteractionFacade $interaction = null, ?ManagedPackageWebhookAuthorityResolver $webhook_authority = null, ?CredentialUsageReader $usage = null, ?WebhookReadiness $webhook_readiness = null, ?ProviderRegistry $providers = null ): ProviderProfileAdminController {
		return new class( $dashboard, $providers ?? $this->providers, $secrets, $webhook_authority ?? new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ), $this->updater_lock, $usage ?? new CredentialUsageReader( $this->usage_db ?? new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) ), $this->lookup ?? new InMemoryPublicRepositoryLookupProfileStore(), $this->expiry ?? new InMemoryCredentialExpiryObservationStore(), $interaction, $this->evidence ?? $this->createStub( RepositoryBranchCheckEvidenceStore::class ), $this->activity, $this->provisioner, $this->webhook_state, $webhook_readiness ) extends ProviderProfileAdminController {
			protected function emit_htmx_status( int $status ): void {
				HtmxResponseCapture::active()?->record_status( $status );
			}
			protected function emit_htmx_header( string $name, string $value ): void {
				HtmxResponseCapture::active()?->record_header( $name . ': ' . $value );
			}
			protected function terminate_htmx_response(): never {
				throw new \RAN\Tests\Support\HtmxResponseCaptured( 'HTTP response terminated.' );
			}
		};
	}

	private function htmx_terminating_controller( Dashboard $dashboard, SecretsFile $secrets ): ProviderProfileAdminController {
		return new class( $dashboard, $this->providers, $secrets, new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ), $this->updater_lock, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) ), new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore(), null, $this->createStub( RepositoryBranchCheckEvidenceStore::class ) ) extends ProviderProfileAdminController {
			protected function emit_htmx_status( int $status ): void {
				HtmxResponseCapture::active()?->record_status( $status );
			}
			protected function emit_htmx_header( string $name, string $value ): void {
				HtmxResponseCapture::active()?->record_header( $name . ': ' . $value );
			}
			protected function terminate_htmx_response(): never {
				throw new \RuntimeException( 'HTMX_EXPIRED_TERMINATED' );
			}
		};
	}

	private function dispatcher( Dashboard $dashboard, SecretsFile $secrets, CoreAdminInteractionFacade $interaction ): Dispatcher {
		$plugins           = $this->createStub( PluginRepository::class );
		$themes            = $this->createStub( ThemeRepository::class );
		$webhook_authority = new ManagedPackageWebhookAuthorityResolver( $plugins, $themes );
		$usage             = new CredentialUsageReader( $this->usage_db ?? new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) );
		return new Dispatcher( $dashboard, $this->providers, $secrets, $webhook_authority, new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $this->providers ), plugins: $plugins, themes: $themes, providers: $this->providers ), $this->updater_lock, credential_usage: $usage, public_lookup_profiles: $this->lookup ?? new InMemoryPublicRepositoryLookupProfileStore(), expiry_observations: $this->expiry ?? new InMemoryCredentialExpiryObservationStore(), secrets_storage: $this->provisioner, provider_profile_interaction: $this->controller( $dashboard, $secrets, $interaction, $webhook_authority, $usage ) );
	}
}
