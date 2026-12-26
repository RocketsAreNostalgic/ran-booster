<?php

declare(strict_types=1);


namespace RAN\Tests\Deployment;

require_once __DIR__ . '/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DeploymentCoordinatorWordPressFunctions.php';

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\AdmittedBranchHostAdapter;
use RAN\Deployment\DeploymentAttempt;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentOutcome;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Deployment\DeploymentState;
use RAN\ManagedRepository;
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
use RAN\Storage\PluginRepository;
use RAN\Storage\RepositorySourceGuard;
use RAN\Storage\ThemeRepository;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\WPBranchUpdater\V1\Archive\PreparedArchive;
use RAN\WPBranchUpdater\V1\Contract\BranchHost;
use RAN\WPBranchUpdater\V1\Contract\PreparedPackageArtifact;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentRunner;
use RAN\WPBranchUpdater\V1\Runtime\BranchFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchTarget;
use RAN\WPBranchUpdater\V1\Runtime\FailureReason;
use RAN\WPBranchUpdater\V1\Runtime\Outcome;
use RAN\WPBranchUpdater\V1\WordPress\CorePackageExecutionResult;
use RAN\WPBranchUpdater\V1\WordPress\WordPressCorePackageExecutor;
use RuntimeException;
use RAN\Tests\RepositoryProvider\Support\SuppliesProviderDiagnostics;

final class AdmittedBranchExecutionTest extends TestCase {
	private AttemptRepositoryDatabase $database;
	private DeploymentAttemptRepository $attempts;
	private BoundaryPluginRepository $plugins;
	private BoundaryThemeRepository $themes;
	private int $random_byte = 1;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->database = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- This isolated test assigns the WordPress database double required by the updater lock.
		$GLOBALS['wpdb']        = $this->database;
		$this->attempts         = new DeploymentAttemptRepository(
			$this->database,
			'wp_ran_booster_deployment_attempts',
			static fn (): DateTimeImmutable => new DateTimeImmutable( '2026-09-12 12:00:00 UTC' ),
			function ( int $length ): string {
				return str_repeat( chr( $this->random_byte++ ), $length );
			},
			$this->createStub( \RAN\Storage\Database::class )
		);
		$this->plugins          = new BoundaryPluginRepository();
		$this->themes           = new BoundaryThemeRepository();
		$this->plugins->package = $this->plugin();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_external_admitted_runner_owns_the_execution_sequence(): void {
		$target = new BranchTarget(
			'plugin',
			'example',
			'update',
			null,
			'example/example.php',
			null,
			null,
			false,
			true
		);
		$host   = new BoundaryAdmittedHost();

		$executor = new class( $host->events ) extends WordPressCorePackageExecutor {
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
			static function ( BranchTarget $resolved ) use ( $host ): string {
				$host->events[] = 'target';
				return sys_get_temp_dir() . '/ran-booster-absent-target/' . $resolved->slug;
			}
		);
		$outcome  = $runner->run( $target, $host );

		self::assertSame( Outcome::DEPLOYED, $outcome );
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
			$host->events
		);
	}

	public function test_concrete_adapter_builds_declaration_and_projects_terminal_state_durably(): void {
		$attempt = $this->running_update();
		$adapter = $this->adapter( $attempt, new ProviderRegistry() );

		$target = $adapter->target();

		self::assertSame( 'plugin', $target->package_type );
		self::assertSame( 'example', $target->slug );
		self::assertSame( 'update', $target->operation );
		self::assertSame( 'example/example.php', $target->installed_identifier );
		self::assertTrue( $target->allow_parent_vcs_checkout );

		$adapter->finish( Outcome::PROVIDER_FAILED );
		$terminal = $adapter->terminal_attempt();

		self::assertSame( DeploymentState::FAILED, $terminal->get_state() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_FAILED, $terminal->get_outcome()?->get_code() );
		self::assertSame( 'failed', $this->database->rows[0]['state'] );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_FAILED, $this->database->rows[0]['outcome_code'] );
	}

	public function test_concrete_adapter_uses_the_shared_word_press_updater_lock(): void {
		$adapter = $this->adapter( $this->running_update(), new ProviderRegistry() );

		$result = $adapter->with_lock( static fn (): string => 'inside-lock' );

		self::assertSame( 'inside-lock', $result );
		self::assertArrayNotHasKey( 'auto_updater.lock', $this->database->option_rows );
		$queries = implode( "\n", $this->database->queries );
		self::assertStringContainsString( 'INSERT IGNORE INTO `wp_options`', $queries );
		self::assertStringContainsString( 'DELETE FROM `wp_options`', $queries );
	}

	public function test_a_refused_manual_branch_deployment_leaves_the_refusing_holder_for_its_failure_notice(): void {
		WordPressUpdaterLock::take_refusal();
		$token   = ( new WordPressUpdaterLock() )->acquire();
		$adapter = $this->adapter( $this->running_update(), new ProviderRegistry() );
		$ran     = array();
		try {
			$adapter->with_lock(
				static function () use ( &$ran ): void {
					$ran[] = 'mutation';
				}
			);
		} catch ( RuntimeException $failure ) {
			$ran[] = $failure->getMessage();
		}
		// Recording the terminal attempt takes no lock, so the refusal survives until the failure notice reports it.
		$adapter->finish( Outcome::LOCK_UNAVAILABLE );
		self::assertSame( array( 'The WordPress updater is already running.' ), $ran );
		self::assertSame( $token, WordPressUpdaterLock::take_refusal() );
	}

	public function test_a_branch_deployment_records_its_own_attempt_as_the_lock_owner(): void {
		$attempt  = $this->running_update();
		$adapter  = $this->adapter( $attempt, new ProviderRegistry() );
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

	public function test_provider_archive_is_cleaned_when_its_resolved_revision_is_invalid(): void {
		$archive  = new BoundaryProviderArchive( '' );
		$provider = new BoundaryRepositoryProvider( $archive );
		$adapter  = $this->adapter( $this->running_update(), new ProviderRegistry( array( $provider ) ) );

		try {
			$adapter->acquire_archive();
			self::fail( 'An invalid resolved revision must fail before artifact acquisition.' );
		} catch ( BranchFailure $failure ) {
			self::assertSame( \RAN\Deployment\DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID, $failure->outcome );
		}

		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_provider_archive_is_cleaned_when_resolved_revision_retrieval_throws(): void {
		$archive                     = new BoundaryProviderArchive( str_repeat( 'a', 40 ) );
		$archive->resolved_ref_fails = true;
		$provider                    = new BoundaryRepositoryProvider( $archive );
		$adapter                     = $this->adapter( $this->running_update(), new ProviderRegistry( array( $provider ) ) );

		try {
			$adapter->acquire_archive();
			self::fail( 'Resolved revision retrieval failure must clean the provider archive.' );
		} catch ( BranchFailure $failure ) {
			self::assertSame( Outcome::PROVIDER_FAILED, $failure->outcome );
		}

		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_legacy_update_remains_readable_but_cannot_execute(): void {
		$this->running_update();
		$row                 = $this->database->rows[0];
		$row['request_json'] = ( new DeploymentRequest( 'owner/example', null, false, 'main', 'example', null, DeploymentPolicy::AUTOMATIC, 7 ) )->to_json();
		$legacy              = DeploymentAttempt::from_database( $row );
		self::assertNull( $legacy->get_request()->adoption_token );
		try {
			$this->adapter( $legacy, new ProviderRegistry() )->target();
			self::fail( 'Legacy update authority must not be reconstructed.' );
		} catch ( BranchFailure $failure ) {
			self::assertSame( \RAN\Deployment\DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome );
		}
	}

	public function test_identical_replacement_is_rejected_after_admission(): void {
		$attempt             = $this->running_update();
		$row                 = $this->database->rows[0];
		$row['request_json'] = str_replace( '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', (string) $row['request_json'] );
		$old_lifetime        = DeploymentAttempt::from_database( $row );
		try {
			$this->adapter( $old_lifetime, new ProviderRegistry() )->target();
			self::fail( 'An identical replacement must not accept the departed adoption request.' );
		} catch ( BranchFailure $failure ) {
			self::assertSame( \RAN\Deployment\DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome );
			self::assertSame( DeploymentState::RUNNING, $attempt->get_state() );
		}
	}

	private function running_update(): DeploymentAttempt {
		$this->database->management['example/example.php']      = 'gh:R_example:11111111-1111-4111-8111-111111111111';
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
		$request = new DeploymentRequest(
			'owner/example',
			null,
			false,
			'main',
			'example',
			null,
			DeploymentPolicy::AUTOMATIC,
			7,
			null,
			'example/example.php',
			'gh:R_example:11111111-1111-4111-8111-111111111111'
		);

		return $this->attempts->admit_and_claim_manual(
			'update',
			'plugin',
			'gh',
			'R_example',
			$request,
			'main',
			'branch',
			1
		);
	}

	private function adapter( DeploymentAttempt $attempt, ProviderRegistry $providers ): AdmittedBranchHostAdapter {
		return new AdmittedBranchHostAdapter(
			$attempt,
			$this->attempts,
			$this->plugins,
			$this->themes,
			$providers,
			new RepositorySourceGuard( $this->database, $this->createStub( Database::class ) ),
			new WordPressUpdaterLock()
		);
	}

	private function plugin(): Plugin {
		$plugin = Plugin::from_wp_array(
			'example/example.php',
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
		$plugin->set_adoption_token( 'gh:R_example:11111111-1111-4111-8111-111111111111' );
		$plugin->set_repository( new ManagedRepository( 'gh', 'owner/example', 'R_example', 'main' ) );
		$plugin->set_deployment_policy( DeploymentPolicy::AUTOMATIC );
		return $plugin;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class BoundaryPluginRepository extends PluginRepository {
	public ?Plugin $package = null;
	public function __construct() {}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of all_deployment_plugins retains the production method contract; these inputs do not affect this controlled result.
	public function all_deployment_plugins( ?\RAN\PackageSource $source = null ): array {
		return null === $this->package ? array() : array( (string) $this->package->get_identifier() => $this->package );
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of from_slug retains the production method contract; these inputs do not affect this controlled result.
	public function from_slug( string $slug ): Plugin {
		return $this->package ?? throw new RuntimeException( 'Missing test plugin.' );
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClass -- The fixture implementation of booster_plugin_from_file retains the production method contract; these inputs do not affect this controlled result.
	public function booster_plugin_from_file( mixed $file ): Plugin {
		return $this->package ?? throw new RuntimeException( 'Missing test plugin.' );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class BoundaryThemeRepository extends ThemeRepository {
	public function __construct() {}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class BoundaryProviderArchive implements ProviderPreparedArchive {
	public int $cleanup_calls       = 0;
	public bool $resolved_ref_fails = false;
	public function __construct( private string $resolved_ref ) {}
	public function get_url(): string {
		return 'https://example.test/archive.zip';
	}
	public function get_resolved_ref(): string {
		if ( $this->resolved_ref_fails ) {
			throw new RuntimeException( 'Resolved revision retrieval failed.' );
		}
		return $this->resolved_ref;
	}
	public function verify_current_head(): void {}
	public function cleanup(): void {
		++$this->cleanup_calls;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class BoundaryRepositoryProvider implements RepositoryProvider {
	use SuppliesProviderDiagnostics;

	public function __construct( private BoundaryProviderArchive $archive ) {}
	public function get_metadata(): ProviderMetadata {
		return new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner' );
	}
	public function resolve_repository( RepositoryLookupRequest $request ): RepositoryDescriptor {
		throw new RuntimeException( 'Repository resolution is not part of this boundary test.' );
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- The fixture implementation of prepare_archive retains the production method contract; these inputs do not affect this controlled result.
	public function prepare_archive( ArchiveRequest $request ): ProviderPreparedArchive {
		return $this->archive;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class BoundaryAdmittedHost implements BranchHost {
	/** @var list<string> */
	public array $events = array();
	private string $temp_archive;

	public function __construct() {
		$path = tempnam( sys_get_temp_dir(), 'ran-boundary-' );
		if ( false === $path ) {
			throw new RuntimeException( 'Could not allocate temporary boundary archive.' );
		}
		$this->temp_archive = $path;
	}

	public function acquire_archive(): PreparedArchive {
		$this->events[] = 'acquire';
		$archive        = $this->temp_archive;
		$zip            = new \ZipArchive();
		$zip->open( $archive, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: 2.0.0\n*/\n" );
		$zip->close();
		$staging = sys_get_temp_dir() . '/ran-boundary-staging-' . bin2hex( random_bytes( 6 ) );
		$target  = new \RAN\WPBranchUpdater\V1\Runtime\BranchTarget( 'plugin', 'example', 'update', null, 'example/example.php' );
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
		$code           = $outcome instanceof Outcome ? $outcome->value : $outcome;
		$this->events[] = 'finish:' . $code;
	}
}
