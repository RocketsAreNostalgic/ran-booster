<?php

/** Exercises managed release storage, transaction guards and exact source comparisons. */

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
use RAN\WordPress\ManagedReleaseConfiguration;
use RAN\WordPress\ManagedReleaseStore;
use RAN\WordPress\ManagedReleaseSubdirectoryNotSupported;
use RuntimeException;

final class ManagedReleaseStoreTest extends TestCase {

	private const string PACKAGE = 'installed/example.php';
	private const string TOKEN   = 'gh:fixture-repository:11111111-1111-4111-8111-111111111111';

	/**
	 * Use the database double's revision-four plugin defaults with manual deployment.
	 *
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

	/** Check the first readiness call before any transaction command and count all subsequent calls. */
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

	public function test_configuration_folder_and_plugin_stem_boundaries(): void {
		foreach ( array( 100, 101, 191 ) as $length ) {
			$root = str_repeat( 'A', $length );
			self::assertSame( $root, ( new ManagedReleaseConfiguration( $root, str_repeat( 'b', 100 ) . '.php' ) )->package_root() );
		}
		foreach ( array( array( str_repeat( 'A', 192 ), 'main.php' ), array( 'root', str_repeat( 'b', 101 ) . '.php' ) ) as $values ) {
			try {
				new ManagedReleaseConfiguration( $values[0], $values[1] );
				self::fail( 'Invalid component accepted.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	public function test_configuration_read_only_invokes_prepare_and_get_results(): void {
		$database = $this->createMock( \wpdb::class );
		$database->expects( self::once() )->method( 'prepare' )->willReturn( 'prepared fixture query' );
		$database->expects( self::once() )->method( 'get_results' )->with( 'prepared fixture query' )->willReturn( array( (object) array( 'release_configuration' => null ) ) );
		$store = new ManagedReleaseStore( $database, $this->createStub( Database::class ) );
		self::assertNull( $store->configuration( 'plugin', self::PACKAGE ) );
	}

	public function test_undeclared_release_connection_cannot_start_a_release_transaction(): void {
		$store = new ManagedReleaseStore( new \stdClass(), $this->createStub( Database::class ) );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The managed release database is unavailable.' );
		$store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN );
	}

	public function test_undeclared_release_connection_is_rejected_after_lifecycle_readiness(): void {
		$lifecycle = $this->createMock( Database::class );
		$lifecycle->expects( self::once() )->method( 'require_ready' );
		$store = new ManagedReleaseStore( new \stdClass(), $lifecycle );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'The managed release database is unavailable.' );
		$store->configuration( 'plugin', self::PACKAGE );
	}

	/** @return iterable<string, array{RuntimeException}> */
	public static function storage_failures(): iterable {
		yield 'compatibility' => array( new DatabaseCompatibilityFailure( 'unsupported_version' ) );
		yield 'lifecycle' => array( new DatabaseLifecycleFailure( 'schema_operation_failed' ) );
	}

	/** @return array{ManagedReleaseStore, ManagedReleaseStoreDatabase} */
	private function unready_store( RuntimeException $failure ): array {
		$database  = new ManagedReleaseStoreDatabase( array() );
		$lifecycle = $this->createMock( Database::class );
		$lifecycle->expects( self::once() )->method( 'require_ready' )->willThrowException( $failure );
		return array( new ManagedReleaseStore( $database, $lifecycle ), $database );
	}

	#[DataProvider( 'storage_failures' )]
	public function test_unready_storage_rejects_transition_before_transaction_commands( RuntimeException $failure ): void {
		list( $store, $database ) = $this->unready_store( $failure );
		try {
			$store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN );
			self::fail( 'Unready storage must reject the transition.' );
		} catch ( RuntimeException $caught ) {
			self::assertSame( $failure, $caught );
		}
		self::assert_no_storage_access( $database );
	}

	#[DataProvider( 'storage_failures' )]
	public function test_unready_storage_rejects_channel_change_before_transaction_commands( RuntimeException $failure ): void {
		list( $store, $database ) = $this->unready_store( $failure );
		try {
			$store->change_channel( 'plugin', self::PACKAGE, 4, 'prerelease', 7, self::TOKEN );
			self::fail( 'Unready storage must reject the channel change.' );
		} catch ( RuntimeException $caught ) {
			self::assertSame( $failure, $caught );
		}
		self::assert_no_storage_access( $database );
	}

	public function test_invalid_revision_does_not_prepare_storage_or_start_a_transaction(): void {
		$database  = new ManagedReleaseStoreDatabase( array() );
		$lifecycle = $this->createMock( Database::class );
		$lifecycle->expects( self::never() )->method( 'require_ready' );
		$store = new ManagedReleaseStore( $database, $lifecycle );

		self::assertFalse( $store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 0, PackageSource::BRANCH, null, 7, self::TOKEN ) );
		self::assertFalse( $store->change_channel( 'plugin', self::PACKAGE, 0, 'prerelease', 7, self::TOKEN ) );
		self::assert_no_storage_access( $database );
	}

	private static function assert_no_storage_access( ManagedReleaseStoreDatabase $database ): void {
		self::assertSame( array(), $database->executed_queries );
		self::assertSame( 0, $database->reads );
		self::assertSame( array(), $database->updates );
	}

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'] );
	}

	public function test_active_wp_pusher_blocks_release_configuration_writes(): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );

		list( $store, $database ) = $this->fixture();

		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		try {
			$store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $configuration, 7, self::TOKEN );
			self::fail( 'Release configuration must remain unchanged during an active conflict.' );
		} catch ( RuntimeException $failure ) {
			self::assertStringContainsString( 'Deactivate WP Pusher', $failure->getMessage() );
		}
		self::assertSame( array(), $database->updates );
	}

	public function test_exact_source_revision_cas_preserves_policy_and_verifies_the_write(): void {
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
		self::assertSame( 'manual', $database->row['deployment_policy'] );
		self::assertSame( 'release_asset', $database->row['source'] );
		self::assertSame( 5, $database->row['source_revision'] );
		self::assertSame( $configuration->to_json(), $database->row['release_configuration'] );
		self::assertSame(
			$configuration->to_array(),
			$store->configuration( 'plugin', self::PACKAGE )?->to_array()
		);
	}

	#[TestWith( array( 'disabled' ) )]
	#[TestWith( array( 'manual' ) )]
	public function test_stale_revision_does_not_write( string $policy ): void {
		list( $store, $database ) = $this->fixture(
			array(
				'package_type'          => 2,
				'package'               => 'example-theme',
				'source'                => 'release_asset',
				'source_revision'       => 3,
				'deployment_policy'     => $policy,
				'release_configuration' => '{}',
			)
		);

		self::assertFalse( $store->transition( 'theme', 'example-theme', PackageSource::RELEASE_ASSET, 2, PackageSource::BRANCH, null, 0, self::TOKEN ) );
		self::assertSame( array(), $database->updates );
		self::assertSame( $policy, $database->row['deployment_policy'] );
	}

	public function test_returning_to_branch_distinguishes_an_unavailable_repository_source_guard_from_stale_state(): void {
		list( $store, $database )           = $this->fixture( self::release_row() );
		$database->source_guard_unavailable = true;

		try {
			$store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN );
			self::fail( 'An unavailable repository source guard must not be reported as a stale transition.' );
		} catch ( RuntimeException $failure ) {
			self::assertStringContainsString( 'repository source relationship', $failure->getMessage() );
		}

		self::assertSame( array(), $database->updates );
	}

	public function test_changing_release_channel_distinguishes_an_unavailable_repository_source_guard_from_stale_state(): void {
		list( $store, $database )           = $this->fixture( self::release_row( new ManagedReleaseConfiguration( 'example', 'example.php', 'stable' ) ) );
		$database->source_guard_unavailable = true;

		try {
			$store->change_channel( 'plugin', self::PACKAGE, 4, 'prerelease', 7, self::TOKEN );
			self::fail( 'An unavailable repository source guard must not be reported as a stale channel change.' );
		} catch ( RuntimeException $failure ) {
			self::assertStringContainsString( 'repository source relationship', $failure->getMessage() );
		}

		self::assertSame( array(), $database->updates );
	}

	public function test_release_transition_and_channel_change_reject_nested_rows_without_writing(): void {
		list( $store, $database ) = $this->fixture( array( 'subdirectory' => 'packages/example' ) );

		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		try {
			$store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $configuration, 7, self::TOKEN );
			self::fail( 'A release transition must reject a configured subdirectory.' );
		} catch ( ManagedReleaseSubdirectoryNotSupported $failure ) {
			self::assertStringContainsString( 'subdirectory is not supported', $failure->getMessage() );
		}
		self::assertSame( array(), $database->updates );

		$database->row['source']                = PackageSource::RELEASE_ASSET->value;
		$database->row['release_configuration'] = $configuration->to_json();
		try {
			$store->change_channel( 'plugin', self::PACKAGE, 4, 'prerelease', 7, self::TOKEN );
			self::fail( 'A release channel change must reject a configured subdirectory.' );
		} catch ( ManagedReleaseSubdirectoryNotSupported $failure ) {
			self::assertStringContainsString( 'subdirectory is not supported', $failure->getMessage() );
		}
		self::assertSame( array(), $database->updates );
	}

	#[TestWith( array( 'manual' ) )]
	#[TestWith( array( 'automatic' ) )]
	public function test_source_transitions_preserve_manual_and_reset_automatic( string $policy ): void {
		$configuration = new ManagedReleaseConfiguration( 'example', 'example.php' );
		foreach ( array(
			array( PackageSource::BRANCH, PackageSource::RELEASE_ASSET, $configuration, null ),
			array( PackageSource::RELEASE_ASSET, PackageSource::BRANCH, null, '{}' ),
		) as list( $from, $to, $target, $stored ) ) {
			list( $store, $database ) = $this->fixture(
				array(
					'source'                => $from->value,
					'deployment_policy'     => $policy,
					'release_configuration' => $stored,
				)
			);
			self::assertTrue( $store->transition( 'plugin', self::PACKAGE, $from, 4, $to, $target, 7, self::TOKEN ) );
			self::assertSame( 'manual', $database->row['deployment_policy'] );
			self::assertSame( 'manual', $database->updates[0][1]['deployment_policy'] );
		}
	}

	public function test_a_disabled_package_never_switches_to_release(): void {
		list( $store, $database ) = $this->fixture( array( 'deployment_policy' => DeploymentPolicy::DISABLED->value ) );

		// The native Branch-to-release commit reads the locked row and refuses Disabled (#1264).
		$configuration = new ManagedReleaseConfiguration( 'installed', 'example.php' );
		self::assertFalse( $store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $configuration, 7, self::TOKEN ) );
		self::assertSame( 1, $database->reads );
		self::assertSame( array(), $database->updates );
		self::assertSame( 'ROLLBACK', end( $database->executed_queries ) );
		self::assertNotContains( 'COMMIT', $database->executed_queries );
		self::assertSame( PackageSource::BRANCH->value, $database->row['source'] );
	}

	public function test_switch_commit_refuses_a_second_package_from_the_repository(): void {
		list( $store, $database )    = $this->fixture();
		$database->repository_others = array(
			array(
				'type'    => 2,
				'package' => 'added-during-install',
			),
		);
		$configuration               = new ManagedReleaseConfiguration( 'installed', 'example.php' );
		self::assertFalse( $store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $configuration, 7, self::TOKEN ) );
		self::assertSame( array(), $database->updates );
		self::assertSame( 'ROLLBACK', end( $database->executed_queries ) );
		self::assertContains( 'START TRANSACTION', $database->executed_queries );
		self::assertSame( PackageSource::BRANCH->value, $database->row['source'] );
	}

	public function test_same_source_channel_cas_preserves_release_identity_and_resets_automatic(): void {
		$configuration = new ManagedReleaseConfiguration(
			'canonical-example',
			'example.php',
			'prerelease'
		);
		$database      = new ManagedReleaseStoreDatabase(
			array(
				'source'                => 'release_asset',
				'source_previous'       => 'branch',
				'source_changed_at'     => '2026-07-20 08:00:00',
				'source_changed_by'     => 3,
				'deployment_policy'     => 'automatic',
				'release_configuration' => $configuration->to_json(),
			)
		);
		$store         = $this->store_with_readiness_check( $database, 4, '2026-07-28 11:00:00' );

		self::assertTrue( $store->change_channel( 'plugin', self::PACKAGE, 4, 'stable', 17, self::TOKEN ) );
		self::assertSame(
			array(
				'adoption_token'        => self::TOKEN,
				'package_type'          => 1,
				'package'               => self::PACKAGE,
				'source'                => 'release_asset',
				'source_revision'       => 4,
				'deployment_policy'     => 'automatic',
				'release_configuration' => $configuration->to_json(),
			),
			$database->updates[0][2]
		);
		self::assertSame( 'release_asset', $database->row['source'] );
		self::assertSame( 'branch', $database->row['source_previous'] );
		self::assertSame( 5, $database->row['source_revision'] );
		self::assertSame( 'manual', $database->row['deployment_policy'] );
		self::assertSame( '2026-07-28 11:00:00', $database->row['source_changed_at'] );
		self::assertSame( 17, $database->row['source_changed_by'] );

		$changed = ManagedReleaseConfiguration::from_json( $database->row['release_configuration'] );
		self::assertSame( 'stable', $changed->channel() );
		self::assertSame( $configuration->package_root(), $changed->package_root() );
		self::assertSame( $configuration->metadata_file(), $changed->metadata_file() );
	}

	/** @param 'prerelease'|'stable' $channel */
	#[TestWith( array( 3, 'prerelease' ), 'stale revision' )]
	#[TestWith( array( 4, 'stable' ), 'unchanged channel' )]
	public function test_same_source_channel_cas_rejects_stale_and_unchanged_requests_without_writing( int $revision, string $channel ): void {
		list( $store, $database ) = $this->fixture( self::release_row( new ManagedReleaseConfiguration( 'example', 'example.php' ) ) );
		self::assertFalse( $store->change_channel( 'plugin', self::PACKAGE, $revision, $channel, 7, self::TOKEN ) );
		self::assertSame( array(), $database->updates );
	}

	#[TestWith( array( 'plugin', 1, 'example.php' ) )]
	#[TestWith( array( 'theme', 2, 'style.css' ) )]
	public function test_adoption_binding_rejects_recreated_revision_and_changed_readback( string $type, int $type_id, string $metadata ): void {
		$row                 = self::release_row( new ManagedReleaseConfiguration( 'installed', $metadata ) );
		$row['package_type'] = $type_id;
		foreach ( array( false, true ) as $readback_changed ) {
			$row['adoption_token']          = $readback_changed ? self::TOKEN : 'gh:fixture-repository:22222222-2222-4222-8222-222222222222';
			list( $store, $database )       = $this->fixture( $row );
			$database->replace_after_update = $readback_changed;
			self::assertFalse( $store->transition( $type, self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 1, self::TOKEN ) );
			self::assert_adoption_rollback( $database, (int) $readback_changed );

			list( $store, $database )       = $this->fixture( $row );
			$database->replace_after_update = $readback_changed;
			self::assertFalse( $store->change_channel( $type, self::PACKAGE, 4, 'prerelease', 1, self::TOKEN ) );
			self::assert_adoption_rollback( $database, (int) $readback_changed );
		}
	}

	private static function assert_adoption_rollback( ManagedReleaseStoreDatabase $database, int $writes ): void {
		self::assertCount( $writes, $database->updates );
		self::assertContains( 'ROLLBACK', $database->executed_queries );
		self::assertNotContains( 'COMMIT', $database->executed_queries );
	}

	public function test_a_disabled_package_never_switches_to_branch(): void {
		$configuration            = new ManagedReleaseConfiguration( 'installed', 'example.php' );
		list( $store, $database ) = $this->fixture( self::release_row( $configuration, DeploymentPolicy::DISABLED->value ) );

		self::assertFalse( $store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN, 'develop' ) );
		self::assertSame( array(), $database->updates );
		self::assertSame( 'release_asset', $database->row['source'] );
		self::assertSame( 'main', $database->row['branch'] );
		self::assertContains( 'ROLLBACK', $database->executed_queries );
		self::assertNotContains( 'COMMIT', $database->executed_queries );
	}

	public function test_returning_to_branch_writes_and_verifies_the_chosen_branch(): void {
		$configuration            = new ManagedReleaseConfiguration( 'installed', 'example.php' );
		list( $store, $database ) = $this->fixture( self::release_row( $configuration, DeploymentPolicy::AUTOMATIC->value ) );

		self::assertTrue( $store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN, 'release/2.x' ) );
		self::assertSame( 'branch', $database->row['source'] );
		self::assertSame( 'manual', $database->row['deployment_policy'] );
		self::assertSame( 'release/2.x', $database->row['branch'] );
		self::assertSame( 'release/2.x', $database->updates[0][1]['branch'] );
		self::assertContains( 'COMMIT', $database->executed_queries );
	}

	public function test_transition_rejects_invalid_credential_shaped_or_misplaced_branch_argument(): void {
		list( $store, $database ) = $this->fixture( self::release_row() );

		foreach ( array( '', 'bad..branch', 'main.lock', '/leading', 'main~1', 'token=secretvalue', 'authorization:bearer', 'https://user:pass@github.com/o/r' ) as $bad_branch ) {
			self::assertFalse(
				$store->transition( 'plugin', self::PACKAGE, PackageSource::RELEASE_ASSET, 4, PackageSource::BRANCH, null, 7, self::TOKEN, $bad_branch ),
				'Expected refusal for branch: ' . $bad_branch
			);
			self::assertSame( array(), $database->updates );
		}

		$configuration = new ManagedReleaseConfiguration( 'installed', 'example.php' );
		self::assertFalse( $store->transition( 'plugin', self::PACKAGE, PackageSource::BRANCH, 4, PackageSource::RELEASE_ASSET, $configuration, 7, self::TOKEN, 'main' ) );
		self::assertSame( array(), $database->updates );
	}

	public function test_package_and_token_lookups_use_cast_as_binary_without_bare_binary_operator(): void {
		list( $store, $database ) = $this->fixture(
			array(
				'package'         => 'Installed/Example.php',
				'source_revision' => 1,
			)
		);

		self::assertNull( $store->configuration( 'plugin', 'Installed/Example.php' ) );
		$configuration = new ManagedReleaseConfiguration( 'Installed', 'Example.php' );
		self::assertTrue( $store->transition( 'plugin', 'Installed/Example.php', PackageSource::BRANCH, 1, PackageSource::RELEASE_ASSET, $configuration, 7, self::TOKEN ) );

		self::assertNotEmpty( $database->prepared_queries );
		self::assertStringContainsString( 'package = %s AND CAST(package AS BINARY) = CAST(%s AS BINARY)', $database->prepared_queries[0] );
		self::assertSame(
			array( ran_booster_table_name(), 1, 'Installed/Example.php', 'Installed/Example.php' ),
			$database->prepared_arguments[0]
		);
		$token_queries = array_values(
			array_filter(
				$database->prepared_queries,
				static fn ( string $sql ): bool => str_contains( $sql, 'adoption_token' )
			)
		);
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
