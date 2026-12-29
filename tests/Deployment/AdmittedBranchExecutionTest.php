<?php
/**
 * Unit tests for admitted branch execution and host adapter boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\{After, Before, DataProvider};
use PHPUnit\Framework\TestCase;
use RAN\{ManagedRepository, Plugin};
use RAN\Deployment\{AdmittedBranchHostAdapter, DeploymentAttempt, DeploymentAttemptRepository, DeploymentOutcome, DeploymentPolicy, DeploymentRequest, DeploymentState};
use RAN\RepositoryProvider\{PreparedArchive as ProviderPreparedArchive, ProviderCode, ProviderMetadata, ProviderRegistry, RepositoryProvider};
use RAN\Storage\{Database, PluginRepository, RepositorySourceGuard, ThemeRepository};
use RAN\Tests\Support\AssertsExceptions;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\{BranchHost, PreparedPackageArtifact};
use RAN\WPBranchUpdater\V1\Runtime\{BranchDeploymentRunner, BranchFailure, BranchTarget, FailureReason, Outcome};
use RAN\WPBranchUpdater\V1\WordPress\{CorePackageExecutionResult, WordPressCorePackageExecutor};
use RuntimeException;
use ZipArchive;

final class AdmittedBranchExecutionTest extends TestCase {
	use AssertsExceptions;

	private const string ADOPTION_TOKEN = 'gh:R_example:11111111-1111-4111-8111-111111111111';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private PluginRepository $plugins;
	private BoundaryThemeRepository $themes;
	private int $random_byte = 1;

	#[Before]
	protected function set_up(): void {
		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated test assigns the WordPress database double required by the updater lock.
		$GLOBALS['wpdb'] = $this->database;
		$this->attempts  = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-09-12 12:00:00 UTC' ),
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->createStub( Database::class )
		);
		$plugin          = $this->plugin();
		$this->plugins   = $this->createStub( PluginRepository::class );
		$this->plugins->method( 'all_deployment_plugins' )->willReturn( array( 'example/example.php' => $plugin ) );
		$this->plugins->method( 'from_slug' )->willReturn( $plugin );
		$this->plugins->method( 'booster_plugin_from_file' )->willReturn( $plugin );
		$this->themes = new BoundaryThemeRepository();
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_external_admitted_runner_owns_the_execution_sequence(): void {
		$target = new BranchTarget( 'plugin', 'example', 'update', null, 'example/example.php', null, null, false, true );
		/** @var list<string> $events */
		$events   = array();
		$host     = $this->admitted_host( $events );
		$executor = new class( $events ) extends WordPressCorePackageExecutor {
			/** @param list<string> $events */
			public function __construct( private array &$events ) {
				parent::__construct();
			}

			public function preflight( BranchTarget $target, PreparedPackageArtifact $artifact ): void {
				unset( $target, $artifact );
				$this->events[] = 'preflight';
			}

			public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
				unset( $artifact, $package_slug, $subdirectory, $plugin_file );
				$this->events[] = 'execute';
				return CorePackageExecutionResult::succeeded();
			}
		};
		$runner   = new BranchDeploymentRunner(
			$executor,
			sys_get_temp_dir() . '/ran-booster-absent-maintenance-' . bin2hex( random_bytes( 6 ) ),
			static function ( BranchTarget $resolved ) use ( &$events ): string {
				$events[] = 'target';
				return sys_get_temp_dir() . '/ran-booster-absent-target/' . $resolved->slug;
			}
		);

		self::assertSame( Outcome::DEPLOYED, $runner->run( $target, $host ) );
		self::assertSame(
			array(
				'allowed',
				'read:pre_lock',
				'acquire',
				'preflight',
				'resolved',
				'verify',
				'lock:start',
				'read:locked',
				'allowed',
				'preflight',
				'target',
				'mutation',
				'execute',
				'read:installed',
				'lock:end',
				'finish:deployed',
			),
			$events
		);
	}

	public function test_concrete_adapter_builds_declaration_and_projects_terminal_state_durably(): void {
		$attempt = $this->running_update();
		$adapter = $this->adapter( $attempt );
		$target  = $adapter->target();

		self::assertSame( array( 'plugin', 'example', 'update', 'example/example.php', true ), array( $target->package_type, $target->slug, $target->operation, $target->installed_identifier, $target->allow_parent_vcs_checkout ) );

		$adapter->finish( Outcome::PROVIDER_FAILED );
		$terminal = $adapter->terminal_attempt();

		self::assertSame( DeploymentState::FAILED, $terminal->get_state() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_FAILED, $terminal->get_outcome()?->get_code() );
		self::assertSame( 'failed', $this->database->rows[0]['state'] );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_FAILED, $this->database->rows[0]['outcome_code'] );
	}

	public function test_concrete_adapter_uses_the_shared_word_press_updater_lock(): void {
		$adapter = $this->adapter( $this->running_update() );

		self::assertSame( 'inside-lock', $adapter->with_lock( static fn (): string => 'inside-lock' ) );
		self::assertArrayNotHasKey( 'auto_updater.lock', $this->database->option_rows );
		$queries = implode( "\n", $this->database->queries );
		self::assertStringContainsString( 'INSERT IGNORE INTO `wp_options`', $queries );
		self::assertStringContainsString( 'DELETE FROM `wp_options`', $queries );
	}

	public function test_a_refused_manual_branch_deployment_leaves_the_refusing_holder_for_its_failure_notice(): void {
		WordPressUpdaterLock::take_refusal();
		$token   = ( new WordPressUpdaterLock() )->acquire();
		$adapter = $this->adapter( $this->running_update() );
		$ran     = array();
		$failure = self::assert_throws(
			RuntimeException::class,
			static fn () => $adapter->with_lock(
				static function () use ( &$ran ): void {
					$ran[] = 'mutation';
				}
			),
			'Lock contention must refuse manual branch deployment.'
		);
		$ran[]   = $failure->getMessage();
		// Recording the terminal attempt takes no lock, so the refusal survives until the failure notice reports it.
		$adapter->finish( Outcome::LOCK_UNAVAILABLE );
		self::assertSame( array( 'The WordPress updater is already running.' ), $ran );
		self::assertSame( $token, WordPressUpdaterLock::take_refusal() );
	}

	public function test_a_branch_deployment_records_its_own_attempt_as_the_lock_owner(): void {
		$attempt  = $this->running_update();
		$adapter  = $this->adapter( $attempt );
		$lock     = new WordPressUpdaterLock();
		$observed = $adapter->with_lock(
			static fn (): array => array(
				$lock->recorded_owner(),
				$lock->recorded_attempt_owner( $attempt->get_id() ),
				$lock->recorded_attempt_owner( $attempt->get_id() + 1 ),
			)
		);
		self::assertIsArray( $observed[0] );
		self::assertSame( 'deployment_attempt_' . $attempt->get_id(), $observed[0]['operation'] );
		self::assertSame( $observed[0], $observed[1] );
		self::assertNull( $observed[2] );
		// Releasing the lock forgets the record, so the attempt's page offers nothing afterwards.
		self::assertNull( $lock->recorded_attempt_owner( $attempt->get_id() ) );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OWNER_OPTION, $this->database->option_rows );
	}

	/** @return array<string, array{?string, Outcome|string, string}> */
	public static function provide_archive_cleanup_failures(): array {
		return array(
			'invalid resolved revision'          => array( '', DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID, 'An invalid resolved revision must fail before artifact acquisition.' ),
			'resolved revision retrieval throws' => array( null, Outcome::PROVIDER_FAILED, 'Resolved revision retrieval failure must clean the provider archive.' ),
		);
	}

	#[DataProvider( 'provide_archive_cleanup_failures' )]
	public function test_provider_archive_is_cleaned_when_resolved_revision_fails( ?string $resolved_ref, Outcome|string $expected_outcome, string $failure_message ): void {
		$cleanup_calls = 0;
		$archive       = $this->createStub( ProviderPreparedArchive::class );
		$archive->method( 'get_url' )->willReturn( 'https://example.test/archive.zip' );
		$archive->method( 'cleanup' )->willReturnCallback(
			static function () use ( &$cleanup_calls ): void {
				++$cleanup_calls;
			}
		);
		if ( null === $resolved_ref ) {
			$archive->method( 'get_resolved_ref' )->willThrowException( new RuntimeException( 'Resolved revision retrieval failed.' ) );
		} else {
			$archive->method( 'get_resolved_ref' )->willReturn( $resolved_ref );
		}

		$provider = $this->createStub( RepositoryProvider::class );
		$provider->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' ) );
		$provider->method( 'resolve_repository' )->willThrowException( new RuntimeException( 'Repository resolution is not part of this boundary test.' ) );
		$provider->method( 'prepare_archive' )->willReturn( $archive );

		$adapter = $this->adapter( $this->running_update(), new ProviderRegistry( array( $provider ) ) );
		$failure = self::assert_throws( BranchFailure::class, static fn () => $adapter->acquire_archive(), $failure_message );

		self::assertSame( $expected_outcome, $failure->outcome );
		self::assertSame( 1, $cleanup_calls );
	}

	/** @return array<string, array{bool, string}> */
	public static function provide_invalid_adoption_lifetimes(): array {
		return array(
			'legacy update without adoption token' => array( true, 'Legacy update authority must not be reconstructed.' ),
			'departed adoption token replacement'  => array( false, 'An identical replacement must not accept the departed adoption request.' ),
		);
	}

	#[DataProvider( 'provide_invalid_adoption_lifetimes' )]
	public function test_invalid_adoption_lifetime_cannot_execute( bool $legacy_without_token, string $failure_message ): void {
		$attempt             = $this->running_update();
		$row                 = $this->database->rows[0];
		$row['request_json'] = $legacy_without_token
			? ( new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::AUTOMATIC, 7 ) )->to_json()
			: str_replace( '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', (string) $row['request_json'] );
		$reloaded            = DeploymentAttempt::from_database( $row );
		if ( $legacy_without_token ) {
			self::assertNull( $reloaded->get_request()->adoption_token );
		}

		$failure = self::assert_throws( BranchFailure::class, fn () => $this->adapter( $reloaded )->target(), $failure_message );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome );
		if ( ! $legacy_without_token ) {
			self::assertSame( DeploymentState::RUNNING, $attempt->get_state() );
		}
	}

	private function running_update(): DeploymentAttempt {
		$this->database->management['example/example.php']      = self::ADOPTION_TOKEN;
		$this->database->management_rows['example/example.php'] = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_example',
			'repository'             => 'owner/example',
			'branch'                 => 'main',
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => 1,
		);
		$request = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::AUTOMATIC, 7, null, 'example/example.php', self::ADOPTION_TOKEN );

		return $this->attempts->admit_and_claim_manual( 'update', 'plugin', 'gh', 'R_example', $request, 'main', 'branch', 1 );
	}

	private function adapter( DeploymentAttempt $attempt, ?ProviderRegistry $providers = null ): AdmittedBranchHostAdapter {
		return new AdmittedBranchHostAdapter(
			$attempt,
			$this->attempts,
			$this->plugins,
			$this->themes,
			$providers ?? new ProviderRegistry(),
			new RepositorySourceGuard( $this->database, $this->createStub( Database::class ) ),
			new WordPressUpdaterLock()
		);
	}

	private function plugin(): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
			array(
				'Name'    => 'Example',
				'Version' => '1.0.0',
			)
		);
		$plugin->set_adoption_token( self::ADOPTION_TOKEN );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		return $plugin;
	}

	/**
	 * Build an in-memory BranchHost double that records runner callback ordering.
	 *
	 * @param list<string> $events Ordered runner lifecycle events populated by reference.
	 */
	private function admitted_host( array &$events ): BranchHost {
		return new class( $events ) implements BranchHost {
			/** @param list<string> $events */
			public function __construct( private array &$events ) {}

			public function acquire_archive(): PreparedArchive {
				$this->events[] = 'acquire';
				$archive        = tempnam( sys_get_temp_dir(), 'ran-boundary-' );
				if ( false === $archive ) {
					throw new RuntimeException( 'Could not allocate temporary boundary archive.' );
				}
				$zip = new ZipArchive();
				$zip->open( $archive, ZipArchive::CREATE | ZipArchive::OVERWRITE );
				$zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" );
				$zip->close();
				$staging = sys_get_temp_dir() . '/ran-boundary-staging-' . bin2hex( random_bytes( 6 ) );
				$target  = new BranchTarget( 'plugin', 'example', 'update', null, 'example/example.php' );
				return PreparedArchive::download_and_validate(
					str_repeat( 'a', 40 ),
					static function ( string $destination, int $maximum_artifact_bytes ) use ( $archive ): void {
						if ( $maximum_artifact_bytes < 1 || ! copy( $archive, $destination ) ) {
							throw new RuntimeException( 'Could not copy boundary archive.' );
						}
					},
					$target,
					$staging,
					1048576
				);
			}

			public function verify_current_head(): void {
				$this->events[] = 'verify';
			}

			public function read_target( string $phase ): array {
				$this->events[] = 'read:' . $phase;
				return array(
					'identifier' => 'example/example.php',
					'version'    => 'installed' === $phase ? '2.0.0' : '1.0.0',
					'active'     => false,
				);
			}

			public function assert_mutation_allowed(): void {
				$this->events[] = 'allowed';
			}

			public function adopt_managed( string $identifier ): bool {
				unset( $identifier );
				$this->events[] = 'adopt';
				return true;
			}

			public function with_lock( callable $operation ): mixed {
				$this->events[] = 'lock:start';
				try {
					return $operation();
				} finally {
					$this->events[] = 'lock:end';
				}
			}

			public function record_resolved_ref( string $ref ): void {
				unset( $ref );
				$this->events[] = 'resolved';
			}

			public function mark_mutation_started(): void {
				$this->events[] = 'mutation';
			}

			public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
				unset( $reason, $detail, $cleanup_failed );
				$this->events[] = 'finish:' . ( $outcome instanceof Outcome ? $outcome->value : $outcome );
			}
		};
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Shared by AdmittedBranchConnectTest; stays beside AdmittedBranchExecutionTest.
final class BoundaryThemeRepository extends ThemeRepository {
	public function __construct() {}
}
