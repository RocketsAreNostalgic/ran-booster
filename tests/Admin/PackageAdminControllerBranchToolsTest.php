<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/PackageOperationWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageOperationGlobalWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderProfileAdminControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';

use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\Admin\PackageRepositoryRequestResolver;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\PackageSourceGate;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderFailure;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\ProviderRequestFailed;
use RAN\RepositoryProvider\RepositoryBranchLister;
use RAN\RepositoryProvider\RepositoryBranchListRequest;
use RAN\RepositoryProvider\RepositoryBranchListResult;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryPathInspector;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\RepositoryProvider\RepositoryReference;
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RuntimeException;

final class PackageAdminControllerBranchToolsTest extends TestCase {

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
		( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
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
		( new \ReflectionProperty( PackageSourceGate::class, 'logged_unreadable' ) )->setValue( null, array() );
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
	 */
	private function make_lister_provider(
		?RepositoryDescriptor $descriptor = null,
		?\Closure $on_list = null,
		?\Closure $on_archive = null,
		?\Closure $on_path = null
	): RepositoryProvider&RepositoryBranchLister&RepositoryPathInspector {
		$descriptor ??= new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', null );

		return new class( $descriptor, $on_list, $on_archive, $on_path ) implements RepositoryProvider, RepositoryBranchLister, RepositoryPathInspector {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			/**
			 * @param (\Closure(RepositoryBranchListRequest): RepositoryBranchListResult)|null $on_list
			 * @param (\Closure(ArchiveRequest): PreparedArchive)|null                         $on_archive
			 * @param (\Closure(RepositoryReference, string, string): bool)|null               $on_path
			 */
			public function __construct(
				private RepositoryDescriptor $descriptor,
				private ?\Closure $on_list,
				private ?\Closure $on_archive,
				private ?\Closure $on_path
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				return $this->descriptor;
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				if ( null !== $this->on_archive ) {
					return ( $this->on_archive )( $request );
				}
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive(
					'https://example.test/archive.zip',
					'abcdef1234567890abcdef1234567890abcdef12'
				);
			}

			public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult {
				if ( null !== $this->on_list ) {
					return ( $this->on_list )( $request );
				}
				return new RepositoryBranchListResult( array( 'main', 'develop', 'release/1.0' ), 'main' );
			}

			public function repository_path_exists( RepositoryReference $repository, string $ref, string $path ): bool {
				if ( null !== $this->on_path ) {
					return ( $this->on_path )( $repository, $ref, $path );
				}
				return true;
			}
		};
	}

	private function make_basic_provider(): RepositoryProvider {
		$descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', null );
		return new class( $descriptor ) implements RepositoryProvider {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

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
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive(
					'https://example.test/archive.zip',
					'abcdef1234567890abcdef1234567890abcdef12'
				);
			}
		};
	}

	private function controller_for( RepositoryProvider $provider, ?Plugin $stored = null ): PackageAdminController {
		$registry = new ProviderRegistry( array( $provider ) );
		return new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $registry ),
			plugins: $this->plugin_repository( $stored ),
			providers: $registry
		);
	}

	public function test_list_branches_requires_capability_credential_authority_and_provider_support(): void {
		$controller = $this->controller_for( $this->make_basic_provider() );

		// Missing install_plugins capability fails closed with 403.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'  => true,
			'install_plugins' => false,
		);
		$denied                                   = $controller->dispatch_branch_operation(
			'list',
			array(
				'context'      => 'create',
				'package_type' => 'plugin',
				'provider'     => 'gh',
				'repository'   => 'owner/repo',
			)
		);
		self::assertFalse( $denied['success'] );
		self::assertSame( 403, $denied['status'] );
		self::assertSame( 'forbidden', $denied['data']['reason'] );

		// Choosing a saved credential without activate_plugins (CredentialAuthority) fails closed with 403.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'install_plugins'  => true,
			'activate_plugins' => false,
		);
		$no_cred_auth                             = $controller->dispatch_branch_operation(
			'list',
			array(
				'context'       => 'create',
				'package_type'  => 'plugin',
				'provider'      => 'gh',
				'repository'    => 'owner/repo',
				'credential_id' => 'cred-1',
			)
		);
		self::assertFalse( $no_cred_auth['success'] );
		self::assertSame( 403, $no_cred_auth['status'] );
		self::assertSame( 'credential_authority_missing', $no_cred_auth['data']['reason'] );

		// Provider without RepositoryBranchLister returns 501 unsupported_capability.
		$unsupported = $controller->dispatch_branch_operation(
			'list',
			array(
				'context'      => 'create',
				'package_type' => 'plugin',
				'provider'     => 'gh',
				'repository'   => 'owner/repo',
			)
		);
		self::assertFalse( $unsupported['success'] );
		self::assertSame( 501, $unsupported['status'] );
		self::assertSame( 'unsupported_capability', $unsupported['data']['reason'] );
	}

	public function test_list_branches_handles_partial_reasons_and_provider_error_states(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'install_plugins'  => true,
			'activate_plugins' => true,
		);

		foreach ( array(
			RepositoryBranchListResult::LIMIT         => 'first part',
			RepositoryBranchListResult::RATE_LIMIT    => 'rate limit',
			RepositoryBranchListResult::AUTHORIZATION => 'access to remaining pages',
			RepositoryBranchListResult::PROVIDER      => 'stopped returning pages',
		) as $reason => $expected_fragment ) {
			$controller = $this->controller_for(
				$this->make_lister_provider(
					on_list: static fn (): RepositoryBranchListResult => new RepositoryBranchListResult( array( 'main' ), 'main', $reason )
				)
			);
			$result     = $controller->dispatch_branch_operation(
				'list',
				array(
					'context'      => 'create',
					'package_type' => 'plugin',
					'provider'     => 'gh',
					'repository'   => 'owner/repo',
				)
			);
			self::assertTrue( $result['success'] );
			self::assertTrue( $result['data']['partial'] );
			self::assertSame( $reason, $result['data']['partial_reason'] );
			self::assertStringContainsString( $expected_fragment, (string) $result['data']['message'] );
		}

		foreach ( array(
			array( new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) ), 401, 'credential_rejected' ),
			array( new ProviderRequestFailed( new ProviderFailure( 'credential_expired', 401 ) ), 401, 'credential_expired' ),
			array( new ProviderRequestFailed( new ProviderFailure( 'repository_not_found_or_no_access', 404 ) ), 404, 'not_found' ),
			array( new ProviderRequestFailed( new ProviderFailure( 'rate_limited', 429, 300 ) ), 429, 'lookup_rate_limited' ),
			array( new RuntimeException( 'network down', 503 ), 502, 'provider_unreachable' ),
		) as $case ) {
			[ $exception, $expected_status, $expected_reason ] = $case;
			$controller                                        = $this->controller_for(
				$this->make_lister_provider(
					on_list: static function () use ( $exception ): RepositoryBranchListResult {
						throw $exception;
					}
				)
			);
			$result = $controller->dispatch_branch_operation(
				'list',
				array(
					'context'      => 'create',
					'package_type' => 'plugin',
					'provider'     => 'gh',
					'repository'   => 'owner/repo',
				)
			);
			self::assertFalse( $result['success'] );
			self::assertSame( $expected_status, $result['status'] );
			self::assertSame( $expected_reason, $result['data']['reason'] );
		}
	}

	public function test_switch_preflight_checks_blockers_subdirectory_and_automatic_to_manual_reset(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);

		$stored     = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::AUTOMATIC, subdirectory: 'packages/plugin', revision: 7 );
		$controller = $this->controller_for( $this->make_lister_provider(), $stored );

		// Stale revision fails closed with 409.
		$stale = $controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '6',
				'branch'                   => 'develop',
			)
		);
		self::assertFalse( $stale['success'] );
		self::assertSame( 409, $stale['status'] );
		self::assertSame( 'stale', $stale['data']['reason'] );

		// Same branch refuses with 400.
		$same = $controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'branch'                   => 'main',
			)
		);
		self::assertFalse( $same['success'] );
		self::assertSame( 400, $same['status'] );
		self::assertSame( 'same_branch', $same['data']['reason'] );

		// Disabled policy refuses before provider lookup.
		$disabled = $controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'deployment_policy'        => DeploymentPolicy::DISABLED->value,
				'branch'                   => 'develop',
			)
		);
		self::assertFalse( $disabled['success'] );
		self::assertSame( 400, $disabled['status'] );
		self::assertSame( 'policy_disabled', $disabled['data']['reason'] );

		// Valid branch switch from Automatic reports resets_to_manual => true.
		$ready = $controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'branch'                   => 'develop',
			)
		);
		self::assertTrue( $ready['success'] );
		self::assertSame( 'main', $ready['data']['current_branch'] );
		self::assertSame( 'develop', $ready['data']['target_branch'] );
		self::assertSame( 'abcdef1', $ready['data']['short_commit'] );
		self::assertTrue( $ready['data']['resets_to_manual'] );

		// Missing subdirectory on target branch via RepositoryPathInspector fails with 400.
		$missing_subdir_controller = $this->controller_for(
			$this->make_lister_provider( on_path: static fn (): bool => false ),
			$stored
		);
		$missing_subdir            = $missing_subdir_controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'branch'                   => 'develop',
			)
		);
		self::assertFalse( $missing_subdir['success'] );
		self::assertSame( 400, $missing_subdir['status'] );
		self::assertSame( 'subdirectory_unavailable', $missing_subdir['data']['reason'] );
	}

	public function test_list_package_branches_binds_stored_repository_identity_and_revision(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$stored                                   = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::MANUAL, revision: 9 );
		$controller                               = $this->controller_for( $this->make_lister_provider(), $stored );

		$ok = $controller->list_package_branches( 'plugin', 'example/example.php', 9 );
		self::assertTrue( $ok['success'] );
		self::assertSame( array( 'main', 'develop', 'release/1.0' ), $ok['data']['branches'] );
		self::assertSame( 'main', $ok['data']['default_branch'] );

		$stale = $controller->list_package_branches( 'plugin', 'example/example.php', 8 );
		self::assertFalse( $stale['success'] );
		self::assertSame( 409, $stale['status'] );
		self::assertSame( 'stale', $stale['data']['reason'] );
	}

	public function test_branch_field_view_renders_list_branches_only_when_provider_supports_it_and_no_js_confirm(): void {
		$branch_value             = 'main';
		$saved_branch_value       = 'main';
		$show_branch_operations   = true;
		$package_source_mode      = 'edit';
		$package_field_layout     = 'grid';
		$package_field_form       = 'ran-booster-package-edit-form';
		$provider_code            = 'gh';
		$selected_provider_option = array(
			'code'          => 'gh',
			'list_branches' => false,
		);
		$provider_options         = array( $selected_provider_option );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/branch.php';
		$without_capability = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-branch-lookup', $without_capability );
		self::assertStringNotContainsString( 'data-ran-booster-branch-list', $without_capability );
		self::assertStringNotContainsString( 'data-ran-booster-branch-picker-panel', $without_capability );

		$selected_provider_option['list_branches'] = true;
		$provider_options                          = array( $selected_provider_option );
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

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/branch.php';
		$with_capability = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-branch-list', $with_capability );
		self::assertStringContainsString( 'data-ran-booster-branch-option="main"', $with_capability );
		self::assertStringContainsString( 'data-ran-booster-branch-option="develop"', $with_capability );
		self::assertStringContainsString( 'ran-booster-branch-picker__default', $with_capability );

		// No-JS Option B switch confirmation renders inline consent checkbox and Switch branch submit button.
		$branch_value = 'develop';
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

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/fields/branch.php';
		$confirm_html = (string) ob_get_clean();

		self::assertStringContainsString( 'data-ran-booster-branch-switch-confirm', $confirm_html );
		self::assertStringContainsString( 'name="ran_booster[confirm_branch_switch]"', $confirm_html );
		self::assertStringContainsString( 'name="ran_booster[confirm_branch_switch_submit]"', $confirm_html );
		self::assertStringContainsString( 'Automatic to Manual', $confirm_html );
	}

	public function test_branch_change_resets_automatic_to_manual_while_subdirectory_only_keeps_automatic(): void {
		$stored     = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::AUTOMATIC, subdirectory: 'packages/a', revision: 5 );
		$descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', null );
		$webhook_p  = new class( $descriptor ) implements RepositoryProvider, \RAN\RepositoryProvider\WebhookNormalizer {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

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
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive( 'https://example.test/archive.zip', str_repeat( 'a', 40 ) );
			}

			public function get_webhook_policy(): \RAN\RepositoryProvider\ProviderWebhookPolicy {
				return new \RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy( ProviderCode::parse( 'gh' ) );
			}

			public function diagnose_webhook_readiness(): \RAN\RepositoryProvider\ProviderDiagnosticResult {
				throw new RuntimeException( 'Unused in test.' );
			}

			public function normalize_webhook( \RAN\RepositoryProvider\WebhookRequest $request ): \RAN\RepositoryProvider\WebhookEnvelope {
				unset( $request );
				throw new RuntimeException( 'Unused in test.' );
			}
		};
		$controller = $this->controller_for( $webhook_p, $stored );
		$dashboard  = ( new \ReflectionClass( \RAN\Dashboard::class ) )->newInstanceWithoutConstructor();
		$resolve    = new \ReflectionMethod( PackageAdminController::class, 'resolve' );

		// Branch changed from main -> develop: Automatic resets to Manual.
		$switched = $resolve->invoke(
			$controller,
			$dashboard,
			'edit-plugin',
			array(
				'provider'               => 'gh',
				'repository'             => 'owner/repo',
				'provider_repository_id' => 'repo-101',
				'branch'                 => 'develop',
				'subdirectory'           => 'packages/a',
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			),
			$stored
		);
		self::assertIsArray( $switched );
		self::assertSame( 'develop', $switched['branch'] );
		self::assertSame( DeploymentPolicy::MANUAL->value, $switched['deployment_policy'] );

		// Subdirectory-only edit (same branch main): Automatic stays Automatic.
		$sub_only = $resolve->invoke(
			$controller,
			$dashboard,
			'edit-plugin',
			array(
				'provider'               => 'gh',
				'repository'             => 'owner/repo',
				'provider_repository_id' => 'repo-101',
				'branch'                 => 'main',
				'subdirectory'           => 'packages/b',
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			),
			$stored
		);
		self::assertIsArray( $sub_only );
		self::assertSame( 'main', $sub_only['branch'] );
		self::assertSame( 'packages/b', $sub_only['subdirectory'] );
		self::assertSame( DeploymentPolicy::AUTOMATIC->value, $sub_only['deployment_policy'] );
	}

	public function test_no_js_branch_actions_record_list_select_and_confirm_fail_closed(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$stored                                   = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::AUTOMATIC, revision: 6 );
		$controller                               = $this->controller_for( $this->make_lister_provider(), $stored );
		$handler                                  = new \ReflectionMethod( PackageAdminController::class, 'handle_no_js_branch_action' );

		// No-JS branch_list records bounded list.
		self::assertTrue(
			$handler->invoke(
				$controller,
				'edit',
				'plugin',
				array(
					'file'                     => 'example/example.php',
					'expected_source_revision' => '6',
					'branch_list'              => '1',
					'branch_filter'            => 'dev',
				)
			)
		);
		$listed = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $listed );
		self::assertSame( 'list', $listed['mode'] );
		self::assertSame( 'dev', $listed['filter'] );
		self::assertTrue( $listed['success'] );

		// No-JS select_branch records selected branch.
		self::assertTrue(
			$handler->invoke(
				$controller,
				'edit',
				'plugin',
				array(
					'select_branch' => 'develop',
				)
			)
		);
		$selected = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $selected );
		self::assertSame( 'selected', $selected['mode'] );
		self::assertSame( 'develop', $selected['selected_branch'] );

		// No-JS switch_branch runs preflight and shows switch_confirm.
		self::assertTrue(
			$handler->invoke(
				$controller,
				'edit',
				'plugin',
				array(
					'file'                     => 'example/example.php',
					'expected_source_revision' => '6',
					'branch'                   => 'develop',
					'switch_branch'            => '1',
				)
			)
		);
		$confirm = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $confirm );
		self::assertSame( 'switch_confirm', $confirm['mode'] );
		self::assertTrue( $confirm['data']['resets_to_manual'] );

		// Submitting confirm_branch_switch_submit WITHOUT checkbox fails closed (returns true to stay on form).
		self::assertTrue(
			$handler->invoke(
				$controller,
				'edit',
				'plugin',
				array(
					'file'                         => 'example/example.php',
					'expected_source_revision'     => '6',
					'branch'                       => 'develop',
					'confirm_branch_switch_submit' => '1',
				)
			)
		);
		$blocked = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $blocked );
		self::assertSame( 'switch_confirm', $blocked['mode'] );
		self::assertNotEmpty( $blocked['data']['confirmation_error'] );

		// Submitting confirm_branch_switch_submit WITH confirm_branch_switch=1 proceeds (returns false).
		self::assertFalse(
			$handler->invoke(
				$controller,
				'edit',
				'plugin',
				array(
					'file'                         => 'example/example.php',
					'expected_source_revision'     => '6',
					'branch'                       => 'develop',
					'confirm_branch_switch_submit' => '1',
					'confirm_branch_switch'        => '1',
				)
			)
		);
	}
}
