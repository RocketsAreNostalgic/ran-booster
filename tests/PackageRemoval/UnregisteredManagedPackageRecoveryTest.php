<?php

declare(strict_types=1);

namespace RAN\Tests\PackageRemoval;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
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
use RAN\WordPress\WordPressUpdaterLock;

require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once dirname( __DIR__ ) . '/Deployment/PackageMutationGuardWordPressFunctions.php';

/**
 * Refs #1181. Unregistered (damaged or deleted) managed package discovery and State B unlink recovery.
 */
final class UnregisteredManagedPackageRecoveryTest extends TestCase {
	private bool $had_wpdb = false;
	private mixed $previous_database;
	private AttemptRepositoryDatabase $db;
	private DeploymentAttemptRepository $attempts;

	#[Before]
	protected function set_up(): void {
		$this->had_wpdb          = array_key_exists( 'wpdb', $GLOBALS );
		$this->previous_database = $this->had_wpdb ? $GLOBALS['wpdb'] : null;
		$this->db                = new AttemptRepositoryDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test database for lock and attempts.
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['ran_booster_package_mutation_guard_file_mods'] = true;
		$GLOBALS['ran_booster_package_mutation_guard_multisite'] = false;
		$this->attempts = new DeploymentAttemptRepository( $this->db, 'wp_ran_booster_attempts', database_lifecycle: $this->createStub( Database::class ) );
	}

	#[After]
	protected function tear_down(): void {
		if ( $this->had_wpdb ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore prior test database global.
			$GLOBALS['wpdb'] = $this->previous_database;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		unset( $GLOBALS['ran_booster_package_mutation_guard_file_mods'], $GLOBALS['ran_booster_package_mutation_guard_multisite'] );
	}

	/** @return iterable<string, array{string, string, int}> */
	public static function package_type_provider(): iterable {
		yield 'plugin' => array( 'plugin', 'broken-plugin/broken-plugin.php', 1 );
		yield 'theme' => array( 'theme', 'broken-theme', 2 );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_unavailable_managed_records_returns_only_unregistered_rows_across_providers_and_sources( string $type, string $unregistered_id, int $package_type ): void {
		$healthy_id      = 'plugin' === $type ? 'healthy-plugin/healthy-plugin.php' : 'healthy-theme';
		$second_id       = 'plugin' === $type ? 'deleted-bb/deleted-bb.php' : 'deleted-bb-theme';
		$broken_token    = AdoptionIdentity::create( 'gh', 'R_broken' );
		$duplicate_token = AdoptionIdentity::create( 'gh', 'R_broken_dup' );
		$deleted_token   = AdoptionIdentity::create( 'bb', 'R_deleted' );
		$fake_wpdb       = new class( array(
			(object) array(
				'package'    => $healthy_id,
				'repository' => 'org/healthy',
				'provider'   => 'gh',
				'source'     => 'branch',
			),
			(object) array(
				'package'        => $unregistered_id,
				'repository'     => 'org/broken',
				'provider'       => 'gh',
				'source'         => 'release_asset',
				'credential_id'  => 'cred_1',
				'adoption_token' => $broken_token,
			),
			(object) array(
				'package'        => $unregistered_id,
				'repository'     => 'org/broken-duplicate',
				'provider'       => 'gh',
				'source'         => 'release_asset',
				'credential_id'  => 'cred_dup',
				'adoption_token' => $duplicate_token,
			),
			(object) array(
				'package'        => $second_id,
				'repository'     => 'team/deleted-bb',
				'provider'       => 'bb',
				'source'         => 'branch',
				'credential_id'  => '',
				'adoption_token' => $deleted_token,
			),
		) ) extends \wpdb {
			public int $write_calls = 0;

			/** @param list<object> $fixture_rows */
			public function __construct( private array $fixture_rows ) {
			}

			/** @param string $query */
			public function query( $query ): int {
				unset( $query );
				++$this->write_calls;
				return 0;
			}

			/**
			 * @param string|null $query
			 * @param string      $output
			 * @return list<object>
			 */
			public function get_results( $query = null, $output = 'OBJECT' ): array {
				unset( $query, $output );
				return $this->fixture_rows;
			}
		};
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled storage fixture for unavailable_managed_records().
		$GLOBALS['wpdb'] = $fake_wpdb;
		$repository      = new class( $this->createStub( Database::class ), $package_type, $healthy_id ) extends AbstractPackageRepository {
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
				return new \RuntimeException( 'Not found.' );
			}
		};

		self::assertSame(
			array(
				array(
					'identifier' => $unregistered_id,
					'repository' => 'org/broken',
					'provider'   => 'gh',
					'source'     => 'release_asset',
				),
				array(
					'identifier' => $second_id,
					'repository' => 'team/deleted-bb',
					'provider'   => 'bb',
					'source'     => 'branch',
				),
			),
			$repository->unavailable_managed_records()
		);
		self::assertSame(
			array(
				array(
					'identifier'     => $unregistered_id,
					'slug'           => 'plugin' === $type ? 'broken-plugin' : 'broken-theme',
					'provider'       => 'gh',
					'credential_id'  => 'cred_1',
					'adoption_token' => $broken_token,
				),
				array(
					'identifier'     => $second_id,
					'slug'           => 'plugin' === $type ? 'deleted-bb' : 'deleted-bb-theme',
					'provider'       => 'bb',
					'credential_id'  => null,
					'adoption_token' => $deleted_token,
				),
			),
			$repository->unavailable_managed_adoption_records()
		);
		self::assertSame( 0, $fake_wpdb->write_calls );
	}

	/** @return iterable<string, array{string, string, bool, bool}> */
	public static function disk_state_provider(): iterable {
		foreach ( array(
			'plugin' => 'broken-plugin/broken-plugin.php',
			'theme'  => 'broken-theme',
		) as $type => $identifier ) {
			yield $type . '-absent' => array( $type, $identifier, true, false );
			yield $type . '-on-disk' => array( $type, $identifier, false, false );
			yield $type . '-unverified-postcondition' => array( $type, $identifier, false, true );
		}
	}

	#[DataProvider( 'disk_state_provider' )]
	public function test_unregistered_confirmation_and_unlink_never_delete_files_and_report_disk_state( string $type, string $identifier, bool $absent_on_disk, bool $postcondition_throws ): void {
		$record  = $this->recovery_record( $type, $identifier );
		$tracker = new class() {
			public bool $unlinked = false;
		};
		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		$repo    = 'plugin' === $type ? $plugins : $themes;
		$other   = 'plugin' === $type ? $themes : $plugins;
		$repo->expects( self::once() )->method( 'recovery_record' )->with( $identifier )->willReturn( $record );
		$repo->expects( self::once() )->method( 'recover_unlink' )
			->with( $identifier, $record['adoption_token'], $record['digest'], self::isCallable() )
			->willReturnCallback(
				static function ( string $target, string $token, string $digest, callable $guard ) use ( $tracker ): PackageMutationResult {
					unset( $target, $token, $digest );
					$guard();
					$tracker->unlinked = true;
					return PackageMutationResult::changed( PackageStorageOperation::DELETE );
				}
			);
		$other->expects( self::never() )->method( 'recover_unlink' );

		$gateway = $this->createMock( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->with( $type )->willReturn( array() );
		$gateway->method( 'deletion_postcondition' )->with( $type, $identifier, true )->willReturnCallback(
			static function () use ( $absent_on_disk, $postcondition_throws ): \Closure {
				if ( $postcondition_throws ) {
					throw new \RuntimeException( 'Root is a symlink.' );
				}
				return static fn (): bool => $absent_on_disk;
			}
		);
		$gateway->expects( self::once() )->method( 'invalidate_native_target' )->with( $type, $identifier );
		$gateway->expects( self::never() )->method( 'delete_plugin' );
		$gateway->expects( self::never() )->method( 'delete_theme' );

		$service      = new PackageRemovalService( $plugins, $themes, $gateway, $this->attempts, new WordPressUpdaterLock() );
		$confirmation = $service->unregistered_recovery_confirmation( $type, $identifier );

		self::assertSame( $record + array( 'folder_absent' => $absent_on_disk ), $confirmation );
		self::assertFalse( $tracker->unlinked );

		$result = $service->recover_unregistered( $type, $identifier, $record['adoption_token'], $record['digest'] );

		self::assertSame( $absent_on_disk, $result );
		self::assertTrue( $tracker->unlinked );
		self::assertArrayNotHasKey( 'auto_updater.lock', $this->db->option_rows );
	}

	#[DataProvider( 'package_type_provider' )]
	public function test_unresolved_attempts_and_occupied_lock_refuse_unregistered_recovery( string $type, string $identifier, int $package_type ): void {
		unset( $package_type );
		$record  = $this->recovery_record( $type, $identifier );
		$plugins = $this->createMock( PluginRepository::class );
		$themes  = $this->createMock( ThemeRepository::class );
		$repo    = 'plugin' === $type ? $plugins : $themes;
		$repo->method( 'recovery_record' )->with( $identifier )->willReturn( $record );
		$repo->expects( self::never() )->method( 'recover_unlink' );
		$gateway = $this->createMock( PackageRemovalGateway::class );
		$gateway->method( 'installed_targets' )->with( $type )->willReturn( array() );
		$gateway->expects( self::never() )->method( 'delete_plugin' );
		$gateway->expects( self::never() )->method( 'delete_theme' );
		$service = new PackageRemovalService( $plugins, $themes, $gateway, $this->attempts, new WordPressUpdaterLock() );

		// 1. Active deployment attempt blocks confirmation.
		$request        = new DeploymentRequest( 'org/broken', null, false, 'main', 'broken', null, DeploymentPolicy::MANUAL, 1, installed_identifier: $identifier, adoption_token: $record['adoption_token'] );
		$this->db->rows = array(
			array(
				'id'                      => 1,
				'correlation_id'          => str_repeat( 'c', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => $type,
				'package_slug'            => 'broken',
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repo-42',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'running',
				'mutation_started_at'     => '2026-11-23 00:00:00',
				'outcome_code'            => null,
				'request_json'            => $request->to_json(),
				'created_at'              => '2026-11-23 00:00:00',
				'finished_at'             => null,
				'resolved_at'             => null,
				'resolved_by'             => null,
			),
		);
		self::assert_runtime_refusal(
			static fn (): array => $service->unregistered_recovery_confirmation( $type, $identifier ),
			'Unresolved deployment work prevents recovery.',
			'Active deployment attempt must refuse confirmation.'
		);
		$this->db->rows = array();

		// 2. Live or malformed auto_updater.lock refuses unlink without reclaiming it.
		foreach ( array( 'malformed', (string) ( time() + 600 ) ) as $held ) {
			$this->db->option_rows['auto_updater.lock'] = $held;
			self::assert_runtime_refusal(
				static fn (): bool => $service->recover_unregistered( $type, $identifier, $record['adoption_token'], $record['digest'] ),
				'The updater lock requires recovery before continuing.',
				'Live or malformed updater lock must refuse unregistered unlink without reclaiming.'
			);
			self::assertSame( $held, $this->db->option_rows['auto_updater.lock'] );
		}
		unset( $this->db->option_rows['auto_updater.lock'] );

		// 3. Registered target is refused as not unregistered.
		$registered_gateway = $this->createStub( PackageRemovalGateway::class );
		$registered_gateway->method( 'installed_targets' )->willReturn( array( $identifier => 'Healthy Now' ) );
		$registered_service = new PackageRemovalService( $plugins, $themes, $registered_gateway, $this->attempts, new WordPressUpdaterLock() );
		self::assert_runtime_refusal(
			static fn (): array => $registered_service->unregistered_recovery_confirmation( $type, $identifier ),
			'The package is registered in WordPress.',
			'Registered package must not use unregistered recovery.'
		);
	}

	/** @param callable(): mixed $action */
	private static function assert_runtime_refusal( callable $action, string $expected_message, string $failure_message ): void {
		try {
			$action();
			self::fail( $failure_message );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( $expected_message, $failure->getMessage() );
		}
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
