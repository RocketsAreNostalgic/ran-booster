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
use RAN\Admin\Interaction\{CoreAdminInteractionFacade, SignedAdminInteractionFlow, SignedAdminInteractionRequest};
use RAN\Deployment\{DeploymentPolicy, RepositoryBranchCheckEvidenceStore};
use RAN\RepositoryProvider\{CredentialExpiryReport, CredentialValidationResult, CredentialValidator, InvalidCredentialInput, ProviderCode, ProviderCredentialPolicySupplier, ProviderFailure, ProviderMetadata, ProviderRegistry, ProviderSecretPolicyCatalog, ProviderWebhookPolicy, RepositoryProvider, WebhookNormalizer};
use RAN\RepositoryProvider\Admin\{CredentialFieldMetadata, CredentialKindMetadata, ProviderAdminMetadata, WebhookScopeMetadata};
use RAN\Secrets\{SecretsFile, SecretsStorageProvisioner, SecretsStorageProvisioningResult, SecretsStorageUnavailable};
use RAN\Storage\{CredentialUsageReader, Database, PluginRepository, ThemeRepository};
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\Secrets\{InMemorySiteKeyStore, SecretsFileTestFactory};
use RAN\Tests\Support\{AssertsExceptions, AssertsMarkupStrings, CapturesBoosterLog, CredentialUsageDatabase, HtmxResponseCapture, InMemoryCredentialExpiryObservationStore, InMemoryPublicRepositoryLookupProfileStore};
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

	/** @var array<string, string> */
	private const STORAGE_MUTATION_METHODS = array(
		'save-access-profile'    => 'save_credential',
		'delete-access-profile'  => 'delete_credential',
		'save-webhook-profile'   => 'save_webhook',
		'delete-webhook-profile' => 'delete_webhook',
	);

	private ?string $path         = null;
	private ?SecretsFile $secrets = null;
	private ProviderSecretPolicyCatalog $policies;
	private ProviderRegistry $providers;
	private WordPressUpdaterLock $updater_lock;
	private ?InMemoryPublicRepositoryLookupProfileStore $lookup    = null;
	private ?InMemoryCredentialExpiryObservationStore $expiry      = null;
	private ?RepositoryBranchCheckEvidenceStore $evidence          = null;
	private ?PluginRepository $plugins                             = null;
	private ?ThemeRepository $themes                               = null;
	private ?ActivityStore $activity                               = null;
	private ?CredentialUsageDatabase $usage_db                     = null;
	private ?SecretsStorageProvisioner $provisioner                = null;
	private ?WebhookStateStore $webhook_state                      = null;
	private mixed $previous_database                               = null;
	private bool $had_database                                     = false;
	private bool $replaced_database                                = false;
	private ?CapturingProfileDashboard $last_dashboard             = null;
	private ?CapturingProviderProfileInteraction $last_interaction = null;
	/** @var list<string> */
	private array $temp_dirs = array();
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
		$this->last_interaction    = null;
		$this->replaced_database   = false;
		$this->reset_overrides();

		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_checks']      = array();
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = true;

		$this->policies     = new ProviderSecretPolicyCatalog();
		$this->providers    = new ProviderRegistry( array( $this->provider() ), $this->policies );
		$this->updater_lock = $this->allowing_updater_lock();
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
		$this->clear_htmx_request();
		unset(
			$_SERVER['REQUEST_METHOD'],
			$GLOBALS['ran_booster_interaction_test_actions'],
			$GLOBALS['ran_booster_interaction_test_nonce_tick'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_nonce_checks'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_nonce_valid'],
			$GLOBALS['ran_booster_repository_admin_translations'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods']
		);
		foreach ( $this->temp_sidecars as $sidecar ) {
			InMemorySiteKeyStore::reset( $sidecar );
		}
		$this->temp_sidecars = array();
		foreach ( array_reverse( $this->temp_dirs ) as $dir ) {
			self::remove_tree( $dir );
		}
		$this->temp_dirs = array();
	}

	// -------------------------------------------------------------------------
	// Security & Fail-Closed Gates
	// -------------------------------------------------------------------------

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

		// 1. Non-POST requests fail closed on both dispatcher and direct controller before capability/nonce/secret checks.
		$secrets                   = $this->secret_blocking_mock();
		$dashboard                 = $this->dashboard( $secrets );
		$interaction               = new CapturingProviderProfileInteraction();
		$this->lookup              = $this->lookup_store( 'credential_existing' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST['ran_booster']      = $payload;
		$this->dispatcher( $dashboard, $secrets, $interaction )->dispatch_post_requests();
		self::assertSame( array( 0, null, array( 'fixture' => 'credential_existing' ) ), array( $dashboard->add_message_calls, $interaction->response, $this->lookup->profiles ) );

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
			$cap_secrets                                   = $this->secret_blocking_mock();
			$dispatcher                                    = $this->dispatcher( $this->dashboard( $cap_secrets ), $cap_secrets, new CapturingProviderProfileInteraction() );
			self::assert_throws( \RuntimeException::class, static fn () => HtmxResponseCapture::capture( static fn () => $dispatcher->dispatch_post_requests() ), 'Unauthorized action must terminate.', $denial );
			self::assertSame( 'manage_options' === $missing ? array( 'manage_options' ) : array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		}

		// 3. Invalid nonce stops at the action's exact nonce name before reading secrets.
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = false;
		$nonce_secrets                                 = $this->secret_blocking_mock();
		$nonce_dispatcher                              = $this->dispatcher( $this->dashboard( $nonce_secrets ), $nonce_secrets, new CapturingProviderProfileInteraction() );
		self::assert_throws( \RuntimeException::class, static fn () => HtmxResponseCapture::capture( static fn () => $nonce_dispatcher->dispatch_post_requests() ), 'Invalid nonce must terminate.', 'Invalid nonce.' );
		$expected_nonce = 'save-public-lookup-profile' === $action
			? ProviderProfileAdminController::public_lookup_nonce_action( 'fixture' )
			: ProviderProfileAdminController::nonce_action( $action, 'fixture', 'credential_existing' );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( $expected_nonce ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	#[TestWith( array( 'save-access-profile', 'ran-booster-access-profile-error' ), 'save access' )]
	#[TestWith( array( 'save-public-lookup-profile', 'ran-booster-public-lookup-profile-error' ), 'save public lookup' )]
	#[TestWith( array( 'validate-access-profile', 'ran-booster-credential-validation-error-credential_existing' ), 'validate access' )]
	public function test_htmx_expired_nonce_names_expired_session_while_capability_failure_keeps_permission_denial( string $action, string $expected_region ): void {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'credential_profiles' );
		$secrets->expects( self::never() )->method( 'save_credential' );

		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$_POST['_wpnonce']          = 'expired-nonce';
		$payload                    = array(
			'action'   => $action,
			'provider' => 'fixture',
			'id'       => 'credential_existing',
		);
		$_POST['ran_booster']       = $payload;
		$controller                 = $this->htmx_controller( $this->dashboard( $secrets ), $secrets, 'HTMX_EXPIRED_TERMINATED' );
		$invoke                     = fn () => $this->invoke_controller_action( $controller, $action, $payload, true );

		ob_start();
		try {
			self::assert_throws( \RuntimeException::class, $invoke, 'Expired HTMX nonce must terminate.', 'HTMX_EXPIRED_TERMINATED' );
		} finally {
			$body = (string) ob_get_clean();
		}

		self::assertSame( 422, $controller->captured_status );
		self::assert_contains_all( $body, array( 'id="' . $expected_region . '"', 'Your session expired. Reload the page and try again.' ) );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		if ( 'validate-access-profile' !== $action ) {
			self::assertSame( array( '#' . $expected_region, 'unset', 'outerHTML' ), array( $controller->captured_headers['HX-Retarget'] ?? null, $controller->captured_headers['HX-Reselect'] ?? null, $controller->captured_headers['HX-Reswap'] ?? null ) );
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
		$request      = self::req( $action );

		if ( 'save-access-profile' === $action ) {
			self::assertSame( $expected, $this->dispatch_native_failure( $request ) );
		} else {
			$response = $this->dispatch_profile( $request );
			self::assertSame( array( 0, 'validation_failure', $expected ), array( $this->last_dashboard()->add_message_calls, $response->kind, $response->feedback_message ) );
		}
		self::assertSame( $before_bytes, $this->sidecar_bytes() );
		self::assertSame( $before, array( $secrets->credential_profiles( 'fixture' ), $secrets->webhook_profiles( 'fixture' ) ) );
	}

	public function test_replace_with_require_secret_rejects_blank_secret_and_never_reports_saved(): void {
		$secrets       = $this->secrets();
		$before_secret = $secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null;
		$message       = $this->dispatch_native_failure(
			self::req(
				'save-access-profile',
				array(
					'id'             => 'credential_existing',
					'label'          => 'Attempted label change',
					'configuration'  => array( 'tenant' => 'existing' ),
					'secret'         => '   ',
					'require_secret' => '1',
				)
			)
		);

		self::assertSame( 'Enter a new credential secret to replace the saved one.', $message );
		self::assertSame( 'Existing credential', $secrets->credential_profiles( 'fixture' )['credential_existing']['label'] );
		self::assertSame( $before_secret, $secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null );
	}

	public function test_install_return_sets_credential_saved_on_add_and_preserves_access_on_replace_for_htmx_and_native(): void {
		$dashboard  = $this->dashboard();
		$controller = $this->htmx_controller( $dashboard, $this->secrets(), 'INSTALL_RETURN_TERMINATED' );
		$run_return = function ( string $page, string $repository, #[\SensitiveParameter] string $secret, array $extra = array(), bool $replace = false ) use ( $controller ): string {
			$defaults = array(
				'secret'            => $secret,
				'return_page'       => $page,
				'return_repository' => $repository,
			) + ( $replace ? array(
				'id'             => 'credential_existing',
				'label'          => 'Existing credential',
				'configuration'  => array( 'tenant' => 'existing' ),
				'require_secret' => '1',
			) : array() );
			$controller->reset_captured();
			$_POST['_wpnonce']          = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-access-profile', 'fixture', $replace ? 'credential_existing' : null ) );
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
			$_GET['view']               = 'credentials';
			self::assert_throws( \RuntimeException::class, fn () => $controller->manage_credential_profiles( self::req( 'save-access-profile', $extra + $defaults ) ), 'Expected HTMX install return.', 'INSTALL_RETURN_TERMINATED' );
			return $controller->captured_headers['HX-Redirect'] ?? '';
		};

		// 1. Add sets credential_saved; replace sets return_mode=replace without credential_saved; connect/relink survive while traversal drops.
		$cases = array(
			array( 'ran-booster-plugins-create', 'acme/private-plugin', 'new-secret-canary', array( 'label' => 'Added from lookup' ), false, array( 'page=ran-booster-plugins-create', 'credential_saved=', 'retry_lookup=1' ), array( 'return_mode=replace', 'new-secret-canary' ) ),
			array( 'ran-booster-themes-create', 'acme/public-theme', 'replaced-secret-canary', array(), true, array( 'page=ran-booster-themes-create', 'return_mode=replace', 'retry_lookup=1' ), array( 'credential_saved=', 'replaced-secret-canary' ) ),
			array(
				'ran-booster-plugins-create',
				'acme/private-plugin',
				'connect-secret-canary',
				array(
					'label'          => 'Added for connect',
					'return_connect' => 'acme-plugin/acme-plugin.php',
				),
				false,
				array( 'connect=acme-plugin%2Facme-plugin.php', 'repository=acme%2Fprivate-plugin' ),
				array( 'connect-secret-canary' ),
			),
			array( 'ran-booster-themes-create', 'acme/private-theme', 'relink-secret-canary', array( 'return_relink' => 'acme-theme' ), true, array( 'relink=acme-theme', 'return_mode=replace' ), array( 'credential_saved=', 'relink-secret-canary' ) ),
			array( 'ran-booster-plugins-create', 'acme/private-plugin', 'invalid-target-canary', array( 'return_connect' => '../evil.php' ), true, array( 'return_mode=replace' ), array( 'connect=', 'relink=', 'invalid-target-canary' ) ),
		);
		foreach ( $cases as [ $page, $repo, $secret, $extra, $replace, $must_have, $must_omit ] ) {
			$redirect = $run_return( $page, $repo, $secret, $extra, $replace );
			self::assertSame( 200, $controller->captured_status );
			self::assert_contains_all( $redirect, $must_have );
			self::assert_omits_all( $redirect, $must_omit );
		}
		unset( $_SERVER['HTTP_HX_REQUEST'] );

		// 2. Dashboard::get_plugins_create() omits return_credential_id whenever return_mode=replace.
		$_GET = array(
			'credential_saved' => 'credential_existing',
			'return_mode'      => 'replace',
		);
		try {
			$replace_view = $dashboard->get_plugins_create();
			self::assertSame( '', is_array( $replace_view ) ? ( $replace_view['return_credential_id'] ?? '' ) : null );
			unset( $_GET['return_mode'] );
			$add_view = $dashboard->get_plugins_create();
			self::assertSame( 'credential_existing', is_array( $add_view ) ? ( $add_view['return_credential_id'] ?? null ) : null );
		} finally {
			$_GET = array();
		}
		self::assertSame( array( 0, 0 ), array( $dashboard->add_message_calls, $dashboard->add_failure_message_calls ) );
	}

	#[TestWith( array( 'delete-access-profile', false ), 'delete, no JavaScript' )]
	#[TestWith( array( 'delete-access-profile', true ), 'delete, enhanced' )]
	#[TestWith( array( 'save-access-profile', true ), 'save, enhanced' )]
	public function test_a_lock_refusal_names_its_owner_with_the_release_form_on_the_landing_page( string $action, bool $enhanced ): void {
		$token        = $this->hold_updater_lock();
		$lock_request = 'delete-access-profile' === $action
			? self::req( 'delete-access-profile' )
			: self::req(
				'save-access-profile',
				array(
					'label'  => 'Refused credential',
					'secret' => 'secret-canary-lock-refusal',
				)
			);
		if ( $enhanced ) {
			$this->enable_htmx_interaction( $action, 'fixture', is_string( $lock_request['id'] ?? null ) ? $lock_request['id'] : null );
		}

		$response    = $this->dispatch_profile( $lock_request );
		$interaction = $this->last_interaction;
		self::assertNotNull( $interaction );
		self::assertSame( array( 0, 1, array( null, $token ) ), array( $this->last_dashboard()->add_message_calls, $this->last_dashboard()->add_failure_message_calls, $this->last_dashboard()->refusing_lock_owners ) );
		self::assertSame( array( 'unexpected_failure', $enhanced, null, '', $enhanced ? 500 : null ), array( $response->kind, $interaction->enhanced_redirect, $interaction->retarget, $interaction->body, $interaction->status ) );
		self::assertArrayHasKey( 'credential_existing', $this->secrets()->credential_profiles( 'fixture' ) );
		self::assertStringContainsString( 'ran_booster_interaction_lock=' . rawurlencode( $token ), (string) $interaction->url );
		self::assertStringNotContainsString( 'secret-canary', (string) $interaction->url );

		$GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] = $interaction->held_row;
		$landing = $this->land_on( (string) $interaction->url );
		self::assert_contains_all(
			$landing,
			array(
				'We could not complete that request. Please try again.',
				'id="ran-booster-updater-lock-owner"',
				'name="_wpnonce" value="ran-booster-release-updater-lock|' . $token . '"',
				'name="ran_booster[action]" value="release-updater-lock"',
				'name="ran_booster[lock_token]" value="' . $token . '"',
				'name="ran_booster[confirm_stopped]" value="1" required',
			)
		);
		self::assertStringNotContainsString( 'secret-canary', $landing );
		self::assertNull( WordPressUpdaterLock::take_refusal() );
	}

	public function test_a_lock_owner_renders_only_from_an_intact_marker_while_that_token_holds_the_lock(): void {
		$token = $this->hold_updater_lock();
		$this->dispatch_profile( self::req( 'delete-access-profile' ) );
		$url      = (string) $this->last_interaction?->url;
		$other    = time() . '.' . str_repeat( '7', 27 );
		$lock_arg = 'ran_booster_interaction_lock=' . rawurlencode( $token );
		self::assertNotSame( $token, $other );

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
		$this->dispatch_profile( self::req( 'delete-access-profile', array( 'id' => 'missing_profile' ) ) );
		$tokenless = (string) $this->last_interaction?->url;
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

	public function test_replace_token_refuses_deleted_cross_provider_or_constant_credential_without_recreating_it(): void {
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
			$message = $this->dispatch_native_failure(
				self::req(
					'save-access-profile',
					array(
						'id'             => $refused_id,
						'label'          => 'Attempted hijack',
						'configuration'  => array( 'tenant' => 'old' ),
						'secret'         => 'new-replacement-secret-value',
						'require_secret' => '1',
					)
				)
			);
			self::assertSame( 'That repository credential is no longer available to replace. Reload the page and choose a saved credential.', $message );
			self::assertArrayNotHasKey( $refused_id, $secrets->credential_profiles( 'fixture' ) );
		}
	}

	public function test_credential_deletion_records_activity_and_secret_free_logs_on_success_and_failure(): void {
		$connection                              = new ActivityConnection();
		$this->activity                          = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->start_log_capture();

		self::assertSame( 'success', $this->dispatch_profile( self::req( 'delete-access-profile' ) )->kind );
		self::assertSame( 'validation_failure', $this->dispatch_profile( self::req( 'delete-access-profile' ) )->kind );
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
		$this->webhook_state = $state;
		$state->record_verified( 'fixture', '101', '2026-09-01T00:00:00Z', 'webhook_existing' );
		$state->record_verified( 'fixture', '303', '2026-09-01T00:00:00Z', 'other_hook' );
		$save = self::req(
			'save-webhook-profile',
			array(
				'id'     => 'webhook_existing',
				'label'  => 'Renamed hook',
				'target' => 'existing-workspace',
				'secret' => '',
			)
		);

		self::assertSame( 'success', $this->dispatch_profile( $save )->kind );
		self::assertSame( '2026-09-01T00:00:00Z', $state->find( 'fixture', '101' )['last_verified_at'] ?? null );

		$save['secret'] = 'rotated-webhook-secret-value-0123456789abcdef';
		self::assertSame( 'success', $this->dispatch_profile( $save )->kind );
		self::assertNull( $state->find( 'fixture', '101' ) );
		self::assertSame( 'other_hook', $state->find( 'fixture', '303' )['last_verified_secret_id'] ?? null );

		$state->record_verified( 'fixture', '101', '2026-09-02T00:00:00Z', 'webhook_existing' );
		self::assertSame( 'success', $this->dispatch_profile( self::req( 'delete-webhook-profile' ) )->kind );
		self::assertNull( $state->find( 'fixture', '101' ) );
	}

	// -------------------------------------------------------------------------
	// Pre-Save Validation Ordering & Expiry / Automatic-Removal Invariants
	// -------------------------------------------------------------------------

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
			'transient exception'   => array(
				'new',
				static function (): CredentialValidationResult {
					throw new \RuntimeException( 'Authorization: Bearer confidential-fixture-secret' );
				},
				'warning',
				'Repository credential saved. Booster could not check it with the Git provider. Use Validate to try again.',
				null,
				'failed',
			),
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
			$error        = $this->dispatch_native_failure(
				self::req(
					'save-access-profile',
					array(
						'id'     => 'reject_replace' === $mode ? 'credential_existing' : '',
						'secret' => 'rejected-secret-canary',
					)
				)
			);
			self::assertSame( array( $expected_message, array( 'secret' => $expected_message ), array( 'check' ), $before_bytes ), array( $error, ProviderProfileAdminController::take_field_errors( 'fixture' ), $events->getArrayCopy(), $this->sidecar_bytes() ) );
			self::assertSame( 'fixture-existing-access-secret', $this->secrets()->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null );
			$completion = end( $database->prepared );
			self::assertIsArray( $completion );
			self::assertSame( array( 'rejected', 'credential.invalid' ), array_slice( $completion['args'], 0, 2 ) );
			return;
		}

		$is_replace   = 'replace' === $mode;
		$this->expiry = $is_replace ? $this->observed_expiry() : new InMemoryCredentialExpiryObservationStore();
		$before_tag   = $is_replace ? $this->secrets()->credential_material_tag( 'fixture', 'credential_existing' ) : null;
		$request      = $is_replace
			? self::req(
				'save-access-profile',
				array(
					'id'            => 'credential_existing',
					'label'         => 'Replacement credential',
					'configuration' => array( 'tenant' => 'existing' ),
					'secret'        => 'replacement-secret-canary',
					'expires_on'    => '',
				)
			)
			: self::req( 'save-access-profile' );

		$response = $this->dispatch_profile( $request );
		self::assertSame( array( 0, $expected_kind, $expected_message, array( 'check', 'lock', 'unlock' ), array( 'temporary' ) ), array( $this->last_dashboard()->add_failure_message_calls, $response->kind, $response->feedback_message, $events->getArrayCopy(), $checked ) );
		$saved_id = $is_replace ? 'credential_existing' : $this->single_credential_by_label( 'Deployment access' )['id'];
		self::assertNotSame( $before_tag, $this->secrets()->credential_material_tag( 'fixture', $saved_id ) );
		self::assertSame( $expected_expiry, $this->expiry->get( 'fixture', $saved_id )['provider_expires_at'] ?? null );
		self::assertSame( 'credential.validate', $database->inserted[0]['operation'] ?? null );
		$completion = end( $database->prepared );
		self::assertIsArray( $completion );
		self::assertSame( $expected_activity_status, $completion['args'][0] );
		self::assert_omits_all( implode( "\n", $this->captured_log_lines() ) . $response->feedback_message, array( 'confidential', 'secret-canary-access', 'replacement-secret-canary' ) );
	}

	public function test_metadata_only_edits_skip_pre_save_validation_and_preserve_expiry_and_self_destruct_invariants(): void {
		$calls = 0;
		$this->use_checking_provider(
			static function () use ( &$calls ): CredentialValidationResult {
				++$calls;
				return CredentialValidationResult::valid();
			}
		);
		$edit = static fn ( array $overrides ): array => self::req(
			'save-access-profile',
			$overrides + array(
				'id'            => 'credential_existing',
				'label'         => 'Existing credential',
				'configuration' => array( 'tenant' => 'existing' ),
				'secret'        => '',
			)
		);

		// 1. Metadata-only edits never call validate_credential() and keep stored secret.
		foreach ( array(
			array( array( 'label' => 'Renamed credential' ), 'Repository credential saved.' ),
			array(
				array(
					'expires_on'    => '2027-08-01',
					'self_destruct' => '1',
				),
				'Repository credential saved with automatic removal enabled.',
			),
			array(
				array(
					'label'  => 'Another label',
					'secret' => '   ',
				),
				'Repository credential saved.',
			),
		) as [ $changes, $expected_message ] ) {
			$this->expiry = new InMemoryCredentialExpiryObservationStore();
			$response     = $this->dispatch_profile( $edit( $changes ) );
			self::assertSame( array( 'success', $expected_message ), array( $response->kind, $response->feedback_message ) );
		}
		self::assertSame( array( 0, 'fixture-existing-access-secret' ), array( $calls, $this->secrets()->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null ) );

		// 2. Past UTC removal date is rejected on expires_on without overwriting existing label or secret.
		$past_error = 'The automatic removal date must be today or a future date (UTC).';
		$past_edit  = $edit(
			array(
				'label'          => 'Replaced label',
				'secret'         => 'replacement-secret-must-not-write',
				'require_secret' => '1',
				'expires_on'     => gmdate( 'Y-m-d', time() - 86400 ),
				'self_destruct'  => '1',
			)
		);
		self::assertSame( $past_error, $this->dispatch_native_failure( $past_edit ) );
		self::assertSame( array( 'expires_on' => $past_error ), ProviderProfileAdminController::take_field_errors( 'fixture' ) );
		$stored = $this->secrets()->credential_material( 'fixture', 'credential_existing' );
		self::assertSame( array( 'Another label', 'fixture-existing-access-secret' ), array( $stored['label'] ?? null, $stored['secret'] ?? null ) );

		// 3. Known provider expiry rejects later date; matching fallback does not become manual.
		$observed     = $this->observed_expiry();
		$this->expiry = $observed;
		$later_edit   = $edit(
			array(
				'label'      => 'Changed label',
				'expires_on' => '2026-09-11',
			)
		);
		self::assertSame( 'The expiry / removal date cannot be later than the expiry reported by the Git provider.', $this->dispatch_native_failure( $later_edit ) );
		self::assertSame( 'Another label', $this->secrets()->credential_profiles( 'fixture' )['credential_existing']['label'] );
		self::assertSame( 'success', $this->dispatch_profile( $edit( array( 'expires_on' => '2026-09-10' ) ) )->kind );
		self::assertArrayNotHasKey( 'manual_expires_on', $observed->get( 'fixture', 'credential_existing' ) );

		// 4. Replacement without validator clears prior provider expiry; automatic removal caps destroy_on at earlier provider expiry.
		$manual   = gmdate( 'Y-m-d', time() + 60 * 86400 );
		$provider = gmdate( 'Y-m-d', time() + 30 * 86400 );
		$new_auto = static fn ( string $label, string $expires_on ): array => self::req(
			'save-access-profile',
			array(
				'label'         => $label,
				'expires_on'    => $expires_on,
				'self_destruct' => '1',
			)
		);
		$this->use_checking_provider( null );
		$replaced = $edit(
			array(
				'label'      => 'Replaced without check',
				'secret'     => 'replacement-secret-no-validator',
				'expires_on' => '',
			)
		);
		self::assertSame( 'success', $this->dispatch_profile( $replaced )->kind );
		self::assertSame( array( 'event_generation' => 1 ), $observed->get( 'fixture', 'credential_existing' ) );

		$manual_expiry = new InMemoryCredentialExpiryObservationStore();
		$this->expiry  = $manual_expiry;
		self::assertSame( 'success', $this->dispatch_profile( $new_auto( 'Manual temporary', $provider ) )->kind );
		$manual_saved = $this->single_credential_by_label( 'Manual temporary' );
		self::assertSame( array( true, $provider, $provider ), array( $manual_saved['self_destruct'], $manual_saved['destroy_on'], $manual_expiry->get( 'fixture', $manual_saved['id'] )['manual_expires_on'] ?? null ) );

		$this->use_checking_provider( static fn (): CredentialValidationResult => CredentialValidationResult::valid( CredentialExpiryReport::known( $provider . 'T00:00:00Z' ) ) );
		$this->expiry = new InMemoryCredentialExpiryObservationStore();
		$capped       = $this->dispatch_profile( $new_auto( 'Provider capped', $manual ) );
		self::assertSame( 'Repository credential saved with automatic removal enabled. It expires on ' . PackageStatusProjection::format_site_date( $provider . 'T00:00:00Z', true ) . '.', $capped->feedback_message );
		self::assertSame( $provider, $this->secrets()->credential_material( 'fixture', $this->single_credential_by_label( 'Provider capped' )['id'] )['destroy_on'] ?? null );
	}

	// -------------------------------------------------------------------------
	// Evidence Invalidation & Updater Lock Boundaries
	// -------------------------------------------------------------------------

	public function test_credential_evidence_invalidation_ordering_for_edit_and_delete(): void {
		$secrets  = $this->secrets();
		$throwing = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$throwing->method( 'bump_profile_generation' )->willThrowException( new \RuntimeException( 'Evidence failed.' ) );

		// 1. Secret replacement and configuration edits invalidate evidence BEFORE persisting and abort if invalidation throws.
		$edits = array(
			array(
				array(
					'id'            => 'credential_existing',
					'label'         => 'Replacement credential',
					'configuration' => array( 'tenant' => 'existing' ),
					'secret'        => 'replacement-secret-canary',
				),
				'secret',
				'replacement-secret-canary',
			),
			array(
				array(
					'id'            => 'credential_existing',
					'label'         => 'Existing credential',
					'configuration' => array( 'tenant' => 'changed' ),
					'secret'        => '',
				),
				'tenant',
				'changed',
			),
		);
		foreach ( $edits as [ $overrides, $field, $expected ] ) {
			$profile_before = $secrets->credential_profiles( 'fixture' )['credential_existing'];
			$secret_before  = $secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null;
			$this->evidence = $throwing;
			$this->dispatch_native_failure( self::req( 'save-access-profile', $overrides ) );
			self::assertSame( array( $profile_before, $secret_before ), array( $secrets->credential_profiles( 'fixture' )['credential_existing'], $secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null ) );

			$recorded       = array();
			$this->evidence = $this->evidence_recorder(
				static function () use ( $secrets, $field, $expected ): bool {
					$material = $secrets->credential_material( 'fixture', 'credential_existing' );
					$actual   = 'secret' === $field ? ( $material['secret'] ?? null ) : ( $material['configuration']['tenant'] ?? null );
					return $expected === $actual;
				},
				$recorded
			);
			self::assertSame( 'success', $this->dispatch_profile( self::req( 'save-access-profile', $overrides ) )->kind );
			self::assertSame( array( array( 'fixture:credential_existing', false ) ), $recorded );
		}

		// 2. Deletion invalidates evidence AFTER removing secret material and clears default lookup even when invalidation throws.
		$delete_recorded = array();
		$this->lookup    = $this->lookup_store( 'credential_existing' );
		$this->evidence  = $this->evidence_recorder( static fn (): bool => null === $secrets->credential_material( 'fixture', 'credential_existing' ), $delete_recorded );
		self::assertSame( 'success', $this->dispatch_profile( self::req( 'delete-access-profile' ) )->kind );
		self::assertSame( array( array( 'fixture:credential_existing', true ) ), $delete_recorded );

		$this->seed_credential( 'credential_second', 'Second credential' );
		$this->lookup   = $this->lookup_store( 'credential_second' );
		$this->evidence = $throwing;
		self::assertSame( 'success', $this->dispatch_profile( self::req( 'delete-access-profile', array( 'id' => 'credential_second' ) ) )->kind );
		self::assertArrayNotHasKey( 'credential_second', $secrets->credential_profiles( 'fixture' ) );
		self::assertSame( array(), $this->lookup->profiles );
	}

	public function test_updater_lock_distinction_invalid_host_contention_and_release_failure(): void {
		$secrets = $this->secrets();

		// 1. Access mutations acquire/release the updater lock; webhook mutations never acquire it.
		foreach ( array_keys( self::STORAGE_MUTATION_METHODS ) as $action ) {
			$lock = $this->createMock( WordPressUpdaterLock::class );
			if ( str_contains( $action, 'access' ) ) {
				$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'credential-lock' );
				$lock->expects( self::once() )->method( 'release' )->with( 'credential-lock' )->willReturn( true );
			} else {
				$lock->expects( self::never() )->method( 'acquire' );
				$lock->expects( self::never() )->method( 'release' );
			}
			$this->updater_lock = $lock;
			self::assertSame( 'success', $this->dispatch_profile( self::req( $action ) )->kind, $action );
		}
		$this->seed_stored_profiles();

		// 2. Real updater lock rejects invalid options host before mutating sidecar bytes.
		$this->updater_lock = new WordPressUpdaterLock();
		$before_bytes       = $this->sidecar_bytes();
		$this->replace_wpdb( new \stdClass() );
		try {
			self::assertSame(
				'Booster could not complete the credential request.',
				$this->dispatch_native_failure(
					self::req(
						'save-access-profile',
						array(
							'label'  => 'Rejected before sidecar mutation',
							'secret' => 'test-only-rejected-profile',
						)
					)
				)
			);
			self::assertSame( $before_bytes, $this->sidecar_bytes() );
			self::assertNotContains( 'Rejected before sidecar mutation', array_column( $secrets->credential_profiles( 'fixture' ), 'label' ) );
		} finally {
			$this->restore_wpdb();
		}

		// 3. Contention fails before deletion without leaking a lock-owner marker; release failure does not report success.
		$this->lookup = $this->lookup_store( 'credential_existing' );
		$busy         = $this->createMock( WordPressUpdaterLock::class );
		$busy->expects( self::once() )->method( 'acquire' )->willThrowException( new \RuntimeException( 'busy' ) );
		$busy->expects( self::never() )->method( 'release' );
		$this->updater_lock = $busy;
		self::assertSame( 'unexpected_failure', $this->dispatch_profile( self::req( 'delete-access-profile' ) )->kind );
		self::assertArrayHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );
		self::assertSame( array( 'fixture' => 'credential_existing' ), $this->lookup->profiles );
		self::assertStringNotContainsString( 'ran_booster_interaction_lock', (string) $this->last_interaction?->url );

		$failed_release = $this->createMock( WordPressUpdaterLock::class );
		$failed_release->expects( self::once() )->method( 'acquire' )->willReturn( 'credential-lock' );
		$failed_release->expects( self::once() )->method( 'release' )->with( 'credential-lock' )->willReturn( false );
		$this->updater_lock = $failed_release;
		self::assertSame(
			'Booster could not complete the credential request.',
			$this->dispatch_native_failure(
				self::req(
					'save-access-profile',
					array(
						'label'  => 'Contended credential',
						'secret' => 'secret-canary-release-failure',
					)
				)
			)
		);
		self::assertContains( 'Contended credential', array_column( $secrets->credential_profiles( 'fixture' ), 'label' ) );
	}

	// -------------------------------------------------------------------------
	// Unavailable Storage, UTF-8 Bounds, Redaction & Unconfigured Setup Gate
	// -------------------------------------------------------------------------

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

		if ( 'padded valid within 255 bytes' === $this->dataName() ) {
			foreach ( self::STORAGE_MUTATION_METHODS as $action => $method ) {
				$req    = self::req( $action );
				$native = $this->dispatch_native_storage_failure( $req, $method, $exception );
				self::assertSame( $source, is_string( $native ) ? $native : $native->feedback_message );
				[ $interaction, $capture ] = $this->dispatch_htmx_422( $req, $this->failing_secrets_mock( $method, $exception ) );
				$region                    = $interaction->facade()->provider_profile_request( $action, 'fixture' )->error_region_id;
				self::assertSame( '#' . $region, $interaction->retarget );
				self::assertStringContainsString( $source, wp_strip_all_tags( $capture->body ) );
				self::assert_contains_all( $capture->body, array( 'id="' . $region . '"', '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>' ) );
				self::assert_omits_all( $capture->body, array( 'fixture-host', '/private/fixture/', 'secret-canary' ) );
			}
		}

		$GLOBALS['ran_booster_repository_admin_translations'] = array( 'ran-booster' => array( $gettext_key => $translated ) );
		if ( $check_native_save ) {
			self::assertSame( $source, $this->dispatch_native_storage_failure( self::req( 'save-access-profile' ), 'save_credential', $exception ) );
		}
		foreach ( self::STORAGE_MUTATION_METHODS as $action => $method ) {
			$req = self::req( $action );
			if ( 'save-access-profile' !== $action ) {
				$response = $this->dispatch_native_storage_failure( $req, $method, $exception );
				self::assertInstanceOf( CapturedProviderProfileResponse::class, $response );
				self::assertSame( array( 'validation_failure', $expected_signed ), array( $response->kind, $response->feedback_message ) );
				self::assertLessThanOrEqual( 255, strlen( $response->feedback_message ) );
				self::assert_omits_all( $response->feedback_message, array( 'secret-canary', '/private/fixture/' ) );
			}
			[ , $capture ] = $this->dispatch_htmx_422( $req, $this->failing_secrets_mock( $method, $exception ) );
			self::assertStringContainsString( $expected_signed, wp_strip_all_tags( $capture->body ) );
			self::assert_omits_all( $capture->body, array( 'fixture-host', '/private/fixture/', 'secret-canary' ) );
		}

		if ( 'long over 255 bytes' === $this->dataName() ) {
			$long_message = 'a' . str_repeat( 'क', 153 ) . 'z';
			self::assertSame( 461, strlen( $long_message ) );
			foreach ( array( new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, $long_message ), new CredentialRequestException( $long_message ) ) as $long_exc ) {
				foreach ( self::STORAGE_MUTATION_METHODS as $action => $method ) {
					$req = self::req( $action );
					if ( 'save-access-profile' !== $action ) {
						$response = $this->dispatch_native_storage_failure( $req, $method, $long_exc );
						self::assertInstanceOf( CapturedProviderProfileResponse::class, $response );
						self::assertSame( 1, preg_match( '//u', $response->feedback_message ) );
						self::assertLessThanOrEqual( 255, strlen( $response->feedback_message ) );
						self::assertStringEndsWith( '...', $response->feedback_message );
						self::assertStringStartsWith( 'aक', $response->feedback_message );
					}
					[ , $capture ] = $this->dispatch_htmx_422( $req, $this->failing_secrets_mock( $method, $long_exc ) );
					self::assertSame( 1, preg_match( '//u', $capture->body ) );
					self::assert_contains_all( $capture->body, array( 'aक', '...' ) );
				}
			}
		}
	}

	public function test_unexpected_failures_and_closed_input_errors_never_reflect_secrets(): void {
		// 1. Expected validation & unexpected storage faults omit secret canaries.
		$blank_label = $this->dispatch_native_failure( self::req( 'save-access-profile', array( 'label' => '' ) ) );
		self::assertSame( 'Enter a label for this credential.', $blank_label );
		self::assertStringNotContainsString( 'secret-canary', $blank_label );

		$access_fault = $this->dispatch_native_failure(
			self::req( 'save-access-profile', array( 'secret' => 'secret-canary-unexpected' ) ),
			$this->failing_secrets_mock( 'save_credential', new \RuntimeException( 'secret-canary-storage-fault' ), false )
		);
		self::assertSame( 'Booster could not complete the credential request.', $access_fault );
		self::assertStringNotContainsString( 'secret-canary', $access_fault );

		$webhook_fault = $this->dispatch_profile(
			self::req(
				'save-webhook-profile',
				array(
					'label'  => 'Storage failure',
					'target' => 'new-workspace',
					'secret' => 'secret-canary-webhook-value-that-must-not-render',
				)
			),
			$this->failing_secrets_mock( 'save_webhook', new \RuntimeException( 'secret-canary-webhook-storage-fault' ), false )
		);
		self::assertSame( array( 1, 'unexpected_failure', 'We could not complete that request. Please try again.' ), array( $this->last_dashboard()->add_failure_message_calls, $webhook_fault->kind, $webhook_fault->feedback_message ) );
		self::assertStringNotContainsString( 'secret-canary', $webhook_fault->feedback_message );

		// 2. Closed credential kind mismatch keeps actionable copy, omits secret, and preserves expiry observations.
		$kind_copy    = 'The submitted credential does not match the selected credential kind. Choose the matching kind or enter another credential secret.';
		$kind_secrets = $this->failing_secrets_mock( 'save_credential', new InvalidCredentialInput( InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH, $kind_copy ) );
		$this->expiry = $this->observed_expiry();
		$this->expiry->set_manual_expiry( 'fixture', 'credential_existing', '2026-09-01' );
		$before_obs   = $this->expiry->document;
		$kind_message = $this->dispatch_native_failure(
			self::req(
				'save-access-profile',
				array(
					'id'         => 'credential_existing',
					'secret'     => 'credential-secret-value-must-not-render',
					'expires_on' => '',
				)
			),
			$kind_secrets
		);
		self::assertSame( array( $kind_copy, $before_obs ), array( $kind_message, $this->expiry->document ) );
		self::assertStringNotContainsString( 'secret-value', $kind_message );

		// 3. Closed duplicate webhook target attaches target field error and omits secret from failure draft.
		$before_hooks = $this->secrets()->webhook_profiles( 'fixture' );
		$dup_message  = $this->dispatch_native_failure(
			self::req(
				'save-webhook-profile',
				array(
					'label'  => 'Duplicate hook',
					'target' => 'existing-workspace',
					'secret' => 'secret-canary-webhook-value-that-must-not-render',
				)
			)
		);
		$pending      = ProviderProfileAdminController::take_webhook_failure( 'fixture' );
		self::assertIsArray( $pending );
		self::assertSame( 'A webhook secret already exists for this owner or repository. Edit the existing secret instead.', $dup_message );
		self::assertSame( array( 'target' => $dup_message ), $pending['field_errors'] );
		self::assertStringNotContainsString( 'secret-canary', $dup_message . (string) wp_json_encode( $pending ) );
		self::assertSame( $before_hooks, $this->secrets()->webhook_profiles( 'fixture' ) );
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
		$request = self::req(
			'save-access-profile',
			array(
				'label'  => 'Blocked token',
				'secret' => 'fixture-blocked-secret',
			)
		);

		if ( ! $enhanced ) {
			self::assertSame( $expected, $this->dispatch_native_failure( $request, $secrets ) );
		} else {
			[ $interaction, $capture ] = $this->dispatch_htmx_422( $request, $secrets );
			self::assertSame( '#ran-booster-access-profile-error', $interaction->retarget );
			self::assertStringContainsString( $expected, wp_strip_all_tags( $capture->body ) );
			if ( 'file_mods_disabled' === $reason ) {
				self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>', $capture->body );
			}
			self::assertStringNotContainsString( 'Encrypted storage created.', $capture->body );
		}
		self::assertSame( array(), $secrets->credential_profiles( 'fixture' ) );

		// Invalid input never invokes provisioner; replace_failed on webhook save saves nothing.
		if ( 'wp_config_unavailable' === $reason ) {
			$provisioned_path      = $this->temp_directory( 'ran-booster-provisioned-wh-' ) . '/ran-booster-store.json';
			$this->temp_sidecars[] = $provisioned_path;
			$wh_secrets            = $this->unconfigured_secrets( $provisioned_path );
			$this->provisioner     = $this->provisioner_mock( null );
			self::assertSame( 'Enter a label for this credential.', $this->dispatch_native_failure( self::req( 'save-access-profile', array( 'label' => '' ) ), $wh_secrets ) );

			$this->provisioner = $this->provisioner_mock(
				SecretsStorageProvisioningResult::setup_available( $provisioned_path ),
				SecretsStorageProvisioningResult::manual_required( 'replace_failed', 'Could not atomically replace wp-config.php.' )
			);
			$write_fail        = $this->dispatch_profile( self::req( 'save-webhook-profile' ), $wh_secrets );
			self::assertSame( 'validation_failure', $write_fail->kind );
			self::assertStringContainsString( 'wp-config.php is not writable', $write_fail->feedback_message );
			self::assertSame( array(), $wh_secrets->webhook_profiles( 'fixture' ) );
		}
	}

	// -------------------------------------------------------------------------
	// Conservative Keep: Native Webhook Drafts & Consumer Swap / Delete CAS
	// -------------------------------------------------------------------------

	#[TestWith( array( 'acme/site', '', 'secret', 'Enter the webhook secret.' ), 'missing new secret' )]
	#[TestWith( array( 'acme/site', 'too-short-canary', 'secret', 'Enter a webhook secret containing 32 to 512 bytes without control characters.' ), 'short invalid secret' )]
	#[TestWith( array( 'other/unmanaged', 'secret-canary-webhook-value-long-enough-1234', 'target', 'Choose a managed repository with exactly one stable Git provider identity before creating a repository-scoped webhook secret.' ), 'unmanaged target' )]
	public function test_native_webhook_field_failures_capture_safe_draft_and_secret_errors_inline( string $target, #[\SensitiveParameter] string $secret, string $expected_field, string $expected_error ): void {
		$policies        = new ProviderSecretPolicyCatalog();
		$scopes          = array( new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner' ), new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository' ) );
		$this->providers = new ProviderRegistry( array( $this->provider( $scopes ) ), $policies );
		$secrets         = SecretsFileTestFactory::create( $this->sidecar_path(), array(), $policies );
		$plugins         = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array( 'site/site.php' => $this->fixture_package( 'acme/site', 'R_site' ) ) );
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$this->plugins = $plugins;
		$this->themes  = $themes;
		$_GET          = array(
			'page' => 'ran-booster',
			'tab'  => 'fixture',
		);

		$payload = self::req(
			'save-webhook-profile',
			array(
				'id'     => '',
				'label'  => 'Hook draft',
				'scope'  => 'repository',
				'target' => $target,
				'secret' => $secret,
			)
		);
		self::assertSame( $expected_error, $this->dispatch_native_failure( $payload, $secrets ) );
		$pending = ProviderProfileAdminController::take_webhook_failure( 'fixture' );
		self::assertIsArray( $pending );
		self::assertSame( array( '', 'Hook draft', 'repository', $target ), array( $pending['id'], $pending['label'], $pending['scope'], $pending['target'] ) );
		self::assertSame( array( $expected_field => $expected_error ), $pending['field_errors'] );
		self::assertStringNotContainsString( 'canary', (string) wp_json_encode( $pending ) );
		self::assertNull( ProviderProfileAdminController::take_webhook_failure( 'fixture' ) );
	}

	public function test_swap_credential_consumers_reassigns_packages_handles_cas_races_rollback_and_rejects_default(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$secrets = $this->secrets();
		$swap    = static fn ( array $overrides = array() ): array => self::req( 'swap-access-profile', $overrides );

		// 1. Happy-path swap reassigns packages (binary-safe SQL + COMMIT), transfers lookup, and keeps source; 0-package lookup-only swap also succeeds.
		$this->usage_db = $this->usage_database( 2, 2 );
		$this->lookup   = $this->lookup_store( 'credential_existing' );
		$swap_res       = $this->dispatch_profile( $swap() );
		self::assertSame( array( 'success', '2 connected packages now use Backup credential. The previous credential was kept. Public repository lookup now uses Backup credential.' ), array( $swap_res->kind, $swap_res->feedback_message ) );
		self::assertArrayHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );
		self::assertSame( array( 'credential_backup', '0' ), array( $this->lookup->get( 'fixture' ), $this->usage_db->count ) );
		self::assertContains( 'COMMIT', $this->usage_db->queries );
		self::assertContains( 'UPDATE %i SET credential_id = %s, source_revision = source_revision + 1 WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)', $this->usage_db->queries );

		$this->usage_db = $this->usage_database( 0 );
		self::assertSame(
			'success',
			$this->dispatch_profile(
				$swap(
					array(
						'id'             => 'credential_backup',
						'replacement_id' => 'credential_existing',
					)
				)
			)->kind
		);
		self::assertSame( 'credential_existing', $this->lookup->get( 'fixture' ) );

		// 2. Unconfirmed, missing, :default, and unknown replacements fail closed with zero DB queries.
		$swap_usage           = $this->usage_database( 1 );
		$this->usage_db       = $swap_usage;
		$swap_lookup          = $this->lookup_store( 'credential_existing' );
		$this->lookup         = $swap_lookup;
		$unconfirmed          = new CapturingProviderProfileInteraction();
		$dispatcher           = $this->dispatcher( $this->dashboard(), $secrets, $unconfirmed );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $swap(
			array(
				'confirmed'              => '0',
				'transfer_public_lookup' => '0',
			)
		);
		self::assertFalse( $unconfirmed->capture_call( static fn () => $dispatcher->dispatch_post_requests() )->terminated );
		$this->assert_pending_confirm( 'swap-credential' );

		$missing_swap = 'Choose a replacement credential before swapping.';
		self::assertSame(
			$missing_swap,
			$this->dispatch_native_failure(
				$swap(
					array(
						'replacement_id'         => '',
						'transfer_public_lookup' => '0',
					)
				)
			)
		);
		$this->assert_pending_confirm( 'swap-credential' );
		self::assertSame( array( 'replacement_id' => $missing_swap ), ProviderProfileAdminController::take_field_errors( 'fixture' ) );

		self::assertSame( 'Choose a different saved repository credential as the replacement.', $this->dispatch_native_failure( $swap( array( 'replacement_id' => CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT ) ) ) );
		self::assertSame( array( array(), 'credential_existing' ), array( $swap_usage->queries, $swap_lookup->get( 'fixture' ) ) );
		ProviderProfileAdminController::take_pending_confirm( 'fixture' );
		ProviderProfileAdminController::take_field_errors( 'fixture' );

		[ $htmx, $capture ] = $this->dispatch_htmx_422(
			$swap(
				array(
					'replacement_id'         => 'cred_missing',
					'transfer_public_lookup' => '0',
				)
			)
		);
		self::assertSame( array( '#ran-booster-swap-access-profile-error', array() ), array( $htmx->retarget, $swap_usage->queries ) );
		self::assertStringContainsString( 'The chosen replacement credential is no longer available.', $capture->body );
		self::assertStringNotContainsString( 'role="alert"', $capture->body );

		// 3. Concurrent CAS change never clobbers winner; lookup-only CAS loss fails cleanly; throwing transfer still invalidates evidence; DB failure rolls back.
		$this->clear_htmx_request();
		$this->lookup   = $this->lookup_store( 'credential_existing', concurrent_winner: 'credential_other' );
		$this->evidence = $this->expect_single_profile_invalidation( 'fixture', 'credential_existing' );
		$this->usage_db = $this->usage_database( 1, 1 );
		$cas_res        = $this->dispatch_profile( $swap() );
		self::assertSame( array( 'success', 'credential_other' ), array( $cas_res->kind, $this->lookup->get( 'fixture' ) ) );
		self::assertStringContainsString( 'Default public repository lookup had already changed in another request and was left unchanged.', $cas_res->feedback_message );

		$this->lookup = $this->lookup_store( 'credential_existing', concurrent_winner: 'credential_other' );
		$no_bump      = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$no_bump->expects( self::never() )->method( 'bump_profile_generation' );
		$no_bump->expects( self::never() )->method( 'bump_provider_generation' );
		$this->evidence = $no_bump;
		$this->usage_db = $this->usage_database( 0 );
		self::assertSame( 'validation_failure', $this->dispatch_profile( $swap() )->kind );
		self::assertSame( 'credential_other', $this->lookup->get( 'fixture' ) );

		$this->lookup   = $this->lookup_store( 'credential_existing', write_failure: new \RuntimeException( 'Simulated option write failure.' ) );
		$this->evidence = $this->expect_single_profile_invalidation( 'fixture', 'credential_existing' );
		$this->usage_db = $this->usage_database( 1, 1 );
		self::assertStringContainsString( 'Default public repository lookup could not be updated and must be checked separately.', $this->dispatch_profile( $swap() )->feedback_message );

		$this->evidence = null;
		$this->lookup   = $this->lookup_store( 'credential_existing' );
		$this->usage_db = $this->usage_database( 1, fail_on: 'UPDATE ' );
		self::assertSame( 'unexpected_failure', $this->dispatch_profile( $swap() )->kind );
		self::assertSame( array( 'ROLLBACK', 'credential_existing' ), array( end( $this->usage_db->queries ), $this->lookup->get( 'fixture' ) ) );
	}

	public function test_delete_in_use_credential_guards_unconfirmed_validation_cas_races_default_replacement_and_storage(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$secrets = $this->secrets();
		$del     = static fn ( array $overrides = array() ): array => self::req( 'delete-access-profile', $overrides );

		// 1. Fail-closed: confirmed=0 refuses both access and webhook deletes without mutating stored profiles.
		$interaction = new CapturingProviderProfileInteraction();
		$dispatcher  = $this->dispatcher( $this->dashboard(), $secrets, $interaction );
		foreach ( array(
			array( 'credentials', $del( array( 'confirmed' => '0' ) ) ),
			array( 'signing-secrets', self::req( 'delete-webhook-profile', array( 'confirmed' => '0' ) ) ),
		) as [ $view, $payload ] ) {
			$_GET['view']         = $view;
			$_POST['ran_booster'] = $payload;
			self::assertFalse( $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() )->terminated );
			ProviderProfileAdminController::take_pending_confirm( 'fixture' );
		}
		self::assertArrayHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );
		self::assertArrayHasKey( 'webhook_existing', $secrets->webhook_profiles( 'fixture' ) );

		// 2. Missing, self, or unknown replacement fails without mutating DB or deleting credential; DB error rolls back; unavailable storage blocks BEFORE any DB query.
		$del_usage      = $this->usage_database( 2 );
		$this->usage_db = $del_usage;
		$missing_msg    = $this->dispatch_native_failure( $del( array( 'replacement_id' => '' ) ) );
		self::assertSame( 'This repository credential is used by 2 managed packages. Choose a replacement before deleting it.', $missing_msg );
		$this->assert_pending_confirm( 'delete-credential' );
		self::assertSame( array( 'replacement_id' => $missing_msg ), ProviderProfileAdminController::take_field_errors( 'fixture' ) );

		foreach ( array(
			'credential_existing' => 'Choose a different saved repository credential as the replacement.',
			'cred_missing'        => 'The chosen replacement credential is no longer available. Choose another replacement.',
		) as $bad_id => $expected_error ) {
			[ , $capture ] = $this->dispatch_htmx_422( $del( array( 'replacement_id' => $bad_id ) ) );
			self::assertStringContainsString( $expected_error, $capture->body );
			self::assertSame( array(), $del_usage->queries );
		}

		$this->clear_htmx_request();
		$del_usage->fail_query_on = 'UPDATE ';
		self::assertSame( 'unexpected_failure', $this->dispatch_profile( $del( array( 'replacement_id' => 'credential_backup' ) ) )->kind );
		self::assertSame( 'ROLLBACK', end( $del_usage->queries ) );
		self::assertArrayHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );

		$this->usage_db = $this->usage_database( 2 );
		$broken_secrets = $this->createMock( SecretsFile::class );
		$broken_secrets->method( 'credential_profiles' )->willReturn( $secrets->credential_profiles( 'fixture' ) );
		$broken_secrets->expects( self::once() )->method( 'assert_managed_storage_ready' )->willThrowException( new SecretsStorageUnavailable( 'storage unavailable' ) );
		$broken_secrets->expects( self::never() )->method( 'delete_credential' );
		self::assertSame( 'validation_failure', $this->dispatch_profile( $del( array( 'replacement_id' => 'credential_backup' ) ), $broken_secrets )->kind );
		self::assertSame( array(), $this->usage_db->queries );

		// 3. Happy-path delete with replacement resets lookup when not transferred, or transfers/respects CAS/handles throwing write when requested.
		$del_transfer   = static fn ( string $id, string $replacement ): array => $del(
			array(
				'id'                     => $id,
				'replacement_id'         => $replacement,
				'transfer_public_lookup' => '1',
			)
		);
		$this->seed_credential( 'credential_third', 'Third credential', 'third', 'fixture-third-access-secret' );
		$this->lookup   = $this->lookup_store( 'credential_existing' );
		$this->usage_db = $this->usage_database( 2, 2 );
		$plain_del      = $this->dispatch_profile( $del( array( 'replacement_id' => 'credential_backup' ) ) );
		self::assertSame( array( 'success', 'Repository credential removed. 2 connected packages now use Backup credential. Public repository lookup now uses anonymous access.', null, '0' ), array( $plain_del->kind, $plain_del->feedback_message, $this->lookup->get( 'fixture' ), $this->usage_db->count ) );
		self::assertArrayNotHasKey( 'credential_existing', $secrets->credential_profiles( 'fixture' ) );
		self::assertContains( 'COMMIT', $this->usage_db->queries );

		$this->lookup   = $this->lookup_store( 'credential_backup' );
		$this->evidence = $this->expect_single_profile_invalidation( 'fixture', 'credential_backup' );
		$this->usage_db = $this->usage_database( 2, 2 );
		self::assertSame( 'Repository credential removed. 2 connected packages now use Third credential. Public repository lookup now uses Third credential.', $this->dispatch_profile( $del_transfer( 'credential_backup', 'credential_third' ) )->feedback_message );
		self::assertSame( 'credential_third', $this->lookup->get( 'fixture' ) );

		$this->seed_credential( 'credential_fourth', 'Fourth credential', 'fourth', 'fixture-fourth-access-secret' );
		$this->lookup   = $this->lookup_store( 'credential_third', concurrent_winner: 'credential_concurrent' );
		$this->evidence = null;
		$this->usage_db = $this->usage_database( 1, 1 );
		$cas_res        = $this->dispatch_profile( $del_transfer( 'credential_third', 'credential_fourth' ) );
		self::assertSame( 'credential_concurrent', $this->lookup->get( 'fixture' ) );
		self::assertStringContainsString( 'Default public repository lookup had already changed in another request and was left unchanged.', $cas_res->feedback_message );

		$this->seed_credential( 'credential_fifth', 'Fifth credential', 'fifth', 'fixture-fifth-access-secret' );
		$this->lookup   = $this->lookup_store( 'credential_fourth', write_failure: new \RuntimeException( 'Simulated delete lookup write failure.' ) );
		$this->evidence = $this->expect_single_profile_invalidation( 'fixture', 'credential_fourth' );
		$this->usage_db = $this->usage_database( 1, 1 );
		$throw_res      = $this->dispatch_profile( $del_transfer( 'credential_fourth', 'credential_fifth' ) );
		self::assertSame( 'success', $throw_res->kind );
		self::assertStringContainsString( 'Default public repository lookup could not be updated and must be checked separately.', $throw_res->feedback_message );

		// 4. Sole remaining in-use credential supports :default replacement with secret-free logging.
		$this->reset_overrides();
		$sole_db        = $this->usage_database( 1, 1 );
		$this->usage_db = $sole_db;
		$this->start_log_capture();
		$sole_res = $this->dispatch_profile(
			$del(
				array(
					'id'             => 'credential_fifth',
					'replacement_id' => CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT,
				)
			)
		);
		self::assertSame( array( 'success', 'Repository credential removed. 1 connected package now uses default or public access.' ), array( $sole_res->kind, $sole_res->feedback_message ) );
		self::assertArrayNotHasKey( 'credential_fifth', $secrets->credential_profiles( 'fixture' ) );
		self::assertContains( 'UPDATE %i SET credential_id = NULL, source_revision = source_revision + 1 WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)', $sole_db->queries );
		self::assertContains( 'COMMIT', $sole_db->queries );
		$logged = $this->captured_log_lines();
		self::assertContains( '[ran-booster] Reassigned 1 managed packages before credential removal. {"source":"admin","operation":"credential_profile","step":"credential_reassignment","provider":"fixture","outcome_code":"default_public"}', $logged );
		self::assert_omits_all( implode( "\n", $logged ), array( 'fixture-fifth-access-secret', 'credential_fifth' ) );
	}

	// -------------------------------------------------------------------------
	// Test Harness Helpers
	// -------------------------------------------------------------------------

	private function reset_overrides(): void {
		$this->lookup        = null;
		$this->expiry        = null;
		$this->evidence      = null;
		$this->plugins       = null;
		$this->themes        = null;
		$this->activity      = null;
		$this->usage_db      = null;
		$this->provisioner   = null;
		$this->webhook_state = null;
	}

	private static function remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only disposable test fixture files.
			unlink( $path );
		} elseif ( is_dir( $path ) ) {
			$entries = scandir( $path );
			foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
				if ( '.' !== $entry && '..' !== $entry ) {
					self::remove_tree( $path . '/' . $entry );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only disposable test fixture directories.
			rmdir( $path );
		}
	}

	private function replace_wpdb( mixed $database ): void {
		if ( ! $this->replaced_database ) {
			$this->had_database      = array_key_exists( 'wpdb', $GLOBALS );
			$this->previous_database = $GLOBALS['wpdb'] ?? null;
			$this->replaced_database = true;
		}
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Supply an isolated database boundary for updater-lock tests.
		$GLOBALS['wpdb'] = $database;
	}

	private function restore_wpdb(): void {
		if ( ! $this->replaced_database ) {
			return;
		}
		if ( $this->had_database ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary saved before the isolated test.
			$GLOBALS['wpdb'] = $this->previous_database;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		$this->replaced_database = false;
	}

	private function sidecar_path(): string {
		if ( null === $this->path ) {
			$this->path            = $this->temp_directory( 'ran-booster-provider-profile-' ) . '/secrets.php';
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

	private function last_dashboard(): CapturingProfileDashboard {
		self::assertNotNull( $this->last_dashboard );
		return $this->last_dashboard;
	}

	private function sidecar_bytes(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Compare encrypted fixture bytes without exposing credential material.
		$bytes = file_get_contents( $this->sidecar_path() );
		self::assertIsString( $bytes );
		return $bytes;
	}

	private function allowing_updater_lock(): WordPressUpdaterLock {
		return new class() extends WordPressUpdaterLock {
			public function acquire( string $owner_operation = self::DEFAULT_OPERATION ): string {
				unset( $owner_operation );
				return 'credential-fixture-lock';
			}

			public function release( string $token ): bool {
				unset( $token );
				return true;
			}
		};
	}

	private function temp_directory( string $prefix ): string {
		$directory = sys_get_temp_dir() . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->temp_dirs[] = $directory;
		return $directory;
	}

	/**
	 * @param \Closure(): bool               $was_persisted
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

	private function enable_htmx_interaction( string $action, string $provider = 'fixture', ?string $id = null ): void {
		$_POST['_wpnonce']                = wp_create_nonce( ProviderProfileAdminController::nonce_action( $action, $provider, $id ) );
		$_SERVER['HTTP_HX_REQUEST']       = 'true';
		$_SERVER['HTTP_HX_TARGET']        = 'ran-booster-provider-profile-region';
		$_POST['ran_booster_interaction'] = array(
			'operation' => 'core:' . $action,
			'target'    => ProviderProfileAdminController::TARGET_KEY,
		);
	}

	private function clear_htmx_request(): void {
		unset( $_SERVER['HTTP_HX_REQUEST'], $_SERVER['HTTP_HX_TARGET'], $_POST['ran_booster_interaction'] );
	}

	private function dashboard( ?SecretsFile $secrets = null ): CapturingProfileDashboard {
		$secrets ??= $this->secrets();
		$database  = $this->createStub( Database::class );
		$usage     = new CredentialUsageReader( $this->usage_db ?? new CredentialUsageDatabase(), 'wp_ran_booster_packages', $database );
		$presenter = new ProviderSettingsPresenter( $this->providers, $secrets, $usage, $this->lookup ?? new InMemoryPublicRepositoryLookupProfileStore(), $this->expiry ?? new InMemoryCredentialExpiryObservationStore() );
		return new CapturingProfileDashboard( $database, $this->createStub( PluginRepository::class ), $this->createStub( Booster::class ), $this->createStub( ThemeRepository::class ), $presenter, new TroubleshootingService( $this->createStub( LocalTroubleshootingService::class ), $this->providers ), admin_tabs: new AdminTabRegistry( $this->providers ), providers: $this->providers );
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
	 * @return array{CapturingProfileDashboard, CapturingProviderProfileInteraction, Dispatcher}
	 */
	private function prepare_post( #[\SensitiveParameter] array $request, ?SecretsFile $secrets = null ): array {
		$secrets              ??= $this->secrets();
		$dashboard              = $this->dashboard( $secrets );
		$interaction            = new CapturingProviderProfileInteraction();
		$action                 = is_string( $request['action'] ?? null ) ? $request['action'] : '';
		$_GET['view']           = str_contains( $action, 'webhook' ) ? 'signing-secrets' : 'credentials';
		$_POST['ran_booster']   = $request;
		$this->last_dashboard   = $dashboard;
		$this->last_interaction = $interaction;
		return array( $dashboard, $interaction, $this->dispatcher( $dashboard, $secrets, $interaction ) );
	}

	/** @param array<string, mixed> $request */
	private function dispatch_profile( #[\SensitiveParameter] array $request, ?SecretsFile $secrets = null ): CapturedProviderProfileResponse {
		[ , $interaction, $dispatcher ] = $this->prepare_post( $request, $secrets );
		return $interaction->dispatch( $dispatcher );
	}

	/** @param array<string, mixed> $request */
	private function dispatch_native_failure( #[\SensitiveParameter] array $request, ?SecretsFile $secrets = null ): string {
		[ $dashboard, $interaction, $dispatcher ] = $this->prepare_post( $request, $secrets );
		$capture                                  = $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() );
		self::assertFalse( $capture->terminated, 'Native failures must return to rendering the current POST.' );
		self::assertNull( $interaction->response, 'No redirect or flash outcome may be produced.' );
		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertCount( 1, $dashboard->messages );
		$message = $dashboard->messages[0];
		self::assertIsArray( $message );
		self::assertSame( 'ran_booster_credentials_error', $message['code'] );
		self::assertIsString( $message['message'] );
		return $message['message'];
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array{CapturingProviderProfileInteraction, HtmxResponseCapture}
	 */
	private function dispatch_htmx_422( #[\SensitiveParameter] array $request, ?SecretsFile $secrets = null ): array {
		[ , $interaction, $dispatcher ] = $this->prepare_post( $request, $secrets );
		$this->enable_htmx_interaction( is_string( $request['action'] ?? null ) ? $request['action'] : '', is_string( $request['provider'] ?? null ) ? $request['provider'] : 'fixture', is_string( $request['id'] ?? null ) ? $request['id'] : null );
		$capture = $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() );
		self::assertSame( array( true, 422 ), array( $capture->terminated, $interaction->status ) );
		return array( $interaction, $capture );
	}

	/** @param array<string, mixed> $request */
	private function dispatch_native_storage_failure( #[\SensitiveParameter] array $request, string $method, \Throwable $exception ): string|CapturedProviderProfileResponse {
		$secrets = $this->failing_secrets_mock( $method, $exception );
		$this->clear_htmx_request();
		return 'save-access-profile' === (string) $request['action'] ? $this->dispatch_native_failure( $request, $secrets ) : $this->dispatch_profile( $request, $secrets );
	}

	/** @param array<string, mixed> $payload */
	private function invoke_controller_action( ProviderProfileAdminController $controller, string $action, #[\SensitiveParameter] array $payload, bool $htmx = false ): void {
		if ( 'save-public-lookup-profile' === $action ) {
			$controller->manage_public_lookup_profile( $payload, $htmx );
		} elseif ( 'validate-access-profile' === $action ) {
			$controller->manage_credential_validation( $payload, $htmx );
		} else {
			$controller->manage_credential_profiles( $payload );
		}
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
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function req( string $action, #[\SensitiveParameter] array $overrides = array() ): array {
		$defaults = match ( $action ) {
			'save-access-profile'    => array(
				'label'         => 'Deployment access',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'deployment' ),
				'secret'        => 'secret-canary-access',
			),
			'delete-access-profile'  => array(
				'id'        => 'credential_existing',
				'confirmed' => '1',
			),
			'swap-access-profile'    => array(
				'id'                     => 'credential_existing',
				'confirmed'              => '1',
				'replacement_id'         => 'credential_backup',
				'transfer_public_lookup' => '1',
			),
			'save-webhook-profile'   => array(
				'label'  => 'Owner hook',
				'scope'  => 'owner',
				'target' => 'workspace',
				'secret' => 'secret-canary-webhook-secret-value',
			),
			'delete-webhook-profile' => array(
				'id'        => 'webhook_existing',
				'confirmed' => '1',
			),
			default                  => array(),
		};
		return $overrides + array(
			'action'   => $action,
			'provider' => 'fixture',
		) + $defaults;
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
			$lookup->before_write = static function () use ( $write_failure ): void {
				throw $write_failure;
			};
		}
		return $lookup;
	}

	private function expect_single_profile_invalidation( string $provider, string $profile_id ): RepositoryBranchCheckEvidenceStore {
		$evidence = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$evidence->expects( self::once() )->method( 'bump_profile_generation' )->with( $provider, $profile_id );
		$evidence->expects( self::never() )->method( 'bump_provider_generation' );
		return $evidence;
	}

	private function fixture_package( string $repository, string $repository_id ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_identifier' )->willReturn( $repository . '/plugin.php' );
		$package->method( 'get_provider_code' )->willReturn( 'fixture' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'fixture', $repository, $repository_id, 'main', false, null ) );
		$package->method( 'get_provider_repository_id' )->willReturn( $repository_id );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( '' );
		return $package;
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

	private function hold_updater_lock(): string {
		$this->replace_wpdb( new AttemptRepositoryDatabase() );
		WordPressUpdaterLock::take_refusal();
		$token              = ( new WordPressUpdaterLock() )->acquire();
		$this->updater_lock = new WordPressUpdaterLock();
		return $token;
	}

	private function land_on( string $url ): string {
		$parsed = wp_parse_url( $url );
		parse_str( is_array( $parsed ) ? (string) ( $parsed['query'] ?? '' ) : '', $query );
		$_GET                      = $query;
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->clear_htmx_request();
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

	/**
	 * @param list<WebhookScopeMetadata>|null                     $webhook_scopes
	 * @param (\Closure(string): CredentialValidationResult)|null $validate
	 */
	private function provider( ?array $webhook_scopes = null, ?\Closure $validate = null ): RepositoryProvider {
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
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( $code, 'Fixture', 'https://example.test/', 'Owner', new ProviderAdminMetadata( array( new CredentialKindMetadata( 'api-key', 'API key', 'API key', '', array( new CredentialFieldMetadata( 'tenant', 'Tenant', 'text', true ) ) ) ), $webhook_scopes ?? array( new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner' ) ) ) ) );
		$provider->method( 'get_credential_policy' )->willReturn( new ExternalFixtureCredentialPolicy( $code ) );
		$provider->method( 'get_webhook_policy' )->willReturn( $webhook_policy );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		return $provider;
	}

	private function controller( Dashboard $dashboard, SecretsFile $secrets, ?CoreAdminInteractionFacade $interaction = null, ?ManagedPackageWebhookAuthorityResolver $webhook_authority = null, ?CredentialUsageReader $usage = null ): ProviderProfileAdminController {
		return new ProviderProfileAdminController(
			$dashboard,
			$this->providers,
			$secrets,
			$webhook_authority ?? new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
			$this->updater_lock,
			$usage ?? new CredentialUsageReader( $this->usage_db ?? new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) ),
			$this->lookup ?? new InMemoryPublicRepositoryLookupProfileStore(),
			$this->expiry ?? new InMemoryCredentialExpiryObservationStore(),
			$interaction,
			$this->evidence ?? $this->createStub( RepositoryBranchCheckEvidenceStore::class ),
			$this->activity,
			$this->provisioner,
			$this->webhook_state
		);
	}

	private function htmx_controller( Dashboard $dashboard, SecretsFile $secrets, string $marker = 'HTMX_TERMINATED' ): CapturingHtmxProviderProfileController {
		$controller                     = new CapturingHtmxProviderProfileController( $dashboard, $this->providers, $secrets, new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ), $this->updater_lock, new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) ), new InMemoryPublicRepositoryLookupProfileStore(), new InMemoryCredentialExpiryObservationStore(), null, $this->createStub( RepositoryBranchCheckEvidenceStore::class ) );
		$controller->termination_marker = $marker;
		return $controller;
	}

	private function dispatcher( Dashboard $dashboard, SecretsFile $secrets, CapturingProviderProfileInteraction $interaction ): Dispatcher {
		$plugins           = $this->plugins ?? $this->createStub( PluginRepository::class );
		$themes            = $this->themes ?? $this->createStub( ThemeRepository::class );
		$webhook_authority = new ManagedPackageWebhookAuthorityResolver( $plugins, $themes );
		$usage             = new CredentialUsageReader( $this->usage_db ?? new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) );
		return new Dispatcher(
			$dashboard,
			$this->providers,
			$secrets,
			$webhook_authority,
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $this->providers ), plugins: $plugins, themes: $themes, providers: $this->providers ),
			$this->updater_lock,
			credential_usage: $usage,
			public_lookup_profiles: $this->lookup ?? new InMemoryPublicRepositoryLookupProfileStore(),
			expiry_observations: $this->expiry ?? new InMemoryCredentialExpiryObservationStore(),
			secrets_storage: $this->provisioner,
			provider_profile_interaction: $this->controller( $dashboard, $secrets, $interaction->facade(), $webhook_authority, $usage )
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider profile interaction fixtures.
final class CapturingProfileDashboard extends Dashboard {

	public int $add_message_calls         = 0;
	public int $add_failure_message_calls = 0;
	/** @var list<?string> */
	public array $refusing_lock_owners = array();

	/** @param mixed $message Notice input forwarded to the real Dashboard implementation. */
	public function add_message( $message ): void {
		++$this->add_message_calls;
		parent::add_message( $message );
	}

	/**
	 * @param mixed                $message Notice input forwarded to the real Dashboard implementation.
	 * @param array<string, mixed> $context Diagnostic context forwarded to the real Dashboard implementation.
	 */
	public function add_failure_message( $message, \Throwable $failure, array $context = array() ): void {
		++$this->add_failure_message_calls;
		parent::add_failure_message( $message, $failure, $context );
	}

	public function name_refusing_lock_owner( ?string $holder ): void {
		$this->refusing_lock_owners[] = $holder;
		parent::name_refusing_lock_owner( $holder );
	}

	/**
	 * @param array<string, mixed> $data Controller-supplied view locals.
	 * @return array<string, mixed>
	 */
	protected function render( string $view, array $data = array() ): mixed {
		unset( $view );
		return $data;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider profile interaction fixtures.
final class CapturingHtmxProviderProfileController extends ProviderProfileAdminController {

	public ?int $captured_status = null;
	/** @var array<string, string> */
	public array $captured_headers    = array();
	public string $termination_marker = 'HTMX_TERMINATED';

	public function reset_captured(): void {
		$this->captured_status  = null;
		$this->captured_headers = array();
	}

	protected function emit_htmx_status( int $status ): void {
		$this->captured_status = $status;
	}

	protected function emit_htmx_header( string $name, string $value ): void {
		$this->captured_headers[ $name ] = $value;
	}

	protected function terminate_htmx_response(): never {
		throw new \RuntimeException( $this->termination_marker );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider profile interaction fixtures.
final readonly class CapturedProviderProfileResponse {

	public function __construct( public readonly string $kind, public readonly SignedAdminInteractionRequest $request, public readonly string $feedback_message ) {}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider profile interaction fixtures.
final class CapturingProviderProfileInteraction {

	public ?CapturedProviderProfileResponse $response = null;
	public ?int $status                               = null;
	public ?string $retarget                          = null;
	public bool $enhanced_redirect                    = false;
	public ?string $url                               = null;
	public string $body                               = '';
	public mixed $held_row                            = null;
	private CoreAdminInteractionFacade $facade;

	public function __construct() {
		$this->facade = new CoreAdminInteractionFacade();
	}

	public function facade(): CoreAdminInteractionFacade {
		return $this->facade;
	}

	public function capture_call( callable $callback ): HtmxResponseCapture {
		$capture        = HtmxResponseCapture::capture( $callback );
		$this->body     = $capture->body;
		$this->status   = $capture->status ?? $this->status;
		$this->retarget = $capture->header( 'HX-Retarget' ) ?? $this->retarget;
		if ( null !== $capture->header( 'HX-Redirect' ) ) {
			$this->enhanced_redirect = true;
			$this->capture_redirect( $capture->header( 'HX-Redirect' ) );
		} elseif ( isset( $capture->redirects[0] ) ) {
			$this->capture_redirect( $capture->redirects[0] );
		}
		return $capture;
	}

	public function dispatch( Dispatcher $dispatcher ): CapturedProviderProfileResponse {
		$capture = $this->capture_call( static fn () => $dispatcher->dispatch_post_requests() );
		if ( ! $capture->terminated || null === $this->response ) {
			throw new \RuntimeException( 'Provider profile response was not captured.' );
		}
		return $this->response;
	}

	private function capture_redirect( string $url ): void {
		$this->url = $url;
		$parsed    = wp_parse_url( $url );
		parse_str( is_array( $parsed ) ? (string) ( $parsed['query'] ?? '' ) : '', $args );
		$str = static function ( string $key ) use ( $args ): string {
			$value = $args[ 'ran_booster_interaction_' . $key ] ?? '';
			\PHPUnit\Framework\Assert::assertIsString( $value );
			return $value;
		};
		\PHPUnit\Framework\Assert::assertArrayNotHasKey( 'ran_booster_interaction_message', $args );
		$this->held_row = $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] ?? null;
		$held           = $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ]['message'] ?? '';
		unset( $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] );
		$this->response = new CapturedProviderProfileResponse(
			$str( 'outcome' ),
			new SignedAdminInteractionRequest(
				$str( 'operation' ),
				$str( 'target' ),
				ProviderProfileAdminController::TARGET_SELECTOR,
				is_string( $args['ran_booster_interaction_return'] ?? null ) ? $args['ran_booster_interaction_return'] : '',
				$str( 'error_region' )
			),
			is_string( $held ) ? $held : ''
		);
	}
}
