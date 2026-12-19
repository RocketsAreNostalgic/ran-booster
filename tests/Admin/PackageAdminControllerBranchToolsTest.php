<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once dirname( __DIR__ ) . '/WordPress/ReleaseRecheckWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\PackageRepositoryRequestResolver;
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
		int $revision = 4,
		string $version = '1.0.0'
	): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'        => 'Example',
				'PluginURI'   => '',
				'Version'     => $version,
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
		?\Closure $on_path = null,
		int $archive_api_version = 2
	): RepositoryProvider&RepositoryBranchLister&RepositoryPathInspector&\RAN\RepositoryProvider\WebhookNormalizer {
		$descriptor ??= new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', null );

		return new class( $descriptor, $on_list, $on_archive, $on_path, $archive_api_version ) implements RepositoryProvider, RepositoryBranchLister, RepositoryPathInspector, \RAN\RepositoryProvider\WebhookNormalizer {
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
				private ?\Closure $on_path,
				private int $archive_api_version
			) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: $this->archive_api_version );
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
		self::assertNotEmpty( $ready['data']['confirm_nonce'] );
		self::assertNotFalse(
			wp_verify_nonce(
				(string) $ready['data']['confirm_nonce'],
				PackageAdminController::branch_switch_confirm_nonce_action(
					'plugin',
					'example/example.php',
					7,
					'repo-101',
					'develop',
					'packages/plugin',
					'abcdef1234567890abcdef1234567890abcdef12'
				)
			)
		);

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

		// No-JS inline confirm_branch_switch_submit routes through the central verifier:
		// without consent checkbox, manage() fails closed with HTTP 400 and ran_booster_branch_switch_not_confirmed.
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
				)
			)
		);
		$dashboard = new class() extends \RAN\Dashboard {
			/** @var list<array{action: string, request: array<string, mixed>}> */
			public array $posted = array();
			/** @var list<mixed> */
			public array $recorded_messages = array();

			public function __construct() {
			}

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
		};
		self::assertFalse(
			$controller->manage(
				$dashboard,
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
		self::assertCount( 0, $dashboard->posted );
		$last_msg = end( $dashboard->recorded_messages );
		self::assertInstanceOf( \WP_Error::class, $last_msg );
		self::assertSame( 'ran_booster_branch_switch_not_confirmed', $last_msg->get_error_code() );
		$blocked = PackageAdminController::take_branch_field_result( 'edit:plugin' );
		self::assertIsArray( $blocked );
		self::assertSame( 'switch_confirm', $blocked['mode'] );
		self::assertNotEmpty( $blocked['data']['confirmation_error'] );
	}

	public function test_archive_api_v1_provider_is_refused_upfront_in_preflight_and_edit_boundary(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$stored                                   = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::MANUAL, revision: 5 );
		$provider                                 = $this->make_lister_provider( archive_api_version: 1 );
		$controller                               = $this->controller_for( $provider, $stored );

		// Preflight refuses Archive API v1 upfront and never mints confirm_nonce.
		$preflight = $controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '5',
				'branch'                   => 'develop',
			)
		);
		self::assertFalse( $preflight['success'] );
		self::assertSame( 400, $preflight['status'] );
		self::assertSame( 'provider_unavailable', $preflight['data']['reason'] );
		self::assertArrayNotHasKey( 'confirm_nonce', $preflight['data'] );

		// Server-side Edit submit also refuses Archive API v1 before deploying or offering consent.
		$dashboard = new class() extends \RAN\Dashboard {
			/** @var list<array{action: string, request: array<string, mixed>}> */
			public array $posted = array();
			/** @var list<mixed> */
			public array $recorded_messages = array();

			public function __construct() {
			}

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
		};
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
		$last_msg = end( $dashboard->recorded_messages );
		self::assertInstanceOf( \WP_Error::class, $last_msg );
		self::assertSame( 'ran_booster_branch_switch_provider_unavailable', $last_msg->get_error_code() );
	}

	public function test_manage_edit_enforces_signed_commit_bound_confirmation_for_normal_save_and_refuses_moved_head(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$commit_a                                 = str_repeat( 'a', 40 );
		$commit_b                                 = str_repeat( 'b', 40 );
		$current_commit                           = $commit_a;
		$stored                                   = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::AUTOMATIC, subdirectory: 'packages/plugin', revision: 7 );
		$stored->set_adoption_token( \RAN\AdoptionIdentity::create( 'gh', 'repo-101' ) );
		$provider   = $this->make_lister_provider(
			on_archive: static function () use ( &$current_commit ): PreparedArchive {
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive(
					'https://example.test/archive.zip',
					$current_commit
				);
			}
		);
		$controller = $this->controller_for( $provider, $stored );
		$dashboard  = new class() extends \RAN\Dashboard {
			/** @var list<array{action: string, request: array<string, mixed>}> */
			public array $posted = array();
			/** @var list<mixed> */
			public array $recorded_messages = array();

			public function __construct() {
			}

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
		};

		// 1. Ordinary Save button POST with changed branch and no consent fails closed and deploys nothing.
		$base_input = array(
			'file'                     => 'example/example.php',
			'provider'                 => 'gh',
			'repository'               => 'owner/repo',
			'branch'                   => 'develop',
			'subdirectory'             => 'packages/plugin',
			'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
			'expected_source_revision' => '7',
			'expected_adoption_token'  => \RAN\AdoptionIdentity::of( $stored ),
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
		$last_error = end( $dashboard->recorded_messages );
		self::assertInstanceOf( \WP_Error::class, $last_error );
		self::assertSame( 'ran_booster_branch_switch_commit_moved', $last_error->get_error_code() );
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
		$edit_op   = \RAN\PackageOperation::from_input( 'edit-plugin', $dashboard->posted[0]['request'] );
		$update_op = \RAN\PackageOperation::update_from_saved_package( $edit_op, $stored );
		self::assertSame( $commit_b, $edit_op->selected_commit );
		self::assertSame( $commit_b, $update_op->selected_commit );
	}

	public function test_managed_edit_branch_operations_enforce_stored_provider_repository_id(): void {
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
		);
		$stored                                   = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::MANUAL, revision: 7 );
		$seen_list_repo_id                        = null;
		$seen_archive_repo_id                     = null;
		$provider                                 = $this->make_lister_provider(
			on_list: static function ( RepositoryBranchListRequest $request ) use ( &$seen_list_repo_id ): RepositoryBranchListResult {
				$seen_list_repo_id = $request->repository->provider_repository_id;
				return new RepositoryBranchListResult( array( 'main', 'develop' ), 'main' );
			},
			on_archive: static function ( ArchiveRequest $request ) use ( &$seen_archive_repo_id ): PreparedArchive {
				$seen_archive_repo_id = $request->repository->provider_repository_id;
				return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive(
					'https://example.test/archive.zip',
					'abcdef1234567890abcdef1234567890abcdef12'
				);
			}
		);
		$controller                               = $this->controller_for( $provider, $stored );

		// Browser-supplied tampered ID is ignored in favor of stored 'repo-101'.
		$listed = $controller->dispatch_branch_operation(
			'list',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'provider_repository_id'   => 'repo-tampered',
			)
		);
		self::assertTrue( $listed['success'] );
		self::assertSame( 'repo-101', $seen_list_repo_id );

		$preflight = $controller->dispatch_branch_operation(
			'switch_preflight',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'provider_repository_id'   => 'repo-tampered',
				'branch'                   => 'develop',
			)
		);
		self::assertTrue( $preflight['success'] );
		self::assertSame( 'repo-101', $seen_archive_repo_id );

		// If the provider returns a different repository identity ('repo-999'), a browser-supplied 'repo-999' cannot bypass the stored 'repo-101' identity check.
		$moved_descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-999', false, 'main', null );
		$moved_controller = $this->controller_for( $this->make_lister_provider( descriptor: $moved_descriptor ), $stored );
		$blocked          = $moved_controller->dispatch_branch_operation(
			'list',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'provider_repository_id'   => 'repo-999',
			)
		);
		self::assertFalse( $blocked['success'] );
	}

	public function test_branch_credential_failures_emit_closed_credential_link_only_when_user_holds_authority(): void {
		$stored = $this->stored_plugin( 'main', DeploymentPolicy::MANUAL, credential_id: 'cred-42', revision: 7 );

		$cases = array(
			'expired'     => array( 'credential_expired', 401, 'credential_expired', 'The selected credential has expired. Replace or update it.' ),
			'rejected'    => array( 'credential_rejected', 401, 'credential_rejected', 'The Git provider rejected the selected credential. Replace or update it.' ),
			'denied'      => array( 'permission_denied', 403, 'access_denied', 'The Git provider denied access. Check credential permissions or repository access.' ),
			'unavailable' => array( 'credential_store_unavailable', 502, 'credential_unavailable', 'Booster could not read the saved credential.' ),
		);

		$descriptor = new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/repo', 'repo', 'repo-101', false, 'main', 'cred-42' );

		foreach ( $cases as $label => [$provider_reason, $expected_status, $expected_reason, $expected_message] ) {
			$provider   = $this->make_lister_provider(
				descriptor: $descriptor,
				on_list: static function () use ( $provider_reason, $expected_status ): RepositoryBranchListResult {
					throw new ProviderRequestFailed( new ProviderFailure( $provider_reason, $expected_status ) );
				}
			);
			$controller = $this->controller_for( $provider, $stored );

			// Authorized (manage_options + activate_plugins): receives closed server-generated URL targeting cred-42.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => true,
				'update_plugins'   => true,
			);

			$authorized = $controller->dispatch_branch_operation(
				'list',
				array(
					'context'                  => 'edit',
					'package_type'             => 'plugin',
					'file'                     => 'example/example.php',
					'expected_source_revision' => '7',
				)
			);
			self::assertFalse( $authorized['success'], $label );
			self::assertSame( $expected_status, $authorized['status'], $label );
			self::assertSame( $expected_reason, $authorized['data']['reason'], $label );
			self::assertSame( $expected_message, $authorized['data']['message'], $label );
			self::assertStringNotContainsString( '<a ', $authorized['data']['message'], $label );
			self::assertSame(
				array(
					'url'   => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred-42',
					'label' => 'Check saved credentials',
				),
				$authorized['data']['credential_link'] ?? null,
				$label
			);

			// Unauthorized (missing activate_plugins): omits credential_link and never leaks credential ID.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
				'update_plugins'   => true,
			);

			$unauthorized = $controller->dispatch_branch_operation(
				'list',
				array(
					'context'                  => 'edit',
					'package_type'             => 'plugin',
					'file'                     => 'example/example.php',
					'expected_source_revision' => '7',
				)
			);
			self::assertFalse( $unauthorized['success'], $label );
			self::assertSame( $expected_message, $unauthorized['data']['message'], $label );
			self::assertArrayNotHasKey( 'credential_link', $unauthorized['data'], $label );
			self::assertStringNotContainsString( 'cred-42', (string) wp_json_encode( $unauthorized ), $label );
		}
	}

	public function test_branch_credential_failure_targets_public_lookup_credential_when_package_has_none(): void {
		$stored       = $this->stored_plugin( 'main', DeploymentPolicy::MANUAL, credential_id: '', revision: 7 );
		$provider     = new class() implements \RAN\RepositoryProvider\RepositoryProvider, \RAN\RepositoryProvider\RepositoryBranchLister, \RAN\RepositoryProvider\RepositoryBrowser {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}

			public function get_public_repository_browse_metadata(): \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata {
				return new \RAN\RepositoryProvider\PublicRepositoryBrowseMetadata( true );
			}

			public function browse_repositories( \RAN\RepositoryProvider\RepositoryBrowseRequest $request ): \RAN\RepositoryProvider\RepositoryBrowseResult {
				unset( $request );
				return new \RAN\RepositoryProvider\RepositoryBrowseResult( array() );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new RuntimeException( 'Unused' );
			}

			public function cleanup_archive( PreparedArchive $archive ): void {
				unset( $archive );
			}

			public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult {
				unset( $request );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}
		};
		$lookup_store = new class() extends \RAN\Settings\PublicRepositoryLookupProfileStore {
			public function get( string $provider_code ): ?string {
				return 'gh' === $provider_code ? 'public-lookup-9' : null;
			}
		};
		$registry     = new ProviderRegistry( array( $provider ) );
		$controller   = new PackageAdminController(
			repositories: new PackageRepositoryRequestResolver( $registry ),
			plugins: $this->plugin_repository( $stored ),
			providers: $registry,
			public_lookup_profiles: $lookup_store
		);

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
			'update_plugins'   => true,
		);

		$result = $controller->dispatch_branch_operation(
			'lookup',
			array(
				'context'                  => 'edit',
				'package_type'             => 'plugin',
				'file'                     => 'example/example.php',
				'expected_source_revision' => '7',
				'branch'                   => 'main',
			)
		);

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
		$provider   = new class( $descriptor ) implements RepositoryProvider, \RAN\RepositoryProvider\RepositoryBranchLister {
			use \RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

			public function __construct( private RepositoryDescriptor $descriptor ) {
			}

			public function get_metadata(): ProviderMetadata {
				return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 );
			}

			public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
				unset( $request );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}

			public function prepare_archive( ArchiveRequest $request ): PreparedArchive {
				unset( $request );
				throw new RuntimeException( 'Unused' );
			}

			public function cleanup_archive( PreparedArchive $archive ): void {
				unset( $archive );
			}

			public function list_branches( RepositoryBranchListRequest $request ): RepositoryBranchListResult {
				unset( $request );
				unset( $this->descriptor );
				throw new ProviderRequestFailed( new ProviderFailure( 'credential_rejected', 401 ) );
			}
		};
		$controller = $this->controller_for( $provider, $stored );

		$render_view = static function (): string {
			$branch_value             = 'develop';
			$saved_branch_value       = 'main';
			$show_branch_operations   = true;
			$package_source_mode      = 'edit';
			$package_field_layout     = 'grid';
			$package_field_form       = 'ran-booster-package-edit-form';
			$provider_code            = 'gh';
			$selected_provider_option = array(
				'code'          => 'gh',
				'list_branches' => true,
			);
			$provider_options         = array( $selected_provider_option );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/packages/fields/branch.php';
			return (string) ob_get_clean();
		};

		$modes = array(
			'lookup'       => array( 'lookup', 'lookup', 'data-ran-booster-branch-lookup-status' ),
			'list'         => array( 'list', 'list', 'data-ran-booster-branch-picker-status' ),
			'switch_error' => array( 'switch_preflight', 'switch_error', 'data-ran-booster-branch-switch-error-message' ),
		);

		$expected_message = 'The Git provider rejected the selected credential. Replace or update it.';
		$expected_anchor  = '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=gh&amp;view=credentials&amp;replace_credential=cred-42">Check saved credentials</a>';

		foreach ( $modes as $label => [$operation, $mode, $marker] ) {
			// Authorized: controller produces structured credential_link and native view renders escaped message + anchor.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => true,
				'update_plugins'   => true,
			);

			$dispatched = $controller->dispatch_branch_operation(
				$operation,
				array(
					'context'                  => 'edit',
					'package_type'             => 'plugin',
					'file'                     => 'example/example.php',
					'expected_source_revision' => '7',
					'branch'                   => 'develop',
				)
			);
			self::assertFalse( $dispatched['success'], $label );
			PackageAdminController::record_branch_field_result(
				'edit:plugin',
				array(
					'mode'    => $mode,
					'filter'  => '',
					'success' => $dispatched['success'],
					'status'  => $dispatched['status'],
					'data'    => $dispatched['data'],
				)
			);
			$authorized_html = $render_view();
			self::assertStringContainsString( $marker, $authorized_html, $label );
			self::assertStringContainsString( $expected_message . ' ' . $expected_anchor, $authorized_html, $label );

			// Unauthorized: even if structured credential_link were present in recorded data, view gates on CredentialAuthority::held() and renders plain text only.
			$GLOBALS['ran_booster_test_capabilities'] = array(
				'manage_options'   => true,
				'activate_plugins' => false,
				'update_plugins'   => true,
			);
			PackageAdminController::record_branch_field_result(
				'edit:plugin',
				array(
					'mode'    => $mode,
					'filter'  => '',
					'success' => false,
					'status'  => 401,
					'data'    => $dispatched['data'],
				)
			);
			$unauthorized_html = $render_view();
			self::assertStringContainsString( $expected_message, $unauthorized_html, $label );
			self::assertStringNotContainsString( 'Check saved credentials', $unauthorized_html, $label );
			self::assertStringNotContainsString( 'view=credentials', $unauthorized_html, $label );
			self::assertStringNotContainsString( 'cred-42', $unauthorized_html, $label );
		}

		// Non-http(s) URLs in structured data are never emitted as anchors even for authorized users.
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'   => true,
			'activate_plugins' => true,
			'update_plugins'   => true,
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
		$unsafe_url_html = $render_view();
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
		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options'  => false,
			'install_plugins' => false,
		);
		$_POST                                    = array(
			'context'      => 'create',
			'package_type' => 'plugin',
			'nonce'        => 'invalid-nonce',
		);
		$_SERVER['HTTP_HX_REQUEST']               = 'true';
		$controller                               = $this->controller_for( $this->make_lister_provider(), null );
		$method                                   = ( new \ReflectionClass( PackageAdminController::class ) )->getMethod( 'handle_branch_ajax' );

		ob_start();
		try {
			$method->invoke( $controller, 'lookup' );
			self::fail( 'Expected wp_die() for HTMX branch capability refusal.' );
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'ran_booster_test_wp_die', $e->getMessage() );
		} finally {
			$html = (string) ob_get_clean();
			unset( $_SERVER['HTTP_HX_REQUEST'] );
			$_POST = array();
		}

		self::assertStringContainsString( 'data-ran-booster-branch-reason="forbidden"', $html );
		self::assertStringNotContainsString( 'invalid_nonce', $html );
	}

	#[RunInSeparateProcess]
	public function test_branch_switch_preflight_flags_downgrade_with_amber_tone_and_caution_cta(): void {
		require_once dirname( __DIR__ ) . '/Deployment/BranchUpdaterShutdownLockWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$older_zip = sys_get_temp_dir() . '/ran-booster-branch-older-' . uniqid( '', true ) . '.zip';
		$newer_zip = sys_get_temp_dir() . '/ran-booster-branch-newer-' . uniqid( '', true ) . '.zip';
		$make_zip  = static function ( string $path, string $root, string $version ): void {
			$zip = new \ZipArchive();
			self::assertSame( true, $zip->open( $path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) );
			$zip->addFromString(
				$root . '/example.php',
				"<?php\n/*\nPlugin Name: Example\nVersion: {$version}\n*/\n"
			);
			$zip->close();
		};
		$make_zip( $older_zip, 'owner-repo-aaaaaaa', '1.0.0' );
		$make_zip( $newer_zip, 'owner-repo-bbbbbbb', '2.1.0' );

		$older_url                                       = 'https://example.test/archive-older.zip';
		$newer_url                                       = 'https://example.test/archive-newer.zip';
		$commit_old                                      = str_repeat( 'a', 40 );
		$commit_new                                      = str_repeat( 'b', 40 );
		$GLOBALS['ran_booster_branch_shutdown_archives'] = array(
			$older_url => $older_zip,
			$newer_url => $newer_zip,
		);
		$GLOBALS['ran_booster_test_capabilities']        = array(
			'manage_options' => true,
			'update_plugins' => true,
		);

		try {
			$stored     = $this->stored_plugin( branch: 'main', policy: DeploymentPolicy::MANUAL, revision: 7, version: '2.0.0' );
			$provider   = $this->make_lister_provider(
				on_archive: static function ( ArchiveRequest $request ) use ( $older_url, $newer_url, $commit_old, $commit_new ): PreparedArchive {
					$is_legacy = 'legacy' === $request->ref;
					return new \RAN\Tests\RepositoryProvider\Support\ExternalFixturePreparedArchive(
						$is_legacy ? $older_url : $newer_url,
						$is_legacy ? $commit_old : $commit_new
					);
				}
			);
			$controller = $this->controller_for( $provider, $stored );
			$nonce      = wp_create_nonce( PackageAdminController::BRANCH_NONCE_ACTION );

			$downgrade = $controller->process_branch_switch_preflight_htmx_request(
				array(
					'context'                  => 'edit',
					'package_type'             => 'plugin',
					'nonce'                    => $nonce,
					'file'                     => 'example/example.php',
					'expected_source_revision' => '7',
					'branch'                   => 'legacy',
				)
			);
			self::assertSame( 200, $downgrade['status'] );
			self::assertStringContainsString( 'data-ran-booster-dialog-tone="amber"', $downgrade['html'] );
			self::assertStringContainsString( 'data-ran-booster-transition-tone="amber"', $downgrade['html'] );
			self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="warning"', $downgrade['html'] );
			self::assertStringContainsString( 'ran-booster-button--caution', $downgrade['html'] );

			$upgrade = $controller->process_branch_switch_preflight_htmx_request(
				array(
					'context'                  => 'edit',
					'package_type'             => 'plugin',
					'nonce'                    => $nonce,
					'file'                     => 'example/example.php',
					'expected_source_revision' => '7',
					'branch'                   => 'develop',
				)
			);
			self::assertSame( 200, $upgrade['status'] );
			self::assertStringContainsString( 'data-ran-booster-dialog-tone="mist"', $upgrade['html'] );
			self::assertStringContainsString( 'data-ran-booster-transition-tone="mist"', $upgrade['html'] );
			self::assertStringContainsString( 'data-ran-booster-ui-notice-intent="info"', $upgrade['html'] );
			self::assertStringNotContainsString( 'ran-booster-button--caution', $upgrade['html'] );
		} finally {
			unset( $GLOBALS['ran_booster_branch_shutdown_archives'] );
			if ( is_file( $older_zip ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated temp fixture cleanup.
				unlink( $older_zip );
			}
			if ( is_file( $newer_zip ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated temp fixture cleanup.
				unlink( $newer_zip );
			}
		}
	}
}
