<?php

declare(strict_types=1);


namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/AdmittedBranchExecutionTest.php';

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
use RAN\Storage\PluginNotFound;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeNotFound;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;

/** Branch Connect replaces an unmanaged package through the runner's update path and adopts it under the lock (#1424). */
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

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
		self::assertNull( $declaration->installed_identifier );
		self::assertNull( $declaration->expected_identifier );
	}

	#[RunInSeparateProcess]
	public function test_baseline_now_reads_the_unmanaged_installed_plugin_and_theme_for_connect(): void {
		require_once __DIR__ . '/AdmittedBranchPathsWordPressFunctions.php';
		$plugin_adapter     = $this->adapter( static fn (): bool => true );
		$plugin_declaration = $plugin_adapter->declaration();

		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.0.0',
				'active'     => false,
			),
			$plugin_adapter->baseline_now(
				$plugin_declaration,
				array(
					'identifier' => 'example/example.php',
					'version'    => '1.0.0',
					'active'     => false,
				)
			)
		);

		$theme_adapter     = new AdmittedBranchHostAdapter(
			$this->attempt( 'MixedTheme', 'theme' ),
			$this->attempts,
			$this->plugins,
			new ConnectThemeRepository(),
			new ProviderRegistry(),
			new RepositorySourceGuard( $this->database, $this->createStub( \RAN\Storage\Database::class ) ),
			new WordPressUpdaterLock(),
			new WordPressCorePackageExecutor(),
			sys_get_temp_dir() . '/ran-booster-admitted-branch-maintenance',
			static fn (): bool => true
		);
		$theme_declaration = $theme_adapter->declaration();

		self::assertSame(
			array(
				'identifier' => 'MixedTheme',
				'version'    => '2.1.0',
				'active'     => false,
			),
			$theme_adapter->baseline_now(
				$theme_declaration,
				array(
					'identifier' => 'MixedTheme',
					'version'    => '2.1.0',
					'active'     => false,
				)
			)
		);
	}

	#[RunInSeparateProcess]
	public function test_connect_supports_mixed_case_valid_punctuation_and_over_191_byte_identifiers(): void {
		require_once __DIR__ . '/AdmittedBranchPathsWordPressFunctions.php';
		$long_identifier = 'example/' . str_repeat( 'a', 190 ) . '.php';
		self::assertGreaterThan( 191, strlen( $long_identifier ) );

		foreach ( array(
			'mixed-case folder'          => 'MixedCase/Main.php',
			'valid punctuation filename' => 'my-plugin/v1.0_main-file.php',
			'over-191-byte plugin'       => $long_identifier,
		) as $label => $identifier ) {
			$this->database->rows                = array();
			$this->plugins->installed_identifier = $identifier;
			$adapter                             = $this->adapter( static fn (): bool => true, $identifier );
			$declaration                         = $adapter->declaration();

			self::assertSame( 'update', $declaration->operation, $label );
			self::assertSame( PackageDirectory::installed_slug( 'plugin', $identifier ), $declaration->slug, $label );
			self::assertSame( $identifier, $declaration->installed_identifier, $label );
			self::assertNull( $declaration->expected_identifier, $label );
			self::assertSame(
				array(
					'identifier' => $identifier,
					'version'    => '1.0.0',
					'active'     => false,
				),
				$adapter->frozen_target( $declaration, false ),
				$label
			);
		}

		foreach ( array(
			'ampersand filename'   => 'my-plugin/a&b.php',
			'percent-encoded name' => 'my-plugin/m%20ain.php',
		) as $label => $invalid_identifier ) {
			$this->database->rows                = array();
			$this->plugins->installed_identifier = $invalid_identifier;
			try {
				$this->attempt( $invalid_identifier );
				self::fail( 'Connect request must reject invalid plugin file identifier before admission: ' . $label );
			} catch ( InvalidArgumentException $failure ) {
				self::assertSame( 'The connect package identity is invalid.', $failure->getMessage(), $label );
			}
			self::assertSame( array(), $this->database->rows, 'No deployment attempt may be admitted for ' . $label );
		}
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

	private function attempt( ?string $connect_identifier, string $type = 'plugin' ): DeploymentAttempt {
		$slug    = null === $connect_identifier ? 'example' : PackageDirectory::installed_slug( $type, $connect_identifier );
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			$slug,
			null,
			DeploymentPolicy::MANUAL,
			7,
			connect_identifier: $connect_identifier
		);

		return $this->attempts->admit_and_claim_manual( 'install', $type, 'gh', 'R_example', $request, 'main', 'branch', 1 );
	}

	private function adapter( ?\Closure $ready, string $connect_identifier = 'example/example.php' ): AdmittedBranchHostAdapter {
		$source_db = new class() {
			public string $last_error = '';
			public function prepare( string $query, mixed ...$args ): string {
				unset( $args );
				return $query;
			}
			/** @return list<object> */
			public function get_results( string $query ): array {
				unset( $query );
				return array();
			}
		};

		return new AdmittedBranchHostAdapter(
			$this->attempt( $connect_identifier ),
			$this->attempts,
			$this->plugins,
			new BoundaryThemeRepository(),
			new ProviderRegistry(),
			new RepositorySourceGuard( $source_db, $this->createStub( \RAN\Storage\Database::class ) ),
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
	public string $installed_identifier     = 'example/example.php';
	public ?PackageMutationResult $adoption = null;
	/** @var list<string> */
	public array $adopted = array();
	public function __construct() {}
	public function booster_plugin_from_file( $file ): Plugin {
		throw new PluginNotFound( 'Unmanaged plugin: ' . (string) $file );
	}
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
		return $this->installed_identifier === $identifier;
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

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ConnectThemeRepository extends ThemeRepository {
	public function __construct() {}
	public function booster_theme_from_stylesheet( $stylesheet ): Theme {
		throw new ThemeNotFound( 'Unmanaged theme: ' . (string) $stylesheet );
	}
	public function installed_theme_from_stylesheet( string $stylesheet ): Theme {
		return new class( $stylesheet ) extends Theme {
			public function __construct( private readonly string $id = '' ) {}
			public function get_identifier(): string {
				return $this->id;
			}
			public function get_version(): string {
				return '2.1.0';
			}
		};
	}
}
