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

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\CredentialProfileService;
use RAN\Admin\CredentialRequestException;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\Interaction\SignedAdminInteractionFlow;
use RAN\Admin\Interaction\SignedAdminInteractionRequest;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageStatusProjection;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Booster;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Dispatcher;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\RepositoryProvider\Admin\CredentialFieldMetadata;
use RAN\RepositoryProvider\Admin\CredentialKindMetadata;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\Admin\WebhookScopeMetadata;
use RAN\RepositoryProvider\AuthenticatedWebhookDeliveryEvidenceReader;
use RAN\RepositoryProvider\CredentialExpiryReport;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\InvalidCredentialInput;
use RAN\RepositoryProvider\InvalidWebhookInput;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderSecretPolicyCatalog;
use RAN\RepositoryProvider\ProviderWebhookPolicy;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\WebhookNormalizer;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Secrets\SecretsStorageUnavailable;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureCredentialPolicy;
use RAN\Tests\Secrets\InMemorySiteKeyStore;
use RAN\Tests\Secrets\SecretsFileTestFactory;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\HtmxResponseCapture;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\Webhook\WebhookStateStore;
use RAN\WordPress\WordPressUpdaterLock;

// Direct local filesystem operations exercise the encrypted sidecar fixture.

final class CredentialProfileInteractionDispatcherTest extends TestCase {

	use \RAN\Tests\Support\CapturesBoosterLog;

	private const SECRET_PADDING = '-fixture-webhook-secret-padding';

	private string $directory;
	private string $path;
	private SecretsFile $secrets;
	private ProviderRegistry $providers;
	private WordPressUpdaterLock $updater_lock;
	private mixed $previous_database                               = null;
	private bool $replaced_database                                = false;
	private ?CapturingProviderProfileInteraction $last_interaction = null;
	/** @var list<string> */
	private array $temp_dirs = array();
	/** @var list<string> */
	private array $temp_sidecars = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();

		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_nonce_checks']      = array();
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = true;

		$this->directory       = $this->temp_directory( 'ran-booster-provider-profile-' );
		$this->path            = $this->directory . '/secrets.php';
		$this->temp_sidecars[] = $this->path;

		$policies        = new ProviderSecretPolicyCatalog();
		$this->secrets   = SecretsFileTestFactory::create( $this->path, array(), $policies );
		$this->providers = new ProviderRegistry( array( $this->provider() ), $policies );

		$this->updater_lock = $this->createStub( WordPressUpdaterLock::class );
		$this->updater_lock->method( 'acquire' )->willReturn( 'credential-fixture-lock' );
		$this->updater_lock->method( 'release' )->willReturn( true );
		$this->seed_stored_profiles();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		WordPressUpdaterLock::take_refusal();
		ProviderProfileAdminController::take_field_errors( 'fixture' );
		ProviderProfileAdminController::take_pending_confirm( 'fixture' );
		ProviderProfileAdminController::take_webhook_failure( 'fixture' );
		if ( $this->replaced_database ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced by hold_updater_lock().
			$GLOBALS['wpdb']         = $this->previous_database;
			$this->replaced_database = false;
		}
		unset( $GLOBALS['ran_booster_interaction_test_actions'], $GLOBALS['ran_booster_interaction_test_nonce_tick'] );
		$_GET  = array();
		$_POST = array();
		$this->clear_htmx_request();
		unset(
			$_SERVER['REQUEST_METHOD'],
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
			foreach ( array( $sidecar, $sidecar . '.lock' ) as $file ) {
				if ( is_file( $file ) || is_link( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native filesystem calls exercise the encrypted sidecar fixture.
					unlink( $file );
				}
			}
		}
		$this->temp_sidecars = array();
		foreach ( array_reverse( $this->temp_dirs ) as $dir ) {
			if ( is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native filesystem calls exercise the encrypted sidecar fixture.
				rmdir( $dir );
			}
		}
		$this->temp_dirs = array();

		parent::tearDown();
	}

	public function test_actual_classic_form_saves_and_edits(): void {
		$policies        = new ProviderSecretPolicyCatalog();
		$secrets         = new SecretsFile( $this->path, array(), $policies, new InMemorySiteKeyStore( $this->path ) );
		$provider        = GitHubProvider::create(
			$secrets->credentials_for( 'gh' ),
			$this->createStub( AuthenticatedWebhookDeliveryEvidenceReader::class ),
			static fn (): bool => true,
			static fn (): int => 52_428_800
		);
		$this->providers = new ProviderRegistry( array( $provider ), $policies );
		$admin           = $provider->get_metadata()->admin;
		self::assertNotNull( $admin );
		self::assertSame( array(), $admin->get_credential_kind( 'classic' )?->fields );

		$dashboard            = $this->dashboard( secrets: $secrets );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = array(
			'action'     => 'save-access-profile',
			'provider'   => 'gh',
			'label'      => 'Classic form',
			'kind'       => 'classic',
			'secret'     => 'ghp_' . str_repeat( 'a', 36 ),
			'expires_on' => '',
		);
		$interaction          = new CapturingProviderProfileInteraction();
		$response             = $interaction->dispatch( $this->dispatcher( $dashboard, $secrets, $interaction ) );
		self::assertSame( 'warning', $response->kind );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		$profiles = $secrets->credential_profiles( 'gh' );
		self::assertCount( 1, $profiles );
		$id       = (string) array_key_first( $profiles );
		$original = $secrets->credential_material( 'gh', $id );
		self::assertSame( array(), $original['configuration'] ?? null );
		self::assertSame( 'Classic form', $original['label'] ?? null );

		$_POST['ran_booster']['id']     = $id;
		$_POST['ran_booster']['label']  = 'Renamed classic form';
		$_POST['ran_booster']['secret'] = '';
		$interaction                    = new CapturingProviderProfileInteraction();
		$response                       = $interaction->dispatch( $this->dispatcher( $dashboard, $secrets, $interaction ) );
		self::assertSame( 'success', $response->kind );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		$edited = $secrets->credential_material( 'gh', $id );
		self::assertSame( 'Renamed classic form', $edited['label'] ?? null );
		self::assertSame( $original['secret'] ?? null, $edited['secret'] ?? null );
		self::assertCount( 1, $secrets->credential_profiles( 'gh' ) );
	}

	public function test_actual_lock_rejects_invalid_options_host_before_sidecar_save(): void {
		$interaction        = new CapturingProviderProfileInteraction();
		$dashboard          = $this->dashboard();
		$this->updater_lock = new WordPressUpdaterLock();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Compare the encrypted fixture bytes without exposing credential material.
		$before = file_get_contents( $this->path );
		self::assertIsString( $before );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'label'  => 'Rejected before sidecar mutation',
				'secret' => 'test-only-rejected-profile',
			)
		);
		$had_database         = array_key_exists( 'wpdb', $GLOBALS );
		$database             = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Supply the invalid database boundary for this isolated sidecar-admission test.
		$GLOBALS['wpdb'] = new \stdClass();
		try {
			$message = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction ) );
			self::assertSame( 'Booster could not complete the credential request.', $message );
			self::assertSame( 0, $dashboard->add_message_calls );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Compare the encrypted fixture bytes without exposing credential material.
			self::assertSame( $before, file_get_contents( $this->path ) );
			self::assertNotContains( 'Rejected before sidecar mutation', array_column( $this->secrets->credential_profiles( 'fixture' ), 'label' ) );
		} finally {
			if ( $had_database ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary saved before the isolated invalid-host test.
				$GLOBALS['wpdb'] = $database;
			} else {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function successful_mutations(): array {
		return array(
			'save access'    => array(
				array(
					'action'        => 'save-access-profile',
					'provider'      => 'fixture',
					'label'         => 'Deployment access',
					'kind'          => 'api-key',
					'configuration' => array( 'tenant' => 'deployment' ),
					'secret'        => 'secret-canary-access',
				),
				'Repository credential saved.',
			),
			'delete access'  => array(
				array(
					'action'    => 'delete-access-profile',
					'provider'  => 'fixture',
					'id'        => 'credential_existing',
					'confirmed' => '1',
				),
				'Repository credential removed. Public repository lookup now uses anonymous access.',
			),
			'save webhook'   => array(
				array(
					'action'   => 'save-webhook-profile',
					'provider' => 'fixture',
					'label'    => 'Owner hook',
					'scope'    => 'owner',
					'target'   => 'workspace',
					'secret'   => 'secret-canary-webhook-secret-value',
				),
				'Webhook secret saved.',
			),
			'delete webhook' => array(
				array(
					'action'    => 'delete-webhook-profile',
					'provider'  => 'fixture',
					'id'        => 'webhook_existing',
					'confirmed' => '1',
				),
				'Webhook secret removed.',
			),
		);
	}

	/** @return array<string, array{string, string}> */
	public static function unauthorized_actions(): array {
		return array(
			'save access'        => array( 'save-access-profile', 'You do not have sufficient permissions to manage Booster credentials.' ),
			'swap access'        => array( 'swap-access-profile', 'You do not have sufficient permissions to manage Booster credentials.' ),
			'delete access'      => array( 'delete-access-profile', 'You do not have sufficient permissions to manage Booster credentials.' ),
			'save webhook'       => array( 'save-webhook-profile', 'You do not have sufficient permissions to manage Booster credentials.' ),
			'delete webhook'     => array( 'delete-webhook-profile', 'You do not have sufficient permissions to manage Booster credentials.' ),
			'validate access'    => array( 'validate-access-profile', 'You do not have sufficient permissions to manage Booster credentials.' ),
			'save public lookup' => array( 'save-public-lookup-profile', 'You do not have sufficient permissions to manage Booster Git provider settings.' ),
		);
	}

	#[DataProvider( 'unauthorized_actions' )]
	public function test_every_profile_action_stops_before_sensitive_state_is_read( string $action, string $denial ): void {
		foreach ( array( 'manage_options', 'activate_plugins' ) as $missing ) {
			$GLOBALS['ran_booster_test_capabilities']      = array( $missing => false );
			$GLOBALS['ran_booster_test_capability_checks'] = array();
			$secrets                                       = $this->secret_blocking_mock();
			$dispatcher                                    = $this->dispatcher( $this->dashboard( secrets: $secrets ), $secrets, new CapturingProviderProfileInteraction() );
			$_POST['ran_booster']                          = array(
				'action'     => $action,
				'provider'   => 'fixture',
				'id'         => 'credential_existing',
				'secret'     => 'secret-canary-must-not-be-read',
				'profile_id' => 'credential_existing',
			);

			$failure = $this->capture_runtime_exception(
				static fn () => $dispatcher->dispatch_post_requests(),
				'An unauthorized provider-profile action must terminate before parsing state.'
			);
			self::assertSame( $denial, $failure->getMessage() );
			self::assertSame(
				'manage_options' === $missing ? array( 'manage_options' ) : array( 'manage_options', 'activate_plugins' ),
				$GLOBALS['ran_booster_test_capability_checks']
			);
			self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		}
	}

	#[DataProvider( 'unauthorized_actions' )]
	public function test_every_profile_action_stops_at_its_exact_invalid_nonce_before_sensitive_state_is_read( string $action ): void {
		$GLOBALS['ran_booster_test_nonce_valid'] = false;
		$secrets                                 = $this->secret_blocking_mock();
		$dispatcher                              = $this->dispatcher( $this->dashboard( secrets: $secrets ), $secrets, new CapturingProviderProfileInteraction() );
		$_POST['ran_booster']                    = array(
			'action'     => $action,
			'provider'   => 'fixture',
			'id'         => 'credential_existing',
			'secret'     => 'secret-canary-must-not-be-read',
			'profile_id' => 'credential_existing',
		);

		$failure = $this->capture_runtime_exception(
			static fn () => $dispatcher->dispatch_post_requests(),
			'An invalid provider-profile nonce must terminate before parsing state.'
		);
		self::assertSame( 'Invalid nonce.', $failure->getMessage() );

		$expected_nonce = 'save-public-lookup-profile' === $action
			? ProviderProfileAdminController::public_lookup_nonce_action( 'fixture' )
			: ProviderProfileAdminController::nonce_action( $action, 'fixture', 'credential_existing' );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array( $expected_nonce ), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	#[DataProvider( 'unauthorized_actions' )]
	public function test_every_provider_profile_mutation_route_refuses_get_requests( string $action ): void {
		$secrets                   = $this->secret_blocking_mock();
		$dashboard                 = $this->dashboard( secrets: $secrets );
		$interaction               = new CapturingProviderProfileInteraction();
		$lookups                   = new InMemoryPublicRepositoryLookupProfileStore();
		$lookups->profiles         = array( 'fixture' => 'credential_existing' );
		$payload                   = array(
			'action'     => $action,
			'provider'   => 'fixture',
			'id'         => 'credential_existing',
			'label'      => 'Updated label',
			'confirmed'  => '1',
			'profile_id' => '',
		);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST['ran_booster']      = $payload;

		$this->dispatcher( $dashboard, $secrets, $interaction, $lookups )->dispatch_post_requests();

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertNull( $interaction->response );
		self::assertSame( array( 'fixture' => 'credential_existing' ), $lookups->profiles );
		self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );

		// Direct controller invocation also fails closed on non-POST requests.
		$controller = $this->controller( $dashboard, $secrets, lookup: $lookups );
		foreach ( array( 'GET', null ) as $method ) {
			if ( null === $method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $method;
			}
			$failure = $this->capture_runtime_exception(
				static function () use ( $controller, $action, $payload ): void {
					if ( 'save-public-lookup-profile' === $action ) {
						$controller->manage_public_lookup_profile( $payload, false );
					} elseif ( 'validate-access-profile' === $action ) {
						$controller->manage_credential_validation( $payload, false );
					} else {
						$controller->manage_credential_profiles( $payload );
					}
				},
				'Direct non-POST call to ProviderProfileAdminController must fail closed.'
			);
			self::assertSame( 'Invalid request method.', $failure->getMessage() );
		}
		self::assertNull( $interaction->response );
		self::assertSame( array( 'fixture' => 'credential_existing' ), $lookups->profiles );
		self::assertSame( array(), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
	}

	/** @return array<string, array{string, string}> */
	public static function htmx_expired_nonce_cases(): array {
		return array(
			'save access'        => array( 'save-access-profile', 'ran-booster-access-profile-error' ),
			'save public lookup' => array( 'save-public-lookup-profile', 'ran-booster-public-lookup-profile-error' ),
			'validate access'    => array( 'validate-access-profile', 'ran-booster-credential-validation-error-credential_existing' ),
		);
	}

	#[DataProvider( 'htmx_expired_nonce_cases' )]
	public function test_htmx_expired_nonce_names_expired_session_while_capability_failure_keeps_permission_denial(
		string $action,
		string $expected_region
	): void {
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
		$controller                 = $this->htmx_controller( $this->dashboard( secrets: $secrets ), $secrets, marker: 'HTMX_EXPIRED_TERMINATED' );
		$invoke                     = static function () use ( $controller, $action, $payload ): void {
			if ( 'save-public-lookup-profile' === $action ) {
				$controller->manage_public_lookup_profile( $payload, true );
			} elseif ( 'validate-access-profile' === $action ) {
				$controller->manage_credential_validation( $payload, true );
			} else {
				$controller->manage_credential_profiles( $payload );
			}
		};

		ob_start();
		try {
			$terminated = $this->capture_runtime_exception( $invoke, 'An expired HTMX nonce must terminate with a scoped refusal.' );
		} finally {
			$body = (string) ob_get_clean();
		}

		self::assertSame( 'HTMX_EXPIRED_TERMINATED', $terminated->getMessage() );
		self::assertSame( 422, $controller->captured_status );
		self::assertStringContainsString( 'id="' . $expected_region . '"', $body );
		self::assertStringContainsString( 'Your session expired. Reload the page and try again.', $body );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'] );
		if ( 'validate-access-profile' !== $action ) {
			self::assertSame( '#' . $expected_region, $controller->captured_headers['HX-Retarget'] ?? null );
			self::assertSame( 'unset', $controller->captured_headers['HX-Reselect'] ?? null );
			self::assertSame( 'outerHTML', $controller->captured_headers['HX-Reswap'] ?? null );
		}

		// A capability failure over HTMX keeps its permission denial and never claims an expired session.
		$GLOBALS['ran_booster_test_capabilities'] = array( 'activate_plugins' => false );
		$denied                                   = $this->capture_runtime_exception( $invoke, 'A capability failure must terminate before the nonce check.' );
		self::assertStringNotContainsString( 'Your session expired', $denied->getMessage() );
		self::assertStringContainsString( 'do not have sufficient permissions', $denied->getMessage() );
	}

	/** @param array<string, mixed> $request */
	#[DataProvider( 'successful_mutations' )]
	public function test_every_remaining_mutation_uses_verified_signed_success(
		array $request,
		string $expected_message
	): void {
		$interaction                        = new CapturingProviderProfileInteraction();
		$dashboard                          = $this->dashboard();
		$dashboard->fail_on_failure_message = true;
		$lookup                             = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles                   = array( 'fixture' => 'credential_existing' );
		$action                             = (string) $request['action'];
		$_GET['view']                       = str_contains( $action, 'access' ) ? 'credentials' : 'signing-secrets';
		$_POST['ran_booster']               = $request;

		$lock = $this->createMock( WordPressUpdaterLock::class );
		if ( str_contains( $action, 'access' ) ) {
			$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'credential-lock' );
			$lock->expects( self::once() )->method( 'release' )->with( 'credential-lock' )->willReturn( true );
		} else {
			$lock->expects( self::never() )->method( 'acquire' );
			$lock->expects( self::never() )->method( 'release' );
		}
		$this->updater_lock = $lock;

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, $lookup ) );
		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 'success', $response->kind );
		self::assertSame( $expected_message, $response->feedback_message );
		self::assertSame( 'core:' . $action, $response->request->operation );
		self::assertStringNotContainsString( 'secret-canary', $response->feedback_message );
		self::assertStringNotContainsString( 'secret-canary', $response->request->canonical_url );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame(
			array(
				ProviderProfileAdminController::nonce_action(
					$action,
					(string) $request['provider'],
					is_string( $request['id'] ?? null ) ? $request['id'] : null
				),
			),
			$GLOBALS['ran_booster_test_nonce_checks']
		);

		if ( 'save-access-profile' === $action ) {
			self::assertContains( 'Deployment access', array_column( $this->secrets->credential_profiles( 'fixture' ), 'label' ) );
		} elseif ( 'delete-access-profile' === $action ) {
			self::assertArrayNotHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
			self::assertSame( array(), $lookup->profiles );
		} elseif ( 'save-webhook-profile' === $action ) {
			self::assertContains( 'Owner hook', array_column( $this->secrets->webhook_profiles( 'fixture' ), 'label' ) );
		} else {
			self::assertArrayNotHasKey( 'webhook_existing', $this->secrets->webhook_profiles( 'fixture' ) );
		}
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function invalid_mutations(): array {
		return array(
			'self-destruct without date' => array(
				array(
					'action'        => 'save-access-profile',
					'provider'      => 'fixture',
					'label'         => 'Temporary access',
					'kind'          => 'api-key',
					'configuration' => array( 'tenant' => 'deployment' ),
					'secret'        => 'secret-canary-access',
					'expires_on'    => '',
					'self_destruct' => '1',
				),
				'Enter an expiry / removal date before enabling automatic removal.',
			),
			'save access'                => array(
				array(
					'action'        => 'save-access-profile',
					'provider'      => 'fixture',
					'label'         => '',
					'kind'          => 'api-key',
					'configuration' => array( 'tenant' => 'deployment' ),
					'secret'        => 'secret-canary-access',
				),
				'Enter a label for this credential.',
			),
			'delete access'              => array(
				array(
					'action'   => 'delete-access-profile',
					'provider' => 'fixture',
					'id'       => '',
				),
				'Choose a repository credential to remove.',
			),
			'save webhook'               => array(
				array(
					'action'   => 'save-webhook-profile',
					'provider' => 'fixture',
					'label'    => '',
					'scope'    => 'owner',
					'target'   => 'workspace',
					'secret'   => 'secret-canary-webhook-secret-value',
				),
				'Enter a label for this credential.',
			),
			'delete webhook'             => array(
				array(
					'action'   => 'delete-webhook-profile',
					'provider' => 'fixture',
					'id'       => '',
				),
				'Choose a webhook secret to remove.',
			),
		);
	}

	/** @param array<string, mixed> $request */
	#[DataProvider( 'invalid_mutations' )]
	public function test_expected_failures_remain_local_and_never_reflect_submitted_secrets(
		array $request,
		string $expected_message
	): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$action               = (string) $request['action'];
		$_GET['view']         = str_contains( $action, 'access' ) ? 'credentials' : 'signing-secrets';
		$_POST['ran_booster'] = $request;
		$dispatcher           = $this->dispatcher( $dashboard, $this->secrets, $interaction );

		if ( in_array( $action, array( 'save-access-profile', 'save-webhook-profile' ), true ) ) {
			$message = $this->native_failure( $dashboard, $interaction, $dispatcher );
			self::assertSame( 0, $dashboard->add_message_calls );
			self::assertSame( $expected_message, $message );
			self::assertStringNotContainsString( 'secret-canary', $message );
			return;
		}

		$response = $interaction->dispatch( $dispatcher );
		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 'validation_failure', $response->kind );
		self::assertSame( $expected_message, $response->feedback_message );
		self::assertStringNotContainsString( 'secret-canary', $response->feedback_message );
	}

	/** @param array<string, mixed> $request */
	#[DataProvider( 'successful_mutations' )]
	public function test_every_material_change_is_refused_when_the_site_disallows_file_changes( array $request ): void {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		$before               = array( $this->secrets->credential_profiles( 'fixture' ), $this->secrets->webhook_profiles( 'fixture' ) );
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$action               = (string) $request['action'];
		$_GET['view']         = str_contains( $action, 'access' ) ? 'credentials' : 'signing-secrets';
		$_POST['ran_booster'] = $request;
		$dispatcher           = $this->dispatcher( $dashboard, $this->secrets, $interaction );
		$expected             = 'This site does not allow file changes, so Booster cannot change saved credentials.';

		if ( 'save-access-profile' === $action ) {
			self::assertSame( $expected, $this->native_failure( $dashboard, $interaction, $dispatcher ) );
		} else {
			$response = $interaction->dispatch( $dispatcher );
			self::assertSame( 'validation_failure', $response->kind );
			self::assertSame( $expected, $response->feedback_message );
		}
		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( $before, array( $this->secrets->credential_profiles( 'fixture' ), $this->secrets->webhook_profiles( 'fixture' ) ) );
	}

	public function test_a_changed_secret_value_signs_its_id_into_the_native_and_enhanced_success_page(): void {
		foreach ( array( false, true ) as $enhanced ) {
			$response = $this->save_changed_webhook( 'webhook_owner', 'owner', 'owner', 'secret-canary-owner-' . ( $enhanced ? 'b' : 'a' ) . self::SECRET_PADDING, $enhanced );
			$query    = $this->canonical_query( $response );

			self::assertSame( $enhanced, $this->last_interaction?->enhanced_redirect );
			self::assertSame( 'success', $response->kind );
			// The signed result text stays the short acknowledgement; the page notice carries the list.
			self::assertSame( 'Webhook secret saved.', $response->feedback_message );
			self::assertSame( 'webhook_owner', $query[ ProviderProfileAdminController::ROTATED_SECRET ] ?? null );
			self::assertSame( ProviderProfileAdminController::rotation_args( 'fixture', 'webhook_owner' ), ProviderProfileAdminController::verified_rotation( 'fixture', $query ) );
			self::assertSame( array(), ProviderProfileAdminController::verified_rotation( 'other', $query ), 'The marker is bound to its provider.' );
			self::assertStringNotContainsString( 'secret-canary', $response->request->canonical_url );
		}
		self::assertSame( 'webhook_beta', $this->rotated_secret( $this->save_changed_webhook( 'webhook_beta', 'repository', 'owner/beta', 'secret-canary-beta' . self::SECRET_PADDING ) ) );
	}

	/** @return array<string, array{?string, string, string, string}> */
	public static function unchanged_webhook_saves(): array {
		return array(
			'label only'      => array( 'webhook_owner', 'owner', 'owner', '' ),
			'unchanged value' => array( 'webhook_owner', 'owner', 'owner', 'fixture-owner-webhook-secret-value' ),
			'new secret'      => array( null, 'repository', 'owner/zeta', 'secret-canary-new-zeta' . self::SECRET_PADDING ),
		);
	}

	#[DataProvider( 'unchanged_webhook_saves' )]
	public function test_saves_that_keep_every_secret_value_carry_no_rotation_marker(
		?string $id,
		string $scope,
		string $target,
		string $secret
	): void {
		$response = $this->save_changed_webhook( $id, $scope, $target, $secret );
		self::assertSame( 'Webhook secret saved.', $response->feedback_message );
		self::assertSame( '', $this->rotated_secret( $response ) );
	}

	public function test_a_forged_rotation_marker_is_never_verified(): void {
		$valid = ProviderProfileAdminController::rotation_args( 'fixture', 'webhook_owner' );

		self::assertSame( array(), ProviderProfileAdminController::verified_rotation( 'fixture', array( ProviderProfileAdminController::ROTATED_SECRET => 'webhook_owner' ) ) );
		self::assertSame( array(), ProviderProfileAdminController::verified_rotation( 'fixture', array( ProviderProfileAdminController::ROTATED_SECRET => 'webhook_other' ) + $valid ) );
		self::assertSame( array(), ProviderProfileAdminController::verified_rotation( 'fixture', array( ProviderProfileAdminController::ROTATED_SECRET_NONCE => 'forged' ) + $valid ) );
		self::assertSame( array(), ProviderProfileAdminController::verified_rotation( 'fixture', array( ProviderProfileAdminController::ROTATED_SECRET => array( 'webhook_owner' ) ) + $valid ) );
	}

	public function test_automatic_removal_uses_the_recorded_expiry_as_its_encrypted_deadline(): void {
		$expires_on           = gmdate( 'Y-m-d', time() + 30 * 86400 );
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$expiry_observations  = new InMemoryCredentialExpiryObservationStore();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'label'         => 'Temporary access',
				'expires_on'    => $expires_on,
				'self_destruct' => '1',
			)
		);

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, expiry_observations: $expiry_observations ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		self::assertSame( 'success', $response->kind );
		$profiles = array_values(
			array_filter(
				$this->secrets->credential_profiles( 'fixture' ),
				static fn ( array $profile ): bool => 'Temporary access' === $profile['label']
			)
		);
		self::assertCount( 1, $profiles );
		self::assertTrue( $profiles[0]['self_destruct'] );
		self::assertSame( $expires_on, $profiles[0]['destroy_on'] );
		$observation = $expiry_observations->get( 'fixture', $profiles[0]['id'] );
		self::assertArrayHasKey( 'manual_expires_on', $observation );
		self::assertSame( $expires_on, $observation['manual_expires_on'] ?? null );
	}

	public function test_known_provider_expiry_rejects_alater_submitted_date_before_saving(): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$expiry_observations  = $this->observed_expiry();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'            => 'credential_existing',
				'label'         => 'Changed label',
				'configuration' => array( 'tenant' => 'existing' ),
				'secret'        => '',
				'expires_on'    => '2026-09-11',
			)
		);

		$message = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction, expiry_observations: $expiry_observations ) );
		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 'The expiry / removal date cannot be later than the expiry reported by the Git provider.', $message );
		self::assertSame( 'Existing credential', $this->secrets->credential_profiles( 'fixture' )['credential_existing']['label'] );
	}

	public function test_past_automatic_removal_date_is_rejected_on_expires_on_without_overwriting_existing_credential(): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'             => 'credential_existing',
				'label'          => 'Replaced label',
				'configuration'  => array( 'tenant' => 'existing' ),
				'secret'         => 'replacement-secret-must-not-write',
				'require_secret' => '1',
				'expires_on'     => gmdate( 'Y-m-d', time() - 86400 ),
				'self_destruct'  => '1',
			)
		);

		$expected = 'The automatic removal date must be today or a future date (UTC).';
		$message  = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction ) );
		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( $expected, $message );
		self::assertSame( array( 'expires_on' => $expected ), ProviderProfileAdminController::take_field_errors( 'fixture' ) );
		$stored = $this->secrets->credential_material( 'fixture', 'credential_existing' );
		self::assertSame( array( 'Existing credential', 'fixture-existing-access-secret' ), array( $stored['label'] ?? null, $stored['secret'] ?? null ) );
	}

	public function test_unchanged_provider_fallback_does_not_become_amanual_expiry(): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$expiry_observations  = $this->observed_expiry();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'            => 'credential_existing',
				'label'         => 'Renamed credential',
				'configuration' => array( 'tenant' => 'existing' ),
				'secret'        => '',
				'expires_on'    => '2026-09-10',
			)
		);

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, expiry_observations: $expiry_observations ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		self::assertSame( 'success', $response->kind );
		$observation = $expiry_observations->get( 'fixture', 'credential_existing' );
		self::assertArrayHasKey( 'provider_expires_at', $observation );
		self::assertSame( '2026-09-10T12:00:00Z', $observation['provider_expires_at'] ?? null );
		self::assertArrayNotHasKey( 'manual_expires_on', $observation );
	}

	public function test_replacement_does_not_inherit_the_previous_tokens_provider_expiry(): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$expiry_observations  = $this->observed_expiry();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'            => 'credential_existing',
				'label'         => 'Replacement credential',
				'configuration' => array( 'tenant' => 'existing' ),
				'secret'        => 'replacement-secret-canary',
				'expires_on'    => '',
			)
		);

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, expiry_observations: $expiry_observations ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		self::assertSame( 'success', $response->kind );
		self::assertSame( array( 'event_generation' => 1 ), $expiry_observations->get( 'fixture', 'credential_existing' ) );
		self::assertSame( 'Replacement credential', $this->secrets->credential_profiles( 'fixture' )['credential_existing']['label'] );
	}

	/** @return array<string, array{CredentialValidationResult, string}> */
	public static function accepted_checks(): array {
		return array(
			'known expiry'        => array( CredentialValidationResult::valid( CredentialExpiryReport::known( '2027-11-13T08:30:00Z' ) ), ' It expires on November 13, 2027.' ),
			'unknown expiry'      => array( CredentialValidationResult::valid( CredentialExpiryReport::unknown() ), ' Fixture accepted it but did not report an expiry date.' ),
			'expiry not reported' => array( CredentialValidationResult::valid(), ' Fixture accepted it but did not report an expiry date.' ),
		);
	}

	#[DataProvider( 'accepted_checks' )]
	public function test_saving_a_new_secret_checks_it_once_before_saving( CredentialValidationResult $result, string $check ): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$database                                = new ActivityConnection();
		$events                                  = $this->recording_lock();
		$expiry                                  = new InMemoryCredentialExpiryObservationStore();
		$checked                                 = array();
		$this->use_checking_provider(
			function ( string $id ) use ( $events, &$checked, $result ): CredentialValidationResult {
				$events->append( 'check' );
				$material  = $this->secrets->credential_material( 'fixture', $id );
				$checked[] = array( $id, is_array( $material ) ? ( $material['source'] ?? null ) : null );
				self::assertStringStartsWith( 'tmp_', $id );
				self::assertSame( 'Deployment access', is_array( $material ) ? ( $material['label'] ?? null ) : null );
				self::assertArrayNotHasKey( $id, $this->secrets->credential_profiles( 'fixture' ) );
				$this->assert_secrets_lock_is_free();
				return $result;
			}
		);
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request();

		$response = $this->dispatch_save( $expiry, new ActivityStore( $database, 'test_activity' ) );

		self::assertSame( 'success', $response->kind );
		self::assertSame( 'Repository credential saved.' . $check, $response->feedback_message );
		self::assertSame( array( 'check', 'lock', 'unlock' ), $events->getArrayCopy() );
		self::assertCount( 1, $checked );
		self::assertSame( 'temporary', $checked[0][1] );
		$saved = array_values( array_filter( $this->secrets->credential_profiles( 'fixture' ), static fn ( array $profile ): bool => 'Deployment access' === $profile['label'] ) );
		self::assertCount( 1, $saved );
		$saved_id = $saved[0]['id'];
		self::assertNotNull( $this->secrets->credential_material_tag( 'fixture', $saved_id ) );
		self::assertSame( $result->expiry?->expires_at, $expiry->get( 'fixture', $saved_id )['provider_expires_at'] ?? null );
		self::assertSame( 'credential.validate', $database->inserted[0]['operation'] ?? null );
		$completion = end( $database->prepared );
		self::assertIsArray( $completion );
		self::assertSame( array( 'succeeded', 'credential.valid' ), array_slice( $completion['args'], 0, 2 ) );
	}

	public function test_replacing_a_secret_records_the_new_secrets_expiry_instead_of_asking_for_validate(): void {
		$events  = $this->recording_lock();
		$checked = array();
		$this->use_checking_provider(
			function ( string $id ) use ( $events, &$checked ): CredentialValidationResult {
				$events->append( 'check' );
				$material  = $this->secrets->credential_material( 'fixture', $id );
				$checked[] = is_array( $material ) ? ( $material['secret'] ?? null ) : null;
				self::assertStringStartsWith( 'tmp_', $id );
				$this->assert_secrets_lock_is_free();
				return CredentialValidationResult::valid( CredentialExpiryReport::known( '2027-11-13T08:30:00Z' ) );
			}
		);
		$expiry     = $this->observed_expiry();
		$before_tag = $this->secrets->credential_material_tag( 'fixture', 'credential_existing' );
		self::assertSame( '2026-09-10T12:00:00Z', $expiry->get( 'fixture', 'credential_existing' )['provider_expires_at'] ?? null );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'            => 'credential_existing',
				'label'         => 'Replacement credential',
				'configuration' => array( 'tenant' => 'existing' ),
				'secret'        => 'replacement-secret-canary',
				'expires_on'    => '',
			)
		);

		$response = $this->dispatch_save( $expiry );

		self::assertSame( 'success', $response->kind );
		self::assertSame( 'Repository credential replaced. It expires on November 13, 2027.', $response->feedback_message );
		self::assertSame( array( 'check', 'lock', 'unlock' ), $events->getArrayCopy() );
		self::assertSame( array( 'replacement-secret-canary' ), $checked );
		self::assertNotSame( $before_tag, $this->secrets->credential_material_tag( 'fixture', 'credential_existing' ) );
		// The previous secret's 2026-09-10 observation no longer applies; only the new secret's check is current.
		self::assertSame( '2027-11-13T08:30:00Z', $expiry->get( 'fixture', 'credential_existing' )['provider_expires_at'] ?? null );
	}

	public function test_replace_with_require_secret_rejects_blank_secret_and_never_reports_saved(): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$before_secret        = $this->secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null;
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'             => 'credential_existing',
				'label'          => 'Attempted label change',
				'configuration'  => array( 'tenant' => 'existing' ),
				'secret'         => '   ',
				'require_secret' => '1',
			)
		);

		$message = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 'Enter a new credential secret to replace the saved one.', $message );
		self::assertSame( 'Existing credential', $this->secrets->credential_profiles( 'fixture' )['credential_existing']['label'] );
		self::assertSame( $before_secret, $this->secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null );
	}

	public function test_install_return_sets_credential_saved_on_add_and_preserves_access_on_replace_for_htmx_and_native(): void {
		$dashboard  = $this->dashboard();
		$controller = $this->htmx_controller( $dashboard, $this->secrets, marker: 'INSTALL_RETURN_TERMINATED' );
		$run_return = function ( array $overrides, bool $replace = false ) use ( $controller ): string {
			$nonce_id = $replace ? 'credential_existing' : null;
			$defaults = $replace
				? array(
					'id'             => 'credential_existing',
					'label'          => 'Existing credential',
					'configuration'  => array( 'tenant' => 'existing' ),
					'require_secret' => '1',
				)
				: array();
			$controller->reset_captured();
			$_POST['_wpnonce']          = wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-access-profile', 'fixture', $nonce_id ) );
			$_SERVER['HTTP_HX_REQUEST'] = 'true';
			$_GET['view']               = 'credentials';
			$terminated                 = $this->capture_runtime_exception(
				fn () => $controller->manage_credential_profiles( $this->access_request( $overrides + $defaults ) ),
				'Expected HTMX install return to terminate response.'
			);
			self::assertSame( 'INSTALL_RETURN_TERMINATED', $terminated->getMessage() );
			return $controller->captured_headers['HX-Redirect'] ?? '';
		};

		// 1. Add a credential over HTMX returns HX-Redirect with credential_saved and retry_lookup=1.
		$add_redirect = $run_return(
			array(
				'label'             => 'Added from lookup',
				'secret'            => 'new-secret-canary',
				'return_page'       => 'ran-booster-plugins-create',
				'return_repository' => 'acme/private-plugin',
			)
		);
		self::assertSame( 200, $controller->captured_status );
		self::assertStringContainsString( 'page=ran-booster-plugins-create', $add_redirect );
		self::assertStringContainsString( 'credential_saved=', $add_redirect );
		self::assertStringContainsString( 'retry_lookup=1', $add_redirect );
		self::assertStringNotContainsString( 'return_mode=replace', $add_redirect );

		// 2. Replace a credential sets return_mode=replace and omits credential_saved.
		$replace_redirect = $run_return(
			array(
				'secret'            => 'replaced-secret-canary',
				'return_page'       => 'ran-booster-themes-create',
				'return_repository' => 'acme/public-theme',
			),
			replace: true
		);
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		self::assertStringContainsString( 'page=ran-booster-themes-create', $replace_redirect );
		self::assertStringContainsString( 'return_mode=replace', $replace_redirect );
		self::assertStringContainsString( 'retry_lookup=1', $replace_redirect );
		self::assertStringNotContainsString( 'credential_saved=', $replace_redirect, 'Replacing the site Lookup credential must never switch Repository access away from Default / public repository.' );

		// 3. Dashboard::get_plugins_create() omits return_credential_id whenever return_mode=replace.
		$_GET = array(
			'credential_saved' => 'credential_existing',
			'return_mode'      => 'replace',
		);
		try {
			$replace_view = $dashboard->get_plugins_create();
			self::assertIsArray( $replace_view );
			self::assertSame( '', $replace_view['return_credential_id'] ?? '' );
			unset( $_GET['return_mode'] );
			$add_view = $dashboard->get_plugins_create();
			self::assertIsArray( $add_view );
			self::assertSame( 'credential_existing', $add_view['return_credential_id'] ?? null );
		} finally {
			$_GET = array();
		}

		// 4. Connect and relink targets survive the credential save redirect, while invalid identifiers are dropped.
		$connect_redirect = $run_return(
			array(
				'label'             => 'Added for connect',
				'secret'            => 'connect-secret-canary',
				'return_page'       => 'ran-booster-plugins-create',
				'return_repository' => 'acme/private-plugin',
				'return_connect'    => 'acme-plugin/acme-plugin.php',
			)
		);
		self::assertStringContainsString( 'connect=acme-plugin%2Facme-plugin.php', $connect_redirect );
		self::assertStringContainsString( 'repository=acme%2Fprivate-plugin', $connect_redirect );
		self::assertStringNotContainsString( 'connect-secret-canary', $connect_redirect );

		$relink_redirect = $run_return(
			array(
				'secret'            => 'relink-secret-canary',
				'return_page'       => 'ran-booster-themes-create',
				'return_repository' => 'acme/private-theme',
				'return_relink'     => 'acme-theme',
			),
			replace: true
		);
		self::assertStringContainsString( 'relink=acme-theme', $relink_redirect );
		self::assertStringContainsString( 'return_mode=replace', $relink_redirect );
		self::assertStringNotContainsString( 'credential_saved=', $relink_redirect );
		self::assertStringNotContainsString( 'relink-secret-canary', $relink_redirect );

		$invalid_target_redirect = $run_return(
			array(
				'secret'            => 'invalid-target-canary',
				'return_page'       => 'ran-booster-plugins-create',
				'return_repository' => 'acme/private-plugin',
				'return_connect'    => '../evil.php',
			),
			replace: true
		);
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		self::assertStringNotContainsString( 'connect=', $invalid_target_redirect );
		self::assertStringNotContainsString( 'relink=', $invalid_target_redirect );
		self::assertStringNotContainsString( 'invalid-target-canary', $invalid_target_redirect );
		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
	}

	/** @return array<string, array{array<string, string>, string}> */
	public static function metadata_only_saves(): array {
		return array(
			'label'                       => array( array( 'label' => 'Renamed credential' ), 'Repository credential saved.' ),
			'manual expiry'               => array( array( 'expires_on' => '2027-08-01' ), 'Repository credential saved.' ),
			'automatic removal'           => array(
				array(
					'expires_on'    => '2027-08-01',
					'self_destruct' => '1',
				),
				'Repository credential saved with automatic removal enabled.',
			),
			'empty secret with new label' => array(
				array(
					'label'  => 'Another label',
					'secret' => '   ',
				),
				'Repository credential saved.',
			),
		);
	}

	/** @param array<string, string> $changes */
	#[DataProvider( 'metadata_only_saves' )]
	public function test_a_save_that_keeps_the_secret_does_not_check_it( array $changes, string $message ): void {
		$calls = 0;
		// Counted rather than failed inside the stub: the save path catches a throwing check.
		$this->use_checking_provider(
			static function () use ( &$calls ): CredentialValidationResult {
				++$calls;
				return CredentialValidationResult::valid();
			}
		);
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $changes + $this->access_request(
			array(
				'id'            => 'credential_existing',
				'label'         => 'Existing credential',
				'configuration' => array( 'tenant' => 'existing' ),
				'secret'        => '',
			)
		);

		$response = $this->dispatch_save( new InMemoryCredentialExpiryObservationStore() );

		self::assertSame( 0, $calls );
		self::assertSame( 'success', $response->kind );
		self::assertSame( $message, $response->feedback_message );
		self::assertSame( 'fixture-existing-access-secret', $this->secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null );
	}

	/** @return array<string, array{\Closure(): CredentialValidationResult, string, string}> */
	public static function transient_failed_checks(): array {
		return array(
			'rate limited'     => array(
				static fn (): CredentialValidationResult => CredentialValidationResult::rate_limited( new ProviderFailure( 'rate_limited', 429, 180 ) ),
				'Repository credential saved. The Git provider rate limit has been reached. Try again in about 3 minutes.',
				'"reason":"rate_limited"',
			),
			'unreachable'      => array(
				static fn (): CredentialValidationResult => CredentialValidationResult::unavailable(),
				'Repository credential saved. The repository provider could not validate this credential. Try again later.',
				'',
			),
			'invalid response' => array(
				static fn (): CredentialValidationResult => CredentialValidationResult::invalid_response(),
				'Repository credential saved. The repository provider returned an invalid credential-validation response.',
				'',
			),
			'throws'           => array(
				static function (): CredentialValidationResult {
					throw new \RuntimeException( 'Authorization: Bearer confidential-fixture-secret' );
				},
				'Repository credential saved. Booster could not check it with the Git provider. Use Validate to try again.',
				'"exception_class":"RuntimeException"',
			),
		);
	}

	/** @param \Closure(): CredentialValidationResult $check */
	#[DataProvider( 'transient_failed_checks' )]
	public function test_a_transient_failed_check_saves_the_secret_with_warning_outcome( \Closure $check, string $message, string $logged ): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$database                                = new ActivityConnection();
		$expiry                                  = new InMemoryCredentialExpiryObservationStore();
		$this->start_log_capture();
		$this->use_checking_provider( $check );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request();

		$response = $this->dispatch_save( $expiry, new ActivityStore( $database, 'test_activity' ) );

		self::assertSame( 'warning', $response->kind );
		self::assertSame( $message, $response->feedback_message );
		$saved = array_values( array_filter( $this->secrets->credential_profiles( 'fixture' ), static fn ( array $profile ): bool => 'Deployment access' === $profile['label'] ) );
		self::assertCount( 1, $saved );
		self::assertSame( 'secret-canary-access', $this->secrets->credential_material( 'fixture', $saved[0]['id'] )['secret'] ?? null );
		self::assertSame( array(), $expiry->get( 'fixture', $saved[0]['id'] ) );
		$completion = end( $database->prepared );
		self::assertIsArray( $completion );
		self::assertSame( 'failed', $completion['args'][0] );
		$lines = implode( "\n", $this->captured_log_lines() );
		self::assertStringNotContainsString( 'confidential', $lines . $response->feedback_message );
		self::assertStringNotContainsString( 'secret-canary-access', $lines );
		if ( '' !== $logged ) {
			self::assertStringContainsString( $logged, $lines );
			self::assertStringContainsString( '"operation":"credential_validation"', $lines );
		}
	}

	/** @return array<string, array{?string}> */
	public static function rejection_modes(): array {
		return array(
			'new credential'     => array( null ),
			'replace credential' => array( 'credential_existing' ),
		);
	}

	#[DataProvider( 'rejection_modes' )]
	public function test_definite_provider_rejection_aborts_before_lock_and_preserves_disk( ?string $existing_id ): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$database                                = new ActivityConnection();
		$events                                  = $this->recording_lock();
		$this->use_checking_provider(
			static function () use ( $events ): CredentialValidationResult {
				$events->append( 'check' );
				return CredentialValidationResult::invalid();
			}
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify encrypted sidecar bytes remain unchanged on definite rejection.
		$before_bytes         = file_get_contents( $this->path );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'     => $existing_id ?? '',
				'secret' => 'rejected-secret-canary',
			)
		);
		$dashboard            = $this->dashboard();
		$interaction          = new CapturingProviderProfileInteraction();
		$dispatcher           = $this->dispatcher( $dashboard, $this->secrets, $interaction, activity: new ActivityStore( $database, 'test_activity' ) );
		$error                = $this->native_failure( $dashboard, $interaction, $dispatcher );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 'The repository provider rejected this credential.', $error );
		self::assertSame( array( 'secret' => 'The repository provider rejected this credential.' ), ProviderProfileAdminController::take_field_errors( 'fixture' ) );
		self::assertSame( array( 'check' ), $events->getArrayCopy() );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verify encrypted sidecar bytes remain unchanged on definite rejection.
		self::assertSame( $before_bytes, file_get_contents( $this->path ) );
		self::assertSame( 'fixture-existing-access-secret', $this->secrets->credential_material( 'fixture', 'credential_existing' )['secret'] ?? null );
		$completion = end( $database->prepared );
		self::assertIsArray( $completion );
		self::assertSame( array( 'rejected', 'credential.invalid' ), array_slice( $completion['args'], 0, 2 ) );
	}

	public function test_automatic_removal_confirmation_keeps_the_check_result_and_earlier_provider_deadline(): void {
		$manual   = gmdate( 'Y-m-d', time() + 60 * 86400 );
		$provider = gmdate( 'Y-m-d', time() + 30 * 86400 );
		$this->use_checking_provider(
			static fn (): CredentialValidationResult => CredentialValidationResult::valid( CredentialExpiryReport::known( $provider . 'T00:00:00Z' ) )
		);
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'expires_on'    => $manual,
				'self_destruct' => '1',
			)
		);

		$response = $this->dispatch_save( new InMemoryCredentialExpiryObservationStore() );

		self::assertSame( 'success', $response->kind );
		self::assertSame(
			'Repository credential saved with automatic removal enabled. It expires on ' . PackageStatusProjection::format_site_date( $provider . 'T00:00:00Z', true ) . '.',
			$response->feedback_message
		);
		$saved = array_values( array_filter( $this->secrets->credential_profiles( 'fixture' ), static fn ( array $profile ): bool => 'Deployment access' === $profile['label'] ) );
		self::assertCount( 1, $saved );
		// The earlier provider expiry becomes the encrypted removal deadline.
		self::assertSame( $provider, $this->secrets->credential_material( 'fixture', $saved[0]['id'] )['destroy_on'] ?? null );
	}

	public function test_credential_save_confirmation_formats_provider_expiry_in_site_timezone_and_date_format(): void {
		$previous_timezone                           = $GLOBALS['ran_booster_test_timezone'] ?? null;
		$previous_options                            = $GLOBALS['ran_booster_storage_test_options'] ?? null;
		$GLOBALS['ran_booster_test_timezone']        = new \DateTimeZone( 'America/New_York' );
		$GLOBALS['ran_booster_storage_test_options'] = array( 'date_format' => 'j M Y' );
		try {
			$this->use_checking_provider(
				static fn (): CredentialValidationResult => CredentialValidationResult::valid( CredentialExpiryReport::known( '2027-11-13T01:30:00Z' ) )
			);
			$_GET['view']         = 'credentials';
			$_POST['ran_booster'] = $this->access_request();

			$response = $this->dispatch_save( new InMemoryCredentialExpiryObservationStore() );
			self::assertSame( 'success', $response->kind );
			self::assertSame( 'Repository credential saved. It expires on 12 Nov 2027.', $response->feedback_message );
		} finally {
			if ( null === $previous_timezone ) {
				unset( $GLOBALS['ran_booster_test_timezone'] );
			} else {
				$GLOBALS['ran_booster_test_timezone'] = $previous_timezone;
			}
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_storage_test_options'] );
			} else {
				$GLOBALS['ran_booster_storage_test_options'] = $previous_options;
			}
		}
	}

	/** @return array<string, array{array<string, mixed>, string, string}> */
	public static function evidence_invalidation_edits(): array {
		return array(
			'secret replacement'   => array(
				array(
					'id'            => 'credential_existing',
					'label'         => 'Replacement credential',
					'configuration' => array( 'tenant' => 'existing' ),
					'secret'        => 'replacement-secret-canary',
				),
				'secret',
				'replacement-secret-canary',
			),
			'configuration change' => array(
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
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'evidence_invalidation_edits' )]
	public function test_credential_edit_invalidates_evidence_before_persisting(
		array $overrides,
		string $check_field,
		string $expected_after
	): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$evidence             = new ReplacementAwareBranchCheckEvidenceStore(
			function () use ( $check_field, $expected_after ): bool {
				$material = $this->secrets->credential_material( 'fixture', 'credential_existing' );
				$actual   = 'secret' === $check_field
					? ( $material['secret'] ?? null )
					: ( $material['configuration']['tenant'] ?? null );
				return $expected_after === $actual;
			}
		);
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request( $overrides );

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, branch_check_evidence: $evidence ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		self::assertSame( 'success', $response->kind );
		self::assertSame( array( 'fixture:credential_existing' ), $evidence->invalidated_profiles );
		self::assertFalse( $evidence->replacement_was_persisted );
		if ( 'tenant' === $check_field ) {
			self::assertSame( $expected_after, $this->secrets->credential_profiles( 'fixture' )['credential_existing']['configuration']['tenant'] );
		}
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'evidence_invalidation_edits' )]
	public function test_credential_edit_does_not_persist_when_evidence_invalidation_fails(
		array $overrides,
		string $check_field,
		string $expected_after
	): void {
		unset( $check_field, $expected_after );
		$interaction    = new CapturingProviderProfileInteraction();
		$dashboard      = $this->dashboard();
		$profile_before = $this->secrets->credential_profiles( 'fixture' )['credential_existing'];
		$material       = $this->secrets->credential_material( 'fixture', 'credential_existing' );
		self::assertNotNull( $material );
		$secret_before        = $material['secret'];
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request( $overrides );

		$this->native_failure(
			$dashboard,
			$interaction,
			$this->dispatcher( $dashboard, $this->secrets, $interaction, branch_check_evidence: new ThrowingBranchCheckEvidenceStore() )
		);
		self::assertSame( $profile_before, $this->secrets->credential_profiles( 'fixture' )['credential_existing'] );
		$material = $this->secrets->credential_material( 'fixture', 'credential_existing' );
		self::assertNotNull( $material );
		self::assertSame( $secret_before, $material['secret'] );
	}

	public function test_credential_deletion_invalidates_evidence_only_after_removing_secret_material(): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$lookup               = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles     = array( 'fixture' => 'credential_existing' );
		$evidence             = new ReplacementAwareBranchCheckEvidenceStore(
			fn (): bool => null === $this->secrets->credential_material( 'fixture', 'credential_existing' )
		);
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request();

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, $lookup, branch_check_evidence: $evidence ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		self::assertSame( 'success', $response->kind );
		self::assertSame( array( 'fixture:credential_existing' ), $evidence->invalidated_profiles );
		self::assertTrue( $evidence->replacement_was_persisted );
	}

	public function test_credential_deletion_clears_the_deleted_default_even_when_evidence_invalidation_fails(): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$lookup               = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles     = array( 'fixture' => 'credential_existing' );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request();

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, $lookup, branch_check_evidence: new ThrowingBranchCheckEvidenceStore() ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		self::assertSame( 'success', $response->kind );
		self::assertSame( 'Repository credential removed. Public repository lookup now uses anonymous access.', $response->feedback_message );
		self::assertArrayNotHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame( array(), $lookup->profiles );
	}

	public function test_access_profile_lock_contention_fails_before_credential_deletion(): void {
		$interaction      = new CapturingProviderProfileInteraction();
		$dashboard        = $this->dashboard();
		$lookup           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->profiles = array( 'fixture' => 'credential_existing' );
		$lock             = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'acquire' )->willThrowException( new \RuntimeException( 'busy' ) );
		$lock->expects( self::never() )->method( 'release' );
		$this->updater_lock   = $lock;
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request();

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, $lookup ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 1, $dashboard->add_failure_message_calls );
		self::assertSame( 'unexpected_failure', $response->kind );
		self::assertSame( 'We could not complete that request. Please try again.', $response->feedback_message );
		self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame( array( 'fixture' => 'credential_existing' ), $lookup->profiles );
		// A failure no lock refused carries no owner.
		self::assertStringNotContainsString( 'ran_booster_interaction_lock', (string) $interaction->url );
	}

	public function test_access_profile_lock_release_failure_does_not_report_save_success(): void {
		$interaction = new CapturingProviderProfileInteraction();
		$dashboard   = $this->dashboard();
		$lock        = $this->createMock( WordPressUpdaterLock::class );
		$lock->expects( self::once() )->method( 'acquire' )->willReturn( 'credential-lock' );
		$lock->expects( self::once() )->method( 'release' )->with( 'credential-lock' )->willReturn( false );
		$this->updater_lock   = $lock;
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'label'  => 'Contended credential',
				'secret' => 'secret-canary-release-failure',
			)
		);

		$message = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction ) );
		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 'Booster could not complete the credential request.', $message );
		self::assertContains( 'Contended credential', array_column( $this->secrets->credential_profiles( 'fixture' ), 'label' ) );
	}

	/** @return array<string, array{array<string, mixed>, string, bool}> */
	public static function unavailable_storage_mutations(): array {
		$cases = array();
		$valid = self::successful_mutations();
		foreach (
			array(
				'save access'    => 'save_credential',
				'delete access'  => 'delete_credential',
				'save webhook'   => 'save_webhook',
				'delete webhook' => 'delete_webhook',
			) as $name => $method
		) {
			$cases[ $name . ' native' ]   = array( $valid[ $name ][0], $method, false );
			$cases[ $name . ' enhanced' ] = array( $valid[ $name ][0], $method, true );
		}
		return $cases;
	}

	/** @param array<string, mixed> $request */
	#[DataProvider( 'unavailable_storage_mutations' )]
	public function test_unavailable_storage_directs_administrators_to_settings( array $request, string $method, bool $enhanced ): void {
		$exception = new SecretsStorageUnavailable( 'fixture-host /private/fixture/store.json secret-canary' );
		$expected  = 'Encrypted credential storage is unavailable. Open Secure credential storage to set it up or repair it.';

		if ( ! $enhanced ) {
			$result = $this->dispatch_native_storage_failure( $request, $method, $exception );
			if ( is_string( $result ) ) {
				self::assertSame( $expected, $result );
			} else {
				self::assertSame( 'validation_failure', $result->kind );
				self::assertSame( $expected, $result->feedback_message );
			}
			return;
		}

		list( $interaction, $capture ) = $this->dispatch_htmx_storage_failure( $request, $method, $exception );
		$html                          = $capture->body;
		$action                        = (string) $request['action'];
		self::assertTrue( $capture->terminated );
		self::assertSame( 422, $interaction->status );
		$error_region = $interaction->facade()->provider_profile_request( $action, 'fixture' )->error_region_id;
		self::assertSame( '#' . $error_region, $interaction->retarget );
		self::assertStringContainsString( 'id="' . $error_region . '"', $html );
		self::assertNull( $interaction->response );
		self::assertStringContainsString( $expected, wp_strip_all_tags( $html ) );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>', $html );
		self::assertStringNotContainsString( 'fixture-host', $html );
		self::assertStringNotContainsString( '/private/fixture/', $html );
		self::assertStringNotContainsString( 'secret-canary', $html );
	}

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
	public function test_multibyte_unavailable_storage_translation_preserves_signed_response_bound(
		string $translated,
		string $expected_signed,
		bool $check_native_save_access
	): void {
		$gettext_key = 'Encrypted credential storage is unavailable. Open %1$sSecure credential storage%2$s to set it up or repair it.';
		$source      = 'Encrypted credential storage is unavailable. Open Secure credential storage to set it up or repair it.';
		if ( ' Secure storage hint. ' === $translated ) {
			self::assertSame( 22, strlen( $translated ) );
		} elseif ( $translated === $expected_signed ) {
			self::assertLessThanOrEqual( 255, strlen( $translated ) );
		} elseif ( ! $check_native_save_access ) {
			self::assertGreaterThan( 255, strlen( $translated ) );
		}

		$GLOBALS['ran_booster_repository_admin_translations'] = array( 'ran-booster' => array( $gettext_key => $translated ) );
		$exception = new SecretsStorageUnavailable( 'fixture-host /private/fixture/store.json secret-canary' );
		$valid     = self::successful_mutations();

		if ( $check_native_save_access ) {
			self::assertSame( $source, $this->dispatch_native_storage_failure( $valid['save access'][0], 'save_credential', $exception ) );
		}

		foreach (
			array(
				'save webhook'   => 'save_webhook',
				'delete access'  => 'delete_credential',
				'delete webhook' => 'delete_webhook',
			) as $name => $method
		) {
			$response = $this->dispatch_native_storage_failure( $valid[ $name ][0], $method, $exception );
			self::assertInstanceOf( CapturedProviderProfileResponse::class, $response );
			self::assertSame( 'validation_failure', $response->kind );
			self::assertSame( $expected_signed, $response->feedback_message );
			self::assertLessThanOrEqual( 255, strlen( $response->feedback_message ) );
			self::assertStringNotContainsString( 'secret-canary', $response->feedback_message );
			self::assertStringNotContainsString( '/private/fixture/', $response->feedback_message );
		}

		foreach (
			array(
				'save access'    => 'save_credential',
				'delete access'  => 'delete_credential',
				'save webhook'   => 'save_webhook',
				'delete webhook' => 'delete_webhook',
			) as $name => $method
		) {
			list( $interaction, $capture ) = $this->dispatch_htmx_storage_failure( $valid[ $name ][0], $method, $exception );
			$html                          = $capture->body;
			self::assertTrue( $capture->terminated );
			self::assertSame( 422, $interaction->status );
			self::assertStringContainsString( $expected_signed, wp_strip_all_tags( $html ) );
			self::assertStringNotContainsString( 'fixture-host', $html );
			self::assertStringNotContainsString( '/private/fixture/', $html );
			self::assertStringNotContainsString( 'secret-canary', $html );
		}
	}

	public function test_long_multibyte_validation_errors_truncate_on_utf8_boundaries(): void {
		// 153 Devanagari characters plus two ASCII bytes = 461 UTF-8 bytes so byte 252 lands mid-character.
		$long_message = 'a' . str_repeat( 'क', 153 ) . 'z';
		self::assertSame( 461, strlen( $long_message ) );
		$valid = self::successful_mutations();

		foreach (
			array(
				'invalid credential input' => new InvalidCredentialInput( InvalidCredentialInput::INVALID_SECRET_SHAPE, $long_message ),
				'credential request error' => new CredentialRequestException( $long_message ),
			) as $exception
		) {
			foreach (
				array(
					'delete access'  => 'delete_credential',
					'save webhook'   => 'save_webhook',
					'delete webhook' => 'delete_webhook',
				) as $name => $method
			) {
				$response = $this->dispatch_native_storage_failure( $valid[ $name ][0], $method, $exception );
				self::assertInstanceOf( CapturedProviderProfileResponse::class, $response );
				self::assertSame( 'validation_failure', $response->kind );
				self::assertSame( 1, preg_match( '//u', $response->feedback_message ) );
				self::assertLessThanOrEqual( 255, strlen( $response->feedback_message ) );
				self::assertStringEndsWith( '...', $response->feedback_message );
				self::assertStringStartsWith( 'aक', $response->feedback_message );
			}

			foreach (
				array(
					'save access'    => 'save_credential',
					'delete access'  => 'delete_credential',
					'save webhook'   => 'save_webhook',
					'delete webhook' => 'delete_webhook',
				) as $name => $method
			) {
				list( $interaction, $capture ) = $this->dispatch_htmx_storage_failure( $valid[ $name ][0], $method, $exception );
				self::assertTrue( $capture->terminated );
				self::assertSame( 422, $interaction->status );
				self::assertSame( 1, preg_match( '//u', $capture->body ) );
				self::assertStringContainsString( 'aक', $capture->body );
				self::assertStringContainsString( '...', $capture->body );
			}
		}
	}

	public function test_unexpected_storage_failure_uses_only_generic_response_copy(): void {
		$secrets              = $this->failing_secrets_mock( 'save_credential', new \RuntimeException( 'secret-canary-storage-fault' ), false );
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard( secrets: $secrets );
		$_POST['ran_booster'] = $this->access_request( array( 'secret' => 'secret-canary-unexpected' ) );
		$_GET['view']         = 'credentials';

		$message = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $secrets, $interaction ) );
		self::assertSame( 'Booster could not complete the credential request.', $message );
		self::assertStringNotContainsString( 'secret-canary', $message );
	}

	public function test_closed_provider_input_failure_remains_actionable_and_never_reflects_the_credential_secret(): void {
		$secrets = $this->createMock( SecretsFile::class );
		$secrets->method( 'credential_profiles' )->willReturn(
			array(
				'credential_existing' => array(
					'configured' => true,
					'label'      => 'Existing credential',
				),
			)
		);
		$secrets->expects( self::once() )
			->method( 'save_credential' )
			->willThrowException(
				new InvalidCredentialInput(
					InvalidCredentialInput::CREDENTIAL_KIND_MISMATCH,
					'The submitted credential does not match the selected credential kind. Choose the matching kind or enter another credential secret.'
				)
			);
		$interaction         = new CapturingProviderProfileInteraction();
		$dashboard           = $this->dashboard( secrets: $secrets );
		$expiry_observations = $this->observed_expiry();
		$expiry_observations->set_manual_expiry( 'fixture', 'credential_existing', '2026-09-01' );
		$observation_before   = $expiry_observations->document;
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'         => 'credential_existing',
				'secret'     => 'credential-secret-value-must-not-render',
				'expires_on' => '',
			)
		);
		$_GET['view']         = 'credentials';

		$message = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $secrets, $interaction, expiry_observations: $expiry_observations ) );
		self::assertSame(
			'The submitted credential does not match the selected credential kind. Choose the matching kind or enter another credential secret.',
			$message
		);
		self::assertStringNotContainsString( 'secret-value', $message );
		self::assertSame( $observation_before, $expiry_observations->document );
	}

	public function test_closed_webhook_input_failure_remains_actionable_and_never_reflects_the_secret(): void {
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$before               = $this->secrets->webhook_profiles( 'fixture' );
		$_POST['ran_booster'] = $this->webhook_request(
			array(
				'label'  => 'Duplicate hook',
				'target' => 'existing-workspace',
				'secret' => 'secret-canary-webhook-value-that-must-not-render',
			)
		);
		$_GET['view']         = 'signing-secrets';

		$message = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction ) );

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 'A webhook secret already exists for this owner or repository. Edit the existing secret instead.', $message );
		self::assertStringNotContainsString( 'secret-canary', $message );
		$pending = ProviderProfileAdminController::take_webhook_failure( 'fixture' );
		self::assertIsArray( $pending );
		self::assertSame(
			array( 'target' => 'A webhook secret already exists for this owner or repository. Edit the existing secret instead.' ),
			$pending['field_errors']
		);
		self::assertStringNotContainsString( 'secret-canary', (string) wp_json_encode( $pending ) );
		self::assertSame( $before, $this->secrets->webhook_profiles( 'fixture' ) );
	}

	/** @return array<string, array{InvalidWebhookInput, int}> */
	public static function capacity_failures(): array {
		return array(
			'limit known'    => array( new InvalidWebhookInput( InvalidWebhookInput::CAPACITY, 20 ), 20 ),
			'provider 1-arg' => array( new InvalidWebhookInput( InvalidWebhookInput::CAPACITY ), SecretsFile::DEFAULT_WEBHOOK_PROFILES ),
		);
	}

	#[DataProvider( 'capacity_failures' )]
	public function test_capacity_failure_returns_translated_copy_naming_the_active_limit( InvalidWebhookInput $failure, int $limit ): void {
		$secrets              = $this->failing_secrets_mock( 'save_webhook', $failure, false );
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard( secrets: $secrets );
		$_POST['ran_booster'] = $this->webhook_request(
			array(
				'label'  => 'Overflow',
				'target' => 'new-workspace',
				'secret' => 'secret-canary-webhook-value-that-must-not-render',
			)
		);
		$_GET['view']         = 'signing-secrets';

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $secrets, $interaction ) );

		self::assertSame( 1, $dashboard->add_failure_message_calls );
		self::assertSame( 'validation_failure', $response->kind );
		self::assertSame(
			'This Git provider already has its limit of ' . $limit . ' webhook secrets. Use one shared owner secret for several repositories, or remove a secret before adding another.',
			$response->feedback_message
		);
	}

	/** @return array<string, array{list<WebhookScopeMetadata>, string}> */
	public static function providers_without_owner_scope(): array {
		return array(
			'repository only' => array( array( new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository' ) ), 'This Git provider already has its limit of 16 webhook secrets. Remove a secret before adding another.' ),
			'no scopes'       => array( array(), 'Choose a supported webhook secret scope.' ),
		);
	}

	/** @param list<WebhookScopeMetadata> $scopes */
	#[DataProvider( 'providers_without_owner_scope' )]
	public function test_retired_owner_secrets_above_the_limit_can_be_deleted_back_within_it( array $scopes, string $refused_copy ): void {
		$policies        = new ProviderSecretPolicyCatalog();
		$this->providers = new ProviderRegistry( array( $this->provider( $scopes ) ), $policies );
		$raised          = SecretsFileTestFactory::create( $this->path, array( 'RAN_BOOSTER_MAX_WEBHOOK_SECRETS' => 20 ), $policies );
		foreach ( range( 2, 17 ) as $index ) {
			$raised->save_webhook(
				'fixture',
				null,
				array(
					'label'        => 'Owner ' . $index,
					'scope'        => 'owner',
					'target'       => 'owner' . $index,
					'authority_id' => '',
					'origin'       => 'manual',
				),
				'fixture-owner-webhook-secret-value-' . str_pad( (string) $index, 8, '0', STR_PAD_LEFT )
			);
		}
		// The provider no longer offers owner scope and the limit falls back to 16.
		$secrets = SecretsFileTestFactory::create( $this->path, array(), $policies );
		self::assertCount( 17, $secrets->webhook_profiles( 'fixture' ) );
		$dashboard        = $this->dashboard( secrets: $secrets );
		$_GET['view']     = 'signing-secrets';
		$save             = $this->webhook_request(
			array(
				'label'  => 'Site',
				'scope'  => 'repository',
				'target' => 'acme/site',
				'secret' => 'secret-canary-webhook-value-that-must-not-render',
			)
		);
		$plugins          = $this->plugins_returning( array( 'site/site.php' => $this->fixture_package( 'acme/site', 'R_site' ) ) );
		$themes           = $this->themes_returning( array() );
		$dispatch         = function ( array $request ) use ( $dashboard, $secrets, $plugins, $themes ): CapturedProviderProfileResponse {
			$_POST['ran_booster'] = $request;
			$interaction          = new CapturingProviderProfileInteraction();
			return $interaction->dispatch( $this->dispatcher( $dashboard, $secrets, $interaction, plugins: $plugins, themes: $themes ) );
		};
		$dispatch_refusal = function ( array $request ) use ( $scopes, $secrets, $plugins, $themes, $dispatch ): string {
			if ( array() === $scopes ) {
				$_POST['ran_booster'] = $request;
				$native_dashboard     = $this->dashboard( secrets: $secrets );
				$native_interaction   = new CapturingProviderProfileInteraction();
				return $this->native_failure( $native_dashboard, $native_interaction, $this->dispatcher( $native_dashboard, $secrets, $native_interaction, plugins: $plugins, themes: $themes ) );
			}
			$refused = $dispatch( $request );
			self::assertSame( 'validation_failure', $refused->kind );
			return $refused->feedback_message;
		};

		self::assertSame( $refused_copy, $dispatch_refusal( $save ), 'No owner advice, and no save without a listed scope.' );

		$deleted = $dispatch(
			array(
				'action'    => 'delete-webhook-profile',
				'provider'  => 'fixture',
				'id'        => (string) array_key_first( $secrets->webhook_profiles( 'fixture' ) ),
				'confirmed' => '1',
			)
		);
		self::assertSame( 'success', $deleted->kind );
		self::assertCount( 16, $secrets->webhook_profiles( 'fixture' ) );
		self::assertCount( 16, $secrets->webhook_materials( 'fixture', intake: true ), 'Deliveries verify again once the count is back within the limit.' );
		self::assertSame( $refused_copy, $dispatch_refusal( $save ), 'Adding stays refused at the limit.' );
	}

	public function test_unexpected_webhook_storage_failure_keeps_only_generic_response_copy(): void {
		$secrets              = $this->failing_secrets_mock( 'save_webhook', new \RuntimeException( 'secret-canary-webhook-storage-fault' ), false );
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard( secrets: $secrets );
		$_POST['ran_booster'] = $this->webhook_request(
			array(
				'label'  => 'Storage failure',
				'target' => 'new-workspace',
				'secret' => 'secret-canary-webhook-value-that-must-not-render',
			)
		);
		$_GET['view']         = 'signing-secrets';

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $secrets, $interaction ) );

		self::assertSame( 1, $dashboard->add_failure_message_calls );
		self::assertSame( 'unexpected_failure', $response->kind );
		self::assertSame( 'We could not complete that request. Please try again.', $response->feedback_message );
		self::assertStringNotContainsString( 'secret-canary', $response->feedback_message );
	}

	/** @return array<string, array{string}> */
	public static function native_credential_identities(): array {
		return array(
			'add'  => array( '' ),
			'edit' => array( 'credential_existing' ),
		);
	}

	#[DataProvider( 'native_credential_identities' )]
	public function test_native_credential_failure_returns_to_the_same_request_with_safe_draft( string $id ): void {
		$dashboard            = $this->dashboard();
		$interaction          = new CapturingProviderProfileInteraction();
		$_GET                 = array(
			'page' => 'ran-booster',
			'tab'  => 'fixture',
			'view' => 'credentials',
		);
		$_POST['ran_booster'] = $this->access_request(
			array(
				'id'            => $id,
				'label'         => 'Native draft',
				'configuration' => array(
					'tenant'  => 'Draft tenant',
					'unknown' => 'DROP-ME',
				),
				'expires_on'    => 'not-a-date',
				'secret'        => 'NEVER-REDISPLAY',
			)
		);
		$dispatcher           = $this->dispatcher( $dashboard, $this->secrets, $interaction );
		$capture              = $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() );

		self::assertFalse( $capture->terminated, 'Native failure must continue rendering this POST, not terminate with a redirect.' );
		self::assertNull( $interaction->response );
		self::assertSame( array( 'manage_options', 'activate_plugins' ), $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame(
			array( ProviderProfileAdminController::nonce_action( 'save-access-profile', 'fixture', $id ) ),
			$GLOBALS['ran_booster_test_nonce_checks']
		);

		$view_data = $dashboard->get_index( 'fixture' );
		self::assertIsArray( $view_data );
		$draft = $view_data['credential_form_request'] ?? null;
		self::assertIsArray( $draft );
		self::assertSame( $id, $draft['id'] );
		self::assertTrue( $draft['open'] );
		self::assertTrue( $draft['draft'] );
		self::assertSame( 'Native draft', $draft['label'] );
		self::assertSame( array( 'tenant' => 'Draft tenant' ), $draft['configuration'] );
		self::assertArrayNotHasKey( 'secret', $draft );

		$provider                = $view_data['provider'];
		$credential_form         = $view_data['credential_form'];
		$has_credential_settings = true;
		$has_webhook_settings    = false;
		$credentials_url         = '/wp-admin/admin.php?page=ran-booster&tab=fixture&view=credentials';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'value="Native draft"', $html );
		self::assertStringContainsString( 'data-credential-draft="true"', $html );
		self::assertStringContainsString( 'name="ran_booster[id]" value="' . $id . '"', $html );
		self::assertStringNotContainsString( 'NEVER-REDISPLAY', $html );
		self::assertStringNotContainsString( 'DROP-ME', $html );
		self::assertStringContainsString( 'name="_wpnonce"', $html );
		self::assertCount( 1, $this->secrets->credential_profiles( 'fixture' ) );
	}

	/** @return array<string, array{array<string, mixed>, string, string}> */
	public static function native_webhook_field_failure_cases(): array {
		return array(
			'missing new secret'   => array(
				array(
					'id'     => '',
					'label'  => 'acme/site',
					'scope'  => 'repository',
					'target' => 'acme/site',
					'secret' => '',
				),
				'secret',
				'Enter the webhook secret.',
			),
			'short invalid secret' => array(
				array(
					'id'     => '',
					'label'  => 'acme/site',
					'scope'  => 'repository',
					'target' => 'acme/site',
					'secret' => 'too-short-canary',
				),
				'secret',
				'Enter a webhook secret containing 32 to 512 bytes without control characters.',
			),
			'unmanaged target'     => array(
				array(
					'id'     => '',
					'label'  => 'Other hook',
					'scope'  => 'repository',
					'target' => 'other/unmanaged',
					'secret' => 'secret-canary-webhook-value-long-enough-1234',
				),
				'target',
				'Choose a managed repository with exactly one stable Git provider identity before creating a repository-scoped webhook secret.',
			),
		);
	}

	/** @param array<string, mixed> $overrides */
	#[DataProvider( 'native_webhook_field_failure_cases' )]
	public function test_native_webhook_field_failures_capture_safe_draft_and_secret_errors_inline(
		array $overrides,
		string $expected_field,
		string $expected_error
	): void {
		$policies             = new ProviderSecretPolicyCatalog();
		$this->providers      = new ProviderRegistry(
			array(
				$this->provider(
					array(
						new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner' ),
						new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository' ),
					)
				),
			),
			$policies
		);
		$secrets              = SecretsFileTestFactory::create( $this->path, array(), $policies );
		$plugins              = $this->plugins_returning( array( 'site/site.php' => $this->fixture_package( 'acme/site', 'R_site' ) ) );
		$themes               = $this->themes_returning( array() );
		$payload              = $this->webhook_request( $overrides );
		$dashboard            = $this->dashboard( secrets: $secrets );
		$interaction          = new CapturingProviderProfileInteraction();
		$_GET                 = array(
			'page' => 'ran-booster',
			'tab'  => 'fixture',
			'view' => 'signing-secrets',
		);
		$_POST['ran_booster'] = $payload;
		$dispatcher           = $this->dispatcher( $dashboard, $secrets, $interaction, plugins: $plugins, themes: $themes );

		self::assertSame( $expected_error, $this->native_failure( $dashboard, $interaction, $dispatcher ) );

		$pending = ProviderProfileAdminController::take_webhook_failure( 'fixture' );
		self::assertIsArray( $pending );
		self::assertSame( $payload['id'], $pending['id'] );
		self::assertSame( $payload['label'], $pending['label'] );
		self::assertSame( $payload['scope'], $pending['scope'] );
		self::assertSame( $payload['target'], $pending['target'] );
		self::assertSame( array( $expected_field => $expected_error ), $pending['field_errors'] );
		self::assertStringNotContainsString( 'canary', (string) wp_json_encode( $pending ) );
		self::assertNull( ProviderProfileAdminController::take_webhook_failure( 'fixture' ) );
	}

	/** @return iterable<string, array{string, bool}> */
	public static function lock_refused_profile_actions(): iterable {
		yield 'delete, no JavaScript' => array( 'delete-access-profile', false );
		yield 'delete, enhanced' => array( 'delete-access-profile', true );
		yield 'save, enhanced' => array( 'save-access-profile', true );
	}

	#[DataProvider( 'lock_refused_profile_actions' )]
	public function test_a_lock_refusal_names_its_owner_with_the_release_form_on_the_landing_page( string $action, bool $enhanced ): void {
		$token                = $this->hold_updater_lock();
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$_GET['view']         = 'credentials';
		$lock_request         = $this->lock_refused_request( $action );
		$_POST['ran_booster'] = $lock_request;
		if ( $enhanced ) {
			$this->enable_htmx_interaction(
				$action,
				is_string( $lock_request['provider'] ?? null ) ? $lock_request['provider'] : 'fixture',
				is_string( $lock_request['id'] ?? null ) ? $lock_request['id'] : null
			);
		}

		ob_start();
		try {
			$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction ) );
		} finally {
			$html = (string) ob_get_clean();
		}

		self::assertSame( 0, $dashboard->add_message_calls );
		self::assertSame( 1, $dashboard->add_failure_message_calls );
		// The in-POST page names the same owner, so a native render keeps the #1331 notice.
		self::assertSame( array( null, $token ), $dashboard->refusing_lock_owners );
		self::assertSame( 'unexpected_failure', $response->kind );
		self::assertSame( $enhanced, $interaction->enhanced_redirect );
		// The refusal loads the page instead of swapping an error into the submitted form.
		self::assertNull( $interaction->retarget );
		self::assertSame( '', $html );
		self::assertSame( $enhanced ? 500 : null, $interaction->status );
		self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertStringContainsString( 'ran_booster_interaction_lock=' . rawurlencode( $token ), (string) $interaction->url );
		self::assertStringNotContainsString( 'secret-canary', (string) $interaction->url );

		// The landing page claims the outcome text the response held for it.
		$GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] = $interaction->held_row;
		$landing = $this->land_on( (string) $interaction->url );
		self::assertStringContainsString( 'We could not complete that request. Please try again.', $landing );
		self::assertStringContainsString( 'id="ran-booster-updater-lock-owner"', $landing );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-release-updater-lock|' . $token . '"', $landing );
		self::assertStringContainsString( 'name="ran_booster[action]" value="release-updater-lock"', $landing );
		self::assertStringContainsString( 'name="ran_booster[lock_token]" value="' . $token . '"', $landing );
		self::assertStringContainsString( 'name="ran_booster[confirm_stopped]" value="1" required', $landing );
		self::assertStringNotContainsString( 'secret-canary', $landing );
		// The refusal is reported once.
		self::assertNull( WordPressUpdaterLock::take_refusal() );
	}

	public function test_a_lock_owner_renders_only_from_an_intact_marker_while_that_token_holds_the_lock(): void {
		$token                = $this->hold_updater_lock();
		$interaction          = new CapturingProviderProfileInteraction();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->lock_refused_request( 'delete-access-profile' );
		$interaction->dispatch( $this->dispatcher( $this->dashboard(), $this->secrets, $interaction ) );
		$url      = (string) $interaction->url;
		$other    = time() . '.' . str_repeat( '7', 27 );
		$lock_arg = 'ran_booster_interaction_lock=' . rawurlencode( $token );
		self::assertNotSame( $token, $other );

		foreach ( array(
			'another well-formed token' => str_replace( $lock_arg, 'ran_booster_interaction_lock=' . rawurlencode( $other ), $url ),
			'a malformed token'         => str_replace( $lock_arg, 'ran_booster_interaction_lock=1.2', $url ),
			'a padded token'            => str_replace( $lock_arg, 'ran_booster_interaction_lock=' . rawurlencode( ' ' . $token . ' ' ), $url ),
			'the token removed'         => str_replace( '&' . $lock_arg, '', $url ),
			// A value query_string() cannot read must not pass for an absent token.
			'an array token'            => str_replace( $lock_arg, 'ran_booster_interaction_lock%5B%5D=1.2', $url ),
			'an oversized token'        => str_replace( $lock_arg, 'ran_booster_interaction_lock=' . str_repeat( '1', 2049 ), $url ),
		) as $label => $tampered ) {
			self::assertNotSame( $url, $tampered, $label );
			self::assertSame( '', $this->land_on( $tampered ), $label . ' must invalidate the whole signed outcome.' );
		}

		// The same values added to a marker that carried no token fail it too.
		$interaction               = new CapturingProviderProfileInteraction();
		$this->updater_lock        = $this->createStub( WordPressUpdaterLock::class );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['ran_booster']      = $this->delete_access_request( array( 'id' => 'missing_profile' ) );
		$_GET                      = array( 'view' => 'credentials' );
		$interaction->dispatch( $this->dispatcher( $this->dashboard(), $this->secrets, $interaction ) );
		$tokenless = (string) $interaction->url;
		self::assertStringNotContainsString( 'ran_booster_interaction_lock', $tokenless );
		self::assertNotSame( '', $this->land_on( $tokenless ) );
		foreach ( array( 'ran_booster_interaction_lock%5B%5D=1.2', 'ran_booster_interaction_lock=' . str_repeat( '1', 2049 ) ) as $added ) {
			self::assertSame( '', $this->land_on( $tokenless . '&' . $added ), $added );
		}

		// WordPress accepts a nonce from either tick.
		$GLOBALS['ran_booster_interaction_test_nonce_tick'] = 2;
		self::assertStringContainsString( 'name="ran_booster[lock_token]" value="' . $token . '"', $this->land_on( $url ) );

		// A later operation took the lock: the outcome stays, and no Release form is offered for a token that no longer holds it.
		$this->database()->option_rows = array(
			'auto_updater.lock'                => $other,
			WordPressUpdaterLock::OWNER_OPTION => $other . '|package_operation|' . time(),
		);
		$landing                       = $this->land_on( $url );
		self::assertStringContainsString( 'The result details are not available.', $landing );
		self::assertStringNotContainsString( 'ran-booster-updater-lock-owner', $landing );
		self::assertStringNotContainsString( 'release-updater-lock', $landing );
	}

	public function test_unconfirmed_deletes_refuse_execution_and_stage_nojs_confirm_step(): void {
		$interaction = new CapturingProviderProfileInteraction();
		$dispatcher  = $this->dispatcher( $this->dashboard(), $this->secrets, $interaction );

		// Native unconfirmed delete-access-profile refuses deletion and stages pending confirm.
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request( array( 'confirmed' => '0' ) );
		$dispatcher->dispatch_post_requests();
		self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame(
			array(
				'kind' => 'delete-credential',
				'id'   => 'credential_existing',
			),
			ProviderProfileAdminController::take_pending_confirm( 'fixture' )
		);

		// Native unconfirmed delete-webhook-profile refuses deletion and stages pending confirm.
		$_GET['view']         = 'signing-secrets';
		$_POST['ran_booster'] = array(
			'action'    => 'delete-webhook-profile',
			'provider'  => 'fixture',
			'id'        => 'webhook_existing',
			'confirmed' => '0',
		);
		$dispatcher->dispatch_post_requests();
		self::assertArrayHasKey( 'webhook_existing', $this->secrets->webhook_profiles( 'fixture' ) );
		self::assertSame(
			array(
				'kind' => 'delete-webhook-secret',
				'id'   => 'webhook_existing',
			),
			ProviderProfileAdminController::take_pending_confirm( 'fixture' )
		);

		// HTMX unconfirmed delete refuses deletion with a 422 validation error.
		$this->enable_htmx_interaction( 'delete-webhook-profile', 'fixture', 'webhook_existing' );
		$capture = $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() );
		self::assertTrue( $capture->terminated );
		self::assertSame( 422, $interaction->status );
		self::assertStringContainsString( 'Confirm this deletion before continuing.', $capture->body );
		self::assertArrayHasKey( 'webhook_existing', $this->secrets->webhook_profiles( 'fixture' ) );
	}

	public function test_deleting_in_use_credential_with_replacement_reassigns_packages_before_deletion(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$usage_db = $this->usage_database( 2, 2 );
		$lookup   = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->set( 'fixture', 'credential_existing' );
		$interaction          = new CapturingProviderProfileInteraction();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request( array( 'replacement_id' => 'credential_backup' ) );

		$response = $interaction->dispatch( $this->dispatcher( $this->dashboard(), $this->secrets, $interaction, $lookup, usage_database: $usage_db ) );

		self::assertSame( 'success', $response->kind );
		self::assertSame(
			'Repository credential removed. 2 connected packages now use Backup credential. Public repository lookup now uses anonymous access.',
			$response->feedback_message
		);
		self::assertArrayNotHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertArrayHasKey( 'credential_backup', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertNull( $lookup->get( 'fixture' ) );
		self::assertSame( '0', $usage_db->count );
		self::assertContains( 'COMMIT', $usage_db->queries );
	}

	public function test_swapping_credential_consumers_reassigns_packages_transfers_public_lookup_and_keeps_source_credential(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$usage_db = $this->usage_database( 2, 2 );
		$lookup   = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup->set( 'fixture', 'credential_existing' );
		$interaction          = new CapturingProviderProfileInteraction();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->swap_access_request();

		$response = $interaction->dispatch( $this->dispatcher( $this->dashboard(), $this->secrets, $interaction, $lookup, usage_database: $usage_db ) );

		self::assertSame( 'success', $response->kind );
		self::assertSame(
			'2 connected packages now use Backup credential. The previous credential was kept. Public repository lookup now uses Backup credential.',
			$response->feedback_message
		);
		self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertArrayHasKey( 'credential_backup', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame( 'credential_backup', $lookup->get( 'fixture' ) );
		self::assertSame( '0', $usage_db->count );
		self::assertContains( 'COMMIT', $usage_db->queries );
		self::assertContains(
			'UPDATE %i SET credential_id = %s, source_revision = source_revision + 1 WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)',
			$usage_db->queries
		);

		// Public-lookup-only swap (0 connected packages) transfers default lookup without deleting the source credential.
		$public_interaction   = new CapturingProviderProfileInteraction();
		$_POST['ran_booster'] = $this->swap_access_request(
			array(
				'id'             => 'credential_backup',
				'replacement_id' => 'credential_existing',
			)
		);
		$public_response      = $public_interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $public_interaction, $lookup, usage_database: $this->usage_database( 0 ) )
		);
		self::assertSame( 'success', $public_response->kind );
		self::assertSame( 'Public repository lookup now uses Existing credential. The previous credential was kept.', $public_response->feedback_message );
		self::assertSame( 'credential_existing', $lookup->get( 'fixture' ) );
		self::assertArrayHasKey( 'credential_backup', $this->secrets->credential_profiles( 'fixture' ) );

		// Standalone swap rejects Default / public repository (:default) and leaves DB and public lookup untouched.
		$default_db           = $this->usage_database( 1 );
		$default_interaction  = new CapturingProviderProfileInteraction();
		$default_dashboard    = $this->dashboard();
		$_POST['ran_booster'] = $this->swap_access_request( array( 'replacement_id' => CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT ) );
		$default_error        = $this->native_failure(
			$default_dashboard,
			$default_interaction,
			$this->dispatcher( $default_dashboard, $this->secrets, $default_interaction, $lookup, usage_database: $default_db )
		);
		self::assertSame( 0, $default_dashboard->add_message_calls );
		self::assertSame( 'Choose a different saved repository credential as the replacement.', $default_error );
		self::assertSame( array(), $default_db->queries );
		self::assertSame( 'credential_existing', $lookup->get( 'fixture' ) );
		self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		ProviderProfileAdminController::take_pending_confirm( 'fixture' );
		ProviderProfileAdminController::take_field_errors( 'fixture' );
	}

	public function test_replace_token_refuses_deleted_cross_provider_or_constant_credential_without_recreating_it(): void {
		$this->seed_credential( 'credential_deleted', 'Deleted credential', 'old', 'fixture-deleted-access-secret' );
		self::assertTrue( $this->secrets->delete_credential( 'fixture', 'credential_deleted' ) );
		self::assertArrayNotHasKey( 'credential_deleted', $this->secrets->credential_profiles( 'fixture' ) );
		$this->secrets->save_credential(
			'gh',
			'credential_other_provider',
			array(
				'label'         => 'GitHub key',
				'kind'          => 'classic',
				'configuration' => array( 'owner' => '' ),
			),
			'ghp_otherprovidersecretvalue123456'
		);

		$_GET['view'] = 'credentials';
		foreach ( array( 'credential_deleted', 'credential_other_provider', SecretsFile::CONSTANT_PROFILE ) as $refused_id ) {
			$interaction          = new CapturingProviderProfileInteraction();
			$dashboard            = $this->dashboard();
			$_POST['ran_booster'] = $this->access_request(
				array(
					'id'             => $refused_id,
					'label'          => 'Attempted hijack',
					'configuration'  => array( 'tenant' => 'old' ),
					'secret'         => 'new-replacement-secret-value',
					'require_secret' => '1',
				)
			);
			$message              = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction ) );
			self::assertSame( 0, $dashboard->add_message_calls );
			self::assertSame( 'That repository credential is no longer available to replace. Reload the page and choose a saved credential.', $message );
			self::assertArrayNotHasKey( $refused_id, $this->secrets->credential_profiles( 'fixture' ) );
		}
	}

	public function test_swapping_credential_consumers_validates_inputs_handles_htmx_nonce_expiry_and_cas_races(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$usage_db = $this->usage_database( 1 );

		// Unconfirmed native swap refuses execution and stages swap-credential confirmation.
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->swap_access_request(
			array(
				'confirmed'              => '0',
				'replacement_id'         => '',
				'transfer_public_lookup' => '0',
			)
		);
		$this->dispatcher( $this->dashboard(), $this->secrets, new CapturingProviderProfileInteraction(), usage_database: $usage_db )->dispatch_post_requests();
		self::assertSame(
			array(
				'kind' => 'swap-credential',
				'id'   => 'credential_existing',
			),
			ProviderProfileAdminController::take_pending_confirm( 'fixture' )
		);

		// Missing replacement on native swap stages pending confirm + replacement_id field error.
		$native_interaction   = new CapturingProviderProfileInteraction();
		$native_dashboard     = $this->dashboard();
		$_POST['ran_booster'] = $this->swap_access_request(
			array(
				'replacement_id'         => '',
				'transfer_public_lookup' => '0',
			)
		);
		$message              = $this->native_failure( $native_dashboard, $native_interaction, $this->dispatcher( $native_dashboard, $this->secrets, $native_interaction, usage_database: $usage_db ) );
		self::assertSame( 0, $native_dashboard->add_message_calls );
		self::assertSame( 'Choose a replacement credential before swapping.', $message );
		self::assertSame(
			array(
				'kind' => 'swap-credential',
				'id'   => 'credential_existing',
			),
			ProviderProfileAdminController::take_pending_confirm( 'fixture' )
		);
		self::assertSame( array( 'replacement_id' => 'Choose a replacement credential before swapping.' ), ProviderProfileAdminController::take_field_errors( 'fixture' ) );

		// Invalid replacement on HTMX swap returns 422 targeting #ran-booster-swap-access-profile-error without role="alert".
		$htmx_interaction = new CapturingProviderProfileInteraction();
		$htmx_dispatcher  = $this->dispatcher( $this->dashboard(), $this->secrets, $htmx_interaction, usage_database: $usage_db );
		$this->enable_htmx_interaction( 'swap-access-profile', 'fixture', 'credential_existing' );
		$_POST['ran_booster'] = $this->swap_access_request(
			array(
				'replacement_id'         => 'cred_missing',
				'transfer_public_lookup' => '0',
			)
		);
		$capture              = $htmx_interaction->capture_call( static fn () => $htmx_dispatcher->dispatch_post_requests() );
		self::assertTrue( $capture->terminated );
		self::assertSame( 422, $htmx_interaction->status );
		self::assertSame( '#ran-booster-swap-access-profile-error', $htmx_interaction->retarget );
		self::assertStringContainsString( 'The chosen replacement credential is no longer available.', $capture->body );
		self::assertStringNotContainsString( 'role="alert"', $capture->body );
		self::assertSame( array(), $usage_db->queries );

		// Concurrent CAS change on public lookup during package swap is never clobbered, reports partial outcome, and invalidates branch evidence once.
		$this->clear_htmx_request();
		$cas_lookup           = $this->lookup_store( 'credential_existing', concurrent_winner: 'credential_other' );
		$cas_evidence         = $this->expect_single_profile_invalidation( 'fixture', 'credential_existing' );
		$cas_interaction      = new CapturingProviderProfileInteraction();
		$_POST['ran_booster'] = $this->swap_access_request();
		$cas_response         = $cas_interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $cas_interaction, $cas_lookup, branch_check_evidence: $cas_evidence, usage_database: $this->usage_database( 1, 1 ) )
		);
		self::assertSame( 'success', $cas_response->kind );
		self::assertSame( 'credential_other', $cas_lookup->get( 'fixture' ) );
		self::assertSame(
			'1 connected package now uses Backup credential. The previous credential was kept. Default public repository lookup had already changed in another request and was left unchanged.',
			$cas_response->feedback_message
		);

		// Lookup-only swap whose CAS is skipped refuses cleanly instead of claiming success.
		$lookup_only_store    = $this->lookup_store( 'credential_existing', concurrent_winner: 'credential_other' );
		$lookup_only_evidence = $this->createMock( RepositoryBranchCheckEvidenceStore::class );
		$lookup_only_evidence->expects( self::never() )->method( 'bump_profile_generation' );
		$lookup_only_evidence->expects( self::never() )->method( 'bump_provider_generation' );
		$lookup_only_interaction = new CapturingProviderProfileInteraction();
		$lookup_only_response    = $lookup_only_interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $lookup_only_interaction, $lookup_only_store, branch_check_evidence: $lookup_only_evidence, usage_database: $this->usage_database( 0 ) )
		);
		self::assertSame( 'validation_failure', $lookup_only_response->kind );
		self::assertSame(
			'The default public repository lookup credential changed before this swap completed. Reload the page and verify the current setting.',
			$lookup_only_response->feedback_message
		);
		self::assertSame( 'credential_other', $lookup_only_store->get( 'fixture' ) );

		// Throwing lookup transfer AFTER package swap commits still invalidates branch evidence once and returns a partial-outcome notice.
		$throw_swap_lookup      = $this->lookup_store( 'credential_existing', write_failure: new \RuntimeException( 'Simulated option write failure.' ) );
		$throw_swap_evidence    = $this->expect_single_profile_invalidation( 'fixture', 'credential_existing' );
		$throw_swap_interaction = new CapturingProviderProfileInteraction();
		$throw_swap_response    = $throw_swap_interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $throw_swap_interaction, $throw_swap_lookup, branch_check_evidence: $throw_swap_evidence, usage_database: $this->usage_database( 1, 1 ) )
		);
		self::assertSame( 'success', $throw_swap_response->kind );
		self::assertSame(
			'1 connected package now uses Backup credential. The previous credential was kept. Default public repository lookup could not be updated and must be checked separately.',
			$throw_swap_response->feedback_message
		);

		// DB failure rolls back and leaves public lookup untouched.
		$fail_db          = $this->usage_database( 1, fail_on: 'UPDATE ' );
		$fail_lookup      = $this->lookup_store( 'credential_existing' );
		$fail_interaction = new CapturingProviderProfileInteraction();
		$fail_response    = $fail_interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $fail_interaction, $fail_lookup, usage_database: $fail_db )
		);
		self::assertSame( 'unexpected_failure', $fail_response->kind );
		self::assertSame( 'ROLLBACK', end( $fail_db->queries ) );
		self::assertSame( 'credential_existing', $fail_lookup->get( 'fixture' ) );
	}

	public function test_deleting_in_use_credential_transfers_default_public_lookup_when_requested_and_respects_cas_race(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$lookup               = $this->lookup_store( 'credential_existing' );
		$transfer_evidence    = $this->expect_single_profile_invalidation( 'fixture', 'credential_existing' );
		$interaction          = new CapturingProviderProfileInteraction();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request(
			array(
				'replacement_id'         => 'credential_backup',
				'transfer_public_lookup' => '1',
			)
		);

		$response = $interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $interaction, $lookup, branch_check_evidence: $transfer_evidence, usage_database: $this->usage_database( 2, 2 ) )
		);
		self::assertSame( 'success', $response->kind );
		self::assertSame(
			'Repository credential removed. 2 connected packages now use Backup credential. Public repository lookup now uses Backup credential.',
			$response->feedback_message
		);
		self::assertArrayNotHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame( 'credential_backup', $lookup->get( 'fixture' ) );

		// Concurrent CAS change before delete writes public lookup never clobbers the concurrent winner and reports partial outcome.
		$this->seed_credential( 'credential_third', 'Third credential', 'third', 'fixture-third-access-secret' );
		$cas_lookup           = $this->lookup_store( 'credential_backup', concurrent_winner: 'credential_concurrent' );
		$cas_interaction      = new CapturingProviderProfileInteraction();
		$_POST['ran_booster'] = $this->delete_access_request(
			array(
				'id'                     => 'credential_backup',
				'replacement_id'         => 'credential_third',
				'transfer_public_lookup' => '1',
			)
		);
		$cas_response         = $cas_interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $cas_interaction, $cas_lookup, usage_database: $this->usage_database( 1, 1 ) )
		);
		self::assertSame( 'success', $cas_response->kind );
		self::assertSame( 'credential_concurrent', $cas_lookup->get( 'fixture' ) );
		self::assertSame(
			'Repository credential removed. 1 connected package now uses Third credential. Default public repository lookup had already changed in another request and was left unchanged.',
			$cas_response->feedback_message
		);

		// Throwing lookup update AFTER delete commits still invalidates branch evidence once and returns a partial-outcome notice.
		$this->seed_credential( 'credential_fourth', 'Fourth credential', 'fourth', 'fixture-fourth-access-secret' );
		$throw_delete_lookup      = $this->lookup_store( 'credential_third', write_failure: new \RuntimeException( 'Simulated delete lookup write failure.' ) );
		$throw_delete_evidence    = $this->expect_single_profile_invalidation( 'fixture', 'credential_third' );
		$throw_delete_interaction = new CapturingProviderProfileInteraction();
		$_POST['ran_booster']     = $this->delete_access_request(
			array(
				'id'                     => 'credential_third',
				'replacement_id'         => 'credential_fourth',
				'transfer_public_lookup' => '1',
			)
		);
		$throw_delete_response    = $throw_delete_interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $throw_delete_interaction, $throw_delete_lookup, branch_check_evidence: $throw_delete_evidence, usage_database: $this->usage_database( 1, 1 ) )
		);
		self::assertSame( 'success', $throw_delete_response->kind );
		self::assertArrayNotHasKey( 'credential_third', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame(
			'Repository credential removed. 1 connected package now uses Fourth credential. Default public repository lookup could not be updated and must be checked separately.',
			$throw_delete_response->feedback_message
		);
	}

	public function test_deleting_in_use_credential_validates_replacement_and_preserves_credential_on_failure(): void {
		$this->seed_credential( 'credential_backup', 'Backup credential' );
		$usage_db = $this->usage_database( 2 );

		// Native POST without replacement stages pending confirm + field error and leaves everything untouched.
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request( array( 'replacement_id' => '' ) );
		$message              = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction, usage_database: $usage_db ) );
		self::assertSame( 'This repository credential is used by 2 managed packages. Choose a replacement before deleting it.', $message );
		self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame(
			array(
				'kind' => 'delete-credential',
				'id'   => 'credential_existing',
			),
			ProviderProfileAdminController::take_pending_confirm( 'fixture' )
		);
		self::assertSame(
			array( 'replacement_id' => 'This repository credential is used by 2 managed packages. Choose a replacement before deleting it.' ),
			ProviderProfileAdminController::take_field_errors( 'fixture' )
		);

		// Same or unknown replacement fails via HTMX 422 without mutating DB or deleting credential.
		foreach (
			array(
				'credential_existing' => 'Choose a different saved repository credential as the replacement.',
				'cred_missing'        => 'The chosen replacement credential is no longer available. Choose another replacement.',
			) as $bad_id => $expected_error
		) {
			$htmx_interaction = new CapturingProviderProfileInteraction();
			$htmx_dispatcher  = $this->dispatcher( $this->dashboard(), $this->secrets, $htmx_interaction, usage_database: $usage_db );
			$this->enable_htmx_interaction( 'delete-access-profile', 'fixture', 'credential_existing' );
			$_POST['ran_booster'] = $this->delete_access_request( array( 'replacement_id' => $bad_id ) );
			$capture              = $htmx_interaction->capture_call( static fn () => $htmx_dispatcher->dispatch_post_requests() );
			self::assertTrue( $capture->terminated );
			self::assertSame( 422, $htmx_interaction->status );
			self::assertStringContainsString( $expected_error, $capture->body );
			self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
			self::assertSame( array(), $usage_db->queries );
		}

		// Failed DB reassignment never deletes the credential.
		$this->clear_htmx_request();
		$usage_db->fail_query_on = 'UPDATE ';
		$fail_interaction        = new CapturingProviderProfileInteraction();
		$_POST['ran_booster']    = $this->delete_access_request( array( 'replacement_id' => 'credential_backup' ) );
		$fail_response           = $fail_interaction->dispatch( $this->dispatcher( $this->dashboard(), $this->secrets, $fail_interaction, usage_database: $usage_db ) );
		self::assertSame( 'unexpected_failure', $fail_response->kind );
		self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame( 'ROLLBACK', end( $usage_db->queries ) );

		// Unavailable encrypted storage blocks before mutating any database row.
		$usage_db_unmodified = $this->usage_database( 2 );
		$broken_secrets      = $this->createMock( SecretsFile::class );
		$broken_secrets->method( 'credential_profiles' )->willReturn( $this->secrets->credential_profiles( 'fixture' ) );
		$broken_secrets->expects( self::once() )->method( 'assert_managed_storage_ready' )->willThrowException( new SecretsStorageUnavailable( 'storage unavailable' ) );
		$broken_secrets->expects( self::never() )->method( 'delete_credential' );
		$broken_interaction = new CapturingProviderProfileInteraction();
		$broken_response    = $broken_interaction->dispatch(
			$this->dispatcher( $this->dashboard( secrets: $broken_secrets ), $broken_secrets, $broken_interaction, usage_database: $usage_db_unmodified )
		);
		self::assertSame( 'validation_failure', $broken_response->kind );
		self::assertSame( 'Encrypted credential storage is unavailable. Open Secure credential storage to set it up or repair it.', $broken_response->feedback_message );
		self::assertSame( array(), $usage_db_unmodified->queries );
	}

	public function test_deleting_sole_in_use_credential_requires_choice_and_supports_default_public_replacement(): void {
		$usage_db             = $this->usage_database( 1, 1 );
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request( array( 'replacement_id' => '' ) );

		$message = $this->native_failure( $dashboard, $interaction, $this->dispatcher( $dashboard, $this->secrets, $interaction, usage_database: $usage_db ) );
		self::assertSame( 'This repository credential is used by 1 managed package. Choose a replacement before deleting it.', $message );
		self::assertArrayHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame(
			array(
				'kind' => 'delete-credential',
				'id'   => 'credential_existing',
			),
			ProviderProfileAdminController::take_pending_confirm( 'fixture' )
		);
		self::assertSame(
			array( 'replacement_id' => 'This repository credential is used by 1 managed package. Choose a replacement before deleting it.' ),
			ProviderProfileAdminController::take_field_errors( 'fixture' )
		);
		self::assertSame( array(), $usage_db->queries );

		// Selecting Default / public repository clears credential_id, advances source_revision, logs without secrets, and deletes.
		$this->start_log_capture();
		$public_interaction   = new CapturingProviderProfileInteraction();
		$_POST['ran_booster'] = $this->delete_access_request( array( 'replacement_id' => CredentialProfileService::DEFAULT_PUBLIC_REPLACEMENT ) );
		$public_response      = $public_interaction->dispatch(
			$this->dispatcher( $this->dashboard(), $this->secrets, $public_interaction, usage_database: $usage_db )
		);

		self::assertSame( 'success', $public_response->kind );
		self::assertSame( 'Repository credential removed. 1 connected package now uses default or public access.', $public_response->feedback_message );
		self::assertArrayNotHasKey( 'credential_existing', $this->secrets->credential_profiles( 'fixture' ) );
		self::assertSame( '0', $usage_db->count );
		self::assertContains(
			'UPDATE %i SET credential_id = NULL, source_revision = source_revision + 1 WHERE provider = %s AND credential_id = %s AND CAST(provider AS BINARY) = CAST(%s AS BINARY) AND CAST(credential_id AS BINARY) = CAST(%s AS BINARY)',
			$usage_db->queries
		);
		self::assertContains( 'COMMIT', $usage_db->queries );

		$logged_lines = $this->captured_log_lines();
		self::assertContains(
			'[ran-booster] Reassigned 1 managed packages before credential removal. {"source":"admin","operation":"credential_profile","step":"credential_reassignment","provider":"fixture","outcome_code":"default_public"}',
			$logged_lines
		);
		foreach ( $logged_lines as $line ) {
			self::assertStringNotContainsString( 'fixture-existing-access-secret', $line );
			self::assertStringNotContainsString( 'credential_existing', $line );
		}
	}

	public function test_unconfigured_storage_bootstrap_creates_storage_on_first_save_and_prefixes_toast(): void {
		$provisioned_path = $this->temp_sidecar( 'ran-booster-provisioned-' );
		$policies         = new ProviderSecretPolicyCatalog();
		$secrets          = new SecretsFile( null, array(), $policies, new InMemorySiteKeyStore( $provisioned_path ) );
		$this->providers  = new ProviderRegistry( array( $this->provider() ), $policies );

		$provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$provisioner->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $provisioned_path ) );
		$provisioner->expects( self::once() )->method( 'provision' )->willReturn( SecretsStorageProvisioningResult::pending_verification( $provisioned_path ) );

		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard( secrets: $secrets );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'label'         => 'First token',
				'configuration' => array( 'tenant' => 'alpha' ),
				'secret'        => 'fixture-first-access-secret',
			)
		);
		$response             = $interaction->dispatch( $this->dispatcher( $dashboard, $secrets, $interaction, secrets_storage: $provisioner ) );
		self::assertSame( 'success', $response->kind );
		self::assertStringStartsWith( 'Encrypted storage created. Repository credential saved.', $response->feedback_message );
		self::assertCount( 1, $secrets->credential_profiles( 'fixture' ) );

		// A subsequent save on the now-configured store must NOT claim storage was created again.
		$second_interaction   = new CapturingProviderProfileInteraction();
		$_POST['ran_booster'] = $this->access_request(
			array(
				'label'         => 'Second token',
				'configuration' => array( 'tenant' => 'beta' ),
				'secret'        => 'fixture-second-access-secret',
			)
		);
		$second_response      = $second_interaction->dispatch( $this->dispatcher( $dashboard, $secrets, $second_interaction, secrets_storage: $provisioner ) );
		self::assertSame( 'success', $second_response->kind );
		self::assertSame( 'Repository credential saved.', $second_response->feedback_message );
		self::assertStringNotContainsString( 'Encrypted storage created.', $second_response->feedback_message );
	}

	/** @return array<string, array{string, bool, string}> */
	public static function storage_setup_failure_cases(): array {
		return array(
			'wp-config not writable native'    => array(
				'wp_config_not_writable',
				false,
				'Nothing was saved. wp-config.php is not writable, so Booster cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.',
			),
			'wp-config not writable enhanced'  => array(
				'wp_config_not_writable',
				true,
				'Nothing was saved. wp-config.php is not writable, so Booster cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.',
			),
			'wp-config unavailable native'     => array(
				'wp_config_unavailable',
				false,
				'Nothing was saved. Booster could not safely identify wp-config.php, so it cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.',
			),
			'file changes disallowed native'   => array(
				'file_mods_disabled',
				false,
				'Nothing was saved. This site does not allow file changes, so Booster cannot set up encrypted storage. Open Secure credential storage for manual setup instructions.',
			),
			'file changes disallowed enhanced' => array(
				'file_mods_disabled',
				true,
				'Nothing was saved. This site does not allow file changes, so Booster cannot set up encrypted storage. Open Secure credential storage for manual setup instructions.',
			),
		);
	}

	#[DataProvider( 'storage_setup_failure_cases' )]
	public function test_unconfigured_storage_setup_failures_name_exact_reason_and_save_nothing( string $reason, bool $enhanced, string $expected ): void {
		$policies        = new ProviderSecretPolicyCatalog();
		$secrets         = new SecretsFile( null, array(), $policies, new InMemorySiteKeyStore( 'unconfigured-storage-setup-' . $reason ) );
		$this->providers = new ProviderRegistry( array( $this->provider() ), $policies );
		$provisioner     = $this->createMock( SecretsStorageProvisioner::class );
		if ( 'file_mods_disabled' === $reason ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
			$provisioner->expects( self::never() )->method( 'status' );
			$provisioner->expects( self::never() )->method( 'provision' );
		} else {
			$provisioner->expects( self::once() )->method( 'status' )
				->willReturn( SecretsStorageProvisioningResult::manual_required( $reason, 'Fixture setup failure.' ) );
			$provisioner->expects( self::never() )->method( 'provision' );
		}

		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard( secrets: $secrets );
		$dispatcher           = $this->dispatcher( $dashboard, $secrets, $interaction, secrets_storage: $provisioner );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'label'         => 'Blocked token',
				'configuration' => array( 'tenant' => 'alpha' ),
				'secret'        => 'fixture-blocked-secret',
			)
		);

		if ( ! $enhanced ) {
			self::assertSame( $expected, $this->native_failure( $dashboard, $interaction, $dispatcher ) );
			self::assertSame( array(), $secrets->credential_profiles( 'fixture' ) );
			return;
		}

		$this->enable_htmx_interaction( 'save-access-profile', 'fixture' );
		$capture = $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() );
		$html    = $capture->body;
		self::assertTrue( $capture->terminated );
		self::assertSame( 422, $interaction->status );
		self::assertSame( '#ran-booster-access-profile-error', $interaction->retarget );
		self::assertStringContainsString( $expected, wp_strip_all_tags( $html ) );
		if ( 'file_mods_disabled' === $reason ) {
			self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage">Secure credential storage</a>', $html );
		}
		self::assertStringNotContainsString( 'Encrypted storage created.', $html );
		self::assertSame( array(), $secrets->credential_profiles( 'fixture' ) );
	}

	public function test_unconfigured_storage_webhook_save_and_provision_write_failure_and_invalid_input_guard(): void {
		$provisioned_path = $this->temp_sidecar( 'ran-booster-provisioned-wh-' );
		$policies         = new ProviderSecretPolicyCatalog();
		$secrets          = new SecretsFile( null, array(), $policies, new InMemorySiteKeyStore( $provisioned_path ) );
		$this->providers  = new ProviderRegistry( array( $this->provider() ), $policies );

		// Invalid credential input never invokes storage provisioning.
		$never_provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$never_provisioner->expects( self::never() )->method( 'status' );
		$never_provisioner->expects( self::never() )->method( 'provision' );
		$invalid_interaction  = new CapturingProviderProfileInteraction();
		$invalid_dashboard    = $this->dashboard( secrets: $secrets );
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->access_request(
			array(
				'label'         => '',
				'configuration' => array( 'tenant' => 'alpha' ),
				'secret'        => 'fixture-first-access-secret',
			)
		);
		self::assertSame(
			'Enter a label for this credential.',
			$this->native_failure( $invalid_dashboard, $invalid_interaction, $this->dispatcher( $invalid_dashboard, $secrets, $invalid_interaction, secrets_storage: $never_provisioner ) )
		);

		// Provisioning write failure (replace_failed) names wp-config.php not writable and saves nothing.
		$write_fail_provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$write_fail_provisioner->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $provisioned_path ) );
		$write_fail_provisioner->expects( self::once() )->method( 'provision' )->willReturn( SecretsStorageProvisioningResult::manual_required( 'replace_failed', 'Could not atomically replace wp-config.php.' ) );
		$write_fail_interaction = new CapturingProviderProfileInteraction();
		$_GET['view']           = 'signing-secrets';
		$_POST['ran_booster']   = $this->webhook_request(
			array(
				'label'  => 'Org webhooks',
				'target' => 'acme',
				'secret' => 'fixture-webhook-secret-value-long-enough-1234',
			)
		);
		$write_fail_response    = $write_fail_interaction->dispatch(
			$this->dispatcher( $this->dashboard( secrets: $secrets ), $secrets, $write_fail_interaction, secrets_storage: $write_fail_provisioner )
		);
		self::assertSame( 'validation_failure', $write_fail_response->kind );
		self::assertSame(
			'Nothing was saved. wp-config.php is not writable, so Booster cannot set up encrypted storage automatically. Open Secure credential storage in Settings for manual setup instructions.',
			$write_fail_response->feedback_message
		);
		self::assertSame( array(), $secrets->webhook_profiles( 'fixture' ) );

		// Successful webhook secret save bootstraps storage and prefixes toast with "Encrypted storage created.".
		$ok_provisioner = $this->createMock( SecretsStorageProvisioner::class );
		$ok_provisioner->expects( self::once() )->method( 'status' )->willReturn( SecretsStorageProvisioningResult::setup_available( $provisioned_path ) );
		$ok_provisioner->expects( self::once() )->method( 'provision' )->willReturn( SecretsStorageProvisioningResult::pending_verification( $provisioned_path ) );
		$ok_interaction = new CapturingProviderProfileInteraction();
		$ok_response    = $ok_interaction->dispatch(
			$this->dispatcher( $this->dashboard( secrets: $secrets ), $secrets, $ok_interaction, secrets_storage: $ok_provisioner )
		);
		self::assertSame( 'success', $ok_response->kind );
		self::assertSame( 'Encrypted storage created. Webhook secret saved.', $ok_response->feedback_message );
		self::assertCount( 1, $secrets->webhook_profiles( 'fixture' ) );
	}

	public function test_provider_modals_show_storage_setup_line_only_when_automatic_setup_is_available(): void {
		$provider                = array(
			'code'             => 'gh',
			'label'            => 'GitHub',
			'credential_kinds' => array(
				array(
					'code'               => 'token',
					'label'              => 'Token',
					'secret_label'       => 'Token',
					'secret_placeholder' => '',
					'fields'             => array(),
				),
			),
			'webhook_scopes'   => array(),
		);
		$has_credential_settings = true;
		$has_webhook_settings    = false;
		$webhook_profiles        = array();
		$credentials_url         = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials';
		$credential_form         = array(
			'open'          => false,
			'draft'         => false,
			'id'            => '',
			'label'         => '',
			'kind'          => 'token',
			'configuration' => array(),
			'expires_on'    => '',
			'provider_max'  => '',
			'self_destruct' => false,
			'field_errors'  => array(),
		);

		$storage_setup_on_save = true;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$with_note = (string) ob_get_clean();
		self::assertStringContainsString( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', $with_note );

		$storage_setup_on_save = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/provider/modals.php';
		$without_note = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Booster will create encrypted storage for credentials and add one line to wp-config.php.', $without_note );
	}

	/** @return array<string, array{string, string}> */
	public static function webhook_htmx_form_sources(): array {
		return array(
			'manual setup'   => array( 'manual_setup', ProviderProfileAdminController::MANUAL_WEBHOOK_ERROR_REGION ),
			'webhook editor' => array( 'webhook_editor', 'ran-booster-webhook-profile-error' ),
		);
	}

	#[DataProvider( 'webhook_htmx_form_sources' )]
	public function test_manual_setup_and_webhook_editor_htmx_failures_route_to_distinct_stable_error_regions_without_alert_role(
		string $form_source,
		string $region
	): void {
		// 1. Signed HTMX validation failure retargets the form source's own stable error ID without role="alert".
		$interaction = new CapturingProviderProfileInteraction();
		$dispatcher  = $this->dispatcher( $this->dashboard(), $this->secrets, $interaction );
		$this->enable_htmx_interaction( 'save-webhook-profile', 'fixture' );
		$submitted_request    = $this->webhook_request(
			array(
				'form_source' => $form_source,
				'label'       => '',
				'scope'       => 'repository',
				'target'      => 'acme/plugin',
				'secret'      => str_repeat( 'a', 32 ),
			)
		);
		$_POST['ran_booster'] = $submitted_request;

		$capture = $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() );
		self::assertTrue( $capture->terminated );
		self::assertSame( 422, $interaction->status );
		self::assertSame( '#' . $region, $interaction->retarget );
		self::assertStringContainsString( 'id="' . $region . '"', $capture->body );
		self::assertStringContainsString( 'Enter a label for this credential.', $capture->body );
		self::assertStringNotContainsString( 'role="alert"', $capture->body );

		// 2. Expired HTMX nonce also targets the form source's own stable error ID without role="alert".
		$controller        = $this->htmx_controller( $this->dashboard(), $this->secrets, interaction: $interaction->facade(), marker: 'EXPIRED_SENT' );
		$_POST['_wpnonce'] = 'expired';
		ob_start();
		try {
			$terminated = $this->capture_runtime_exception(
				static fn () => $controller->manage_credential_profiles( $submitted_request ),
				'Expected expired HTMX nonce response.'
			);
		} finally {
			$expired_html = (string) ob_get_clean();
		}
		self::assertSame( 'EXPIRED_SENT', $terminated->getMessage() );
		self::assertSame( 422, $controller->captured_status );
		self::assertSame( '#' . $region, $controller->captured_headers['HX-Retarget'] ?? null );
		self::assertStringContainsString( 'id="' . $region . '"', $expired_html );
		self::assertStringNotContainsString( 'role="alert"', $expired_html );
	}

	public function test_access_profile_validates_url_fields_and_refuses_host_determining_edit_without_secret(): void {
		$policies  = new ProviderSecretPolicyCatalog();
		$registry  = new ProviderRegistry( array( $this->self_hosted_provider( 'selfhosted', 'Self Hosted', 'pat', true ) ), $policies );
		$secrets   = SecretsFileTestFactory::create( $this->path, array(), $policies );
		$usage     = new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) );
		$presenter = new ProviderSettingsPresenter(
			$registry,
			$secrets,
			$usage,
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		);

		// 1. Presenter projects host_determining and url field metadata.
		$built = $presenter->build( 'selfhosted' );
		self::assertSame( 'url', $built['provider']['credential_kinds'][0]['fields'][0]['type'] ?? null );
		self::assertTrue( $built['provider']['credential_kinds'][0]['fields'][0]['host_determining'] ?? false );
		self::assertFalse( $built['provider']['credential_kinds'][0]['fields'][1]['host_determining'] ?? true );

		$evidence           = new ReplacementAwareBranchCheckEvidenceStore( static fn (): bool => true );
		$interaction        = new CapturingProviderProfileInteraction();
		$controller         = $this->controller( $this->dashboard( $registry, $secrets ), $secrets, providers: $registry, interaction: $interaction->facade(), branch_check_evidence: $evidence );
		$selfhosted_request = fn ( string $url, string $secret, array $extra = array(), string $owner = 'acme' ): array => $this->access_request(
			$extra + array(
				'provider'      => 'selfhosted',
				'label'         => 'Self Hosted',
				'kind'          => 'pat',
				'configuration' => array(
					'instance_url' => $url,
					'owner'        => $owner,
				),
				'secret'        => $secret,
			)
		);
		$capture_success    = static function ( array $payload ) use ( $controller, $interaction ): void {
			$interaction->response = null;
			$interaction->capture_call( static fn () => $controller->manage_credential_profiles( $payload ) );
			self::assertNotNull( $interaction->response );
			self::assertSame( 'success', $interaction->response->kind );
		};

		// 2. Reject invalid and credential-bearing URLs on native POST with field error attached to configuration.instance_url.
		foreach ( array(
			'not-a-url',
			'javascript:alert(1)',
			'https://user:pass@git.example.test/api',
			'https://token@git.example.test',
			'https://:@git.example.test',
			"https://git.example.test/api\n",
		) as $bad_url ) {
			$this->clear_htmx_request();
			$controller->manage_credential_profiles( $selfhosted_request( $bad_url, 'initial-secret-canary' ) );
			self::assertSame(
				array( 'configuration.instance_url' => 'Enter a valid URL.' ),
				ProviderProfileAdminController::take_field_errors( 'selfhosted' ),
				'Invalid URL must fail validation: ' . $bad_url
			);
		}
		self::assertSame( array(), $secrets->credential_profiles( 'selfhosted' ) );

		// 2b. Signed HTMX refusal for a credential-bearing URL carries data-ran-booster-error-field="configuration.instance_url".
		$this->enable_htmx_interaction( 'save-access-profile', 'selfhosted' );
		$bad_url_capture = $interaction->capture_call( static fn () => $controller->manage_credential_profiles( $selfhosted_request( 'https://user:pass@git.example.test/api', 'initial-secret-canary' ) ) );
		self::assertTrue( $bad_url_capture->terminated );
		self::assertSame( 422, $interaction->status );
		self::assertSame( '#ran-booster-access-profile-error', $interaction->retarget );
		self::assertStringContainsString( 'data-ran-booster-error-field="configuration.instance_url"', $bad_url_capture->body );
		self::assertStringContainsString( 'Enter a valid URL.', $bad_url_capture->body );
		self::assertStringNotContainsString( 'user:pass', $bad_url_capture->body );

		// 2c. Draft URL sanitization keeps only URLs accepted by is_valid_credential_url(), suppressing credential-bearing and noncanonical URLs while preserving percent-encoded paths.
		foreach ( array(
			'https://user:pass@git.example.test/api',
			'https://token@git.example.test',
			'https:user:pass@git.example.test',
			'https:/user:pass@git.example.test',
			'https:\\\\user:pass@git.example.test',
		) as $rejected_draft_url ) {
			self::assertSame( '', ProviderProfileAdminController::sanitize_draft_url_field( $rejected_draft_url ), 'Draft URL sanitizer must suppress invalid or credential-bearing URL: ' . $rejected_draft_url );
		}
		self::assertSame( 'https://git.example.test/api/my%20org/v4', ProviderProfileAdminController::sanitize_draft_url_field( 'https://git.example.test/api/my%20org/v4' ) );

		// 2d. Saving a percent-encoded URL path preserves %20 without sanitize_text_field() corruption.
		$capture_success( $selfhosted_request( 'https://git.example.test/api/my%20org/v4', 'percent-secret-canary', array( 'label' => 'Percent Encoded Host' ) ) );
		$percent_profiles = $secrets->credential_profiles( 'selfhosted' );
		self::assertCount( 1, $percent_profiles );
		$percent_id = (string) array_key_first( $percent_profiles );
		self::assertSame( 'https://git.example.test/api/my%20org/v4', $secrets->credential_material( 'selfhosted', $percent_id )['configuration']['instance_url'] ?? null );
		$secrets->delete_credential( 'selfhosted', $percent_id );

		// 3. Save a valid credential profile with a URL host-determining field.
		$saved_id = $secrets->save_credential(
			'selfhosted',
			'cred_selfhosted_ui',
			array(
				'label'         => 'Self Hosted',
				'kind'          => 'pat',
				'configuration' => array(
					'instance_url' => 'https://git.one.example',
					'owner'        => 'acme',
				),
			),
			'initial-secret-canary'
		);

		// 4. Native POST editing a host-determining URL with blank secret fails on secret field without mutating storage or bumping evidence.
		$this->clear_htmx_request();
		$host_change_request = $selfhosted_request( 'https://git.two.example', '', array( 'id' => $saved_id ) );
		$controller->manage_credential_profiles( $host_change_request );
		self::assertSame(
			array( 'secret' => 'Enter the credential secret again when changing a host setting.' ),
			ProviderProfileAdminController::take_field_errors( 'selfhosted' )
		);
		self::assertSame( array(), $evidence->invalidated_profiles );
		self::assertSame( 'https://git.one.example', $secrets->credential_material( 'selfhosted', $saved_id )['configuration']['instance_url'] ?? null );
		self::assertSame( 'initial-secret-canary', $secrets->credential_material( 'selfhosted', $saved_id )['secret'] ?? null );

		// 5. Signed HTMX POST editing the host-determining URL with blank secret returns 422 without mutating storage.
		$this->enable_htmx_interaction( 'save-access-profile', 'selfhosted', $saved_id );
		$refusal_capture = $interaction->capture_call( static fn () => $controller->manage_credential_profiles( $host_change_request ) );
		self::assertTrue( $refusal_capture->terminated );
		self::assertSame( 422, $interaction->status );
		self::assertSame( '#ran-booster-access-profile-error', $interaction->retarget );
		self::assertStringContainsString( 'data-ran-booster-error-field="secret"', $refusal_capture->body );
		self::assertStringContainsString( 'Enter the credential secret again when changing a host setting.', $refusal_capture->body );
		self::assertSame( 'https://git.one.example', $secrets->credential_material( 'selfhosted', $saved_id )['configuration']['instance_url'] ?? null );

		// 6. Editing a non-host-determining field with blank secret succeeds and retains the secret.
		$capture_success(
			$selfhosted_request(
				'https://git.one.example',
				'',
				array(
					'id'    => $saved_id,
					'label' => 'Self Hosted Renamed',
				),
				'beta'
			)
		);
		self::assertSame( 'beta', $secrets->credential_material( 'selfhosted', $saved_id )['configuration']['owner'] ?? null );
		self::assertSame( 'initial-secret-canary', $secrets->credential_material( 'selfhosted', $saved_id )['secret'] ?? null );

		// 7. Re-entering a fresh secret allows changing the host-determining URL.
		$capture_success(
			$selfhosted_request(
				'https://git.two.example',
				'fresh-secret-canary',
				array(
					'id'    => $saved_id,
					'label' => 'Self Hosted Moved',
				),
				'beta'
			)
		);
		self::assertSame( 'https://git.two.example', $secrets->credential_material( 'selfhosted', $saved_id )['configuration']['instance_url'] ?? null );
		self::assertSame( 'fresh-secret-canary', $secrets->credential_material( 'selfhosted', $saved_id )['secret'] ?? null );

		// 8. Profile projection suppresses any stored URL that fails is_valid_credential_url() while preserving valid percent-encoded URLs verbatim.
		$legacy_rejected_urls = array(
			'cred_legacy_userinfo'           => 'https://leaked-user:leaked-pass@git.example.test/api',
			'cred_legacy_noslash_userinfo'   => 'https:user:pass@git.example.test',
			'cred_legacy_oneslash_userinfo'  => 'https:/user:pass@git.example.test',
			'cred_legacy_backslash_userinfo' => 'https:\\\\user:pass@git.example.test',
		);
		foreach ( $legacy_rejected_urls as $legacy_id => $legacy_url ) {
			$secrets->save_credential(
				'selfhosted',
				$legacy_id,
				array(
					'label'         => 'Legacy ' . $legacy_id,
					'kind'          => 'pat',
					'configuration' => array(
						'instance_url' => $legacy_url,
						'owner'        => 'acme',
					),
				),
				'legacy-secret-canary'
			);
		}
		$secrets->save_credential(
			'selfhosted',
			'cred_valid_percent',
			array(
				'label'         => 'Valid Percent Encoded',
				'kind'          => 'pat',
				'configuration' => array(
					'instance_url' => 'https://git.example.test/api/my%20org/v4',
					'owner'        => 'acme',
				),
			),
			'valid-percent-secret-canary'
		);
		$projected_by_id = array_column( $presenter->build( 'selfhosted' )['credential_profiles'], null, 'id' );
		foreach ( $legacy_rejected_urls as $legacy_id => $legacy_url ) {
			self::assertSame( '', $projected_by_id[ $legacy_id ]['configuration']['instance_url'] ?? null, 'Profile projection must suppress invalid or malformed URL: ' . $legacy_url );
		}
		self::assertSame( 'https://git.example.test/api/my%20org/v4', $projected_by_id['cred_valid_percent']['configuration']['instance_url'] ?? null );
	}

	public function test_optional_absent_host_field_edit_preserves_absence_without_secret_reentry_and_native_draft_suppresses_userinfo(): void {
		$policies        = new ProviderSecretPolicyCatalog();
		$registry        = new ProviderRegistry( array( $this->self_hosted_provider( 'optself', 'Optional Self Hosted', 'self-hosted', false ) ), $policies );
		$secrets         = SecretsFileTestFactory::create( $this->path, array(), $policies );
		$interaction     = new CapturingProviderProfileInteraction();
		$controller      = $this->controller(
			$this->dashboard( $registry, $secrets ),
			$secrets,
			providers: $registry,
			interaction: $interaction->facade(),
			branch_check_evidence: new ReplacementAwareBranchCheckEvidenceStore( static fn (): bool => true )
		);
		$optself_request = fn ( string $id, string $label, string $url, string $owner ): array => $this->access_request(
			array(
				'provider'      => 'optself',
				'id'            => $id,
				'label'         => $label,
				'kind'          => 'self-hosted',
				'configuration' => array(
					'instance_url' => $url,
					'owner'        => $owner,
				),
				'secret'        => '',
			)
		);

		// Save a credential whose optional host-determining field is absent from stored configuration.
		$saved_id = $secrets->save_credential(
			'optself',
			'cred_absent_host',
			array(
				'label'         => 'Initial label',
				'kind'          => 'self-hosted',
				'configuration' => array( 'owner' => 'acme' ),
			),
			'absent-host-secret-canary'
		);

		// Routine label + non-host edit leaving the optional host field blank must succeed without secret re-entry.
		$this->enable_htmx_interaction( 'save-access-profile', 'optself', $saved_id );
		$interaction->capture_call( static fn () => $controller->manage_credential_profiles( $optself_request( $saved_id, 'Updated label only', '', 'beta' ) ) );
		self::assertNotNull( $interaction->response );
		self::assertSame( 'success', $interaction->response->kind );
		$updated = $secrets->credential_material( 'optself', $saved_id );
		self::assertIsArray( $updated );
		self::assertSame( 'Updated label only', $updated['label'] );
		self::assertSame( 'beta', $updated['configuration']['owner'] ?? null );
		self::assertArrayNotHasKey( 'instance_url', $updated['configuration'] );
		self::assertSame( 'absent-host-secret-canary', $updated['secret'] );

		// Actually adding a value to the previously absent optional host field with blank secret must still be refused.
		$this->clear_htmx_request();
		$controller->manage_credential_profiles( $optself_request( $saved_id, 'Adding host', 'https://git.added.example', 'beta' ) );
		self::assertSame(
			array( 'secret' => 'Enter the credential secret again when changing a host setting.' ),
			ProviderProfileAdminController::take_field_errors( 'optself' )
		);
		self::assertArrayNotHasKey( 'instance_url', $secrets->credential_material( 'optself', $saved_id )['configuration'] ?? array() );

		// Native error draft in Dashboard suppresses rejected credential-bearing URLs and preserves percent-encoded paths.
		$dashboard = $this->dashboard( $registry, $secrets );
		$dashboard->add_message( new \WP_Error( 'ran_booster_credentials_error', 'Enter a valid URL.' ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_GET['view']              = 'credentials';

		foreach ( array(
			'https://user:pass@git.example.test/api',
			'https:user:pass@git.example.test',
			'https:/user:pass@git.example.test',
			'https:\\\\user:pass@git.example.test',
		) as $rejected_native_url ) {
			$_POST['ran_booster'] = $optself_request( '', 'Cred URL Draft', addslashes( $rejected_native_url ), 'acme' );
			$view_data            = $dashboard->get_index( 'optself' );
			self::assertIsArray( $view_data );
			$userinfo_draft = $view_data['credential_form_request'] ?? array();
			self::assertIsArray( $userinfo_draft );
			self::assertSame( '', $userinfo_draft['configuration']['instance_url'] ?? null, 'Native error draft must suppress invalid or malformed URL: ' . $rejected_native_url );
			self::assertSame( 'acme', $userinfo_draft['configuration']['owner'] ?? null );
		}

		$_POST['ran_booster']['configuration']['instance_url'] = 'https://git.example.test/api/my%20org/v4';
		$percent_view = $dashboard->get_index( 'optself' );
		self::assertIsArray( $percent_view );
		$percent_draft = $percent_view['credential_form_request'] ?? array();
		self::assertIsArray( $percent_draft );
		self::assertSame( 'https://git.example.test/api/my%20org/v4', $percent_draft['configuration']['instance_url'] ?? null );
	}

	public function test_credential_deletion_records_activity_and_secret_free_logs_on_success_and_failure(): void {
		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$this->start_log_capture();

		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard();
		$lookup               = new InMemoryPublicRepositoryLookupProfileStore();
		$_GET['view']         = 'credentials';
		$_POST['ran_booster'] = $this->delete_access_request();
		$ok                   = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, $lookup, activity: $activity ) );
		self::assertSame( 'success', $ok->kind );

		// Second delete on the now-missing credential records failed credential.delete Activity + log.
		$fail = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, $lookup, activity: $activity ) );
		self::assertSame( 'validation_failure', $fail->kind );

		self::assertCount( 2, $connection->inserted );
		self::assertSame( array( 'credential.delete', 'credential.delete' ), array_column( $connection->inserted, 'operation' ) );
		$lines = implode( "\n", $this->captured_log_lines() );
		self::assertStringContainsString( '"outcome_code":"credential_deleted"', $lines );
		self::assertStringContainsString( '"outcome_code":"credential_delete_failed"', $lines );
	}

	public function test_webhook_controller_preserves_verification_on_label_edit_and_clears_on_rotation_and_delete(): void {
		$storage = array(
			'exists' => false,
			'value'  => array(),
		);
		$state   = new WebhookStateStore(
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
		$state->record_verified( 'fixture', '101', '2026-09-01T00:00:00Z', 'webhook_existing' );
		$state->record_verified( 'fixture', '303', '2026-09-01T00:00:00Z', 'other_hook' );
		$run  = function ( array $request ) use ( $state ): CapturedProviderProfileResponse {
			$_POST['ran_booster'] = $request;
			$_GET['view']         = 'signing-secrets';
			$interaction          = new CapturingProviderProfileInteraction();
			return $interaction->dispatch( $this->dispatcher( $this->dashboard(), $this->secrets, $interaction, webhook_state: $state ) );
		};
		$save = $this->webhook_request(
			array(
				'id'     => 'webhook_existing',
				'label'  => 'Renamed hook',
				'target' => 'existing-workspace',
				'secret' => '',
			)
		);

		self::assertSame( 'success', $run( $save )->kind );
		self::assertSame( '2026-09-01T00:00:00Z', $state->find( 'fixture', '101' )['last_verified_at'] ?? null );

		$save['secret'] = 'rotated-webhook-secret-value-0123456789abcdef';
		self::assertSame( 'success', $run( $save )->kind );
		self::assertNull( $state->find( 'fixture', '101' ) );
		self::assertSame( 'other_hook', $state->find( 'fixture', '303' )['last_verified_secret_id'] ?? null );

		$state->record_verified( 'fixture', '101', '2026-09-02T00:00:00Z', 'webhook_existing' );
		self::assertSame(
			'success',
			$run(
				array(
					'action'    => 'delete-webhook-profile',
					'provider'  => 'fixture',
					'id'        => 'webhook_existing',
					'confirmed' => '1',
				)
			)->kind
		);
		self::assertNull( $state->find( 'fixture', '101' ) );
	}

	private function temp_directory( string $prefix ): string {
		$directory = sys_get_temp_dir() . '/' . $prefix . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary fixture directory.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$this->temp_dirs[] = $directory;
		return $directory;
	}

	private function temp_sidecar( string $prefix ): string {
		$path                  = $this->temp_directory( $prefix ) . '/ran-booster-store.json';
		$this->temp_sidecars[] = $path;
		return $path;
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

	private function capture_runtime_exception( callable $callback, string $failure_message ): \RuntimeException {
		$caught = null;
		try {
			$callback();
		} catch ( AssertionFailedError $assertion ) {
			throw $assertion;
		} catch ( \RuntimeException $exception ) {
			$caught = $exception;
		}
		self::assertInstanceOf( \RuntimeException::class, $caught, $failure_message );
		return $caught;
	}

	private function dashboard(
		?ProviderRegistry $providers = null,
		?SecretsFile $secrets = null,
		?CredentialUsageDatabase $usage_database = null,
		?InMemoryPublicRepositoryLookupProfileStore $lookup = null,
		?InMemoryCredentialExpiryObservationStore $expiry = null
	): CapturingProfileDashboard {
		$providers ??= $this->providers;
		$secrets   ??= $this->secrets;
		$database    = $this->createStub( Database::class );
		$plugins     = $this->empty_plugins();
		$themes      = $this->empty_themes();
		$usage       = new CredentialUsageReader( $usage_database ?? new CredentialUsageDatabase(), 'wp_ran_booster_packages', $database );
		$presenter   = new ProviderSettingsPresenter(
			$providers,
			$secrets,
			$usage,
			$lookup ?? new InMemoryPublicRepositoryLookupProfileStore(),
			$expiry ?? new InMemoryCredentialExpiryObservationStore()
		);

		return new CapturingProfileDashboard(
			$database,
			$plugins,
			$this->createStub( Booster::class ),
			$themes,
			$presenter,
			new TroubleshootingService( $this->createStub( LocalTroubleshootingService::class ), $providers ),
			admin_tabs: new AdminTabRegistry( $providers ),
			providers: $providers
		);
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
			$secrets->method( 'credential_profiles' )->willReturn( $this->secrets->credential_profiles( 'fixture' ) );
			$secrets->method( 'webhook_profiles' )->willReturn( $this->secrets->webhook_profiles( 'fixture' ) );
		}
		$secrets->expects( self::once() )->method( $method )->willThrowException( $exception );
		return $secrets;
	}

	/**
	 * @param array<string, mixed> $request
	 */
	private function dispatch_native_storage_failure( array $request, string $method, \Throwable $exception ): string|CapturedProviderProfileResponse {
		$secrets              = $this->failing_secrets_mock( $method, $exception );
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard( secrets: $secrets );
		$dispatcher           = $this->dispatcher( $dashboard, $secrets, $interaction );
		$action               = (string) $request['action'];
		$_POST['ran_booster'] = $request;
		$_GET['view']         = str_contains( $action, 'access' ) ? 'credentials' : 'signing-secrets';
		$this->clear_htmx_request();

		return 'save-access-profile' === $action
			? $this->native_failure( $dashboard, $interaction, $dispatcher )
			: $interaction->dispatch( $dispatcher );
	}

	/**
	 * @param array<string, mixed> $request
	 * @return array{CapturingProviderProfileInteraction, HtmxResponseCapture}
	 */
	private function dispatch_htmx_storage_failure( array $request, string $method, \Throwable $exception ): array {
		$secrets              = $this->failing_secrets_mock( $method, $exception );
		$interaction          = new CapturingProviderProfileInteraction();
		$dashboard            = $this->dashboard( secrets: $secrets );
		$dispatcher           = $this->dispatcher( $dashboard, $secrets, $interaction );
		$action               = (string) $request['action'];
		$_POST['ran_booster'] = $request;
		$_GET['view']         = str_contains( $action, 'access' ) ? 'credentials' : 'signing-secrets';
		$this->enable_htmx_interaction(
			$action,
			is_string( $request['provider'] ?? null ) ? $request['provider'] : 'fixture',
			is_string( $request['id'] ?? null ) ? $request['id'] : null
		);
		$capture = $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() );

		return array( $interaction, $capture );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function access_request( array $overrides = array() ): array {
		return $overrides + array(
			'action'        => 'save-access-profile',
			'provider'      => 'fixture',
			'label'         => 'Deployment access',
			'kind'          => 'api-key',
			'configuration' => array( 'tenant' => 'deployment' ),
			'secret'        => 'secret-canary-access',
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function delete_access_request( array $overrides = array() ): array {
		return $overrides + array(
			'action'    => 'delete-access-profile',
			'provider'  => 'fixture',
			'id'        => 'credential_existing',
			'confirmed' => '1',
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function swap_access_request( array $overrides = array() ): array {
		return $overrides + array(
			'action'                 => 'swap-access-profile',
			'provider'               => 'fixture',
			'id'                     => 'credential_existing',
			'confirmed'              => '1',
			'replacement_id'         => 'credential_backup',
			'transfer_public_lookup' => '1',
		);
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private function webhook_request( array $overrides = array() ): array {
		return $overrides + array(
			'action'   => 'save-webhook-profile',
			'provider' => 'fixture',
			'label'    => 'Owner hook',
			'scope'    => 'owner',
			'target'   => 'workspace',
			'secret'   => 'secret-canary-webhook-secret-value',
		);
	}

	private function seed_credential(
		string $id,
		string $label,
		string $tenant = 'backup',
		string $secret = 'fixture-backup-access-secret'
	): void {
		$this->secrets->save_credential(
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
		$db        = new CredentialUsageDatabase();
		$db->count = (string) $count;
		if ( null !== $update_result ) {
			$db->update_result = $update_result;
		}
		if ( null !== $fail_on ) {
			$db->fail_query_on = $fail_on;
		}
		$rows     = array(
			(object) array(
				'type'    => '1',
				'package' => 'acme/plugin-one.php',
			),
			(object) array(
				'type'    => '2',
				'package' => 'acme-theme-two',
			),
		);
		$db->rows = array_slice( $rows, 0, $count );
		return $db;
	}

	private function lookup_store(
		?string $current = null,
		?string $concurrent_winner = null,
		?\Throwable $write_failure = null
	): InMemoryPublicRepositoryLookupProfileStore {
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

	private function empty_plugins(): PluginRepository {
		return new class() extends PluginRepository {
			public function __construct() {}
		};
	}

	private function empty_themes(): ThemeRepository {
		return new class() extends ThemeRepository {
			public function __construct() {}
		};
	}

	/** @param array<array-key, Package> $packages */
	private function plugins_returning( array $packages ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( $packages );
		return $plugins;
	}

	/** @param array<array-key, Package> $packages */
	private function themes_returning( array $packages ): ThemeRepository {
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( $packages );
		return $themes;
	}

	private function rotated_secret( CapturedProviderProfileResponse $response ): string {
		return ProviderProfileAdminController::verified_rotation( 'fixture', $this->canonical_query( $response ) )[ ProviderProfileAdminController::ROTATED_SECRET ] ?? '';
	}

	/** @return array<array-key, mixed> */
	private function canonical_query( CapturedProviderProfileResponse $response ): array {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused signed redirect fixture.
		parse_str( (string) parse_url( $response->request->canonical_url, PHP_URL_QUERY ), $query );
		return $query;
	}

	private function save_changed_webhook( ?string $id, string $scope, string $target, string $secret, bool $enhanced = false ): CapturedProviderProfileResponse {
		$policies        = new ProviderSecretPolicyCatalog();
		$this->providers = new ProviderRegistry(
			array(
				$this->provider(
					array(
						new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner' ),
						new WebhookScopeMetadata( 'repository', 'Repository', true, 'Repository' ),
					)
				),
			),
			$policies
		);
		$plugins         = $this->plugins_returning(
			array(
				$this->fixture_package( 'owner/zeta', '106' ),
				$this->fixture_package( 'owner/alpha', '101' ),
				$this->fixture_package( 'owner/beta', '102' ),
				$this->fixture_package( 'owner/gamma', '103', PackageSource::RELEASE_ASSET ),
			)
		);
		$themes          = $this->themes_returning( array() );
		foreach ( array(
			'webhook_owner' => array( 'owner', 'owner', '', 'fixture-owner-webhook-secret-value' ),
			'webhook_beta'  => array( 'repository', 'owner/beta', '102', 'fixture-beta-webhook-secret-value' ),
		) as $seed_id => $seed ) {
			$this->secrets->save_webhook(
				'fixture',
				$seed_id,
				array(
					'label'        => 'Seeded ' . $seed_id,
					'scope'        => $seed[0],
					'target'       => $seed[1],
					'authority_id' => $seed[2],
					'origin'       => 'manual',
				),
				$seed[3]
			);
		}

		$interaction                        = new CapturingProviderProfileInteraction();
		$dashboard                          = $this->dashboard();
		$dashboard->fail_on_failure_message = true;
		$_GET['view']                       = 'signing-secrets';
		$_POST['ran_booster']               = array_filter(
			array(
				'action'   => 'save-webhook-profile',
				'provider' => 'fixture',
				'id'       => $id,
				'label'    => 'Edited <b>label</b>',
				'scope'    => $scope,
				'target'   => $target,
				'secret'   => $secret,
			),
			static fn ( ?string $value ): bool => null !== $value
		);
		$this->clear_htmx_request();
		if ( $enhanced ) {
			$this->enable_htmx_interaction( 'save-webhook-profile', 'fixture', $id );
		}
		$this->last_interaction = $interaction;

		$response = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, plugins: $plugins, themes: $themes ) );
		self::assertSame( 0, $dashboard->add_message_calls );
		return $response;
	}

	private function fixture_package( string $repository, string $repository_id, PackageSource $source = PackageSource::BRANCH ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_identifier' )->willReturn( $repository . '/plugin.php' );
		$package->method( 'get_provider_code' )->willReturn( 'fixture' );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'fixture', $repository, $repository_id, 'main', false, null ) );
		$package->method( 'get_provider_repository_id' )->willReturn( $repository_id );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$package->method( 'get_credential_id' )->willReturn( '' );
		return $package;
	}

	/**
	 * Reopen the fixture sidecar with a provider that can check credentials.
	 *
	 * @param (\Closure(string): CredentialValidationResult)|(\Closure(): CredentialValidationResult) $validate
	 */
	private function use_checking_provider( \Closure $validate ): void {
		$policies        = new ProviderSecretPolicyCatalog();
		$this->secrets   = SecretsFileTestFactory::create( $this->path, array(), $policies );
		$this->providers = new ProviderRegistry( array( $this->provider( validate: $validate ) ), $policies );
	}

	/** @return \ArrayObject<int, string> The updater lock's acquire and release order. */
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

	/** The secrets file's own lock is free, so a provider call can never hold the save. */
	private function assert_secrets_lock_is_free(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- flock needs a native handle on the fixture's lock file.
		$handle = fopen( $this->path . '.lock', 'c' );
		self::assertIsResource( $handle );
		try {
			self::assertTrue( flock( $handle, LOCK_EX | LOCK_NB ) );
			flock( $handle, LOCK_UN );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closes the native handle opened above.
			fclose( $handle );
		}
	}

	private function dispatch_save( InMemoryCredentialExpiryObservationStore $expiry, ?ActivityStore $activity = null ): CapturedProviderProfileResponse {
		$dashboard   = $this->dashboard();
		$interaction = new CapturingProviderProfileInteraction();
		$response    = $interaction->dispatch( $this->dispatcher( $dashboard, $this->secrets, $interaction, expiry_observations: $expiry, activity: $activity ) );
		self::assertSame( 0, $dashboard->add_failure_message_calls );
		return $response;
	}

	/** Hold the real updater lock as another Booster operation and route the profile controller through the real lock; returns the holder's token. */
	private function hold_updater_lock(): string {
		$this->previous_database = $GLOBALS['wpdb'] ?? null;
		$this->replaced_database = true;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The updater lock reads its rows through this isolated fake.
		$GLOBALS['wpdb'] = new AttemptRepositoryDatabase();
		WordPressUpdaterLock::take_refusal();
		$token              = ( new WordPressUpdaterLock() )->acquire();
		$this->updater_lock = new WordPressUpdaterLock();
		return $token;
	}

	private function database(): AttemptRepositoryDatabase {
		$database = $GLOBALS['wpdb'];
		self::assertInstanceOf( AttemptRepositoryDatabase::class, $database );
		return $database;
	}

	/** @return array<string, mixed> */
	private function lock_refused_request( string $action ): array {
		return 'delete-access-profile' === $action
			? $this->delete_access_request()
			: $this->access_request(
				array(
					'label'  => 'Refused credential',
					'secret' => 'secret-canary-lock-refusal',
				)
			);
	}

	/** Load the signed outcome URL as the next admin GET and return the notices it renders. */
	private function land_on( string $url ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused signed redirect fixture.
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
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

	private function native_failure( Dashboard $dashboard, CapturingProviderProfileInteraction $interaction, Dispatcher $dispatcher ): string {
		$capture = $interaction->capture_call( static fn () => $dispatcher->dispatch_post_requests() );
		self::assertFalse( $capture->terminated, 'Native failures must return to rendering the current POST.' );
		self::assertNull( $interaction->response, 'No redirect or flash outcome may be produced.' );
		self::assertCount( 1, $dashboard->messages );
		$message = $dashboard->messages[0];
		self::assertIsArray( $message );
		self::assertSame( 'ran_booster_credentials_error', $message['code'] );
		self::assertIsString( $message['message'] );
		return $message['message'];
	}

	/** A store bound to the fixture secrets, holding a provider observation of the existing credential. */
	private function observed_expiry(): InMemoryCredentialExpiryObservationStore {
		$store = new InMemoryCredentialExpiryObservationStore();
		$store->read_material_tags_with( $this->secrets->credential_material_tag( ... ) );
		$store->record_provider_expiry( 'fixture', 'credential_existing', CredentialExpiryReport::known( '2026-09-10T12:00:00Z' ), '2026-08-08T12:00:00Z', $this->secrets->credential_material_tag( 'fixture', 'credential_existing' ) ?? '' );
		return $store;
	}

	private function seed_stored_profiles(): void {
		$this->seed_credential( 'credential_existing', 'Existing credential', 'existing', 'fixture-existing-access-secret' );
		$this->secrets->save_webhook(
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
	 * @param (\Closure(string): CredentialValidationResult)|null $validate A credential check, when the fixture offers one.
	 */
	private function provider( ?array $webhook_scopes = null, ?\Closure $validate = null ): RepositoryProvider {
		$code           = ProviderCode::parse( 'fixture' );
		$webhook_policy = $this->createStub( ProviderWebhookPolicy::class );
		$webhook_policy->method( 'get_provider' )->willReturn( $code );
		$webhook_policy->method( 'repository_target_matches' )->willReturnCallback( static fn ( string $target, string $locator ): bool => $target === $locator );
		$webhook_policy->method( 'normalize_webhook' )
			->willReturnCallback(
				static fn ( array $metadata, mixed $secret ): array => array(
					'label'        => (string) ( $metadata['label'] ?? '' ),
					'scope'        => (string) ( $metadata['scope'] ?? '' ),
					'target'       => (string) ( $metadata['target'] ?? '' ),
					'authority_id' => (string) ( $metadata['authority_id'] ?? '' ),
					'secret'       => (string) $secret,
				)
			);

		$provider = $this->createStubForIntersectionOfInterfaces(
			array_merge(
				array(
					RepositoryProvider::class,
					ProviderCredentialPolicySupplier::class,
					WebhookNormalizer::class,
				),
				null === $validate ? array() : array( CredentialValidator::class )
			)
		);
		if ( null !== $validate ) {
			$provider->method( 'validate_credential' )->willReturnCallback( $validate );
		}
		$provider->method( 'get_metadata' )
			->willReturn(
				new ProviderMetadata(
					$code,
					'Fixture',
					'https://example.test/',
					'Owner',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata(
								'api-key',
								'API key',
								'API key',
								'',
								array( new CredentialFieldMetadata( 'tenant', 'Tenant', 'text', true ) )
							),
						),
						$webhook_scopes ?? array( new WebhookScopeMetadata( 'owner', 'Owner', true, 'Owner' ) )
					)
				)
			);
		$provider->method( 'get_credential_policy' )->willReturn( new ExternalFixtureCredentialPolicy( $code ) );
		$provider->method( 'get_webhook_policy' )->willReturn( $webhook_policy );

		self::assertInstanceOf( RepositoryProvider::class, $provider );
		return $provider;
	}

	private function self_hosted_provider( string $code, string $label, string $kind, bool $url_required ): RepositoryProvider {
		return new class( $code, $label, $kind, $url_required ) implements RepositoryProvider, ProviderCredentialPolicySupplier {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct(
				private readonly string $code,
				private readonly string $label,
				private readonly string $kind,
				private readonly bool $url_required
			) {}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata(
					ProviderCode::parse( $this->code ),
					$this->label,
					'https://git.one.example/',
					'Owner',
					new ProviderAdminMetadata(
						array(
							new CredentialKindMetadata(
								$this->kind,
								'Personal access token',
								'Access token',
								'tok_...',
								array(
									new CredentialFieldMetadata( 'instance_url', 'Instance URL', 'url', $this->url_required, 'https://git.example', 'API base URL.', true ),
									new CredentialFieldMetadata( 'owner', 'Owner', 'text', false, 'acme', 'Default owner.' ),
								)
							),
						),
						array()
					)
				);
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				$code = $this->code;
				return new class( $code ) implements ProviderCredentialPolicy {
					public function __construct( private readonly string $code ) {}

					public function get_provider(): ProviderCode {
						return ProviderCode::parse( $this->code );
					}

					public function normalize_credential( array $metadata, mixed $secret ): array {
						return array(
							'label'         => (string) ( $metadata['label'] ?? '' ),
							'kind'          => (string) ( $metadata['kind'] ?? '' ),
							'configuration' => is_array( $metadata['configuration'] ?? null ) ? $metadata['configuration'] : array(),
							'secret'        => (string) $secret,
						);
					}

					public function get_constant_names(): array {
						return array();
					}

					public function credential_from_constants( array $constants ): ?array {
						unset( $constants );
						return null;
					}

					public function validate_submitted_credential( array $metadata, #[\SensitiveParameter] string $secret ): void {
						unset( $metadata, $secret );
					}
				};
			}
		};
	}

	private function controller(
		Dashboard $dashboard,
		SecretsFile $secrets,
		?ProviderRegistry $providers = null,
		?InMemoryPublicRepositoryLookupProfileStore $lookup = null,
		?CoreAdminInteractionFacade $interaction = null,
		?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null
	): ProviderProfileAdminController {
		return new ProviderProfileAdminController(
			$dashboard,
			$providers ?? $this->providers,
			$secrets,
			new ManagedPackageWebhookAuthorityResolver( $this->empty_plugins(), $this->empty_themes() ),
			$this->updater_lock,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) ),
			$lookup ?? new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$interaction,
			$branch_check_evidence ?? $this->createStub( RepositoryBranchCheckEvidenceStore::class )
		);
	}

	private function htmx_controller(
		Dashboard $dashboard,
		SecretsFile $secrets,
		?CoreAdminInteractionFacade $interaction = null,
		string $marker = 'HTMX_TERMINATED'
	): CapturingHtmxProviderProfileController {
		$controller                     = new CapturingHtmxProviderProfileController(
			$dashboard,
			$this->providers,
			$secrets,
			new ManagedPackageWebhookAuthorityResolver( $this->empty_plugins(), $this->empty_themes() ),
			$this->updater_lock,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages', $this->createStub( Database::class ) ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$interaction,
			$this->createStub( RepositoryBranchCheckEvidenceStore::class )
		);
		$controller->termination_marker = $marker;
		return $controller;
	}

	private function dispatcher(
		Dashboard $dashboard,
		SecretsFile $secrets,
		CapturingProviderProfileInteraction $interaction,
		?InMemoryPublicRepositoryLookupProfileStore $lookup = null,
		?InMemoryCredentialExpiryObservationStore $expiry_observations = null,
		?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null,
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		?ActivityStore $activity = null,
		?CredentialUsageDatabase $usage_database = null,
		?SecretsStorageProvisioner $secrets_storage = null,
		?WebhookStateStore $webhook_state = null
	): Dispatcher {
		$plugins             ??= $this->empty_plugins();
		$themes              ??= $this->empty_themes();
		$lookup              ??= new InMemoryPublicRepositoryLookupProfileStore();
		$expiry_observations ??= new InMemoryCredentialExpiryObservationStore();
		$usage                 = new CredentialUsageReader(
			$usage_database ?? new CredentialUsageDatabase(),
			'wp_ran_booster_packages',
			$this->createStub( Database::class )
		);

		return new Dispatcher(
			$dashboard,
			$this->providers,
			$secrets,
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $this->providers ), plugins: $plugins, themes: $themes, providers: $this->providers ),
			$this->updater_lock,
			credential_usage: $usage,
			public_lookup_profiles: $lookup,
			expiry_observations: $expiry_observations,
			secrets_storage: $secrets_storage,
			provider_profile_interaction: new ProviderProfileAdminController(
				$dashboard,
				$this->providers,
				$secrets,
				new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
				$this->updater_lock,
				$usage,
				$lookup,
				$expiry_observations,
				$interaction->facade(),
				$branch_check_evidence ?? $this->createStub( RepositoryBranchCheckEvidenceStore::class ),
				$activity,
				$secrets_storage,
				$webhook_state
			)
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider profile interaction fixtures.
final class CapturingProfileDashboard extends Dashboard {

	public int $add_message_calls         = 0;
	public int $add_failure_message_calls = 0;
	public bool $fail_on_failure_message  = false;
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
		if ( $this->fail_on_failure_message ) {
			\PHPUnit\Framework\Assert::fail( 'Unexpected mutation failure: ' . $failure->getMessage() );
		}
		parent::add_failure_message( $message, $failure, $context );
	}

	public function name_refusing_lock_owner( ?string $holder ): void {
		$this->refusing_lock_owners[] = $holder;
		parent::name_refusing_lock_owner( $holder );
	}

	/**
	 * Return rendered view data directly so tests exercise public Dashboard routes without template side effects.
	 *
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

	public function __construct(
		public readonly string $kind,
		public readonly SignedAdminInteractionRequest $request,
		public readonly string $feedback_message
	) {}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider profile interaction fixtures.
final class CapturingProviderProfileInteraction {

	public ?CapturedProviderProfileResponse $response = null;
	public ?int $status                               = null;
	public ?string $retarget                          = null;
	public bool $enhanced_redirect                    = false;
	public ?string $url                               = null;
	public mixed $held_row                            = null;
	private CoreAdminInteractionFacade $facade;

	public function __construct() {
		$this->facade = new CoreAdminInteractionFacade();
	}

	public function facade(): CoreAdminInteractionFacade {
		return $this->facade;
	}

	public function capture_call( callable $callback ): HtmxResponseCapture {
		$capture = HtmxResponseCapture::capture( $callback );
		if ( null !== $capture->status ) {
			$this->status = $capture->status;
		}
		if ( null !== $capture->header( 'HX-Retarget' ) ) {
			$this->retarget = $capture->header( 'HX-Retarget' );
		}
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
		if ( '' !== $capture->body ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Replays captured response bytes into the test's own output buffer.
			echo $capture->body;
		}
		if ( ! $capture->terminated || null === $this->response ) {
			throw new \RuntimeException( 'Provider profile response was not captured.' );
		}

		return $this->response;
	}

	private function capture_redirect( string $url ): void {
		$this->url = $url;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused signed redirect fixture.
		$query = parse_url( $url, PHP_URL_QUERY );
		parse_str( is_string( $query ) ? $query : '', $args );
		$return_url = is_string( $args['ran_booster_interaction_return'] ?? null )
			? $args['ran_booster_interaction_return']
			: '';
		$operation  = $args['ran_booster_interaction_operation'] ?? '';
		\PHPUnit\Framework\Assert::assertIsString( $operation );
		$target = $args['ran_booster_interaction_target'] ?? '';
		\PHPUnit\Framework\Assert::assertIsString( $target );
		$error_region = $args['ran_booster_interaction_error_region'] ?? '';
		\PHPUnit\Framework\Assert::assertIsString( $error_region );
		$outcome = $args['ran_booster_interaction_outcome'] ?? '';
		\PHPUnit\Framework\Assert::assertIsString( $outcome );
		\PHPUnit\Framework\Assert::assertArrayNotHasKey( 'ran_booster_interaction_message', $args );
		// The text travels in the one-shot per-user row, never in the URL.
		$this->held_row = $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] ?? null;
		$held           = $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ]['message'] ?? '';
		$message        = is_string( $held ) ? $held : '';
		unset( $GLOBALS['ran_booster_interaction_test_meta'][1][ SignedAdminInteractionFlow::MESSAGE_META_KEY ] );
		$request        = new SignedAdminInteractionRequest(
			$operation,
			$target,
			ProviderProfileAdminController::TARGET_SELECTOR,
			$return_url,
			$error_region
		);
		$this->response = new CapturedProviderProfileResponse(
			$outcome,
			$request,
			$message
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider profile interaction fixtures.
final class ReplacementAwareBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {

	/** @var list<string> */
	public array $invalidated_profiles     = array();
	public bool $replacement_was_persisted = false;

	/** @param \Closure(): bool $replacement_material_was_persisted */
	public function __construct( private \Closure $replacement_material_was_persisted ) {}

	public function bump_profile_generation( string $provider, string $profile_id ): void {
		$this->replacement_was_persisted = ( $this->replacement_material_was_persisted )();
		$this->invalidated_profiles[]    = $provider . ':' . $profile_id;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused provider profile interaction fixtures.
final class ThrowingBranchCheckEvidenceStore extends RepositoryBranchCheckEvidenceStore {

	public function bump_profile_generation( string $provider, string $profile_id ): void {
		unset( $provider, $profile_id );
		throw new \RuntimeException( 'Fixture evidence invalidation failed.' );
	}
}
