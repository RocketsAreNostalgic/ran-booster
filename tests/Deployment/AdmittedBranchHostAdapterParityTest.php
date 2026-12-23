<?php
/**
 * Parity tests for AdmittedBranchHostAdapter deployment lifecycle, failure ingestion, and logging.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);


namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/AdmittedBranchHostAdapterWordPressFunctions.php';
require_once __DIR__ . '/PackageMutationGuardWordPressFunctions.php';
require_once __DIR__ . '/DeploymentWorkerPhpFunctions.php';
require_once __DIR__ . '/../Storage/StorageTestEnvironment.php';
require_once __DIR__ . '/../RepositoryProvider/Support/RepositoryResolverWordPressFunctions.php';
require_once __DIR__ . '/../RepositoryProvider/AuthenticatedPreparedArchiveWordPressFunctions.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';
require_once __DIR__ . '/../Support/PackageInstalledActionRecorder.php';

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\BoosterGitHubProvider\V1\GitHubProvider;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentCoordinator;
use RAN\Deployment\DeploymentFailureNotifier;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\Deployment\DeploymentStorageFailure;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\ManagedRepository;
use RAN\PackageSource;
use RAN\Plugin;
use RAN\RepositoryProvider\ArchiveRequest;
use RAN\RepositoryProvider\PreparedArchive as ProviderPreparedArchive;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryDescriptor;
use RAN\RepositoryProvider\RepositoryLookupRequest;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockReleaseFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentLockStorageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;
use RAN\Tests\RepositoryProvider\Support\EmptyAuthenticatedWebhookDeliveryEvidenceReader;
use RAN\Tests\RepositoryProvider\Support\RepositoryResolverSecretsStub;
use RAN\Tests\Support\PackageInstalledActionRecorder as Recorder;
use RAN\Tests\Support\RepositorySourceGuardDatabase;
use ZipArchive;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

final class AdmittedBranchHostAdapterParityTest extends TestCase {
	private const MAXIMUM_ARTIFACT_BYTES = 1048576;
	private const TOKEN_SENTINEL         = 'sntl-cred-7c1d';
	private const URL_SENTINEL           = 'sntl-token-9f3a';

	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private ParityPluginRepository $plugins;
	private ParityThemeRepository $themes;
	private RepositorySourceGuardDatabase $source_database;
	private RepositorySourceGuard $source_guard;
	private int $random_byte = 1;
	private mixed $previous_activity_options;
	private bool $had_activity_options;
	/** @var list<string> */
	private array $fixtures = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->had_activity_options                  = array_key_exists( 'ran_booster_activity_options', $GLOBALS );
		$this->previous_activity_options             = $GLOBALS['ran_booster_activity_options'] ?? null;
		$GLOBALS['ran_booster_storage_test_options'] = array();
		unset( $GLOBALS['ran_booster_admitted_http_request_args'], $GLOBALS['ran_booster_admitted_http_guards'] );
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		$GLOBALS['ran_booster_worker_doing_cron']                = true;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_admitted_filesystem_method']       = 'direct';
		$GLOBALS['ran_booster_admitted_http_calls']              = array();
		$GLOBALS['ran_booster_admitted_sleeps']                  = array();
		$GLOBALS['ran_booster_admitted_http_responses']          = array( 200 );
		$GLOBALS['ran_booster_admitted_temp_root']               = sys_get_temp_dir() . '/ran-booster-admitted-parity-temp';
		$this->ensure_directory( ABSPATH . 'wp-admin/includes' );
		$this->ensure_directory( WP_CONTENT_DIR );
		$this->ensure_directory( WP_PLUGIN_DIR );
		$this->ensure_directory( (string) $GLOBALS['ran_booster_admitted_temp_root'] );
		$file = ABSPATH . 'wp-admin/includes/file.php';
		if ( ! file_exists( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			file_put_contents( $file, "<?php\n" );
		}

		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated test assigns the WordPress database double required by the updater lock.
		$GLOBALS['wpdb']        = $this->database;
		$this->attempts         = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-09-14 00:00:00 UTC' ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( \RAN\Storage\Database::class )
		);
		$this->plugins          = new ParityPluginRepository();
		$this->themes           = new ParityThemeRepository();
		$this->source_database  = new RepositorySourceGuardDatabase();
		$this->source_guard     = new RepositorySourceGuard( $this->source_database, $this->createStub( Database::class ) );
		$this->plugins->managed = array( 'fixture' => $this->plugin() );
		Recorder::reset();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		if ( $this->had_activity_options ) {
			$GLOBALS['ran_booster_activity_options'] = $this->previous_activity_options;
		} else {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
		foreach ( $this->fixtures as $fixture ) {
			if ( file_exists( $fixture ) || is_link( $fixture ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $fixture );
			}
		}
		$this->remove_tree( (string) ( $GLOBALS['ran_booster_admitted_temp_root'] ?? '' ) . '/ran-booster-branch-updater' );
		foreach ( array( 'new-branch', 'adopt-example' ) as $slug ) {
			$this->remove_tree( WP_PLUGIN_DIR . '/' . $slug );
		}
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['ran_booster_worker_doing_cron'],
			$GLOBALS['ran_booster_package_mutation_guard_multisite'],
			$GLOBALS['ran_booster_package_mutation_guard_file_mods'],
			$GLOBALS['ran_booster_admitted_filesystem_method'],
			$GLOBALS['ran_booster_admitted_http_calls'],
			$GLOBALS['ran_booster_admitted_http_responses'],
			$GLOBALS['ran_booster_admitted_download_fixture'],
			$GLOBALS['ran_booster_admitted_temp_root']
		);
		\RAN\RepositoryProvider\authenticated_archive_hooks_reset();
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( array() );
		Recorder::reset();
	}

	#[DataProvider( 'overwrite_targets' )]
	public function test_target_directory_matches_word_press_destination( string $type, string $operation, bool $alternate ): void {
		$slug    = 'example';
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			$slug,
			null,
			DeploymentPolicy::AUTOMATIC,
			7,
			self::MAXIMUM_ARTIFACT_BYTES,
			installed_identifier: 'update' === $operation ? ( 'plugin' === $type ? 'example/example.php' : $slug ) : null,
			adoption_token: 'update' === $operation ? 'gh:R_example:11111111-1111-4111-8111-111111111111' : null
		);
		if ( 'update' === $operation ) {
			$identifier                                     = (string) $request->installed_identifier;
			$this->database->management[ $identifier ]      = (string) $request->adoption_token;
			$this->database->management_rows[ $identifier ] = array(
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
		}
		$theme = $this->createPartialMock( \RAN\Theme::class, array( 'get_identifier' ) );
		$theme->method( 'get_identifier' )->willReturn( $slug );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$theme->set_adoption_token( 'gh:R_example:11111111-1111-4111-8111-111111111111' );
		$theme->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$theme->set_source( PackageSource::BRANCH, 1 );
		$this->themes->managed = $theme;
		$root                  = $alternate ? sys_get_temp_dir() . '/alternate-theme-root' : \get_theme_root();
		$GLOBALS['ran_booster_parity_theme_roots'][ $slug ] = $root;
		try {
			$attempt = $this->attempts->admit_and_claim_manual( $operation, $type, 'gh', 'R_example', $request, 'main', 'branch', 'update' === $operation ? 1 : 0 );
			$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( null ) );
			self::assertSame( ( 'plugin' === $type ? WP_PLUGIN_DIR : $root ) . '/' . $slug, $adapter->target_directory( $adapter->declaration() ) );
			self::assertFalse( $adapter->declaration()->allow_working_copy );
		} finally {
			unset( $GLOBALS['ran_booster_parity_theme_roots'] );
		}
	}

	/** @return iterable<string,array{string,string,bool}> */
	public static function overwrite_targets(): iterable {
		foreach ( array( 'install', 'update' ) as $operation ) {
			yield 'plugin ' . $operation => array( 'plugin', $operation, false );
			yield 'theme ' . $operation => array( 'theme', $operation, false );
			yield 'alternate theme ' . $operation => array( 'theme', $operation, true );
		}
	}

	#[DataProvider( 'working_copy_markers' )]
	public function test_working_copy_refuses_before_durable_mutation( string $marker, string $shape ): void {
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target );
		$path = $target . '/' . $marker;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable target canary proves the real refusal leaves installed bytes alone.
		file_put_contents( $target . '/canary.txt', 'installed bytes remain' );
		try {
			if ( 'directory' === $shape ) {
				$this->ensure_directory( $path );
			} elseif ( 'link' === $shape ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- Deliberately dangling marker in this disposable target.
				self::assertTrue( symlink( $target . '/absent', $path ) );
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Disposable version-control marker fixture.
				file_put_contents( $path, 'gitdir: /unavailable' );
			}
			$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$executor = new ParityCoreExecutor();
			$adapter  = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ), executor: $executor );
			$this->download_fixture( 'example' );
			self::assertSame( DeploymentOutcome::CODE_POLICY_BLOCKED, $this->deploy( $adapter ) );
			self::assertSame( 0, $executor->calls );
			self::assertStringEqualsFile( $target . '/canary.txt', 'installed bytes remain' );
			self::assertSame( 1, $archive->cleanup_calls );
			self::assertNull( $adapter->terminal_attempt()->safe_data()['mutation_started_at'] );
			self::assertSame( DeploymentState::FAILED, $adapter->terminal_attempt()->get_state() );
			self::assertSame( 'target_is_working_copy', $this->activity_facts()['branch_refusal'] ?? null );
			self::assertStringNotContainsString( 'branch_refusal', $adapter->terminal_attempt()->get_request()->to_json() );
		} finally {
			$this->remove_tree( $target );
		}
	}

	#[\PHPUnit\Framework\Attributes\TestWith( array( 'plugin', 'example/example.php' ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( 'theme', 'example' ) )]
	public function test_an_update_reads_its_exact_installed_target_and_never_its_folder( string $type, string $identifier ): void {
		$adapter = $this->adapter( 'plugin' === $type ? $this->running_update() : $this->running_theme_update(), new ParityRepositoryProvider( null ) );
		self::assertSame( $identifier, $adapter->installed( $adapter->declaration() )['identifier'] );
		self::assertSame( 0, $this->plugins->folder_lookups + $this->themes->folder_lookups );
	}

	public function test_an_update_refuses_a_case_only_drift_of_its_installed_theme(): void {
		$adapter     = $this->adapter( $this->running_theme_update(), new ParityRepositoryProvider( null ) );
		$declaration = $adapter->declaration();
		// A case-insensitive filesystem answers the admitted stylesheet with the folder's other case.
		$this->themes->installed_case = 'Example';
		$this->expectException( RuntimeException::class );
		$adapter->installed( $declaration );
	}

	public function test_theme_working_copy_refusal_retains_the_same_closed_fact(): void {
		$this->enable_activity();
		$this->running_update();
		$theme = new \RAN\Theme();
		( new \ReflectionProperty( \RAN\Theme::class, 'stylesheet' ) )->setValue( $theme, 'example' );
		( new \ReflectionProperty( \RAN\Theme::class, 'version' ) )->setValue( $theme, '1.0.0' );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$theme->set_adoption_token( 'gh:R_example:11111111-1111-4111-8111-111111111111' );
		$theme->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$theme->set_source( PackageSource::BRANCH, 1 );
		$this->themes->managed                      = $theme;
		$this->database->management['example']      = (string) $theme->get_adoption_token();
		$this->database->management_rows['example'] = $this->database->management_rows['example/example.php'];
		$request                                    = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::AUTOMATIC, 7, self::MAXIMUM_ARTIFACT_BYTES, 'example', $theme->get_adoption_token() );
		$attempt                                    = $this->attempts->admit_and_claim_manual( 'update', 'theme', 'gh', 'R_example', $request, 'main', 'branch', 1 );
		$target                                     = \get_theme_root() . '/example';
		$this->ensure_directory( $target . '/.git' );
		$fixture = $this->download_fixture( 'example' );
		$zip     = new ZipArchive();
		self::assertTrue( $zip->open( $fixture ) );
		$zip->deleteName( 'example/example.php' );
		$zip->addFromString( 'example/style.css', "/*\nTheme Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) );
		try {
			$declaration = $adapter->declaration();
			$updater     = BranchUpdater::for_admitted_attempt( $declaration, $adapter, $adapter, $adapter, $adapter, $adapter );
			self::assertSame( 'policy_blocked', $updater->theme( 'owner/example', 'R_example', 'main', 'example' )->deploy() );
			$facts = json_decode( (string) $this->database->activity_rows[1]['facts'], true );
			self::assertSame( 'target_is_working_copy', $facts['branch_refusal'] ?? null );
			self::assertNull( $adapter->terminal_attempt()->safe_data()['mutation_started_at'] );
			self::assertDirectoryExists( $target . '/.git' );
		} finally {
			$this->remove_tree( $target );
		}
	}

	#[\PHPUnit\Framework\Attributes\TestWith( array( true ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( false ) )]
	public function test_working_copy_observation_does_not_survive_ambiguous_lock_release( bool $storage ): void {
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target . '/.git' );
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) );
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = $storage ? 'DELETE FROM `wp_options`' : null;
		$this->database->zero_query_contains = $storage ? null : 'DELETE FROM `wp_options`';
		try {
			$this->deploy( $adapter );
			self::fail( 'Ambiguous ownership cannot commit a working-copy refusal.' );
		} catch ( BranchDeploymentLockStorageFailure | BranchDeploymentLockReleaseFailure ) {
			self::assertSame( 'running', $this->database->rows[0]['state'] );
			self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
			self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		} finally {
			$this->remove_tree( $target );
		}
	}

	public function test_reason_journal_omits_superseded_other_and_post_fence_reasons(): void {
		$this->enable_activity();
		foreach ( array( 'valid', 'cleanup', 'primary', 'other', 'success', 'fenced' ) as $case ) {
			$attempt = $this->running_update();
			if ( 'fenced' === $case ) {
				$attempt = $this->attempts->mark_mutation_started( $attempt->get_id() );
				self::assertInstanceOf( DeploymentAttempt::class, $attempt );
			}
			$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( null ) );
			$reason  = new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
				'other' === $case ? \RAN\WPBranchUpdater\V1\Runtime\FailureReason::LOCK_HELD : \RAN\WPBranchUpdater\V1\Runtime\FailureReason::TARGET_IS_WORKING_COPY,
				'ignored detail',
				'primary' === $case ? 'policy_blocked' : null,
				'cleanup' === $case
			);
			$lines   = $this->captured_logs( static fn () => $adapter->finish_with_reason( 'success' === $case ? 'deployed' : 'policy_blocked', $reason ) );
			$facts   = json_decode( (string) $this->database->activity_rows[ count( $this->database->activity_rows ) - 1 ]['facts'], true );
			self::assertSame( 'valid' === $case ? 'target_is_working_copy' : null, $facts['branch_refusal'] ?? null );
			self::assertSame( 'valid' === $case ? 1 : 0, substr_count( $lines, '"branch_refusal":"target_is_working_copy"' ) );
			self::assertStringNotContainsString( 'ignored detail', $lines );
		}
	}

	public function test_reasoned_finish_commit_failure_leaves_no_fact_or_finished_log(): void {
		$this->enable_activity();
		$adapter                     = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$this->database->fail_commit = true;
		$caught                      = null;
		$lines                       = $this->captured_logs(
			static function () use ( $adapter, &$caught ): void {
				try {
					$adapter->finish_with_reason( 'policy_blocked', new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason( \RAN\WPBranchUpdater\V1\Runtime\FailureReason::TARGET_IS_WORKING_COPY ) );
				} catch ( \RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchDurabilityFailure $failure ) {
					$caught = $failure;
				}
			}
		);
		self::assertNotNull( $caught );
		self::assertSame( 'running', $this->database->rows[0]['state'] );
		self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
		self::assertStringNotContainsString( 'attempt finished', $lines );
	}

	#[\PHPUnit\Framework\Attributes\TestWith( array( false ) )]
	#[\PHPUnit\Framework\Attributes\TestWith( array( true ) )]
	public function test_manual_refinement_failure_uses_fresh_settlement_transaction( bool $settlement_fails ): void {
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target . '/.git' );
		$this->download_fixture( 'example' );
		$archive                         = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$this->database->on_lock_release = function () use ( $settlement_fails, $archive ): void {
			self::assertSame( 1, $archive->cleanup_calls );
			self::assertSame( array(), glob( (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/ran-booster-branch-updater/*' ) );
			$this->database->queries                       = array();
			$this->database->deadlock_next_management_lock = true;
			$this->database->fail_commit                   = $settlement_fails;
		};
		$executor                        = new ParityCoreExecutor();
		$coordinator                     = $this->coordinator( new ParityRepositoryProvider( $archive ), executor: $executor );
		$token                           = 'gh:R_example:11111111-1111-4111-8111-111111111111';
		$this->database->management['example/example.php']      = $token;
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
		$command = \RAN\PackageOperation::from_input(
			'update-plugin',
			array(
				'file'                            => 'example/example.php',
				'repository'                      => 'owner/example',
				'expected_provider'               => 'gh',
				'expected_provider_repository_id' => 'R_example',
				'expected_repository'             => 'owner/example',
				'expected_branch'                 => 'main',
				'expected_credential_id'          => '',
				'expected_subdirectory'           => '',
				'expected_private'                => false,
				'expected_package_slug'           => 'example',
				'expected_deployment_policy'      => 'automatic',
				'expected_source'                 => 'branch',
				'expected_source_revision'        => '1',
				'expected_adoption_token'         => $token,
			)
		);
		$result  = null;
		$caught  = null;
		try {
			$lines = $this->captured_logs(
				static function () use ( $coordinator, $command, &$result, &$caught ): void {
					try {
						$result = $coordinator->execute_manual( $command );
					} catch ( DeploymentStorageFailure $failure ) {
						$caught = $failure;
					}
				}
			);
			self::assertSame( 1, $this->database->automatic_rollbacks, $lines );
			$queries  = $this->database->queries;
			$rollback = array_search( 'ROLLBACK', $queries, true );
			self::assertIsInt( $rollback, implode( '\n', $queries ) . '\n' . $lines );
			self::assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), array_values( array_filter( array_slice( $queries, 0, $rollback + 1 ), static fn ( string $query ): bool => in_array( $query, array( 'START TRANSACTION', 'ROLLBACK', 'COMMIT' ), true ) ) ) );
			self::assertSame( array(), preg_grep( '/^UPDATE .*SET (?:state|status) =/', array_slice( $queries, 0, $rollback ) ) );
			$settlement = array_slice( $queries, $rollback + 1 );
			self::assertContains( 'START TRANSACTION', $settlement );
			self::assertContains( 'COMMIT', $settlement );
			self::assertSame( 1, preg_match_all( "/^UPDATE .*SET state = 'failed'/m", implode( "\n", $settlement ) ) );
			self::assertSame( 1, preg_match_all( "/^UPDATE .*SET status = 'failed'/m", implode( "\n", $settlement ) ) );
			self::assertArrayNotHasKey( 'branch_refusal', $this->activity_facts() );
			self::assertStringNotContainsString( 'target_is_working_copy', $lines );
			self::assertNull( $this->database->rows[0]['mutation_started_at'] );
			self::assertSame( 0, $executor->calls );
			self::assertSame( 1, $archive->cleanup_calls );
			self::assertSame( array(), $this->database->option_rows );
			self::assertDirectoryExists( $target . '/.git' );
			self::assertStringNotContainsString( 'Deadlock', $lines );
			self::assertStringContainsString( '"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\AdmittedBranchDurabilityFailure"', $lines );
			self::assertStringContainsString( '"exception_code":"0"', $lines );
			self::assertStringContainsString( $this->database->rows[0]['correlation_id'], $lines );
			if ( $settlement_fails ) {
				self::assertInstanceOf( DeploymentStorageFailure::class, $caught );
				self::assertTrue( $caught->is_left_running() );
				self::assertNull( $result );
				self::assertSame( 'running', $this->database->rows[0]['state'] );
				self::assertSame( 'running', $this->activity_facts()['deployment_state'] );
				self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
				self::assertStringNotContainsString( '"step":"attempt_finished"', $lines );
			} else {
				self::assertNull( $caught );
				self::assertIsArray( $result );
				self::assertSame( 'worker_stopped', $result['outcome_code'] );
				self::assertSame( 'failed', $this->database->rows[0]['state'] );
				self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] );
				self::assertSame( 1, substr_count( $lines, '"step":"attempt_finished"' ) );
				$this->database->on_lock_release = null;
				$healthy                         = $coordinator->execute_manual( $command );
				self::assertSame( 'policy_blocked', $healthy['outcome_code'] );
				self::assertNotSame( $result['correlation_id'], $healthy['correlation_id'] );
				$facts = json_decode( (string) $this->database->activity_rows[1]['facts'], true );
				self::assertSame( 'target_is_working_copy', $facts['branch_refusal'] ?? null );
			}
		} finally {
			$this->remove_tree( $target );
		}
	}

	public function test_cron_working_copy_refusal_keeps_one_fact_and_one_repository_log(): void {
		require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
		$this->enable_activity();
		$target = WP_PLUGIN_DIR . '/example';
		$this->ensure_directory( $target . '/.git' );
		try {
			$this->download_fixture( 'example' );
			$attempt                          = $this->running_webhook_update( str_repeat( 'a', 40 ) );
			$this->database->rows[0]['state'] = 'queued';
			$executor                         = new ParityCoreExecutor();
			$coordinator                      = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ), executor: $executor );
			$worker                           = new \RAN\Deployment\DeploymentWorker( $this->attempts, $coordinator, new WordPressWorkerWakeup( $this->attempts ) );
			$lines                            = $this->captured_logs(
				static function () use ( $worker ): void {
					self::assertSame( 'processed', $worker->run_once()['status'] );
				}
			);
			self::assertSame( 'target_is_working_copy', $this->activity_facts()['branch_refusal'] ?? null );
			self::assertSame( $attempt->get_id(), $this->activity_facts()['deployment_attempt_id'] ?? null );
			self::assertSame( 1, substr_count( $lines, '"branch_refusal":"target_is_working_copy"' ) );
			self::assertSame( 0, $executor->calls );
			self::assertSame( array(), Recorder::fired(), 'A working copy installs nothing, so nothing is announced.' );
			self::assertDirectoryExists( $target . '/.git' );
		} finally {
			$this->remove_tree( $target );
		}
	}

	/** @return iterable<string,array{string,string}> */
	public static function working_copy_markers(): iterable {
		foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $marker ) {
			foreach ( array( 'file', 'directory', 'link' ) as $shape ) {
				yield $marker . ' ' . $shape => array( $marker, $shape );
			}
		}
	}

	public function test_missing_target_ancestor_marker_and_composer_metadata_do_not_refuse(): void {
		$target = WP_PLUGIN_DIR . '/example';
		$marker = WP_PLUGIN_DIR . '/.git';
		self::assertDirectoryDoesNotExist( $target );
		self::assertFileDoesNotExist( $marker );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Ancestor marker is deliberately outside the disposable package target.
		file_put_contents( $marker, 'ancestor' );
		try {
			foreach ( array( false, true ) as $metadata ) {
				if ( $metadata ) {
					$this->ensure_directory( $target );
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Composer metadata alone is a negative working-copy control.
					file_put_contents( $target . '/composer.json', '{}' );
				}
				$executor                  = new ParityCoreExecutor();
				$executor->after_execution = function (): void {
					$this->plugins->managed['fixture'] = $this->plugin( version: '2.0.0' );
				};
				$adapter                   = $this->adapter( $this->running_update(), new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ), executor: $executor );
				$this->download_fixture( 'example' );
				self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->deploy( $adapter ) );
				self::assertSame( 1, $executor->calls );
				$this->plugins->managed['fixture'] = $this->plugin();
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only this test's ancestor marker.
			unlink( $marker );
			$this->remove_tree( $target );
		}
	}

	public function test_guarded_github_archive_retains_post_download_head_authority_until_runner_verification(): void {
		$commit = '0123456789abcdef0123456789abcdef01234567';
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->github_repository_response(),
				$this->github_sha_response( $commit ),
			)
		);
		$provider = $this->guarded_github_provider();
		self::assertInstanceOf( GitHubProvider::class, $provider );
		$this->download_fixture( 'example' );
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$adapter                   = $this->adapter( $this->running_update(), $provider, executor: $executor );
		$outcome                   = $this->deploy( $adapter );

		self::assertSame(
			DeploymentOutcome::CODE_DEPLOYED,
			$outcome,
			sprintf(
				'Expected post-cleanup head verification before mutation; got outcome=%s resolved_ref=%s mutation_started_at=%s executor_calls=%d.',
				$outcome,
				(string) ( $this->database->rows[0]['resolved_ref'] ?? '' ),
				null === ( $this->database->rows[0]['mutation_started_at'] ?? null ) ? 'null' : 'set',
				$executor->calls
			)
		);
		self::assertSame( 1, $executor->calls );
		self::assertSame( $commit, $this->database->rows[0]['resolved_ref'] );
		self::assertNotNull( $this->database->rows[0]['mutation_started_at'] );
	}

	public function test_guarded_private_manual_initial_install_rechecks_after_archive_cleanup(): void {
		$commit = '1234567890abcdef1234567890abcdef12345678';
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( $this->github_repository_response( true, 'owner/install-plugin', 'R_install_plugin' ), $this->github_sha_response( $commit ) )
		);
		$this->download_fixture( 'example' );
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$adapter                   = $this->adapter(
			$this->running_install( 'example', is_private: true, credential_id: 'private-profile' ),
			$this->guarded_github_provider( array( 'private-profile' => 'github-resolution-token-canary' ) ),
			executor: $executor
		);

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->deploy( $adapter ) );
		self::assertSame( $commit, $this->database->rows[0]['resolved_ref'] );
		self::assertSame( 1, $executor->calls );
		self::assertNotNull( $this->database->rows[0]['mutation_started_at'] );
	}

	/** @return iterable<string, array{list<int|array<string,mixed>>,list<bool>}> */
	public static function private_archive_requests(): iterable {
		$redirect = array(
			'response' => array( 'code' => 302 ),
			'headers'  => array( 'location' => 'https://example.test/download.zip' ),
		);
		$limited  = array(
			'response' => array( 'code' => 429 ),
			'headers'  => array( 'retry-after' => '0' ),
		);
		yield 'initial retry' => array( array( $limited, 200 ), array( true, true ) );
		yield 'ordinary redirect' => array( array( $redirect, 200 ), array( true, false ) );
		yield 'redirect after initial retry' => array( array( $limited, $redirect, 200 ), array( true, true, false ) );
		yield 'transient on redirect' => array( array( $redirect, $limited, 200 ), array( true, false, false ) );
	}

	/**
	 * @param list<int|array<string,mixed>> $responses
	 * @param list<bool>                    $expected_auth
	 */
	#[DataProvider( 'private_archive_requests' )]
	public function test_guarded_github_archive_scopes_authorization_to_initial_request_and_retry( array $responses, array $expected_auth ): void {
		$commit = str_repeat( 'a', 40 );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( $this->github_repository_response( true, 'owner/install-plugin', 'R_install_plugin' ), $this->github_sha_response( $commit ) )
		);
		$this->download_fixture( 'example' );
		$adapter                                        = $this->adapter(
			$this->running_install( 'example', is_private: true, credential_id: 'private-profile' ),
			$this->guarded_github_provider( array( 'private-profile' => self::TOKEN_SENTINEL ) )
		);
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
		$artifact                                       = $adapter->prepare( $adapter->declaration(), null );
		$artifact->cleanup();

		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		$calls = $GLOBALS['ran_booster_admitted_http_calls'];
		self::assertCount( count( $expected_auth ), $calls );
		$expected_url = 'https://api.github.com/repos/owner/install-plugin/zipball/' . $commit;
		foreach ( $expected_auth as $index => $authenticated ) {
			self::assertSame( $authenticated, hash_equals( 'Bearer ' . self::TOKEN_SENTINEL, $calls[ $index ]['arguments']['headers']['Authorization'] ?? '' ) );
			self::assertSame( $expected_url, $calls[ $index ]['url'] );
			if ( is_array( $responses[ $index ] ) ) {
				$expected_url = $responses[ $index ]['headers']['location'] ?? $expected_url;
			}
			self::assertSame( $authenticated, isset( $calls[ $index ]['arguments']['headers']['Authorization'] ) );
		}
	}

	/** @return iterable<string, array{list<int|array<string,mixed>>,list<bool>,int}> */
	public static function refused_second_redirects(): iterable {
		$redirect = array(
			'response' => array( 'code' => 302 ),
			'headers'  => array( 'location' => 'https://example.test/download.zip' ),
		);
		$back     = array(
			'response' => array( 'code' => 307 ),
			'headers'  => array( 'location' => 'https://api.github.com/repos/owner/install-plugin/zipball/' . str_repeat( 'a', 40 ) ),
		);
		$limited  = array(
			'response' => array( 'code' => 429 ),
			'headers'  => array( 'retry-after' => '0' ),
		);
		yield 'anonymous redirect back to the initial URL' => array( array( $redirect, $back, 200 ), array( true, false ), 307 );
		yield 'second redirect after a retry of the first' => array( array( $redirect, $limited, $redirect, 200 ), array( true, false, false ), 302 );
	}

	/**
	 * @param list<int|array<string,mixed>> $responses
	 * @param list<bool>                    $expected_auth
	 */
	#[DataProvider( 'refused_second_redirects' )]
	public function test_guarded_github_archive_never_requests_a_second_redirect( array $responses, array $expected_auth, int $status ): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( $this->github_repository_response( true, 'owner/install-plugin', 'R_install_plugin' ), $this->github_sha_response( str_repeat( 'a', 40 ) ) )
		);
		$this->download_fixture( 'example' );
		$adapter                                        = $this->adapter(
			$this->running_install( 'example', is_private: true, credential_id: 'private-profile' ),
			$this->guarded_github_provider( array( 'private-profile' => self::TOKEN_SENTINEL ) )
		);
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
		$lines = $this->captured_logs(
			static function () use ( $adapter, $status ): void {
				try {
					$adapter->prepare( $adapter->declaration(), null );
					self::fail( 'A second archive redirect must be refused.' );
				} catch ( AdmittedBranchStageFailure $failure ) {
					self::assertSame( DeploymentOutcome::from_provider_failure( new RuntimeException( '', $status ) )->get_code(), $failure->outcome_code );
				}
			}
		);

		$calls = $GLOBALS['ran_booster_admitted_http_calls'];
		self::assertCount( count( $expected_auth ), $calls );
		foreach ( $expected_auth as $index => $authenticated ) {
			self::assertSame( $authenticated, isset( $calls[ $index ]['arguments']['headers']['Authorization'] ) );
		}
		self::assertStringContainsString( '"event":"archive_redirect_limit"', $lines );
		self::assertStringContainsString( '"http_status":"' . $status . '"', $lines );
		self::assertStringNotContainsString( 'example.test', $lines );
	}

	/** @return iterable<string, array{mixed, bool}> */
	public static function redirect_headers(): iterable {
		yield 'ordinary raw fields' => array( "Accept: application/zip\r\nX-Example: one\n two", true );
		yield 'ordinary map' => array( array( 'Accept' => 'application/zip' ), true );
		yield 'raw authorization field' => array( "Accept: application/zip\r\naUtHoRiZaTiOn: fixture", false );
		yield 'authorization map' => array( array( 'AUTHORIZATION' => 'fixture' ), false );
		yield 'repeated authorization field' => array( array( 'Authorization' => array( 'fixture', 'fixture' ) ), false );
		yield 'raw private-token field' => array( "Accept: application/zip\r\npRiVaTe-ToKeN: fixture", false );
		yield 'private-token map' => array( array( 'PRIVATE-TOKEN' => 'fixture' ), false );
		yield 'repeated private-token field' => array( array( 'Private-Token' => array( 'fixture', 'fixture' ) ), false );
		yield 'unsupported header representation' => array( new \stdClass(), false );
	}

	#[DataProvider( 'redirect_headers' )]
	public function test_redirect_requires_inspectable_anonymous_headers( mixed $headers, bool $allowed ): void {
		$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$redirect = 'https://example.test/download.zip';
		\RAN\RepositoryProvider\add_filter(
			'http_request_args',
			static function ( array $arguments, string $url ) use ( $redirect, $headers ): array {
				if ( $url === $redirect ) {
					$arguments['headers'] = $headers;
				}
				return $arguments;
			}
		);
		$GLOBALS['ran_booster_admitted_http_responses'] = array(
			array(
				'response' => array( 'code' => 302 ),
				'headers'  => array( 'location' => $redirect ),
			),
			200,
		);
		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() )->cleanup();
			self::assertTrue( $allowed );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertFalse( $allowed );
			self::assertSame( DeploymentOutcome::CODE_ARCHIVE_URL_INVALID, $failure->outcome_code );
		}
		self::assertCount( $allowed ? 2 : 1, $GLOBALS['ran_booster_admitted_http_calls'] );
	}

	/** @return iterable<string, array{string, mixed}> */
	public static function retry_stream_changes(): iterable {
		yield 'stream disabled' => array( 'stream', false );
		yield 'destination changed' => array( 'filename', 'other-fixture' );
		yield 'automatic redirects enabled' => array( 'redirection', 1 );
		yield 'request identity removed' => array( 'ran_booster_stream', null );
		yield 'byte limit changed' => array( 'limit_response_size', 1 );
	}

	#[DataProvider( 'retry_stream_changes' )]
	public function test_changed_retry_stream_preserves_the_transient_before_transport( string $field, mixed $value ): void {
		$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		\RAN\RepositoryProvider\add_filter(
			'http_request_args',
			static function ( array $args ) use ( $field, $value ): array {
				if ( array() !== $GLOBALS['ran_booster_admitted_http_calls'] ) {
					$args[ $field ] = $value;
				}
				return $args;
			}
		);
		$GLOBALS['ran_booster_admitted_http_responses'] = array( $this->status_with_retry_after( 429, '0' ), 404 );
		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'Changed stream configuration must refuse the retry.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $failure->outcome_code );
		}
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_nested_request_with_matching_arguments_leaves_the_owned_retry_available(): void {
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( $this->github_repository_response( true, 'owner/install-plugin', 'R_install_plugin' ), $this->github_sha_response( str_repeat( 'a', 40 ) ) )
		);
		$this->download_fixture( 'example' );
		$adapter = $this->adapter(
			$this->running_install( 'example', is_private: true, credential_id: 'private-profile' ),
			$this->guarded_github_provider( array( 'private-profile' => self::TOKEN_SENTINEL ) )
		);
		$nested  = false;
		\RAN\RepositoryProvider\add_filter(
			'http_request_args',
			static function ( array $args, string $url ) use ( &$nested ): array {
				if ( ! $nested && 1 === count( $GLOBALS['ran_booster_admitted_http_calls'] ) ) {
					$nested = true;
					\RAN\Deployment\wp_safe_remote_get( $url, $args );
				}
				return $args;
			},
			5
		);
		$GLOBALS['ran_booster_admitted_http_responses'] = array( $this->status_with_retry_after( 429, '0' ), 304, 200 );
		$adapter->prepare( $adapter->declaration(), null )->cleanup();
		$calls = $GLOBALS['ran_booster_admitted_http_calls'];
		self::assertCount( 3, $calls );
		self::assertTrue( isset( $calls[0]['arguments']['headers']['Authorization'] ) );
		self::assertFalse( isset( $calls[1]['arguments']['headers']['Authorization'] ) );
		self::assertTrue( isset( $calls[2]['arguments']['headers']['Authorization'] ) );
	}

	public function test_private_archive_preserves_transient_when_retry_authorization_fails(): void {
		$commit = str_repeat( 'a', 40 );
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array( $this->github_repository_response( true, 'owner/install-plugin', 'R_install_plugin' ), $this->github_sha_response( $commit ) )
		);
		$this->download_fixture( 'example' );
		$adapter = $this->adapter(
			$this->running_install( 'example', is_private: true, credential_id: 'private-profile' ),
			$this->guarded_github_provider( array( 'private-profile' => self::TOKEN_SENTINEL ) )
		);
		// A conflicting header prevents the one-use authorizer from signing the second request.
		$GLOBALS['ran_booster_admitted_http_request_args'] = static function (): void {
			\RAN\RepositoryProvider\add_filter(
				'http_request_args',
				static function ( array $arguments ): array {
					$arguments['headers']['Authorization'] = 'fixture-conflict';
					return $arguments;
				},
				5
			);
		};
		$GLOBALS['ran_booster_admitted_http_responses']    = array( $this->status_with_retry_after( 429, '0' ), 404 );
		try {
			$adapter->prepare( $adapter->declaration(), null );
			self::fail( 'The refused retry must preserve the original throttle.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $failure->outcome_code );
		}
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertCount( 2, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
	}

	public function test_private_provider_without_retry_authority_stops_on_the_initial_transient(): void {
		$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$adapter = $this->adapter( $this->running_install( 'example', is_private: true, credential_id: 'fixture' ), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( $this->status_with_retry_after( 503, '0' ), 404 );
		try {
			$adapter->prepare( $adapter->declaration(), null );
			self::fail( 'Private archive without fresh authorization must retain the transient outcome.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::from_provider_failure( new RuntimeException( '', 503 ) )->get_code(), $failure->outcome_code );
		}
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_guarded_webhook_rechecks_the_current_head_after_archive_cleanup(): void {
		$commit = 'abcdef0123456789abcdef0123456789abcdef01';
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->github_repository_response(),
				$this->github_branch_response( $commit ),
				$this->github_repository_response(),
				$this->github_branch_response( $commit ),
			)
		);
		$this->download_fixture( 'example' );
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$adapter                   = $this->adapter( $this->running_webhook_update( $commit ), $this->guarded_github_provider(), executor: $executor );

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $this->deploy( $adapter ) );
		self::assertCount( 4, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests() );
		self::assertSame( 1, $executor->calls );
	}

	public function test_guarded_webhook_stale_head_after_archive_cleanup_refuses_before_mutation(): void {
		$commit = 'abcdef0123456789abcdef0123456789abcdef01';
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue(
			array(
				$this->github_repository_response(),
				$this->github_branch_response( $commit ),
				$this->github_repository_response(),
				$this->github_branch_response( '1234567890abcdef1234567890abcdef12345678' ),
			)
		);
		$this->download_fixture( 'example' );
		$executor = new ParityCoreExecutor();
		$adapter  = $this->adapter( $this->running_webhook_update( $commit ), $this->guarded_github_provider(), executor: $executor );

		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $this->deploy( $adapter ) );
		self::assertSame( $commit, $this->database->rows[0]['resolved_ref'] );
		self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		self::assertSame( 0, $executor->calls );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_initial_identity_refuses_old_branch_api_before_provider_or_admission(): void {
				$old_runtime = new class() {
					public const ADMITTED_API_VERSION = 2;
				};
		class_alias( $old_runtime::class, BranchUpdater::class );
		$provider = new ParityRepositoryProvider( null );
		$command  = \RAN\PackageOperation::from_input(
			'install-plugin',
			array(
				'provider'               => 'gh',
				'provider_repository_id' => 'repo-id',
				'repository'             => 'owner/example',
				'branch'                 => 'main',
				'package_slug'           => 'example',
				'expected_identifier'    => 'example/main.php',
			)
		);
		try {
			$this->coordinator( $provider )->execute_manual( $command );
			self::fail( 'An old updater must refuse initial identity requests.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'The branch updater cannot verify the expected initial package identity.', $failure->getMessage() );
		}
		self::assertSame( array(), $this->database->rows );
		$adapter = $this->adapter( $this->running_install( 'example', expected_identifier: 'example/main.php' ), $provider );
		try {
			$adapter->declaration();
			self::fail( 'Queued work must also refuse an old updater.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, $failure->outcome_code );
		}
		self::assertSame( 0, $provider->prepare_calls );
	}

	public function test_coordinator_preserves_initial_identity_and_refuses_wrong_archive_main(): void {
				$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider        = new ParityRepositoryProvider( $archive );
		$this->download_fixture( 'example' );
		$command = \RAN\PackageOperation::from_input(
			'install-plugin',
			array(
				'provider'               => 'gh',
				'provider_repository_id' => 'repo-id',
				'repository'             => 'owner/example',
				'branch'                 => 'main',
				'package_slug'           => 'example',
				'expected_identifier'    => 'example/Main.php',
			)
		);
		$result  = $this->coordinator( $provider )->execute_manual( $command );
		self::assertSame( 'failed', $result['status'] );
		self::assertSame( 'example/Main.php', DeploymentRequest::from_json( (string) $this->database->rows[0]['request_json'] )->expected_identifier );
		self::assertSame( 0, $this->plugins->adopt_calls );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_initial_identity_survives_admission_and_blocks_wrong_installed_main_file(): void {
		$attempt = $this->running_install( 'example', expected_identifier: 'example/Main.php' );
		self::assertSame( 'example/Main.php', $attempt->get_request()->expected_identifier );
		self::assertNull( $attempt->get_request()->installed_identifier );
		$adapter     = $this->adapter( $attempt, new ParityRepositoryProvider( null ) );
		$declaration = $adapter->declaration();
		self::assertSame( 'example/Main.php', $declaration->expected_identifier );
		$this->plugins->installed = $this->plugin();
		try {
			$adapter->installed( $declaration );
			self::fail( 'A different installed main file must refuse.' );
		} catch ( RuntimeException $failure ) {
			self::assertSame( 'The installed package identity is unavailable.', $failure->getMessage() );
		}
		self::assertFalse( $adapter->adopt( $declaration ) );
		self::assertSame( 0, $this->plugins->adopt_calls );
	}

	public function test_initial_identity_is_rechecked_when_it_changes_after_installed_observation(): void {
		$adapter                  = $this->adapter( $this->running_install( 'example', expected_identifier: 'example/Main.php' ), new ParityRepositoryProvider( null ) );
		$declaration              = $adapter->declaration();
		$this->plugins->installed = $this->plugin( identifier: 'example/Main.php' );
		self::assertSame( 'example/Main.php', $adapter->installed( $declaration )['identifier'] );
		$this->plugins->installed = $this->plugin( identifier: 'example/other.php' );
		self::assertFalse( $adapter->adopt( $declaration ) );
		self::assertSame( 0, $this->plugins->adopt_calls );
	}

	public function test_webhook_admission_rejects_explicit_historical_selection_without_acknowledgement(): void {
		$request = new DeploymentRequest( 'owner/repo', null, false, 'main', 'repo', null, DeploymentPolicy::AUTOMATIC, null, selected_commit: str_repeat( 'a', 40 ) );
		$before  = $this->database->rows;
		try {
			$this->attempts->admit_webhook_batch(
				'gh',
				'historical-delivery',
				str_repeat( 'b', 64 ),
				array(
					array(
						'operation'               => 'update',
						'package_type'            => 'plugin',
						'provider_repository_id'  => 'repo-id',
						'requested_ref'           => str_repeat( 'a', 40 ),
						'package_source'          => 'branch',
						'package_source_revision' => 1,
						'request'                 => $request,
					),
				)
			);
			self::fail( 'Webhooks cannot request historical acquisition.' );
		} catch ( \RAN\Deployment\DeploymentStorageFailure ) {
			self::assertSame( $before, $this->database->rows );
		}
	}

	public function test_historical_mode_refuses_version_one_provider_before_preparation(): void {
		$provider = new ParityRepositoryProvider( null );
		$adapter  = $this->adapter( $this->running_update( str_repeat( 'a', 40 ) ), $provider );
		try {
			$adapter->declaration();
			self::fail( 'Unsupported historical acquisition must refuse.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, $failure->outcome_code );
		}
		self::assertSame( 0, $provider->prepare_calls );
	}

	public function test_historical_archive_keeps_tracking_branch_and_requires_exact_resolved_commit(): void {
		$commit   = str_repeat( 'a', 40 );
		$archive  = new ParityProviderArchive( $commit );
		$provider = new ParityRepositoryProvider( $archive, 2 );
		$attempt  = $this->running_update( $commit );
		self::assertSame( $commit, $attempt->get_request()->selected_commit );
		self::assertSame( 'main', $attempt->get_request()->configured_branch );
		$adapter = $this->adapter( $attempt, $provider );
		$this->download_fixture( 'example' );
		$declaration = $adapter->declaration();
		// The Branch updater treats selected_commit as rollback intent, so an update keeps it host-side only.
		self::assertNull( $declaration->selected_commit );
		self::assertNull( $declaration->expected_head );
		$artifact = $adapter->prepare( $declaration, $this->update_baseline() );
		self::assertNotNull( $provider->last_request );
		self::assertSame( $commit, $provider->last_request->selected_commit );
		self::assertSame( $commit, $provider->last_request->ref );
		self::assertNull( $provider->last_request->expected_branch );
		$artifact->cleanup();
	}

	public function test_update_to_an_older_selected_commit_is_refused_as_a_downgrade(): void {
		$commit   = str_repeat( 'b', 40 );
		$archive  = new ParityProviderArchive( $commit );
		$provider = new ParityRepositoryProvider( $archive, 2 );
		$attempt  = $this->running_update( $commit );
		$this->download_fixture( 'example', '0.0.1' );
		$outcome = $this->coordinator( $provider )->execute_claimed( $attempt );
		self::assertSame( DeploymentOutcome::CODE_DOWNGRADE_BLOCKED, $outcome->get_code() );
		self::assertSame( $commit, $provider->last_request?->selected_commit );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_coordinator_preserves_historical_selection_and_checks_installed_postconditions(): void {
		$commit   = str_repeat( 'a', 40 );
		$archive  = new ParityProviderArchive( $commit );
		$provider = new ParityRepositoryProvider( $archive, 2 );
		$attempt  = $this->running_update( $commit );
		$this->download_fixture( 'example' );
		$outcome = $this->coordinator( $provider )->execute_claimed( $attempt );
		self::assertSame( 'installed_version_mismatch', $outcome->get_code() );
		self::assertSame( $commit, $provider->last_request?->selected_commit );
		self::assertSame( 'main', (string) $this->plugins->managed['fixture']->get_branch() );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_historical_wrong_resolved_commit_cleans_before_download(): void {
		$archive  = new ParityProviderArchive( str_repeat( 'b', 40 ) );
		$provider = new ParityRepositoryProvider( $archive, 2 );
		$adapter  = $this->adapter( $this->running_update( str_repeat( 'a', 40 ) ), $provider );
		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'A different resolved commit must refuse.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID, $failure->outcome_code );
		}
		self::assertSame( 1, $archive->cleanup_calls );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] );
	}

	public function test_concrete_provider_download_is_bounded_and_cleans_after_success(): void {
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$adapter  = $this->adapter( $this->running_update(), $provider );
		$this->download_fixture( 'example' );

		$artifact = $adapter->prepare( $adapter->declaration(), $this->update_baseline() );

		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		$arguments = $GLOBALS['ran_booster_admitted_http_calls'][0]['arguments'];
		self::assertTrue( $arguments['stream'] );
		self::assertTrue( $arguments['reject_unsafe_urls'] );
		self::assertSame( self::MAXIMUM_ARTIFACT_BYTES + 1, $arguments['limit_response_size'] );
		self::assertSame( 1, $archive->cleanup_calls );
		$artifact->cleanup();
	}

	public function test_the_download_guard_marks_its_request_arguments_sensitive(): void {
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$adapter  = $this->adapter( $this->running_update(), $provider );
		$this->download_fixture( 'example' );
		$marked = array();
		$GLOBALS['ran_booster_admitted_http_request_args'] = static function () use ( &$marked ): void {
			// The guard sees the request arguments after the credential is injected, so a trace must not print them.
			foreach ( $GLOBALS['ran_booster_admitted_http_guards'] ?? array() as $guard ) {
				$parameter = ( new \ReflectionFunction( $guard ) )->getParameters()[1];
				$marked[]  = array( $parameter->getName(), array() !== $parameter->getAttributes( \SensitiveParameter::class ) );
			}
		};

		$adapter->prepare( $adapter->declaration(), $this->update_baseline() )->cleanup();

		self::assertSame( array( array( 'arguments', true ) ), $marked );
	}

	public function test_concrete_provider_download_retries_transient_status_before_success(): void {
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$adapter  = $this->adapter( $this->running_update(), $provider );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( $this->status_with_retry_after( 503, '2' ), 200 );

		$artifact = $adapter->prepare( $adapter->declaration(), $this->update_baseline() );

		self::assertCount( 2, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( array( 2 ), $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
		$artifact->cleanup();
	}

	/** @return iterable<string, array{list<int|array<string, mixed>>, string, int, list<int>}> */
	public static function download_refusals(): iterable {
		$limited = DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED;
		yield 'rate limit: 403 with an exhausted quota' => array(
			array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array( 'x-ratelimit-remaining' => '0' ),
				),
			),
			$limited,
			1,
			array(),
		);
		yield 'rate limit: 403 with Retry-After' => array(
			array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array( 'retry-after' => '30' ),
				),
			),
			$limited,
			1,
			array(),
		);
		yield 'plain 403 stays access denied' => array(
			array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array( 'x-ratelimit-remaining' => '12' ),
				),
			),
			DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED,
			1,
			array(),
		);
		yield '429 beyond the cap is not waited for' => array(
			array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => array( 'retry-after' => '60' ),
				),
			),
			$limited,
			1,
			array(),
		);
		yield '429 with no header is not retried' => array( array( 429 ), $limited, 1, array() );
		yield '503 with no header is not retried' => array( array( 503 ), DeploymentOutcome::from_provider_failure( new RuntimeException( '', 503 ) )->get_code(), 1, array() );
		yield '503 with a non-numeric Retry-After is not retried' => array(
			array(
				array(
					'response' => array( 'code' => 503 ),
					'headers'  => array( 'retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT' ),
				),
			),
			DeploymentOutcome::from_provider_failure( new RuntimeException( '', 503 ) )->get_code(),
			1,
			array(),
		);
		yield '429 retried once at the cap, then refused' => array(
			array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => array( 'retry-after' => '5' ),
				),
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => array( 'retry-after' => '5' ),
				),
			),
			$limited,
			2,
			array( 5 ),
		);
	}

	/**
	 * @param list<int|array<string, mixed>> $responses
	 * @param list<int>                      $sleeps
	 */
	#[DataProvider( 'download_refusals' )]
	public function test_concrete_provider_download_refuses_rate_limits_and_unbounded_retries( array $responses, string $code, int $calls, array $sleeps ): void {
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$adapter  = $this->adapter( $this->running_update(), $provider );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;

		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'The download must be refused.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( $code, $failure->outcome_code );
		}

		self::assertCount( $calls, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( $sleeps, $GLOBALS['ran_booster_admitted_sleeps'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_concrete_provider_download_waits_a_bounded_retry_after_on_429_before_the_single_retry(): void {
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$adapter  = $this->adapter( $this->running_update(), $provider );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( $this->status_with_retry_after( 429, '5' ), 200 );

		$artifact = $adapter->prepare( $adapter->declaration(), $this->update_baseline() );

		self::assertCount( 2, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( array( 5 ), $GLOBALS['ran_booster_admitted_sleeps'] );
		$artifact->cleanup();
	}

	public function test_concrete_provider_download_over_the_size_limit_is_too_large_not_corrupt(): void {
		foreach ( array(
			'over the limit' => array( self::MAXIMUM_ARTIFACT_BYTES + 1, DeploymentOutcome::CODE_ARCHIVE_COMPRESSED_TOO_LARGE ),
			'at the limit'   => array( self::MAXIMUM_ARTIFACT_BYTES, DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID ),
		) as $case => list( $bytes, $code ) ) {
			$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$provider = new ParityRepositoryProvider( $archive );
			$adapter  = $this->adapter( $this->running_update(), $provider );
			$path     = $this->download_fixture( 'example' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			file_put_contents( $path, str_repeat( 'a', $bytes ) );

			try {
				$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
				self::fail( $case );
			} catch ( AdmittedBranchStageFailure $failure ) {
				// An at-limit file passes the size check and then fails as an invalid ZIP, never as too large.
				self::assertSame( $code, $failure->outcome_code, $case );
			}
			$this->database->rows = array();
		}
	}

	/** @return array<string, mixed> */
	private function status_with_retry_after( int $status, string $seconds ): array {
		return array(
			'response' => array( 'code' => $status ),
			'headers'  => array( 'retry-after' => $seconds ),
		);
	}

	public function test_concrete_provider_download_maps_wp_error_and_cleans(): void {
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$adapter  = $this->adapter( $this->running_update(), $provider );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( 'wp_error' );

		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'A WordPress transport error must fail the admitted archive acquisition.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED, $failure->outcome_code );
		}

		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_concrete_provider_download_maps_terminal_status_and_cleans(): void {
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$adapter  = $this->adapter( $this->running_update(), $provider );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = array( 404 );

		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'A terminal provider response must fail the admitted archive acquisition.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING, $failure->outcome_code );
		}

		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_concrete_provider_download_rejects_unsafe_url_before_http_and_cleans(): void {
		$archive      = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$archive->url = 'http://example.test/archive.zip';
		$provider     = new ParityRepositoryProvider( $archive );
		$adapter      = $this->adapter( $this->running_update(), $provider );
		$this->download_fixture( 'example' );

		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'An unsafe provider URL must be rejected before HTTP.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_ARCHIVE_URL_INVALID, $failure->outcome_code );
		}

		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	/** @return iterable<string, array{list<int|array<string, mixed>>, ?string, string}> */
	public static function credentialed_download_failures(): iterable {
		$signed    = 'https://cdn.example.test/signed.zip?token=' . self::URL_SENTINEL;
		$redirect  = array(
			'response' => array( 'code' => 302 ),
			'headers'  => array( 'location' => $signed ),
		);
		$unsafe    = static fn ( string $location ): array => array(
			'response' => array( 'code' => 302 ),
			'headers'  => array( 'location' => $location ),
		);
		$invalid   = DeploymentOutcome::CODE_ARCHIVE_URL_INVALID;
		$transport = array(
			'ran_booster_test_wp_error' => true,
			'response'                  => array( 'code' => 0 ),
			'message'                   => 'cURL error 6: could not resolve ' . $signed,
		);
		yield 'WP_Error message carrying the signed URL' => array( array( $transport ), null, DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED );
		yield '302 with a token query, then 404' => array( array( $redirect, 404 ), null, DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING );
		yield '302 with a token query, then 503' => array( array( $redirect, 503 ), null, DeploymentOutcome::from_provider_failure( new RuntimeException( '', 503 ) )->get_code() );
		yield 'a second redirect' => array( array( $redirect, $redirect, 200 ), null, DeploymentOutcome::from_provider_failure( new RuntimeException( '', 302 ) )->get_code() );
		yield 'redirect to plain HTTP with a token' => array( array( $unsafe( 'http://cdn.example.test/a.zip?token=' . self::URL_SENTINEL ) ), null, $invalid );
		yield 'redirect with userinfo' => array( array( $unsafe( 'https://user:' . self::URL_SENTINEL . '@cdn.example.test/a.zip' ) ), null, $invalid );
		yield 'initial URL with userinfo and a token' => array( array(), 'https://user:' . self::URL_SENTINEL . '@example.test/a.zip?token=' . self::URL_SENTINEL, $invalid );
		yield '403 whose body and headers carry the sentinel' => array(
			array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array(
						'x-ratelimit-remaining' => '12',
						'x-detail'              => $signed,
					),
					'body'     => $signed,
				),
			),
			null,
			DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED,
		);
	}

	/** @param list<int|array<string, mixed>> $responses */
	#[DataProvider( 'credentialed_download_failures' )]
	public function test_failed_download_keeps_credentialed_urls_out_of_every_sink( array $responses, ?string $url, string $code ): void {
		$this->enable_activity();
		$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		if ( null !== $url ) {
			$archive->url = $url;
		}
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
		$outcome                                        = null;
		$lines = $this->captured_logs(
			function () use ( $archive, &$outcome ): void {
				$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( $code, $outcome->get_code() );
		self::assertSame( $code, $this->database->rows[0]['outcome_code'] );
		$sinks = $lines . print_r( array( $outcome, $this->database->rows, $this->database->activity_rows, $this->database->option_rows ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Collects every durable sink into one string for the leak assertion.
		self::assertStringNotContainsString( self::URL_SENTINEL, $sinks );
	}

	/** @param list<int|array<string, mixed>> $responses */
	#[DataProvider( 'credentialed_download_failures' )]
	public function test_failed_download_exception_carries_only_the_closed_code( array $responses, ?string $url, string $code ): void {
		$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		if ( null !== $url ) {
			$archive->url = $url;
		}
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
		$this->download_fixture( 'example' );
		$GLOBALS['ran_booster_admitted_http_responses'] = $responses;

		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'The download must be refused.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( $code, $failure->outcome_code );
			self::assertNull( $failure->getPrevious() );
			self::assertStringNotContainsString( self::URL_SENTINEL, $failure->getMessage() . $failure->getTraceAsString() );
		}
	}

	/** @return array<string, array{?string, string, string}> */
	public static function validator_causes(): array {
		return array(
			'not a zip'        => array( "not a zip /private/path token=abc\n", DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID, '1001', 'RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\ReasonedFailure' ),
			'no plugin header' => array( null, DeploymentOutcome::CODE_PACKAGE_PLUGIN_MISSING, '1019', 'RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\ReasonedFailure' ),
		);
	}

	#[DataProvider( 'validator_causes' )]
	public function test_validator_causes_map_to_reserved_outcomes_and_log_only_class_and_code( ?string $bytes, string $outcome, string $code, string $logged_class ): void {
		$directory = sys_get_temp_dir() . '/ran-booster-cause-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		mkdir( $directory, 0700 );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn(): int => strtotime( '2026-07-23T12:00:00Z' ) );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
			$path    = $this->download_fixture( 'example' );
			if ( null === $bytes ) {
				$zip = new ZipArchive();
				$zip->open( $path, ZipArchive::OVERWRITE );
				$zip->addFromString( 'example/example.php', "<?php\n" );
				$zip->close();
			} else {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				file_put_contents( $path, $bytes );
			}
			try {
				$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
				self::fail( 'The invalid archive must be refused.' );
			} catch ( AdmittedBranchStageFailure $failure ) {
				self::assertSame( $outcome, $failure->outcome_code );
			}
			$lines = implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
			self::assertStringContainsString( '"exception_class":"' . $logged_class . '","exception_code":"' . $code . '"', $lines );
			self::assertStringNotContainsString( 'private', $lines );
			self::assertStringNotContainsString( 'token=abc', $lines );
			self::assertStringNotContainsString( 'not a readable', $lines );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( array_filter( (array) glob( $directory . '/*' ), 'is_string' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			rmdir( $directory );
		}
	}

	public function test_post_mutation_managed_snapshot_drift_finishes_interrupted(): void {
		$archive                  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider                 = new ParityRepositoryProvider( $archive );
		$executor                 = new ParityCoreExecutor();
		$attempt                  = $this->running_update();
		$adapter                  = $this->adapter( $attempt, $provider, executor: $executor );
		$this->plugins->installed = $this->plugin( version: '2.0.0' );
		$this->download_fixture( 'example' );
		$executor->after_execution = function (): void {
			$this->plugins->managed = array( 'fixture' => $this->plugin( repository: 'other/example' ) );
		};

		$code = $this->deploy( $adapter );

		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $code );
		self::assertSame( 1, $executor->calls );
		self::assertSame( DeploymentState::NEEDS_ATTENTION->value, $this->database->rows[0]['state'] );
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $this->database->rows[0]['outcome_code'] );
	}

	public function test_repository_source_owner_appearing_after_preparation_blocks_mutation(): void {
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$executor = new ParityCoreExecutor();
		$attempt  = $this->running_install( 'new-branch' );
		$adapter  = $this->adapter( $attempt, $provider, executor: $executor );
		$this->download_fixture( 'new-branch' );
		$archive->on_cleanup = function (): void {
			$this->source_database->rows[] = (object) array(
				'type'                   => '2',
				'package'                => 'release-theme',
				'source'                 => PackageSource::RELEASE_ASSET->value,
				'provider'               => 'gh',
				'provider_repository_id' => 'R_install_plugin',
			);
		};

		$code = $this->deploy( $adapter );

		self::assertSame( DeploymentOutcome::CODE_REPOSITORY_SOURCE_CONFLICT, $code );
		self::assertSame( 0, $executor->calls );
		self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_exact_replacement_lock_token_is_preserved_and_attempt_remains_running(): void {
		$attempt = $this->running_update();
		$adapter = $this->adapter( $attempt, new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) );

		try {
			$adapter->run(
				function (): void {
					$this->database->option_rows['auto_updater.lock'] = '1777777777';
				}
			);
			self::fail( 'Replacing the exact updater-lock token must fail closed.' );
		} catch ( BranchDeploymentLockReleaseFailure ) {
			self::assertSame( '1777777777', $this->database->option_rows['auto_updater.lock'] );
			self::assertSame( DeploymentState::RUNNING->value, $this->database->rows[0]['state'] );
		}
	}

	public function test_lock_release_storage_failure_leaves_attempt_running(): void {
		$attempt                             = $this->running_update();
		$adapter                             = $this->adapter( $attempt, new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) );
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';

		try {
			$adapter->run( static fn (): string => 'mutated' );
			self::fail( 'A storage failure while releasing the updater lock must remain ambiguous.' );
		} catch ( BranchDeploymentLockStorageFailure ) {
			self::assertSame( DeploymentState::RUNNING->value, $this->database->rows[0]['state'] );
			self::assertArrayHasKey( 'auto_updater.lock', $this->database->option_rows );
		}
	}

	public function test_successful_coordinator_run_is_unchanged_and_logs_no_throw(): void {
		$outcome                   = null;
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$this->download_fixture( 'example' );
		$lines = $this->captured_logs(
			function () use ( $executor, &$outcome ): void {
				$outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ), executor: $executor )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		self::assertSame( DeploymentState::SUCCEEDED->value, $this->database->rows[0]['state'] );
		self::assertStringNotContainsString( 'deployment execution threw', $lines );
	}

	/** @return iterable<string, array{string}> */
	public static function deployed_branch_routes(): iterable {
		yield 'manual install' => array( 'manual' );
		yield 'reinstall from the queue' => array( 'reinstall' );
		yield 'push delivery' => array( 'push' );
	}

	#[DataProvider( 'deployed_branch_routes' )]
	public function test_a_deployed_branch_route_announces_one_install_after_the_updater_lock_is_released( string $route ): void {
		$commit    = str_repeat( 'a', 40 );
		$lock_held = array();
		Recorder::listen(
			function () use ( &$lock_held ): void {
				$lock_held[] = array_key_exists( 'auto_updater.lock', $this->database->option_rows );
			}
		);
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$this->download_fixture( 'example' );
		$coordinator = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( $commit ) ), executor: $executor );

		$code = match ( $route ) {
			'manual' => $coordinator->execute_manual(
				\RAN\PackageOperation::from_input(
					'install-plugin',
					array(
						'provider'               => 'gh',
						'provider_repository_id' => 'R_install_plugin',
						'repository'             => 'owner/install-plugin',
						'branch'                 => 'main',
						'package_slug'           => 'example',
						'expected_identifier'    => 'example/example.php',
						'credential_id'          => 'credential-token-sentinel',
					)
				)
			)['outcome_code'],
			'reinstall' => $coordinator->execute_claimed( $this->running_update() )->get_code(),
			default => $coordinator->execute_claimed( $this->running_webhook_update( $commit ) )->get_code(),
		};

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $code );
		self::assertSame( array( false ), $lock_held, 'The listener runs once, after the updater lock row is gone.' );
		self::assertSame(
			array(
				array(
					'package_type'     => 'plugin',
					'identifier'       => 'example/example.php',
					'slug'             => 'example',
					'path'             => rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example',
					'source'           => 'branch',
					'trigger'          => 'reinstall' === $route ? 'manual' : $route,
					'version'          => '2.0.0',
					'previous_version' => 'manual' === $route ? null : '1.0.0',
					'branch'           => 'main',
					'commit'           => $commit,
					'release_tag'      => null,
				),
			),
			Recorder::fired()
		);
		self::assertStringNotContainsString( 'credential-token-sentinel', (string) wp_json_encode( Recorder::fired() ) );
	}

	public function test_a_deployed_branch_theme_announces_its_theme_folder(): void {
		$attempt = $this->running_theme_update();
		$fixture = $this->download_fixture( 'example' );
		$zip     = new ZipArchive();
		self::assertTrue( $zip->open( $fixture ) );
		$zip->deleteName( 'example/example.php' );
		$zip->addFromString( 'example/style.css', "/*\nTheme Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			( new \ReflectionProperty( \RAN\Theme::class, 'version' ) )->setValue( $this->themes->managed, '2.0.0' );
		};

		$outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ), executor: $executor )->execute_claimed( $attempt );

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		$fired = Recorder::fired();
		self::assertCount( 1, $fired );
		self::assertSame( 'theme', $fired[0]['package_type'] );
		self::assertSame( 'example', $fired[0]['identifier'] );
		self::assertSame( rtrim( Recorder::theme_root( 'example' ), '/\\' ) . '/example', $fired[0]['path'] );
		self::assertSame( array( '1.0.0', '2.0.0', 'manual' ), array( $fired[0]['previous_version'], $fired[0]['version'], $fired[0]['trigger'] ) );
	}

	public function test_a_failed_or_unverified_branch_deployment_announces_nothing(): void {
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new RuntimeException( 'expired credential', 401 );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, $this->coordinator( $provider )->execute_claimed( $this->running_webhook_update() )->get_code() );
		self::assertSame( array(), Recorder::fired() );

		// The files were written, but the installed version is not the archive's, so the install is not a success.
		$this->database->rows = array();
		$this->download_fixture( 'example' );
		self::assertSame( DeploymentOutcome::CODE_INSTALLED_VERSION_MISMATCH, $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) )->execute_claimed( $this->running_update() )->get_code() );
		self::assertSame( array(), Recorder::fired() );
	}

	public function test_a_throwing_listener_leaves_the_branch_deployment_succeeded_and_is_logged(): void {
		Recorder::listen(
			static function (): never {
				throw new \DomainException( 'token=listener-secret-sentinel' );
			}
		);
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$this->download_fixture( 'example' );
		$outcome = null;
		$lines   = $this->captured_logs(
			function () use ( $executor, &$outcome ): void {
				$outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ), executor: $executor )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome->get_code() );
		self::assertSame( DeploymentState::SUCCEEDED->value, $this->database->rows[0]['state'] );
		self::assertArrayNotHasKey( 'auto_updater.lock', $this->database->option_rows );
		self::assertStringContainsString( 'package installed listener failed', $lines );
		self::assertStringNotContainsString( 'deployment execution threw', $lines );
		self::assertStringNotContainsString( 'listener-secret-sentinel', $lines );
	}

	public function test_lock_release_storage_failure_is_settled_as_interrupted_and_logged_by_class_and_code(): void {
		$this->enable_activity();
		$outcome = null;
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
		$lines                               = $this->captured_logs(
			function () use ( &$outcome ): void {
				$outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $outcome->get_code() );
		self::assertSame( DeploymentState::NEEDS_ATTENTION->value, $this->database->rows[0]['state'] );
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $this->database->rows[0]['outcome_code'] );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		self::assertStringContainsString( 'deployment execution threw', $lines );
		self::assertStringContainsString( '"exception_class":"RAN\\\\WPBranchUpdater\\\\V1\\\\Runtime\\\\BranchDeploymentLockStorageFailure"', $lines );
		self::assertStringNotContainsString( 'database details must not escape', $lines );
	}

	public function test_mutation_start_record_failure_is_settled_as_worker_stopped_without_message_text(): void {
		$this->enable_activity();
		$outcome = null;
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = 'SET mutation_started_at';
		$lines                               = $this->captured_logs(
			function () use ( &$outcome ): void {
				$outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $outcome->get_code() );
		self::assertSame( DeploymentState::FAILED->value, $this->database->rows[0]['state'] );
		self::assertNull( $this->database->rows[0]['mutation_started_at'] );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		self::assertStringContainsString( 'deployment execution threw', $lines );
		self::assertStringNotContainsString( 'database details must not escape', $lines );
	}

	public function test_webhook_attempt_settled_after_a_throw_is_notified_once(): void {
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
		$notifier                            = new ParityFailureNotifier( $this->database );

		$outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ), $notifier )->execute_claimed( $this->running_webhook_update( str_repeat( 'a', 40 ) ) );

		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $outcome->get_code(), (string) $this->database->rows[0]['outcome_code'] );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		self::assertCount( 1, $notifier->attempts );
		self::assertSame( 'needs_attention', $notifier->stored_states[0] );
	}

	public function test_unattended_cron_bulk_failure_notifies_but_interactive_manual_reinstall_does_not(): void {
		$this->enable_activity();
		$provider                  = new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) );
		$provider->prepare_failure = new RuntimeException( 'upstream outage', 502 );
		$notifier                  = new ParityFailureNotifier( $this->database );
		$coordinator               = $this->coordinator( $provider, $notifier );

		// Queued bulk reinstall executed via cron (execute_claimed) notifies on failure.
		$bulk_outcome = $coordinator->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentState::FAILED, $bulk_outcome->get_state() );
		self::assertCount( 1, $notifier->attempts );
		self::assertSame( 'manual', $notifier->attempts[0]->safe_data()['source'] );

		// Single interactive manual reinstall (execute_manual) does not invoke the failure email notifier.
		$token = 'gh:R_example:11111111-1111-4111-8111-111111111111';
		$this->database->management['example/example.php']      = $token;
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
		$command = \RAN\PackageOperation::from_input(
			'update-plugin',
			array(
				'file'                            => 'example/example.php',
				'repository'                      => 'owner/example',
				'expected_provider'               => 'gh',
				'expected_provider_repository_id' => 'R_example',
				'expected_repository'             => 'owner/example',
				'expected_branch'                 => 'main',
				'expected_credential_id'          => '',
				'expected_subdirectory'           => '',
				'expected_private'                => false,
				'expected_package_slug'           => 'example',
				'expected_deployment_policy'      => 'automatic',
				'expected_source'                 => 'branch',
				'expected_source_revision'        => '1',
				'expected_adoption_token'         => $token,
			)
		);
		$manual  = $coordinator->execute_manual( $command );
		self::assertSame( 'failed', $manual['status'] );
		self::assertCount( 1, $notifier->attempts, 'Single interactive manual Reinstall must not trigger failure emails.' );
	}

	public function test_reconcile_review_and_activity_failure_share_transaction(): void {
		$this->enable_activity();
		$attempt = $this->running_update();
		$this->attempts->mark_mutation_started( $attempt->get_id() );
		$attention = $this->attempts->reconcile_confirmed_stopped( $attempt->get_id(), runner_throw: true );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		try {
			$this->running_update();
			self::fail( 'Unresolved automatic settlement must block another attempt.' );
		} catch ( DeploymentStorageFailure $failure ) {
			self::assertSame( $attention->get_id(), $failure->get_active_attempt()['id'] ?? null );
		}
		$this->attempts->resolve_needs_attention( $attention->get_id(), $attention->get_correlation_id(), 7 );
		self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
	}

	public function test_activity_write_failure_rolls_back_automatic_settlement(): void {
		$this->enable_activity();
		$attempt                             = $this->running_update();
		$this->database->fail_query_contains = "SET status = 'failed'";
		try {
			$this->attempts->reconcile_confirmed_stopped( $attempt->get_id(), runner_throw: true );
			self::fail( 'Activity failure must roll back the attempt.' );
		} catch ( DeploymentStorageFailure ) {
			self::assertSame( 'running', $this->database->rows[0]['state'] );
			self::assertSame( 'running', $this->activity_facts()['deployment_state'] ?? null );
			self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
		}
	}

	public function test_manual_execution_records_throw_settlement_without_message(): void {
				$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = "SET state = 'failed'";
		$this->database->query_failure       = new ParityRunnerException( 'token=secret-shaped-private-value', 42 );
		$command                             = \RAN\PackageOperation::from_input(
			'install-plugin',
			array(
				'provider'               => 'gh',
				'provider_repository_id' => 'repo-id',
				'repository'             => 'owner/example',
				'branch'                 => 'main',
				'package_slug'           => 'example',
				'expected_identifier'    => 'example/Main.php',
			)
		);
		$result                              = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) )->execute_manual( $command );
		self::assertSame( 'worker_stopped', $result['outcome_code'] );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
		self::assertStringNotContainsString( 'secret-shaped-private-value', implode( ' ', $result ) );
	}

	public function test_cron_worker_records_throw_settlement_for_queued_manual_attempt(): void {
		require_once __DIR__ . '/../Portability/WpPusherCoexistenceWordPressFunctions.php';
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->running_update();
		$this->database->rows[0]['state']    = 'queued';
		$this->database->fail_query_contains = 'SET mutation_started_at';
		$coordinator                         = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) );
		$worker                              = new \RAN\Deployment\DeploymentWorker( $this->attempts, $coordinator, new WordPressWorkerWakeup( $this->attempts ) );
		$result                              = $worker->run_once();
		self::assertSame( 'processed', $result['status'] );
		self::assertSame( 'worker_stopped', $this->database->rows[0]['outcome_code'] );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null );
	}

	/** @return array<string,array{\Throwable,bool}> */
	public static function thrown_classes(): array {
		return array(
			'namespaced' => array( new ParityRunnerException( 'token=secret-shaped-private-value', 42 ), true ),
			'anonymous'  => array( new class( 'token=secret-shaped-private-value', 42 ) extends \RuntimeException {}, false ),
			'overlong'   => array( new LongExceptionXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX( 'token=secret-shaped-private-value', 42 ), false ),
		);
	}

	#[DataProvider( 'thrown_classes' )]
	public function test_throwing_runner_does_not_expose_message_or_prevent_settlement( \Throwable $failure, bool $class_is_safe ): void {
		$this->enable_activity();
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = "SET state = 'succeeded'";
		$this->database->query_failure       = $failure;
		$executor                            = new ParityCoreExecutor();
		$executor->after_execution           = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$outcome                             = null;
		$attempt                             = $this->running_update();
		$lines                               = $this->captured_logs(
			function () use ( $attempt, $executor, &$outcome ): void {
				$outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ), executor: $executor )->execute_claimed( $attempt );
			}
		);
		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_INTERRUPTED, $outcome->get_code() );
		self::assertSame( 'runner_throw', $this->activity_facts()['deployment_settled_by'] ?? null, $lines );
		self::assertStringNotContainsString( 'secret-shaped-private-value', $lines . (string) \RAN\Activity\wp_json_encode( $this->database->activity_rows ) );
		self::assertStringContainsString( $attempt->get_correlation_id(), $lines );
		self::assertStringContainsString( '"exception_code":"42"', $lines );
		if ( $class_is_safe ) {
			self::assertStringContainsString( '"exception_class":"RAN\\\\Tests\\\\Deployment\\\\ParityRunnerException"', $lines );
		}
	}


	public function test_row_already_settled_by_someone_else_keeps_the_original_failure(): void {
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = 'DELETE FROM `wp_options`';
		$executor                            = new ParityCoreExecutor();
		$executor->after_execution           = function (): void {
			$this->database->rows[0]['state']        = DeploymentState::FAILED->value;
			$this->database->rows[0]['outcome_code'] = DeploymentOutcome::CODE_WORKER_STOPPED;
			$this->database->rows[0]['finished_at']  = '2026-09-14 00:00:00';
		};
		$before                              = null;
		$caught                              = null;
		$coordinator                         = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ), executor: $executor );
		$attempt                             = $this->running_update();
		try {
			$coordinator->execute_claimed( $attempt );
		} catch ( \Throwable $failure ) {
			$caught = $failure;
		}
		$before = $this->database->rows[0];

		self::assertInstanceOf( BranchDeploymentLockStorageFailure::class, $caught );
		self::assertSame( DeploymentOutcome::CODE_WORKER_STOPPED, $before['outcome_code'] );
		self::assertSame( DeploymentState::FAILED->value, $before['state'] );
	}

	public function test_unwritable_attempt_row_is_reported_left_running_with_fixed_text_only(): void {
		$this->download_fixture( 'example' );
		$this->database->fail_query_contains = 'UPDATE `wp_ran_booster_deployment_attempts`';
		$attempt                             = $this->running_update();
		$coordinator                         = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) ) );
		$caught                              = null;
		$lines                               = $this->captured_logs(
			static function () use ( $coordinator, $attempt, &$caught ): void {
				try {
					$coordinator->execute_claimed( $attempt );
				} catch ( DeploymentStorageFailure $failure ) {
					$caught = $failure;
				}
			}
		);

		self::assertInstanceOf( DeploymentStorageFailure::class, $caught );
		self::assertTrue( $caught->is_left_running() );
		self::assertSame( $attempt->get_correlation_id(), $caught->get_active_correlation_id() );
		self::assertSame( DeploymentState::RUNNING->value, $this->database->rows[0]['state'] );
		self::assertStringContainsString( 'deployment attempt left running', $lines );
		self::assertStringNotContainsString( 'database details must not escape', $lines );
	}

	public function test_single_file_plugin_is_rejected_before_provider_contact(): void {
		$this->plugins->managed = array( 'fixture' => $this->plugin( identifier: 'example.php' ) );
		$provider               = new ParityRepositoryProvider( new ParityProviderArchive( str_repeat( 'a', 40 ) ) );
		$attempt                = $this->running_update();
		$coordinator            = $this->coordinator( $provider );

		$outcome = $coordinator->execute_claimed( $attempt );

		self::assertSame( DeploymentOutcome::CODE_PACKAGE_SINGLE_FILE_UNSUPPORTED, $outcome->get_code() );
		self::assertSame( 0, $provider->prepare_calls );
		self::assertSame( DeploymentState::FAILED->value, $this->database->rows[0]['state'] );
	}

	public function test_exact_adoption_conflict_remains_verified_success(): void {
		$outcome = $this->adoption_conflict_outcome( true );

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $outcome );
		self::assertSame( DeploymentState::SUCCEEDED->value, $this->database->rows[0]['state'] );
		self::assertSame( 1, $this->plugins->adopt_calls );
	}

	public function test_mismatched_adoption_conflict_becomes_persistence_uncertain(): void {
		$outcome = $this->adoption_conflict_outcome( false );

		self::assertSame( DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN, $outcome );
		self::assertSame( DeploymentState::NEEDS_ATTENTION->value, $this->database->rows[0]['state'] );
		self::assertSame( 1, $this->plugins->adopt_calls );
	}

	public function test_terminal_webhook_failure_notifies_only_after_durable_finish(): void {
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new RuntimeException( 'expired credential', 401 );
		$notifier                  = new ParityFailureNotifier( $this->database );
		$attempt                   = $this->running_webhook_update();
		$coordinator               = $this->coordinator( $provider, $notifier );

		$outcome = $coordinator->execute_claimed( $attempt );

		self::assertSame( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, $outcome->get_code() );
		self::assertCount( 1, $notifier->attempts );
		self::assertSame( 'failed', $notifier->stored_states[0] );
		self::assertSame( DeploymentState::FAILED, $notifier->attempts[0]->get_state() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED, $notifier->attempts[0]->get_outcome()?->get_code() );
	}

	public function test_a_provider_archive_failure_is_logged_by_reason_and_maps_to_the_closed_outcome(): void {
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new RuntimeException( 'sentinel-provider-message ghp_abcdefghijklmnop1234', 404 );
		$outcome                   = null;
		$lines                     = $this->captured_logs(
			function () use ( $provider, &$outcome ): void {
				$outcome = $this->coordinator( $provider )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_REPOSITORY_MISSING, $outcome->get_code() );
		self::assertStringContainsString( 'branch provider archive request failed', $lines );
		self::assertStringContainsString( '"reason":"repository_not_found_or_no_access","http_status":404', $lines );
		self::assertStringContainsString( '"step":"prepare_archive"', $lines );
		self::assertStringNotContainsString( 'sentinel-provider-message', $lines );
		self::assertStringNotContainsString( 'ghp_', $lines );
	}

	public function test_a_carried_provider_reason_wins_over_the_exception_code_for_the_outcome(): void {
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'rate_limited_secondary', 403, 30 ) );
		$outcome                   = null;
		$lines                     = $this->captured_logs(
			function () use ( $provider, &$outcome ): void {
				$outcome = $this->coordinator( $provider )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code() );
		self::assertStringContainsString( '"reason":"rate_limited_secondary","http_status":403,"retry_after":30', $lines );
	}

	public function test_a_head_verification_failure_is_logged_by_reason_and_maps_to_the_closed_outcome(): void {
		$archive            = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$archive->on_verify = static function (): void {
			throw new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'http_5xx', 500 ) );
		};
		$this->download_fixture( 'example' );
		$outcome = null;
		$lines   = $this->captured_logs(
			function () use ( $archive, &$outcome ): void {
				$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, $outcome->get_code() );
		self::assertStringContainsString( 'branch head verification failed', $lines );
		self::assertStringContainsString( '"reason":"http_5xx","http_status":500', $lines );
		self::assertStringContainsString( '"step":"verify_current_head"', $lines );
	}

	/** @return iterable<string, array{list<mixed>, string}> */
	public static function failed_private_provider_calls(): iterable {
		$private = array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"id":"R_install_plugin","full_name":"owner/install-plugin","private":true,"default_branch":"main"}',
		);
		$failure = static fn ( int $status ): array => array(
			'response' => array( 'code' => $status ),
			'headers'  => array( 'x-detail' => self::TOKEN_SENTINEL ),
			'body'     => '{"message":"' . self::TOKEN_SENTINEL . '"}',
		);
		yield 'identity rejected with 401' => array( array( $failure( 401 ) ), DeploymentOutcome::CODE_PROVIDER_CREDENTIAL_REJECTED );
		yield 'identity denied with 403' => array( array( $failure( 403 ) ), DeploymentOutcome::CODE_PROVIDER_ACCESS_DENIED );
		yield 'identity fails with 500' => array( array( $failure( 500 ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
		yield 'branch lookup fails with 502' => array( array( $private, $failure( 502 ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
		yield 'transport error' => array( array( new \RAN\BoosterGitHubProvider\V1\RepositoryResolverWpError( 'http_request_failed' ) ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE );
	}

	/** @param list<mixed> $responses */
	#[DataProvider( 'failed_private_provider_calls' )]
	public function test_failed_private_provider_call_keeps_the_token_out_of_every_sink( array $responses, string $code ): void {
		$this->enable_activity();
		\RAN\BoosterGitHubProvider\V1\repository_resolver_http_queue( $responses );
		$provider = $this->guarded_github_provider( array( 'private-profile' => self::TOKEN_SENTINEL ) );
		$notifier = new ParityFailureNotifier( $this->database );
		$outcome  = null;
		$lines    = $this->captured_logs(
			function () use ( $provider, $notifier, &$outcome ): void {
				$outcome = $this->coordinator( $provider, $notifier )->execute_claimed( $this->running_install( 'example', is_private: true, credential_id: 'private-profile' ) );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( $code, $outcome->get_code() );
		self::assertSame( 'Bearer ' . self::TOKEN_SENTINEL, \RAN\BoosterGitHubProvider\V1\repository_resolver_http_requests()[0]['arguments']['headers']['Authorization'] );
		$sinks = $lines . print_r( array( $outcome, $this->database->rows, $this->database->activity_rows, $this->database->option_rows, $notifier->attempts ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Collects every durable sink into one string for the leak assertion.
		self::assertStringNotContainsString( self::TOKEN_SENTINEL, $sinks );
	}

	/** @return iterable<string, array{bool, int}> */
	public static function throwing_provider_stages(): iterable {
		yield 'archive request, status 401' => array( false, 401 );
		yield 'archive request, no status' => array( false, 0 );
		yield 'head verification, status 502' => array( true, 502 );
	}

	#[DataProvider( 'throwing_provider_stages' )]
	public function test_a_provider_exception_message_never_reaches_a_sink( bool $at_verification, int $status ): void {
		$this->enable_activity();
		$message  = 'provider said ' . self::TOKEN_SENTINEL . ' and https://signed.example.test/a.zip?token=' . self::TOKEN_SENTINEL;
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		if ( $at_verification ) {
			$archive->on_verify = static function () use ( $message, $status ): never {
				throw new RuntimeException( $message, $status );
			};
			$this->download_fixture( 'example' );
		} else {
			$provider->prepare_failure = new RuntimeException( $message, $status );
		}
		$notifier = new ParityFailureNotifier( $this->database );
		$outcome  = null;
		$lines    = $this->captured_logs(
			function () use ( $provider, $notifier, &$outcome ): void {
				$outcome = $this->coordinator( $provider, $notifier )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentState::FAILED, $outcome->get_state() );
		$sinks = $lines . print_r( array( $outcome, $this->database->rows, $this->database->activity_rows, $this->database->option_rows, $notifier->attempts ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Collects every durable sink into one string for the leak assertion.
		self::assertStringNotContainsString( self::TOKEN_SENTINEL, $sinks );
	}

	/** @param callable(): void $operation */
	private function captured_logs( callable $operation ): string {
		$directory = sys_get_temp_dir() . '/ran-booster-left-running-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		mkdir( $directory, 0700 );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json', static fn(): int => strtotime( '2026-07-23T12:00:00Z' ) );
		$capture->start();
		BoosterLogger::configure_capture( $capture );
		try {
			$operation();
			return implode( "\n", array_column( $capture->snapshot()['entries'], 'line' ) );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( array_filter( (array) glob( $directory . '/*' ), 'is_string' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
			rmdir( $directory );
		}
	}

	private function adoption_conflict_outcome( bool $exact ): string {
		$slug     = 'adopt-example';
		$archive  = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$provider = new ParityRepositoryProvider( $archive );
		$executor = new ParityCoreExecutor();
		$attempt  = $this->running_install( $slug, DeploymentPolicy::MANUAL );
		$adapter  = $this->adapter( $attempt, $provider, executor: $executor );
		$this->download_fixture( $slug );
		$this->plugins->installed       = $this->plugin(
			identifier: $slug . '/' . $slug . '.php',
			version: '2.0.0',
			repository: 'owner/install-plugin',
			repository_id: 'R_install_plugin',
			policy: DeploymentPolicy::MANUAL
		);
		$this->plugins->by_identifier   = $this->plugin(
			identifier: $slug . '/' . $slug . '.php',
			version: '2.0.0',
			repository: $exact ? 'owner/install-plugin' : 'owner/other',
			repository_id: $exact ? 'R_install_plugin' : 'R_other',
			policy: DeploymentPolicy::MANUAL
		);
		$this->plugins->adoption_result = PackageMutationResult::conflict(
			PackageStorageOperation::INSERT,
			'ran_booster_storage_adoption_conflict',
			'Existing package management data was found.'
		);

		return $this->deploy( $adapter );
	}

	private function deploy( AdmittedBranchHostAdapter $adapter ): string {
		$declaration = $adapter->declaration();
		$updater     = BranchUpdater::for_admitted_attempt( $declaration, $adapter, $adapter, $adapter, $adapter, $adapter );
		$deployment  = $updater->plugin(
			$declaration->repository,
			$declaration->repository_id,
			$declaration->branch,
			null,
			$declaration->slug,
			$declaration->subdirectory
		);

		return $deployment->deploy();
	}

	private function enable_activity( ?DateTimeImmutable $now = null ): void {
		$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
		$clock_time                              = $now ?? new DateTimeImmutable( '2026-09-14 00:00:00 UTC' );
		$this->attempts                          = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => $clock_time,
			fn ( int $length ): string => str_repeat( chr( $this->random_byte++ ), $length ),
			$this->createStub( Database::class ),
			activity: new \RAN\Activity\ActivityStore( $this->database, 'wp_ran_booster_activity' )
		);
	}

	#[DataProvider( 'provider_source_cases' )]
	public function test_provider_archive_failure_records_original_code_in_atomic_activity( string $source, ?string $expected ): void {
		$this->enable_activity();
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'http_4xx_other', source_code: $source ) );
		$attempt                   = $this->running_update();
		$outcome                   = $this->coordinator( $provider )->execute_claimed( $attempt );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $outcome->get_code() );
		self::assertSame( $expected, $this->activity_facts()['source_code'] ?? null );
		self::assertStringNotContainsString( $source, (string) $this->database->rows[0]['request_json'] );
	}

	/** @return iterable<string,array{string,?string}> */
	public static function provider_source_cases(): iterable {
		yield 'valid' => array( 'abuse_detected', 'abuse_detected' );
		yield 'secret' => array( 'secret_orchid', null );
		yield 'control' => array( "api.error\n", null );
		yield 'encoded' => array( 'api%2eerror', null );
		yield 'oversized' => array( str_repeat( 'a', 64 ) . '_secret', null );
	}

	public function test_a_later_success_cannot_inherit_a_failed_provider_observation(): void {
		$this->enable_activity();
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) );
		$adapter                   = $this->adapter( $this->running_update(), $provider );
		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'The provider must fail before the later terminal result.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $failure->outcome_code );
		}
		$adapter->finish( DeploymentOutcome::CODE_DEPLOYED );
		self::assertArrayNotHasKey( 'source_code', $this->activity_facts() );
		self::assertSame( 'deployed', $this->database->rows[0]['outcome_code'] );
	}

	public function test_armed_authority_read_failure_cannot_replace_the_provider_outcome(): void {
		$this->enable_activity();
		$provider                  = new ParityRepositoryProvider( null );
		$provider->on_prepare      = function (): void {
			$this->database->abort_authority_read = $this->database->authority_reads + 1;
		};
		$provider->prepare_failure = new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) );
		$outcome                   = $this->coordinator( $provider )->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $outcome->get_code() );
		self::assertArrayNotHasKey( 'deployment_settled_by', $this->activity_facts() );
		self::assertSame( 'abuse_detected', $this->activity_facts()['source_code'] ?? null );
		self::assertNotNull( $this->database->abort_authority_read );
		self::assertSame( 0, $this->database->automatic_rollbacks );
	}

	#[DataProvider( 'cleanup_failure_cases' )]
	public function test_head_failure_records_original_code_and_cleanup_supersession_drops_it( bool $cleanup_fails ): void {
			$this->enable_activity();
			$archive            = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$archive->on_verify = static function (): void {
				throw new \RAN\RepositoryProvider\ProviderRequestFailed( new \RAN\RepositoryProvider\ProviderFailure( 'http_4xx_other', source_code: 'abuse_detected' ) );
			};
		if ( $cleanup_fails ) {
			$archive->on_cleanup = static function (): void {
				throw new RuntimeException( 'cleanup failed' );
			};
		}
			$this->download_fixture( 'example' );
			$attempt = $this->running_update();
			$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $attempt );
			self::assertSame( $cleanup_fails ? DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED : DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, $outcome->get_code() );
			$rows = $this->database->activity_rows;
			$row  = end( $rows );
			self::assertIsArray( $row );
			$facts = json_decode( (string) $row['facts'], true );
			self::assertSame( $cleanup_fails ? null : 'abuse_detected', $facts['source_code'] ?? null );
	}

	/** @return iterable<string,array{bool}> */
	public static function cleanup_failure_cases(): iterable {
		yield 'normal cleanup' => array( false );
		yield 'cleanup failure' => array( true );
	}

	public function test_archive_download_rate_limit_attaches_retry_at_in_logs_and_activity_without_leaking_headers(): void {
		$this->enable_activity();
		$fixed_now = new DateTimeImmutable( '2026-09-14 00:00:00 UTC' );

		$cases = array(
			'429 Retry-After seconds'   => array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => array(
						'retry-after'   => '120',
						'authorization' => 'Bearer secret-token-canary',
					),
				),
				$fixed_now->getTimestamp() + 120,
				'"retry_after":120',
			),
			'403 x-ratelimit-reset'     => array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array(
						'x-ratelimit-remaining' => '0',
						'x-ratelimit-reset'     => (string) ( $fixed_now->getTimestamp() + 900 ),
					),
				),
				$fixed_now->getTimestamp() + 900,
				'"http_status":403',
			),
			'403 HTTP-date Retry-After' => array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => array(
						'retry-after' => gmdate( 'D, d M Y H:i:s', $fixed_now->getTimestamp() + 300 ) . ' GMT',
					),
				),
				$fixed_now->getTimestamp() + 300,
				'"http_status":403',
			),
			'429 without delay headers' => array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => array(),
				),
				null,
				'"http_status":429',
			),
		);

		foreach ( $cases as $label => [ $response, $expected_retry_at, $expected_log_fragment ] ) {
			$this->database->rows                           = array();
			$this->database->activity_rows                  = array();
			$archive                                        = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$GLOBALS['ran_booster_admitted_http_responses'] = array( $response );
			$this->download_fixture( 'example' );
			$attempt = $this->running_update();
			$outcome = null;
			$lines   = $this->captured_logs(
				function () use ( $archive, $attempt, &$outcome ): void {
					$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $attempt );
				}
			);
			self::assertInstanceOf( DeploymentOutcome::class, $outcome, $label );
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code(), $label );
			$facts = $this->activity_facts();
			self::assertSame( $expected_retry_at, $facts['retry_at'] ?? null, $label );
			self::assertStringContainsString( '"reason":"rate_limited"', $lines, $label );
			self::assertStringContainsString( $expected_log_fragment, $lines, $label );
			self::assertStringNotContainsString( 'secret-token-canary', $lines, $label );
			self::assertStringNotContainsString( 'secret-token-canary', (string) $this->database->activity_rows[0]['facts'], $label );
		}
	}

	public function test_finish_with_reason_preserves_provider_failure_and_stores_closed_cause_without_detail(): void {
		$this->enable_activity();
		$fixed_now = new DateTimeImmutable( '2026-09-14 00:00:00 UTC' );

		// 1. Carried ProviderFailure (source_code + retry_at) survives finish_with_reason when outcome matches.
		$provider                  = new ParityRepositoryProvider( null );
		$provider->prepare_failure = new \RAN\RepositoryProvider\ProviderRequestFailed(
			new \RAN\RepositoryProvider\ProviderFailure( 'rate_limited', http_status: 429, retry_after: 600, source_code: 'api.secondary_limit' )
		);
		$adapter                   = $this->adapter( $this->running_update(), $provider );
		try {
			$adapter->prepare( $adapter->declaration(), $this->update_baseline() );
			self::fail( 'Expected staged rate limit failure.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $failure->outcome_code );
		}
		$adapter->finish_with_reason(
			DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
				\RAN\WPBranchUpdater\V1\Runtime\FailureReason::CLEANUP_ALSO_FAILED,
				'detail_canary_value',
				null,
				true
			)
		);
		$facts = $this->activity_facts();
		self::assertSame( 'api.secondary_limit', $facts['source_code'] ?? null );
		self::assertSame( $fixed_now->getTimestamp() + 600, $facts['retry_at'] ?? null );
		self::assertSame( 'cleanup_also_failed', $facts['branch_reason'] ?? null );
		self::assertArrayNotHasKey( 'replaced_outcome', $facts );
		self::assertStringNotContainsString( 'detail_canary_value', (string) $this->database->activity_rows[0]['facts'] );

		// 2. Cleanup-replaced outcome stores closed replaced_outcome + branch_reason and never detail.
		$this->database->rows          = array();
		$this->database->activity_rows = array();
		$adapter                       = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$adapter->finish_with_reason(
			DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED,
			new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
				\RAN\WPBranchUpdater\V1\Runtime\FailureReason::CORE_WORDPRESS_FAILED,
				'secret_detail_canary',
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				true
			)
		);
		$facts = $this->activity_facts();
		self::assertSame( 'core_wordpress_failed', $facts['branch_reason'] ?? null );
		self::assertSame( DeploymentOutcome::CODE_UPGRADER_FAILED, $facts['replaced_outcome'] ?? null );
		self::assertStringNotContainsString( 'secret_detail_canary', (string) $this->database->activity_rows[0]['facts'] );

		// 3. Needs-attention outcome stores closed branch_reason via progress_by_correlation.
		$this->database->rows          = array();
		$this->database->activity_rows = array();
		$adapter                       = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$adapter->finish_with_reason(
			DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN,
			new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
				\RAN\WPBranchUpdater\V1\Runtime\FailureReason::ADOPT_FAILED,
				'needs_attention_detail_canary'
			)
		);
		$facts = $this->activity_facts();
		self::assertSame( 'adopt_failed', $facts['branch_reason'] ?? null );
		self::assertStringNotContainsString( 'needs_attention_detail_canary', (string) $this->database->activity_rows[0]['facts'] );

		// 4. Succeeded outcome never stores cause facts.
		$this->database->rows          = array();
		$this->database->activity_rows = array();
		$adapter                       = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$adapter->finish_with_reason(
			DeploymentOutcome::CODE_DEPLOYED,
			new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
				\RAN\WPBranchUpdater\V1\Runtime\FailureReason::ADOPT_FAILED,
				'success_detail_canary',
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				true
			)
		);
		$facts = $this->activity_facts();
		self::assertArrayNotHasKey( 'branch_reason', $facts );
		self::assertArrayNotHasKey( 'replaced_outcome', $facts );
		self::assertArrayNotHasKey( 'retry_at', $facts );
	}

	public function test_resolve_needs_attention_preserves_branch_cause_in_activity_and_support_report(): void {
		$this->enable_activity();

		// 1. Needs-attention attempt with a closed updater reason survives operator resolution ("Allow retry").
		$running = $this->running_update();
		$adapter = $this->adapter( $running, new ParityRepositoryProvider( null ) );
		$adapter->finish_with_reason(
			DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN,
			new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
				\RAN\WPBranchUpdater\V1\Runtime\FailureReason::ADOPT_FAILED,
				'resolve_detail_canary'
			)
		);
		$finished = $adapter->terminal_attempt();
		$resolved = $this->attempts->resolve_needs_attention( $finished->get_id(), $finished->get_correlation_id(), 7 );
		self::assertFalse( $resolved->requires_operator_resolution() );

		$facts = $this->activity_facts();
		self::assertSame( 'adopt_failed', $facts['branch_reason'] ?? null );
		self::assertSame( '7', (string) ( $facts['deployment_resolved_by'] ?? '' ) );
		self::assertNotEmpty( $facts['deployment_resolved_at'] ?? null );
		self::assertStringNotContainsString( 'resolve_detail_canary', (string) $this->database->activity_rows[0]['facts'] );

		$cause = \RAN\Activity\ActivityStore::branch_cause( $this->database->activity_rows[0] );
		self::assertSame(
			array(
				'kind' => 'code',
				'code' => 'adopt_failed',
			),
			$cause
		);

		$report = $this->support_report_snapshot();
		self::assertSame( 'adopt_failed', $report['sections']['activity']['data']['records'][0]['cause'] ?? null );

		// 2. Needs-attention attempt with a cleanup-replaced outcome also preserves both facts on resolve.
		$this->database->rows          = array();
		$this->database->activity_rows = array();
		$running                       = $this->running_update();
		$adapter                       = $this->adapter( $running, new ParityRepositoryProvider( null ) );
		$adapter->finish_with_reason(
			DeploymentOutcome::CODE_PERSISTENCE_UNCERTAIN,
			new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
				\RAN\WPBranchUpdater\V1\Runtime\FailureReason::CLEANUP_ALSO_FAILED,
				null,
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				true
			)
		);
		$finished = $adapter->terminal_attempt();
		$this->attempts->resolve_needs_attention( $finished->get_id(), $finished->get_correlation_id(), 7 );
		$facts = $this->activity_facts();
		self::assertSame( 'cleanup_also_failed', $facts['branch_reason'] ?? null );
		self::assertSame( DeploymentOutcome::CODE_UPGRADER_FAILED, $facts['replaced_outcome'] ?? null );

		$report = $this->support_report_snapshot();
		self::assertSame( DeploymentOutcome::CODE_UPGRADER_FAILED, $report['sections']['activity']['data']['records'][0]['cause'] ?? null );
	}

	public function test_archive_download_rate_limit_parses_requests_headers_leading_zeros_duplicates_and_elapsed_reset(): void {
		$this->enable_activity();
		$fixed_now      = new DateTimeImmutable( '2026-09-14 00:00:00 UTC' );
		$future_reset   = $fixed_now->getTimestamp() + 900;
		$elapsed_reset  = $fixed_now->getTimestamp() - 600;
		$future_date_ts = $fixed_now->getTimestamp() + 420;
		$future_date    = gmdate( 'D, d M Y H:i:s', $future_date_ts ) . ' GMT';

		$requests_headers = static function ( array $map ): object {
			return new class( $map ) implements \ArrayAccess {
				/** @var array<string, list<string>> */
				private array $values = array();

				/** @param array<string, list<string>> $map */
				public function __construct( array $map ) {
					foreach ( $map as $key => $list ) {
						$this->values[ strtolower( $key ) ] = $list;
					}
				}

				/** @return list<string>|null */
				// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- Matches WpOrg\Requests\Utility\CaseInsensitiveDictionary::getValues().
				public function getValues( string $key ): ?array {
					return $this->values[ strtolower( $key ) ] ?? null;
				}

				// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayAccess interface method name.
				public function offsetExists( mixed $offset ): bool {
					return is_string( $offset ) && isset( $this->values[ strtolower( $offset ) ] );
				}

				// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayAccess interface method name.
				public function offsetGet( mixed $offset ): mixed {
					if ( ! is_string( $offset ) || ! isset( $this->values[ strtolower( $offset ) ] ) ) {
						return null;
					}
					return implode( ',', $this->values[ strtolower( $offset ) ] );
				}

				// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayAccess interface method name.
				public function offsetSet( mixed $offset, mixed $value ): void {
					unset( $offset, $value );
				}

				// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHP ArrayAccess interface method name.
				public function offsetUnset( mixed $offset ): void {
					unset( $offset );
				}
			};
		};

		$cases = array(
			'leading-zero Retry-After'                   => array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => $requests_headers( array( 'Retry-After' => array( '00120' ) ) ),
				),
				$fixed_now->getTimestamp() + 120,
			),
			'duplicate Retry-After via Requests'         => array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => $requests_headers( array( 'Retry-After' => array( '120', '120' ) ) ),
				),
				$fixed_now->getTimestamp() + 120,
			),
			'comma-joined duplicate Retry-After'         => array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => array( 'retry-after' => '120, 120' ),
				),
				$fixed_now->getTimestamp() + 120,
			),
			'duplicate X-RateLimit-Reset and Remaining'  => array(
				array(
					'response' => array( 'code' => 403 ),
					'headers'  => $requests_headers(
						array(
							'X-RateLimit-Remaining' => array( '0', '0' ),
							'X-RateLimit-Reset'     => array( (string) $future_reset, (string) $future_reset ),
						)
					),
				),
				$future_reset,
			),
			'elapsed reset with future HTTP-date'        => array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => $requests_headers(
						array(
							'X-RateLimit-Reset' => array( (string) $elapsed_reset ),
							'Retry-After'       => array( $future_date, $future_date ),
						)
					),
				),
				$future_date_ts,
			),
			'elapsed reset with comma-joined HTTP-dates' => array(
				array(
					'response' => array( 'code' => 429 ),
					'headers'  => array(
						'x-ratelimit-reset' => (string) $elapsed_reset,
						'retry-after'       => $future_date . ', ' . $future_date,
					),
				),
				$future_date_ts,
			),
		);

		foreach ( $cases as $label => [ $response, $expected_retry_at ] ) {
			$this->database->rows                           = array();
			$this->database->activity_rows                  = array();
			$archive                                        = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$GLOBALS['ran_booster_admitted_http_responses'] = array( $response );
			$this->download_fixture( 'example' );
			$attempt = $this->running_update();
			$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $attempt );
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code(), $label );
			$facts = $this->activity_facts();
			self::assertSame( $expected_retry_at, $facts['retry_at'] ?? null, $label );
		}

		// Also verify real wall-clock window: elapsed X-RateLimit-Reset does not suppress a valid future HTTP-date.
		$wall_now         = time();
		$wall_future_ts   = $wall_now + 600;
		$wall_future_date = gmdate( 'D, d M Y H:i:s', $wall_future_ts ) . ' GMT';
		$this->enable_activity( new DateTimeImmutable( '@' . $wall_now ) );
		$this->database->rows                           = array();
		$this->database->activity_rows                  = array();
		$archive                                        = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$GLOBALS['ran_booster_admitted_http_responses'] = array(
			array(
				'response' => array( 'code' => 429 ),
				'headers'  => $requests_headers(
					array(
						'X-RateLimit-Reset' => array( (string) ( $wall_now - 120 ) ),
						'Retry-After'       => array( $wall_future_date ),
					)
				),
			),
		);
		$this->download_fixture( 'example' );
		$attempt = $this->running_update();
		$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $attempt );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $outcome->get_code() );
		self::assertSame( $wall_future_ts, $this->activity_facts()['retry_at'] ?? null );
	}

	public function test_live_cleanup_failure_after_archive_rate_limit_records_displaced_outcome_and_renders_cause(): void {
		$this->enable_activity();
		$archive                                        = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		$archive->on_cleanup                            = static function (): void {
			throw new RuntimeException( 'cleanup failed: secret-token-canary' );
		};
		$GLOBALS['ran_booster_admitted_http_responses'] = array(
			array(
				'response' => array( 'code' => 429 ),
				'headers'  => array(
					'retry-after'   => '120',
					'authorization' => 'Bearer secret-header-canary',
				),
			),
		);
		$this->download_fixture( 'example' );
		$attempt = $this->running_update();
		$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $attempt );

		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, $outcome->get_code() );
		$facts = $this->activity_facts();
		self::assertSame( 'cleanup_also_failed', $facts['branch_reason'] ?? null );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $facts['replaced_outcome'] ?? null );
		self::assertArrayNotHasKey( 'retry_at', $facts );
		self::assertArrayNotHasKey( 'source_code', $facts );
		self::assertStringNotContainsString( 'secret-token-canary', (string) $this->database->activity_rows[0]['facts'] );
		self::assertStringNotContainsString( 'secret-header-canary', (string) $this->database->activity_rows[0]['facts'] );

		$cause = \RAN\Activity\ActivityStore::branch_cause( $this->database->activity_rows[0] );
		self::assertSame(
			array(
				'kind' => 'outcome',
				'code' => DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED,
			),
			$cause
		);
		self::assertSame(
			\RAN\Admin\DeploymentOutcomeMessage::for_code_html( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED ),
			\RAN\Admin\DeploymentOutcomeMessage::for_code_html( $cause['code'] )
		);
		self::assertStringContainsString( 'rate limit', \RAN\Admin\DeploymentOutcomeMessage::for_code_html( $cause['code'] ) );

		$report = $this->support_report_snapshot();
		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_CLEANUP_FAILED, $report['sections']['activity']['data']['records'][0]['reason'] ?? null );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_RATE_LIMITED, $report['sections']['activity']['data']['records'][0]['cause'] ?? null );
	}

	public function test_finish_with_reason_logs_closed_branch_reason_without_detail_and_omits_it_on_success(): void {
		$this->enable_activity();
		$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$lines   = $this->captured_logs(
			static fn () => $adapter->finish_with_reason(
				DeploymentOutcome::CODE_UPGRADER_FAILED,
				new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
					\RAN\WPBranchUpdater\V1\Runtime\FailureReason::CORE_WORDPRESS_FAILED,
					'secret_detail_canary'
				)
			)
		);
		self::assertStringContainsString( '"branch_reason":"core_wordpress_failed"', $lines );
		self::assertStringNotContainsString( 'secret_detail_canary', $lines );

		$this->database->rows          = array();
		$this->database->activity_rows = array();
		$adapter                       = $this->adapter( $this->running_update(), new ParityRepositoryProvider( null ) );
		$success_lines                 = $this->captured_logs(
			static fn () => $adapter->finish_with_reason(
				DeploymentOutcome::CODE_DEPLOYED,
				new \RAN\WPBranchUpdater\V1\Runtime\AdmittedFailureReason(
					\RAN\WPBranchUpdater\V1\Runtime\FailureReason::ADOPT_FAILED
				)
			)
		);
		self::assertStringNotContainsString( 'branch_reason', $success_lines );
	}

	public function test_archive_download_wp_error_classifies_and_logs_transport_reasons_secret_free(): void {
		$secret_url = 'https://cdn.example.test/signed.zip?token=' . self::URL_SENTINEL;
		$cases      = array(
			'timeout'      => array(
				array(
					'ran_booster_test_wp_error' => true,
					'code'                      => 'http_request_failed',
					'message'                   => 'cURL error 28: Operation timed out on ' . $secret_url,
				),
				'http_timeout',
				'wp_http.http_request_failed',
			),
			'dns'          => array(
				array(
					'ran_booster_test_wp_error' => true,
					'code'                      => 'http_request_failed',
					'message'                   => 'cURL error 6: Could not resolve host ' . $secret_url,
				),
				'dns_failed',
				'wp_http.http_request_failed',
			),
			'tls'          => array(
				array(
					'ran_booster_test_wp_error' => true,
					'code'                      => 'http_request_failed',
					'message'                   => 'cURL error 60: SSL certificate problem for ' . $secret_url,
				),
				'tls_failed',
				'wp_http.http_request_failed',
			),
			'blocked site' => array(
				array(
					'ran_booster_test_wp_error' => true,
					'code'                      => 'http_request_not_executed',
					'message'                   => 'User has blocked requests through HTTP. ' . $secret_url,
				),
				'blocked_by_site',
				'wp_http.http_request_not_executed',
			),
		);

		foreach ( $cases as $label => [ $response, $expected_reason, $expected_source ] ) {
			$this->database->rows = array();
			$archive              = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$adapter              = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
			$this->download_fixture( 'example' );
			$GLOBALS['ran_booster_admitted_http_responses'] = array( $response );
			$lines = $this->captured_logs(
				static function () use ( $adapter, $label ): void {
					try {
						$adapter->prepare( $adapter->declaration(), null );
						self::fail( 'Expected archive download failure for ' . $label );
					} catch ( AdmittedBranchStageFailure $failure ) {
						self::assertSame( DeploymentOutcome::CODE_ARCHIVE_DOWNLOAD_FAILED, $failure->outcome_code, $label );
					}
				}
			);
			self::assertStringContainsString( '"reason":"' . $expected_reason . '"', $lines, $label );
			self::assertStringContainsString( '"source_code":"' . $expected_source . '"', $lines, $label );
			self::assertStringNotContainsString( self::URL_SENTINEL, $lines, $label );
			self::assertStringNotContainsString( 'cdn.example.test', $lines, $label );
		}
	}

	public function test_archive_download_http_3xx_408_409_451_500_map_and_log_accurately(): void {
		$cases = array(
			'redirect 302' => array(
				array(
					array(
						'response' => array( 'code' => 302 ),
						'headers'  => array( 'location' => 'https://cdn.example.test/hop1.zip' ),
					),
					array(
						'response' => array( 'code' => 302 ),
						'headers'  => array( 'location' => 'https://cdn.example.test/hop2.zip?token=' . self::URL_SENTINEL ),
					),
				),
				DeploymentOutcome::CODE_PROVIDER_REDIRECTED,
				'redirect_blocked',
			),
			'timeout 408'  => array( array( 408 ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, 'http_timeout' ),
			'conflict 409' => array( array( 409 ), DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 'http_4xx_other' ),
			'legal 451'    => array( array( 451 ), DeploymentOutcome::CODE_PROVIDER_REQUEST_INVALID, 'http_4xx_other' ),
			'server 500'   => array( array( 500 ), DeploymentOutcome::CODE_PROVIDER_UNAVAILABLE, 'http_5xx' ),
		);

		foreach ( $cases as $label => [ $responses, $expected_outcome, $expected_reason ] ) {
			$this->database->rows = array();
			$archive              = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$adapter              = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
			$this->download_fixture( 'example' );
			$GLOBALS['ran_booster_admitted_http_responses'] = $responses;
			$lines = $this->captured_logs(
				static function () use ( $adapter, $expected_outcome, $label ): void {
					try {
						$adapter->prepare( $adapter->declaration(), null );
						self::fail( 'Expected archive HTTP failure for ' . $label );
					} catch ( AdmittedBranchStageFailure $failure ) {
						self::assertSame( $expected_outcome, $failure->outcome_code, $label );
					}
				}
			);
			self::assertStringContainsString( '"reason":"' . $expected_reason . '"', $lines, $label );
			self::assertStringNotContainsString( self::URL_SENTINEL, $lines, $label );
		}
	}

	public function test_live_prepared_archive_temp_directory_failure_maps_to_archive_temporary_file_failed(): void {
		$archive_root = (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/ran-booster-branch-updater';
		if ( is_dir( $archive_root ) ) {
			$this->remove_tree( $archive_root );
		}
		// Place a regular file where PreparedArchive expects its private staging directory.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only staging collision fixture.
		file_put_contents( $archive_root, 'occupied' );
		try {
			$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
			$adapter = $this->adapter( $this->running_update(), new ParityRepositoryProvider( $archive ) );
			$this->download_fixture( 'example' );
			try {
				$adapter->prepare( $adapter->declaration(), null );
				self::fail( 'Unsafe archive staging directory must fail.' );
			} catch ( AdmittedBranchStageFailure $failure ) {
				self::assertSame( DeploymentOutcome::CODE_ARCHIVE_TEMPORARY_FILE_FAILED, $failure->outcome_code );
			}
			self::assertSame( 1, $archive->cleanup_calls );
		} finally {
			if ( is_file( $archive_root ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Test-only staging collision cleanup.
				unlink( $archive_root );
			}
		}
	}

	public function test_validator_reasoned_failure_propagates_branch_reason_into_activity_and_logs(): void {
		$this->enable_activity();
		$archive = new ParityProviderArchive( str_repeat( 'a', 40 ) );
		// Supply non-ZIP bytes so ArchiveValidator throws ReasonedFailure(ZIP_INVALID, CODE_ZIP_INVALID).
		$corrupt = (string) $GLOBALS['ran_booster_admitted_temp_root'] . '/corrupt-download.zip';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test-only corrupt ZIP fixture.
		file_put_contents( $corrupt, 'not-a-zip-archive' );
		$GLOBALS['ran_booster_admitted_download_fixture'] = $corrupt;
		$GLOBALS['ran_booster_admitted_http_responses']   = array( 200 );

		$outcome = null;
		$lines   = $this->captured_logs(
			function () use ( $archive, &$outcome ): void {
				$outcome = $this->coordinator( new ParityRepositoryProvider( $archive ) )->execute_claimed( $this->running_update() );
			}
		);

		self::assertInstanceOf( DeploymentOutcome::class, $outcome );
		self::assertSame( DeploymentOutcome::CODE_ARCHIVE_ZIP_INVALID, $outcome->get_code() );
		self::assertSame( 'zip_invalid', $this->activity_facts()['branch_reason'] ?? null );
		self::assertStringContainsString( '"branch_reason":"zip_invalid"', $lines );
	}

	/** @return array<string, mixed> */
	private function support_report_snapshot(): array {
		$report  = new \RAN\Troubleshooting\SupportReport(
			new \RAN\Troubleshooting\InstallationFacts( new ProviderRegistry( array() ) ),
			activity: new \RAN\Activity\ActivityStore( $this->database, 'wp_ran_booster_activity' ),
			plugins: $this->plugins,
			themes: $this->themes
		);
		$decoded = json_decode( $report->generate( array() )['text'], true );
		self::assertIsArray( $decoded );

		return $decoded;
	}

	/** @return array<string,mixed> */
	private function activity_facts(): array {
		$facts = json_decode( (string) $this->database->activity_rows[0]['facts'], true );
		self::assertIsArray( $facts );
		return $facts;
	}

	private function coordinator( RepositoryProvider $provider, ?DeploymentFailureNotifier $notifier = null, ?WordPressCorePackageExecutor $executor = null ): DeploymentCoordinator {
		return new DeploymentCoordinator(
			$this->attempts,
			$this->plugins,
			$this->themes,
			new ProviderRegistry( array( $provider ) ),
			new WordPressWorkerWakeup( $this->attempts ),
			sys_get_temp_dir() . '/ran-booster-admitted-parity-maintenance',
			new WordPressUpdaterLock(),
			$notifier,
			$this->source_guard,
			$executor ?? new ParityCoreExecutor()
		);
	}

	private function adapter(
		DeploymentAttempt $attempt,
		RepositoryProvider $provider,
		?WordPressUpdaterLock $lock = null,
		?WordPressCorePackageExecutor $executor = null
	): AdmittedBranchHostAdapter {
		return new AdmittedBranchHostAdapter(
			$attempt,
			$this->attempts,
			$this->plugins,
			$this->themes,
			new ProviderRegistry( array( $provider ) ),
			$this->source_guard,
			$lock ?? new WordPressUpdaterLock(),
			$executor ?? new ParityCoreExecutor(),
			sys_get_temp_dir() . '/ran-booster-admitted-parity-maintenance'
		);
	}

	/** @param array<string, string> $tokens */
	private function guarded_github_provider( array $tokens = array() ): RepositoryProvider {
		$provider = GitHubProvider::create(
			new RepositoryResolverSecretsStub( $tokens ),
			new EmptyAuthenticatedWebhookDeliveryEvidenceReader(),
			operation_guard: static fn (): bool => true
		);
		self::assertInstanceOf( GitHubProvider::class, $provider );
		return $provider;
	}

	/** @return array{response:array{code:int},body:string} */
	private function github_repository_response( bool $is_private = false, string $full_name = 'owner/example', string $repository_id = 'R_example' ): array {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"id":"' . $repository_id . '","full_name":"' . $full_name . '","private":' . ( $is_private ? 'true' : 'false' ) . ',"default_branch":"main"}',
		);
	}

	/** @return array{response:array{code:int},body:string} */
	private function github_sha_response( string $commit ): array {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => $commit,
		);
	}

	/** @return array{response:array{code:int},body:string} */
	private function github_branch_response( string $commit ): array {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => '{"name":"main","commit":{"sha":"' . $commit . '"}}',
		);
	}

	private function running_theme_update(): DeploymentAttempt {
		$this->running_update();
		$theme = new \RAN\Theme();
		( new \ReflectionProperty( \RAN\Theme::class, 'stylesheet' ) )->setValue( $theme, 'example' );
		( new \ReflectionProperty( \RAN\Theme::class, 'version' ) )->setValue( $theme, '1.0.0' );
		$theme->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$theme->set_adoption_token( 'gh:R_example:11111111-1111-4111-8111-111111111111' );
		$theme->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		$theme->set_source( PackageSource::BRANCH, 1 );
		$this->themes->managed                      = $theme;
		$this->database->management['example']      = (string) $theme->get_adoption_token();
		$this->database->management_rows['example'] = $this->database->management_rows['example/example.php'];
		$request                                    = new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::AUTOMATIC, 7, self::MAXIMUM_ARTIFACT_BYTES, 'example', $theme->get_adoption_token() );
		return $this->attempts->admit_and_claim_manual( 'update', 'theme', 'gh', 'R_example', $request, 'main', 'branch', 1 );
	}

	private function running_update( ?string $selected_commit = null ): DeploymentAttempt {
		$identifier                                     = (string) $this->plugins->managed['fixture']->get_identifier();
		$this->database->management[ $identifier ]      = 'gh:R_example:11111111-1111-4111-8111-111111111111';
		$this->database->management_rows[ $identifier ] = array(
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
		$request                                        = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::AUTOMATIC,
			7,
			self::MAXIMUM_ARTIFACT_BYTES,
			$identifier,
			'gh:R_example:11111111-1111-4111-8111-111111111111',
			selected_commit: $selected_commit
		);

		return $this->attempts->admit_and_claim_manual(
			'update',
			'plugin',
			'gh',
			'R_example',
			$request,
			$selected_commit ?? 'main',
			PackageSource::BRANCH->value,
			1
		);
	}

	public function test_webhook_deployment_with_unchanged_head_and_intact_package_skips_download_and_disk_writes(): void {
		$commit      = str_repeat( 'a', 40 );
		$plugin_dir  = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$plugin_file = $plugin_dir . '/example.php';
		$this->ensure_directory( $plugin_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O seeds the installed plugin file fixture.
		self::assertNotFalse( file_put_contents( $plugin_file, "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\n*/\n" ) );

		// Seed a prior succeeded deployment at $commit.
		$prior = $this->running_webhook_update( $commit, 'delivery-prior-noop' );
		$this->attempts->record_resolved_ref( $prior->get_id(), $commit );
		$this->attempts->finish( $prior->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		$archive  = new ParityProviderArchive( $commit );
		$provider = new ParityRepositoryProvider( $archive );
		$executor = new ParityCoreExecutor();
		$attempt  = $this->running_webhook_update( $commit, 'delivery-unchanged-head' );
		Recorder::reset();

		$outcome = $this->coordinator( $provider, executor: $executor )->execute_claimed( $attempt );

		self::assertSame( DeploymentOutcome::CODE_NO_CHANGE, $outcome->get_code() );
		self::assertSame( DeploymentState::SUCCEEDED, $outcome->get_state() );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertSame( 1, $archive->cleanup_calls );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] ?? array(), 'Unchanged HEAD must skip archive download.' );
		self::assertSame( 0, $executor->calls, 'Unchanged HEAD must not rewrite files on disk.' );
		self::assertSame( array(), Recorder::fired(), 'No-op skip must not fire ran_booster_package_installed.' );
		$stored = $this->attempts->find_exact( $attempt->get_id() );
		self::assertNotNull( $stored );
		self::assertSame( $commit, $stored->safe_data()['resolved_ref'] );
		self::assertNull( $stored->safe_data()['mutation_started_at'] );

		// When pull-from-authority reports that remote HEAD moved, settle as stale_event with zero downloads.
		$stale_provider                  = new ParityRepositoryProvider( null );
		$stale_provider->prepare_failure = new \RAN\RepositoryProvider\StaleDeployment( 'Branch head moved.', 409 );
		$stale_attempt                   = $this->running_webhook_update( $commit, 'delivery-stale-head' );
		$stale_outcome                   = $this->coordinator( $stale_provider, executor: $executor )->execute_claimed( $stale_attempt );
		self::assertSame( DeploymentOutcome::CODE_STALE_EVENT, $stale_outcome->get_code() );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] ?? array() );
		self::assertSame( 0, $executor->calls );
	}

	public function test_webhook_deployment_reinstalls_when_package_missing_or_broken_on_disk_or_commit_is_new(): void {
		$commit_a    = str_repeat( 'a', 40 );
		$commit_b    = str_repeat( 'b', 40 );
		$plugin_dir  = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$plugin_file = $plugin_dir . '/example.php';
		$this->download_fixture( 'example' );

		$prior = $this->running_webhook_update( $commit_a, 'delivery-prior-base' );
		$this->attempts->record_resolved_ref( $prior->get_id(), $commit_a );
		$this->attempts->finish( $prior->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		// 1. Missing main plugin file on disk: unchanged SHA MUST download and reinstall.
		$this->remove_tree( $plugin_dir );
		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$missing_provider          = new ParityRepositoryProvider( new ParityProviderArchive( $commit_a ) );
		$missing_outcome           = $this->coordinator( $missing_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( $commit_a, 'delivery-missing-disk' ) );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $missing_outcome->get_code() );
		self::assertSame( 1, $missing_provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $executor->calls );

		// 2. Empty/corrupted main file on disk: unchanged SHA MUST download and reinstall.
		$this->ensure_directory( $plugin_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O simulates a zero-byte broken plugin file.
		self::assertNotFalse( file_put_contents( $plugin_file, '' ) );
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$broken_provider                            = new ParityRepositoryProvider( new ParityProviderArchive( $commit_a ) );
		$broken_outcome                             = $this->coordinator( $broken_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( $commit_a, 'delivery-broken-disk' ) );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $broken_outcome->get_code() );
		self::assertSame( 1, $broken_provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 2, $executor->calls );

		// 3. Intact package on disk + NEW commit SHA: proceeds normally with exactly one prepare_archive call.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O restores intact plugin file.
		self::assertNotFalse( file_put_contents( $plugin_file, "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" ) );
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$new_provider                               = new ParityRepositoryProvider( new ParityProviderArchive( $commit_b ) );
		$new_outcome                                = $this->coordinator( $new_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( $commit_b, 'delivery-new-sha' ) );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $new_outcome->get_code() );
		self::assertSame( 1, $new_provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 3, $executor->calls );
	}

	public function test_manual_reinstall_with_unchanged_commit_bypasses_noop_head_skip(): void {
		$commit      = str_repeat( 'a', 40 );
		$plugin_dir  = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$plugin_file = $plugin_dir . '/example.php';
		$this->ensure_directory( $plugin_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O seeds intact plugin file.
		self::assertNotFalse( file_put_contents( $plugin_file, "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\n*/\n" ) );
		$this->download_fixture( 'example' );

		$prior = $this->running_webhook_update( $commit, 'delivery-prior-manual-bypass' );
		$this->attempts->record_resolved_ref( $prior->get_id(), $commit );
		$this->attempts->finish( $prior->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};
		$provider                  = new ParityRepositoryProvider( new ParityProviderArchive( $commit ) );

		// 1. Synchronous manual Reinstall (execute_manual) bypasses no-op SHA skip.
		$sync_command = \RAN\PackageOperation::from_input(
			'update-plugin',
			array(
				'file'                            => 'example/example.php',
				'repository'                      => 'owner/example',
				'expected_provider'               => 'gh',
				'expected_repository'             => 'owner/example',
				'expected_provider_repository_id' => 'R_example',
				'expected_branch'                 => 'main',
				'expected_credential_id'          => '',
				'expected_subdirectory'           => '',
				'expected_private'                => '0',
				'expected_package_slug'           => 'example',
				'expected_deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				'expected_source'                 => PackageSource::BRANCH->value,
				'expected_adoption_token'         => 'gh:R_example:11111111-1111-4111-8111-111111111111',
				'expected_source_revision'        => '1',
			)
		);
		$sync_manual  = $this->coordinator( $provider, executor: $executor )->execute_manual( $sync_command );
		self::assertSame( 'succeeded', $sync_manual['status'] );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $sync_manual['outcome_code'] );
		self::assertSame( 1, $provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $executor->calls );

		// 2. Queued manual Reinstall executed by worker also bypasses no-op SHA skip.
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$queued_manual                              = $this->coordinator( $provider, executor: $executor )->execute_claimed( $this->running_update() );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $queued_manual->get_code() );
		self::assertSame( 2, $provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 2, $executor->calls );
	}

	public function test_webhook_noop_head_skip_reinstalls_after_later_mutation_or_package_config_drift(): void {
		$commit_a    = str_repeat( 'a', 40 );
		$commit_b    = str_repeat( 'b', 40 );
		$plugin_dir  = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$plugin_file = $plugin_dir . '/example.php';
		$this->ensure_directory( $plugin_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O seeds intact plugin file.
		self::assertNotFalse( file_put_contents( $plugin_file, "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\n*/\n" ) );
		$this->download_fixture( 'example' );

		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};

		// (a) Commit B mutated disk and ended in needs_attention + resolved: force-pushing back to Commit A MUST reinstall.
		$prior_a = $this->running_webhook_update( $commit_a, 'delivery-s2-a1' );
		$this->attempts->record_resolved_ref( $prior_a->get_id(), $commit_a );
		$this->attempts->mark_mutation_started( $prior_a->get_id() );
		$this->attempts->finish( $prior_a->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		$mutated_b = $this->running_webhook_update( $commit_b, 'delivery-s2-b-mutated' );
		$this->attempts->record_resolved_ref( $mutated_b->get_id(), $commit_b );
		$this->attempts->mark_mutation_started( $mutated_b->get_id() );
		$halted_b = $this->attempts->finish( $mutated_b->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_INTERRUPTED ) );
		$this->attempts->resolve_needs_attention( $halted_b->get_id(), $halted_b->get_correlation_id(), 7 );

		$revert_provider = new ParityRepositoryProvider( new ParityProviderArchive( $commit_a ) );
		$revert_outcome  = $this->coordinator( $revert_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( $commit_a, 'delivery-s2-a-revert' ) );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $revert_outcome->get_code() );
		self::assertSame( 1, $revert_provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $executor->calls );

		// (b) package_source_revision changed (e.g. Releases round-trip / Return-to-Branch): same Commit A MUST reinstall.
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$this->plugins->managed['fixture']->set_source( PackageSource::BRANCH, 3 );
		$rev_provider = new ParityRepositoryProvider( new ParityProviderArchive( $commit_a ) );
		$rev_outcome  = $this->coordinator( $rev_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( $commit_a, 'delivery-s2-source-rev', source_revision: 3 ) );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $rev_outcome->get_code() );
		self::assertSame( 1, $rev_provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 2, $executor->calls );

		// (c) Configured branch changed (main -> release-1): same Commit A MUST reinstall.
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$this->plugins->managed['fixture']->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'release-1' ) );
		$branch_provider = new ParityRepositoryProvider( new ParityProviderArchive( $commit_a ) );
		$branch_outcome  = $this->coordinator( $branch_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( $commit_a, 'delivery-s2-branch', branch: 'release-1', source_revision: 3 ) );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $branch_outcome->get_code() );
		self::assertSame( 1, $branch_provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 3, $executor->calls );

		// (d) Configured subdirectory changed (null -> packages/example): same Commit A MUST reinstall.
		$GLOBALS['ran_booster_admitted_http_calls'] = array();
		$sub_zip                                    = tempnam( sys_get_temp_dir(), 'ran-booster-parity-sub-' );
		self::assertIsString( $sub_zip );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O prepares isolated subdirectory ZIP fixture.
		unlink( $sub_zip );
		$zip = new ZipArchive();
		self::assertTrue( true === $zip->open( $sub_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) );
		$zip->addFromString( 'repo-root/packages/example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$this->fixtures[]                                 = $sub_zip;
		$GLOBALS['ran_booster_admitted_download_fixture'] = $sub_zip;
		$this->plugins->managed['fixture']->set_subdirectory( 'packages/example' );
		$sub_provider = new ParityRepositoryProvider( new ParityProviderArchive( $commit_a ) );
		$sub_outcome  = $this->coordinator( $sub_provider, executor: $executor )->execute_claimed( $this->running_webhook_update( $commit_a, 'delivery-s2-subdir', branch: 'release-1', subdirectory: 'packages/example', source_revision: 3 ) );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $sub_outcome->get_code() );
		self::assertSame( 1, $sub_provider->prepare_calls );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 4, $executor->calls );
	}

	public function test_webhook_settings_policy_save_keeps_noop_head_skip_while_releases_round_trip_reinstalls(): void {
		$commit      = str_repeat( 'a', 40 );
		$token       = 'gh:R_example:11111111-1111-4111-8111-111111111111';
		$plugin_dir  = rtrim( WP_PLUGIN_DIR, '/\\' ) . '/example';
		$plugin_file = $plugin_dir . '/example.php';
		$this->ensure_directory( $plugin_dir );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O seeds intact plugin fixture.
		self::assertNotFalse( file_put_contents( $plugin_file, "<?php\n/*\nPlugin Name: Example\nVersion: 1.0.0\n*/\n" ) );
		$this->download_fixture( 'example' );

		$prior = $this->running_webhook_update( $commit, 'delivery-2227-prior' );
		$this->attempts->record_resolved_ref( $prior->get_id(), $commit );
		$this->attempts->finish( $prior->get_id(), DeploymentOutcome::from_code( DeploymentOutcome::CODE_DEPLOYED ) );

		$storage_wpdb         = new \RAN\Tests\Storage\StorageTestWpdb();
		$storage_wpdb->rows[] = array(
			'id'                     => 1,
			'package'                => 'example/example.php',
			'package_type'           => 1,
			'repository'             => 'owner/example',
			'branch'                 => 'main',
			'provider'               => 'gh',
			'provider_repository_id' => 'R_example',
			'adoption_token'         => $token,
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => null,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => PackageSource::BRANCH->value,
			'source_revision'        => 1,
		);
		// Toggle Updates Automatic -> Manual -> Automatic through edit_package() (settings-page save path).
		$edit_input = array(
			'repository'              => new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ),
			'subdirectory'            => null,
			'expected_source'         => PackageSource::BRANCH->value,
			'expected_adoption_token' => $token,
		);
		$storage    = new class( $this->createStub( Database::class ) ) extends \RAN\Storage\AbstractPackageRepository {
			/** @param array<string, mixed> $input */
			public function edit_saved( string $identifier, array $input ): PackageMutationResult {
				return $this->edit_package( $identifier, $input );
			}
			protected function package_type(): int {
				return 1;
			}
			protected function package_exists( string $identifier ): bool {
				return 'example/example.php' === $identifier;
			}
			protected function package_from_installation( string $identifier ): \RAN\Package {
				unset( $identifier );
				return new Plugin();
			}
			protected function not_found_exception(): \Throwable {
				return new RuntimeException( 'Missing package.' );
			}
		};

		$saved_wpdb = $GLOBALS['wpdb'];
		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Temporarily bind StorageTestWpdb to exercise AbstractPackageRepository::edit_package().
			$GLOBALS['wpdb'] = $storage_wpdb;
			foreach ( array( DeploymentPolicy::MANUAL, DeploymentPolicy::AUTOMATIC ) as $policy ) {
				$saved = $storage->edit_saved(
					'example/example.php',
					$edit_input + array(
						'deployment_policy'        => $policy->value,
						'expected_source_revision' => (int) $storage_wpdb->rows[0]['source_revision'],
					)
				);
				self::assertTrue( $saved->is_successful() );
			}
			$after_policy_rev = (int) $storage_wpdb->rows[0]['source_revision'];
			self::assertSame( 1, $after_policy_rev );

			// Round trip Branch (1) -> Releases (2) -> Branch (3) followed by a policy-only settings save stays at 3.
			$storage_wpdb->rows[0]['source_revision']   = 3;
			$storage_wpdb->rows[0]['deployment_policy'] = DeploymentPolicy::MANUAL->value;
			$after_return                               = $storage->edit_saved(
				'example/example.php',
				$edit_input + array(
					'deployment_policy'        => DeploymentPolicy::AUTOMATIC->value,
					'expected_source_revision' => 3,
				)
			);
			self::assertTrue( $after_return->is_successful() );
			$after_return_rev = (int) $storage_wpdb->rows[0]['source_revision'];
			self::assertSame( 3, $after_return_rev );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the parity database double.
			$GLOBALS['wpdb'] = $saved_wpdb;
		}

		$executor                  = new ParityCoreExecutor();
		$executor->after_execution = function (): void {
			$this->plugins->installed = $this->plugin( version: '2.0.0' );
		};

		// 1. After policy-only settings saves, a push for the installed commit settles as no_change.
		$this->plugins->managed['fixture']->set_source( PackageSource::BRANCH, $after_policy_rev );
		$noop_outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( $commit ) ), executor: $executor )
			->execute_claimed( $this->running_webhook_update( $commit, 'delivery-2227-policy-save', source_revision: $after_policy_rev ) );
		self::assertSame( DeploymentOutcome::CODE_NO_CHANGE, $noop_outcome->get_code() );
		self::assertSame( array(), $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 0, $executor->calls );

		// 2. After a Releases round trip (source_revision 1 -> 2 -> 3), the same commit still reinstalls.
		$this->plugins->managed['fixture']->set_source( PackageSource::BRANCH, $after_return_rev );
		$reinstall_outcome = $this->coordinator( new ParityRepositoryProvider( new ParityProviderArchive( $commit ) ), executor: $executor )
			->execute_claimed( $this->running_webhook_update( $commit, 'delivery-2227-releases-return', source_revision: $after_return_rev ) );
		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $reinstall_outcome->get_code() );
		self::assertCount( 1, $GLOBALS['ran_booster_admitted_http_calls'] );
		self::assertSame( 1, $executor->calls );
	}

	public function test_admission_refuses_an_install_into_a_managed_folder_with_its_own_signal_and_records_nothing(): void {
		// The service answers a repeat install first; admission stays the atomic guard against a race.
		// A managed folder in another case could be the same folder (PackageDirectory::names_collide()).
		foreach ( array( 'install-plugin', 'Install-Plugin' ) as $folder ) {
			$this->database->management_rows[ $folder . '/install-plugin.php' ] = array(
				'provider'               => 'gh',
				'provider_repository_id' => 'R_install_plugin',
				'repository'             => 'owner/install-plugin',
				'branch'                 => 'main',
				'private'                => 0,
				'credential_id'          => null,
				'subdirectory'           => null,
				'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
				'source'                 => 'branch',
				'source_revision'        => 1,
			);

			try {
				$this->running_install( 'install-plugin' );
				self::fail( 'Admission must refuse an install into a managed folder: ' . $folder );
			} catch ( DeploymentStorageFailure $failure ) {
				self::assertTrue( $failure->is_folder_managed(), $folder );
				self::assertSame( DeploymentStorageFailure::inconsistent()->getMessage(), $failure->getMessage() );
				self::assertSame( array(), $this->database->rows );
			}
			unset( $this->database->management_rows[ $folder . '/install-plugin.php' ] );
		}
	}

	private function running_install( string $slug, DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC, ?string $expected_identifier = null, bool $is_private = false, ?string $credential_id = null ): DeploymentAttempt {
		$request = new DeploymentRequest(
			'owner/install-plugin',
			$credential_id,
			$is_private,
			'main',
			$slug,
			null,
			$policy,
			7,
			self::MAXIMUM_ARTIFACT_BYTES,
			expected_identifier: $expected_identifier
		);

		return $this->attempts->admit_and_claim_manual(
			'install',
			'plugin',
			'gh',
			'R_install_plugin',
			$request,
			'main',
			PackageSource::BRANCH->value,
			0
		);
	}

	private function running_webhook_update(
		string $commit = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
		string $delivery_id = 'delivery-parity-failure',
		string $branch = 'main',
		?string $subdirectory = null,
		int $source_revision = 1
	): DeploymentAttempt {
		$identifier                                     = (string) $this->plugins->managed['fixture']->get_identifier();
		$this->database->management[ $identifier ]      = 'gh:R_example:11111111-1111-4111-8111-111111111111';
		$this->database->management_rows[ $identifier ] = array(
			'provider'               => 'gh',
			'provider_repository_id' => 'R_example',
			'repository'             => 'owner/example',
			'branch'                 => $branch,
			'private'                => 0,
			'credential_id'          => null,
			'subdirectory'           => $subdirectory,
			'deployment_policy'      => DeploymentPolicy::AUTOMATIC->value,
			'source'                 => 'branch',
			'source_revision'        => $source_revision,
		);
		$request                                        = new DeploymentRequest(
			'owner/example',
			null,
			false,
			$branch,
			'example',
			$subdirectory,
			DeploymentPolicy::AUTOMATIC,
			null,
			self::MAXIMUM_ARTIFACT_BYTES,
			$identifier,
			'gh:R_example:11111111-1111-4111-8111-111111111111'
		);
		$this->attempts->admit_webhook_batch(
			'gh',
			$delivery_id,
			hash( 'sha256', $delivery_id ),
			array(
				array(
					'operation'               => 'update',
					'package_type'            => 'plugin',
					'provider_repository_id'  => 'R_example',
					'requested_ref'           => $commit,
					'package_source'          => PackageSource::BRANCH->value,
					'package_source_revision' => $source_revision,
					'request'                 => $request,
				),
			)
		);
		$attempt = $this->attempts->claim_next();
		return $attempt ?? throw new RuntimeException( 'Missing webhook attempt.' );
	}

	/** @return array{identifier:string,version:string,active:bool} */
	private function update_baseline(): array {
		return array(
			'identifier' => 'example/example.php',
			'version'    => '1.0.0',
			'active'     => false,
		);
	}

	private function download_fixture( string $slug, string $version = '2.0.0' ): string {
		$path = tempnam( sys_get_temp_dir(), 'ran-booster-parity-' );
		if ( false === $path ) {
			throw new RuntimeException( 'Unable to create ZIP fixture path.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		unlink( $path );
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			throw new RuntimeException( 'Unable to create ZIP fixture.' );
		}
		$zip->addFromString(
			$slug . '/' . $slug . '.php',
			"<?php\n/*\nPlugin Name: Example\nVersion: {$version}\n*/\n"
		);
		$zip->close();
		$this->fixtures[]                                 = $path;
		$GLOBALS['ran_booster_admitted_download_fixture'] = $path;
		return $path;
	}

	private function plugin(
		string $identifier = 'example/example.php',
		string $version = '1.0.0',
		string $repository = 'owner/example',
		string $repository_id = 'R_example',
		DeploymentPolicy $policy = DeploymentPolicy::AUTOMATIC
	): Plugin {
		$plugin = Plugin::from_wp_array(
			$identifier,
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
		$plugin->set_adoption_token( 'gh:' . rawurlencode( $repository_id ) . ':11111111-1111-4111-8111-111111111111' );
		$plugin->set_repository( new ManagedRepository( 'gh', $repository, $repository_id, 'main' ) );
		$plugin->set_deployment_policy( $policy );
		$plugin->set_source( PackageSource::BRANCH, 1 );
		return $plugin;
	}

	private function ensure_directory( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		if ( ! is_dir( $path ) && ! mkdir( $path, 0777, true ) && ! is_dir( $path ) ) {
			throw new RuntimeException( 'Unable to create parity test directory.' );
		}
	}

	private function remove_tree( string $path ): void {
		if ( '' === $path || ! is_dir( $path ) ) {
			return;
		}
		$items = scandir( $path );
		if ( false === $items ) {
			return;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$child = $path . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $child ) && ! is_link( $child ) ) {
				$this->remove_tree( $child );
			} elseif ( file_exists( $child ) || is_link( $child ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
				unlink( $child );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O controls the isolated test fixture without requiring WordPress filesystem bootstrap.
		rmdir( $path );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityPluginRepository extends PluginRepository {
	/** @var array<string, Plugin> */
	public array $managed                          = array();
	public ?Plugin $installed                      = null;
	public ?Plugin $by_identifier                  = null;
	public ?PackageMutationResult $adoption_result = null;
	public int $adopt_calls                        = 0;
	public int $folder_lookups                     = 0;

	public function __construct() {}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_plugins retains the production method contract; these inputs do not affect this controlled result.
	public function all_deployment_plugins( ?PackageSource $source = null ): array {
		return $this->managed;
	}

	public function from_slug( string $slug ): Plugin {
		++$this->folder_lookups;
		if ( null !== $this->installed ) {
			return $this->installed;
		}
		foreach ( $this->managed as $plugin ) {
			if ( (string) $plugin->get_slug() === $slug ) {
				return $plugin;
			}
		}
		throw new RuntimeException( 'Missing installed plugin.' );
	}

	public function booster_plugin_from_file( mixed $file ): Plugin {
		if ( null !== $this->by_identifier ) {
			return $this->by_identifier;
		}
		foreach ( $this->managed as $plugin ) {
			if ( (string) $plugin->get_identifier() === (string) $file ) {
				return $plugin;
			}
		}
		throw new RuntimeException( 'Missing managed plugin.' );
	}

	public function installed_plugin_from_file( string $file ): Plugin {
		if ( null !== $this->installed && (string) $this->installed->get_identifier() === $file ) {
			return $this->installed;
		}
		foreach ( $this->managed as $plugin ) {
			if ( (string) $plugin->get_identifier() === $file ) {
				return $plugin;
			}
		}
		throw new RuntimeException( 'Missing installed plugin.' );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of adopt retains the production method contract; these inputs do not affect this controlled result.
	public function adopt( Plugin $plugin ): PackageMutationResult {
		++$this->adopt_calls;
		return $this->adoption_result ?? PackageMutationResult::changed( PackageStorageOperation::INSERT );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityThemeRepository extends ThemeRepository {
	public ?\RAN\Theme $managed = null;
	public int $folder_lookups  = 0;
	/** The stylesheet case a case-insensitive filesystem would answer with, when it differs. */
	public ?string $installed_case = null;
	public function __construct() {}
	public function from_slug( string $slug ): \RAN\Theme {
		++$this->folder_lookups;
		return $this->managed ?? throw new RuntimeException( 'Missing installed theme: ' . $slug );
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The SQL boundary fixture returns its one managed theme.
	public function all_deployment_themes( ?PackageSource $source = null ): array {
		return null === $this->managed ? array() : array( 'fixture' => $this->managed );
	}
	public function booster_theme_from_stylesheet( mixed $stylesheet ): \RAN\Theme {
		return $this->managed ?? throw new RuntimeException( 'Missing managed theme: ' . $stylesheet );
	}
	public function installed_theme_from_stylesheet( string $stylesheet ): \RAN\Theme {
		if ( null === $this->managed || (string) $this->managed->get_identifier() !== $stylesheet ) {
			throw new RuntimeException( 'Missing installed theme: ' . $stylesheet );
		}
		if ( null === $this->installed_case ) {
			return $this->managed;
		}
		$drifted = clone $this->managed;
		( new \ReflectionProperty( \RAN\Theme::class, 'stylesheet' ) )->setValue( $drifted, $this->installed_case );
		return $drifted;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityProviderArchive implements ProviderPreparedArchive {
	public string $url        = 'https://example.test/archive.zip';
	public int $cleanup_calls = 0;
	/** @var null|callable(): void */
	public $on_cleanup = null;
	/** @var null|callable(): void */
	public $on_verify = null;

	public function __construct( private string $resolved_ref ) {}

	public function get_url(): string {
		return $this->url;
	}

	public function get_resolved_ref(): string {
		return $this->resolved_ref;
	}

	public function verify_current_head(): void {
		if ( null !== $this->on_verify ) {
			( $this->on_verify )();
		}
	}

	public function cleanup(): void {
		++$this->cleanup_calls;
		if ( null !== $this->on_cleanup ) {
			( $this->on_cleanup )();
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityRepositoryProvider implements RepositoryProvider {
	use SuppliesProviderDiagnostics;

	public int $prepare_calls                 = 0;
	public ?RuntimeException $prepare_failure = null;
	/** @var null|callable(): void */
	public $on_prepare = null;

	public ?ArchiveRequest $last_request = null;
	public function __construct( private ?ParityProviderArchive $archive, private int $archive_api_version = 1 ) {}

	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', archive_api_version: $this->archive_api_version );
	}

	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		throw new RuntimeException( 'Repository resolution is not part of admitted parity coverage.' );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- The fixture implementation of prepare_archive retains the production method contract; these inputs do not affect this controlled result.
	public function prepare_archive( ArchiveRequest $request ): ProviderPreparedArchive {
		$this->last_request = $request;
		++$this->prepare_calls;
		if ( null !== $this->on_prepare ) {
			( $this->on_prepare )();
		}
		if ( null !== $this->prepare_failure ) {
			throw $this->prepare_failure;
		}
		return $this->archive ?? throw new RuntimeException( 'Missing prepared archive.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityCoreExecutor extends WordPressCorePackageExecutor {
	public int $calls = 0;
	/** @var null|callable(): void */
	public $after_execution = null;

	public function __construct() {}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of update_plugin retains the production method contract; these inputs do not affect this controlled result.
	public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
		++$this->calls;
		if ( null !== $this->after_execution ) {
			( $this->after_execution )();
		}
		return CorePackageExecutionResult::succeeded();
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of update_theme retains the production method contract; these inputs do not affect this controlled result.
	public function update_theme( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $stylesheet ): CorePackageExecutionResult {
		return $this->update_plugin( $artifact, $package_slug, $subdirectory, $stylesheet );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- The fixture implementation of install_plugin retains the production method contract; these inputs do not affect this controlled result.
	public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
		++$this->calls;
		if ( null !== $this->after_execution ) {
			( $this->after_execution )();
		}
		return CorePackageExecutionResult::succeeded();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityFailureNotifier implements DeploymentFailureNotifier {
	/** @var list<DeploymentAttempt> */
	public array $attempts = array();
	/** @var list<string> */
	public array $stored_states = array();

	public function __construct( private AttemptRepositoryDatabase $database ) {}

	public function notify( DeploymentAttempt $attempt ): bool {
		$this->attempts[]      = $attempt;
		$this->stored_states[] = (string) ( $this->database->rows[0]['state'] ?? '' );
		return true;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Exercises logger screening of an overlong exception class.
final class LongExceptionXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXXX extends \RuntimeException {}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Exercises namespaced exception logging.
final class ParityRunnerException extends \RuntimeException {}

// phpcs:ignore Universal.Namespaces.OneDeclarationPerFile.MultipleFound -- The adapter's WordPress function double stays with its destination tests.
namespace RAN\Deployment;

// phpcs:ignore Universal.Files.SeparateFunctionsFromOO.Mixed -- This bounded WordPress double supplies alternate theme roots for the real adapter.
function get_theme_root( string $stylesheet = '' ): string {
	return $GLOBALS['ran_booster_parity_theme_roots'][ $stylesheet ] ?? \get_theme_root();
}
