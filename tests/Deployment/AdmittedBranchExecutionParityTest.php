<?php
/** Exercises admitted branch deployments against the shared runner. */

declare(strict_types=1);

namespace RAN\Tests\Deployment;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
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

/** Pins policy, mutation and adoption ordering at the host boundary. */
final class AdmittedBranchExecutionParityTest extends TestCase {
	public function test_marker_appearing_at_final_preflight_refuses_under_lock_before_mutation(): void {
		$root               = ParityAdmittedHost::fixture_root();
		$host               = new ParityAdmittedHost( $root . '/plugins' );
		$host->on_preflight = static function () use ( $host, $root ): void {
			if ( $host->locked ) {
				ParityAdmittedHost::make_dir( $root . '/plugins/example' );
				self::write_marker( $root . '/plugins/example', 'gitdir: absent' );
			}
		};
		try {
			self::assertSame( Outcome::POLICY_BLOCKED, $this->deploy( $host ) );
			self::assertNotContains( 'mutation', $host->events );
			self::assertNotContains( 'execute', $host->events );
			self::assertSame( FailureReason::TARGET_IS_WORKING_COPY, $host->last_reason );
			self::assertSame( array( 'preflight', 'target', 'lock:end', 'finish:policy_blocked' ), array_slice( $host->events, -4 ) );
		} finally {
			$clean = ParityAdmittedHost::remove_tree( $root );
		}
		self::assertTrue( $clean );
	}

	public function test_ancestor_vcs_checkout_succeeds_while_target_working_copy_is_refused(): void {
		$root    = ParityAdmittedHost::fixture_root();
		$plugins = $root . '/wp-content/plugins';
		try {
			ParityAdmittedHost::make_dir( $root . '/.git' );
			ParityAdmittedHost::make_dir( $plugins . '/example' );
			$allowed_host = new ParityAdmittedHost( $plugins );
			self::assertSame( Outcome::DEPLOYED, $this->deploy( $allowed_host, allow_parent_vcs_checkout: true ) );
			self::assertContains( 'execute', $allowed_host->events );

			$refused_parent = new ParityAdmittedHost( $plugins );
			self::assertSame( Outcome::POLICY_BLOCKED, $this->deploy( $refused_parent, allow_parent_vcs_checkout: false ) );
			self::assertSame( FailureReason::PARENT_VCS_CHECKOUT, $refused_parent->last_reason );
			self::assertNotContains( 'execute', $refused_parent->events );

			self::write_marker( $plugins . '/example', 'gitdir: target' );
			$refused_target = new ParityAdmittedHost( $plugins );
			self::assertSame( Outcome::POLICY_BLOCKED, $this->deploy( $refused_target, allow_parent_vcs_checkout: true ) );
			self::assertSame( FailureReason::TARGET_IS_WORKING_COPY, $refused_target->last_reason );
			self::assertNotContains( 'execute', $refused_target->events );
		} finally {
			$clean = ParityAdmittedHost::remove_tree( $root );
		}
		self::assertTrue( $clean );
	}

	public function test_downgrade_is_blocked_before_mutation(): void {
		$host                   = new ParityAdmittedHost();
		$host->artifact_version = '0.9.0';

		self::assertSame( Outcome::DOWNGRADE_BLOCKED, $this->deploy( $host ) );
		self::assertNotContains( 'mutation', $host->events );
		self::assertNotContains( 'execute', $host->events );
		self::assertContains( 'finish:downgrade_blocked', $host->events );
	}

	public function test_policy_failure_is_projected_before_artifact_acquisition(): void {
		$host                 = new ParityAdmittedHost();
		$host->policy_failure = Outcome::POLICY_BLOCKED;

		self::assertSame( Outcome::POLICY_BLOCKED, $this->deploy( $host ) );
		self::assertNotContains( 'acquire', $host->events );
		self::assertNotContains( 'mutation', $host->events );
		self::assertNotContains( 'execute', $host->events );
		self::assertContains( 'finish:policy_blocked', $host->events );
	}

	public function test_mutation_start_durability_failure_prevents_core_execution_and_preserves_ambiguity(): void {
		$host                         = new ParityAdmittedHost();
		$host->mutation_start_failure = true;

		try {
			$this->deploy( $host );
			self::fail( 'Durability uncertainty at the mutation fence must escape the package runner.' );
		} catch ( BranchFailure $failure ) {
			self::assertTrue( $failure->ambiguous );
			self::assertSame( FailureReason::DURABILITY_UNCERTAIN, $failure->reason );
			self::assertSame( 'Unable to persist the mutation fence.', $failure->getMessage() );
		}

		self::assertContains( 'mutation', $host->events );
		self::assertNotContains( 'execute', $host->events );
		self::assertSame( array(), preg_grep( '/^finish:/', $host->events ) );
	}

	public function test_successful_install_uses_durable_adoption_after_verified_mutation(): void {
		$host           = new ParityAdmittedHost();
		$host->baseline = null;

		self::assertSame( Outcome::DEPLOYED, $this->deploy( $host, 'install' ) );
		self::assertContains( 'mutation', $host->events );
		self::assertContains( 'execute', $host->events );
		self::assertContains( 'read:installed', $host->events );
		self::assertContains( 'adopt', $host->events );
		self::assertLessThan(
			array_search( 'adopt', $host->events, true ),
			array_search( 'read:installed', $host->events, true )
		);
		self::assertContains( 'finish:deployed', $host->events );
	}

	public function test_cleanup_failure_after_verified_mutation_keeps_the_deployed_outcome(): void {
		$host                  = new ParityAdmittedHost();
		$host->cleanup_failure = true;

		self::assertSame( Outcome::DEPLOYED, $this->deploy( $host ) );
		self::assertTrue( $host->last_cleanup_failed );
		self::assertContains( 'mutation', $host->events );
		self::assertContains( 'execute', $host->events );
		self::assertContains( 'finish:deployed', $host->events );
	}

	/** Run the real deployment sequence with a recording Core executor. */
	private function deploy( ParityAdmittedHost $host, string $operation = 'update', bool $allow_parent_vcs_checkout = true ): Outcome|string {
		$target   = new BranchTarget(
			'plugin',
			'example',
			$operation,
			installed_identifier: 'update' === $operation ? 'example/example.php' : null,
			allow_parent_vcs_checkout: $allow_parent_vcs_checkout
		);
		$executor = new class( $host ) extends WordPressCorePackageExecutor {
			public function __construct( private ParityAdmittedHost $host ) {
				parent::__construct();
			}

			public function preflight( BranchTarget $target, PreparedPackageArtifact $artifact ): void {
				unset( $target, $artifact );
				$this->host->events[] = 'preflight';
				if ( null !== $this->host->on_preflight ) {
					( $this->host->on_preflight )();
				}
			}

			public function install_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory ): CorePackageExecutionResult {
				unset( $artifact, $package_slug, $subdirectory );
				$this->host->events[] = 'execute';
				return CorePackageExecutionResult::succeeded();
			}

			public function update_plugin( PreparedPackageArtifact $artifact, string $package_slug, ?string $subdirectory, string $plugin_file ): CorePackageExecutionResult {
				unset( $artifact, $package_slug, $subdirectory, $plugin_file );
				$this->host->events[] = 'execute';
				if ( $this->host->cleanup_failure ) {
					$this->host->make_archive_cleanup_fail();
				}
				return CorePackageExecutionResult::succeeded();
			}
		};
		$runner   = new BranchDeploymentRunner(
			$executor,
			sys_get_temp_dir() . '/ran-booster-absent-maintenance-' . bin2hex( random_bytes( 6 ) ),
			static function ( BranchTarget $resolved ) use ( $host ): string {
				$host->events[] = 'target';
				return ( $host->target_root ?? sys_get_temp_dir() . '/ran-booster-absent-target' ) . '/' . $resolved->slug;
			}
		);

		try {
			$outcome = $runner->run( $target, $host );
		} finally {
			$clean = $host->cleanup_fixture_dir();
		}
		self::assertTrue( $clean );
		return $outcome;
	}

	private static function write_marker( string $directory, string $contents ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Create the package-owned working-copy marker.
		self::assertSame( strlen( $contents ), file_put_contents( $directory . '/.git', $contents ) );
	}
}

/** Records deployment events and owns the disposable archive fixture. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This concrete test collaborator stays beside the only tests that exercise it.
final class ParityAdmittedHost implements BranchHost {
	/** @var list<string> */
	public array $events = array();
	/** @var array{identifier:string,version:string,active:bool}|null */
	public ?array $baseline             = array(
		'identifier' => 'example/example.php',
		'version'    => '1.0.0',
		'active'     => false,
	);
	public string $artifact_version     = '2.0.0';
	public ?Outcome $policy_failure     = null;
	public bool $mutation_start_failure = false;
	public bool $cleanup_failure        = false;
	public bool $locked                 = false;
	public ?FailureReason $last_reason  = null;
	public bool $last_cleanup_failed    = false;
	/** @var null|\Closure():void */
	public ?\Closure $on_preflight = null;
	private ?string $archive_root  = null;

	public function __construct( public readonly ?string $target_root = null ) {}

	public static function fixture_root(): string {
		$root = sys_get_temp_dir() . '/ran-parity-' . bin2hex( random_bytes( 8 ) );
		self::make_dir( $root );
		return $root;
	}

	public static function make_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private disposable fixture directories.
		Assert::assertTrue( mkdir( $path, 0700, true ) );
	}

	/** Register the root before packaging so failed validation also gets cleaned up. */
	public function acquire_archive(): PreparedArchive {
		$this->events[]     = 'acquire';
		$this->archive_root = self::fixture_root();
		$source             = $this->archive_root . '/source.zip';
		$zip                = new \ZipArchive();
		$zip->open( $source, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: {$this->artifact_version}\n*/\n" );
		$zip->close();
		$target = new BranchTarget( 'plugin', 'example', 'update', null, 'example/example.php' );
		return PreparedArchive::download_and_validate(
			str_repeat( 'a', 40 ),
			static function ( string $destination, int $maximum_artifact_bytes ) use ( $source ): void {
				if ( $maximum_artifact_bytes < 1 || ! copy( $source, $destination ) ) {
					throw new RuntimeException( 'Could not copy parity archive.' );
				}
			},
			$target,
			$this->archive_root . '/staging',
			1048576
		);
	}

	/** Deny unlink in the staging directory during the runner's own cleanup. */
	public function make_archive_cleanup_fail(): void {
		Assert::assertNotNull( $this->archive_root );
		Assert::assertTrue( ! is_link( $this->archive_root ) && self::set_mode( $this->archive_root . '/staging', 0500 ) );
	}

	private static function set_mode( string $path, int $mode ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Simulate and restore POSIX archive cleanup permissions.
		return ! is_link( $path ) && is_dir( $path ) && chmod( $path, $mode );
	}

	public function cleanup_fixture_dir(): bool {
		$root               = $this->archive_root;
		$this->archive_root = null;
		return null === $root || self::remove_tree( $root );
	}

	/** Attempt every sibling and defer assertions until the test body succeeds. */
	public static function remove_tree( string $path ): bool {
		if ( is_link( $path ) || ! is_dir( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only fixture leaves, including links themselves.
			return unlink( $path );
		}
		$clean = self::set_mode( $path, 0700 );
		$items = scandir( $path );
		if ( false === $items ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( '.' !== $item && '..' !== $item ) {
				$clean = self::remove_tree( $path . '/' . $item ) && $clean;
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove the empty fixture directory.
		return rmdir( $path ) && $clean;
	}

	public function verify_current_head(): void {
		$this->events[] = 'verify';
	}

	public function read_target( string $phase ): ?array {
		$this->events[] = 'read:' . $phase;
		if ( 'installed' === $phase ) {
			return array(
				'identifier' => 'example/example.php',
				'version'    => $this->artifact_version,
				'active'     => false,
			);
		}
		return $this->baseline;
	}

	public function assert_mutation_allowed(): void {
		$this->events[] = 'allowed';
		if ( null !== $this->policy_failure ) {
			throw new BranchFailure( 'Policy blocked.', null, $this->policy_failure );
		}
	}

	public function adopt_managed( string $identifier ): bool {
		unset( $identifier );
		$this->events[] = 'adopt';
		return true;
	}

	public function with_lock( callable $operation ): mixed {
		$this->events[] = 'lock:start';
		$this->locked   = true;
		try {
			return $operation();
		} finally {
			$this->locked   = false;
			$this->events[] = 'lock:end';
		}
	}

	public function record_resolved_ref( string $ref ): void {
		unset( $ref );
		$this->events[] = 'resolved';
	}

	public function mark_mutation_started(): void {
		$this->events[] = 'mutation';
		if ( $this->mutation_start_failure ) {
			throw BranchFailure::ambiguous( FailureReason::DURABILITY_UNCERTAIN, 'Unable to persist the mutation fence.' );
		}
	}

	public function finish( Outcome|string $outcome, ?FailureReason $reason = null, ?string $detail = null, bool $cleanup_failed = false ): void {
		unset( $detail );
		$this->last_reason         = $reason;
		$this->last_cleanup_failed = $cleanup_failed;
		$code                      = $outcome instanceof Outcome ? $outcome->value : $outcome;
		$this->events[]            = 'finish:' . $code;
	}
}
