<?php

declare(strict_types=1);


namespace RAN\Tests\Deployment;

use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentOutcome;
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

final class AdmittedBranchExecutionParityTest extends TestCase {
	public function test_marker_appearing_at_final_preflight_refuses_under_lock_before_mutation(): void {
		$host               = new ParityAdmittedHost();
		$root               = sys_get_temp_dir() . '/ran-booster-final-preflight-' . bin2hex( random_bytes( 8 ) );
		$host->target_root  = $root;
		$host->on_preflight = static function () use ( $host, $root ): void {
			if ( $host->locked ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable final-preflight race target.
				self::assertTrue( mkdir( $root . '/example', 0700, true ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Marker appears only in final preflight under the mutation lock.
				file_put_contents( $root . '/example/.git', 'gitdir: absent' );
			}
		};
		try {
			self::assertSame( Outcome::POLICY_BLOCKED, $this->deploy( $host, 'update' ) );
			self::assertNotContains( 'mutation', $host->events );
			self::assertNotContains( 'execute', $host->events );
			self::assertSame( FailureReason::TARGET_IS_WORKING_COPY, $host->last_reason );
			self::assertSame( array( 'preflight', 'target', 'lock:end', 'finish:policy_blocked' ), array_slice( $host->events, -4 ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the race marker owned by this test.
			unlink( $root . '/example/.git' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable package and root.
			rmdir( $root . '/example' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove only the disposable root.
			rmdir( $root );
		}
	}

	public function test_ancestor_vcs_checkout_succeeds_while_target_working_copy_is_refused(): void {
		$root = sys_get_temp_dir() . '/ran-booster-ancestor-vcs-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable ancestor VCS fixture (#2045).
		self::assertTrue( mkdir( $root . '/.git', 0700, true ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Disposable target plugin directory under ancestor VCS root.
		self::assertTrue( mkdir( $root . '/wp-content/plugins/example', 0700, true ) );
		try {
			// Ancestor .git with allow_parent_vcs_checkout: true succeeds.
			$allowed_host              = new ParityAdmittedHost();
			$allowed_host->target_root = $root . '/wp-content/plugins';
			self::assertSame( Outcome::DEPLOYED, $this->deploy( $allowed_host, 'update', allow_parent_vcs_checkout: true ) );
			self::assertContains( 'execute', $allowed_host->events );

			// Ancestor .git with allow_parent_vcs_checkout: false refuses with PARENT_VCS_CHECKOUT.
			$refused_parent              = new ParityAdmittedHost();
			$refused_parent->target_root = $root . '/wp-content/plugins';
			self::assertSame( Outcome::POLICY_BLOCKED, $this->deploy( $refused_parent, 'update', allow_parent_vcs_checkout: false ) );
			self::assertSame( FailureReason::PARENT_VCS_CHECKOUT, $refused_parent->last_reason );
			self::assertNotContains( 'execute', $refused_parent->events );

			// Target package's own .git still refuses even with allow_parent_vcs_checkout: true.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Target-owned .git marker must always be refused.
			file_put_contents( $root . '/wp-content/plugins/example/.git', 'gitdir: target' );
			$refused_target              = new ParityAdmittedHost();
			$refused_target->target_root = $root . '/wp-content/plugins';
			self::assertSame( Outcome::POLICY_BLOCKED, $this->deploy( $refused_target, 'update', allow_parent_vcs_checkout: true ) );
			self::assertSame( FailureReason::TARGET_IS_WORKING_COPY, $refused_target->last_reason );
			self::assertNotContains( 'execute', $refused_target->events );
		} finally {
			if ( is_file( $root . '/wp-content/plugins/example/.git' ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove test-owned fixture file.
				unlink( $root . '/wp-content/plugins/example/.git' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove test-owned fixture directories.
			rmdir( $root . '/wp-content/plugins/example' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove test-owned fixture directories.
			rmdir( $root . '/wp-content/plugins' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove test-owned fixture directories.
			rmdir( $root . '/wp-content' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove test-owned fixture directories.
			rmdir( $root . '/.git' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove test-owned fixture directories.
			rmdir( $root );
		}
	}

	public function test_downgrade_is_blocked_before_mutation(): void {
		$host                   = new ParityAdmittedHost();
		$host->artifact_version = '0.9.0';

		$outcome = $this->deploy( $host, 'update' );

		self::assertSame( Outcome::DOWNGRADE_BLOCKED, $outcome );
		self::assertNotContains( 'mutation', $host->events );
		self::assertNotContains( 'execute', $host->events );
		self::assertContains( 'finish:downgrade_blocked', $host->events );
	}

	public function test_policy_failure_is_projected_before_artifact_acquisition(): void {
		$host                 = new ParityAdmittedHost();
		$host->policy_failure = Outcome::POLICY_BLOCKED;

		$outcome = $this->deploy( $host, 'update' );

		self::assertSame( Outcome::POLICY_BLOCKED, $outcome );
		self::assertNotContains( 'acquire', $host->events );
		self::assertNotContains( 'mutation', $host->events );
		self::assertNotContains( 'execute', $host->events );
		self::assertContains( 'finish:policy_blocked', $host->events );
	}

	public function test_mutation_start_durability_failure_prevents_core_execution_and_preserves_ambiguity(): void {
		$host                         = new ParityAdmittedHost();
		$host->mutation_start_failure = true;

		try {
			$this->deploy( $host, 'update' );
			self::fail( 'Durability uncertainty at the mutation fence must escape the package runner.' );
		} catch ( BranchFailure $failure ) {
			self::assertTrue( $failure->ambiguous );
			self::assertSame( FailureReason::DURABILITY_UNCERTAIN, $failure->reason );
			self::assertSame( 'Unable to persist the mutation fence.', $failure->getMessage() );
		}

		self::assertContains( 'mutation', $host->events );
		self::assertNotContains( 'execute', $host->events );
		self::assertFalse( $this->contains_prefix( $host->events, 'finish:' ) );
	}

	public function test_successful_install_uses_durable_adoption_after_verified_mutation(): void {
		$host           = new ParityAdmittedHost();
		$host->baseline = null;

		$outcome = $this->deploy( $host, 'install' );

		self::assertSame( Outcome::DEPLOYED, $outcome );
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

		$outcome = $this->deploy( $host, 'update' );

		// Verified deployments stay deployed even when post-swap archive cleanup fails; cleanup_failed is surfaced separately.
		self::assertSame( Outcome::DEPLOYED, $outcome );
		self::assertTrue( $host->last_cleanup_failed );
		self::assertContains( 'mutation', $host->events );
		self::assertContains( 'execute', $host->events );
		self::assertContains( 'finish:deployed', $host->events );
	}

	private function deploy( ParityAdmittedHost $host, string $operation, bool $allow_parent_vcs_checkout = true ): Outcome|string {
		$target   = new BranchTarget(
			'plugin',
			'example',
			$operation,
			null,
			'update' === $operation ? 'example/example.php' : null,
			null,
			null,
			false,
			$allow_parent_vcs_checkout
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
			return $runner->run( $target, $host );
		} finally {
			$host->cleanup_fixture_dir();
		}
	}

	/** @param list<string> $events */
	private function contains_prefix( array $events, string $prefix ): bool {
		foreach ( $events as $event ) {
			if ( str_starts_with( $event, $prefix ) ) {
				return true;
			}
		}
		return false;
	}
}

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
	public ?string $target_root         = null;
	public bool $locked                 = false;
	public ?FailureReason $last_reason  = null;
	public bool $last_cleanup_failed    = false;
	/** @var null|\Closure():void */
	public ?\Closure $on_preflight = null;
	private ?string $archive_dir   = null;
	private ?string $archive_path  = null;

	public function acquire_archive(): PreparedArchive {
		$this->events[] = 'acquire';
		$dir            = sys_get_temp_dir() . '/ran-parity-artifact-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated per-run archive directory.
		mkdir( $dir, 0700, true );
		$source = $dir . '/source.zip';
		$zip    = new \ZipArchive();
		$zip->open( $source, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		$zip->addFromString( 'example/example.php', "<?php\n/*\nPlugin Name: Example\nVersion: {$this->artifact_version}\n*/\n" );
		$zip->close();
		$staging = $dir . '/staging';
		$target  = new BranchTarget( 'plugin', 'example', 'update', null, 'example/example.php' );
		$archive = PreparedArchive::download_and_validate(
			str_repeat( 'a', 40 ),
			static function ( string $destination, int $maximum_artifact_bytes ) use ( $source ): void {
				if ( $maximum_artifact_bytes < 1 || ! copy( $source, $destination ) ) {
					throw new RuntimeException( 'Could not copy parity archive.' );
				}
			},
			$target,
			$staging,
			1048576
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove temporary source fixture once staged.
		unlink( $source );
		$this->archive_dir  = $staging;
		$this->archive_path = $archive->get_path();
		return $archive;
	}

	public function make_archive_cleanup_fail(): void {
		if ( is_string( $this->archive_dir ) && is_dir( $this->archive_dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Make parent non-writable so unlink fails cleanly in cleanup().
			chmod( $this->archive_dir, 0500 );
		}
	}

	public function cleanup_fixture_dir(): void {
		if ( is_string( $this->archive_dir ) && is_dir( $this->archive_dir ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore permissions before test cleanup.
			chmod( $this->archive_dir, 0700 );
			if ( is_string( $this->archive_path ) && is_file( $this->archive_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Clean up test-owned fixture archive.
				unlink( $this->archive_path );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up test-owned fixture directory.
			rmdir( $this->archive_dir );
			$parent = dirname( $this->archive_dir );
			if ( is_dir( $parent ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Clean up test-owned parent directory.
				rmdir( $parent );
			}
		}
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
