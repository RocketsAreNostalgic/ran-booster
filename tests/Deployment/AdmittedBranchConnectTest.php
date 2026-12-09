<?php

declare(strict_types=1);


namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/AdmittedBranchExecutionTest.php';
require_once __DIR__ . '/AdmittedBranchConnectWordPressFunctions.php';

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Plugin;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;

/** Branch Connect replaces an unmanaged package through the runner's update path and adopts it under the lock (#1424). */
final class AdmittedBranchConnectTest extends TestCase {
	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private ConnectPluginRepository $plugins;
	private int $random_byte = 1;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated test assigns the WordPress database double required by the updater lock.
		$GLOBALS['wpdb'] = $this->database;
		$this->attempts  = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-09 12:00:00 UTC' ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( \RAN\Storage\Database::class )
		);
		$this->plugins   = new ConnectPluginRepository();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_connect_declares_an_update_of_the_exact_installed_package(): void {
		$declaration = $this->adapter( static fn (): bool => true )->declaration();

		self::assertSame( 'update', $declaration->operation );
		self::assertSame( 'example', $declaration->slug );
		self::assertSame( 'example/example.php', $declaration->installed_identifier );
		self::assertNull( $declaration->expected_identifier );
	}

	public function test_an_install_without_the_admitting_check_is_an_ordinary_install(): void {
		$declaration = $this->adapter( null )->declaration();

		self::assertSame( 'install', $declaration->operation );
		self::assertSame( 'example/example.php', $declaration->expected_identifier );
	}

	public function test_only_a_manual_install_with_an_expected_identity_can_connect(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The connect attempt is invalid.' );

		new AdmittedBranchHostAdapter(
			$this->attempt( null ),
			$this->attempts,
			$this->plugins,
			new BoundaryThemeRepository(),
			new ProviderRegistry(),
			new RepositorySourceGuard( $this->database, $this->createStub( \RAN\Storage\Database::class ) ),
			new WordPressUpdaterLock(),
			new WordPressCorePackageExecutor(),
			sys_get_temp_dir() . '/ran-booster-admitted-branch-maintenance',
			static fn (): bool => true
		);
	}

	public function test_a_deployed_connect_adopts_the_package_before_the_lock_is_released(): void {
		$adapter = $this->adapter( static fn (): bool => true );

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $adapter->run( static fn (): string => DeploymentOutcome::CODE_DEPLOYED ) );
		self::assertSame( array( 'example/example.php' ), $this->plugins->adopted );
	}

	public function test_files_replaced_without_a_management_record_are_persistence_uncertain(): void {
		$this->plugins->adoption = PackageMutationResult::failed( PackageStorageOperation::INSERT, 'ran_booster_storage_failed', 'Storage failed.' );
		$adapter                 = $this->adapter( static fn (): bool => true );

		self::assertSame( DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, $adapter->run( static fn (): string => DeploymentOutcome::CODE_DEPLOYED ) );
	}

	public function test_a_failed_connect_is_never_adopted(): void {
		$adapter = $this->adapter( static fn (): bool => true );

		self::assertSame( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED, $adapter->run( static fn (): string => DeploymentOutcome::CODE_DOWNGRADE_BLOCKED ) );
		self::assertSame( array(), $this->plugins->adopted );
	}

	public function test_a_package_managed_since_the_form_opened_is_not_replaced(): void {
		$adapter                = $this->adapter( static fn (): bool => true );
		$this->plugins->managed = true;

		try {
			$adapter->frozen_target( $adapter->declaration(), false );
			self::fail( 'A package managed since the form opened must not be replaced.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome_code );
		}
	}

	public function test_a_target_that_is_no_longer_ready_is_not_replaced(): void {
		$adapter = $this->adapter( static fn (): bool => false );

		try {
			$adapter->frozen_target( $adapter->declaration(), false );
			self::fail( 'A package that no longer passes the request checks must not be replaced.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome_code );
		}
	}

	private function attempt( ?string $expected_identifier ): DeploymentAttempt {
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::MANUAL,
			7,
			null,
			null,
			null,
			null,
			$expected_identifier
		);

		return $this->attempts->admit_and_claim_manual( 'install', 'plugin', 'gh', 'R_example', $request, 'main', 'branch', 1 );
	}

	private function adapter( ?\Closure $ready ): AdmittedBranchHostAdapter {
		return new AdmittedBranchHostAdapter(
			$this->attempt( 'example/example.php' ),
			$this->attempts,
			$this->plugins,
			new BoundaryThemeRepository(),
			new ProviderRegistry(),
			new RepositorySourceGuard( $this->database, $this->createStub( \RAN\Storage\Database::class ) ),
			new WordPressUpdaterLock(),
			new WordPressCorePackageExecutor(),
			sys_get_temp_dir() . '/ran-booster-admitted-branch-maintenance',
			$ready
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ConnectPluginRepository extends PluginRepository {
	public bool $managed                    = false;
	public ?PackageMutationResult $adoption = null;
	/** @var list<string> */
	public array $adopted = array();
	public function __construct() {}
	public function installed_plugin_from_file( string $file ): Plugin {
		return Plugin::from_wp_array(
			$file,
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
	}
	public function is_installed( string $identifier ): bool {
		return 'example/example.php' === $identifier;
	}
	/** @phpstan-pure */
	public function has_management_record( mixed $identifier ): bool {
		unset( $identifier );

		return $this->managed;
	}
	public function adopt( Plugin $plugin ): PackageMutationResult {
		if ( null !== $this->adoption ) {
			return $this->adoption;
		}
		$this->adopted[] = (string) $plugin->get_identifier();
		return PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
}
