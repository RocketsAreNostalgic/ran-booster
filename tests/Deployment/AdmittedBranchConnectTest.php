<?php
/**
 * Tests Branch Connect admission, installed baselines and adoption under the updater lock.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/AdmittedBranchExecutionTest.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\{After, Before, DataProvider, PreserveGlobalState, RunInSeparateProcess, TestWith};
use PHPUnit\Framework\TestCase;
use RAN\{ManagedRepository, PackageSource, Plugin, Theme};
use RAN\Deployment\{AdmittedBranchHostAdapter, DeploymentAttempt, DeploymentAttemptRepository, DeploymentCoordinator, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState, WordPressWorkerWakeup};
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\{Database, PackageMutationResult, PackageStorageOperation, PluginNotFound, PluginRepository, RepositorySourceGuard, ThemeNotFound, ThemeRepository};
use RAN\Tests\Support\AssertsExceptions;
use RAN\UpdaterSupport\V1\PackageDirectory;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Runtime\{BranchFailure, Outcome};
use RuntimeException;

/** Connect replaces an unmanaged package through the update path before adopting it. */
final class AdmittedBranchConnectTest extends TestCase {
	use AssertsExceptions;

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private ConnectPluginRepository $plugins;
	private int $random_byte;

	/** Start each scenario with fresh attempts and deterministic correlation IDs. */
	#[Before]
	protected function set_up(): void {
		$this->random_byte = 1;
		$this->database    = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated test assigns the WordPress database double required by the updater lock.
		$GLOBALS['wpdb'] = $this->database;
		$this->attempts  = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-12-09 12:00:00 UTC' ),
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->createStub( Database::class )
		);
		$this->plugins   = new ConnectPluginRepository();
	}

	/** Release the lock's database double after each test. */
	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'] );
	}

	#[TestWith( array( true, 'update', 'example/example.php' ), 'connect declares update of installed package' )]
	#[TestWith( array( false, 'install', null ), 'install without admitting check stays ordinary install' )]
	public function test_target_declaration_depends_on_admitting_readiness_check( bool $has_readiness_check, string $expected_operation, ?string $expected_installed_id ): void {
		$target = $this->adapter( $has_readiness_check ? static fn (): bool => true : null )->target();

		self::assertSame( $expected_operation, $target->operation );
		self::assertSame( 'example', $target->slug );
		self::assertSame( $expected_installed_id, $target->installed_identifier );
		self::assertNull( $target->expected_identifier );
	}

	/** Keep path functions local to the scenarios that read installed packages. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_connect_reads_unmanaged_plugin_and_theme_baselines_and_validates_plugin_identifiers(): void {
		require_once __DIR__ . '/AdmittedBranchPathsWordPressFunctions.php';
		$plugin_adapter = $this->adapter( static fn (): bool => true );
		$plugin_adapter->target();
		self::assertSame(
			array(
				'identifier' => 'example/example.php',
				'version'    => '1.0.0',
				'active'     => false,
			),
			$plugin_adapter->read_target( 'restored' )
		);

		$theme_adapter = new AdmittedBranchHostAdapter(
			$this->attempt( 'MixedTheme', 'theme' ),
			$this->attempts,
			$this->plugins,
			new ConnectThemeRepository(),
			new ProviderRegistry(),
			new RepositorySourceGuard( $this->database, $this->createStub( Database::class ) ),
			new WordPressUpdaterLock(),
			static fn (): bool => true
		);
		$theme_adapter->target();
		self::assertSame(
			array(
				'identifier' => 'MixedTheme',
				'version'    => '2.1.0',
				'active'     => false,
			),
			$theme_adapter->read_target( 'restored' )
		);

		$this->set_up();
		$max_branch_identifier = 'example/' . str_repeat( 'a', 179 ) . '.php';
		self::assertSame( 191, strlen( $max_branch_identifier ) );

		foreach ( array(
			'mixed-case folder'          => 'MixedCase/Main.php',
			'valid punctuation filename' => 'my-plugin/v1.0_main-file.php',
			'191-byte plugin'            => $max_branch_identifier,
		) as $label => $identifier ) {
			$this->database->rows                = array();
			$this->plugins->installed_identifier = $identifier;
			$adapter                             = $this->adapter( static fn (): bool => true, $identifier );
			$target                              = $adapter->target();

			self::assertSame( 'update', $target->operation, $label );
			self::assertSame( PackageDirectory::installed_slug( 'plugin', $identifier ), $target->slug, $label );
			self::assertSame( $identifier, $target->installed_identifier, $label );
			self::assertNull( $target->expected_identifier, $label );
			self::assertSame(
				array(
					'identifier' => $identifier,
					'version'    => '1.0.0',
					'active'     => false,
				),
				$adapter->read_target( 'locked' ),
				$label
			);
		}

		foreach ( array(
			'ampersand filename'   => 'my-plugin/a&b.php',
			'percent-encoded name' => 'my-plugin/m%20ain.php',
		) as $label => $invalid_identifier ) {
			$this->database->rows                = array();
			$this->plugins->installed_identifier = $invalid_identifier;
			$failure                             = self::assert_throws(
				InvalidArgumentException::class,
				fn () => $this->attempt( $invalid_identifier ),
				'Connect request must reject invalid plugin file identifier before admission: ' . $label
			);
			self::assertSame( 'The connect package identity is invalid.', $failure->getMessage(), $label );
			self::assertSame( array(), $this->database->rows, 'No deployment attempt may be admitted for ' . $label );
		}
	}

	public function test_stored_pre_upgrade_connect_attempts_decode_and_reconcile_stopped_while_new_connects_remain_refused(): void {
		$template    = ( new DeploymentRequest( 'owner/example', null, false, 'main', 'my-plugin', null, DeploymentPolicy::MANUAL, 7, connect_identifier: 'my-plugin/my-plugin.php' ) )->to_json();
		$coordinator = new DeploymentCoordinator(
			$this->attempts,
			$this->plugins,
			new BoundaryThemeRepository(),
			new ProviderRegistry(),
			new WordPressWorkerWakeup( $this->attempts ),
			sys_get_temp_dir() . '/ran-booster-admitted-branch-maintenance',
			new WordPressUpdaterLock()
		);
		$base_row    = array(
			'source'                  => 'manual',
			'operation'               => 'install',
			'package_type'            => 'plugin',
			'package_slug'            => 'my-plugin',
			'package_source'          => 'branch',
			'package_source_revision' => 0,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'mutation_started_at'     => null,
			'created_at'              => '2026-12-09 11:00:00',
			'resolved_at'             => null,
			'resolved_by'             => null,
		);

		foreach ( array( 'my-plugin/a&b.php', 'my-plugin/m%20ain.php' ) as $index => $legacy_identifier ) {
			$running_id           = ( $index * 2 ) + 1;
			$stopped_id           = $running_id + 1;
			$running_corr         = str_repeat( dechex( $running_id ), 32 );
			$stopped_corr         = str_repeat( dechex( $stopped_id ), 32 );
			$stored_json          = str_replace( '"connect_identifier":"my-plugin/my-plugin.php"', '"connect_identifier":"' . $legacy_identifier . '"', $template );
			$this->database->rows = array(
				$running_id => $base_row + array(
					'id'             => $running_id,
					'correlation_id' => $running_corr,
					'state'          => 'running',
					'outcome_code'   => null,
					'finished_at'    => null,
					'request_json'   => $stored_json,
				),
				$stopped_id => $base_row + array(
					'id'             => $stopped_id,
					'correlation_id' => $stopped_corr,
					'state'          => 'failed',
					'outcome_code'   => DeploymentOutcome::CODE_WORKER_STOPPED,
					'finished_at'    => '2026-12-09 11:05:00',
					'request_json'   => $stored_json,
				),
			);

			foreach ( array(
				'stored'  => $this->attempts->find_exact( $stopped_id ),
				'settled' => $coordinator->reconcile_confirmed_stopped( $running_id, $running_corr ),
			) as $label => $attempt ) {
				self::assertInstanceOf( DeploymentAttempt::class, $attempt, $label );
				self::assertSame( DeploymentState::FAILED, $attempt->get_state(), $label );
				self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $attempt->get_outcome()?->get_code(), $label );
				self::assertSame( $legacy_identifier, $attempt->get_request()->connect_identifier, $label );
			}

			$failure = self::assert_throws( InvalidArgumentException::class, fn () => $this->attempt( $legacy_identifier ), 'New connect admission must still refuse ' . $legacy_identifier );
			self::assertSame( 'The connect package identity is invalid.', $failure->getMessage() );
		}
	}

	public function test_only_a_manual_install_with_an_expected_identity_can_connect(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The connect attempt is invalid.' );

		$this->adapter( static fn (): bool => true, null );
	}

	/** @return array<string, array{Outcome, ?PackageMutationResult, Outcome, list<string>}> */
	public static function provide_lock_adoption_outcomes(): array {
		return array(
			'deployed connect adopts before lock release' => array( Outcome::DEPLOYED, null, Outcome::DEPLOYED, array( 'example/example.php' ) ),
			'storage failure becomes persistence uncertain' => array( Outcome::DEPLOYED, PackageMutationResult::failed( PackageStorageOperation::INSERT, 'ran_booster_storage_failed', 'Storage failed.' ), Outcome::PERSISTENCE_UNCERTAIN, array() ),
			'failed connect is never adopted'             => array( Outcome::DOWNGRADE_BLOCKED, null, Outcome::DOWNGRADE_BLOCKED, array() ),
		);
	}

	/** @param list<string> $expected_adopted */
	#[DataProvider( 'provide_lock_adoption_outcomes' )]
	public function test_lock_adoption_outcome_reflects_deployment_and_storage_results( Outcome $inner_outcome, ?PackageMutationResult $adoption_result, Outcome $expected_outcome, array $expected_adopted ): void {
		$this->plugins->adoption = $adoption_result;
		$adapter                 = $this->adapter( static fn (): bool => true );

		self::assertSame( $expected_outcome, $adapter->with_lock( static fn (): Outcome => $inner_outcome ) );
		self::assertSame( $expected_adopted, $this->plugins->adopted );
	}

	#[TestWith( array( true, Outcome::DEPLOYED ), 'exact conflict remains verified success' )]
	#[TestWith( array( false, Outcome::PERSISTENCE_UNCERTAIN ), 'mismatched conflict becomes persistence uncertain' )]
	public function test_adoption_conflict_requires_exact_existing_management_match( bool $exact, Outcome $expected ): void {
		$existing = $this->plugins->installed_plugin_from_file( 'example/example.php' );
		$existing->set_repository( new ManagedRepository( 'gh', $exact ? 'owner/example' : 'owner/other', $exact ? 'R_example' : 'R_other', 'main' ) );
		$existing->set_deployment_policy( DeploymentPolicy::MANUAL );
		$existing->set_source( PackageSource::BRANCH, 1 );
		$this->plugins->existing_managed = $existing;
		$this->plugins->adoption         = PackageMutationResult::conflict( PackageStorageOperation::INSERT, 'ran_booster_storage_adoption_conflict', 'Existing package management data was found.' );

		self::assertSame( $expected, $this->adapter( static fn (): bool => true )->with_lock( static fn (): Outcome => Outcome::DEPLOYED ) );
	}

	#[TestWith( array( true, true, 'A package managed since the form opened must not be replaced.' ), 'managed since form opened' )]
	#[TestWith( array( false, false, 'A package that no longer passes the request checks must not be replaced.' ), 'target no longer ready' )]
	public function test_locked_read_refuses_replacement_when_target_snapshot_changed( bool $ready, bool $managed, string $failure_message ): void {
		$adapter                = $this->adapter( static fn (): bool => $ready );
		$this->plugins->managed = $managed;

		$failure = self::assert_throws( BranchFailure::class, static fn () => $adapter->read_target( 'locked' ), $failure_message );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome );
	}

	private function attempt( ?string $connect_identifier, string $type = 'plugin' ): DeploymentAttempt {
		$slug    = null === $connect_identifier ? 'example' : PackageDirectory::installed_slug( $type, $connect_identifier );
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', $slug, null, DeploymentPolicy::MANUAL, 7, connect_identifier: $connect_identifier );

		return $this->attempts->admit_and_claim_manual( 'install', $type, 'gh', 'R_example', $request, 'main', 'branch', 1 );
	}

	/** Build a plugin adapter with an empty source registry, including attempts missing an identity. */
	private function adapter( ?\Closure $ready, ?string $connect_identifier = 'example/example.php' ): AdmittedBranchHostAdapter {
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
			new RepositorySourceGuard( $source_db, $this->createStub( Database::class ) ),
			new WordPressUpdaterLock(),
			$ready
		);
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ConnectPluginRepository extends PluginRepository {
	public bool $managed                    = false;
	public string $installed_identifier     = 'example/example.php';
	public ?Plugin $existing_managed        = null;
	public ?PackageMutationResult $adoption = null;
	/** @var list<string> */
	public array $adopted = array();
	public function __construct() {}
	public function booster_plugin_from_file( $file ): Plugin {
		return $this->existing_managed ?? throw new PluginNotFound( 'Unmanaged plugin: ' . (string) $file );
	}
	public function installed_plugin_from_file( string $file ): Plugin {
		return Plugin::from_wp_array(
			$file,
			array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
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
