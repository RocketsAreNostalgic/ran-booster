<?php
/**
 * Focused regression tests for admin search URL encoding, ActivityStore flushing,
 * exception logging, branch-switch confirmation lookup profile, and multisite admin URLs.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/Interaction/AdminInteractionWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';

use DomainException;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Dispatcher;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\CredentialValidationResult;
use RAN\RepositoryProvider\CredentialValidator;
use RAN\RepositoryProvider\RepositoryBrowser;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialPolicy;
use RAN\RepositoryProvider\ProviderCredentialPolicySupplier;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Secrets\SecretsFile;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

final class AdminCapsSearchLogsRegressionTest extends TestCase {

	/** @var list<string> */
	private array $temp_directories = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		BoosterLogger::configure_capture( null );
		$_GET    = array();
		$_POST   = array();
		$_SERVER = array_diff_key(
			$_SERVER,
			array(
				'HTTP_HX_REQUEST' => true,
				'REQUEST_URI'     => true,
			)
		);
		unset(
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_status_header'],
			$GLOBALS['ran_booster_dashboard_test_multisite'],
			$GLOBALS['ran_booster_release_management_test_multisite'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_activity_listeners'],
			$GLOBALS['ran_booster_activity_fired'],
			$GLOBALS['ran_booster_interaction_test_actions'],
			$GLOBALS['ran_booster_interaction_test_meta'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_package_mutation_guard_contexts'],
			$GLOBALS['wpdb']
		);
		foreach ( $this->temp_directories as $directory ) {
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				if ( is_string( $file ) && is_file( $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Disposable test fixture cleanup.
					unlink( $file );
				}
			}
			if ( is_dir( $directory ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Disposable test fixture cleanup.
				rmdir( $directory );
			}
		}
		$this->temp_directories = array();
	}

	public function test_provider_list_projection_rawurlencodes_search_query_in_sort_pagination_and_no_js_delete_confirm(): void {
		$search   = 'alpha#1&beta+2';
		$expected = rawurlencode( $search );
		$secrets  = $this->createStub( SecretsFile::class );
		$provider = new ExternalFixtureProvider( 'fixture' );

		$presenter = new ProviderSettingsPresenter(
			new ProviderRegistry( array( $provider ) ),
			$secrets,
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		);

		$credentials = array();
		$webhooks    = array();
		for ( $index = 1; $index <= 25; ++$index ) {
			$credentials[] = array(
				'id'            => 'cred_' . $index,
				'label'         => 'Cred ' . $search . ' ' . $index,
				'kind'          => 'api-key',
				'configuration' => array(),
				'source'        => 'file',
				'configured'    => true,
				'editable'      => true,
				'usage'         => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
			);
			$webhooks[]    = array(
				'id'         => 'wh_' . str_pad( (string) $index, 24, 'a', STR_PAD_LEFT ),
				'label'      => 'Hook ' . $search . ' ' . $index,
				'scope'      => 'repository',
				'target'     => 'owner/repo-' . $index,
				'source'     => 'file',
				'configured' => true,
				'editable'   => true,
				'immutable'  => false,
			);
		}

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$_GET                                     = array(
			'ran_booster_confirm' => 'delete-credential',
			'confirm_id'          => 'cred_1',
		);

		$projection = $presenter->profile_list()->project(
			array(
				'provider'            => array(
					'code'             => 'fixture',
					'label'            => 'Fixture',
					'owner_label'      => 'Owner',
					'credential_kinds' => array(
						array(
							'code'        => 'api-key',
							'label'       => 'Fixture API key',
							'short_label' => 'API key',
							'fields'      => array(),
						),
					),
					'webhook_scopes'   => array(
						array(
							'code'  => 'repository',
							'label' => 'Repository',
						),
					),
					'capabilities'     => array(
						'webhooks'          => true,
						'webhook_lifecycle' => false,
					),
				),
				'provider_view'       => 'credentials',
				'provider_list_state' => array(
					'search'   => $search,
					'kind'     => '',
					'scope'    => '',
					'status'   => '',
					'orderby'  => 'name',
					'order'    => 'asc',
					'per_page' => 20,
					'paged'    => 1,
				),
				'credential_profiles' => $credentials,
				'webhook_profiles'    => $webhooks,
			)
		);

		$confirm = $projection['provider_confirm_action'];
		self::assertIsArray( $confirm );

		$urls = array(
			'credential sort'      => $projection['credential_sort_urls']['name'],
			'webhook sort'         => $projection['webhook_sort_urls']['name'],
			'credential next page' => $projection['credential_pagination']['next_url'],
			'webhook next page'    => $projection['webhook_pagination']['next_url'],
			'credential return'    => $projection['credential_return_url'],
			'confirm form_action'  => $confirm['form_action'],
			'confirm cancel_url'   => $confirm['cancel_url'],
		);

		foreach ( $urls as $label => $url ) {
			self::assertIsString( $url, $label );
			self::assertStringContainsString( 's=' . $expected, $url, $label );
			$parts = wp_parse_url( $url );
			self::assertIsArray( $parts, $label );
			self::assertArrayNotHasKey( 'fragment', $parts, $label . ' must not contain a raw # fragment' );
			$query = $parts['query'] ?? null;
			self::assertIsString( $query, $label );
			parse_str( $query, $parsed );
			self::assertSame( $search, $parsed['s'] ?? null, $label );
		}
	}

	public function test_provider_profile_dispatcher_flushes_held_activity_outside_mutation_catch_and_before_exit(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$GLOBALS['ran_booster_activity_options']  = array(
			ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION,
		);

		$validating_provider = $this->validating_provider( 'fixture' );

		$make_activity_store = static function (): ActivityStore {
			$database               = new ActivityConnection();
			$database->read_results = array(
				array(
					(object) array(
						'correlation'      => str_repeat( 'a', 32 ),
						'operation'        => 'credential.validate',
						'provider'         => 'fixture',
						'subject_type'     => 'provider',
						'subject_identity' => 'fixture',
						'status'           => 'succeeded',
						'stage'            => '',
						'reason'           => 'credential.valid',
						'actor'            => '0',
						'started_at'       => '2026-12-03 10:00:00',
						'completed_at'     => ActivityConnection::WRITTEN,
						'facts'            => '{"expires_at":null,"expiry_state":"not_reported"}',
						'provenance'       => 'core',
					),
				),
			);

			return new ActivityStore( $database, 'test_activity' );
		};

		$make_lock = function (): WordPressUpdaterLock {
			$lock = $this->createStub( WordPressUpdaterLock::class );
			$lock->method( 'acquire' )->willReturn( 'fixture-lock' );
			$lock->method( 'current_token' )->willReturn( 'fixture-lock' );
			$lock->method( 'release' )->willReturn( true );

			return $lock;
		};

		$make_secrets = function ( int &$saved_count ): SecretsFile {
			$profiles = array();
			$secrets  = $this->createStub( SecretsFile::class );
			$secrets->method( 'path' )->willReturn( '/tmp/ran-booster-test-secrets.php' );
			$secrets->method( 'save_credential' )->willReturnCallback(
				static function ( ProviderCode|string $provider, ?string $id, array $metadata ) use ( &$saved_count, &$profiles ): string {
					unset( $provider, $id );
					++$saved_count;
					$profiles['cred_saved_1'] = array(
						'id'            => 'cred_saved_1',
						'label'         => $metadata['label'] ?? '',
						'kind'          => $metadata['kind'] ?? '',
						'configuration' => $metadata['configuration'] ?? array(),
						'source'        => 'file',
						'immutable'     => false,
						'configured'    => true,
						'self_destruct' => (bool) ( $metadata['self_destruct'] ?? false ),
						'destroy_on'    => $metadata['destroy_on'] ?? null,
					);
					return 'cred_saved_1';
				}
			);
			$secrets->method( 'with_temporary_credential' )->willReturnCallback(
				static function ( ProviderCode|string $provider, array $metadata, string $secret, callable $operation ): mixed {
					unset( $provider, $metadata, $secret );

					return $operation( 'tmp_saved_1' );
				}
			);
			$secrets->method( 'credential_material_tag' )->willReturn( 'tag-1' );
			$secrets->method( 'credential_profiles' )->willReturnCallback(
				static function () use ( &$profiles ): array {
					return $profiles;
				}
			);

			return $secrets;
		};

		$providers = new ProviderRegistry( array( $validating_provider ) );

		// 1. Signed interaction save: a throwing ran_booster_activity_recorded listener must NOT enter profile_failure().
		$saved_count          = 0;
		$heard                = array();
		$interaction_redirect = null;
		$failure_called       = false;
		$dashboard_mock       = $this->createMock( Dashboard::class );
		$dashboard_mock->expects( self::never() )->method( 'add_failure_message' );
		$dashboard_mock->expects( self::never() )->method( 'name_refusing_lock_owner' );
		$interaction_facade = new CoreAdminInteractionFacade(
			emit_header: static function (): void {
			},
			emit_status: static function ( int $status ) use ( &$failure_called ): void {
				if ( $status >= 400 ) {
					$failure_called = true;
				}
			},
			redirect: static function ( string $url ) use ( &$interaction_redirect ): void {
				$interaction_redirect = $url;
			},
			terminate: static function (): never {
				throw new RuntimeException( 'interaction-exited' );
			}
		);
		$controller         = $this->profile_controller_for_activity_flush(
			$interaction_facade,
			$make_secrets( $saved_count ),
			$providers,
			$dashboard_mock,
			$make_lock(),
			$make_activity_store()
		);
		$dispatcher         = new Dispatcher(
			$dashboard_mock,
			$providers,
			$this->createStub( SecretsFile::class ),
			new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
			new PackageAdminController(),
			$make_lock(),
			provider_profile_interaction: $controller
		);

		$_SERVER['REQUEST_METHOD']                 = 'POST';
		$_POST                                     = array(
			'_wpnonce'    => wp_create_nonce( ProviderProfileAdminController::nonce_action( 'save-access-profile', 'fixture' ) ),
			'ran_booster' => array(
				'action'        => 'save-access-profile',
				'provider'      => 'fixture',
				'label'         => 'Primary token',
				'kind'          => 'api-key',
				'configuration' => array( 'tenant' => 'acme' ),
				'secret'        => 'token-value-123456',
			),
		);
		$GLOBALS['ran_booster_activity_listeners'] = array(
			'ran_booster_activity_recorded' => static function ( array $record ) use ( &$heard, &$saved_count ): void {
				self::assertSame( 1, $saved_count, 'Credential save must already be committed before listeners run.' );
				$heard[] = $record['reason'];
				throw new DomainException( 'Listener failure after committed save.' );
			},
		);

		try {
			$dispatcher->dispatch_post_requests();
			self::fail( 'The throwing Activity listener exception must propagate rather than entering profile_failure().' );
		} catch ( DomainException $exception ) {
			self::assertSame( 'Listener failure after committed save.', $exception->getMessage() );
		}
		self::assertSame( 1, $saved_count );
		self::assertSame( array( 'credential.valid' ), $heard );
		self::assertFalse( $failure_called );
		self::assertNull( $interaction_redirect );

		// 2. Signed interaction save: normal Activity listener runs BEFORE respond_to_provider_profile_success() exits.
		$saved_count   = 0;
		$heard         = array();
		$mutation_seen = array();
		$facade_ok     = new CoreAdminInteractionFacade(
			emit_header: static function (): void {
			},
			emit_status: static function (): void {
			},
			redirect: static function () use ( &$heard, &$mutation_seen ): void {
				$mutation_seen = $heard;
			},
			terminate: static function (): never {
				throw new RuntimeException( 'interaction-exited' );
			}
		);
		$controller_ok = $this->profile_controller_for_activity_flush(
			$facade_ok,
			$make_secrets( $saved_count ),
			$providers,
			$this->createStub( Dashboard::class ),
			$make_lock(),
			$make_activity_store()
		);
		$dispatcher_ok = new Dispatcher(
			$this->createStub( Dashboard::class ),
			$providers,
			$this->createStub( SecretsFile::class ),
			new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
			new PackageAdminController(),
			$make_lock(),
			provider_profile_interaction: $controller_ok
		);

		$GLOBALS['ran_booster_activity_listeners'] = array(
			'ran_booster_activity_recorded' => static function ( array $record ) use ( &$heard ): void {
				$heard[] = $record['reason'];
			},
		);
		try {
			$dispatcher_ok->dispatch_post_requests();
			self::fail( 'respond_to_provider_profile_success() was expected to exit.' );
		} catch ( RuntimeException $exited ) {
			self::assertSame( 'interaction-exited', $exited->getMessage() );
		}
		self::assertSame( array( 'credential.valid' ), $mutation_seen );

		// 3. Install-return save: Activity listener runs BEFORE complete_install_return() terminates.
		$saved_count                         = 0;
		$heard                               = array();
		$_SERVER['HTTP_HX_REQUEST']          = 'true';
		$_POST['ran_booster']['return_page'] = 'ran-booster-plugins-create';
		$controller_return                   = $this->profile_controller_for_activity_flush(
			null,
			$make_secrets( $saved_count ),
			$providers,
			$this->createStub( Dashboard::class ),
			$make_lock(),
			$make_activity_store()
		);
		$dispatcher_return                   = new Dispatcher(
			$this->createStub( Dashboard::class ),
			$providers,
			$this->createStub( SecretsFile::class ),
			new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
			new PackageAdminController(),
			$make_lock(),
			provider_profile_interaction: $controller_return
		);
		$install_return_seen                 = array();
		try {
			$dispatcher_return->dispatch_post_requests();
			self::fail( 'complete_install_return() was expected to terminate.' );
		} catch ( RuntimeException $terminated ) {
			self::assertSame( 'terminated', $terminated->getMessage() );
			$install_return_seen = $heard;
		}
		self::assertSame( array( 'credential.valid' ), $install_return_seen );
	}

	public function test_webhook_secret_metadata_and_manual_save_controls_are_gated_on_credential_authority(): void {
		$owner_secret_id = 'wh_' . str_repeat( 'a', 24 );
		$repo_secret_id  = 'wh_' . str_repeat( 'b', 24 );
		$views_root      = dirname( __DIR__, 2 ) . '/views';

		// 1. Direct manual-setup view strips saved profile IDs, labels, scopes, targets, and Save form when CredentialAuthority::held() is false.
		$manual_setup = array(
			'provider_code'         => 'gh',
			'provider_label'        => 'GitHub',
			'repository'            => 'owner/repo',
			'webhooks_url'          => 'https://github.com/owner/repo/settings/hooks',
			'payload_url'           => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
			'event'                 => 'Push events',
			'profiles'              => array(
				array(
					'id'            => $repo_secret_id,
					'label'         => 'Repo manual hook',
					'scope'         => 'repository',
					'scope_label'   => 'Repository',
					'is_repository' => true,
				),
				array(
					'id'            => $owner_secret_id,
					'label'         => 'Shared org hook',
					'scope'         => 'owner',
					'scope_label'   => 'Owner',
					'is_repository' => false,
				),
			),
			'selected_profile_id'   => $repo_secret_id,
			'repository_profile'    => array(
				'id'     => $repo_secret_id,
				'label'  => 'Repo manual hook',
				'target' => 'owner/repo',
			),
			'can_save_secret'       => true,
			'save_disabled_reason'  => '',
			'storage_setup_on_save' => false,
			'interaction_values'    => '{}',
			'field_prefix'          => 'ran-booster-manual-webhook',
		);

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		ob_start();
		require $views_root . '/provider/manual-setup.php';
		$manual_unauthorized = (string) ob_get_clean();

		self::assertStringContainsString( 'https://example.com/wp-json/ran-booster/v1/webhooks/gh', $manual_unauthorized );
		self::assertStringContainsString( 'application/json', $manual_unauthorized );
		self::assertStringContainsString( 'Push events', $manual_unauthorized );
		self::assertStringContainsString( 'You do not have sufficient permissions to manage Booster credentials.', $manual_unauthorized );
		self::assertStringNotContainsString( $repo_secret_id, $manual_unauthorized );
		self::assertStringNotContainsString( $owner_secret_id, $manual_unauthorized );
		self::assertStringNotContainsString( 'Repo manual hook', $manual_unauthorized );
		self::assertStringNotContainsString( 'Shared org hook', $manual_unauthorized );
		self::assertStringNotContainsString( 'Save webhook secret', $manual_unauthorized );
		self::assertStringNotContainsString( 'save-webhook-profile', $manual_unauthorized );
		self::assertStringNotContainsString( 'data-ran-booster-manual-secret-form', $manual_unauthorized );
		self::assertStringNotContainsString( 'data-ran-booster-manual-secret-select', $manual_unauthorized );

		// 2. Full views/provider.php repository detail & signing-secrets views gate secret metadata/controls while keeping aggregate coverage and readiness.
		$webhook_profiles = array(
			array(
				'id'           => $repo_secret_id,
				'label'        => 'Repo manual hook',
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => '101',
				'origin'       => 'manual',
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
				'editable'     => true,
				'retired'      => false,
				'usage'        => array(
					'available' => true,
					'total'     => 1,
					'packages'  => array(),
				),
			),
			array(
				'id'           => $owner_secret_id,
				'label'        => 'Shared org hook',
				'scope'        => 'owner',
				'target'       => 'owner',
				'authority_id' => '',
				'origin'       => 'manual',
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
				'editable'     => true,
				'retired'      => false,
				'usage'        => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
			),
		);

		$credential_profiles = array(
			array(
				'id'            => 'cred_saved_1',
				'label'         => 'Deploy PAT',
				'kind'          => 'api-key',
				'configuration' => array(),
				'source'        => 'file',
				'immutable'     => false,
				'configured'    => true,
				'editable'      => true,
				'usage'         => array(
					'available' => true,
					'total'     => 0,
					'packages'  => array(),
				),
			),
		);

		$render_provider_view = function ( string $provider_view, string $requested_repository_id = '', bool $file_mods_disabled = false ) use ( $views_root, $webhook_profiles, $credential_profiles, $repo_secret_id ): string {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = ! $file_mods_disabled;

			$provider  = array(
				'code'             => 'fixture',
				'label'            => 'Fixture',
				'owner_label'      => 'Owner',
				'trust_notice'     => null,
				'credential_kinds' => 'credentials' === $provider_view
					? array(
						array(
							'code'               => 'api-key',
							'label'              => 'Fixture API key',
							'short_label'        => 'API key',
							'secret_label'       => 'API key',
							'secret_placeholder' => 'Paste API key',
							'fields'             => array(),
						),
					)
					: array(),
				'webhook_scopes'   => array(
					array(
						'code'               => 'repository',
						'label'              => 'Repository',
						'requires_target'    => true,
						'target_label'       => 'Repository',
						'target_placeholder' => 'owner/repo',
						'description'        => '',
					),
					array(
						'code'               => 'owner',
						'label'              => 'Owner',
						'requires_target'    => true,
						'target_label'       => 'Owner',
						'target_placeholder' => 'owner',
						'description'        => '',
					),
				),
				'webhook_setup'    => array(
					'event'                      => 'Push events',
					'documentation_url'          => 'https://example.test/docs/webhooks',
					'delivery_documentation_url' => 'https://example.test/docs/webhooks',
				),
				'capabilities'     => array(
					'credentials'       => 'credentials' === $provider_view,
					'webhooks'          => true,
					'webhook_lifecycle' => false,
				),
			);
			$presenter = new ProviderSettingsPresenter(
				new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ) ) ),
				$this->createStub( SecretsFile::class ),
				new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				new InMemoryPublicRepositoryLookupProfileStore(),
				new InMemoryCredentialExpiryObservationStore()
			);
			$projected = $presenter->profile_list()->project(
				array(
					'provider'            => $provider,
					'provider_view'       => $provider_view,
					'provider_list_state' => array(
						'search'   => '',
						'kind'     => '',
						'scope'    => '',
						'status'   => '',
						'orderby'  => 'name',
						'order'    => 'asc',
						'per_page' => 20,
						'paged'    => 1,
					),
					'credential_profiles' => 'credentials' === $provider_view ? $credential_profiles : array(),
					'webhook_profiles'    => $webhook_profiles,
				)
			);

			$activity_url                        = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity';
			$provider_task                       = 'repositories';
			$provider_return_url                 = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=101';
			$repository_list_url                 = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories';
			$repository_row_count_label          = '1 repository';
			$repository_webhook_description      = 'Managed repositories.';
			$empty_repository_description        = 'No repositories.';
			$install_plugin_url                  = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create';
			$install_theme_url                   = 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create';
			$webhook_endpoint                    = 'https://example.com/wp-json/ran-booster/v1/webhooks/fixture';
			$webhook_operations_url              = 'https://example.test/docs/ops';
			$repository_inventory_available      = true;
			$repository_integration_available    = true;
			$webhook_assistance_provider_capable = true;
			$webhook_assistance_site_ready       = true;
			$webhook_site_reasons                = array();
			$webhook_assistance_readiness        = array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
					'callback_url' => $webhook_endpoint,
				),
				'repositories' => array(
					array(
						'repository_id'           => '101',
						'repository'              => 'owner/repo',
						'local_secret_coverage'   => 'repository',
						'last_verified_at'        => '2026-09-05T12:00:05Z',
						'last_verified_secret_id' => $repo_secret_id,
						'created_secret_id'       => null,
					),
				),
			);
			$task_urls                           = array(
				'repositories'   => $repository_list_url,
				'push-to-deploy' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=push-to-deploy',
			);
			$task_request_urls                   = $task_urls;
			$selected_repository_row             = '' === $requested_repository_id ? null : array(
				'repository'            => 'owner/repo',
				'repository_id'         => '101',
				'repository_url'        => 'https://example.test/owner/repo',
				'source_key'            => 'branch',
				'has_branch_consumer'   => true,
				'local_secret_coverage' => 'repository',
				'package_summaries'     => array(
					array(
						'type'              => 'plugin',
						'identifier'        => 'owner/one.php',
						'display_name'      => 'Owner One',
						'source'            => 'branch',
						'branch'            => 'main',
						'deployment_policy' => 'automatic',
						'wordpress_state'   => array(
							'active' => true,
							'label'  => 'Active',
							'intent' => 'stable',
						),
					),
				),
				'details'               => array(
					array(
						'key'      => 'core:webhook-last-verified',
						'datetime' => '2026-09-05T12:00:05Z',
					),
				),
				'actions'               => array(),
			);
			$repository_table_rows               = null === $selected_repository_row ? array() : array( $selected_repository_row );
			$webhook_management                  = null;
			$status_summary_renderer             = new AdminStatusSummaryRenderer();
			$repository_detail_renderer          = new RepositoryDetailRenderer();
			$repository_table_renderer           = new RepositoryTableRenderer();
			$provider_management_table_renderer  = new ProviderManagementTableRenderer();

			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Populates fixed caller-bound view variables mirroring Dashboard::render().
			extract( $projected, EXTR_SKIP );
			ob_start();
			require $views_root . '/provider.php';

			return (string) ob_get_clean();
		};

		// 2a. Repository detail without CredentialAuthority: no secret label/scope/target/ID or Save/Edit controls, aggregate coverage & Set up badge preserved.
		$detail_unauthorized = $render_provider_view( 'overview', '101' );
		self::assertStringNotContainsString( 'Repo manual hook', $detail_unauthorized );
		self::assertStringNotContainsString( 'Shared org hook', $detail_unauthorized );
		self::assertStringNotContainsString( $repo_secret_id, $detail_unauthorized );
		self::assertStringNotContainsString( $owner_secret_id, $detail_unauthorized );
		self::assertStringNotContainsString( 'Edit secret', $detail_unauthorized );
		self::assertStringNotContainsString( 'Save webhook secret', $detail_unauthorized );
		self::assertStringNotContainsString( 'save-webhook-profile', $detail_unauthorized );
		self::assertStringNotContainsString( 'data-ran-booster-repository-webhook-secret', $detail_unauthorized );
		self::assertStringContainsString( 'Repository secret', $detail_unauthorized );
		self::assertStringContainsString( '>Active</span>', $detail_unauthorized );
		self::assertStringContainsString( 'Signed delivery received', $detail_unauthorized );
		self::assertStringContainsString( 'https://example.com/wp-json/ran-booster/v1/webhooks/fixture', $detail_unauthorized );

		// 2b. Signing-secrets view without CredentialAuthority (both file_mods_disabled=false and true):
		// zero saved secret labels/scopes/targets/IDs or Add/Edit/Delete controls (enabled or disabled), while aggregate readiness remains visible.
		foreach ( array( false, true ) as $file_mods_disabled ) {
			$mode                 = $file_mods_disabled ? 'file_mods_disabled=true' : 'file_mods_disabled=false';
			$secrets_unauthorized = $render_provider_view( 'signing-secrets', '', $file_mods_disabled );
			self::assertStringContainsString( 'data-ran-booster-webhook-secrets-restricted', $secrets_unauthorized, $mode );
			self::assertStringContainsString( 'You do not have sufficient permissions to manage Booster credentials.', $secrets_unauthorized, $mode );
			self::assertStringContainsString( 'Ready locally', $secrets_unauthorized, $mode );
			self::assertStringContainsString( '2 local secrets can verify signed deliveries.', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'Repo manual hook', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'Shared org hook', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( $repo_secret_id, $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( $owner_secret_id, $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'owner/repo', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'Repository ·', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'Owner ·', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'ran-booster-usage-list__locator', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'ran-booster-secret-scope-filter', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'ran-booster-secret-search', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'Add webhook secret', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'value="save-webhook-profile"', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'value="delete-webhook-profile"', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( '>Edit</a>', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( '>Edit</button>', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( '>Delete</button>', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'id="ran-booster-webhook-editor"', $secrets_unauthorized, $mode );
			self::assertStringNotContainsString( 'ran-booster-provider-file-mods-notice', $secrets_unauthorized, $mode );

			// Repository credentials view without CredentialAuthority also omits Add/Edit/Delete buttons (enabled or disabled).
			$credentials_unauthorized = $render_provider_view( 'credentials', '', $file_mods_disabled );
			self::assertStringNotContainsString( 'Add credential', $credentials_unauthorized, $mode );
			self::assertStringNotContainsString( '>Edit</a>', $credentials_unauthorized, $mode );
			self::assertStringNotContainsString( '>Edit</button>', $credentials_unauthorized, $mode );
			self::assertStringNotContainsString( '>Delete</a>', $credentials_unauthorized, $mode );
			self::assertStringNotContainsString( '>Delete</button>', $credentials_unauthorized, $mode );
			self::assertStringNotContainsString( 'id="ran-booster-credential-editor"', $credentials_unauthorized, $mode );
			self::assertStringNotContainsString( 'id="ran-booster-delete-access-modal"', $credentials_unauthorized, $mode );
			self::assertStringNotContainsString( 'ran-booster-provider-file-mods-notice', $credentials_unauthorized, $mode );
		}

		// 2c. With CredentialAuthority::held() === true, secret metadata and save controls render normally (and file_mods_disabled disables Edit/Delete).
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$detail_authorized                        = $render_provider_view( 'overview', '101' );
		self::assertStringContainsString( 'Repo manual hook (Repository)', $detail_authorized );
		self::assertStringContainsString( 'Save webhook secret', $detail_authorized );
		self::assertStringContainsString( 'saved:' . $repo_secret_id, $detail_authorized );

		$secrets_authorized = $render_provider_view( 'signing-secrets' );
		self::assertStringContainsString( 'Add webhook secret', $secrets_authorized );
		self::assertStringContainsString( 'Repo manual hook', $secrets_authorized );
		self::assertStringContainsString( 'Shared org hook', $secrets_authorized );
		self::assertStringContainsString( 'id="ran-booster-webhook-editor"', $secrets_authorized );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-secrets-restricted', $secrets_authorized );

		$secrets_authorized_read_only = $render_provider_view( 'signing-secrets', '', true );
		self::assertStringContainsString( 'ran-booster-provider-file-mods-notice', $secrets_authorized_read_only );
		self::assertStringContainsString( '>Edit</button>', $secrets_authorized_read_only );
		self::assertStringContainsString( '>Delete</button>', $secrets_authorized_read_only );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-secrets-restricted', $secrets_authorized_read_only );
	}

	public function test_webhook_rotation_notice_is_gated_on_credential_authority(): void {
		$repo_secret_id = 'wh_' . str_repeat( 'b', 24 );
		$views_root     = dirname( __DIR__, 2 ) . '/views';

		$make_pending_rotation_facade = static function ( string $secret_id ): CoreAdminInteractionFacade {
			$GLOBALS['ran_booster_interaction_test_actions'] = array();
			$GLOBALS['ran_booster_interaction_test_meta']    = array();
			$_GET       = array( 'view' => 'signing-secrets' );
			$redirected = '';
			$facade     = new CoreAdminInteractionFacade(
				emit_header: static function (): void {
				},
				emit_status: static function (): void {
				},
				redirect: static function ( string $url ) use ( &$redirected ): void {
					$redirected = $url;
				},
				terminate: static function (): never {
					throw new RuntimeException( 'rotation-redirected' );
				}
			);
			$request    = $facade->provider_profile_request(
				'save-webhook-profile',
				'fixture',
				ProviderProfileAdminController::rotation_args( 'fixture', $secret_id )
			);
			try {
				$facade->respond_to_provider_profile_success( $request, 'Webhook secret saved.' );
			} catch ( RuntimeException $exception ) {
				self::assertSame( 'rotation-redirected', $exception->getMessage() );
			}
			self::assertNotSame( '', $redirected );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused signed rotation redirect fixture.
			parse_str( (string) parse_url( $redirected, PHP_URL_QUERY ), $query );
			$_GET = $query;
			$facade->prepare_pending_feedback();
			self::assertSame( $secret_id, $facade->verified_rotated_webhook( 'fixture' ) );

			return $facade;
		};

		$webhook_profiles = array(
			array(
				'id'           => $repo_secret_id,
				'label'        => 'Repo manual hook',
				'scope'        => 'repository',
				'target'       => 'owner/repo',
				'authority_id' => '101',
				'origin'       => 'manual',
				'source'       => 'file',
				'immutable'    => false,
				'configured'   => true,
				'editable'     => true,
				'retired'      => false,
				'usage'        => array(
					'available' => true,
					'total'     => 1,
					'packages'  => array(),
				),
			),
		);

		$render_with_rotation = function ( bool $file_mods_disabled, string $provider_view = 'signing-secrets', ?array $direct_notice = null ) use ( $views_root, $webhook_profiles, $repo_secret_id, $make_pending_rotation_facade ): array {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = ! $file_mods_disabled;

			$webhook_endpoint             = 'https://example.com/wp-json/ran-booster/v1/webhooks/fixture';
			$webhook_assistance_readiness = array(
				'site'         => array(
					'status'       => 'ready',
					'reason_codes' => array(),
					'callback_url' => $webhook_endpoint,
				),
				'repositories' => array(
					array(
						'repository_id'           => '101',
						'repository'              => 'owner/repo',
						'local_secret_coverage'   => 'repository',
						'last_verified_at'        => '2026-09-05T12:00:05Z',
						'last_verified_secret_id' => $repo_secret_id,
						'created_secret_id'       => null,
					),
				),
			);
			$repository_table_rows        = array(
				array(
					'repository'    => 'owner/repo',
					'repository_id' => '101',
					'detail_url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=101',
					'historical'    => false,
				),
			);
			$provider                     = array(
				'code'             => 'fixture',
				'label'            => 'Fixture',
				'owner_label'      => 'Owner',
				'trust_notice'     => null,
				'credential_kinds' => array(),
				'webhook_scopes'   => array(
					array(
						'code'               => 'repository',
						'label'              => 'Repository',
						'requires_target'    => true,
						'target_label'       => 'Repository',
						'target_placeholder' => 'owner/repo',
						'description'        => '',
					),
				),
				'webhook_setup'    => array(
					'event'                      => 'Push events',
					'documentation_url'          => 'https://example.test/docs/webhooks',
					'delivery_documentation_url' => 'https://example.test/docs/webhooks',
				),
				'capabilities'     => array(
					'credentials'       => false,
					'webhooks'          => true,
					'webhook_lifecycle' => false,
				),
			);
			$interaction                  = $make_pending_rotation_facade( $repo_secret_id );
			$presenter                    = new ProviderSettingsPresenter(
				new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ) ) ),
				$this->createStub( SecretsFile::class ),
				new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
				new InMemoryPublicRepositoryLookupProfileStore(),
				new InMemoryCredentialExpiryObservationStore(),
				interaction: $interaction
			);
			$projected                    = $presenter->profile_list()->project(
				array(
					'provider'                     => $provider,
					'provider_view'                => $provider_view,
					'provider_list_state'          => array(
						'search'   => '',
						'kind'     => '',
						'scope'    => '',
						'status'   => '',
						'orderby'  => 'name',
						'order'    => 'asc',
						'per_page' => 20,
						'paged'    => 1,
					),
					'credential_profiles'          => array(),
					'webhook_profiles'             => $webhook_profiles,
					'webhook_assistance_readiness' => $webhook_assistance_readiness,
					'repository_table_rows'        => $repository_table_rows,
				)
			);
			if ( null !== $direct_notice ) {
				$projected['webhook_rotation_notice'] = $direct_notice;
			}

			$activity_url                        = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity';
			$provider_task                       = 'repositories';
			$provider_return_url                 = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&view=signing-secrets';
			$repository_list_url                 = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories';
			$repository_row_count_label          = '1 repository';
			$repository_webhook_description      = 'Managed repositories.';
			$empty_repository_description        = 'No repositories.';
			$install_plugin_url                  = 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create';
			$install_theme_url                   = 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create';
			$webhook_operations_url              = 'https://example.test/docs/ops';
			$repository_inventory_available      = true;
			$repository_integration_available    = true;
			$webhook_assistance_provider_capable = true;
			$webhook_assistance_site_ready       = true;
			$webhook_site_reasons                = array();
			$task_urls                           = array(
				'repositories'   => $repository_list_url,
				'push-to-deploy' => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=push-to-deploy',
			);
			$task_request_urls                   = $task_urls;
			$requested_repository_id             = '';
			$selected_repository_row             = null;
			$webhook_management                  = null;
			$status_summary_renderer             = new AdminStatusSummaryRenderer();
			$repository_detail_renderer          = new RepositoryDetailRenderer();
			$repository_table_renderer           = new RepositoryTableRenderer();
			$provider_management_table_renderer  = new ProviderManagementTableRenderer();

			// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Populates fixed caller-bound view variables mirroring Dashboard::render().
			extract( $projected, EXTR_SKIP );
			ob_start();
			require $views_root . '/provider.php';

			return array(
				'projection' => $projected,
				'html'       => (string) ob_get_clean(),
			);
		};

		// 1. Without CredentialAuthority::held() (manage_options only), pending rotation result is suppressed under both file_mods_disabled=false and true.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => false,
		);
		foreach ( array( false, true ) as $file_mods_disabled ) {
			$mode   = $file_mods_disabled ? 'file_mods_disabled=true' : 'file_mods_disabled=false';
			$result = $render_with_rotation( $file_mods_disabled, 'signing-secrets' );
			self::assertNull( $result['projection']['webhook_rotation_notice'], $mode );
			self::assertStringNotContainsString( 'data-ran-booster-webhook-rotation-notice', $result['html'], $mode );
			self::assertStringNotContainsString( 'Repo manual hook', $result['html'], $mode );
			self::assertStringNotContainsString( 'owner/repo', $result['html'], $mode );
			self::assertStringNotContainsString( $repo_secret_id, $result['html'], $mode );
			self::assertStringContainsString( 'data-ran-booster-webhook-secrets-restricted', $result['html'], $mode );

			// Defense-in-depth: even if a caller binds $webhook_rotation_notice directly, views/provider.php refuses to render it without CredentialAuthority::held().
			$direct_result = $render_with_rotation(
				$file_mods_disabled,
				'signing-secrets',
				array(
					'sections' => array(
						array(
							'message'      => 'Update the webhook secret on Fixture for this repository.',
							'repositories' => array(
								array(
									'repository' => 'owner/repo',
									'url'        => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=fixture&panel=repositories&repository=101#ran-booster-repository-webhook-heading',
								),
							),
						),
					),
				)
			);
			self::assertStringNotContainsString( 'data-ran-booster-webhook-rotation-notice', $direct_result['html'], $mode . ' direct binding' );
			self::assertStringNotContainsString( 'owner/repo', $direct_result['html'], $mode . ' direct binding' );

			// Overview view projection also suppresses webhook_rotation_notice without CredentialAuthority::held().
			$overview_result = $render_with_rotation( $file_mods_disabled, 'overview' );
			self::assertNull( $overview_result['projection']['webhook_rotation_notice'], $mode . ' overview' );
			self::assertStringNotContainsString( 'data-ran-booster-webhook-rotation-notice', $overview_result['html'], $mode . ' overview' );
		}

		// 2. Baseline: with CredentialAuthority::held() === true, the same pending rotation result renders the rotation notice and target repository.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
		);
		$authorized                               = $render_with_rotation( false, 'signing-secrets' );
		self::assertIsArray( $authorized['projection']['webhook_rotation_notice'] );
		self::assertStringContainsString( 'data-ran-booster-webhook-rotation-notice', $authorized['html'] );
		self::assertStringContainsString( 'owner/repo', $authorized['html'] );
	}

	public function test_silent_catches_in_controllers_dashboard_and_presenter_emit_secret_free_exception_logs(): void {
		$capture = $this->start_log_capture();

		// 1. PackageAdminController: branch tool outer catch, preflight subdirectory catch, confirmation subdirectory catch, and updater lock catch.
		$stored_plugin = $this->branch_plugin_with_subdir( 'packages/plugin' );
		$failing_path  = new class() implements RepositoryProvider, RepositoryPathInspector, RepositoryBrowser {
			use SuppliesProviderDiagnostics;

			/** @var list<RepositoryReference> */
			public array $inspected_references = array();
			public bool $throw_on_resolve      = false;
			public bool $throw_on_archive      = false;
			public bool $throw_on_path         = true;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}

			public function get_public_repository_browse_metadata(): PublicRepositoryBrowseMetadata {
				return new PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( RepositoryBrowseRequest $request ): RepositoryBrowseResult {
				unset( $request );
				return new RepositoryBrowseResult( array() );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				if ( $this->throw_on_resolve ) {
					throw new RuntimeException( 'boom with secret ghp_1234567890abcdef1234567890abcdef1234' );
				}
				return new RepositoryDescriptor(
					ProviderCode::parse( 'gh' ),
					$request->locator,
					'example',
					'repo-101',
					false,
					'main',
					$request->credential_id
				);
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				if ( $this->throw_on_archive ) {
					throw new RuntimeException( 'archive failure ghp_1234567890abcdef1234567890abcdef1234' );
				}
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive(
					'https://example.test/archive.zip',
					str_repeat( 'a', 40 )
				);
			}

			public function repository_path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
				unset( $ref, $path );
				$this->inspected_references[] = $repository;
				if ( $this->throw_on_path ) {
					throw new RuntimeException( 'path inspection boom' );
				}
				return true;
			}
		};

		$providers              = new ProviderRegistry( array( $failing_path ) );
		$lookup_store           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup_store->profiles = array( 'gh' => 'default_lookup_profile' );
		$plugins                = $this->single_plugin_repository( $stored_plugin );
		$pkg_controller         = new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $providers ),
			plugins: $plugins,
			providers: $providers,
			public_lookup_profiles: $lookup_store
		);

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
			'update_plugins'   => true,
		);

		// 1a. switch_preflight subdirectory catch logs & continues as subdirectory_unverified.
		$preflight = $pkg_controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '4',
				'branch'                   => 'develop',
				'subdirectory'             => 'packages/plugin',
			)
		);
		self::assertTrue( $preflight['success'], (string) wp_json_encode( $preflight ) );
		self::assertTrue( $preflight['data']['subdirectory_unverified'] );

		// 1b. verify_branch_switch_confirmation passes default public lookup profile AND logs subdirectory exception.
		$failing_path->inspected_references = array();
		$dashboard                          = $this->createStub( Dashboard::class );
		$pkg_controller->manage(
			$dashboard,
			'edit-plugin',
			array(
				'file'                     => 'example/example.php',
				'provider'                 => 'gh',
				'repository'               => 'owner/repo',
				'branch'                   => 'develop',
				'subdirectory'             => 'packages/plugin',
				'deployment_policy'        => DeploymentPolicy::MANUAL->value,
				'expected_source_revision' => '4',
			),
			true
		);
		self::assertSame(
			array( 'default_lookup_profile' ),
			array_map(
				static fn ( RepositoryReference $reference ): ?string => $reference->credential_id,
				$failing_path->inspected_references
			)
		);

		// 1c. branch_switch_blocker updater lock catch logs.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double simulates a failing WordPress database handle for updater lock checks.
		$GLOBALS['wpdb'] = new class() {
			public string $options = 'wp_options';

			public function prepare( string $query, mixed ...$args ): string {
				unset( $query, $args );
				throw new RuntimeException( 'lock query failed' );
			}

			public function get_var( string $query ): mixed {
				unset( $query );
				throw new RuntimeException( 'lock query failed' );
			}
		};
		$blocked         = $pkg_controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '4',
				'branch'                   => 'develop',
			)
		);
		self::assertFalse( $blocked['success'] );
		self::assertSame( 'branch_switch_unavailable', $blocked['data']['reason'] );
		unset( $GLOBALS['wpdb'] );

		// 1d. branch tool outer catch logs.
		$failing_path->throw_on_resolve = true;
		$lookup_failed                  = $pkg_controller->dispatch_branch_operation(
			'lookup',
			array(
				'context'      => 'create',
				'package_type' => 'plugin',
				'provider'     => 'gh',
				'repository'   => 'owner/repo',
				'branch'       => 'develop',
			)
		);
		self::assertFalse( $lookup_failed['success'] );

		// 2. ProviderProfileAdminController::respond_to_htmx_credential_validation expiry badge catch logs.
		$failing_secrets = $this->createStub( SecretsFile::class );
		$failing_secrets->method( 'credential_profiles' )->willThrowException( new RuntimeException( 'secrets read failed' ) );
		$validating_provider       = $this->validating_provider( 'gh' );
		$profile_controller        = $this->profile_controller_for_activity_flush(
			null,
			$failing_secrets,
			new ProviderRegistry( array( $validating_provider ) )
		);
		$previous_method           = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['_wpnonce']         = 'valid';
		ob_start();
		try {
			$profile_controller->manage_credential_validation(
				array(
					'provider' => 'gh',
					'id'       => 'cred_1',
				),
				true
			);
		} catch ( RuntimeException $terminated ) {
			self::assertSame( 'terminated', $terminated->getMessage() );
		} finally {
			ob_end_clean();
			if ( null === $previous_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $previous_method;
			}
		}

		// 3. Dashboard: general_settings_data view_snapshot catch & storage_status catch log.
		$throwing_storage   = new class() extends SecretsStorageProvisioner {
			public function __construct() {
			}

			public function status(): SecretsStorageProvisioningResult {
				throw new RuntimeException( 'storage probe failed' );
			}
		};
		$dashboard_instance = new Dashboard(
			$this->createStub( Database::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			$this->minimal_provider_settings_presenter(),
			$this->minimal_troubleshooting_service(),
			secrets_storage: $throwing_storage,
			general_preferences: new GeneralPreferenceStore()
		);
		self::assertSame( 'unsupported', $dashboard_instance->storage_summary()['status'] ?? null );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double simulates a failing WordPress database handle for General Settings reads.
		$GLOBALS['wpdb'] = new class() {
			public string $options  = 'wp_options';
			public string $sitemeta = 'wp_sitemeta';

			public function prepare( string $query, mixed ...$args ): string {
				unset( $query, $args );
				throw new RuntimeException( 'prefs db read failed' );
			}

			public function get_row( string $query, string $output = 'OBJECT' ): mixed {
				unset( $query, $output );
				throw new RuntimeException( 'prefs db read failed' );
			}

			public function get_var( string $query ): mixed {
				unset( $query );
				throw new RuntimeException( 'prefs db read failed' );
			}
		};
		$dashboard_instance->render_general_settings_region( false, 'numeric' );
		unset( $GLOBALS['wpdb'] );

		// 4. PackageRepositoryBranchCheckService: check catches log.
		$failing_path->throw_on_resolve = false;
		$failing_path->throw_on_archive = true;
		$throwing_evidence              = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$throwing_evidence->method( 'profile_fingerprint_for' )->willReturn( 'fp' );
		$throwing_evidence->method( 'begin_check' )->willReturn( $this->createStub( \RAN\Activity\ActivityProgress::class ) );
		$throwing_evidence->method( 'record' )->willThrowException( new RuntimeException( 'evidence write failed' ) );

		$branch_lock = $this->createStub( WordPressUpdaterLock::class );
		$branch_lock->method( 'acquire' )->willReturn( 'fixture-lock' );
		$branch_lock->method( 'current_token' )->willReturn( 'fixture-lock' );
		$branch_lock->method( 'release' )->willReturn( true );

		$presenter = new ProviderSettingsPresenter(
			$providers,
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			$lookup_store,
			new InMemoryCredentialExpiryObservationStore(),
			branch_check_evidence: $throwing_evidence,
			branch_check_lock: $branch_lock
		);

		$presenter->branch_checks()->check( 'plugin', $stored_plugin );

		$lines = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
		self::assertStringContainsString( 'branch switch preflight subdirectory check failed', $lines );
		self::assertStringContainsString( 'branch switch confirmation subdirectory check failed', $lines );
		self::assertStringContainsString( 'branch switch updater lock check failed', $lines );
		self::assertStringContainsString( 'branch tool provider request failed', $lines );
		self::assertStringContainsString( 'credential expiry badge projection failed after validation', $lines );
		self::assertStringContainsString( 'Secrets storage status unavailable.', $lines );
		self::assertStringContainsString( 'General Settings snapshot unavailable.', $lines );
		self::assertStringContainsString( 'repository branch check failed', $lines );
		self::assertStringContainsString( 'repository branch check evidence recording failed', $lines );
		self::assertStringNotContainsString( 'ghp_1234567890abcdef1234567890abcdef1234', $lines );
	}

	public function test_multisite_routes_dashboard_release_management_and_views_through_network_admin_url(): void {
		$GLOBALS['ran_booster_dashboard_test_multisite']          = true;
		$GLOBALS['ran_booster_release_management_test_multisite'] = true;
		$GLOBALS['ran_booster_test_capabilities']                 = array(
			'manage_options' => true,
			'update_plugins' => true,
		);

		// 1. Dashboard storage summary and installation projection URLs.
		$provisioner = new class() extends SecretsStorageProvisioner {
			public function __construct() {
			}

			public function status(): SecretsStorageProvisioningResult {
				return SecretsStorageProvisioningResult::setup_available( 'Setup available.' );
			}
		};
		$dashboard   = new Dashboard(
			$this->createStub( Database::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			$this->minimal_provider_settings_presenter(),
			$this->minimal_troubleshooting_service(),
			secrets_storage: $provisioner
		);
		$summary     = $dashboard->storage_summary();
		self::assertIsArray( $summary );
		self::assertStringStartsWith( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', $summary['url'] );
		$projection = $dashboard->storage_installation_projection();
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', $projection['url'] ?? null );

		// 2. ReleaseManagementControls::process_prospective_install_redirect() and ReleaseManagementDisplay row action URL.
		$controls = new ReleaseManagementControls(
			$this->createStub( \RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade::class ),
			$this->createStub( \RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade::class ),
			static fn (): \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult => \RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult::failure( 'unavailable' )
		);
		$redirect = $controls->process_prospective_install_redirect(
			array(
				'type' => 'plugin',
			)
		);
		self::assertStringStartsWith( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins-create', $redirect );

		$display = new ReleaseManagementDisplay();
		$status  = new ReleaseTrackingStatus(
			'plugin',
			'example/example.php',
			'release_asset',
			1,
			'repo-101',
			'manual',
			new ReleaseTrackingEligibility( ReleaseTrackingEligibility::ELIGIBLE ),
			installed_version: '1.0.0',
			latest_version: '1.1.0',
			update_available: true
		);
		$package = new class() implements \RAN\Admin\PackageDisplayProjection {
			public function type(): string {
				return 'plugin';
			}

			public function identifier(): string {
				return 'example/example.php';
			}

			public function source(): string {
				return 'release_asset';
			}

			public function source_revision(): int {
				return 1;
			}

			public function display_name(): string {
				return 'Example';
			}

			public function settings_url(): string {
				return 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&package=example%2Fexample.php';
			}

			public function provider_code(): string {
				return 'gh';
			}

			public function branch(): string {
				return 'main';
			}

			public function subdirectory(): string {
				return '';
			}

			public function deployment_policy(): string {
				return 'manual';
			}
		};
		$actions = $display->present_management_actions( array(), 'plugin', $package, $status, null );
		self::assertSame(
			'https://example.test/wp-admin/network/update-core.php',
			$actions['ran-booster-release:native-update']['url'] ?? null
		);

		// 3. Views: onboarding, documentation, notices, settings-general, troubleshooting-installation, attempts/detail.
		$views_root = dirname( __DIR__, 2 ) . '/views';

		// 3a. views/notices.php
		$messages = array(
			array(
				'type'            => 'info',
				'code'            => 'bulk_update_queue',
				'message'         => 'Queued updates.',
				'queued_updates'  => 1,
				'skipped_updates' => 0,
			),
		);
		ob_start();
		require $views_root . '/notices.php';
		$notices_html = (string) ob_get_clean();
		self::assertStringContainsString( 'https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity', $notices_html );

		// 3b. views/troubleshooting-installation.php
		$troubleshooting  = array(
			'installation_details' => array(),
			'environment'          => array(
				'WordPress' => '6.9',
				'PHP'       => '8.3',
			),
			'storage'              => array(
				'state'   => 'healthy',
				'message' => 'Healthy.',
			),
			'components'           => array(),
		);
		$core_self_update = array();
		ob_start();
		require $views_root . '/troubleshooting-installation.php';
		$install_html = (string) ob_get_clean();
		self::assertStringContainsString( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', $install_html );
		self::assertStringNotContainsString( 'https://example.test/wp-admin/admin.php', $install_html );

		// 3c. views/attempts/detail.php
		$troubleshooting_base = 'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=troubleshooting';
		$deployment_activity  = array(
			'detail'        => null,
			'detail_record' => array(
				'package_type'   => 'plugin',
				'package_slug'   => 'example',
				'state'          => 'needs_attention',
				'outcome_code'   => 'deployment_maintenance_active',
				'correlation_id' => str_repeat( 'a', 32 ),
				'origin'         => 'manual',
				'source'         => 'branch',
				'provider'       => 'gh',
				'requested_ref'  => 'main',
				'created_at'     => '2026-09-05T12:00:00Z',
				'resolved_at'    => '2026-09-05T12:00:05Z',
				'resolved_by'    => null,
			),
		);
		ob_start();
		require $views_root . '/attempts/detail.php';
		$attempt_html = (string) ob_get_clean();
		self::assertStringContainsString( 'https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=documentation#ran-booster-deployment-recovery', $attempt_html );

		// 3d. views/documentation.php
		$tabs = array();
		ob_start();
		require $views_root . '/documentation.php';
		$docs_html = (string) ob_get_clean();
		self::assertStringContainsString( 'https://example.test/wp-admin/network/admin.php?page=ran-booster&amp;tab=documentation#ran-booster-push-to-deploy', $docs_html );
		self::assertStringNotContainsString( 'https://example.test/wp-admin/admin.php', $docs_html );

		// 3e. views/onboarding.php
		$onboarding = array(
			'view'               => 'onboarding',
			'provider_links'     => array(),
			'storage_summary'    => array(
				'status'  => 'storage_healthy',
				'message' => 'Healthy.',
			),
			'install_plugin_url' => 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins-create',
			'install_theme_url'  => 'https://example.test/wp-admin/network/admin.php?page=ran-booster-themes-create',
			'portability_url'    => 'https://example.test/wp-admin/network/admin.php?page=ran-booster-transporter',
		);
		ob_start();
		require $views_root . '/onboarding.php';
		$onboarding_html = (string) ob_get_clean();
		self::assertStringContainsString( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-settings#ran-booster-storage', $onboarding_html );
		self::assertStringNotContainsString( 'https://example.test/wp-admin/admin.php', $onboarding_html );

		// 3f. views/settings-general.php
		$general_settings         = array(
			'hide_github'               => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'self_update_discovery'     => array(
				'value'  => true,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'branch_sources'            => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'deployment_failure_emails' => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'history_rows'              => array(
				'value'  => 100,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'history_days'              => array(
				'value'  => 30,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'max_download_bytes'        => array(
				'value'  => 104857600,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
		);
		$general_token            = 'tok';
		$general_tokens           = array();
		$general_feedback         = null;
		$general_errors           = array();
		$general_attempted        = array();
		$github_visibility        = array(
			'hidden'   => false,
			'eligible' => false,
			'reason'   => 'ok',
		);
		$core_update_status       = array();
		$check_available          = true;
		$native_update_url        = null;
		$general_scope            = 'all';
		$general_failed_scope     = null;
		$general_save_level_error = false;
		$development_site         = false;
		$site_address             = 'https://example.test';
		$paused_counts            = array(
			'branch_sources' => array(
				'plugin' => 2,
				'theme'  => 1,
			),
		);
		ob_start();
		require $views_root . '/settings-general.php';
		$settings_html = (string) ob_get_clean();
		self::assertStringContainsString( 'action="https://example.test/wp-admin/network/admin.php?page=ran-booster-settings"', $settings_html );
		self::assertStringContainsString( 'hx-post="https://example.test/wp-admin/network/admin.php?page=ran-booster-settings"', $settings_html );
		self::assertStringContainsString( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&amp;attention=paused', $settings_html );
		self::assertStringContainsString( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&amp;attention=paused', $settings_html );
		self::assertStringNotContainsString( 'https://example.test/wp-admin/admin.php', $settings_html );
	}

	private function start_log_capture(): TemporaryDebugCapture {
		$directory                = sys_get_temp_dir() . '/ran-booster-issue-1741-' . bin2hex( random_bytes( 8 ) );
		$this->temp_directories[] = $directory;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn (): int => strtotime( '2026-11-19T12:00:00Z' ) );
		$capture->start();
		BoosterLogger::configure_capture( $capture );

		return $capture;
	}

	private function branch_plugin_with_subdir( string $subdirectory ): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Example',
				'AuthorName'  => '',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/repo', 'repo-101', 'main', false, '' ) );
		$plugin->set_subdirectory( $subdirectory );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );
		$plugin->set_source( PackageSource::BRANCH, 4 );

		return $plugin;
	}

	private function single_plugin_repository( Plugin $plugin ): PluginRepository {
		return new class( $plugin ) extends PluginRepository {
			public function __construct( private Plugin $plugin ) {
			}

			public function booster_plugin_from_file( $file ): Plugin {
				if ( $this->plugin->get_identifier() === $file ) {
					return $this->plugin;
				}
				throw new PluginNotFound();
			}
		};
	}

	private function minimal_troubleshooting_service(): TroubleshootingService {
		return new TroubleshootingService(
			new LocalTroubleshootingService( $this->createStub( SecretsFile::class ) ),
			new ProviderRegistry()
		);
	}

	private function minimal_provider_settings_presenter(): ProviderSettingsPresenter {
		return new ProviderSettingsPresenter(
			new ProviderRegistry(),
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore()
		);
	}

	private function validating_provider( string $code ): RepositoryProvider {
		$inner = new ExternalFixtureProvider( $code );

		return new class( $inner ) implements RepositoryProvider, CredentialValidator, ProviderCredentialPolicySupplier {
			use SuppliesProviderDiagnostics;

			public function __construct( private readonly ExternalFixtureProvider $inner ) {
			}

			public function get_metadata(): ProviderMetadata {
				return $this->inner->get_metadata();
			}

			public function get_credential_policy(): ProviderCredentialPolicy {
				return $this->inner->get_credential_policy();
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return $this->inner->resolve_repository( $request );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				return $this->inner->prepare_archive( $request );
			}

			public function validate_credential( string $credential_id ): CredentialValidationResult {
				unset( $credential_id );
				return CredentialValidationResult::valid();
			}
		};
	}

	private function profile_controller_for_activity_flush(
		?CoreAdminInteractionFacade $interaction,
		?SecretsFile $secrets = null,
		?ProviderRegistry $providers = null,
		?Dashboard $dashboard = null,
		?WordPressUpdaterLock $updater_lock = null,
		?ActivityStore $activity = null
	): ProfileFlushProbeController {
		$branch_evidence = new class() extends RepositoryBranchCheckEvidenceStore {
			/** @return array<array-key, mixed> */
			protected function read_option(): array {
				return array( 'generation' => 1 );
			}
		};

		return new ProfileFlushProbeController(
			$dashboard ?? $this->createStub( Dashboard::class ),
			$providers ?? new ProviderRegistry(),
			$secrets ?? $this->createStub( SecretsFile::class ),
			new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
			$updater_lock ?? $this->createStub( WordPressUpdaterLock::class ),
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$interaction,
			branch_check_evidence: $branch_evidence,
			activity: $activity
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused controller probe stays beside its test.
final class ProfileFlushProbeController extends ProviderProfileAdminController {

	protected function emit_htmx_status( int $status ): void {
		unset( $status );
	}

	protected function emit_htmx_header( string $name, string $value ): void {
		unset( $name, $value );
	}

	protected function terminate_htmx_response(): never {
		throw new RuntimeException( 'terminated' );
	}
}
