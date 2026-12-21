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
use RAN\WPBranchUpdater\V1\Contract\AdmittedArchiveSource;
use RAN\WPBranchUpdater\V1\Contract\AdmittedAttemptJournal;
use RAN\WPBranchUpdater\V1\Contract\AdmittedBranchArtifact;
use RAN\WPBranchUpdater\V1\Contract\AdmittedPackageExecutor;
use RAN\WPBranchUpdater\V1\Contract\AdmittedTargetFacts;
use RAN\WPBranchUpdater\V1\Contract\MutationLock;
use RAN\WPBranchUpdater\V1\Runtime\AdmittedBranchStageFailure;
use RAN\WPBranchUpdater\V1\Runtime\BranchDeploymentDeclaration;
use RAN\WPBranchUpdater\V1\Runtime\BranchUpdater;
use RAN\WPBranchUpdater\V1\Runtime\CorePackageExecutionResult;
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
		$declaration = new BranchDeploymentDeclaration(
			'42',
			'plugin',
			'example',
			'owner/example',
			'R_example',
			'main',
			null,
			'update',
			null,
			'example/example.php'
		);
		$host        = new BoundaryAdmittedHost();

		$updater = BranchUpdater::for_admitted_attempt( $declaration, $host, $host, $host, $host, $host );
		$code    = $updater->plugin( 'owner/example', 'R_example', 'main', null, 'example' )->deploy();

		self::assertSame( DeploymentOutcome::CODE_DEPLOYED, $code );
		self::assertSame(
			array(
				'allowed',
				'frozen:defer',
				'prepare',
				'preflight',
				'resolved',
				'verify',
				'lock:start',
				'frozen:live',
				'unchanged',
				'maintenance',
				'allowed',
				'preflight',
				'target',
				'mutation',
				'execute',
				'maintenance',
				'recheck',
				'installed',
				'cleanup',
				'lock:end',
				'finish:deployed',
			),
			$host->events
		);
	}

	public function test_concrete_adapter_builds_declaration_and_projects_terminal_state_durably(): void {
		$attempt = $this->running_update();
		$adapter = $this->adapter( $attempt, new ProviderRegistry() );

		$declaration = $adapter->declaration();

		self::assertSame( (string) $attempt->get_id(), $declaration->attempt_id );
		self::assertSame( 'plugin', $declaration->package_type );
		self::assertSame( 'example', $declaration->slug );
		self::assertSame( 'owner/example', $declaration->repository );
		self::assertSame( 'R_example', $declaration->repository_id );
		self::assertSame( 'main', $declaration->branch );
		self::assertSame( 'example/example.php', $declaration->installed_identifier );

		$adapter->finish( DeploymentOutcome::CODE_PROVIDER_FAILED );
		$terminal = $adapter->terminal_attempt();

		self::assertSame( DeploymentState::FAILED, $terminal->get_state() );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_FAILED, $terminal->get_outcome()?->get_code() );
		self::assertSame( 'failed', $this->database->rows[0]['state'] );
		self::assertSame( DeploymentOutcome::CODE_PROVIDER_FAILED, $this->database->rows[0]['outcome_code'] );
	}

	public function test_concrete_adapter_uses_the_shared_word_press_updater_lock(): void {
		$adapter = $this->adapter( $this->running_update(), new ProviderRegistry() );

		$result = $adapter->run( static fn (): string => 'inside-lock' );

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
			$adapter->run(
				static function () use ( &$ran ): void {
					$ran[] = 'mutation';
				}
			);
		} catch ( RuntimeException $failure ) {
			$ran[] = $failure->getMessage();
		}
		// Recording the terminal attempt takes no lock, so the refusal survives until the failure notice reports it.
		$adapter->finish( DeploymentOutcome::CODE_LOCK_UNAVAILABLE );
		self::assertSame( array( 'The WordPress updater is already running.' ), $ran );
		self::assertSame( $token, WordPressUpdaterLock::take_refusal() );
	}

	public function test_a_branch_deployment_records_its_own_attempt_as_the_lock_owner(): void {
		$attempt  = $this->running_update();
		$adapter  = $this->adapter( $attempt, new ProviderRegistry() );
		$lock     = new WordPressUpdaterLock();
		$observed = $adapter->run(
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
		$archive     = new BoundaryProviderArchive( '' );
		$provider    = new BoundaryRepositoryProvider( $archive );
		$adapter     = $this->adapter( $this->running_update(), new ProviderRegistry( array( $provider ) ) );
		$declaration = $adapter->declaration();

		try {
			$adapter->prepare(
				$declaration,
				array(
					'identifier' => 'example/example.php',
					'version'    => '1.0.0',
					'active'     => false,
				)
			);
			self::fail( 'An invalid resolved revision must fail before artifact acquisition.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_ARCHIVE_REVISION_INVALID, $failure->outcome_code );
		}

		self::assertSame( 1, $archive->cleanup_calls );
	}

	public function test_provider_archive_is_cleaned_when_resolved_revision_retrieval_throws(): void {
		$archive                     = new BoundaryProviderArchive( str_repeat( 'a', 40 ) );
		$archive->resolved_ref_fails = true;
		$provider                    = new BoundaryRepositoryProvider( $archive );
		$adapter                     = $this->adapter( $this->running_update(), new ProviderRegistry( array( $provider ) ) );
		$declaration                 = $adapter->declaration();

		try {
			$adapter->prepare(
				$declaration,
				array(
					'identifier' => 'example/example.php',
					'version'    => '1.0.0',
					'active'     => false,
				)
			);
			self::fail( 'Resolved revision retrieval failure must clean the provider archive.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_PROVIDER_FAILED, $failure->outcome_code );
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
			$this->adapter( $legacy, new ProviderRegistry() )->declaration();
			self::fail( 'Legacy update authority must not be reconstructed.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome_code );
		}
	}

	public function test_identical_replacement_is_rejected_after_admission(): void {
		$attempt             = $this->running_update();
		$row                 = $this->database->rows[0];
		$row['request_json'] = str_replace( '11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', (string) $row['request_json'] );
		$old_lifetime        = DeploymentAttempt::from_database( $row );
		try {
			$this->adapter( $old_lifetime, new ProviderRegistry() )->declaration();
			self::fail( 'An identical replacement must not accept the departed adoption request.' );
		} catch ( AdmittedBranchStageFailure $failure ) {
			self::assertSame( DeploymentOutcome::CODE_DEPLOYMENT_SNAPSHOT_CHANGED, $failure->outcome_code );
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
			new WordPressUpdaterLock(),
			new WordPressCorePackageExecutor(),
			sys_get_temp_dir() . '/ran-booster-admitted-branch-maintenance'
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
final class BoundaryAdmittedHost implements AdmittedAttemptJournal, AdmittedArchiveSource, AdmittedTargetFacts, AdmittedPackageExecutor, MutationLock {
	/** @var list<string> */
	public array $events = array();
	private BoundaryAdmittedArtifact $artifact;

	public function __construct() {
		$this->artifact = new BoundaryAdmittedArtifact( $this->events );
	}

	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- The fixture implementation of record_resolved_ref retains the production method contract; these inputs do not affect this controlled result.
	public function record_resolved_ref( string $ref ): void {
		$this->events[] = 'resolved';
	}
	public function mark_mutation_started(): void {
		$this->events[] = 'mutation';
	}
	public function finish( string $code ): void {
		$this->events[] = 'finish:' . $code;
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- The fixture implementation of prepare retains the production method contract; these inputs do not affect this controlled result.
	public function prepare( BranchDeploymentDeclaration $deployment, ?array $baseline ): AdmittedBranchArtifact {
		$this->events[] = 'prepare';
		return $this->artifact;
	}
	public function verify_current_head(): void {
		$this->events[] = 'verify';
	}
	public function target_directory( BranchDeploymentDeclaration $deployment ): string {
		$this->events[] = 'target';
		return sys_get_temp_dir() . '/ran-booster-absent-target/' . $deployment->slug;
	}

	public function assert_mutation_allowed(): void {
		$this->events[] = 'allowed';
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceBeforeLastUsed -- The fixture implementation of frozen_target retains the production method contract; these inputs do not affect this controlled result.
	public function frozen_target( BranchDeploymentDeclaration $deployment, bool $defer_existing ): array {
		$this->events[] = $defer_existing ? 'frozen:defer' : 'frozen:live';
		return array(
			'identifier' => 'example/example.php',
			'version'    => '1.0.0',
			'active'     => false,
		);
	}
	public function maintenance_active(): bool {
		$this->events[] = 'maintenance';
		return false;
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- The fixture implementation of recheck_managed retains the production method contract; these inputs do not affect this controlled result.
	public function recheck_managed( BranchDeploymentDeclaration $deployment ): void {
		$this->events[] = 'recheck';
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- The fixture implementation of installed retains the production method contract; these inputs do not affect this controlled result.
	public function installed( BranchDeploymentDeclaration $deployment ): array {
		$this->events[] = 'installed';
		return array(
			'identifier' => 'example/example.php',
			'version'    => '2.0.0',
			'active'     => false,
		);
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceBeforeLastUsed -- The fixture implementation of baseline_now retains the production method contract; these inputs do not affect this controlled result.
	public function baseline_now( BranchDeploymentDeclaration $deployment, array $baseline ): array {
		$this->events[] = 'baseline-now';
		return $baseline;
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterface -- The fixture implementation of adopt retains the production method contract; these inputs do not affect this controlled result.
	public function adopt( BranchDeploymentDeclaration $deployment ): bool {
		$this->events[] = 'adopt';
		return true;
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- The fixture implementation of preflight retains the production method contract; these inputs do not affect this controlled result.
	public function preflight( BranchDeploymentDeclaration $deployment, AdmittedBranchArtifact $artifact ): void {
		$this->events[] = 'preflight';
	}
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInImplementedInterfaceAfterLastUsed -- The fixture implementation of execute retains the production method contract; these inputs do not affect this controlled result.
	public function execute( BranchDeploymentDeclaration $deployment, ?array $baseline, AdmittedBranchArtifact $artifact ): CorePackageExecutionResult {
		$this->events[] = 'execute';
		return CorePackageExecutionResult::succeeded();
	}
	public function run( callable $operation ): mixed {
		$this->events[] = 'lock:start';
		try {
			return $operation();
		} finally {
			$this->events[] = 'lock:end';
		}
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class BoundaryAdmittedArtifact implements AdmittedBranchArtifact {
	/** @param list<string> $events */
	// @phpstan-ignore property.onlyWritten (The caller reads this by-reference event buffer to verify exact execution ordering.)
	public function __construct( private array &$events ) {}
	public function resolved_ref(): string {
		return str_repeat( 'a', 40 );
	}
	public function expected_version(): string {
		return '2.0.0';
	}
	public function assert_unchanged(): void {
		$this->events[] = 'unchanged';
	}
	public function cleanup(): void {
		$this->events[] = 'cleanup';
	}
}
