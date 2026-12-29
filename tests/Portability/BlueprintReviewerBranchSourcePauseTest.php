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
use PHPUnit\Framework\MockObject\Stub;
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
		$this->configure_site( $environment, false );

		$install_plugin = $this->branch_plugin( 'install-me', 'Install Plugin' );
		$adopt_plugin   = $this->branch_plugin( 'adopt-me', 'Adopt Plugin' );
		$pinned_theme   = new BlueprintPackage( 'theme', 'pinned-theme', 'Pinned Theme', 'gh', 'repo-theme', 'owner/pinned-theme', 'main', null, null, array( 'commit' => str_repeat( 'a', 40 ) ) );

		$plugins = $this->plugin_repository( array( $adopt_plugin->identifier ) );
		$themes  = $this->createStub( ThemeRepository::class );

		$provider = $this->createMock( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: 2 ) );
		$provider->expects( self::never() )->method( 'resolve_repository' );

		$secrets = $this->createMock( SecretsFile::class );
		$secrets->expects( self::never() )->method( 'assert_managed_storage_ready' );
		$secrets->expects( self::never() )->method( 'with_temporary_credential' );

		$blueprint = new PackageBlueprint(
			array( $install_plugin, $adopt_plugin, $pinned_theme ),
			array( $this->blueprint_credential( 'Blueprint token', $install_plugin, $adopt_plugin ) )
		);
		$service   = $this->application_service( $plugins, $themes, $provider, $secrets );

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
			self::assert_plan_outcome( $item, TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED );
			self::assertStringContainsString( 'Settings → General', $item->reason->message() );
			self::assertStringContainsString( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', $item->reason->message() );
		}
	}

	public function test_paused_site_keeps_published_releases_and_managed_branch_recovery_unblocked(): void {
		$this->configure_site( 'production', false );

		$branch_install  = $this->branch_plugin( 'branch-install', 'Branch Install' );
		$branch_managed  = $this->branch_plugin( 'branch-managed', 'Branch Managed' );
		$release_install = $this->release_plugin( 'release-install', 'Release Install' );
		$release_adopt   = $this->release_plugin( 'release-adopt', 'Release Adopt' );
		$folder_mismatch = $this->branch_plugin( 'forms', 'Folder Mismatch', 'plugins/forms-v2' );

		$plugins = $this->plugin_repository(
			array( $branch_managed->identifier, $release_adopt->identifier ),
			array( $branch_managed->identifier )
		);
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->managed_branch_package( $branch_managed ) );

		$themes = $this->createStub( ThemeRepository::class );

		// Local review keeps published Release INSTALL/ADOPT and managed Branch rows unblocked.
		$local_plan = ( new BlueprintReviewer( $plugins, $themes ) )->review(
			new PackageBlueprint( array( $branch_install, $branch_managed, $release_install, $release_adopt, $folder_mismatch ) )
		);
		self::assert_plan_outcome( $local_plan[0], TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED );
		self::assertSame( TargetPackageAction::MANAGED, $local_plan[1]->action );
		self::assert_plan_outcome( $local_plan[2], TargetPackageAction::INSTALL, TargetPackageReason::NONE );
		self::assert_plan_outcome( $local_plan[3], TargetPackageAction::ADOPT, TargetPackageReason::NONE );
		self::assert_plan_outcome( $local_plan[4], TargetPackageAction::BLOCKED, TargetPackageReason::PACKAGE_FOLDER_MISMATCH );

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

		$blueprint = new PackageBlueprint(
			array( $branch_install, $branch_managed, $release_adopt, $folder_mismatch ),
			array( $this->blueprint_credential( 'Managed recovery token', $branch_managed ) )
		);
		$service   = $this->application_service( $plugins, $themes, $provider, $secrets );

		$items = $service->review(
			$blueprint,
			array(
				0 => array(
					'action'    => BlueprintCredentialAction::IMPORT,
					'target_id' => null,
				),
			)
		);

		self::assert_plan_outcome( $items[0], TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED );
		self::assert_plan_outcome( $items[1], TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED );
		self::assert_plan_outcome( $items[2], TargetPackageAction::ADOPT, TargetPackageReason::NONE );
		self::assert_plan_outcome( $items[3], TargetPackageAction::BLOCKED, TargetPackageReason::PACKAGE_FOLDER_MISMATCH );
		self::assertSame( array( 'owner/branch-managed', 'owner/release-adopt' ), $resolved_repositories );
	}

	public function test_credential_card_proposed_count_excludes_branch_sources_paused_rows(): void {
		$paused_branch  = $this->branch_plugin( 'paused-branch', 'Paused Branch' );
		$managed_branch = $this->branch_plugin( 'managed-branch', 'Managed Branch' );
		$release_pkg    = $this->release_plugin( 'release-pkg', 'Release Pkg' );
		$controller     = $this->controller();

		// Case 1: Credential only covers a paused Branch row -> 0 proposed, no decision required.
		$paused_only = $this->render_credential_card(
			$controller,
			'Paused Branch Token',
			array( new BlueprintPlanItem( $paused_branch, TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED ) )
		);
		self::assertSame( 0, $paused_only['row']['proposed_count'] );
		self::assertSame( 0, $paused_only['row']['recovery_count'] );
		self::assertFalse( $paused_only['row']['decision_required'] );
		self::assertStringContainsString( 'Used by 1 package; all unchanged', $paused_only['html'] );
		self::assertStringNotContainsString( 'may change', $paused_only['html'] );
		self::assertStringNotContainsString( 'name="credential_decisions[0][action]"', $paused_only['html'] );

		// Case 2: Credential covers a paused Branch row + an already-managed Branch row -> recovery only, 0 proposed.
		$recovery = $this->render_credential_card(
			$controller,
			'Mixed Recovery Token',
			array(
				new BlueprintPlanItem( $paused_branch, TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED ),
				new BlueprintPlanItem( $managed_branch, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED ),
			)
		);
		self::assertSame( 0, $recovery['row']['proposed_count'] );
		self::assertSame( 1, $recovery['row']['recovery_count'] );
		self::assertTrue( $recovery['row']['decision_required'] );
		self::assertStringContainsString( 'Used by 2 packages; credential recovery is available for 1 managed package', $recovery['html'] );
		self::assertStringNotContainsString( 'may change', $recovery['html'] );

		// Case 3: Credential covers a paused Branch row + an actionable Published Release row -> only the Release counts.
		$mixed = $this->render_credential_card(
			$controller,
			'Mixed Source Token',
			array(
				new BlueprintPlanItem( $paused_branch, TargetPackageAction::BLOCKED, TargetPackageReason::BRANCH_SOURCES_PAUSED ),
				new BlueprintPlanItem( $release_pkg, TargetPackageAction::BLOCKED, TargetPackageReason::CREDENTIAL_REQUIRED ),
			)
		);
		self::assertSame( 1, $mixed['row']['proposed_count'] );
		self::assertSame( 0, $mixed['row']['recovery_count'] );
		self::assertTrue( $mixed['row']['decision_required'] );
	}

	public function test_enabling_branch_sources_via_option_allows_review_and_pausing_before_apply_still_blocks(): void {
		$this->configure_site( 'production', true );

		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$fixture = $this->branch_review_fixture( $coordinator );

		$reviewed = $fixture['service']->review( $fixture['blueprint'] );
		self::assert_plan_outcome( $reviewed[0], TargetPackageAction::INSTALL, TargetPackageReason::NONE );
		self::assert_plan_outcome( $reviewed[1], TargetPackageAction::ADOPT, TargetPackageReason::NONE );

		// Pause Branch sources between Review and Apply: defense-in-depth Apply check still skips with the site-setting message.
		$this->configure_site( 'production', false );
		$apply_install = $fixture['service']->apply( $fixture['blueprint'], 0, 'install', array(), null, false, true, null );
		$apply_adopt   = $fixture['service']->apply( $fixture['blueprint'], 1, 'adopt', array(), null, true, true, null );

		self::assertSame( array( 'skipped', 'Updates are paused by a site setting.' ), array( $apply_install['status'], $apply_install['message'] ) );
		self::assertSame( array( 'skipped', 'Updates are paused by a site setting.' ), array( $apply_adopt['status'], $apply_adopt['message'] ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_enabling_branch_sources_via_constant_allows_branch_review_on_production(): void {
		define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
		$this->configure_site( 'production', false );

		$fixture  = $this->branch_review_fixture();
		$reviewed = $fixture['service']->review( $fixture['blueprint'] );

		self::assert_plan_outcome( $reviewed[0], TargetPackageAction::INSTALL, TargetPackageReason::NONE );
		self::assert_plan_outcome( $reviewed[1], TargetPackageAction::ADOPT, TargetPackageReason::NONE );
	}

	private function branch_plugin( string $slug, string $display_name, ?string $subdirectory = null ): BlueprintPackage {
		return new BlueprintPackage( 'plugin', "{$slug}/{$slug}.php", $display_name, 'gh', "repo-{$slug}", "owner/{$slug}", 'main', $subdirectory );
	}

	private function release_plugin( string $slug, string $display_name ): BlueprintPackage {
		return new BlueprintPackage( 'plugin', "{$slug}/{$slug}.php", $display_name, 'gh', "repo-{$slug}", "owner/{$slug}", '', null, new ManagedReleaseConfiguration( $slug, "{$slug}.php" ) );
	}

	private function blueprint_credential( string $label, BlueprintPackage ...$packages ): BlueprintCredential {
		return new BlueprintCredential(
			'gh',
			$label,
			'classic',
			array(),
			'secret-value',
			array_values(
				array_map(
					static fn ( BlueprintPackage $package ): array => array(
						'type'       => $package->type,
						'identifier' => $package->identifier,
					),
					$packages
				)
			)
		);
	}

	private static function assert_plan_outcome( BlueprintPlanItem $item, TargetPackageAction $action, TargetPackageReason $reason ): void {
		self::assertSame( $action, $item->action );
		self::assertSame( $reason, $item->reason );
	}

	/**
	 * @param list<string> $installed_identifiers Installed plugin identifiers.
	 * @param list<string> $managed_identifiers   Managed plugin identifiers.
	 * @return PluginRepository&Stub
	 */
	private function plugin_repository( array $installed_identifiers, array $managed_identifiers = array() ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnCallback(
			static fn ( string $identifier ): bool => in_array( $identifier, $installed_identifiers, true )
		);
		$plugins->method( 'has_management_record' )->willReturnCallback(
			static fn ( string $identifier ): bool => in_array( $identifier, $managed_identifiers, true )
		);

		return $plugins;
	}

	/**
	 * @param list<BlueprintPlanItem> $items Plan items covered by the credential.
	 * @return array{row: array<string, mixed>, html: string}
	 */
	private function render_credential_card( PortabilityController $controller, string $label, array $items ): array {
		$packages   = array_map( static fn ( BlueprintPlanItem $item ): BlueprintPackage => $item->package, $items );
		$blueprint  = new PackageBlueprint( $packages, array( $this->blueprint_credential( $label, ...$packages ) ) );
		$reflection = new ReflectionClass( PortabilityController::class );
		$rows       = $reflection->getMethod( 'credential_rows' )->invoke( $controller, $blueprint, array(), $items, array() );
		self::assertIsArray( $rows );
		self::assertCount( 1, $rows );
		self::assertIsArray( $rows[0] );
		$html = $reflection->getMethod( 'render_review' )->invoke( $controller, array(), $rows );
		self::assertIsString( $html );

		return array(
			'row'  => $rows[0],
			'html' => $html,
		);
	}

	/** @return array{service: PortabilityApplicationService, blueprint: PackageBlueprint} */
	private function branch_review_fixture( ?DeploymentCoordinator $coordinator = null ): array {
		$install_plugin = $this->branch_plugin( 'example', 'Example' );
		$adopt_plugin   = $this->branch_plugin( 'existing', 'Existing' );

		$plugins  = $this->plugin_repository( array( $adopt_plugin->identifier ) );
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

		$operations = null !== $coordinator ? $this->operations_service( $plugins, $themes, $coordinator ) : null;

		return array(
			'service'   => $this->application_service( $plugins, $themes, $provider, $this->createStub( SecretsFile::class ), $operations ),
			'blueprint' => new PackageBlueprint( array( $install_plugin, $adopt_plugin ) ),
		);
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

	private function configure_site( string $environment, bool $branch_sources_allowed, string $host = 'example.com' ): void {
		$GLOBALS['ran_booster_test_environment_type'] = $environment;
		$GLOBALS['ran_booster_test_home_url']         = 'https://' . $host;
		unset( $GLOBALS['ran_booster_general_preference_cached_option'], $GLOBALS['ran_booster_general_preference_reads'] );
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
