<?php
/**
 * Unit tests for managed release storage, transaction guards, and exact source comparisons.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once __DIR__ . '/ManagedReleaseRuntimeWordPressFunctions.php';
require_once __DIR__ . '/ManagedReleaseStoreDatabase.php';
require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageSource;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Tests\Support\AssertsExceptions;
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseSubdirectoryNotSupported;
use RuntimeException;

/** Exercises ManagedReleaseStore transaction boundaries, CAS checks, adoption bindings, and SQL case sensitivity. */
final class ManagedReleaseStoreTest extends TestCase {
	use AssertsExceptions;

	private const string PACKAGE = 'installed/example.php';
	private const string TOKEN   = 'gh:fixture-repository:11111111-1111-4111-8111-111111111111';

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array{ManagedReleaseStore, ManagedReleaseStoreDatabase}
	 */
	private function fixture( #[\SensitiveParameter] array $row = array() ): array {
		$database = new ManagedReleaseStoreDatabase( $row + array( 'deployment_policy' => 'manual' ) );
		return array( new ManagedReleaseStore( $database, $this->createStub( Database::class ) ), $database );
	}

	/** @return array<string, string> */
	private static function release_row( ?ManagedReleaseConfiguration $configuration = null, string $policy = 'manual' ): array {
		return array(
			'source'                => 'release_asset',
			'release_configuration' => $configuration?->to_json() ?? '{}',
			'deployment_policy'     => $policy,
		);
	}

	private function store_with_readiness_check( ManagedReleaseStoreDatabase $database, int $calls, string $now ): ManagedReleaseStore {
		$lifecycle = $this->createMock( Database::class );
		$readiness = self::exactly( $calls );
		$lifecycle->expects( $readiness )->method( 'require_ready' )->willReturnCallback(
			static function () use ( $database, $readiness ): void {
				if ( 1 === $readiness->numberOfInvocations() ) {
					self::assertSame( array(), $database->executed_queries, 'Schema readiness must precede transaction commands.' );
				}
			}
		);
		return new ManagedReleaseStore( $database, $lifecycle, static fn (): string => $now );
	}

	public function test_configuration_boundaries_and_connection_validation(): void {
		foreach ( array( 100, 101, 191 ) as $length ) {
			$root = str_repeat( 'A', $length );
			self::assertSame( $root, ( new ManagedReleaseConfiguration( $root, str_repeat( 'b', 100 ) . '.php' ) )->package_root() );
		}
		foreach ( array( array( str_repeat( 'A', 192 ), 'main.php' ), array( 'root', str_repeat( 'b', 101 ) . '.php' ) ) as [ $root, $file ] ) {
			self::assert_throws( \InvalidArgumentException::class, static fn () => new ManagedReleaseConfiguration( $root, $file ), 'Invalid component accepted.' );
		}

		$database = $this->createMock( \wpdb::class );
		$database->expects( self::once() )->method( 'prepare' )->willReturn( 'prepared fixture query' );
		$database->expects( self::once() )->method( 'get_results' )->with( 'prepared fixture query' )->willReturn( array( (object) array( 'release_configuration' => null ) ) );
		self::assertNull( ( new ManagedReleaseStore( $database, $this->createStub( Database::class ) ) )->configuration( 'plugin', self::PACKAGE ) );

		$undeclared = new ManagedReleaseStore( new \stdClass(), $this->createStub( Database::class ) );
		self::assert_throws( RuntimeException::class, static fn () => $undeclared->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN ), expected_message: 'The managed release database is unavailable.' );

		$lifecycle = $this->createMock( Database::class );
		$lifecycle->expects( self::once() )->method( 'require_ready' );
		self::assert_throws( RuntimeException::class, static fn () => ( new ManagedReleaseStore( new \stdClass(), $lifecycle ) )->configuration( 'plugin', self::PACKAGE ), expected_message: 'The managed release database is unavailable.' );
	}

	/** @return iterable<string, array{RuntimeException}> */
	public static function storage_failures(): iterable {
		yield 'compatibility' => array( new DatabaseCompatibilityFailure( 'unsupported_version' ) );
		yield 'lifecycle' => array( new DatabaseLifecycleFailure( 'schema_operation_failed' ) );
	}

	#[DataProvider( 'storage_failures' )]
	public function test_unready_storage_rejects_transition_and_channel_change_before_transaction_commands( RuntimeException $failure ): void {
		foreach ( array(
			static fn ( ManagedReleaseStore $s ): bool => $s->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN ),
			static fn ( ManagedReleaseStore $s ): bool => $s->change_channel( 'plugin', self::PACKAGE, 4, 'prerelease', 7, self::TOKEN ),
		) as $op ) {
			$database  = new ManagedReleaseStoreDatabase( array() );
			$lifecycle = $this->createMock( Database::class );
			$lifecycle->expects( self::once() )->method( 'require_ready' )->willThrowException( $failure );
			self::assertSame( $failure, self::assert_throws( RuntimeException::class, static fn () => $op( new ManagedReleaseStore( $database, $lifecycle ) ) ) );
			self::assertSame( array( array(), 0, array() ), array( $database->executed_queries, $database->reads, $database->updates ) );
		}
	}

	public function test_invalid_revision_and_active_wp_pusher_refuse_without_writing(): void {
		$database  = new ManagedReleaseStoreDatabase( array() );
		$lifecycle = $this->createMock( Database::class );
		$lifecycle->expects( self::never() )->method( 'require_ready' );
		$store = new ManagedReleaseStore( $database, $lifecycle );
		self::assertSame( array( false, false, array(), 0, array() ), array( $store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 0, PackageSource::BRANCH, null, 7, self::TOKEN ), $store->change_channel( 'plugin', self::PACKAGE, 0, 'prerelease', 7, self::TOKEN ), $database->executed_queries, $database->reads, $database->updates ) );

		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		[ $guarded_store, $guarded_db ]                  = $this->fixture();
		$caught = self::assert_throws( RuntimeException::class, static fn () => $guarded_store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, new ManagedReleaseConfiguration( 'example', 'example.php' ), 7, self::TOKEN ) );
		self::assertStringContainsString( 'Deactivate WP Pusher', $caught->getMessage() );
		self::assertSame( array(), $guarded_db->updates );
	}

	public function test_exact_source_revision_cas_and_same_source_channel_cas_verify_writes(): void {
		$database      = new ManagedReleaseStoreDatabase( array( 'deployment_policy' => 'manual' ) );
		$store         = $this->store_with_readiness_check( $database, 5, '2026-07-25 08:00:00' );
		$configuration = new ManagedReleaseConfiguration( 'canonical-example', 'example.php' );
		self::assertTrue( $store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $configuration, 7, self::TOKEN ) );
		self::assertSame(
			array(
				'adoption_token'    => self::TOKEN,
				'package_type'      => 1,
				'package'           => self::PACKAGE,
				'source'            => 'branch',
				'source_revision'   => 4,
				'deployment_policy' => 'manual',
			),
			$database->updates[0][2]
		);
		self::assertSame( array( 'manual', 'release_asset', 5, $configuration->to_json(), $configuration->to_array() ), array( $database->row['deployment_policy'], $database->row['source'], $database->row['source_revision'], $database->row['release_configuration'], $store->configuration( 'plugin', self::PACKAGE )?->to_array() ) );

		$prerelease    = new ManagedReleaseConfiguration( 'canonical-example', 'example.php', 'prerelease' );
		$channel_db    = new ManagedReleaseStoreDatabase(
			array(
				'source'                => 'release_asset',
				'source_previous'       => 'branch',
				'source_changed_at'     => '2026-07-20 08:00:00',
				'source_changed_by'     => 3,
				'deployment_policy'     => 'automatic',
				'release_configuration' => $prerelease->to_json(),
			)
		);
		$channel_store = $this->store_with_readiness_check( $channel_db, 4, '2026-07-28 11:00:00' );
		self::assertTrue( $channel_store->change_channel( 'plugin', self::PACKAGE, 4, 'stable', 17, self::TOKEN ) );
		self::assertSame(
			array(
				'adoption_token'        => self::TOKEN,
				'package_type'          => 1,
				'package'               => self::PACKAGE,
				'source'                => 'release_asset',
				'source_revision'       => 4,
				'deployment_policy'     => 'automatic',
				'release_configuration' => $prerelease->to_json(),
			),
			$channel_db->updates[0][2]
		);
		$changed = ManagedReleaseConfiguration::from_json( $channel_db->row['release_configuration'] );
		self::assertSame( array( 'release_asset', 'branch', 5, 'manual', '2026-07-28 11:00:00', 17, 'stable', 'canonical-example', 'example.php' ), array( $channel_db->row['source'], $channel_db->row['source_previous'], $channel_db->row['source_revision'], $channel_db->row['deployment_policy'], $channel_db->row['source_changed_at'], $channel_db->row['source_changed_by'], $changed->channel(), $changed->package_root(), $changed->metadata_file() ) );
	}

	#[TestWith( array( 'disabled' ) )]
	#[TestWith( array( 'manual' ) )]
	public function test_stale_revision_does_not_write( string $policy ): void {
		[ $store, $database ] = $this->fixture(
			array(
				'package_type'          => 2,
				'package'               => 'example-theme',
				'source'                => 'release_asset',
				'source_revision'       => 3,
				'deployment_policy'     => $policy,
				'release_configuration' => '{}',
			)
		);
		self::assertSame( array( false, array(), $policy ), array( $store->transition( 'theme', 'example-theme', PackageSource::RELEASE_ASSET, 2, PackageSource::BRANCH, null, 0, self::TOKEN ), $database->updates, $database->row['deployment_policy'] ) );
	}

	public function test_unavailable_source_guard_and_nested_rows_throw_without_writing(): void {
		$config = new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' );
		foreach ( array(
			static fn ( ManagedReleaseStore $s ): bool => $s->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN ),
			static fn ( ManagedReleaseStore $s ): bool => $s->change_channel( 'plugin', self::PACKAGE, 4, 'prerelease', 7, self::TOKEN ),
		) as $op ) {
			[ $store, $database ]               = $this->fixture( self::release_row( $config ) );
			$database->source_guard_unavailable = true;
			$caught                             = self::assert_throws( RuntimeException::class, static fn () => $op( $store ) );
			self::assertStringContainsString( 'repository source relationship', $caught->getMessage() );
			self::assertSame( array(), $database->updates );
		}

		[ $store, $database ] = $this->fixture( array( 'subdirectory' => 'packages/example' ) );
		$nested               = self::assert_throws( ManagedReleaseSubdirectoryNotSupported::class, static fn () => $store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $config, 7, self::TOKEN ) );
		self::assertStringContainsString( 'subdirectory is not supported', $nested->getMessage() );
		self::assertSame( array(), $database->updates );

		$database->row['source']                = PackageSource::RELEASE_ASSET->value;
		$database->row['release_configuration'] = $config->to_json();
		$nested_channel                         = self::assert_throws( ManagedReleaseSubdirectoryNotSupported::class, static fn () => $store->change_channel( 'plugin', self::PACKAGE, 4, 'prerelease', 7, self::TOKEN ) );
		self::assertStringContainsString( 'subdirectory is not supported', $nested_channel->getMessage() );
		self::assertSame( array(), $database->updates );
	}

	#[TestWith( array( 'manual' ) )]
	#[TestWith( array( 'automatic' ) )]
	public function test_source_transitions_preserve_manual_and_reset_automatic( string $policy ): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		foreach ( array(
			array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET, $configuration, null ),
			array( PackageSource::RELEASE_ASSET, PackageSource::BRANCH, null, '{}' ),
		) as [ $from, $to, $target, $stored ] ) {
			[ $store, $database ] = $this->fixture(
				array(
					'source'                => $from->value,
					'deployment_policy'     => $policy,
					'release_configuration' => $stored,
				)
			);
			self::assertSame( array( true, 'manual', 'manual' ), array( $store->transition( 'plugin', self::PACKAGE, $from, 4, $to, $target, 7, self::TOKEN ), $database->row['deployment_policy'], $database->updates[0][1]['deployment_policy'] ) );
		}
	}

	public function test_disabled_packages_and_repository_conflicts_roll_back_without_writing(): void {
		$config = new ManagedReleaseConfiguration( 'installed', 'example.php' );

		[ $store, $database ] = $this->fixture( array( 'deployment_policy' => DeploymentPolicy::DISABLED->value ) );
		self::assertSame( array( false, 1, array(), 'ROLLBACK', PackageSource::BRANCH->value ), array( $store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $config, 7, self::TOKEN ), $database->reads, $database->updates, end( $database->executed_queries ), $database->row['source'] ) );
		self::assertNotContains( 'COMMIT', $database->executed_queries );

		[ $store, $database ]        = $this->fixture();
		$database->repository_others = array(
			array(
				'type'    => 2,
				'package' => 'added-during-install',
			),
		);
		self::assertSame( array( false, array(), 'ROLLBACK', PackageSource::BRANCH->value ), array( $store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $config, 7, self::TOKEN ), $database->updates, end( $database->executed_queries ), $database->row['source'] ) );
		self::assertContains( 'START TRANSACTION', $database->executed_queries );

		[ $store, $database ] = $this->fixture( self::release_row( $config, DeploymentPolicy::DISABLED->value ) );
		self::assertSame( array( false, array(), 'release_asset', 'main' ), array( $store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN, 'develop' ), $database->updates, $database->row['source'], $database->row['branch'] ) );
		self::assertContains( 'ROLLBACK', $database->executed_queries );
		self::assertNotContains( 'COMMIT', $database->executed_queries );
	}

	/** @param 'prerelease'|'stable' $channel */
	#[TestWith( array( 3, 'prerelease' ), 'stale revision' )]
	#[TestWith( array( 4, 'stable' ), 'unchanged channel' )]
	public function test_same_source_channel_cas_rejects_stale_and_unchanged_requests_without_writing( int $revision, string $channel ): void {
		[ $store, $database ] = $this->fixture( self::release_row( new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		self::assertSame( array( false, array() ), array( $store->change_channel( 'plugin', self::PACKAGE, $revision, $channel, 7, self::TOKEN ), $database->updates ) );
	}

	#[TestWith( array( 'plugin', 1, 'example.php' ) )]
	#[TestWith( array( 'theme', 2, 'style.css' ) )]
	public function test_adoption_binding_rejects_recreated_revision_and_changed_readback( string $type, int $type_id, string $metadata ): void {
		$row                 = self::release_row( new ManagedReleaseConfiguration( 'installed', $metadata ) );
		$row['package_type'] = $type_id;
		foreach ( array( false, true ) as $readback_changed ) {
			$row['adoption_token'] = $readback_changed ? self::TOKEN : 'gh:fixture-repository:22222222-2222-4222-8222-222222222222';
			foreach ( array(
				static fn ( ManagedReleaseStore $s ): bool => $s->transition( $type, self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 1, self::TOKEN ),
				static fn ( ManagedReleaseStore $s ): bool => $s->change_channel( $type, self::PACKAGE, 4, 'prerelease', 1, self::TOKEN ),
			) as $op ) {
				[ $store, $database ]           = $this->fixture( $row );
				$database->replace_after_update = $readback_changed;
				self::assertFalse( $op( $store ) );
				self::assertCount( (int) $readback_changed, $database->updates );
				self::assertContains( 'ROLLBACK', $database->executed_queries );
				self::assertNotContains( 'COMMIT', $database->executed_queries );
			}
		}
	}

	public function test_returning_to_branch_writes_chosen_branch_and_rejects_invalid_or_misplaced_branch_arguments(): void {
		$configuration        = new ManagedReleaseConfiguration( 'installed', 'example.php' );
		[ $store, $database ] = $this->fixture( self::release_row( $configuration, DeploymentPolicy::AUTOMATIC->value ) );
		self::assertSame( array( true, 'branch', 'manual', 'release/2.x', 'release/2.x' ), array( $store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN, 'release/2.x' ), $database->row['source'], $database->row['deployment_policy'], $database->row['branch'], $database->updates[0][1]['branch'] ) );
		self::assertContains( 'COMMIT', $database->executed_queries );

		[ $store, $database ] = $this->fixture( self::release_row() );
		foreach ( array( '', 'bad..branch', 'main.lock', '/leading', 'main~1', 'token=secretvalue', 'authorization:bearer', 'https://user:pass@github.com/o/r' ) as $bad_branch ) {
			self::assertSame( array( false, array() ), array( $store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN, $bad_branch ), $database->updates ), $bad_branch );
		}
		self::assertSame( array( false, array() ), array( $store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $configuration, 7, self::TOKEN, 'main' ), $database->updates ) );
	}

	public function test_package_and_token_lookups_use_cast_as_binary_without_bare_binary_operator(): void {
		[ $store, $database ] = $this->fixture(
			array(
				'package'         => 'Installed/Example.php',
				'source_revision' => 1,
			)
		);
		self::assertNull( $store->configuration( 'plugin', 'Installed/Example.php' ) );
		self::assertTrue( $store->transition( 'plugin', 'Installed/Example.php', PackageSource::BRANCH, 1, PackageSource::RELEASE_ASSET, new ManagedReleaseConfiguration( 'Installed', 'Example.php' ), 7, self::TOKEN ) );

		self::assertNotEmpty( $database->prepared_queries );
		self::assertStringContainsString( 'package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY)', $database->prepared_queries[0] );
		self::assertSame( array( ran_booster_table_name(), 1, 'Installed/Example.php', 'Installed/Example.php' ), $database->prepared_arguments[0] );
		$token_queries = array_values( array_filter( $database->prepared_queries, static fn ( string $sql ): bool => str_contains( $sql, 'adoption_token' ) ) );
		self::assertNotEmpty( $token_queries );
		foreach ( $token_queries as $sql ) {
			self::assertStringContainsString( 'package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY)', $sql );
			self::assertStringContainsString( 'CAST(adoption_token AS BINARY) = CAST(%s AS BINARY)', $sql );
		}
		foreach ( $database->prepared_queries as $sql ) {
			self::assertStringNotContainsString( ' BINARY ', $sql );
		}
	}
}
