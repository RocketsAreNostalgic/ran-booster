<?php
/**
 * Tests for PackageAdminController branch lookup, listing, switch preflight, and no-JS/HTMX flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\{AdoptionIdentity, Booster, Dashboard, ManagedRepository, PackageOperation, PackageRepositoryRequestResolver, PackageSource, Plugin};
use RAN\Admin\{PackageAdminController, ProviderSettingsPresenter};
use RAN\Deployment\{DeploymentPolicy, PackageSourceGate};
use RAN\RepositoryProvider\{ArchiveRequest, PreparedArchive, ProviderCode, ProviderDiagnosticResult, ProviderFailure, ProviderMetadata, ProviderRegistry, ProviderRequestFailed, ProviderWebhookPolicy, PublicRepositoryBrowseMetadata, RepositoryBranchLister, RepositoryBranchListRequest, RepositoryBranchListResult, RepositoryBrowseRequest, RepositoryBrowser, RepositoryBrowseResult, RepositoryDescriptor, RepositoryLookupRequest, RepositoryPathInspector, RepositoryProvider, RepositoryReference, WebhookEnvelope, WebhookNormalizer, WebhookRequest};
use RAN\Secrets\SecretsFile;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Storage\{CredentialUsageReader, Database, PluginNotFound, PluginRepository, ThemeRepository};
use RAN\Tests\RepositoryProvider\Support\{ExternalFixturePreparedArchive, InertWebhookPolicy, SuppliesProviderDiagnostics};
use RAN\Tests\Support\BuildsStubDashboard;
use RAN\Troubleshooting\{LocalTroubleshootingService, TroubleshootingService};
use RuntimeException;

final class PackageAdminControllerBranchToolsTest extends TestCase {
	use BuildsStubDashboard;

	private const DEFAULT_COMMIT      = 'abcdef1234567890abcdef1234567890abcdef12';
	private const CREATE_LIST_REQUEST = array(
		'context'      => 'create',
		'package_type' => 'plugin',
		'provider'     => 'gh',
		'repository'   => 'owner/repo',
	);

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$_POST                                     = array();
		$_GET                                      = array();
		$GLOBALS['ran_booster_test_capabilities']  = array();
		$GLOBALS['ran_booster_test_status_header'] = null;
		unset(
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_test_site_transients']
		);
		$this->reset_source_gate();
		PackageAdminController::record_branch_field_result( 'create:plugin', null );
		PackageAdminController::record_branch_field_result( 'edit:plugin', null );
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		PackageAdminController::record_branch_field_result( 'create:plugin', null );
		PackageAdminController::record_branch_field_result( 'edit:plugin', null );
		$_POST = array();
		$_GET  = array();
		unset(
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_status_header'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_test_site_transients']
		);
		$this->reset_source_gate();
	}

	/** Reset PackageSourceGate's private static unreadable-log cache (no public reset seam exists). */
	private function reset_source_gate(): void {
		( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
	}

	/** @param array<string, bool> $capabilities */
	private function grant_capabilities( array $capabilities ): void {
		$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
	}

	private function stored_plugin(
		string $branch = 'main',
		DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC,
		string $subdirectory = '',
		string $credential_id = '',
		int $revision = 4
	): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
			)
		);
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/repo', 'repo-101', $branch, false, $credential_id ) );
		$plugin->set_subdirectory( $subdirectory );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_source( PackageSource::BRANCH, $revision );

		return $plugin;
	}

	private function plugin_repository( ?Plugin $stored ): PluginRepository {
		return new class( $stored ) extends PluginRepository {
			public function __construct( private ?Plugin $stored ) {
			}

			public function booster_plugin_from_file( $file ): Plugin {
				if ( $this->stored instanceof Plugin && $this->stored->get_identifier() === $file ) {
					return $this->stored;
				}
				throw new PluginNotFound();
			}
		};
	}

	/**
	 * @param (\Closure(RepositoryBranchListRequest): RepositoryBranchListResult)|null $on_list
	 * @param (\Closure(ArchiveRequest): PreparedArchive)|null                         $on_archive
	 * @param (\Closure(RepositoryReference, string, string): bool)|null               $on_path
	 * @param (\Closure(RepositoryLookupRequest): RepositoryDescriptor)|null           $on_resolve
	 */
	private function make_lister_provider(
		?RepositoryDescriptor $descriptor = null,
		?\Closure $on_list = null,
		?\Closure $on_archive = null,
		?\Closure $on_path = null,
		int $archive_api_version = 2,
		?\Closure $on_resolve = null
	): RepositoryProvider&RepositoryBranchLister&RepositoryPathInspector&WebhookNormalizer {
		$descriptor ??= new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', null );

		return new class( $descriptor, $on_list, $on_archive, $on_path, $archive_api_version, $on_resolve ) implements RepositoryProvider, RepositoryBranchLister, RepositoryPathInspector, WebhookNormalizer {
			use SuppliesProviderDiagnostics;

			/**
			 * @param (\Closure(RepositoryBranchListRequest): RepositoryBranchListResult)|null $on_list
			 * @param (\Closure(ArchiveRequest): PreparedArchive)|null                         $on_archive
			 * @param (\Closure(RepositoryReference, string, string): bool)|null               $on_path
			 * @param (\Closure(RepositoryLookupRequest): RepositoryDescriptor)|null           $on_resolve
			 */
			public function __construct(
				private RepositoryDescriptor $descriptor,
				private ?\Closure $on_list,
				private ?\Closure $on_archive,
				private ?\Closure $on_path,
				private int $archive_api_version,
				private ?\Closure $on_resolve
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: $this->archive_api_version );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				return null !== $this->on_resolve ? ( $this->on_resolve )( $request ) : $this->descriptor;
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				return null !== $this->on_archive
					? ( $this->on_archive )( $request )
					: new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', 'abcdef1234567890abcdef1234567890abcdef12' );
			}

			public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult {
				return null !== $this->on_list
					? ( $this->on_list )( $request )
					: new RepositoryBranchListResult( array( 'main', 'develop', 'release/1.0' ), 'main' );
			}

			public function repository_path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
				return null !== $this->on_path ? ( $this->on_path )( $repository, $ref, $path ) : true;
			}

			public function get_webhook_policy(): ProviderWebhookPolicy {
				return new InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
			}

			public function diagnose_webhook_readiness(): ProviderDiagnosticResult {
				throw new RuntimeException( 'Unused in test.' );
			}

			public function normalize_webhook( WebhookRequest $request ): WebhookEnvelope {
				unset( $request );
				throw new RuntimeException( 'Unused in test.' );
			}
		};
	}

	private function make_basic_provider(): RepositoryProvider {
		$descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', null );
		return new class( $descriptor ) implements RepositoryProvider {
			use SuppliesProviderDiagnostics;

			public function __construct( private RepositoryDescriptor $descriptor ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				return $this->descriptor;
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				return new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', 'abcdef1234567890abcdef1234567890abcdef12' );
			}
		};
	}

	private function controller_for(
		RepositoryProvider $provider,
		?Plugin $stored = null,
		?PublicRepositoryLookupProfileStore $public_lookup_profiles = null
	): PackageAdminController {
		$registry = new ProviderRegistry( array( $provider ) );
		return new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $registry ),
			plugins: $this->plugin_repository( $stored ),
			providers: $registry,
			public_lookup_profiles: $public_lookup_profiles
		);
	}

	private function recording_dashboard(): RecordingBranchToolsDashboard {
		$database = new Database();
		$secrets  = new SecretsFile( null, array() );
		$registry = new ProviderRegistry( array() );

		return new RecordingBranchToolsDashboard(
			$database,
			new PluginRepository( $database ),
			new Booster(),
			new ThemeRepository( $database ),
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() ),
			new TroubleshootingService( new LocalTroubleshootingService( $secrets ), $registry )
		);
	}

	private function render_branch_field_view( string $branch, bool $list_branches ): string {
		$branch_value             = $branch;
		$saved_branch_value       = 'main';
		$show_branch_operations   = true;
		$package_source_mode      = 'edit';
		$package_field_layout     = 'grid';
		$package_field_form       = 'ran-booster-package-edit-form';
		$provider_code            = 'gh';
		$selected_provider_option = array(
			'code'          => 'gh',
			'list_branches' => $list_branches,
		);
		$provider_options         = array( $selected_provider_option );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/branch.php';
		return (string) ob_get_clean();
	}

	/**
	 * Assert that `$callback` throws an exact `$expected_class` exception without swallowing PHPUnit failures.
	 *
	 * @param class-string<\Throwable> $expected_class
	 * @param callable(): mixed        $callback
	 */
	private static function assert_throws( string $expected_class, callable $callback, string $expected_message ): void {
		try {
			$callback();
		} catch ( \Throwable $failure ) {
			if ( $failure instanceof AssertionFailedError || ! $failure instanceof $expected_class ) {
				throw $failure;
			}
			self::assertSame( $expected_class, $failure::class );
			self::assertSame( $expected_message, $failure->getMessage() );

			return;
		}

		self::fail( 'Expected ' . $expected_class . ' to be thrown.' );
	}

	/**
	 * @param array{success: bool, status: int, data: array<string, mixed>} $result
	 */
	private static function assert_operation_refused( array $result, int $expected_status, string $expected_reason, string $label = '' ): void {
		self::assertFalse( $result['success'], $label );
		self::assertSame( $expected_status, $result['status'], $label );
		self::assertSame( $expected_reason, $result['data']['reason'], $label );
	}

	private static function assert_last_wp_error_code( RecordingBranchToolsDashboard $dashboard, string $expected_code ): void {
		$last_msg = end( $dashboard->recorded_messages );
		self::assertInstanceOf( \WP_Error::class, $last_msg );
		self::assertSame( $expected_code, $last_msg->get_error_code() );
	}

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function edit_branch_request( int $revision, array $overrides = array() ): array {
		return array(
			'context'                  => 'edit',
			'package_type'             => 'plugin',
			'file'                     => 'example/example.php',
			'expected_source_revision' => (string) $revision,
		) + $overrides;
	}

	public function test_list_branches_requires_capability_credential_authority_and_provider_support(): void {
		$controller = $this->controller_for( $this->make_basic_provider() );

		// Missing install_plugins capability fails closed with 403.
		$this->grant_capabilities(
			array(
				'manage_options'  => true,
				'install_plugins' => false,
			)
		);
		self::assert_operation_refused( $controller->dispatch_branch_operation( 'list', self::CREATE_LIST_REQUEST ), 403, 'forbidden' );

		// Choosing a saved credential without activate_plugins (CredentialAuthority) fails closed with 403.
		$this->grant_capabilities(
			array(
				'manage_options'   => true,
				'install_plugins'  => true,
				'activate_plugins' => false,
			)
		);
		self::assert_operation_refused(
			$controller->dispatch_branch_operation( 'list', self::CREATE_LIST_REQUEST + array( 'credential_id' => 'cred-1' ) ),
			403,
			'credential_authority_missing'
		);

		// Provider without RepositoryBranchLister returns 501 unsupported_capability.
		self::assert_operation_refused( $controller->dispatch_branch_operation( 'list', self::CREATE_LIST_REQUEST ), 501, 'unsupported_capability' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function list_partial_reason_cases(): array {
		return array(
			'limit'         => array( RepositoryBranchListResult::LIMIT, 'first part' ),
			'rate_limit'    => array( RepositoryBranchListResult::RATE_LIMIT, 'rate limit' ),
			'authorization' => array( RepositoryBranchListResult::AUTHORIZATION, 'access to remaining pages' ),
			'provider'      => array( RepositoryBranchListResult::PROVIDER, 'stopped returning pages' ),
		);
	}

	#[DataProvider( 'list_partial_reason_cases' )]
	public function test_list_branches_handles_partial_reasons( string $reason, string $expected_fragment ): void {
		$this->grant_capabilities(
			array(
				'manage_options'   => true,
				'install_plugins'  => true,
				'activate_plugins' => true,
			)
		);
		$result = $this->controller_for(
			$this->make_lister_provider(
				on_list: static fn (): RepositoryBranchListResult => new RepositoryBranchListResult( array( 'main' ), 'main', $reason )
			)
		)->dispatch_branch_operation( 'list', self::CREATE_LIST_REQUEST );

		self::assertTrue( $result['success'] );
		self::assertTrue( $result['data']['partial'] );
		self::assertSame( $reason, $result['data']['partial_reason'] );
		self::assertStringContainsString( $expected_fragment, (string) $result['data']['message'] );
	}

	/** @return array<string, array{0: \Throwable, 1: int, 2: string}> */
	public static function list_provider_error_cases(): array {
		return array(
			'credential_rejected' => array( new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) ), 401, 'credential_rejected' ),
			'credential_expired'  => array( new ProviderRequestFailed( new ProviderFailure( 'credential_expired', 401 ) ), 401, 'credential_expired' ),
			'not_found'           => array( new ProviderRequestFailed( new ProviderFailure( 'repository_not_found_or_no_access', 404 ) ), 404, 'not_found' ),
			'rate_limited'        => array( new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 300 ) ), 429, 'lookup_rate_limited' ),
			'unreachable'         => array( new RuntimeException( 'network down', 503 ), 502, 'provider_unreachable' ),
		);
	}

	#[DataProvider( 'list_provider_error_cases' )]
	public function test_list_branches_handles_provider_error_states( \Throwable $exception, int $expected_status, string $expected_reason ): void {
		$this->grant_capabilities(
			array(
				'manage_options'   => true,
				'install_plugins'  => true,
				'activate_plugins' => true,
			)
		);
		$result = $this->controller_for(
			$this->make_lister_provider(
				on_list: static function () use ( $exception ): RepositoryBranchListResult {
					throw $exception;
				}
			)
		)->dispatch_branch_operation( 'list', self::CREATE_LIST_REQUEST );

		self::assert_operation_refused( $result, $expected_status, $expected_reason );
	}

	public function test_switch_preflight_checks_blockers_subdirectory_and_automatic_to_manual_reset(): void {
		$this->grant_capabilities(
			array(
				'manage_options' => true,
				'update_plugins' => true,
			)
		);
		$stored     = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::AUTOMATIC, subdirectory: 'packages/plugin', revision: 7 );
		$controller = $this->controller_for( $this->make_lister_provider(), $stored );

		foreach ( array(
			'stale'           => array( 6, array( 'branch' => 'develop' ), 409, 'stale' ),
			'same_branch'     => array( 7, array( 'branch' => 'main' ), 400, 'same_branch' ),
			'policy_disabled' => array(
				7,
				array(
					'deployment_policy' => DeploymentPolicy::DISABLED->value,
					'branch'            => 'develop',
				),
				400,
				'policy_disabled',
			),
		) as $label => [ $revision, $extra, $expected_status, $expected_reason ] ) {
			self::assert_operation_refused(
				$controller->dispatch_branch_operation( 'switch_preflight', self::edit_branch_request( $revision, $extra ) ),
				$expected_status,
				$expected_reason,
				$label
			);
		}

		// Valid branch switch from Automatic reports resets_to_manual => true.
		$ready = $controller->dispatch_branch_operation( 'switch_preflight', self::edit_branch_request( 7, array( 'branch' => 'develop' ) ) );
		self::assertTrue( $ready['success'] );
		self::assertSame( 'main', $ready['data']['current_branch'] );
		self::assertSame( 'develop', $ready['data']['target_branch'] );
		self::assertSame( 'abcdef1', $ready['data']['short_commit'] );
		self::assertTrue( $ready['data']['resets_to_manual'] );
		self::assertNotEmpty( $ready['data']['confirm_nonce'] );
		self::assertNotFalse(
			wp_verify_nonce(
				(string) $ready['data']['confirm_nonce'],
				PackageAdminController::branch_switch_confirm_nonce_action( 'plugin', 'example/example.php', 7, 'repo-101', 'develop', 'packages/plugin', self::DEFAULT_COMMIT )
			)
		);

		// Missing subdirectory on target branch via RepositoryPathInspector fails with 400.
		$missing_subdir = $this->controller_for(
			$this->make_lister_provider( on_path: static fn (): bool => false ),
			$stored
		)->dispatch_branch_operation( 'switch_preflight', self::edit_branch_request( 7, array( 'branch' => 'develop' ) ) );
		self::assert_operation_refused( $missing_subdir, 400, 'subdirectory_unavailable' );
	}

	public function test_list_package_branches_binds_stored_repository_identity_and_revision(): void {
		$this->grant_capabilities(
			array(
				'manage_options' => true,
				'update_plugins' => true,
			)
		);
		$controller = $this->controller_for(
			$this->make_lister_provider(),
			$this->stored_plugin( branch: 'main', policy: DeploymentPolicy::MANUAL, revision: 9 )
		);

		$ok = $controller->list_package_branches( 'plugin', 'example/example.php', 9 );
		self::assertTrue( $ok['success'] );
		self::assertSame( array( 'main', 'develop', 'release/1.0' ), $ok['data']['branches'] );
		self::assertSame( 'main', $ok['data']['default_branch'] );

		self::assert_operation_refused( $controller->list_package_branches( 'plugin', 'example/example.php', 8 ), 409, 'stale' );
	}

	public function test_branch_field_view_renders_list_branches_only_when_provider_supports_it_and_no_js_confirm(): void {
		$without_capability = $this->render_branch_field_view( 'main', false );
		self::assertStringContainsString( 'data-ran-booster-branch-lookup', $without_capability );
		self::assertStringNotContainsString( 'data-ran-booster-branch-list', $without_capability );
		self::assertStringNotContainsString( 'data-ran-booster-branch-picker-panel', $without_capability );

		PackageAdminController::record_branch_field_result(
			'edit:plugin',
			array(
				'mode'    => 'list',
				'filter'  => '',
				'success' => true,
				'status'  => 200,
				'data'    => array(
					'branches'       => array( 'main', 'develop' ),
					'default_branch' => 'main',
					'message'        => '',
				),
			)
		);
		$with_capability = $this->render_branch_field_view( 'main', true );
		self::assertStringContainsString( 'data-ran-booster-branch-list', $with_capability );
		self::assertStringContainsString( 'data-ran-booster-branch-option="main"', $with_capability );
		self::assertStringContainsString( 'data-ran-booster-branch-option="develop"', $with_capability );
		self::assertStringContainsString( 'ran-booster-branch-picker__default', $with_capability );

		// No-JS Option B switch confirmation renders inline consent checkbox and Switch branch submit button.
		PackageAdminController::record_branch_field_result(
			'edit:plugin',
			array(
				'mode'    => 'switch_confirm',
				'success' => true,
				'status'  => 200,
				'data'    => array(
					'current_branch'          => 'main',
					'target_branch'           => 'develop',
					'short_commit'            => 'abcdef1',
					'resets_to_manual'        => true,
					'subdirectory_unverified' => false,
				),
			)
		);
		$confirm_html = $this->render_branch_field_view( 'develop', true );
		self::assertStringContainsString( 'data-ran-booster-branch-switch-confirm', $confirm_html );
		self::assertStringContainsString( 'name="ran_booster[confirm_branch_switch]"', $confirm_html );
		self::assertStringContainsString( 'name="ran_booster[confirm_branch_switch_submit]"', $confirm_html );
		self::assertStringContainsString( 'Automatic to Manual', $confirm_html );
	}

	public function test_branch_change_resets_automatic_to_manual_while_subdirectory_only_keeps_automatic(): void {
		$this->grant_capabilities(
			array(
				'manage_options' => true,
				'update_plugins' => true,
			)
		);
		$stored        = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::AUTOMATIC, subdirectory: 'packages/a', revision: 5 );
		$controller    = $this->controller_for( $this->make_lister_provider(), $stored );
		$dashboard     = $this->recording_dashboard();
		$confirm_nonce = wp_create_nonce(
			PackageAdminController::branch_switch_confirm_nonce_action( 'plugin', 'example/example.php', 5, 'repo-101', 'develop', 'packages/a', self::DEFAULT_COMMIT )
		);

		// Branch changed from main -> develop: Automatic resets to Manual.
		self::assertIsString(
			$controller->manage(
				$dashboard,
				'edit-plugin',
				array(
					'file'                          => 'example/example.php',
					'provider'                      => 'gh',
					'repository'                    => 'owner/repo',
					'provider_repository_id'        => 'repo-101',
					'branch'                        => 'develop',
					'subdirectory'                  => 'packages/a',
					'deployment_policy'             => DeploymentPolicy::AUTOMATIC->value,
					'expected_source_revision'      => '5',
					'confirm_branch_switch'         => '1',
					'confirmed_branch'              => 'develop',
					'confirmed_commit'              => self::DEFAULT_COMMIT,
					'confirmed_subdirectory'        => 'packages/a',
					'confirmed_branch_switch_nonce' => $confirm_nonce,
				),
				true
			)
		);
		self::assertCount( 1, $dashboard->posted );
		self::assertSame( 'develop', $dashboard->posted[0]['request']['branch'] );
		self::assertSame( DeploymentPolicy::MANUAL->value, $dashboard->posted[0]['request']['deployment_policy'] );

		// Subdirectory-only edit (same branch main): Automatic stays Automatic.
		self::assertIsString(
			$controller->manage(
				$dashboard,
				'edit-plugin',
				array(
					'file'                   => 'example/example.php',
					'provider'               => 'gh',
					'repository'             => 'owner/repo',
					'provider_repository_id' => 'repo-101',
					'branch'                 => 'main',
					'subdirectory'           => 'packages/b',
					'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				),
				true
			)
		);
		self::assertCount( 2, $dashboard->posted );
		self::assertSame( 'main', $dashboard->posted[1]['request']['branch'] );
		self::assertSame( 'packages/b', $dashboard->posted[1]['request']['subdirectory'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $dashboard->posted[1]['request']['deployment_policy'] );
	}

	public function test_no_js_branch_actions_record_list_select_and_confirm_fail_closed(): void {
		$this->grant_capabilities(
			array(
				'manage_options' => true,
				'update_plugins' => true,
			)
		);
		$controller = $this->controller_for(
			$this->make_lister_provider(),
			$this->stored_plugin( branch: 'main', policy: DeploymentPolicy::AUTOMATIC, revision: 6 )
		);
		$dashboard  = $this->dashboard();

		// No-JS branch_list records bounded list without running package mutation.
		self::assertFalse(
			$controller->manage(
				$dashboard,
				'edit-plugin',
				array(
					'file'                     => 'example/example.php',
					'expected_source_revision' => '6',
					'branch_list'              => '1',
					'branch_filter'            => 'dev',
				),
				true
			)
		);
		$listed = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $listed );
		self::assertSame( 'list', $listed['mode'] );
		self::assertSame( 'dev', $listed['filter'] );
		self::assertTrue( $listed['success'] );
		self::assertSame( array(), $dashboard->messages );

		// No-JS select_branch records selected branch without running package mutation.
		self::assertFalse(
			$controller->manage(
				$dashboard,
				'edit-plugin',
				array(
					'file'          => 'example/example.php',
					'select_branch' => 'develop',
				),
				true
			)
		);
		$selected = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $selected );
		self::assertSame( 'selected', $selected['mode'] );
		self::assertSame( 'develop', $selected['selected_branch'] );
		self::assertSame( array(), $dashboard->messages );

		// No-JS switch_branch runs preflight and shows switch_confirm without running package mutation.
		self::assertFalse(
			$controller->manage(
				$dashboard,
				'edit-plugin',
				array(
					'file'                     => 'example/example.php',
					'expected_source_revision' => '6',
					'branch'                   => 'develop',
					'switch_branch'            => '1',
				),
				true
			)
		);
		$confirm = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $confirm );
		self::assertSame( 'switch_confirm', $confirm['mode'] );
		self::assertTrue( $confirm['data']['resets_to_manual'] );
		self::assertSame( array(), $dashboard->messages );

		// No-JS inline confirm_branch_switch_submit routes through the central verifier:
		// without consent checkbox, manage() fails closed with HTTP 400 and ran_booster_branch_switch_not_confirmed.
		$recording = $this->recording_dashboard();
		self::assertFalse(
			$controller->manage(
				$recording,
				'edit-plugin',
				array(
					'file'                         => 'example/example.php',
					'provider'                     => 'gh',
					'repository'                   => 'owner/repo',
					'branch'                       => 'develop',
					'deployment_policy'            => DeploymentPolicy::AUTOMATIC->value,
					'expected_source_revision'     => '6',
					'confirm_branch_switch_submit' => '1',
				),
				true
			)
		);
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 0, $recording->posted );
		self::assert_last_wp_error_code( $recording, 'ran_booster_branch_switch_not_confirmed' );
		$blocked = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $blocked );
		self::assertSame( 'switch_confirm', $blocked['mode'] );
		self::assertNotEmpty( $blocked['data']['confirmation_error'] );
	}

	public function test_archive_api_v1_provider_is_refused_upfront_in_preflight_and_edit_boundary(): void {
		$this->grant_capabilities(
			array(
				'manage_options' => true,
				'update_plugins' => true,
			)
		);
		$controller = $this->controller_for(
			$this->make_lister_provider( archive_api_version: 1 ),
			$this->stored_plugin( branch: 'main', policy: DeploymentPolicy::MANUAL, revision: 5 )
		);

		// Preflight refuses Archive API v1 upfront and never mints confirm_nonce.
		$preflight = $controller->dispatch_branch_operation( 'switch_preflight', self::edit_branch_request( 5, array( 'branch' => 'develop' ) ) );
		self::assert_operation_refused( $preflight, 400, 'provider_unavailable' );
		self::assertArrayNotHasKey( 'confirm_nonce', $preflight['data'] );

		// Server-side Edit submit also refuses Archive API v1 before deploying or offering consent.
		$dashboard = $this->recording_dashboard();
		self::assertFalse(
			$controller->manage(
				$dashboard,
				'edit-plugin',
				array(
					'file'                     => 'example/example.php',
					'provider'                 => 'gh',
					'repository'               => 'owner/repo',
					'branch'                   => 'develop',
					'deployment_policy'        => DeploymentPolicy::MANUAL->value,
					'expected_source_revision' => '5',
				),
				true
			)
		);
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 0, $dashboard->posted );
		self::assert_last_wp_error_code( $dashboard, 'ran_booster_branch_switch_provider_unavailable' );
	}

	public function test_manage_edit_enforces_signed_commit_bound_confirmation_for_normal_save_and_refuses_moved_head(): void {
		$this->grant_capabilities(
			array(
				'manage_options' => true,
				'update_plugins' => true,
			)
		);
		$commit_a       = str_repeat( 'a', 40 );
		$commit_b       = str_repeat( 'b', 40 );
		$current_commit = $commit_a;
		$stored         = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::AUTOMATIC, subdirectory: 'packages/plugin', revision: 7 );
		$stored->set_adoption_token( AdoptionIdentity::create( 'gh', 'repo-101' ) );
		$controller = $this->controller_for(
			$this->make_lister_provider(
				on_archive: static function () use ( &$current_commit ): PreparedArchive {
					return new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', $current_commit );
				}
			),
			$stored
		);
		$dashboard  = $this->recording_dashboard();

		// 1. Ordinary Save button POST with changed branch and no consent fails closed and deploys nothing.
		$base_input = array(
			'file'                     => 'example/example.php',
			'provider'                 => 'gh',
			'repository'               => 'owner/repo',
			'branch'                   => 'develop',
			'subdirectory'             => 'packages/plugin',
			'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
			'expected_source_revision' => '7',
			'expected_adoption_token'  => AdoptionIdentity::of( $stored ),
		);
		self::assertFalse( $controller->manage( $dashboard, 'edit-plugin', $base_input, true ) );
		self::assertSame( 400, $GLOBALS['ran_booster_test_status_header'] );
		self::assertCount( 0, $dashboard->posted );
		$confirm = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $confirm );
		self::assertSame( 'switch_confirm', $confirm['mode'] );
		self::assertSame( $commit_a, $confirm['data']['commit'] );
		$nonce_a = (string) $confirm['data']['confirm_nonce'];
		self::assertNotEmpty( $nonce_a );

		// 2. If branch HEAD moves between preflight and confirmed submit, switch refuses cleanly and deploys nothing.
		$current_commit = $commit_b;
		self::assertFalse(
			$controller->manage(
				$dashboard,
				'edit-plugin',
				$base_input + array(
					'confirm_branch_switch'         => '1',
					'confirmed_branch'              => 'develop',
					'confirmed_commit'              => $commit_a,
					'confirmed_subdirectory'        => 'packages/plugin',
					'confirmed_branch_switch_nonce' => $nonce_a,
				),
				true
			)
		);
		self::assertCount( 0, $dashboard->posted );
		self::assert_last_wp_error_code( $dashboard, 'ran_booster_branch_switch_commit_moved' );
		$refreshed = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $refreshed );
		self::assertSame( $commit_b, $refreshed['data']['commit'] );
		$nonce_b = (string) $refreshed['data']['confirm_nonce'];

		// 3. Confirming against the current HEAD succeeds, resets Automatic -> Manual, and pins selected_commit.
		$redirect = $controller->manage(
			$dashboard,
			'edit-plugin',
			$base_input + array(
				'confirm_branch_switch'         => '1',
				'confirmed_branch'              => 'develop',
				'confirmed_commit'              => $commit_b,
				'confirmed_subdirectory'        => 'packages/plugin',
				'confirmed_branch_switch_nonce' => $nonce_b,
			),
			true
		);
		self::assertIsString( $redirect );
		self::assertCount( 1, $dashboard->posted );
		self::assertSame( 'develop', $dashboard->posted[0]['request']['branch'] );
		self::assertSame( DeploymentPolicy::MANUAL->value, $dashboard->posted[0]['request']['deployment_policy'] );
		self::assertSame( $commit_b, $dashboard->posted[0]['request']['selected_commit'] );

		// 4. PackageOperation::update_from_saved_package forwards selected_commit from the edit operation.
		$edit_op   = PackageOperation::from_input( 'edit-plugin', $dashboard->posted[0]['request'] );
		$update_op = PackageOperation::update_from_saved_package( $edit_op, $stored );
		self::assertSame( $commit_b, $edit_op->selected_commit );
		self::assertSame( $commit_b, $update_op->selected_commit );
	}

	public function test_managed_edit_branch_operations_enforce_stored_provider_repository_id(): void {
		$this->grant_capabilities(
			array(
				'manage_options' => true,
				'update_plugins' => true,
			)
		);
		$stored               = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::MANUAL, revision: 7 );
		$seen_list_repo_id    = null;
		$seen_archive_repo_id = null;
		$controller           = $this->controller_for(
			$this->make_lister_provider(
				on_list: static function ( RepositoryBranchListRequest $request ) use ( &$seen_list_repo_id ): RepositoryBranchListResult {
					$seen_list_repo_id = $request->repository->provider_repository_id;
					return new RepositoryBranchListResult( array( 'main', 'develop' ), 'main' );
				},
				on_archive: static function ( ArchiveRequest $request ) use ( &$seen_archive_repo_id ): PreparedArchive {
					$seen_archive_repo_id = $request->repository->provider_repository_id;
					return new ExternalFixturePreparedArchive( 'https://example.test/archive.zip', self::DEFAULT_COMMIT );
				}
			),
			$stored
		);

		// Browser-supplied tampered ID is ignored in favor of stored 'repo-101'.
		self::assertTrue( $controller->dispatch_branch_operation( 'list', self::edit_branch_request( 7, array( 'provider_repository_id' => 'repo-tampered' ) ) )['success'] );
		self::assertSame( 'repo-101', $seen_list_repo_id );

		$preflight = $controller->dispatch_branch_operation(
			'switch_preflight',
			self::edit_branch_request(
				7,
				array(
					'provider_repository_id' => 'repo-tampered',
					'branch'                 => 'develop',
				)
			)
		);
		self::assertTrue( $preflight['success'] );
		self::assertSame( 'repo-101', $seen_archive_repo_id );

		// If the provider returns a different repository identity ('repo-999'), a browser-supplied 'repo-999' cannot bypass the stored 'repo-101' identity check.
		$moved_descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-999', false, 'main', null );
		$blocked          = $this->controller_for( $this->make_lister_provider( descriptor: $moved_descriptor ), $stored )
			->dispatch_branch_operation( 'list', self::edit_branch_request( 7, array( 'provider_repository_id' => 'repo-999' ) ) );
		self::assertFalse( $blocked['success'] );
	}

	/** @return array<string, array{0: string, 1: int, 2: string, 3: string}> */
	public static function credential_failure_cases(): array {
		return array(
			'expired'     => array( 'credential_expired', 401, 'credential_expired', 'The selected credential has expired. Replace or update it.' ),
			'rejected'    => array( 'credential_rejected', 401, 'credential_rejected', 'The Git provider rejected the selected credential. Replace or update it.' ),
			'denied'      => array( 'permission_denied', 403, 'access_denied', 'The Git provider denied access. Check credential permissions or repository access.' ),
			'unavailable' => array( 'credential_store_unavailable', 502, 'credential_unavailable', 'Booster could not read the saved credential.' ),
		);
	}

	#[DataProvider( 'credential_failure_cases' )]
	public function test_branch_credential_failures_emit_closed_credential_link_only_when_user_holds_authority(
		string $provider_reason,
		int $expected_status,
		string $expected_reason,
		string $expected_message
	): void {
		$stored     = $this->stored_plugin( 'main', DeploymentPolicy::MANUAL, credential_id: 'cred-42', revision: 7 );
		$descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', 'cred-42' );
		$controller = $this->controller_for(
			$this->make_lister_provider(
				descriptor: $descriptor,
				on_list: static function () use ( $provider_reason, $expected_status ): RepositoryBranchListResult {
					throw new ProviderRequestFailed( new ProviderFailure( $provider_reason, $expected_status ) );
				}
			),
			$stored
		);

		// Authorized (manage_options + activate_plugins): receives closed server-generated URL targeting cred-42.
		$this->grant_capabilities(
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
				'update_plugins'   => true,
			)
		);
		$authorized = $controller->dispatch_branch_operation( 'list', self::edit_branch_request( 7 ) );
		self::assert_operation_refused( $authorized, $expected_status, $expected_reason );
		self::assertSame( $expected_message, $authorized['data']['message'] );
		self::assertStringNotContainsString( '<a ', $authorized['data']['message'] );
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-42',
				'label' => 'Check saved credentials',
			),
			$authorized['data']['credential_link'] ?? null
		);

		// Unauthorized (missing activate_plugins): omits credential_link and never leaks credential ID.
		$this->grant_capabilities(
			array(
				'manage_options'   => true,
				'activate_plugins' => false,
				'update_plugins'   => true,
			)
		);
		$unauthorized = $controller->dispatch_branch_operation( 'list', self::edit_branch_request( 7 ) );
		self::assertFalse( $unauthorized['success'] );
		self::assertSame( $expected_message, $unauthorized['data']['message'] );
		self::assertArrayNotHasKey( 'credential_link', $unauthorized['data'] );
		self::assertStringNotContainsString( 'cred-42', (string) wp_json_encode( $unauthorized ) );
	}

	public function test_branch_credential_failure_targets_public_lookup_credential_when_package_has_none(): void {
		$stored       = $this->stored_plugin( 'main', DeploymentPolicy::MANUAL, credential_id: '', revision: 7 );
		$provider     = new class() implements RepositoryProvider, RepositoryBranchLister, RepositoryBrowser {
			use SuppliesProviderDiagnostics;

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
				unset( $request );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new RuntimeException( 'Unused' );
			}

			public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult {
				unset( $request );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}
		};
		$lookup_store = new class() extends PublicRepositoryLookupProfileStore {
			public function get( string $provider_code ): ?string {
				return 'gh' === $provider_code ? 'public-lookup-9' : null;
			}
		};
		$this->grant_capabilities(
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
				'update_plugins'   => true,
			)
		);
		$result = $this->controller_for( $provider, $stored, $lookup_store )
			->dispatch_branch_operation( 'lookup', self::edit_branch_request( 7, array( 'branch' => 'main' ) ) );

		self::assertFalse( $result['success'] );
		self::assertSame(
			array(
				'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=public-lookup-9',
				'label' => 'Check saved credentials',
			),
			$result['data']['credential_link'] ?? null
		);
	}

	public function test_native_branch_field_view_renders_escaped_credential_link_across_all_three_error_modes_only_with_authority(): void {
		$stored     = $this->stored_plugin( 'main', DeploymentPolicy::MANUAL, credential_id: 'cred-42', revision: 7 );
		$descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', 'cred-42' );
		$reject     = static function (): never {
			throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
		};
		$controller = $this->controller_for(
			$this->make_lister_provider( descriptor: $descriptor, on_list: $reject, on_resolve: $reject ),
			$stored
		);

		$expected_message = 'The Git provider rejected the selected credential. Replace or update it.';
		$expected_anchor  = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials&amp;replace_credential=cred-42">Check saved credentials</a>';

		foreach ( array(
			'lookup'       => array( 'lookup', 'lookup', 'data-ran-booster-branch-lookup-status' ),
			'list'         => array( 'list', 'list', 'data-ran-booster-branch-picker-status' ),
			'switch_error' => array( 'switch_preflight', 'switch_error', 'data-ran-booster-branch-switch-error-message' ),
		) as $label => [ $operation, $mode, $marker ] ) {
			// Authorized: controller produces structured credential_link and native view renders escaped message + anchor.
			$this->grant_capabilities(
				array(
					'manage_options'   => true,
					'activate_plugins' => true,
					'update_plugins'   => true,
				)
			);
			$dispatched = $controller->dispatch_branch_operation( $operation, self::edit_branch_request( 7, array( 'branch' => 'develop' ) ) );
			self::assertFalse( $dispatched['success'], $label );
			$recorded = array(
				'mode'    => $mode,
				'filter'  => '',
				'success' => false,
				'status'  => $dispatched['status'],
				'data'    => $dispatched['data'],
			);
			PackageAdminController::record_branch_field_result( 'edit:plugin', $recorded );
			$authorized_html = $this->render_branch_field_view( 'develop', true );
			self::assertStringContainsString( $marker, $authorized_html, $label );
			self::assertStringContainsString( $expected_message . ' ' . $expected_anchor, $authorized_html, $label );

			// Unauthorized: even if structured credential_link were present in recorded data, view gates on CredentialAuthority::held() and renders plain text only.
			$this->grant_capabilities(
				array(
					'manage_options'   => true,
					'activate_plugins' => false,
					'update_plugins'   => true,
				)
			);
			PackageAdminController::record_branch_field_result( 'edit:plugin', $recorded );
			$unauthorized_html = $this->render_branch_field_view( 'develop', true );
			self::assertStringContainsString( $expected_message, $unauthorized_html, $label );
			self::assertStringNotContainsString( 'Check saved credentials', $unauthorized_html, $label );
			self::assertStringNotContainsString( 'view=credentials', $unauthorized_html, $label );
			self::assertStringNotContainsString( 'cred-42', $unauthorized_html, $label );
		}

		// Non-http(s) URLs in structured data are never emitted as anchors even for authorized users.
		$this->grant_capabilities(
			array(
				'manage_options'   => true,
				'activate_plugins' => true,
				'update_plugins'   => true,
			)
		);
		PackageAdminController::record_branch_field_result(
			'edit:plugin',
			array(
				'mode'    => 'lookup',
				'success' => false,
				'status'  => 401,
				'data'    => array(
					'message'         => $expected_message,
					'credential_link' => array(
						'url'   => 'javascript:alert(1)',
						'label' => 'Check saved credentials',
					),
				),
			)
		);
		$unsafe_url_html = $this->render_branch_field_view( 'develop', true );
		self::assertStringContainsString( $expected_message, $unsafe_url_html );
		self::assertStringNotContainsString( 'javascript:', $unsafe_url_html );
		self::assertStringNotContainsString( 'Check saved credentials', $unsafe_url_html );
	}

	/** @return array<string, array{0: string, 1: array{success: bool, status: int, data: array<string, mixed>}, 2: string, 3: string}> */
	public static function branch_htmx_cases(): array {
		return array(
			'lookup_escapes_message' => array(
				'lookup',
				array(
					'success' => true,
					'status'  => 200,
					'data'    => array(
						'branch'  => 'feat/<img src=x>',
						'message' => 'Branch <script>x</script> verified.',
					),
				),
				'data-ran-booster-branch-ok="1"',
				'<script>',
			),
			'list_escapes_branches'  => array(
				'list',
				array(
					'success' => true,
					'status'  => 200,
					'data'    => array(
						'branches'       => array( 'main', 'fix/"onclick=1' ),
						'default_branch' => 'main',
					),
				),
				'data-ran-booster-branch-count="2"',
				'"onclick=',
			),
		);
	}

	/** @param array{success: bool, status: int, data: array<string, mixed>} $result */
	#[DataProvider( 'branch_htmx_cases' )]
	public function test_render_branch_htmx_response_escapes_payloads( string $operation, array $result, string $expected, string $forbidden ): void {
		$html = PackageAdminController::render_branch_htmx_response( $operation, $result );

		self::assertStringContainsString( $expected, $html );
		self::assertStringNotContainsString( $forbidden, $html );
	}

	public function test_handle_branch_ajax_checks_capability_before_nonce(): void {
		$this->grant_capabilities(
			array(
				'manage_options'  => false,
				'install_plugins' => false,
			)
		);
		$_POST                      = array(
			'context'      => 'create',
			'package_type' => 'plugin',
			'nonce'        => 'invalid-nonce',
		);
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		$controller                 = $this->controller_for( $this->make_lister_provider() );

		ob_start();
		try {
			self::assert_throws(
				RuntimeException::class,
				static fn () => $controller->handle_lookup_branch(),
				'ran_booster_test_wp_die'
			);
		} finally {
			$html = (string) ob_get_clean();
			unset( $_SERVER['HTTP_HX_REQUEST'] );
			$_POST = array();
		}

		self::assertStringContainsString( 'data-ran-booster-branch-reason="forbidden"', $html );
		self::assertStringNotContainsString( 'invalid_nonce', $html );
	}

	public function test_branch_switch_preflight_htmx_renders_mist_transition_card(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$this->grant_capabilities(
			array(
				'manage_options' => true,
				'update_plugins' => true,
			)
		);
		$controller = $this->controller_for(
			$this->make_lister_provider(),
			$this->stored_plugin( branch: 'main', policy: DeploymentPolicy::MANUAL, revision: 7 )
		);

		$response = $controller->process_branch_switch_preflight_htmx_request(
			self::edit_branch_request(
				7,
				array(
					'nonce'  => wp_create_nonce( PackageAdminController::BRANCH_NONCE_ACTION ),
					'branch' => 'develop',
				)
			)
		);

		self::assertSame( 200, $response['status'] );
		self::assertStringContainsString( 'data-ran-booster-dialog-tone="mist"', $response['html'] );
		self::assertStringContainsString( 'data-ran-booster-transition-tone="mist"', $response['html'] );
		self::assertStringContainsString( 'ran-booster-transition-card__connector--arrow', $response['html'] );
		self::assertStringContainsString( '>main<', $response['html'] );
		self::assertStringContainsString( '>develop @ abcdef1<', $response['html'] );
		self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="info"', $response['html'] );
		self::assertStringNotContainsString( 'ran-booster-button--caution', $response['html'] );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Recording test collaborator stays beside the tests that exercise it.
final class RecordingBranchToolsDashboard extends Dashboard {
	/** @var list<array{action: string, request: array<string, mixed>}> */
	public array $posted = array();

	/** @var list<mixed> */
	public array $recorded_messages = array();

	/** @param array<string, mixed> $request */
	public function post_package_operation( string $action, array $request ): string {
		$this->posted[] = array(
			'action'  => $action,
			'request' => $request,
		);
		return 'https://example.test/wp-admin/admin.php?ran_booster_result=edit-installed';
	}

	public function add_message( $message ): void {
		$this->recorded_messages[] = $message;
	}
}
