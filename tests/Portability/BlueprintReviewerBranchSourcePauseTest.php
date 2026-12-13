<?php
/**
 * Tests for blocking actionable Branch Blueprint rows during Review when Branch sources are off.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PortabilityController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentPolicy;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageOperationService;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\PackageSource;
use RAN\Portability\BlueprintArchive;
use RAN\Portability\BlueprintCredential;
use RAN\Portability\BlueprintCredentialAction;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintRepositoryVerifier;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\ManagedPackageBlueprintExporter;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\PortabilityApplicationService;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Storage\Database;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\WordPressUpdaterLock;
use ReflectionClass;

require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';

#[CoversClass( BlueprintReviewer::class )]
#[CoversClass( BlueprintPlanItem::class )]
#[CoversClass( TargetPackageReason::class )]
#[CoversClass( PortabilityController::class )]
final class BlueprintReviewerBranchSourcePauseTest extends TestCase {

	#[Before]
	public function reset_site_globals_before(): void {
		$this->reset_site_globals();
	}

	#[After]
	public function reset_site_globals_after(): void {
		$this->reset_site_globals();
	}

	/** @return iterable<string, array{string}> */
	public static function paused_environments(): iterable {
		yield 'staging site' => array( 'staging' );
		yield 'production site' => array( 'production' );
	}

	#[DataProvider( 'paused_environments' )]
	public function test_paused_site_blocks_actionable_branch_rows_before_provider_verification( string $environment ): void {
		$this->configure_site( $environment, 'https://example.com', false );

		$install_plugin = new BlueprintPackage( 'plugin', 'install-me/install-me.php', 'Install Plugin', 'gh', 'repo-install', 'owner/install-me', 'main', null );
		$adopt_plugin   = new BlueprintPackage( 'plugin', 'adopt-me/adopt-me.php', 'Adopt Plugin', 'gh', 'repo-adopt', 'owner/adopt-me', 'main', null );
		$pinned_theme   = new BlueprintPackage( 'theme', 'pinned-theme', 'Pinned Theme', 'gh', 'repo-theme', 'owner/pinned-theme', 'main', null, null, array( 'commit' => str_repeat( 'a', 40 ) ) );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnMap(
			array(
				array( $install_plugin->identifier, false ),
				array( $adopt_plugin->identifier, true ),
			)
		);
		$plugins->method( 'has_management_record' )->willReturn( false );

		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'is_installed' )->willReturn( false );
		$themes->method( 'has_management_record' )->willReturn( false );

		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 ) );
		$provider->expects( self::never() )->method( 'resolve_repository' );

		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'assert_managed_storage_ready' );
		$secrets->expects( self::never() )->method( 'with_temporary_credential' );

		$credential = new BlueprintCredential(
			'gh',
			'Blueprint token',
			'classic',
			array(),
			'secret-value',
			array(
				array(
					'type'       => $install_plugin->type,
					'identifier' => $install_plugin->identifier,
				),
				array(
					'type'       => $adopt_plugin->type,
					'identifier' => $adopt_plugin->identifier,
				),
			)
		);
		$blueprint  = new PackageBlueprint( array( $install_plugin, $adopt_plugin, $pinned_theme ), array( $credential ) );
		$service    = $this->application_service( $plugins, $themes, $provider, $secrets );

		$items = $service->review(
			$blueprint,
			array(
				0 => array(
					'action'    => BlueprintCredentialAction::IMPORT,
					'target_id' => null,
				),
			)
		);

		self::assertCount( 3, $items );
		foreach ( $items as $item ) {
			self::assertSame( TargetPackageAction::BLOCKED, $item->action );
			self::assertSame( TargetPackageReason::BRANCH_SOURCES_PAUSED, $item->reason );
			self::assertStringContainsString( 'Settings → General', $item->reason->message() );
			self::assertStringContainsString( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', $item->reason->message() );
		}
	}

	public function test_paused_site_keeps_published_releases_and_managed_branch_recovery_unblocked(): void {
		$this->configure_site( 'production', 'https://example.com', false );

		$branch_install  = new BlueprintPackage( 'plugin', 'branch-install/branch-install.php', 'Branch Install', 'gh', 'repo-branch-install', 'owner/branch-install', 'main', null );
		$branch_managed  = new BlueprintPackage( 'plugin', 'branch-managed/branch-managed.php', 'Branch Managed', 'gh', 'repo-branch-managed', 'owner/branch-managed', 'main', null );
		$release_install = new BlueprintPackage( 'plugin', 'release-install/release-install.php', 'Release Install', 'gh', 'repo-release-install', 'owner/release-install', '', null, new ManagedReleaseConfiguration( 'release-install', 'release-install.php' ) );
		$release_adopt   = new BlueprintPackage( 'plugin', 'release-adopt/release-adopt.php', 'Release Adopt', 'gh', 'repo-release-adopt', 'owner/release-adopt', '', null, new ManagedReleaseConfiguration( 'release-adopt', 'release-adopt.php' ) );
		$folder_mismatch = new BlueprintPackage( 'plugin', 'forms/forms.php', 'Folder Mismatch', 'gh', 'repo-mismatch', 'owner/forms', 'main', 'plugins/forms-v2' );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnMap(
			array(
				array( $branch_install->identifier, false ),
				array( $branch_managed->identifier, true ),
				array( $release_install->identifier, false ),
				array( $release_adopt->identifier, true ),
				array( $folder_mismatch->identifier, false ),
			)
		);
		$plugins->method( 'has_management_record' )->willReturnMap(
			array(
				array( $branch_install->identifier, false ),
				array( $branch_managed->identifier, true ),
				array( $release_install->identifier, false ),
				array( $release_adopt->identifier, false ),
				array( $folder_mismatch->identifier, false ),
			)
		);
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->managed_branch_package( $branch_managed ) );

		$themes = $this->createStub( ThemeRepository::class );

		// Local review keeps published Release INSTALL/ADOPT and managed Branch rows unblocked.
		$local_plan = ( new BlueprintReviewer( $plugins, $themes ) )->review(
			new PackageBlueprint( array( $branch_install, $branch_managed, $release_install, $release_adopt, $folder_mismatch ) )
		);
		self::assertSame( TargetPackageAction::BLOCKED, $local_plan[0]->action );
		self::assertSame( TargetPackageReason::BRANCH_SOURCES_PAUSED, $local_plan[0]->reason );
		self::assertSame( TargetPackageAction::MANAGED, $local_plan[1]->action );
		self::assertSame( TargetPackageAction::INSTALL, $local_plan[2]->action );
		self::assertSame( TargetPackageReason::NONE, $local_plan[2]->reason );
		self::assertSame( TargetPackageAction::ADOPT, $local_plan[3]->action );
		self::assertSame( TargetPackageReason::NONE, $local_plan[3]->reason );
		self::assertSame( TargetPackageAction::BLOCKED, $local_plan[4]->action );
		self::assertSame( TargetPackageReason::PACKAGE_FOLDER_MISMATCH, $local_plan[4]->reason );

		$resolved_repositories = array();
		$provider              = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->expects( self::exactly( 2 ) )
			->method( 'resolve_repository' )
			->willReturnCallback(
				static function ( RepositoryLookupRequest $request ) use ( &$resolved_repositories ): RepositoryDescriptor {
					$resolved_repositories[] = $request->locator;
					if ( 'owner/branch-managed' === $request->locator ) {
						return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/branch-managed', 'branch-managed', 'repo-branch-managed', true, 'main', $request->credential_id );
					}

					return new RepositoryDescriptor( ProviderCode::parse( 'gh' ), 'owner/release-adopt', 'release-adopt', 'repo-release-adopt', false, 'main', $request->credential_id );
				}
			);

		$secrets = $this->createStub( SecretsFile::class );
		$secrets->method( 'with_temporary_credential' )->willReturnCallback(
			static function ( string $provider_code, array $profile, string $secret, callable $callback ): mixed {
				self::assertSame( 'gh', $provider_code );
				unset( $profile, $secret );
				return $callback( 'temp-cred-1' );
			}
		);
		$secrets->method( 'credential_material' )->willReturn(
			array(
				'id'       => 'temp-cred-1',
				'provider' => 'gh',
				'kind'     => 'classic',
				'source'   => 'temporary',
				'secret'   => 'secret-value',
			)
		);

		$credential = new BlueprintCredential(
			'gh',
			'Managed recovery token',
			'classic',
			array(),
			'secret-value',
			array(
				array(
					'type'       => $branch_managed->type,
					'identifier' => $branch_managed->identifier,
				),
			)
		);
		$blueprint  = new PackageBlueprint( array( $branch_install, $branch_managed, $release_adopt, $folder_mismatch ), array( $credential ) );
		$service    = $this->application_service( $plugins, $themes, $provider, $secrets );

		$items = $service->review(
			$blueprint,
			array(
				0 => array(
					'action'    => BlueprintCredentialAction::IMPORT,
					'target_id' => null,
				),
			)
		);

		self::assertSame( TargetPackageAction::BLOCKED, $items[0]->action );
		self::assertSame( TargetPackageReason::BRANCH_SOURCES_PAUSED, $items[0]->reason );
		self::assertSame( TargetPackageAction::MANAGED, $items[1]->action );
		self::assertSame( TargetPackageReason::ALREADY_MANAGED, $items[1]->reason );
		self::assertSame( TargetPackageAction::ADOPT, $items[2]->action );
		self::assertSame( TargetPackageReason::NONE, $items[2]->reason );
		self::assertSame( TargetPackageAction::BLOCKED, $items[3]->action );
		self::assertSame( TargetPackageReason::PACKAGE_FOLDER_MISMATCH, $items[3]->reason );
		self::assertSame( array( 'owner/branch-managed', 'owner/release-adopt' ), $resolved_repositories );
	}

	public function test_credential_card_proposed_count_excludes_branch_sources_paused_rows(): void {
		$paused_branch  = new BlueprintPackage( 'plugin', 'paused-branch/paused-branch.php', 'Paused Branch', 'gh', 'repo-paused', 'owner/paused', 'main', null );
		$managed_branch = new BlueprintPackage( 'plugin', 'managed-branch/managed-branch.php', 'Managed Branch', 'gh', 'repo-managed', 'owner/managed', 'main', null );
		$release_pkg    = new BlueprintPackage( 'plugin', 'release-pkg/release-pkg.php', 'Release Pkg', 'gh', 'repo-release', 'owner/release', '', null, new ManagedReleaseConfiguration( 'release-pkg', 'release-pkg.php' ) );

		$controller = $this->controller();
		$reflection = new ReflectionClass( PortabilityController::class );
		$cred_rows  = $reflection->getMethod( 'credential_rows' );
		$render     = $reflection->getMethod( 'render_review' );

		// Case 1: Credential only covers a paused Branch row -> 0 proposed, no decision required.
		$paused_only_blueprint = new PackageBlueprint(
			array( $paused_branch ),
			array(
				new BlueprintCredential(
					'gh',
					'Paused Branch Token',
					'classic',
					array(),
					'secret-value',
					array(
						array(
							'type'       => $paused_branch->type,
							'identifier' => $paused_branch->identifier,
						),
					)
				),
			)
		);
		$paused_only_items     = array(
			new BlueprintPlanItem( $paused_branch, TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED ),
		);
		$rows                  = $cred_rows->invoke( $controller, $paused_only_blueprint, array(), $paused_only_items, array() );
		self::assertIsArray( $rows );
		self::assertCount( 1, $rows );
		self::assertSame( 0, $rows[0]['proposed_count'] );
		self::assertSame( 0, $rows[0]['recovery_count'] );
		self::assertFalse( $rows[0]['decision_required'] );
		$html = $render->invoke( $controller, array(), $rows );
		self::assertIsString( $html );
		self::assertStringContainsString( 'Used by 1 package; all unchanged', $html );
		self::assertStringNotContainsString( 'may change', $html );
		self::assertStringNotContainsString( 'name="credential_decisions[0][action]"', $html );

		// Case 2: Credential covers a paused Branch row + an already-managed Branch row -> recovery only, 0 proposed.
		$recovery_blueprint = new PackageBlueprint(
			array( $paused_branch, $managed_branch ),
			array(
				new BlueprintCredential(
					'gh',
					'Mixed Recovery Token',
					'classic',
					array(),
					'secret-value',
					array(
						array(
							'type'       => $paused_branch->type,
							'identifier' => $paused_branch->identifier,
						),
						array(
							'type'       => $managed_branch->type,
							'identifier' => $managed_branch->identifier,
						),
					)
				),
			)
		);
		$recovery_items     = array(
			new BlueprintPlanItem( $paused_branch, TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED ),
			new BlueprintPlanItem( $managed_branch, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED ),
		);
		$rows               = $cred_rows->invoke( $controller, $recovery_blueprint, array(), $recovery_items, array() );
		self::assertIsArray( $rows );
		self::assertSame( 0, $rows[0]['proposed_count'] );
		self::assertSame( 1, $rows[0]['recovery_count'] );
		self::assertTrue( $rows[0]['decision_required'] );
		$html = $render->invoke( $controller, array(), $rows );
		self::assertIsString( $html );
		self::assertStringContainsString( 'Used by 2 packages; credential recovery is available for 1 managed package', $html );
		self::assertStringNotContainsString( 'may change', $html );

		// Case 3: Credential covers a paused Branch row + an actionable Published Release row -> only the Release counts.
		$mixed_blueprint = new PackageBlueprint(
			array( $paused_branch, $release_pkg ),
			array(
				new BlueprintCredential(
					'gh',
					'Mixed Source Token',
					'classic',
					array(),
					'secret-value',
					array(
						array(
							'type'       => $paused_branch->type,
							'identifier' => $paused_branch->identifier,
						),
						array(
							'type'       => $release_pkg->type,
							'identifier' => $release_pkg->identifier,
						),
					)
				),
			)
		);
		$mixed_items     = array(
			new BlueprintPlanItem( $paused_branch, TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED ),
			new BlueprintPlanItem( $release_pkg, TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED ),
		);
		$rows            = $cred_rows->invoke( $controller, $mixed_blueprint, array(), $mixed_items, array() );
		self::assertIsArray( $rows );
		self::assertSame( 1, $rows[0]['proposed_count'] );
		self::assertSame( 0, $rows[0]['recovery_count'] );
		self::assertTrue( $rows[0]['decision_required'] );
	}

	public function test_enabling_branch_sources_via_option_allows_review_and_pausing_before_apply_still_blocks(): void {
		$this->configure_site( 'production', 'https://example.com', true );

		$install_pkg = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repo-example', 'owner/example', 'main', null );
		$adopt_pkg   = new BlueprintPackage( 'plugin', 'existing/existing.php', 'Existing', 'gh', 'repo-existing', 'owner/existing', 'main', null );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnMap(
			array(
				array( $install_pkg->identifier, false ),
				array( $adopt_pkg->identifier, true ),
			)
		);
		$plugins->method( 'has_management_record' )->willReturn( false );

		$themes   = $this->createStub( ThemeRepository::class );
		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				$request->locator,
				'example',
				'owner/example' === $request->locator ? 'repo-example' : 'repo-existing',
				false,
				'main',
				null
			)
		);

		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$operations = $this->operations_service( $plugins, $themes, $coordinator );

		$service   = $this->application_service( $plugins, $themes, $provider, $this->createStub( SecretsFile::class ), $operations );
		$blueprint = new PackageBlueprint( array( $install_pkg, $adopt_pkg ) );

		$reviewed = $service->review( $blueprint );
		self::assertSame( TargetPackageAction::INSTALL, $reviewed[0]->action );
		self::assertSame( TargetPackageReason::NONE, $reviewed[0]->reason );
		self::assertSame( TargetPackageAction::ADOPT, $reviewed[1]->action );
		self::assertSame( TargetPackageReason::NONE, $reviewed[1]->reason );

		// Pause Branch sources between Review and Apply: defense-in-depth Apply check still skips with the site-setting message.
		$this->configure_site( 'production', 'https://example.com', false );
		$apply_install = $service->apply( $blueprint, 0, 'install', array(), null, false, true, null );
		$apply_adopt   = $service->apply( $blueprint, 1, 'adopt', array(), null, true, true, null );

		self::assertSame( array( 'skipped', 'Updates are paused by a site setting.' ), array( $apply_install['status'], $apply_install['message'] ) );
		self::assertSame( array( 'skipped', 'Updates are paused by a site setting.' ), array( $apply_adopt['status'], $apply_adopt['message'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enabling_branch_sources_via_constant_allows_branch_review_on_production(): void {
		define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
		$this->configure_site( 'production', 'https://example.com', false );

		$install_pkg = new BlueprintPackage( 'plugin', 'example/example.php', 'Example', 'gh', 'repo-example', 'owner/example', 'main', null );
		$adopt_pkg   = new BlueprintPackage( 'plugin', 'existing/existing.php', 'Existing', 'gh', 'repo-existing', 'owner/existing', 'main', null );

		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnMap(
			array(
				array( $install_pkg->identifier, false ),
				array( $adopt_pkg->identifier, true ),
			)
		);
		$plugins->method( 'has_management_record' )->willReturn( false );

		$themes   = $this->createStub( ThemeRepository::class );
		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willReturnCallback(
			static fn ( RepositoryLookupRequest $request ): RepositoryDescriptor => new RepositoryDescriptor(
				ProviderCode::parse( 'gh' ),
				$request->locator,
				'example',
				'owner/example' === $request->locator ? 'repo-example' : 'repo-existing',
				false,
				'main',
				null
			)
		);

		$service  = $this->application_service( $plugins, $themes, $provider, $this->createStub( SecretsFile::class ) );
		$reviewed = $service->review( new PackageBlueprint( array( $install_pkg, $adopt_pkg ) ) );

		self::assertSame( TargetPackageAction::INSTALL, $reviewed[0]->action );
		self::assertSame( TargetPackageReason::NONE, $reviewed[0]->reason );
		self::assertSame( TargetPackageAction::ADOPT, $reviewed[1]->action );
		self::assertSame( TargetPackageReason::NONE, $reviewed[1]->reason );
	}

	private function application_service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		RepositoryProvider $provider,
		SecretsFile $secrets,
		?PackageOperationService $operations = null
	): PortabilityApplicationService {
		$registry   = new ProviderRegistry( array( $provider ) );
		$operations = $operations ?? $this->operations_service( $plugins, $themes, $this->createStub( DeploymentCoordinator::class ) );

		return new PortabilityApplicationService(
			new BlueprintReviewer( $plugins, $themes ),
			new BlueprintRepositoryVerifier( $registry, $secrets ),
			$operations,
			$secrets
		);
	}

	private function operations_service(
		PluginRepository $plugins,
		ThemeRepository $themes,
		DeploymentCoordinator $coordinator
	): PackageOperationService {
		$lock     = $this->createStub( WordPressUpdaterLock::class );
		$removals = new PackageRemovalService(
			$plugins,
			$themes,
			$this->createStub( PackageRemovalGateway::class ),
			null,
			$lock
		);

		return new PackageOperationService(
			$plugins,
			$themes,
			$coordinator,
			$removals,
			$lock,
			new RepositorySourceGuard( new \stdClass(), $this->createStub( Database::class ) )
		);
	}

	private function controller(): PortabilityController {
		$plugins  = $this->createStub( PluginRepository::class );
		$themes   = $this->createStub( ThemeRepository::class );
		$secrets  = $this->createStub( SecretsFile::class );
		$registry = new ProviderRegistry();

		return new PortabilityController(
			new ManagedPackageBlueprintExporter( $plugins, $themes, $secrets ),
			new BlueprintArchive(),
			new PortabilityApplicationService(
				new BlueprintReviewer( $plugins, $themes ),
				new BlueprintRepositoryVerifier( $registry, $secrets ),
				$this->operations_service( $plugins, $themes, $this->createStub( DeploymentCoordinator::class ) ),
				$secrets
			),
			new ProviderSettingsPresenter( $registry, $secrets, new CredentialUsageReader() )
		);
	}

	private function managed_branch_package( BlueprintPackage $blueprint ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_identifier' )->willReturn( $blueprint->identifier );
		$package->method( 'get_display_name' )->willReturn( $blueprint->display_name );
		$package->method( 'get_provider_code' )->willReturn( $blueprint->provider );
		$package->method( 'get_provider_repository_id' )->willReturn( $blueprint->provider_repository_id );
		$package->method( 'get_source' )->willReturn( PackageSource::BRANCH );
		$package->method( 'get_branch' )->willReturn( $blueprint->branch );
		$package->method( 'get_subdirectory' )->willReturn( $blueprint->subdirectory );
		$package->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::DISABLED );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( $blueprint->provider, $blueprint->repository, $blueprint->provider_repository_id, $blueprint->branch ) );

		return $package;
	}

	private function configure_site( string $environment, string $home_url, bool $branch_sources_allowed ): void {
		$GLOBALS['ran_booster_test_environment_type'] = $environment;
		$GLOBALS['ran_booster_test_home_url']         = $home_url;
		unset( $GLOBALS['ran_booster_general_preference_cached_option'], $GLOBALS['ran_booster_general_preference_reads'] );
		$host     = (string) parse_url( $home_url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Controlled test fixture URL.
		$document = $branch_sources_allowed
			? array(
				'branch_sources'         => true,
				'branch_sources_address' => strtolower( $host ),
			)
			: array();

		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( $document );
	}

	private function reset_site_globals(): void {
		unset(
			$GLOBALS['ran_booster_test_environment_type'],
			$GLOBALS['ran_booster_test_home_url'],
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_general_preference_reads']
		);
	}
}
