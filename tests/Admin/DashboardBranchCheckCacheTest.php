<?php
/**
 * Tests for the cached Branch check result on the Dashboard and the lock owner it names.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\PackageAdminController;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\Settings\PublicRepositoryLookupProfileStore;
use RAN\Deployment\RepositoryBranchCheckEvidenceStore;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\WordPress\WordPressUpdaterLock;
use RAN\Dashboard;
use RAN\AbstractPackage;
use RAN\PackageSource;
use ReflectionMethod;
use ReflectionProperty;

final class DashboardBranchCheckCacheTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	/** @var array<string, mixed> */
	private array $previous_get;
	private mixed $previous_database;

	#[Before]
	protected function isolate_request(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the test request before exercising the real nonce-checked route.
		$this->previous_get      = $_GET;
		$this->previous_database = $GLOBALS['wpdb'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The real updater lock reads its row through this isolated fake.
		$GLOBALS['wpdb'] = new AttemptRepositoryDatabase();
		$GLOBALS['ran_booster_test_capabilities']['manage_options'] = true;
		$GLOBALS['ran_booster_dashboard_test_transients']           = array();
		WordPressUpdaterLock::take_refusal();
	}

	#[After]
	protected function restore_request(): void {
		WordPressUpdaterLock::take_refusal();
		$_GET = $this->previous_get;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced above.
		$GLOBALS['wpdb'] = $this->previous_database;
		unset( $GLOBALS['ran_booster_dashboard_test_transient_write_failure'], $GLOBALS['ran_booster_dashboard_test_transients'] );
		unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_capability_checks'] );
	}

	/** @return list<array{bool, string}> */
	public static function cache_write_provider(): array {
		return array(
			array( false, 'branch_unavailable' ),
			array( false, 'branch_redirected' ),
			array( false, 'credential_rejected' ),
			array( false, 'credential_expired' ),
			array( false, 'credential_unavailable' ),
			array( false, 'access_denied' ),
			array( false, 'not_found_or_no_access' ),
			array( false, 'repository_changed' ),
			array( false, 'rate_limited' ),
			array( false, 'provider_unreachable' ),
			array( true, 'branch_unavailable' ),
			array( true, 'branch_redirected' ),
			array( true, 'credential_rejected' ),
		);
	}

	#[DataProvider( 'cache_write_provider' )]
	public function test_cache_misses_and_failed_writes_require_fresh_verification( bool $write_failure, string $outcome ): void {
		$GLOBALS['ran_booster_dashboard_test_transient_write_failure'] = $write_failure;
		$checks = 0;
		$lock   = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturnCallback(
			static function () use ( &$checks ): string {
				++$checks;
				throw new \RuntimeException( 'Controlled verifier lock failure.' );
			}
		);
		list( $dashboard, $package ) = $this->branch_check_dashboard( $lock );
		$check                       = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		$replayed                    = new ReflectionProperty( Dashboard::class, 'repository_branch_check_replayed' );
		$replayed_at                 = new ReflectionProperty( Dashboard::class, 'repository_branch_check_replayed_at' );

		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertFalse( $replayed->getValue( $dashboard ) );
		self::assertNull( $replayed_at->getValue( $dashboard ) );
		self::assertSame( 1, $checks );
		self::assertCount( $write_failure ? 0 : 1, $GLOBALS['ran_booster_dashboard_test_transients'] );
		$GLOBALS['ran_booster_dashboard_test_transients'] = array();
		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertFalse( $replayed->getValue( $dashboard ) );
		self::assertNull( $replayed_at->getValue( $dashboard ) );
		self::assertSame( 2, $checks, 'A cache miss must enter fresh verification even when writing its previous result failed.' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reconstruct the cache key from the fixture nonce already verified by the production route.
		$marker = 'ran_booster_branch_check_' . hash( 'sha256', \RAN\get_current_user_id() . "\0" . PackageAdminController::repository_branch_check_action( $package, 'plugin' ) . "\0" . $_GET['_ran_booster_repository_branch_nonce'] . "\0" . $_GET['ran_booster_repository_branch_check'] . "\0current-access" );
		$GLOBALS['ran_booster_dashboard_test_transients'][ $marker ] = array(
			'outcome'    => $outcome,
			'checked_at' => '2026-12-04T10:00:00Z',
		);
		self::assertSame( $outcome, $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertTrue( $replayed->getValue( $dashboard ), 'A cached transient hit must be marked as a replay.' );
		self::assertSame( '2026-12-04T10:00:00Z', $replayed_at->getValue( $dashboard ) );
		self::assertSame( 2, $checks, 'A cached failure must not trigger another verification.' );
		$GLOBALS['ran_booster_dashboard_test_transients'][ $marker ] = $outcome;
		self::assertSame( $outcome, $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertTrue( $replayed->getValue( $dashboard ), 'A legacy string transient hit must also be marked as a replay.' );
		self::assertNull( $replayed_at->getValue( $dashboard ) );
		$GLOBALS['ran_booster_dashboard_test_transients'][ $marker ] = 'verified';
		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertFalse( $replayed->getValue( $dashboard ) );
		self::assertNull( $replayed_at->getValue( $dashboard ) );
		self::assertSame( 3, $checks, 'Cached verified without stored evidence must not suppress fresh verification.' );
	}

	public function test_a_throwing_activity_listener_runs_after_the_result_is_saved_and_logged(): void {
		$connection               = new \RAN\Tests\Activity\ActivityConnection();
		$connection->read_results = array(
			array(
				(object) array(
					'correlation'      => str_repeat( 'a', 32 ),
					'operation'        => 'branch.check',
					'provider'         => 'gh',
					'subject_type'     => 'plugin',
					'subject_identity' => 'example/example.php',
					'status'           => 'failed',
					'stage'            => '',
					'reason'           => 'unable_to_check',
					'actor'            => '1',
					'started_at'       => '2026-12-03 10:00:00',
					'completed_at'     => \RAN\Tests\Activity\ActivityConnection::WRITTEN,
					'facts'            => '[]',
					'provenance'       => 'core',
				),
			),
		);
		$activity                 = new \RAN\Activity\ActivityStore( $connection, 'test_activity' );
		$lock                     = $this->createStub( WordPressUpdaterLock::class );
		// An outcome stored while the check runs, then a check that cannot finish.
		$lock->method( 'acquire' )->willReturnCallback(
			static function () use ( $activity ): string {
				self::assertTrue( $activity->complete( 1, 'failed', 'unable_to_check' ) );
				throw new \RuntimeException( 'Controlled verifier lock failure.' );
			}
		);
		$heard = new \ArrayObject();
		$GLOBALS['ran_booster_activity_listeners']['ran_booster_activity_recorded'] = static function ( array $record ) use ( $heard ): void {
			$heard->append( $record['operation'] . ' ' . $record['reason'] . ' ' . count( $GLOBALS['ran_booster_dashboard_test_transients'] ) );
			throw new \DomainException( 'Listener failure.' );
		};
		list( $dashboard, $package ) = $this->branch_check_dashboard( $lock );
		$this->start_log_capture();
		$thrown = null;
		try {
			( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );
		} catch ( \DomainException $exception ) {
			$thrown = $exception;
		} finally {
			$lines = $this->captured_log_lines();
			$this->stop_log_capture();
			unset( $GLOBALS['ran_booster_activity_listeners'] );
		}

		// The listener ran once the one-time result was saved and the completion line logged, and its exception
		// reached the caller rather than turning into another unable_to_check.
		self::assertInstanceOf( \DomainException::class, $thrown );
		self::assertSame( array( 'branch.check unable_to_check 1' ), $heard->getArrayCopy() );
		$cached_values = array_values( $GLOBALS['ran_booster_dashboard_test_transients'] );
		self::assertCount( 1, $cached_values );
		self::assertIsArray( $cached_values[0] );
		self::assertSame( 'unable_to_check', $cached_values[0]['outcome'] ?? null );
		self::assertNotNull( RepositoryBranchCheckEvidenceStore::utc_timestamp( is_string( $cached_values[0]['checked_at'] ?? null ) ? $cached_values[0]['checked_at'] : null ) );
		self::assertCount( 1, array_filter( $lines, static fn ( string $line ): bool => str_contains( $line, 'repository branch check completed' ) ) );
	}

	public function test_only_a_check_the_lock_refused_names_the_refusing_booster_owner(): void {
		$token = ( new WordPressUpdaterLock() )->acquire();
		$owner = new ReflectionProperty( Dashboard::class, 'updater_lock_owner' );
		$check = new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' );
		// A refusal left over from earlier in the request, then a check that never takes the lock: no one is named.
		self::assertTrue( ( new WordPressUpdaterLock() )->is_occupied() );
		list( $dashboard, $package ) = $this->branch_check_dashboard( new WordPressUpdaterLock(), PackageSource::RELEASE_ASSET );
		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertNull( $owner->getValue( $dashboard ) );
		list( $dashboard, $package ) = $this->branch_check_dashboard( new WordPressUpdaterLock() );
		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertSame( $token, $owner->getValue( $dashboard )['token'] ?? null );
		// The cached result on reload names no owner: nothing was refused in that request.
		$owner->setValue( $dashboard, null );
		self::assertSame( 'unable_to_check', $check->invoke( $dashboard, $package, 'plugin' ) );
		self::assertNull( $owner->getValue( $dashboard ) );
	}

	public function test_fresh_check_transient_does_not_borrow_a_newer_concurrent_store_timestamp(): void {
		$lock = $this->createStub( WordPressUpdaterLock::class );
		$lock->method( 'acquire' )->willReturnCallback(
			static function (): string {
				throw new \RuntimeException( 'Controlled verifier lock failure.' );
			}
		);
		$evidence = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
		$evidence->method( 'profile_fingerprint_for' )->willReturn( 'current-access' );
		$evidence->method( 'last_recorded_checked_at' )->willReturn( null );
		$evidence->method( 'find' )->willReturn(
			array(
				'outcome'    => 'unable_to_check',
				'checked_at' => '2099-01-01T00:00:00Z',
			)
		);
		list( $dashboard, $package ) = $this->branch_check_dashboard( $lock, evidence: $evidence );

		$outcome = ( new ReflectionMethod( Dashboard::class, 'requested_package_repository_branch_check' ) )->invoke( $dashboard, $package, 'plugin' );
		self::assertSame( 'unable_to_check', $outcome );
		$cached = array_values( $GLOBALS['ran_booster_dashboard_test_transients'] );
		self::assertCount( 1, $cached );
		self::assertIsArray( $cached[0] );
		self::assertNotSame( '2099-01-01T00:00:00Z', $cached[0]['checked_at'] ?? null );
	}

	/** @return array{Dashboard, AbstractPackage} */
	private function branch_check_dashboard( WordPressUpdaterLock $lock, PackageSource $source = PackageSource::BRANCH, ?RepositoryBranchCheckEvidenceStore $evidence = null ): array {
		$package = $this->createStub( AbstractPackage::class );
		$package->method( 'get_identifier' )->willReturn( 'example/example.php' );
		$package->method( 'get_adoption_token' )->willReturn( 'gh:repo-42:11111111-1111-4111-8111-111111111111' );
		$package->method( 'get_source' )->willReturn( $source );
		$package->method( 'get_source_revision' )->willReturn( 1 );
		if ( null === $evidence ) {
			$evidence = $this->createStub( RepositoryBranchCheckEvidenceStore::class );
			$evidence->method( 'profile_fingerprint_for' )->willReturn( 'current-access' );
			$evidence->method( 'find' )->willReturn( null );
		}
		$profiles = $this->createStub( PublicRepositoryLookupProfileStore::class );
		$profiles->method( 'get' )->willReturn( null );
		$presenter = new ProviderSettingsPresenter(
			new \RAN\RepositoryProvider\ProviderRegistry(),
			$this->createStub( \RAN\Secrets\SecretsFile::class ),
			new \RAN\Storage\CredentialUsageReader(),
			$profiles,
			branch_check_evidence: $evidence,
			branch_check_lock: $lock
		);
		$dashboard = new Dashboard(
			$this->createStub( \RAN\Storage\Database::class ),
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Booster::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			$presenter,
			new \RAN\Troubleshooting\TroubleshootingService(
				new \RAN\Troubleshooting\LocalTroubleshootingService( $this->createStub( \RAN\Secrets\SecretsFile::class ) ),
				new \RAN\RepositoryProvider\ProviderRegistry()
			)
		);
		$_GET      = array(
			'ran_booster_repository_branch_check'  => '1',
			'_ran_booster_repository_branch_nonce' => \RAN\wp_create_nonce( PackageAdminController::repository_branch_check_action( $package, 'plugin' ) ),
		);

		return array( $dashboard, $package );
	}
}
