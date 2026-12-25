<?php
/**
 * Focused regression tests for admin search URL encoding, ActivityStore flushing,
 * credential-authority gating, exception logging, branch-switch confirmation lookup
 * profile, and multisite admin URLs.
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
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityProgress;
use RAN\Activity\ActivityStore;
use RAN\AddOn\ReleaseTracking\NativeProspectiveReleaseFacade;
use RAN\AddOn\ReleaseTracking\NativeReleaseTrackingFacade;
use RAN\AddOn\ReleaseTracking\ProspectiveReleaseResult;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingEligibility;
use RAN\AddOn\ReleaseTracking\ReleaseTrackingStatus;
use RAN\Admin\Component\AdminStatusSummaryRenderer;
use RAN\Admin\Component\ProviderManagementTableRenderer;
use RAN\Admin\Component\RepositoryDetailRenderer;
use RAN\Admin\Component\RepositoryTableRenderer;
use RAN\Admin\Interaction\CoreAdminInteractionFacade;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageDisplayProjection;
use RAN\Admin\ProviderProfileAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Admin\ReleaseManagement\ReleaseManagementControls;
use RAN\Admin\ReleaseManagement\ReleaseManagementDisplay;
use RAN\Booster;
use RAN\Dashboard;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Dispatcher;
use RAN\ManagedRepository;
use RAN\PackageRepositoryRequestResolver;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderCredentialStore;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\PublicRepositoryBrowseMetadata;
use RAN\RepositoryProvider\RepositoryBrowseRequest;
use RAN\RepositoryProvider\RepositoryBrowseResult;
use RAN\RepositoryProvider\RepositoryBrowser;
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
use RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tests\Support\CredentialUsageDatabase;
use RAN\Tests\Support\HtmxResponseCapture;
use RAN\Tests\Support\InMemoryCredentialExpiryObservationStore;
use RAN\Tests\Support\InMemoryPublicRepositoryLookupProfileStore;
use RAN\Troubleshooting\LocalTroubleshootingService;
use RAN\Troubleshooting\TroubleshootingService;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;
use Throwable;

final class AdminCapsSearchLogsRegressionTest extends TestCase {

	use CapturesBoosterLog;

	private const OWNER_SECRET_ID = 'wh_aaaaaaaaaaaaaaaaaaaaaaaa';
	private const REPO_SECRET_ID  = 'wh_bbbbbbbbbbbbbbbbbbbbbbbb';
	private const ADMIN_BASE      = 'https://example.test/wp-admin/admin.php';
	private const NETWORK_ADMIN   = 'https://example.test/wp-admin/network/admin.php';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->stop_log_capture();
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
	}

	public function test_provider_list_projection_rawurlencodes_search_query_in_sort_pagination_and_no_js_delete_confirm(): void {
		$search      = 'alpha#1&beta+2';
		$expected    = rawurlencode( $search );
		$presenter   = $this->provider_settings_presenter( new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ) ) ) );
		$credentials = array();
		$webhooks    = array();
		for ( $index = 1; $index <= 25; ++$index ) {
			$credentials[] = self::credential_profile( 'cred_' . $index, 'Cred ' . $search . ' ' . $index );
			$webhooks[]    = self::webhook_profile(
				'wh_' . str_pad( (string) $index, 24, 'a', STR_PAD_LEFT ),
				'Hook ' . $search . ' ' . $index,
				'repository',
				'owner/repo-' . $index
			);
		}

		self::set_credential_authority( true );
		$_GET = array(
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
				'provider_list_state' => self::provider_list_state( $search ),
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
		self::set_credential_authority( true );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		$providers = new ProviderRegistry( array( $this->validating_provider( 'fixture' ) ) );

		// 1. Signed interaction save: a throwing ran_booster_activity_recorded listener must NOT enter profile_failure().
		$saved_count    = 0;
		$heard          = array();
		$dashboard_mock = $this->createMock( Dashboard::class );
		$dashboard_mock->expects( self::never() )->method( 'add_failure_message' );
		$dashboard_mock->expects( self::never() )->method( 'name_refusing_lock_owner' );
		$dispatcher = $this->activity_flush_dispatcher(
			new CoreAdminInteractionFacade(),
			$this->capturing_secrets_stub( $saved_count ),
			$providers,
			$dashboard_mock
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

		self::assert_throws(
			static fn () => HtmxResponseCapture::capture( static fn () => $dispatcher->dispatch_post_requests() ),
			DomainException::class,
			'Listener failure after committed save.',
			'The throwing Activity listener exception must propagate rather than entering profile_failure().'
		);
		self::assertSame( 1, $saved_count );
		self::assertSame( array( 'credential.valid' ), $heard );

		// 2. Signed interaction save: normal Activity listener runs BEFORE respond_to_provider_profile_success() exits.
		$heard         = array();
		$dispatcher_ok = $this->activity_flush_dispatcher(
			new CoreAdminInteractionFacade(),
			$this->capturing_secrets_stub(),
			$providers
		);

		$GLOBALS['ran_booster_activity_listeners'] = array(
			'ran_booster_activity_recorded' => static function ( array $record ) use ( &$heard ): void {
				$heard[] = $record['reason'];
			},
		);
		$captured_ok                               = HtmxResponseCapture::capture( static fn () => $dispatcher_ok->dispatch_post_requests() );
		self::assertTrue( $captured_ok->terminated, 'respond_to_provider_profile_success() was expected to exit.' );
		self::assertCount( 1, $captured_ok->redirects );
		self::assertSame( array( 'credential.valid' ), $heard );

		// 3. Install-return save: Activity listener runs BEFORE complete_install_return() terminates.
		$heard                               = array();
		$_SERVER['HTTP_HX_REQUEST']          = 'true';
		$_POST['ran_booster']['return_page'] = 'ran-booster-plugins-create';
		$dispatcher_return                   = $this->activity_flush_dispatcher( null, $this->capturing_secrets_stub(), $providers );
		self::assert_throws(
			static fn () => $dispatcher_return->dispatch_post_requests(),
			RuntimeException::class,
			'terminated',
			'complete_install_return() was expected to terminate.'
		);
		self::assertSame( array( 'credential.valid' ), $heard );
	}

	public function test_webhook_secret_metadata_and_manual_save_controls_are_gated_on_credential_authority(): void {
		self::set_credential_authority( false );
		$secret_leaks = array( self::REPO_SECRET_ID, self::OWNER_SECRET_ID, 'Repo manual hook', 'Shared org hook' );

		// 1. Direct manual-setup view strips saved profile IDs, labels, scopes, targets, and Save form when CredentialAuthority::held() is false.
		$manual_unauthorized = self::render_view(
			'provider/manual-setup.php',
			array(
				'manual_setup' => array(
					'provider_code'         => 'gh',
					'provider_label'        => 'GitHub',
					'repository'            => 'owner/repo',
					'webhooks_url'          => 'https://github.com/owner/repo/settings/hooks',
					'payload_url'           => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
					'event'                 => 'Push events',
					'profiles'              => array(
						array(
							'id'            => self::REPO_SECRET_ID,
							'label'         => 'Repo manual hook',
							'scope'         => 'repository',
							'scope_label'   => 'Repository',
							'is_repository' => true,
						),
						array(
							'id'            => self::OWNER_SECRET_ID,
							'label'         => 'Shared org hook',
							'scope'         => 'owner',
							'scope_label'   => 'Owner',
							'is_repository' => false,
						),
					),
					'selected_profile_id'   => self::REPO_SECRET_ID,
					'repository_profile'    => array(
						'id'     => self::REPO_SECRET_ID,
						'label'  => 'Repo manual hook',
						'target' => 'owner/repo',
					),
					'can_save_secret'       => true,
					'save_disabled_reason'  => '',
					'storage_setup_on_save' => false,
					'interaction_values'    => '{}',
					'field_prefix'          => 'ran-booster-manual-webhook',
				),
			)
		);

		self::assert_contains_all(
			$manual_unauthorized,
			array(
				'https://example.com/wp-json/ran-booster/v1/webhooks/gh',
				'application/json',
				'Push events',
				'You do not have sufficient permissions to manage Booster credentials.',
			)
		);
		self::assert_omits_all(
			$manual_unauthorized,
			array_merge(
				$secret_leaks,
				array( 'Save webhook secret', 'save-webhook-profile', 'data-ran-booster-manual-secret-form', 'data-ran-booster-manual-secret-select' )
			)
		);

		// 2. Full views/provider.php repository detail & signing-secrets views gate secret metadata/controls while keeping aggregate coverage and readiness.
		$webhook_profiles    = array(
			self::manual_webhook_profile( self::REPO_SECRET_ID, 'Repo manual hook', 'repository', 'owner/repo', '101', 1 ),
			self::manual_webhook_profile( self::OWNER_SECRET_ID, 'Shared org hook', 'owner', 'owner', '', 0 ),
		);
		$credential_profiles = array( self::credential_profile( 'cred_saved_1', 'Deploy PAT', false ) );

		// 2a. Repository detail without CredentialAuthority: no secret label/scope/target/ID or Save/Edit controls, aggregate coverage & Set up badge preserved.
		$detail_unauthorized = $this->render_provider_page( 'overview', $webhook_profiles, requested_repository_id: '101' )['html'];
		self::assert_omits_all(
			$detail_unauthorized,
			array_merge(
				$secret_leaks,
				array( 'Edit secret', 'Save webhook secret', 'save-webhook-profile', 'data-ran-booster-repository-webhook-secret' )
			)
		);
		self::assert_contains_all(
			$detail_unauthorized,
			array( 'Repository secret', '>Active</span>', 'Signed delivery received', 'https://example.com/wp-json/ran-booster/v1/webhooks/fixture' )
		);

		// 2b. Signing-secrets and credentials views without CredentialAuthority (both file_mods_disabled=false and true):
		// zero saved secret labels/scopes/targets/IDs or Add/Edit/Delete controls (enabled or disabled), while aggregate readiness remains visible.
		foreach ( array( false, true ) as $file_mods_disabled ) {
			$mode                 = $file_mods_disabled ? 'file_mods_disabled=true' : 'file_mods_disabled=false';
			$secrets_unauthorized = $this->render_provider_page( 'signing-secrets', $webhook_profiles, file_mods_disabled: $file_mods_disabled )['html'];
			self::assert_contains_all(
				$secrets_unauthorized,
				array(
					'data-ran-booster-webhook-secrets-restricted',
					'You do not have sufficient permissions to manage Booster credentials.',
					'Ready locally',
					'2 local secrets can verify signed deliveries.',
				),
				$mode
			);
			self::assert_omits_all(
				$secrets_unauthorized,
				array_merge(
					$secret_leaks,
					array( 'owner/repo', 'Repository ·', 'Owner ·', 'ran-booster-usage-list__locator', 'ran-booster-secret-scope-filter', 'ran-booster-secret-search', 'Add webhook secret', 'value="save-webhook-profile"', 'value="delete-webhook-profile"', '>Edit</a>', '>Edit</button>', '>Delete</button>', 'id="ran-booster-webhook-editor"', 'ran-booster-provider-file-mods-notice' )
				),
				$mode
			);

			$credentials_unauthorized = $this->render_provider_page( 'credentials', $webhook_profiles, $credential_profiles, file_mods_disabled: $file_mods_disabled )['html'];
			self::assert_omits_all(
				$credentials_unauthorized,
				array( 'Add credential', '>Edit</a>', '>Edit</button>', '>Delete</a>', '>Delete</button>', 'id="ran-booster-credential-editor"', 'id="ran-booster-delete-access-modal"', 'ran-booster-provider-file-mods-notice' ),
				$mode
			);
		}

		// 2c. With CredentialAuthority::held() === true, secret metadata and save controls render normally (and file_mods_disabled disables Edit/Delete).
		self::set_credential_authority( true );
		$detail_authorized = $this->render_provider_page( 'overview', $webhook_profiles, requested_repository_id: '101' )['html'];
		self::assert_contains_all( $detail_authorized, array( 'Repo manual hook (Repository)', 'Save webhook secret', 'saved:' . self::REPO_SECRET_ID ) );

		$secrets_authorized = $this->render_provider_page( 'signing-secrets', $webhook_profiles )['html'];
		self::assert_contains_all( $secrets_authorized, array( 'Add webhook secret', 'Repo manual hook', 'Shared org hook', 'id="ran-booster-webhook-editor"' ) );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-secrets-restricted', $secrets_authorized );

		$secrets_authorized_read_only = $this->render_provider_page( 'signing-secrets', $webhook_profiles, file_mods_disabled: true )['html'];
		self::assert_contains_all( $secrets_authorized_read_only, array( 'ran-booster-provider-file-mods-notice', '>Edit</button>', '>Delete</button>' ) );
		self::assertStringNotContainsString( 'data-ran-booster-webhook-secrets-restricted', $secrets_authorized_read_only );
	}

	public function test_webhook_rotation_notice_is_gated_on_credential_authority(): void {
		$webhook_profiles     = array( self::manual_webhook_profile( self::REPO_SECRET_ID, 'Repo manual hook', 'repository', 'owner/repo', '101', 1 ) );
		$render_with_rotation = fn ( bool $file_mods_disabled, string $provider_view = 'signing-secrets', ?array $direct_notice = null ): array => $this->render_provider_page(
			$provider_view,
			$webhook_profiles,
			file_mods_disabled: $file_mods_disabled,
			interaction: self::pending_rotation_facade( self::REPO_SECRET_ID ),
			direct_rotation_notice: $direct_notice
		);

		// 1. Without CredentialAuthority::held() (manage_options only), pending rotation result is suppressed under both file_mods_disabled=false and true.
		self::set_credential_authority( false );
		foreach ( array( false, true ) as $file_mods_disabled ) {
			$mode   = $file_mods_disabled ? 'file_mods_disabled=true' : 'file_mods_disabled=false';
			$result = $render_with_rotation( $file_mods_disabled, 'signing-secrets' );
			self::assertNull( $result['projection']['webhook_rotation_notice'], $mode );
			self::assert_omits_all(
				$result['html'],
				array( 'data-ran-booster-webhook-rotation-notice', 'Repo manual hook', 'owner/repo', self::REPO_SECRET_ID ),
				$mode
			);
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
									'url'        => self::ADMIN_BASE . '?page=ran-booster&tab=fixture&panel=repositories&repository=101#ran-booster-repository-webhook-heading',
								),
							),
						),
					),
				)
			);
			self::assert_omits_all( $direct_result['html'], array( 'data-ran-booster-webhook-rotation-notice', 'owner/repo' ), $mode . ' direct binding' );

			// Overview view projection also suppresses webhook_rotation_notice without CredentialAuthority::held().
			$overview_result = $render_with_rotation( $file_mods_disabled, 'overview' );
			self::assertNull( $overview_result['projection']['webhook_rotation_notice'], $mode . ' overview' );
			self::assertStringNotContainsString( 'data-ran-booster-webhook-rotation-notice', $overview_result['html'], $mode . ' overview' );
		}

		// 2. Baseline: with CredentialAuthority::held() === true, the same pending rotation result renders the rotation notice and target repository.
		self::set_credential_authority( true );
		$authorized = $render_with_rotation( false, 'signing-secrets' );
		self::assertIsArray( $authorized['projection']['webhook_rotation_notice'] );
		self::assert_contains_all( $authorized['html'], array( 'data-ran-booster-webhook-rotation-notice', 'owner/repo' ) );
	}

	public function test_silent_catches_in_controllers_dashboard_and_presenter_emit_secret_free_exception_logs(): void {
		$this->start_log_capture();

		// 1. PackageAdminController: branch tool outer catch, preflight subdirectory catch, confirmation subdirectory catch, and updater lock catch.
		$stored_plugin = $this->branch_plugin_with_subdir( 'packages/plugin' );
		$failing_path  = new class() implements RepositoryProvider, RepositoryPathInspector, RepositoryBrowser {
			use SuppliesProviderDiagnostics;

			/** @var list<RepositoryReference> */
			public array $inspected_references = array();
			public bool $throw_on_resolve      = false;
			public bool $throw_on_archive      = false;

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
				return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), $request->locator, 'example', 'repo-101', false, 'main', $request->credential_id );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				if ( $this->throw_on_archive ) {
					throw new RuntimeException( 'archive failure ghp_1234567890abcdef1234567890abcdef1234' );
				}
				return new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', str_repeat( 'a', 40 ) );
			}

			public function repository_path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
				unset( $ref, $path );
				$this->inspected_references[] = $repository;
				throw new RuntimeException( 'path inspection boom' );
			}
		};

		$providers              = new ProviderRegistry( array( $failing_path ) );
		$lookup_store           = new InMemoryPublicRepositoryLookupProfileStore();
		$lookup_store->profiles = array( 'gh' => 'default_lookup_profile' );
		$plugins                = $this->createStub( PluginRepository::class );
		$plugins->method( 'booster_plugin_from_file' )->willReturnCallback(
			static fn ( string $file ): Plugin => $stored_plugin->get_identifier() === $file ? $stored_plugin : throw new PluginNotFound()
		);
		$pkg_controller = new PackageAdminController(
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
		$preflight_base = array(
			'context'                  => 'edit',
			'package_type'             => 'plugin',
			'file'                     => 'example/example.php',
			'expected_source_revision' => '4',
			'branch'                   => 'develop',
		);
		$preflight      = $pkg_controller->dispatch_branch_operation( 'switch_preflight', $preflight_base + array( 'subdirectory' => 'packages/plugin' ) );
		self::assertTrue( $preflight['success'], (string) wp_json_encode( $preflight ) );
		self::assertTrue( $preflight['data']['subdirectory_unverified'] );

		// 1b. verify_branch_switch_confirmation passes default public lookup profile AND logs subdirectory exception.
		$failing_path->inspected_references = array();
		$pkg_controller->manage(
			$this->createStub( Dashboard::class ),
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
			array_map( static fn ( RepositoryReference $reference ): ?string => $reference->credential_id, $failing_path->inspected_references )
		);

		// 1c. branch_switch_blocker updater lock catch logs.
		$this->install_failing_wpdb( 'lock query failed' );
		$blocked = $pkg_controller->dispatch_branch_operation( 'switch_preflight', $preflight_base );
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
		$profile_controller        = $this->profile_controller_for_activity_flush(
			null,
			$failing_secrets,
			new ProviderRegistry( array( $this->validating_provider( 'gh' ) ) )
		);
		$previous_method           = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['_wpnonce']         = 'valid';
		ob_start();
		try {
			self::assert_throws(
				static fn () => $profile_controller->manage_credential_validation(
					array(
						'provider' => 'gh',
						'id'       => 'cred_1',
					),
					true
				),
				RuntimeException::class,
				'terminated',
				'manage_credential_validation() was expected to terminate.'
			);
		} finally {
			ob_end_clean();
			if ( null === $previous_method ) {
				unset( $_SERVER['REQUEST_METHOD'] );
			} else {
				$_SERVER['REQUEST_METHOD'] = $previous_method;
			}
		}

		// 3. Dashboard: general_settings_data view_snapshot catch & storage_status catch log.
		$throwing_storage = $this->createStub( SecretsStorageProvisioner::class );
		$throwing_storage->method( 'status' )->willThrowException( new RuntimeException( 'storage probe failed' ) );
		$dashboard_instance = $this->minimal_dashboard( $throwing_storage, new GeneralPreferenceStore() );
		self::assertSame( 'unsupported', $dashboard_instance->storage_summary()['status'] ?? null );
		$this->install_failing_wpdb( 'prefs db read failed' );
		$dashboard_instance->render_general_settings_region( false, 'numeric' );
		unset( $GLOBALS['wpdb'] );

		// 4. PackageRepositoryBranchCheckService: check catches log.
		$failing_path->throw_on_resolve = false;
		$failing_path->throw_on_archive = true;
		$throwing_evidence              = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$throwing_evidence->method( 'profile_fingerprint_for' )->willReturn( 'fp' );
		$throwing_evidence->method( 'begin_check' )->willReturn( $this->createStub( ActivityProgress::class ) );
		$throwing_evidence->method( 'record' )->willThrowException( new RuntimeException( 'evidence write failed' ) );

		$presenter = $this->provider_settings_presenter(
			$providers,
			$lookup_store,
			branch_check_evidence: $throwing_evidence,
			branch_check_lock: $this->updater_lock_stub()
		);
		$presenter->branch_checks()->check( 'plugin', $stored_plugin );

		$lines = implode( "\n", $this->captured_log_lines() );
		self::assert_contains_all(
			$lines,
			array(
				'branch switch preflight subdirectory check failed',
				'branch switch confirmation subdirectory check failed',
				'branch switch updater lock check failed',
				'branch tool provider request failed',
				'credential expiry badge projection failed after validation',
				'Secrets storage status unavailable.',
				'General Settings snapshot unavailable.',
				'repository branch check failed',
				'repository branch check evidence recording failed',
			)
		);
		self::assertStringNotContainsString( 'ghp_1234567890abcdef1234567890abcdef1234', $lines );
	}

	public function test_multisite_routes_dashboard_and_release_management_through_network_admin_url(): void {
		self::enable_multisite_admin();

		// 1. Dashboard storage summary and installation projection URLs.
		$dashboard = $this->minimal_dashboard(
			self::createConfiguredStub(
				SecretsStorageProvisioner::class,
				array( 'status' => SecretsStorageProvisioningResult::setup_available( 'Setup available.' ) )
			)
		);
		$summary   = $dashboard->storage_summary();
		self::assertIsArray( $summary );
		self::assertStringStartsWith( self::NETWORK_ADMIN . '?page=ran-booster-settings#ran-booster-storage', $summary['url'] );
		self::assertSame( self::NETWORK_ADMIN . '?page=ran-booster-settings#ran-booster-storage', $dashboard->storage_installation_projection()['url'] ?? null );

		// 2. ReleaseManagementControls::process_prospective_install_redirect() and ReleaseManagementDisplay row action URL.
		$controls = new ReleaseManagementControls(
			$this->createStub( NativeReleaseTrackingFacade::class ),
			$this->createStub( NativeProspectiveReleaseFacade::class ),
			static fn (): ProspectiveReleaseResult => ProspectiveReleaseResult::failure( 'unavailable' )
		);
		self::assertStringStartsWith(
			self::NETWORK_ADMIN . '?page=ran-booster-plugins-create',
			$controls->process_prospective_install_redirect( array( 'type' => 'plugin' ) )
		);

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
		$package = self::createConfiguredStub(
			PackageDisplayProjection::class,
			array(
				'type'              => 'plugin',
				'identifier'        => 'example/example.php',
				'source'            => 'release_asset',
				'source_revision'   => 1,
				'display_name'      => 'Example',
				'settings_url'      => self::NETWORK_ADMIN . '?page=ran-booster-plugins&package=example%2Fexample.php',
				'provider_code'     => 'gh',
				'branch'            => 'main',
				'subdirectory'      => '',
				'deployment_policy' => 'manual',
			)
		);
		$actions = $display->present_management_actions( array(), 'plugin', $package, $status, null );
		self::assertSame( 'https://example.test/wp-admin/network/update-core.php', $actions['ran-booster-release:native-update']['url'] ?? null );
	}

	/**
	 * @param array<string, mixed> $view_vars
	 * @param list<string>         $expected_contains
	 * @param list<string>         $expected_omits
	 */
	#[DataProvider( 'multisite_view_cases' )]
	public function test_multisite_views_route_links_through_network_admin_url(
		string $view_path,
		array $view_vars,
		array $expected_contains,
		array $expected_omits
	): void {
		self::enable_multisite_admin();

		$html = self::render_view( $view_path, $view_vars );
		self::assert_contains_all( $html, $expected_contains );
		self::assert_omits_all( $html, $expected_omits );
	}

	/**
	 * @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>, 3: list<string>}>
	 */
	public static function multisite_view_cases(): array {
		$general_defaults = array_map(
			static fn ( mixed $value ): array => array(
				'value'  => $value,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			array(
				'hide_github'               => false,
				'self_update_discovery'     => true,
				'branch_sources'            => false,
				'deployment_failure_emails' => false,
				'history_rows'              => 100,
				'history_days'              => 30,
				'max_download_bytes'        => 104857600,
			)
		);

		return array(
			'notices'                      => array(
				'notices.php',
				array(
					'messages' => array(
						array(
							'type'            => 'info',
							'code'            => 'bulk_update_queue',
							'message'         => 'Queued updates.',
							'queued_updates'  => 1,
							'skipped_updates' => 0,
						),
					),
				),
				array( self::NETWORK_ADMIN . '?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity' ),
				array(),
			),
			'troubleshooting-installation' => array(
				'troubleshooting-installation.php',
				array(
					'troubleshooting'  => array(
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
					),
					'core_self_update' => array(),
				),
				array( self::NETWORK_ADMIN . '?page=ran-booster-settings#ran-booster-storage' ),
				array( self::ADMIN_BASE ),
			),
			'attempts-detail'              => array(
				'attempts/detail.php',
				array(
					'troubleshooting_base' => self::NETWORK_ADMIN . '?page=ran-booster&tab=troubleshooting',
					'deployment_activity'  => array(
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
					),
				),
				array( self::NETWORK_ADMIN . '?page=ran-booster&amp;tab=documentation#ran-booster-deployment-recovery' ),
				array(),
			),
			'documentation'                => array(
				'documentation.php',
				array( 'tabs' => array() ),
				array( self::NETWORK_ADMIN . '?page=ran-booster&amp;tab=documentation#ran-booster-push-to-deploy' ),
				array( self::ADMIN_BASE ),
			),
			'onboarding'                   => array(
				'onboarding.php',
				array(
					'onboarding' => array(
						'view'               => 'onboarding',
						'provider_links'     => array(),
						'storage_summary'    => array(
							'status'  => 'storage_healthy',
							'message' => 'Healthy.',
						),
						'install_plugin_url' => self::NETWORK_ADMIN . '?page=ran-booster-plugins-create',
						'install_theme_url'  => self::NETWORK_ADMIN . '?page=ran-booster-themes-create',
						'portability_url'    => self::NETWORK_ADMIN . '?page=ran-booster-transporter',
					),
				),
				array( self::NETWORK_ADMIN . '?page=ran-booster-settings#ran-booster-storage' ),
				array( self::ADMIN_BASE ),
			),
			'settings-general'             => array(
				'settings-general.php',
				array(
					'general_settings'         => $general_defaults,
					'general_token'            => 'tok',
					'general_tokens'           => array(),
					'general_feedback'         => null,
					'general_errors'           => array(),
					'general_attempted'        => array(),
					'github_visibility'        => array(
						'hidden'   => false,
						'eligible' => false,
						'reason'   => 'ok',
					),
					'core_update_status'       => array(),
					'check_available'          => true,
					'native_update_url'        => null,
					'general_scope'            => 'all',
					'general_failed_scope'     => null,
					'general_save_level_error' => false,
					'development_site'         => false,
					'site_address'             => 'https://example.test',
					'paused_counts'            => array(
						'branch_sources' => array(
							'plugin' => 2,
							'theme'  => 1,
						),
					),
				),
				array(
					'action="' . self::NETWORK_ADMIN . '?page=ran-booster-settings"',
					'hx-post="' . self::NETWORK_ADMIN . '?page=ran-booster-settings"',
					self::NETWORK_ADMIN . '?page=ran-booster-plugins&amp;attention=paused',
					self::NETWORK_ADMIN . '?page=ran-booster-themes&amp;attention=paused',
				),
				array( self::ADMIN_BASE ),
			),
		);
	}

	private static function set_credential_authority( bool $held ): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => $held,
		);
	}

	private static function enable_multisite_admin(): void {
		$GLOBALS['ran_booster_dashboard_test_multisite']          = true;
		$GLOBALS['ran_booster_release_management_test_multisite'] = true;
		$GLOBALS['ran_booster_test_capabilities']                 = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
	}

	/**
	 * @param list<string> $needles
	 */
	private static function assert_contains_all( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringContainsString( $needle, $haystack, $message );
		}
	}

	/**
	 * @param list<string> $needles
	 */
	private static function assert_omits_all( string $haystack, array $needles, string $message = '' ): void {
		foreach ( $needles as $needle ) {
			self::assertStringNotContainsString( $needle, $haystack, $message );
		}
	}

	/**
	 * @param class-string<Throwable> $expected_class
	 */
	private static function assert_throws( callable $operation, string $expected_class, string $expected_message, string $failure_message ): void {
		try {
			$operation();
		} catch ( Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}

			self::assertSame( $expected_class, $failure::class );
			self::assertSame( $expected_message, $failure->getMessage() );

			return;
		}

		self::fail( $failure_message );
	}

	/**
	 * @param array<string, mixed> $ran_view_vars
	 */
	private static function render_view( string $ran_view_path, array $ran_view_vars ): string {
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Populates fixed caller-bound view variables mirroring Dashboard::render().
		extract( $ran_view_vars, EXTR_SKIP );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/' . $ran_view_path;

		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function provider_list_state( string $search = '' ): array {
		return array(
			'search'   => $search,
			'kind'     => '',
			'scope'    => '',
			'status'   => '',
			'orderby'  => 'name',
			'order'    => 'asc',
			'per_page' => 20,
			'paged'    => 1,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function credential_profile( string $id, string $label, ?bool $immutable = null ): array {
		$profile = array(
			'id'            => $id,
			'label'         => $label,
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
		if ( null !== $immutable ) {
			$profile['immutable'] = $immutable;
		}

		return $profile;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function webhook_profile( string $id, string $label, string $scope, string $target ): array {
		return array(
			'id'         => $id,
			'label'      => $label,
			'scope'      => $scope,
			'target'     => $target,
			'source'     => 'file',
			'configured' => true,
			'editable'   => true,
			'immutable'  => false,
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function manual_webhook_profile( string $id, string $label, string $scope, string $target, string $authority_id, int $usage_total ): array {
		return self::webhook_profile( $id, $label, $scope, $target ) + array(
			'authority_id' => $authority_id,
			'origin'       => 'manual',
			'retired'      => false,
			'usage'        => array(
				'available' => true,
				'total'     => $usage_total,
				'packages'  => array(),
			),
		);
	}

	private static function pending_rotation_facade( string $secret_id ): CoreAdminInteractionFacade {
		$GLOBALS['ran_booster_interaction_test_actions'] = array();
		$GLOBALS['ran_booster_interaction_test_meta']    = array();
		$_GET    = array( 'view' => 'signing-secrets' );
		$facade  = new CoreAdminInteractionFacade();
		$request = $facade->provider_profile_request(
			'save-webhook-profile',
			'fixture',
			ProviderProfileAdminController::rotation_args( 'fixture', $secret_id )
		);
		$capture = HtmxResponseCapture::capture(
			static fn () => $facade->respond_to_provider_profile_success( $request, 'Webhook secret saved.' )
		);
		self::assertTrue( $capture->terminated );
		$redirected = $capture->redirects[0] ?? '';
		self::assertNotSame( '', $redirected );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Focused signed rotation redirect fixture.
		parse_str( (string) parse_url( $redirected, PHP_URL_QUERY ), $query );
		$_GET = $query;
		$facade->prepare_pending_feedback();
		self::assertSame( $secret_id, $facade->verified_rotated_webhook( 'fixture' ) );

		return $facade;
	}

	/**
	 * @param list<array<string, mixed>> $webhook_profiles
	 * @param list<array<string, mixed>> $credential_profiles
	 * @param array<string, mixed>|null  $direct_rotation_notice
	 * @return array{projection: array<string, mixed>, html: string}
	 */
	private function render_provider_page(
		string $provider_view,
		array $webhook_profiles,
		array $credential_profiles = array(),
		string $requested_repository_id = '',
		bool $file_mods_disabled = false,
		?CoreAdminInteractionFacade $interaction = null,
		?array $direct_rotation_notice = null
	): array {
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = ! $file_mods_disabled;

		$rotation_mode                = null !== $interaction;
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
					'last_verified_secret_id' => self::REPO_SECRET_ID,
					'created_secret_id'       => null,
				),
			),
		);
		$make_scope                   = static fn ( string $code, string $label, string $placeholder ): array => array(
			'code'               => $code,
			'label'              => $label,
			'requires_target'    => true,
			'target_label'       => $label,
			'target_placeholder' => $placeholder,
			'description'        => '',
		);
		$webhook_scopes               = $rotation_mode
			? array( $make_scope( 'repository', 'Repository', 'owner/repo' ) )
			: array( $make_scope( 'repository', 'Repository', 'owner/repo' ), $make_scope( 'owner', 'Owner', 'owner' ) );
		$provider                     = array(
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
			'webhook_scopes'   => $webhook_scopes,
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

		$selected_repository_row = '' === $requested_repository_id ? null : array(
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
		$repository_table_rows   = $rotation_mode
			? array(
				array(
					'repository'    => 'owner/repo',
					'repository_id' => '101',
					'detail_url'    => self::ADMIN_BASE . '?page=ran-booster&tab=fixture&panel=repositories&repository=101',
					'historical'    => false,
				),
			)
			: ( null === $selected_repository_row ? array() : array( $selected_repository_row ) );

		$projection_input = array(
			'provider'            => $provider,
			'provider_view'       => $provider_view,
			'provider_list_state' => self::provider_list_state(),
			'credential_profiles' => $credential_profiles,
			'webhook_profiles'    => $webhook_profiles,
		);
		if ( $rotation_mode ) {
			$projection_input['webhook_assistance_readiness'] = $webhook_assistance_readiness;
			$projection_input['repository_table_rows']        = $repository_table_rows;
		}

		$presenter = $this->provider_settings_presenter(
			new ProviderRegistry( array( new ExternalFixtureProvider( 'fixture' ) ) ),
			interaction: $interaction
		);
		$projected = $presenter->profile_list()->project( $projection_input );
		if ( null !== $direct_rotation_notice ) {
			$projected['webhook_rotation_notice'] = $direct_rotation_notice;
		}

		$repository_list_url = self::ADMIN_BASE . '?page=ran-booster&tab=fixture&panel=repositories';
		$task_urls           = array(
			'repositories'   => $repository_list_url,
			'push-to-deploy' => self::ADMIN_BASE . '?page=ran-booster&tab=fixture&panel=push-to-deploy',
		);
		$view_vars           = array(
			'provider'                            => $provider,
			'provider_view'                       => $provider_view,
			'webhook_profiles'                    => $webhook_profiles,
			'credential_profiles'                 => $credential_profiles,
			'activity_url'                        => self::ADMIN_BASE . '?page=ran-booster&tab=troubleshooting&panel=activity',
			'provider_task'                       => 'repositories',
			'provider_return_url'                 => $rotation_mode
				? self::ADMIN_BASE . '?page=ran-booster&tab=fixture&view=signing-secrets'
				: self::ADMIN_BASE . '?page=ran-booster&tab=fixture&panel=repositories&repository=101',
			'repository_list_url'                 => $repository_list_url,
			'repository_row_count_label'          => '1 repository',
			'repository_webhook_description'      => 'Managed repositories.',
			'empty_repository_description'        => 'No repositories.',
			'install_plugin_url'                  => self::ADMIN_BASE . '?page=ran-booster-plugins-create',
			'install_theme_url'                   => self::ADMIN_BASE . '?page=ran-booster-themes-create',
			'webhook_endpoint'                    => $webhook_endpoint,
			'webhook_operations_url'              => 'https://example.test/docs/ops',
			'repository_inventory_available'      => true,
			'repository_integration_available'    => true,
			'webhook_assistance_provider_capable' => true,
			'webhook_assistance_site_ready'       => true,
			'webhook_site_reasons'                => array(),
			'webhook_assistance_readiness'        => $webhook_assistance_readiness,
			'task_urls'                           => $task_urls,
			'task_request_urls'                   => $task_urls,
			'requested_repository_id'             => $requested_repository_id,
			'selected_repository_row'             => $selected_repository_row,
			'repository_table_rows'               => $repository_table_rows,
			'webhook_management'                  => null,
			'status_summary_renderer'             => new AdminStatusSummaryRenderer(),
			'repository_detail_renderer'          => new RepositoryDetailRenderer(),
			'repository_table_renderer'           => new RepositoryTableRenderer(),
			'provider_management_table_renderer'  => new ProviderManagementTableRenderer(),
		) + $projected;

		return array(
			'projection' => $projected,
			'html'       => self::render_view( 'provider.php', $view_vars ),
		);
	}

	private function install_failing_wpdb( string $message ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double simulates a failing WordPress database handle.
		$GLOBALS['wpdb'] = new class( $message ) {
			public string $options  = 'wp_options';
			public string $sitemeta = 'wp_sitemeta';

			public function __construct( private readonly string $message ) {
			}

			public function prepare( string $query, mixed ...$args ): string {
				unset( $query, $args );
				throw new RuntimeException( $this->message );
			}

			public function get_row( string $query, string $output = 'OBJECT' ): mixed {
				unset( $query, $output );
				throw new RuntimeException( $this->message );
			}

			public function get_var( string $query ): mixed {
				unset( $query );
				throw new RuntimeException( $this->message );
			}
		};
	}

	private function minimal_dashboard(
		SecretsStorageProvisioner $secrets_storage,
		?GeneralPreferenceStore $general_preferences = null
	): Dashboard {
		return new Dashboard(
			$this->createStub( Database::class ),
			$this->createStub( PluginRepository::class ),
			$this->createStub( Booster::class ),
			$this->createStub( ThemeRepository::class ),
			$this->provider_settings_presenter(),
			new TroubleshootingService(
				new LocalTroubleshootingService( $this->createStub( SecretsFile::class ) ),
				new ProviderRegistry()
			),
			secrets_storage: $secrets_storage,
			general_preferences: $general_preferences
		);
	}

	private function provider_settings_presenter(
		?ProviderRegistry $providers = null,
		?InMemoryPublicRepositoryLookupProfileStore $lookup_store = null,
		?CoreAdminInteractionFacade $interaction = null,
		?RepositoryBranchCheckEvidenceStore $branch_check_evidence = null,
		?WordPressUpdaterLock $branch_check_lock = null
	): ProviderSettingsPresenter {
		return new ProviderSettingsPresenter(
			$providers ?? new ProviderRegistry(),
			$this->createStub( SecretsFile::class ),
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			$lookup_store ?? new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			interaction: $interaction,
			branch_check_evidence: $branch_check_evidence,
			branch_check_lock: $branch_check_lock
		);
	}

	private function updater_lock_stub(): WordPressUpdaterLock {
		return self::createConfiguredStub(
			WordPressUpdaterLock::class,
			array(
				'acquire'       => 'fixture-lock',
				'current_token' => 'fixture-lock',
				'release'       => true,
			)
		);
	}

	private static function validated_activity_store(): ActivityStore {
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
	}

	private function capturing_secrets_stub( ?int &$saved_count = null ): SecretsFile {
		$profiles = array();
		$secrets  = $this->createStub( SecretsFile::class );
		$secrets->method( 'path' )->willReturn( '/tmp/ran-booster-test-secrets.php' );
		$secrets->method( 'save_credential' )->willReturnCallback(
			static function ( ProviderCode|string $provider, ?string $id, array $metadata ) use ( &$saved_count, &$profiles ): string {
				unset( $provider, $id );
				if ( null !== $saved_count ) {
					++$saved_count;
				}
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
	}

	private function activity_flush_dispatcher(
		?CoreAdminInteractionFacade $interaction,
		SecretsFile $secrets,
		ProviderRegistry $providers,
		?Dashboard $dashboard = null
	): Dispatcher {
		$resolved_dashboard = $dashboard ?? $this->createStub( Dashboard::class );
		$controller         = $this->profile_controller_for_activity_flush(
			$interaction,
			$secrets,
			$providers,
			$resolved_dashboard,
			$this->updater_lock_stub(),
			self::validated_activity_store()
		);

		return new Dispatcher(
			$resolved_dashboard,
			$providers,
			$this->createStub( SecretsFile::class ),
			new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
			new PackageAdminController(),
			$this->updater_lock_stub(),
			provider_profile_interaction: $controller
		);
	}

	private function branch_plugin_with_subdir( string $subdirectory ): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/repo', 'repo-101', 'main', false, '' ) );
		$plugin->set_subdirectory( $subdirectory );
		$plugin->set_deployment_policy( DeploymentPolicy::MANUAL );
		$plugin->set_source( PackageSource::BRANCH, 4 );

		return $plugin;
	}

	private function validating_provider( string $code ): ExternalFixtureProvider {
		$store = self::createConfiguredStub( ProviderCredentialStore::class, array( 'credential_material' => array( 'kind' => 'api-key' ) ) );

		return new ExternalFixtureProvider( $code, $store );
	}

	private function profile_controller_for_activity_flush(
		?CoreAdminInteractionFacade $interaction,
		SecretsFile $secrets,
		ProviderRegistry $providers,
		?Dashboard $dashboard = null,
		?WordPressUpdaterLock $updater_lock = null,
		?ActivityStore $activity = null
	): ProfileFlushProbeController {
		return new ProfileFlushProbeController(
			$dashboard ?? $this->createStub( Dashboard::class ),
			$providers,
			$secrets,
			new ManagedPackageWebhookAuthorityResolver( $this->createStub( PluginRepository::class ), $this->createStub( ThemeRepository::class ) ),
			$updater_lock ?? $this->createStub( WordPressUpdaterLock::class ),
			new CredentialUsageReader( new CredentialUsageDatabase(), 'wp_ran_booster_packages' ),
			new InMemoryPublicRepositoryLookupProfileStore(),
			new InMemoryCredentialExpiryObservationStore(),
			$interaction,
			branch_check_evidence: $this->createStub( RepositoryBranchCheckEvidenceStore::class ),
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
