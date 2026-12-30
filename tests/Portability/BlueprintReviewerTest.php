<?php
/**
 * Unit tests for local Blueprint package classification and conflict review.
 *
 * @package RAN\Booster
 */

declare(strict_types=1);

namespace RAN\Tests\Portability;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\ManagedRepository;
use RAN\Package;
use RAN\PackageSource;
use RAN\Portability\BlueprintPackage;
use RAN\Portability\BlueprintPlanItem;
use RAN\Portability\BlueprintReviewer;
use RAN\Portability\PackageBlueprint;
use RAN\Portability\TargetPackageAction;
use RAN\Portability\TargetPackageReason;
use RAN\Storage\Database;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;

require_once dirname( __DIR__ ) . '/Storage/StorageTestEnvironment.php';

#[CoversClass( BlueprintReviewer::class )]
final class BlueprintReviewerTest extends TestCase {

	private const array COMMIT_SELECTION = array( 'commit' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' );

	#[DataProvider( 'local_states' )]
	public function test_it_classifies_one_package_from_current_local_state( bool $installed, bool $managed, ?string $managed_repository_id, ?string $failure, TargetPackageAction $action, TargetPackageReason $reason ): void {
		$plugins = $this->createMock( PluginRepository::class );
		$package = self::blueprint_package();

		$plugins->expects( self::once() )->method( 'is_installed' )->with( $package->identifier )->willReturn( $installed );
		$plugins->expects( self::once() )->method( 'has_management_record' )->with( $package->identifier )->willReturn( $managed );
		if ( $installed && $managed ) {
			$expectation = $plugins->expects( self::once() )->method( 'booster_plugin_from_file' );
			if ( null !== $failure ) {
				$expectation->willThrowException( self::storage_failure( $failure ) );
			} else {
				$expectation->willReturn( $this->managed_package( $managed_repository_id ?? 'repository-id' ) );
			}
		}

		$item = $this->reviewer( $plugins )->review( new PackageBlueprint( array( $package ) ) )[0];
		self::assert_review_outcome( $item, $action, $reason );
	}

	/** @return iterable<string, array{bool, bool, ?string, ?string, TargetPackageAction, TargetPackageReason}> */
	public static function local_states(): iterable {
		yield 'not installed and unmanaged installs' => array( false, false, null, null, TargetPackageAction::INSTALL, TargetPackageReason::NONE );
		yield 'installed and unmanaged adopts' => array( true, false, null, null, TargetPackageAction::ADOPT, TargetPackageReason::NONE );
		yield 'missing package with management record is stale' => array( false, true, null, null, TargetPackageAction::PROTECTED, TargetPackageReason::STALE_MANAGEMENT );
		yield 'matching management is already managed' => array( true, true, 'repository-id', null, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED );
		yield 'different management is protected' => array( true, true, 'different-repository-id', null, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT );
		yield 'duplicate management rows are protected' => array( true, true, null, 'duplicate', TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT );
		yield 'malformed management is protected' => array( true, true, null, 'malformed', TargetPackageAction::PROTECTED, TargetPackageReason::MALFORMED_MANAGEMENT );
	}

	/** @return iterable<string, array{string, string, ?string, bool}> */
	public static function install_folder_names(): iterable {
		yield 'plugin subfolder differs' => array( 'plugin', 'forms/forms.php', 'plugins/forms-v2', false );
		yield 'theme subfolder differs' => array( 'theme', 'forms', 'themes/forms-v2', false );
		yield 'plugin subfolder matches' => array( 'plugin', 'forms-v2/forms-v2.php', 'plugins/forms-v2', true );
		yield 'theme subfolder matches' => array( 'theme', 'forms-v2', 'themes/forms-v2', true );
		yield 'subfolder in capitals installs in lower case' => array( 'plugin', 'forms-v2/forms-v2.php', 'plugins/Forms-V2', true );
		yield 'root plugin in capitals would install in lower case' => array( 'plugin', 'MyPlugin/MyPlugin.php', null, false );
		yield 'root plugin matches' => array( 'plugin', 'example/example.php', null, true );
	}

	#[DataProvider( 'install_folder_names' )]
	public function test_a_branch_install_whose_folder_would_differ_is_refused_in_the_plan( string $type, string $identifier, ?string $subdirectory, bool $installs ): void {
		$package = self::blueprint_package( type: $type, identifier: $identifier, subdirectory: $subdirectory );
		$item    = $this->reviewer()->review_package( $package );

		self::assert_review_outcome(
			$item,
			$installs ? TargetPackageAction::INSTALL : TargetPackageAction::BLOCKED,
			$installs ? TargetPackageReason::NONE : TargetPackageReason::PACKAGE_FOLDER_MISMATCH
		);
	}

	public function test_adopt_folder_check_blocks_mismatched_subdirectories_and_allows_matching_and_release_targets(): void {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturnOnConsecutiveCalls( true, true, true, false );
		$plugins->method( 'has_management_record' )->willReturn( false );
		$reviewer = $this->reviewer( $plugins );

		$mismatched = self::blueprint_package( identifier: 'forms/forms.php', subdirectory: 'plugins/forms-v2' );
		self::assert_review_outcome( $reviewer->review_package( $mismatched ), TargetPackageAction::BLOCKED, TargetPackageReason::PACKAGE_FOLDER_MISMATCH );
		self::assertSame( TargetPackageAction::ADOPT, $reviewer->review_package( self::blueprint_package( identifier: 'forms-v2/forms-v2.php', subdirectory: 'plugins/forms-v2' ) )->action );
		self::assertSame( TargetPackageAction::ADOPT, $reviewer->review_package( self::blueprint_package( identifier: 'MyPlugin/MyPlugin.php' ) )->action );

		// A release install does not take its folder from a repository subfolder.
		$release = self::blueprint_package( identifier: 'MyPlugin/MyPlugin.php', branch: '', release_configuration: new ManagedReleaseConfiguration( 'MyPlugin', 'MyPlugin.php', 'stable' ) );
		self::assertSame( TargetPackageAction::INSTALL, $reviewer->review_package( $release )->action );
	}

	public function test_unsupported_database_is_not_reclassified_as_blueprint_corruption(): void {
		$plugins = $this->plugin_stub( true, true, failure: PackageStorageFailure::unsupported_database() );

		$this->expectException( PackageStorageFailure::class );
		$this->expectExceptionMessage( 'database requirements' );

		$this->reviewer( $plugins )->review( new PackageBlueprint( array( self::blueprint_package() ) ) );
	}

	#[DataProvider( 'local_states' )]
	public function test_local_comparison_preserves_protected_and_unknown_states( bool $installed, bool $managed, ?string $managed_repository_id, ?string $failure, TargetPackageAction $action, TargetPackageReason $reason ): void {
		$plugins = null !== $failure
			? $this->plugin_stub( $installed, $managed, failure: self::storage_failure( $failure ) )
			: $this->plugin_stub( $installed, $managed, $this->managed_package( $managed_repository_id ?? 'repository-id' ) );
		$report  = $this->reviewer( $plugins )->compare_local( self::blueprint_package() );
		$state   = match ( $action ) {
			TargetPackageAction::INSTALL => 'absent',
			TargetPackageAction::ADOPT => 'unmanaged',
			TargetPackageAction::MANAGED => 'matching',
			default => null === $failure && TargetPackageReason::MANAGEMENT_CONFLICT === $reason ? 'different' : 'unavailable',
		};

		self::assertSame( $state, $report['state'] );
		self::assertSame( 'unknown', $report['installed_equality'] );
		self::assertSame( 'not_checked', $report['source_access'] );
		self::assertSame( 'not_checked', $report['package_inspection'] );
		self::assertArrayNotHasKey( 'display_name', $report['requested'] );
		self::assertArrayNotHasKey( 'provider_expectation', $report );
		if ( 'different' === $state ) {
			self::assertSame( array( 'provider_repository_id' ), $report['differences'] );
		}
	}

	public function test_release_comparison_and_managed_classification_match_local_release_configuration(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::exactly( 2 ) )->method( 'is_installed' )->willReturn( true );
		$plugins->expects( self::exactly( 2 ) )->method( 'has_management_record' )->willReturn( true );
		$plugins->method( 'booster_plugin_from_file' )->willReturn( $this->managed_package( 'repository-id', PackageSource::RELEASE_ASSET ) );
		$release = new ManagedReleaseConfiguration( 'example', 'example.php' );
		$store   = $this->createMock( ManagedReleaseStore::class );
		$store->expects( self::exactly( 2 ) )->method( 'configuration' )->with( 'plugin', 'example/example.php' )->willReturn( $release );
		$package  = self::blueprint_package( display_name: 'Different display name', branch: '', release_configuration: $release );
		$reviewer = $this->reviewer( $plugins, store: $store );

		self::assert_review_outcome( $reviewer->review_package( $package ), TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED );
		$report = $reviewer->compare_local( $package );
		self::assertSame( 'matching', $report['state'] );
		self::assertSame( array(), $report['differences'] );
		self::assertSame( $report['requested'], $report['current'] );
		self::assertSame( 'unknown', $report['installed_equality'] );
	}

	#[DataProvider( 'managed_release_states' )]
	public function test_already_managed_releases_packages_classify_as_managed_or_protected( bool $installed, PackageSource $local_source, ?string $stored_channel, bool $throw_malformed, TargetPackageAction $expected_action, TargetPackageReason $expected_reason ): void {
		$plugins = $this->plugin_stub( $installed, true, $this->managed_package( 'repository-id', $local_source ) );
		$store   = $this->release_store_stub( $stored_channel, $throw_malformed ? new \RuntimeException( 'malformed' ) : null );
		$package = self::blueprint_package( branch: '', release_configuration: new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) );

		self::assert_review_outcome( $this->reviewer( $plugins, store: $store )->review_package( $package ), $expected_action, $expected_reason );
	}

	/** @return iterable<string, array{bool, PackageSource, ?string, bool, TargetPackageAction, TargetPackageReason}> */
	public static function managed_release_states(): iterable {
		yield 'matching release' => array( true, PackageSource::RELEASE_ASSET, 'stable', false, TargetPackageAction::MANAGED, TargetPackageReason::ALREADY_MANAGED );
		yield 'different release channel' => array( true, PackageSource::RELEASE_ASSET, 'prerelease', false, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT );
		yield 'local branch vs blueprint release' => array( true, PackageSource::BRANCH, null, false, TargetPackageAction::PROTECTED, TargetPackageReason::MANAGEMENT_CONFLICT );
		yield 'missing release configuration' => array( true, PackageSource::RELEASE_ASSET, null, false, TargetPackageAction::PROTECTED, TargetPackageReason::MALFORMED_MANAGEMENT );
		yield 'malformed release configuration' => array( true, PackageSource::RELEASE_ASSET, null, true, TargetPackageAction::PROTECTED, TargetPackageReason::MALFORMED_MANAGEMENT );
		yield 'stale release record' => array( false, PackageSource::RELEASE_ASSET, 'stable', false, TargetPackageAction::PROTECTED, TargetPackageReason::STALE_MANAGEMENT );
	}

	/** @param list<object{type: int, package: string, source: string, provider: string, provider_repository_id: string}> $existing_source_rows */
	#[DataProvider( 'deterministic_review_blockers' )]
	public function test_review_surfaces_deterministic_layout_self_update_and_source_conflict_blockers( BlueprintPackage $package, bool $installed, array $existing_source_rows, TargetPackageReason $expected_reason ): void {
		$database       = new RepositorySourceGuardDatabase();
		$database->rows = $existing_source_rows;
		$guard          = new RepositorySourceGuard( $database, $this->createStub( Database::class ) );
		$reviewer       = $this->reviewer( $this->plugin_stub( $installed, false ), source_guard: $guard );

		self::assert_review_outcome( $reviewer->review_package( $package ), TargetPackageAction::BLOCKED, $expected_reason );
	}

	/** @return iterable<string, array{BlueprintPackage, bool, list<object{type: int, package: string, source: string, provider: string, provider_repository_id: string}>, TargetPackageReason}> */
	public static function deterministic_review_blockers(): iterable {
		yield 'single-file plugin install' => array( self::blueprint_package( identifier: 'hello.php', display_name: 'Hello', repository: 'owner/hello' ), false, array(), TargetPackageReason::UNSUPPORTED_PACKAGE_LAYOUT );
		yield 'single-file plugin adopt' => array( self::blueprint_package( identifier: 'hello.php', display_name: 'Hello', repository: 'owner/hello' ), true, array(), TargetPackageReason::UNSUPPORTED_PACKAGE_LAYOUT );
		yield 'booster self plugin' => array( self::blueprint_package( identifier: 'ran-booster/ran-booster.php', display_name: 'Booster', repository: 'owner/ran-booster' ), true, array(), TargetPackageReason::SELF_UPDATE_BLOCKED );
		yield 'booster case-colliding folder' => array( self::blueprint_package( identifier: 'RAN-Booster/other.php', display_name: 'Booster', repository: 'owner/ran-booster' ), false, array(), TargetPackageReason::SELF_UPDATE_BLOCKED );
		yield 'listed bitbucket extension adopt' => array( self::blueprint_package( identifier: 'ran-booster-bitbucket/ran-booster-bitbucket.php', display_name: 'RAN Booster for Bitbucket Cloud', repository: 'RocketsAreNostalgic/ran-booster-bitbucket' ), true, array(), TargetPackageReason::SELF_UPDATE_BLOCKED );
		yield 'listed bitbucket extension case-colliding install' => array( self::blueprint_package( identifier: 'RAN-Booster-Bitbucket/other.php', display_name: 'RAN Booster for Bitbucket Cloud', repository: 'RocketsAreNostalgic/ran-booster-bitbucket' ), false, array(), TargetPackageReason::SELF_UPDATE_BLOCKED );
		yield 'listed migrator extension adopt' => array( self::blueprint_package( identifier: 'ran-booster-wp-pusher-migrator/ran-booster-wp-pusher-migrator.php', display_name: 'RAN Booster Migrator for WP Pusher', repository: 'RocketsAreNostalgic/ran-booster-wp-pusher-migrator' ), true, array(), TargetPackageReason::SELF_UPDATE_BLOCKED );
		yield 'branch targeting release-managed repo' => array( self::blueprint_package( identifier: 'other/other.php', display_name: 'Other' ), false, array( self::source_row( PackageSource::RELEASE_ASSET->value ) ), TargetPackageReason::REPOSITORY_SOURCE_CONFLICT );
		yield 'release targeting branch-managed repo' => array( self::blueprint_package( identifier: 'other/other.php', display_name: 'Other', branch: '', release_configuration: new ManagedReleaseConfiguration( 'other', 'other.php' ) ), false, array( self::source_row( PackageSource::BRANCH->value ) ), TargetPackageReason::REPOSITORY_SOURCE_CONFLICT );
	}

	#[DataProvider( 'release_configuration_states' )]
	public function test_release_configuration_is_not_guessed( string $mode, string $state ): void {
		$plugins = $this->plugin_stub( true, true, $this->managed_package( 'repository-id', PackageSource::RELEASE_ASSET ) );
		$store   = $this->release_store_stub( 'valid' === $mode ? 'stable' : null, 'malformed' === $mode ? new \RuntimeException( 'malformed' ) : null );
		$report  = $this->reviewer( $plugins, store: $store )->compare_local( self::blueprint_package() );

		self::assertSame( $state, $report['state'] );
		self::assertSame( 'different' === $state ? array( 'source' ) : array(), $report['differences'] );
		if ( 'unavailable' === $state ) {
			self::assertNull( $report['current'] );
		}
	}

	/** @return iterable<string,array{string,string}> */
	public static function release_configuration_states(): iterable {
		yield 'release versus branch' => array( 'valid', 'different' );
		yield 'missing configuration' => array( 'missing', 'unavailable' );
		yield 'malformed configuration' => array( 'malformed', 'unavailable' );
	}

	public function test_selection_and_observed_version_do_not_claim_installed_equality(): void {
		$plugins = $this->plugin_stub( true, true, $this->managed_package( 'repository-id' ) );
		$package = self::blueprint_package_from_overrides(
			array(
				'selection'    => self::COMMIT_SELECTION,
				'requirements' => self::installed_header_requirements(),
			)
		);
		$report  = $this->reviewer( $plugins )->compare_local( $package );

		self::assertSame( 'matching', $report['state'] );
		self::assertSame( 'unknown', $report['installed_equality'] );
		self::assertSame( self::COMMIT_SELECTION, $report['requested_selection'] );
		self::assertArrayNotHasKey( 'selection', $report['requested'] );
		self::assertArrayNotHasKey( 'requirements', $report['requested'] );
	}

	public function test_theme_comparison_reads_fresh_local_management(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'is_installed' );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::exactly( 2 ) )->method( 'is_installed' )->with( 'example' )->willReturn( false, true );
		$themes->expects( self::exactly( 2 ) )->method( 'has_management_record' )->with( 'example' )->willReturn( false );
		$package  = self::blueprint_package( type: 'theme', identifier: 'example' );
		$reviewer = $this->reviewer( $plugins, $themes );
		$absent   = $reviewer->compare_local( $package );

		self::assertSame( 'absent', $absent['state'] );
		self::assertNull( $absent['requested_selection'] );
		self::assertSame( 'unmanaged', $reviewer->compare_local( $package )['state'] );
	}

	public function test_installed_header_observations_do_not_block_ordinary_branch_review(): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::exactly( 2 ) )->method( 'is_installed' )->willReturn( false );
		$plugins->expects( self::exactly( 2 ) )->method( 'has_management_record' )->willReturn( false );
		$overrides = array( 'requirements' => self::installed_header_requirements( array( 'requires_php' => '99.0' ) ) );
		$reviewer  = $this->reviewer( $plugins );

		self::assert_review_outcome( $reviewer->review_package( self::blueprint_package_from_overrides( $overrides ) ), TargetPackageAction::INSTALL, TargetPackageReason::NONE );
		$overrides['selection'] = self::COMMIT_SELECTION;
		self::assertSame( TargetPackageAction::INSTALL, $reviewer->review_package( self::blueprint_package_from_overrides( $overrides ) )->action );
	}

	#[DataProvider( 'selected_local_states' )]
	public function test_exact_selection_only_allows_absent_unmanaged_initial_targets( bool $installed, bool $managed ): void {
		$plugins = $this->plugin_stub( $installed, $managed, $this->managed_package( 'repository-id' ) );
		$package = self::blueprint_package_from_overrides( array( 'selection' => self::COMMIT_SELECTION ) );

		self::assert_review_outcome(
			$this->reviewer( $plugins )->review_package( $package ),
			! $installed && ! $managed ? TargetPackageAction::INSTALL : TargetPackageAction::BLOCKED,
			! $installed && ! $managed ? TargetPackageReason::NONE : TargetPackageReason::UNSUPPORTED_BLUEPRINT_OPERATION
		);
	}

	/** @return iterable<string,array{bool,bool}> */
	public static function selected_local_states(): iterable {
		yield 'absent unmanaged' => array( false, false );
		yield 'installed unmanaged' => array( true, false );
		yield 'absent managed' => array( false, true );
		yield 'installed managed' => array( true, true );
	}

	#[DataProvider( 'selected_repository_groups' )]
	public function test_selected_repository_conflicts_use_existing_source_exclusivity( bool $first_release, bool $second_release, string $second_provider, string $second_id, string $second_locator, bool $conflict ): void {
		$plugins = $this->createMock( PluginRepository::class );
		$plugins->expects( self::never() )->method( 'is_installed' );
		$plugins->expects( self::never() )->method( 'has_management_record' );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::never() )->method( 'is_installed' );
		$themes->expects( self::never() )->method( 'has_management_record' );
		$packages = array(
			self::blueprint_package( branch: $first_release ? '' : 'main', subdirectory: $first_release ? null : 'plugins/example', release_configuration: $first_release ? new ManagedReleaseConfiguration( 'example', 'example.php' ) : null ),
			self::blueprint_package( type: 'theme', identifier: 'theme', display_name: 'Theme', provider: $second_provider, provider_repository_id: $second_id, repository: $second_locator, branch: $second_release ? '' : 'main', subdirectory: $second_release ? null : 'themes/theme', release_configuration: $second_release ? new ManagedReleaseConfiguration( 'theme', 'style.css' ) : null ),
		);
		$reviewer = $this->reviewer( $plugins, $themes );

		self::assertSame( $conflict ? array_fill_keys( array( 0, 1 ), true ) : array(), $reviewer->repository_conflicts( new PackageBlueprint( $packages ) ) );
		self::assertSame( array(), $reviewer->repository_conflicts( new PackageBlueprint( array( $packages[0] ) ) ) );
		self::assertSame( array(), $reviewer->repository_conflicts( new PackageBlueprint( array( $packages[1] ) ) ) );
	}

	/** @return iterable<string,array{bool,bool,string,string,string,bool}> */
	public static function selected_repository_groups(): iterable {
		yield 'multiple branch subdirectories remain legal' => array( false, false, 'gh', 'repository-id', 'owner/repository', false );
		yield 'branch then release conflicts' => array( false, true, 'gh', 'repository-id', 'owner/repository', true );
		yield 'release then branch conflicts' => array( true, false, 'gh', 'repository-id', 'owner/repository', true );
		yield 'two releases conflict' => array( true, true, 'gh', 'repository-id', 'owner/repository', true );
		yield 'provider identity is scoped' => array( true, true, 'bb', 'repository-id', 'owner/repository', false );
		yield 'stable identity survives locator rename' => array( false, true, 'gh', 'repository-id', 'renamed/repository', true );
		yield 'different stable IDs are not silently unified by locator' => array( false, true, 'gh', 'different-id', 'owner/repository', false );
		yield 'stable IDs are case sensitive' => array( false, true, 'gh', 'Repository-id', 'owner/repository', false );
	}

	public function test_maximum_selected_set_reports_only_conflicting_groups_and_recomputes_after_subset_change(): void {
		$packages = array();
		for ( $index = 0; $index < PackageBlueprint::MAX_PACKAGES; ++$index ) {
			$slug       = 'package-' . $index;
			$release    = 127 === $index;
			$packages[] = self::blueprint_package( identifier: $slug . '/plugin.php', display_name: $slug, provider_repository_id: 126 <= $index ? 'shared-id' : 'repository-' . $index, repository: 'owner/' . $slug, branch: $release ? '' : 'main', release_configuration: $release ? new ManagedReleaseConfiguration( $slug, 'plugin.php' ) : null );
		}
		$reviewer = $this->reviewer();

		self::assertSame( array_fill_keys( array( 126, 127 ), true ), $reviewer->repository_conflicts( new PackageBlueprint( $packages ) ) );
		array_pop( $packages );
		self::assertSame( array(), $reviewer->repository_conflicts( new PackageBlueprint( $packages ) ) );
		self::assertSame( array(), $reviewer->repository_conflicts( new PackageBlueprint( array() ) ) );
	}

	private static function blueprint_package(
		string $type = 'plugin',
		string $identifier = 'example/example.php',
		string $display_name = 'Example',
		string $provider = 'gh',
		string $provider_repository_id = 'repository-id',
		string $repository = 'owner/repository',
		string $branch = 'main',
		?string $subdirectory = null,
		?ManagedReleaseConfiguration $release_configuration = null
	): BlueprintPackage {
		return new BlueprintPackage( $type, $identifier, $display_name, $provider, $provider_repository_id, $repository, $branch, $subdirectory, $release_configuration );
	}

	/** @param array<string, mixed> $overrides */
	private static function blueprint_package_from_overrides( array $overrides ): BlueprintPackage {
		return BlueprintPackage::from_array( array_merge( self::blueprint_package()->to_array(), $overrides ) );
	}

	/**
	 * @param array<string, string> $declarations
	 * @return array{basis: string, observed_identity: array{version: string}, declarations: array<string, string>}
	 */
	private static function installed_header_requirements( array $declarations = array() ): array {
		return array(
			'basis'             => 'installed_headers',
			'observed_identity' => array( 'version' => '1.0.0' ),
			'declarations'      => $declarations,
		);
	}

	/** @return object{type: int, package: string, source: string, provider: string, provider_repository_id: string} */
	private static function source_row( string $source ): object {
		return (object) array(
			'type'                   => 1,
			'package'                => 'existing/existing.php',
			'source'                 => $source,
			'provider'               => 'gh',
			'provider_repository_id' => 'repository-id',
		);
	}

	private static function storage_failure( string $failure ): PackageStorageFailure {
		return 'duplicate' === $failure ? PackageStorageFailure::duplicate_package_rows() : PackageStorageFailure::invalid_provider_identity();
	}

	private static function assert_review_outcome( BlueprintPlanItem $item, TargetPackageAction $action, TargetPackageReason $reason ): void {
		self::assertSame( $action, $item->action );
		self::assertSame( $reason, $item->reason );
	}

	private function plugin_stub( bool $installed, bool $managed, ?Package $package = null, ?\Throwable $failure = null ): PluginRepository {
		$plugins = $this->createStub( PluginRepository::class );
		$plugins->method( 'is_installed' )->willReturn( $installed );
		$plugins->method( 'has_management_record' )->willReturn( $managed );
		if ( null !== $failure ) {
			$plugins->method( 'booster_plugin_from_file' )->willThrowException( $failure );
		} elseif ( null !== $package ) {
			$plugins->method( 'booster_plugin_from_file' )->willReturn( $package );
		}

		return $plugins;
	}

	private function release_store_stub( ?string $channel = null, ?\Throwable $failure = null ): ManagedReleaseStore {
		$store = $this->createStub( ManagedReleaseStore::class );
		if ( null !== $failure ) {
			$store->method( 'configuration' )->willThrowException( $failure );
		} else {
			$store->method( 'configuration' )->willReturn( null === $channel ? null : new ManagedReleaseConfiguration( 'example', 'example.php', $channel ) );
		}

		return $store;
	}

	private function reviewer(
		?PluginRepository $plugins = null,
		?ThemeRepository $themes = null,
		?ManagedReleaseStore $store = null,
		?RepositorySourceGuard $source_guard = null
	): BlueprintReviewer {
		return new BlueprintReviewer(
			$plugins ?? $this->createStub( PluginRepository::class ),
			$themes ?? $this->createStub( ThemeRepository::class ),
			$store ?? new ManagedReleaseStore(),
			source_guard: $source_guard
		);
	}

	private function managed_package( string $provider_repository_id, PackageSource $source = PackageSource::BRANCH ): Package {
		$package = $this->createStub( Package::class );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_identifier' )->willReturn( 'example/example.php' );
		$package->method( 'get_display_name' )->willReturn( 'Example' );
		$package->method( 'get_provider_code' )->willReturn( 'gh' );
		$package->method( 'get_provider_repository_id' )->willReturn( $provider_repository_id );
		$package->method( 'get_repository' )->willReturn( new ManagedRepository( 'gh', 'owner/repository', $provider_repository_id, 'main' ) );
		$package->method( 'get_branch' )->willReturn( 'main' );
		$package->method( 'get_subdirectory' )->willReturn( null );

		return $package;
	}
}
