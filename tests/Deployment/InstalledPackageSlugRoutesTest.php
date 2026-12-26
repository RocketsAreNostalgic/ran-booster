<?php
/**
 * End-to-end installed-package slug and route proofs across manual, bulk, webhook, and link flows.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;
use RAN\{AdoptionIdentity, ManagedRepository, Package, PackageOperation, PackageOperationService, PackageSource, Plugin, Theme};
use RAN\Admin\{BulkPackageAction, BulkPackageActionService, BulkPackageResult};
use RAN\Deployment\{DeploymentAttemptRepository, DeploymentCheckFailure, DeploymentCoordinator, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState, DeploymentStorageFailure, PackageSourceGate, WordPressWorkerWakeup};
use RAN\PackageRemoval\{PackageRemovalGateway, PackageRemovalService};
use RAN\RepositoryProvider\{PreparedArchive, ProviderCode, ProviderMetadata, ProviderRegistry, PushEvent, RepositoryProvider, WebhookEnvelope, WebhookNormalizer};
use RAN\Secrets\SecretsFile;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\{Database, PackageMutationResult, PackageStorageFailure, PackageStorageOperation, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeNotFound, ThemeRepository};
use RAN\Tests\RepositoryProvider\Support\InertWebhookPolicy;
use RAN\Tests\Support\{AssertsExceptions, RepositorySourceGuardDatabase};
use RAN\Webhook\{SignedWebhookVerifier, WebhookProcessor};
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use SplFileInfo;
use WP_Theme;
use ZipArchive;

/** Real admission, archive acquisition and branch execution; WordPress mutation is observed at its executor seam. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class InstalledPackageSlugRoutesTest extends TestCase {
	use AssertsExceptions;

	private const ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	/** @var PluginRepository&\PHPUnit\Framework\MockObject\MockObject */
	private PluginRepository $plugins;
	/** @var ThemeRepository&\PHPUnit\Framework\MockObject\MockObject */
	private ThemeRepository $themes;
	private ProviderRegistry $providers;
	/** @var RepositoryProvider&WebhookNormalizer&\PHPUnit\Framework\MockObject\MockObject */
	private RepositoryProvider $provider;
	private RepositorySourceGuard $source_guard;
	private string $directory;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';
		require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Support/WpThemeStub.php';
		require_once __DIR__ . '/PackageMutationGuardWordPressFunctions.php';
		require_once __DIR__ . '/DeploymentWorkerPhpFunctions.php';
		require_once __DIR__ . '/../Storage/StorageTestEnvironment.php';
		require_once __DIR__ . '/../Support/RepositoryAdminWordPressFunctions.php';
		require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
		$this->directory = sys_get_temp_dir() . '/installed-slug-' . bin2hex( random_bytes( 8 ) );
		foreach ( array( $this->directory, ABSPATH . 'wp-admin/includes', WP_CONTENT_DIR, WP_PLUGIN_DIR, get_theme_root() ) as $path ) {
			if ( ! is_dir( $path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Create only isolated PHPUnit fixture directories.
				self::assertTrue( mkdir( $path, 0700, true ) );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated empty WordPress bootstrap fixture.
		file_put_contents( ABSPATH . 'wp-admin/includes/file.php', "<?php\n" );
		$GLOBALS['ran_booster_admitted_temp_root']      = $this->directory;
		$GLOBALS['ran_booster_storage_test_options']    = array();
		$GLOBALS['ran_booster_admitted_http_responses'] = array( 200 );
		$GLOBALS['ran_booster_worker_doing_cron']       = true;
		$this->database                                 = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database double supplies the real updater lock.
		$GLOBALS['wpdb'] = $this->database;
		$provider        = $this->createMockForIntersectionOfInterfaces( array( RepositoryProvider::class, WebhookNormalizer::class ) );
		self::assertInstanceOf( RepositoryProvider::class, $provider );
		self::assertInstanceOf( WebhookNormalizer::class, $provider );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'get_webhook_policy' )->willReturn( new InertWebhookPolicy( ProviderCode::parse( 'gh' ), array( 'x-fixture-signature' ) ) );
		$provider->method( 'normalize_webhook' )->willReturn( WebhookEnvelope::events( new PushEvent( ProviderCode::parse( 'gh' ), 'owner/example', 'R_example', 'main', str_repeat( 'a', 40 ), 'installed-slug-delivery' ) ) );
		$this->providers    = new ProviderRegistry( array( $provider ) );
		$this->provider     = $provider;
		$this->attempts     = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			database_lifecycle: $this->createStub( Database::class )
		);
		$this->plugins      = $this->createMock( PluginRepository::class );
		$this->themes       = $this->createMock( ThemeRepository::class );
		$this->source_guard = new RepositorySourceGuard( new RepositorySourceGuardDatabase(), $this->createStub( Database::class ) );
		WordPressWorkerWakeupCron::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_wp_theme_stub_data'] );
		$this->remove_tree( $this->directory );
	}

	/** @return iterable<string, array{string, string}> */
	public static function manual_update_refusals(): iterable {
		yield 'stale form' => array( 'stale', DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED );
		yield 'package disabled for deployments' => array( 'disabled', DeploymentOutcome::CODE_POLICY_BLOCKED );
		yield 'release-managed package' => array( 'release', DeploymentOutcome::CODE_DEPLOYMENT_RELEASE_SOURCE_BLOCKED );
		yield 'file modifications disabled' => array( 'file_mods', DeploymentOutcome::CODE_DEPLOYMENT_FILE_MODS_DISABLED );
		yield 'unregistered provider' => array( 'provider_unregistered', DeploymentOutcome::CODE_PROVIDER_UNREGISTERED );
	}

	#[DataProvider( 'manual_update_refusals' )]
	public function test_a_manual_update_refused_before_admission_carries_its_closed_code( string $scenario, string $code ): void {
		$package = $this->package( 'plugin', 'mypackage', 'packages/MyPackage' );
		$this->inventory( 'plugin', $package );
		$expected = array();
		if ( 'disabled' === $scenario ) {
			$package->set_deployment_policy( DeploymentPolicy::DISABLED );
			$expected = array( 'expected_deployment_policy' => 'disabled' );
		} elseif ( 'release' === $scenario ) {
			$package->set_source( PackageSource::RELEASE_ASSET, 1 );
			$expected = array( 'expected_source' => 'release_asset' );
		} elseif ( 'file_mods' === $scenario ) {
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = false;
		} elseif ( 'provider_unregistered' === $scenario ) {
			$this->providers = new ProviderRegistry();
		}
		$command = $this->update_command( 'plugin', $package, $expected );
		if ( 'stale' === $scenario ) {
			$package->set_deployment_policy( DeploymentPolicy::MANUAL );
		}

		$coordinator = $this->coordinator( $this->createMock( WordPressCorePackageExecutor::class ) );
		$failure     = self::assert_throws( DeploymentCheckFailure::class, static fn () => $coordinator->execute_manual( $command ), $scenario );
		self::assertSame( $code, $failure->outcome_code, $scenario );
		self::assertFalse( $coordinator->last_manual_attempt_admitted() );
		self::assertSame( array(), $this->database->rows, 'Nothing is admitted or recorded.' );
	}

	public function test_a_manual_install_refused_for_an_unregistered_provider_carries_its_closed_code(): void {
		$this->providers = new ProviderRegistry();
		$coordinator     = $this->coordinator( $this->createMock( WordPressCorePackageExecutor::class ) );
		$command         = PackageOperation::from_input( 'install-plugin', $this->install_input() );
		$failure         = self::assert_throws(
			DeploymentCheckFailure::class,
			static fn () => $coordinator->execute_manual( $command ),
			'An unregistered provider must refuse a manual install before admission.'
		);
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_UNREGISTERED, $failure->outcome_code );
		self::assertFalse( $coordinator->last_manual_attempt_admitted() );
		self::assertSame( array(), $this->database->rows, 'Nothing is admitted or recorded.' );
	}

	public function test_a_manual_update_for_an_unlinked_package_carries_snapshot_changed_while_storage_errors_propagate(): void {
		$plugin = $this->package( 'plugin', 'mypackage', 'packages/MyPackage' );
		$theme  = $this->package( 'theme', 'mytheme', 'packages/MyTheme' );
		$this->plugins->method( 'booster_plugin_from_file' )->willThrowException( new PluginNotFound( 'Unlinked.' ) );
		$this->themes->method( 'booster_theme_from_stylesheet' )->willThrowException( new ThemeNotFound( 'Unlinked.' ) );
		$coordinator = $this->coordinator( $this->createMock( WordPressCorePackageExecutor::class ) );

		foreach ( array(
			'plugin' => $this->update_command( 'plugin', $plugin ),
			'theme'  => $this->update_command( 'theme', $theme ),
		) as $type => $command ) {
			$failure = self::assert_throws( DeploymentCheckFailure::class, static fn () => $coordinator->execute_manual( $command ), $type );
			self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome_code, $type );
		}

		$this->plugins = $this->createMock( PluginRepository::class );
		$storage_error = PackageStorageFailure::query_failed();
		$this->plugins->method( 'booster_plugin_from_file' )->willThrowException( $storage_error );
		$caught = self::assert_throws(
			PackageStorageFailure::class,
			fn () => $this->coordinator( $this->createMock( WordPressCorePackageExecutor::class ) )->execute_manual( $this->update_command( 'plugin', $plugin ) ),
			'Genuine storage failure must propagate.'
		);
		self::assertSame( $storage_error, $caught );
		self::assertSame( array(), $this->database->rows, 'Nothing is admitted or recorded.' );
	}

	public function test_a_manual_install_and_update_refuse_an_invalid_archive_limit_constant_with_its_closed_code(): void {
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', 512 );
		$package = $this->package( 'plugin', 'mypackage', 'packages/MyPackage' );
		$this->inventory( 'plugin', $package );
		$coordinator = $this->coordinator( $this->createMock( WordPressCorePackageExecutor::class ) );

		foreach ( array(
			'install' => PackageOperation::from_input( 'install-plugin', $this->install_input() ),
			'update'  => $this->update_command( 'plugin', $package ),
		) as $route => $command ) {
			$failure = self::assert_throws( DeploymentCheckFailure::class, static fn () => $coordinator->execute_manual( $command ), $route );
			self::assertSame( DeploymentOutcome::CODE_ARCHIVE_LIMIT_INVALID, $failure->outcome_code, $route );
			self::assertFalse( $coordinator->last_manual_attempt_admitted(), $route );
		}
		self::assertSame( array(), $this->database->rows, 'Nothing is admitted or recorded.' );
	}

	public function test_transactional_snapshot_drift_refuses_manual_update_with_snapshot_changed_while_storage_error_stays_storage_failure(): void {
		$package    = $this->package( 'plugin', 'mypackage', 'packages/MyPackage' );
		$identifier = (string) $package->get_identifier();
		$this->inventory( 'plugin', $package );
		$this->seed_management_row( $package, 'release-v2', 2 );
		$coordinator = $this->coordinator( $this->createMock( WordPressCorePackageExecutor::class ) );

		$failure = self::assert_throws(
			DeploymentCheckFailure::class,
			fn () => $coordinator->execute_manual( $this->update_command( 'plugin', $package ) ),
			'Transactional snapshot drift must refuse manual update.'
		);
		self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome_code );
		self::assertFalse( $coordinator->last_manual_attempt_admitted() );
		self::assertSame( array(), $this->database->rows );
		self::assertContains( 'ROLLBACK', $this->database->queries );

		$this->database->management_rows[ $identifier ]['branch']          = 'main';
		$this->database->management_rows[ $identifier ]['source_revision'] = 1;
		$this->database->fail_insert                                       = true;
		self::assert_throws(
			DeploymentStorageFailure::class,
			fn () => $coordinator->execute_manual( $this->update_command( 'plugin', $package ) ),
			'Genuine storage failure must stay DeploymentStorageFailure.'
		);
		self::assertFalse( $coordinator->last_manual_attempt_admitted() );
		self::assertSame( array(), $this->database->rows );
	}

	/** @return iterable<string, array{string, string, string, string}> */
	public static function update_routes(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'packages/MyPackage', 'packages/renamed-source' ) as $subdirectory ) {
				foreach ( array( 'manual', 'bulk', 'webhook' ) as $route ) {
					foreach ( array( 'mypackage', 'MyPackage' ) as $slug ) {
						yield "$type $subdirectory $route $slug" => array( $type, $subdirectory, $route, $slug );
					}
				}
			}
		}
	}

	#[DataProvider( 'update_routes' )]
	public function test_installed_folder_survives_every_update_route( string $type, string $subdirectory, string $route, string $slug ): void {
		$package    = $this->package( $type, $slug, $subdirectory );
		$identifier = (string) $package->get_identifier();
		$this->inventory( $type, $package );
		$this->seed_management_row( $package );
		$this->archive( $type, $subdirectory );
		$details  = array();
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::once() )->method( 'update_' . $type )->with(
			self::isInstanceOf( PreparedPackageArtifact::class ),
			$slug,
			$subdirectory,
			$identifier
		)->willReturnCallback(
			function ( PreparedPackageArtifact $artifact, string $actual_slug, ?string $source, string $installed ) use ( $type, &$package, $subdirectory, &$details ): CorePackageExecutionResult {
				self::assertSame( $subdirectory, $source );
				self::assertSame( $package->get_slug(), $actual_slug );
				self::assertSame( $package->get_identifier(), $installed );
				$probe = new WordPressCorePackageExecutor();
				foreach ( array(
					array( 'wrong-folder', $installed ),
					array( $actual_slug, 'plugin' === $type ? 'foreign/package.php' : 'foreign' ),
					array( strtoupper( $actual_slug ), $installed ),
				) as list( $probe_slug, $probe_installed ) ) {
					$probe_result = 'plugin' === $type
						? $probe->update_plugin( $artifact, $probe_slug, $source, $probe_installed )
						: $probe->update_theme( $artifact, $probe_slug, $source, $probe_installed );
					$details[]    = $probe_result->get_detail();
				}
				$package = $this->package( $type, $actual_slug, $subdirectory, '2.0.0' );
				return CorePackageExecutionResult::succeeded();
			}
		);
		$coordinator = $this->coordinator( $executor );
		if ( 'manual' === $route ) {
			$result = $coordinator->execute_manual( $this->update_command( $type, $package ) );
			self::assertSame( 'succeeded', $result['status'], $result['outcome_code'] );
		} else {
			if ( 'bulk' === $route ) {
				self::assertSame( 1, $this->queue_bulk_update( $coordinator, $type, $package )->queued );
			} else {
				$body    = 'installed folder update';
				$secret  = str_repeat( 's', 32 );
				$secrets = $this->createStub( SecretsFile::class );
				$secrets->method( 'webhook_materials' )->willReturn(
					array(
						'fixture' => array(
							'scope'        => 'repository',
							'target'       => 'owner/example',
							'authority_id' => 'R_example',
							'secret'       => $secret,
						),
					)
				);
				$processor = new WebhookProcessor( $this->providers, $coordinator, new SignedWebhookVerifier( $secrets ) );
				$response  = $processor->handle(
					'gh',
					static fn (): array => array(
						'body'    => $body,
						'headers' => array( 'x-fixture-signature' => 'sha256=' . hash_hmac( 'sha256', $body, $secret ) ),
					)
				);
				self::assertSame( 202, $response->get_status() );
				self::assertSame( array( 'message' => 'Webhook accepted.' ), $response->get_data() );
			}
			$attempt = $this->attempts->claim_next();
			self::assertNotNull( $attempt );
			self::assertSame( $slug, $attempt->get_request()->package_slug );
			self::assertSame( $subdirectory, $attempt->get_request()->subdirectory );
			$outcome = $coordinator->execute_claimed( $attempt );
			self::assertSame( DeploymentState::SUCCEEDED, $outcome->get_state(), $outcome->get_code() );
		}
		self::assertSame( $slug, $package->get_slug() );
		self::assertSame( array( 'identifier_mismatch', 'identifier_mismatch', 'identifier_mismatch' ), $details );
		self::assertSame( '2.0.0', $package->get_version() );
		self::assertSame( $identifier, $package->get_identifier() );
		self::assertSame( 'succeeded', $this->database->rows[0]['state'] );
		$request = DeploymentRequest::from_json( (string) $this->database->rows[0]['request_json'] );
		self::assertSame( $slug, $request->package_slug );
		self::assertSame( $subdirectory, $request->subdirectory );
	}

	public function test_a_site_that_pauses_branch_sources_refuses_every_route_and_rechecks_at_execution(): void {
		require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
		$package = $this->package( 'plugin', 'mypackage', 'packages/MyPackage' );
		$this->inventory( 'plugin', $package );
		$this->seed_management_row( $package );
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::never() )->method( self::anything() );
		$coordinator                                  = $this->coordinator( $executor );
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';

		foreach ( array(
			'install' => PackageOperation::from_input( 'install-plugin', $this->install_input() ),
			'update'  => $this->update_command( 'plugin', $package ),
		) as $route => $command ) {
			$failure = self::assert_throws( DeploymentCheckFailure::class, static fn () => $coordinator->execute_manual( $command ), $route );
			self::assertSame( DeploymentOutcome::CODE_SOURCE_PAUSED, $failure->outcome_code, $route );
		}
		$skipped = $this->queue_bulk_update( $coordinator, 'plugin', $package );
		self::assertSame( array( 0, array( 'paused' => 1 ) ), array( $skipped->queued, $skipped->skipped_by_reason ) );
		self::assertSame( array(), $this->database->rows, 'Nothing is admitted while paused.' );
		$push = new PushEvent( ProviderCode::parse( 'gh' ), 'owner/example', 'R_example', 'main', str_repeat( 'a', 40 ), 'paused-delivery' );
		self::assertSame( 0, $coordinator->accept_webhook( array( $push ), str_repeat( 'b', 64 ) )['accepted_targets'], 'A push to a paused package is accepted with nothing to run.' );
		self::assertSame( array( 'delivery' ), array_column( $this->database->rows, 'requested_ref' ), 'Only the delivery record is kept.' );
		$this->database->rows = array();

		// Queued while the saved setting allowed it; another request then turns it off. This request's
		// option cache still allows, so only the fresh read at the mutation fence sees the pause.
		$GLOBALS['ran_booster_general_preference_cached_option'] = array(
			'branch_sources'         => true,
			'branch_sources_address' => 'example.com',
		);
		self::assertSame( 1, $this->queue_bulk_update( $coordinator, 'plugin', $package )->queued );
		$this->database->option_rows[ GeneralPreferenceStore::OPTION_NAME ] = \RAN\Settings\maybe_serialize( array() );
		self::assertTrue( PackageSourceGate::allows( 'branch_sources' ), 'The cached read still allows.' );
		$attempt = $this->attempts->claim_next();
		self::assertNotNull( $attempt );
		$outcome = $coordinator->execute_claimed( $attempt );
		self::assertSame( array( DeploymentState::FAILED, DeploymentOutcome::CODE_SOURCE_PAUSED ), array( $outcome->get_state(), $outcome->get_code() ) );
	}

	/** @return iterable<string, array{string, bool, bool}> */
	public static function link_targets(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( false, true ) as $exact ) {
				foreach ( array( false, true ) as $managed ) {
					yield $type . ( $exact ? ' identifier' : ' slug' ) . ( $managed ? ' repeat' : ' fresh' ) => array( $type, $exact, $managed );
				}
			}
		}
	}

	#[DataProvider( 'link_targets' )]
	public function test_connect_existing_uses_installed_identity_by_slug_or_exact_identifier( string $type, bool $exact, bool $managed ): void {
		$package = $this->package( $type, 'mypackage', 'packages/MyPackage' );
		$this->inventory( $type, $package );
		$repository = 'plugin' === $type ? $this->plugins : $this->themes;
		$repository->expects( self::once() )->method( $exact ? ( 'plugin' === $type ? 'installed_plugin_from_file' : 'installed_theme_from_stylesheet' ) : 'from_slug' )
			->with( $exact ? $package->get_identifier() : 'mypackage' )->willReturn( $package );
		$repository->expects( self::once() )->method( 'adopt' )->with( $package )->willReturn(
			$managed
				? PackageMutationResult::conflict( PackageStorageOperation::INSERT, 'ran_booster_storage_adoption_conflict', 'Existing package management data was found.' )
				: PackageMutationResult::changed( PackageStorageOperation::INSERT )
		);
		$input                 = $this->install_input();
		$input['subdirectory'] = $exact ? 'packages/MyPackage' : 'packages/mypackage';
		$result                = $this->link_service()->execute(
			PackageOperation::from_input( 'install-' . $type, $input, true, $exact ? (string) $package->get_identifier() : null )
		);
		self::assertSame( $managed ? 'already-managed' : 'linked', $result['status'] );
		self::assertArrayHasKey( 'package', $result );
		self::assertSame( $package, $result['package'] ?? null );
		self::assertSame( 'mypackage', $package->get_slug() );
		self::assertSame( $input['subdirectory'], $package->get_subdirectory() );
	}

	/** @return iterable<string, array{string, string}> */
	public static function conflicting_management(): iterable {
		foreach ( array( 'plugin', 'theme' ) as $type ) {
			foreach ( array( 'identifier', 'provider', 'repository-id', 'repository', 'subdirectory' ) as $mismatch ) {
				yield "$type $mismatch" => array( $type, $mismatch );
			}
		}
	}

	#[DataProvider( 'conflicting_management' )]
	public function test_repeat_link_refuses_conflicting_management( string $type, string $mismatch ): void {
		$requested = $this->package( $type, 'mypackage', 'packages/MyPackage' );
		$existing  = $this->package(
			$type,
			'mypackage',
			'packages/MyPackage',
			identifier: 'identifier' === $mismatch ? ( 'plugin' === $type ? 'mypackage/foreign.php' : 'foreign-theme' ) : null
		);
		if ( 'subdirectory' === $mismatch ) {
			$existing->set_subdirectory( 'packages/foreign-source' );
		} elseif ( 'identifier' !== $mismatch ) {
			$existing->set_repository(
				new ManagedRepository(
					'provider' === $mismatch ? 'fixture' : 'gh',
					'repository' === $mismatch ? 'owner/other' : 'owner/example',
					'repository-id' === $mismatch ? 'R_other' : 'R_example',
					'main'
				)
			);
		}
		$this->inventory( $type, $requested, $existing );
		$repository = 'plugin' === $type ? $this->plugins : $this->themes;
		$repository->method( 'plugin' === $type ? 'installed_plugin_from_file' : 'installed_theme_from_stylesheet' )->willReturn( $requested );
		$repository->method( 'adopt' )->willReturn(
			PackageMutationResult::conflict(
				PackageStorageOperation::INSERT,
				'ran_booster_storage_adoption_conflict',
				'Existing package management data was found.'
			)
		);
		$service = $this->link_service();
		$this->expectException( PackageStorageFailure::class );
		$service->execute( PackageOperation::from_input( 'install-' . $type, $this->install_input(), true, (string) $requested->get_identifier() ) );
	}

	private function link_service(): PackageOperationService {
		$coordinator = $this->createMock( DeploymentCoordinator::class );
		$coordinator->expects( self::never() )->method( 'execute_manual' );
		$lock = new WordPressUpdaterLock();
		return new PackageOperationService(
			$this->plugins,
			$this->themes,
			$coordinator,
			new PackageRemovalService( $this->plugins, $this->themes, $this->createStub( PackageRemovalGateway::class ), $this->attempts, $lock ),
			$lock,
			$this->source_guard
		);
	}

	/** @return array<string, array{string}> */
	public static function package_types(): array {
		return array(
			'plugin' => array( 'plugin' ),
			'theme'  => array( 'theme' ),
		);
	}

	#[DataProvider( 'package_types' )]
	public function test_new_subdirectory_install_keeps_lowercase_destination( string $type ): void {
		$command = PackageOperation::from_input( 'install-' . $type, $this->install_input() );
		self::assertSame( 'mypackage', $command->package_slug );
		self::assertSame( 'packages/MyPackage', $command->subdirectory );
		$package = $this->package( $type, 'mypackage', 'packages/MyPackage' );
		$this->inventory( $type, $package );
		( 'plugin' === $type ? $this->plugins : $this->themes )->method( 'adopt' )->willReturn( PackageMutationResult::changed( PackageStorageOperation::INSERT ) );
		$this->archive( $type, 'packages/MyPackage' );
		$executor = $this->createMock( WordPressCorePackageExecutor::class );
		$executor->expects( self::once() )->method( 'install_' . $type )->with( self::isInstanceOf( PreparedPackageArtifact::class ), 'mypackage', 'packages/MyPackage' )->willReturnCallback(
			function () use ( $type, &$package ): CorePackageExecutionResult {
				$package = $this->package( $type, 'mypackage', 'packages/MyPackage', '2.0.0' );
				return CorePackageExecutionResult::succeeded();
			}
		);
		$result = $this->coordinator( $executor )->execute_manual( $command );
		self::assertSame( 'succeeded', $result['status'], $result['outcome_code'] );
	}

	private function inventory( string $type, Plugin|Theme &$package, Plugin|Theme|null $existing = null ): void {
		$repository = 'plugin' === $type ? $this->plugins : $this->themes;
		$current    = static function () use ( &$package ): Plugin|Theme {
			return $package;
		};
		$repository->method( 'from_slug' )->willReturnCallback( $current );
		$this->plugins->method( 'all_deployment_plugins' )->willReturnCallback( static fn (): array => 'plugin' === $type ? array( $package ) : array() );
		$this->themes->method( 'all_deployment_themes' )->willReturnCallback( static fn (): array => 'theme' === $type ? array( $package ) : array() );
		$repository->method( 'plugin' === $type ? 'booster_plugin_from_file' : 'booster_theme_from_stylesheet' )
			->willReturnCallback( static fn (): Plugin|Theme => $existing ?? $package );
		// An update re-reads only its exact installed target, so the folder must still hold it.
		$repository->method( 'plugin' === $type ? 'installed_plugin_from_file' : 'installed_theme_from_stylesheet' )
			->with( (string) $package->get_identifier() )
			->willReturnCallback( $current );
	}

	private function package(
		string $type,
		string $slug,
		string $subdirectory,
		string $version = '1.0.0',
		?string $identifier = null
	): Plugin|Theme {
		if ( 'plugin' === $type ) {
			$package = Plugin::from_wp_array( $identifier ?? $slug . '/package.php', array( 'Version' => $version ) );
		} else {
			$stylesheet = $identifier ?? $slug;
			$GLOBALS['ran_booster_wp_theme_stub_data'][ $stylesheet ] = array(
				'headers' => array(
					'Name'    => '',
					'Version' => $version,
				),
			);
			$package = Theme::from_wp_theme_object( new WP_Theme( $stylesheet ) );
		}
		$package->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$package->set_subdirectory( $subdirectory );
		$package->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$package->set_adoption_token( self::ADOPTION_TOKEN );
		return $package;
	}

	private function seed_management_row( Plugin|Theme $package, string $branch = 'main', int $source_revision = 1 ): void {
		$identifier                                     = (string) $package->get_identifier();
		$this->database->management[ $identifier ]      = (string) $package->get_adoption_token();
		$this->database->management_rows[ $identifier ] = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_example',
			'repository'             => 'owner/example',
			'branch'                 => $branch,
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => $package->get_subdirectory(),
			'deployment_policy'      => 'automatic',
			'source'                 => 'branch',
			'source_revision'        => $source_revision,
		);
	}

	private function queue_bulk_update( DeploymentCoordinator $coordinator, string $type, Plugin|Theme $package ): BulkPackageResult {
		$identifier = (string) $package->get_identifier();
		$service    = new BulkPackageActionService( $this->plugins, $this->themes, $this->providers, new SecretsFile(), $coordinator, new WordPressUpdaterLock() );
		return $service->execute(
			BulkPackageAction::from_input(
				$type,
				array(
					'bulk_action'     => BulkPackageAction::QUEUE_UPDATE,
					'identifiers'     => array( $identifier ),
					'adoption_tokens' => array( hash( 'sha256', $identifier ) => $package->get_adoption_token() ),
				)
			)
		);
	}

	/** @param array<string, string> $expected Overrides for the submitted snapshot. */
	private function update_command( string $type, Package $package, array $expected = array() ): PackageOperation {
		return PackageOperation::from_input(
			'update-' . $type,
			$expected + array(
				'plugin' === $type ? 'file' : 'stylesheet' => $package->get_identifier(),
				'repository'                               => 'owner/example',
				'expected_provider'                        => 'gh',
				'expected_provider_repository_id'          => 'R_example',
				'expected_repository'                      => 'owner/example',
				'expected_branch'                          => 'main',
				'expected_credential_id'                   => '',
				'expected_subdirectory'                    => $package->get_subdirectory(),
				'expected_private'                         => false,
				'expected_package_slug'                    => $package->get_slug(),
				'expected_deployment_policy'               => 'automatic',
				'expected_source'                          => 'branch',
				'expected_source_revision'                 => '1',
				'expected_adoption_token'                  => AdoptionIdentity::of( $package ),
			)
		);
	}

	/** @return array<string, string> */
	private function install_input(): array {
		return array(
			'repository'                          => 'owner/example',
			'provider'                            => 'gh',
			'provider_repository_id'              => 'R_example',
			'provider_repository_identity_source' => 'resolved',
			'branch'                              => 'main',
			'package_slug'                        => 'mypackage',
			'subdirectory'                        => 'packages/MyPackage',
			'deployment_policy'                   => 'automatic',
		);
	}

	private function archive( string $type, string $subdirectory ): void {
		$path = $this->directory . '/source.zip';
		$zip  = new ZipArchive();
		self::assertTrue( $zip->open( $path, ZipArchive::CREATE ) );
		$zip->addFromString( 'repository/' . $subdirectory . ( 'plugin' === $type ? '/package.php' : '/style.css' ), 'plugin' === $type ? "<?php\n/* Plugin Name: Example\nVersion: 2.0.0\n*/\n" : "/* Theme Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$GLOBALS['ran_booster_admitted_download_fixture'] = $path;
		$archive = $this->createStub( PreparedArchive::class );
		$archive->method( 'get_url' )->willReturn( 'https://example.test/source.zip' );
		$archive->method( 'get_resolved_ref' )->willReturn( str_repeat( 'a', 40 ) );
		$this->provider->expects( self::once() )->method( 'prepare_archive' )->willReturn( $archive );
	}

	private function coordinator( WordPressCorePackageExecutor $executor ): DeploymentCoordinator {
		return new DeploymentCoordinator( $this->attempts, $this->plugins, $this->themes, $this->providers, new WordPressWorkerWakeup( $this->attempts ), $this->directory . '/.maintenance', new WordPressUpdaterLock(), source_guard: $this->source_guard, branch_executor: $executor );
	}

	private function remove_tree( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( new FilesystemIterator( $path ) as $item ) {
			self::assertInstanceOf( SplFileInfo::class, $item );
			if ( $item->isDir() && ! $item->isLink() ) {
				$this->remove_tree( $item->getPathname() );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test's private fixtures.
				unlink( $item->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only this test's private fixtures.
		rmdir( $path );
	}
}
