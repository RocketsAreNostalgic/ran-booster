<?php
/**
 * Unit tests for unregistered managed package discovery and State B unlink recovery.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\PackageRemoval;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RAN\AdoptionIdentity;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Deployment\DeploymentPolicy;
use RAN\Deployment\DeploymentRequest;
use RAN\Package;
use RAN\PackageRemoval\PackageRemovalGateway;
use RAN\PackageRemoval\PackageRemovalService;
use RAN\Storage\AbstractPackageRepository;
use RAN\Storage\Database;
use RAN\Storage\PackageMutationResult;
use RAN\Storage\PackageStorageOperation;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\Tests\Support\AssertsExceptions;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

/**
 * Refs #1181. Unregistered (damaged or deleted) managed package discovery and State B unlink recovery.
 */
final class UnregisteredManagedPackageRecoveryTest extends TestCase {
	use AssertsExceptions;

	private bool $had_wpdb = false;
	private mixed $previous_database;
	private AttemptRepositoryDatabase $db;
	private DeploymentAttemptRepository $attempts;

	#[Before]
	protected function set_up(): void {
		$this->had_wpdb          = array_key_exists( 'wpdb', $GLOBALS );
		$this->previous_database = $this->had_wpdb ? $GLOBALS['wpdb'] : null;
		$this->db                = new AttemptRepositoryDatabase();
		$this->set_wpdb( $this->db );
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$this->attempts = new DeploymentAttemptRepository( $this->db, 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
	}

	#[After]
	protected function tear_down(): void {
		if ( $this->had_wpdb ) {
			$this->set_wpdb( $this->previous_database );
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_package_mutation_guard_multisite'] );
	}

	#[TestWith( array( 'plugin', 'broken-plugin/broken-plugin.php', 1 ), 'plugin' )]
	#[TestWith( array( 'theme', 'broken-theme', 2 ), 'theme' )]
	public function test_unavailable_managed_records_returns_only_unregistered_rows_across_providers_and_sources( string $type, string $unregistered_id, int $package_type ): void {
		$healthy_id      = 'plugin' === $type ? 'healthy-plugin/healthy-plugin.php' : 'healthy-theme';
		$second_id       = 'plugin' === $type ? 'deleted-bb/deleted-bb.php' : 'deleted-bb-theme';
		$broken_token    = AdoptionIdentity::create( 'gh', 'R_broken' );
		$duplicate_token = AdoptionIdentity::create( 'gh', 'R_broken_dup' );
		$deleted_token   = AdoptionIdentity::create( 'bb', 'R_deleted' );
		$row             = static fn ( string $package, string $repository, string $provider, string $source, ?string $credential_id = null, ?string $token = null ): object => (object) array_filter(
			array_combine( array( 'package', 'repository', 'provider', 'source', 'credential_id', 'adoption_token' ), array( $package, $repository, $provider, $source, $credential_id, $token ) ),
			static fn ( mixed $value ): bool => null !== $value
		);
		$fake_wpdb       = new class( array(
			$row( $healthy_id, 'org/healthy', 'gh', 'branch' ),
			$row( $unregistered_id, 'org/broken', 'gh', 'release_asset', 'cred_1', $broken_token ),
			$row( $unregistered_id, 'org/broken-duplicate', 'gh', 'release_asset', 'cred_dup', $duplicate_token ),
			$row( $second_id, 'team/deleted-bb', 'bb', 'branch', '', $deleted_token ),
		) ) extends \wpdb {
			public int $write_calls = 0;

			/** @param list<object> $fixture_rows */
			public function __construct( private array $fixture_rows ) {}
			public function query( $query ): int {
				unset( $query );
				++$this->write_calls;
				return 0;
			}
			/** @return list<object> */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				return $this->fixture_rows;
			}
		};
		$this->set_wpdb( $fake_wpdb );
		$repository = new class( $this->createStub( Database::class ), $package_type, $healthy_id ) extends AbstractPackageRepository {
			public function __construct( Database $database, private int $type_code, private string $registered_identifier ) {
				parent::__construct( $database );
			}
			protected function package_type(): int {
				return $this->type_code;
			}
			protected function package_exists( string $identifier ): bool {
				return $identifier === $this->registered_identifier;
			}
			protected function package_from_installation( string $identifier ): Package {
				unset( $identifier );
				throw new \LogicException( 'Unavailable discovery must never hydrate packages.' );
			}
			protected function not_found_exception(): \Throwable {
				return new RuntimeException( 'Not found.' );
			}
		};

		self::assertSame(
			array(
				array_combine( array( 'identifier', 'repository', 'provider', 'source' ), array( $unregistered_id, 'org/broken', 'gh', 'release_asset' ) ),
				array_combine( array( 'identifier', 'repository', 'provider', 'source' ), array( $second_id, 'team/deleted-bb', 'bb', 'branch' ) ),
			),
			$repository->unavailable_managed_records()
		);
		self::assertSame(
			array(
				array_combine( array( 'identifier', 'slug', 'provider', 'credential_id', 'adoption_token' ), array( $unregistered_id, 'plugin' === $type ? 'broken-plugin' : 'broken-theme', 'gh', 'cred_1', $broken_token ) ),
				array_combine( array( 'identifier', 'slug', 'provider', 'credential_id', 'adoption_token' ), array( $second_id, 'plugin' === $type ? 'deleted-bb' : 'deleted-bb-theme', 'bb', null, $deleted_token ) ),
			),
			$repository->unavailable_managed_adoption_records()
		);
		self::assertSame( 0, $fake_wpdb->write_calls );
	}

	#[TestWith( array( 'plugin', 'broken-plugin/broken-plugin.php', true, false ), 'plugin-absent' )]
	#[TestWith( array( 'plugin', 'broken-plugin/broken-plugin.php', false, false ), 'plugin-on-disk' )]
	#[TestWith( array( 'plugin', 'broken-plugin/broken-plugin.php', false, true ), 'plugin-unverified-postcondition' )]
	#[TestWith( array( 'theme', 'broken-theme', true, false ), 'theme-absent' )]
	#[TestWith( array( 'theme', 'broken-theme', false, false ), 'theme-on-disk' )]
	#[TestWith( array( 'theme', 'broken-theme', false, true ), 'theme-unverified-postcondition' )]
	public function test_unregistered_confirmation_and_unlink_never_delete_files_and_report_disk_state( string $type, string $identifier, bool $absent_on_disk, bool $postcondition_throws ): void {
		$record                            = $this->recovery_record( $type, $identifier );
		$state                             = (object) array( 'unlinked' => false );
		[$plugins, $themes, $repo, $other] = $this->mock_repositories( $type, $identifier, $record, expect_once: true );
		$repo->expects( self::once() )->method( 'recover_unlink' )
			->with( $identifier, $record['adoption_token'], $record['digest'], self::isCallable() )
			->willReturnCallback(
				static function ( string $target, string $token, string $digest, callable $guard ) use ( $state ): PackageMutationResult {
					unset( $target, $token, $digest );
					$guard();
					$state->unlinked = true;
					return PackageMutationResult::changed( PackageStorageOperation::DELETE );
				}
			);
		$other->expects( self::never() )->method( 'recover_unlink' );

		$gateway = $this->unregistered_gateway( $type );
		$gateway->method( 'deletion_postcondition' )->with( $type, $identifier, true )->willReturnCallback(
			static fn (): \Closure => $postcondition_throws ? throw new RuntimeException( 'Root is a symlink.' ) : static fn (): bool => $absent_on_disk
		);
		$gateway->expects( self::once() )->method( 'invalidate_native_target' )->with( $type, $identifier );

		$service = new PackageRemovalService( $plugins, $themes, $gateway, $this->attempts, new WordPressUpdaterLock() );
		self::assertSame( $record + array( 'folder_absent' => $absent_on_disk ), $service->unregistered_recovery_confirmation( $type, $identifier ) );
		self::assertFalse( $state->unlinked );
		self::assertSame( $absent_on_disk, $service->recover_unregistered( $type, $identifier, $record['adoption_token'], $record['digest'] ) );
		self::assertTrue( $state->unlinked );
		self::assertArrayNotHasKey( 'auto_updater.lock', $this->db->option_rows );
	}

	#[TestWith( array( 'plugin', 'broken-plugin/broken-plugin.php' ), 'plugin' )]
	#[TestWith( array( 'theme', 'broken-theme' ), 'theme' )]
	public function test_unresolved_attempts_and_occupied_lock_refuse_unregistered_recovery( string $type, string $identifier ): void {
		$record                    = $this->recovery_record( $type, $identifier );
		[$plugins, $themes, $repo] = $this->mock_repositories( $type, $identifier, $record, expect_once: false );
		$repo->expects( self::never() )->method( 'recover_unlink' );
		$service = new PackageRemovalService( $plugins, $themes, $this->unregistered_gateway( $type ), $this->attempts, new WordPressUpdaterLock() );

		// 1. Active deployment attempt blocks confirmation.
		$request        = new DeploymentRequest( 'org/broken', null, false, 'main', 'broken', null, DeploymentPolicy::MANUAL, 1, installed_identifier: $identifier, adoption_token: $record['adoption_token'] );
		$this->db->rows = array(
			array_combine(
				array( 'id', 'correlation_id', 'source', 'operation', 'package_type', 'package_slug', 'package_source', 'package_source_revision', 'provider', 'provider_repository_id', 'requested_ref', 'state', 'mutation_started_at', 'request_json', 'created_at' ),
				array( 1, str_repeat( 'c', 32 ), 'manual', 'update', $type, 'broken', 'branch', 1, 'gh', 'repo-42', 'main', 'running', '2026-11-23 00:00:00', $request->to_json(), '2026-11-23 00:00:00' )
			) + array_fill_keys( array( 'resolved_ref', 'delivery_id', 'delivery_digest', 'outcome_code', 'finished_at', 'resolved_at', 'resolved_by' ), null ),
		);
		self::assert_throws( RuntimeException::class, static fn (): array => $service->unregistered_recovery_confirmation( $type, $identifier ), 'Active deployment attempt must refuse confirmation.', 'Unresolved deployment work prevents recovery.' );
		$this->db->rows = array();

		// 2. Live or malformed auto_updater.lock refuses unlink without reclaiming it.
		foreach ( array( 'malformed', (string) ( time() + 600 ) ) as $held ) {
			$this->db->option_rows['auto_updater.lock'] = $held;
			self::assert_throws( RuntimeException::class, static fn (): bool => $service->recover_unregistered( $type, $identifier, $record['adoption_token'], $record['digest'] ), 'Live or malformed updater lock must refuse unregistered unlink without reclaiming.', 'The updater lock requires recovery before continuing.' );
			self::assertSame( $held, $this->db->option_rows['auto_updater.lock'] );
		}
		unset( $this->db->option_rows['auto_updater.lock'] );

		// 3. Registered target is refused as not unregistered.
		$registered_gateway = $this->createStub( PackageRemovalGateway::class );
		$registered_gateway->method( 'installed_targets' )->willReturn( array( $identifier => 'Healthy Now' ) );
		$registered_service = new PackageRemovalService( $plugins, $themes, $registered_gateway, $this->attempts, new WordPressUpdaterLock() );
		self::assert_throws( RuntimeException::class, static fn (): array => $registered_service->unregistered_recovery_confirmation( $type, $identifier ), 'Registered package must not use unregistered recovery.', 'The package is registered in WordPress.' );
	}

	private function set_wpdb( mixed $database ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled test-only database boundary.
		$GLOBALS['wpdb'] = $database;
	}

	/**
	 * @param array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} $record
	 * @return array{PluginRepository&MockObject, ThemeRepository&MockObject, (PluginRepository|ThemeRepository)&MockObject, (PluginRepository|ThemeRepository)&MockObject}
	 */
	private function mock_repositories( string $type, string $identifier, array $record, bool $expect_once ): array {
		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		$repo    = 'plugin' === $type ? $plugins : $themes;
		$other   = 'plugin' === $type ? $themes : $plugins;
		( $expect_once ? $repo->expects( self::once() ) : $repo )->method( 'recovery_record' )->with( $identifier )->willReturn( $record );
		return array( $plugins, $themes, $repo, $other );
	}

	/** @return PackageRemovalGateway&MockObject */
	private function unregistered_gateway( string $type ): PackageRemovalGateway {
		$gateway = $this->createMock( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->with( $type )->willReturn( array() );
		$gateway->expects( self::never() )->method( 'delete_plugin' );
		$gateway->expects( self::never() )->method( 'delete_theme' );
		return $gateway;
	}

	/** @return array{id:string,package:string,type:int,adoption_token:string,source:string,digest:string} */
	private function recovery_record( string $type, string $identifier ): array {
		return array(
			'id'             => '42',
			'package'        => $identifier,
			'type'           => 'plugin' === $type ? 1 : 2,
			'adoption_token' => 'gh:repo-42:11111111-1111-4111-8111-111111111111',
			'source'         => 'release_asset',
			'digest'         => str_repeat( 'd', 64 ),
		);
	}
}
