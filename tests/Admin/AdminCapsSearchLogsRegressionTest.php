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
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\CredentialExpiryObservationStore;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\Interaction\SignedAdminInteractionRequest;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Admin\RepositoryBranchCheckEvidenceStore;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\CredentialedPublicRepositoryBrowser;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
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

		$projection = $presenter->build_profile_list_projection(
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

	public function test_provider_profile_complete_install_return_and_complete_mutation_flush_held_activity_before_exiting(): void {
		$announced = array();
		$queue_one = static function ( string $label ) use ( &$announced ): void {
			$property = new \ReflectionProperty( ActivityStore::class, 'held' );
			$current  = $property->getValue();
			self::assertIsArray( $current );
			$current[] = static function () use ( &$announced, $label ): void {
				$announced[] = $label;
			};
			$property->setValue( null, $current );
		};

		// 1. complete_install_return() flushes held Activity announcements before terminating.
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$install_return_controller  = $this->profile_controller_for_activity_flush( null );
		$install_return_seen        = array();
		ActivityStore::announce_after(
			static function () use ( $install_return_controller, $queue_one, &$announced, &$install_return_seen ): void {
				$queue_one( 'install-return-activity' );
				try {
					$install_return_controller->call_complete_install_return( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create', 'Saved.' );
				} catch ( RuntimeException $terminated ) {
					self::assertSame( 'terminated', $terminated->getMessage() );
					$install_return_seen = $announced;
				}
			}
		);
		self::assertSame( array( 'install-return-activity' ), $install_return_seen );

		// 2. complete_mutation() flushes held Activity announcements before signed interaction response exits.
		$announced           = array();
		$mutation_seen       = array();
		$interaction_request = new SignedAdminInteractionRequest(
			'core:save-access-profile',
			ProviderProfileAdminController::TARGET_KEY,
			ProviderProfileAdminController::TARGET_SELECTOR,
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials',
			'ran-booster-access-profile-error'
		);
		$interaction_facade  = new CoreAdminInteractionFacade(
			emit_header: static function (): void {
			},
			emit_status: static function (): void {
			},
			redirect: static function () use ( &$announced, &$mutation_seen ): void {
				$mutation_seen = $announced;
			},
			terminate: static function (): never {
				throw new RuntimeException( 'interaction-exited' );
			}
		);

		$mutation_controller = $this->profile_controller_for_activity_flush( $interaction_facade );
		ActivityStore::announce_after(
			static function () use ( $mutation_controller, $interaction_request, $queue_one ): void {
				$queue_one( 'mutation-activity' );
				try {
					$mutation_controller->call_complete_mutation( 'Saved.', $interaction_request );
					self::fail( 'respond_to_provider_profile_success() was expected to exit.' );
				} catch ( RuntimeException $exited ) {
					self::assertSame( 'interaction-exited', $exited->getMessage() );
				}
			}
		);
		self::assertSame( array( 'mutation-activity' ), $mutation_seen );
	}

	public function test_silent_catches_in_controllers_dashboard_and_presenter_emit_secret_free_exception_logs(): void {
		$capture = $this->start_log_capture();

		// 1. PackageAdminController: branch tool outer catch, preflight subdirectory catch, confirmation subdirectory catch, and updater lock catch.
		$stored_plugin = $this->branch_plugin_with_subdir( 'packages/plugin' );
		$failing_path  = new class() implements RepositoryProvider, RepositoryPathInspector, CredentialedPublicRepositoryBrowser {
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
		$profile_controller = $this->profile_controller_for_activity_flush( null, $failing_secrets );
		ob_start();
		try {
			$profile_controller->call_respond_to_htmx_credential_validation( ProviderCode::parse( 'gh' ), 'cred_1' );
		} catch ( RuntimeException $terminated ) {
			self::assertSame( 'terminated', $terminated->getMessage() );
		} finally {
			ob_end_clean();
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

		// 4. ProviderSettingsPresenter: check_package_repository_branch catches log.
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

		$presenter->check_package_repository_branch( 'plugin', $stored_plugin );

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
			$this->createStub( \RAN\AddOn\ReleaseTracking\ReleaseTrackingFacade::class ),
			$this->createStub( \RAN\AddOn\ReleaseTracking\ProspectiveReleaseFacade::class ),
			static fn (): array => array(),
			$this->createStub( \RAN\Admin\ReleaseManagement\ManagedReleaseBrowser::class )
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

	private function profile_controller_for_activity_flush( ?CoreAdminInteractionFacade $interaction, ?SecretsFile $secrets = null ): ProfileFlushProbeController {
		return new ProfileFlushProbeController(
			$this->createStub( Dashboard::class ),
			new ProviderRegistry(),
			$secrets ?? $this->createStub( SecretsFile::class ),
			new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
			$this->createStub( WordPressUpdaterLock::class ),
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$interaction
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Focused controller probe stays beside its test.
final class ProfileFlushProbeController extends ProviderProfileAdminController {

	public function call_complete_install_return( string $return_url, string $message ): never {
		$this->complete_install_return( $return_url, $message );
	}

	public function call_complete_mutation( string $message, ?SignedAdminInteractionRequest $request ): void {
		$method = new \ReflectionMethod( ProviderProfileAdminController::class, 'complete_mutation' );
		$method->invoke( $this, $message, $request );
	}

	public function call_respond_to_htmx_credential_validation( ProviderCode $provider, string $credential_id ): never {
		( new \ReflectionProperty( ProviderProfileAdminController::class, 'validation_response_provider' ) )->setValue( $this, $provider );
		$this->respond_to_htmx_credential_validation( $credential_id, null, null, 200 );
	}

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
