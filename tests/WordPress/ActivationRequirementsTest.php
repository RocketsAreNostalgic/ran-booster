<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Booster;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Internal\CoreContainer;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;

require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

final class ActivationRequirementsTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'], $GLOBALS['ran_booster_test_wp_die_returns'], $GLOBALS['ran_booster_test_wp_die_messages'] );
	}

	/** @return array<string, array{bool, bool, bool, ?\Throwable, int}> */
	public static function returning_handler_provider(): array {
		return array(
			'sodium'        => array( false, false, false, null, 0 ),
			'multisite'     => array( true, true, false, null, 0 ),
			'coexistence'   => array( true, false, true, null, 0 ),
			'compatibility' => array( true, false, false, new DatabaseCompatibilityFailure( 'unsupported_version' ), 1 ),
			'lifecycle'     => array( true, false, false, new DatabaseLifecycleFailure( 'schema_operation_failed' ), 1 ),
			'unexpected'    => array( true, false, false, new \RuntimeException( 'private database detail' ), 1 ),
		);
	}

	#[DataProvider( 'returning_handler_provider' )]
	public function test_returning_die_handler_still_stops_activation( bool $sodium, bool $multisite, bool $wp_pusher, ?\Throwable $failure, int $installs ): void {
		$GLOBALS['ran_booster_test_wp_die_returns']      = true;
		$GLOBALS['ran_booster_test_wp_die_messages']     = array();
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = $wp_pusher ? array( 'wppusher/wppusher.php' ) : array();
		$database                                        = null === $failure ? new ActivationRequirementsDatabase() : new FailingActivationDatabase( $failure );
		$wakeup    = new ActivationRequirementsWakeup();
		$container = new CoreContainer();
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		$container->bind( Database::class, $database );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );
		$booster = new ActivationRequirementsBooster( $container, $sodium, $multisite );

		self::assertNull( $booster->activate() );
		self::assertSame( $installs, $database->installs );
		self::assertSame( 0, $wakeup->requests );
		self::assertCount( 1, $GLOBALS['ran_booster_test_wp_die_messages'] );
		self::assertStringNotContainsString( 'private database detail', $GLOBALS['ran_booster_test_wp_die_messages'][0] );
	}

	public function test_supported_activation_installs_and_requests_wakeup(): void {
		$database  = new ActivationRequirementsDatabase();
		$wakeup    = new ActivationRequirementsWakeup();
		$container = new CoreContainer();
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		$container->bind( Database::class, $database );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );
		$booster = new ActivationRequirementsBooster( $container, true, false );

		self::assertNull( $booster->activate() );
		self::assertSame( 1, $database->installs );
		self::assertSame( 1, $wakeup->requests );
	}

	public function test_activity_schema_failure_does_not_block_activation_and_ready_schema_is_not_reinstalled(): void {
		$activity  = new class() {
			public int $installs = 0;
			public bool $ready   = false;
			public function available(): bool {
				return $this->ready; }
			public function install(): bool {
				++$this->installs;
				return false;
			}
		};
		$container = new CoreContainer();
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		$container->bind( \RAN\Activity\ActivityStore::class, $activity );
		$container->bind( Database::class, new ActivationRequirementsDatabase() );
		$wakeup = new ActivationRequirementsWakeup();
		$container->bind( WordPressWorkerWakeup::class, $wakeup );
		$booster = new ActivationRequirementsBooster( $container, true, false );
		$booster->activate();
		$activity->ready = true;
		$booster->activate();
		self::assertSame( 1, $activity->installs );
		self::assertSame( 2, $wakeup->requests );
	}

	public function test_retention_never_treats_an_inventory_failure_as_an_empty_site(): void {
		$activity  = new class() {
			public int $prunes        = 0;
			public int|false $removed = 0;
			public function available(): bool {
				return true; }
			/** @param array<array-key, mixed> $contexts */
			public function prune( array $contexts ): int|false {
				self::assert_empty_inventory( $contexts );
				++$this->prunes;
				return $this->removed;
			}
			/** @param array<array-key, mixed> $contexts */
			private static function assert_empty_inventory( array $contexts ): void {
				TestCase::assertSame( array(), $contexts );
			}
		};
		$plugins   = new class() {
			public bool $fail = true;
			/** @return array<string, \RAN\Package> */
			public function all_deployment_plugins(): array {
				if ( $this->fail ) {
					throw new \RuntimeException( 'Inventory read failed.' ); }
				return array();
			}

			/** @return list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
			public function unavailable_managed_adoption_records(): array {
				return array();
			}
		};
		$container = new CoreContainer();
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		$container->bind( \RAN\Activity\ActivityStore::class, $activity );
		$container->bind( \RAN\Storage\PluginRepository::class, $plugins );
		$themes = $this->createMock( \RAN\Storage\ThemeRepository::class );
		$themes->expects( self::exactly( 4 ) )->method( 'all_deployment_themes' )->willReturn( array() );
		$container->bind( \RAN\Storage\ThemeRepository::class, $themes );
		$booster = new Booster( $container );
		try {
			$booster->prune_activity();
			self::fail( 'Unexpected inventory exceptions must propagate.' );
		} catch ( \RuntimeException $failure ) {
			self::assertSame( 'Inventory read failed.', $failure->getMessage() );
		}
		self::assertSame( 0, $activity->prunes );
		$plugins->fail = false;
		$booster->prune_activity();
		self::assertSame( 1, $activity->prunes );
		$activity->removed = 100;
		$booster->prune_activity();
		self::assertSame( 21, $activity->prunes );
		$activity->removed = 7;
		$booster->prune_activity();
		self::assertSame( 22, $activity->prunes );
		$activity->removed = false;
		$booster->prune_activity();
		self::assertSame( 23, $activity->prunes );
	}

	public function test_prune_activity_retains_deciding_outcomes_for_unavailable_managed_targets(): void {
		$plugin_token = \RAN\AdoptionIdentity::create( 'gh', 'R_missing_plugin' );
		$theme_token  = \RAN\AdoptionIdentity::create( 'bb', 'R_missing_theme' );
		$activity     = new class() {
			/** @var list<array<string, mixed>> */
			public array $captured = array();

			public function available(): bool {
				return true;
			}

			/** @param list<array<string, mixed>> $contexts */
			public function prune( array $contexts ): int {
				$this->captured = $contexts;
				return 0;
			}
		};
		$plugins      = new class( $plugin_token ) {
			public function __construct( private string $token ) {
			}

			/** @return array<string, \RAN\Package> */
			public function all_deployment_plugins(): array {
				return array();
			}

			/** @return list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
			public function unavailable_managed_adoption_records(): array {
				return array(
					array(
						'identifier'     => 'missing-plugin/missing-plugin.php',
						'slug'           => 'missing-plugin',
						'provider'       => 'gh',
						'credential_id'  => 'profile_missing',
						'adoption_token' => $this->token,
					),
				);
			}
		};
		$themes       = new class( $theme_token ) {
			public function __construct( private string $token ) {
			}

			/** @return array<string, \RAN\Package> */
			public function all_deployment_themes(): array {
				return array();
			}

			/** @return list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
			public function unavailable_managed_adoption_records(): array {
				return array(
					array(
						'identifier'     => 'missing-theme',
						'slug'           => 'missing-theme',
						'provider'       => 'bb',
						'credential_id'  => null,
						'adoption_token' => $this->token,
					),
				);
			}
		};
		$container    = new CoreContainer();
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		$container->bind( \RAN\Activity\ActivityStore::class, $activity );
		$container->bind( \RAN\Storage\PluginRepository::class, $plugins );
		$container->bind( \RAN\Storage\ThemeRepository::class, $themes );

		( new Booster( $container ) )->prune_activity();

		self::assertSame(
			array(
				array(
					'subject_type'     => 'plugin',
					'subject_identity' => 'missing-plugin/missing-plugin.php',
					'adoption_token'   => $plugin_token,
					'context'          => '',
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => 0,
				),
				array(
					'subject_type'     => 'theme',
					'subject_identity' => 'missing-theme',
					'adoption_token'   => $theme_token,
					'context'          => '',
					'purpose'          => null,
					'provenance'       => 'core',
					'actor'            => 0,
				),
			),
			$activity->captured
		);
	}

	/** @return list<array{bool, bool, string}> */
	public static function unsupported_environment_provider(): array {
		return array(
			array( false, false, 'requires the PHP Sodium extension' ),
			array( true, true, 'not available on multisite' ),
		);
	}

	#[DataProvider( 'unsupported_environment_provider' )]
	public function test_unsupported_fresh_activation_stops_before_database_or_wakeup_side_effects( bool $sodium, bool $multisite, string $message ): void {
		$database  = new ActivationRequirementsDatabase();
		$wakeup    = new ActivationRequirementsWakeup();
		$container = new CoreContainer();
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		$booster = new ActivationRequirementsBooster( $container, $sodium, $multisite );
		$container->bind( 'RAN\Storage\Database', $database );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );

		try {
			$booster->activate();
			self::fail( 'Unsupported activation must terminate through wp_die().' );
		} catch ( \RuntimeException $failure ) {
			self::assertStringContainsString( $message, $failure->getMessage() );
		}

		self::assertSame( 0, $database->installs );
		self::assertSame( 0, $wakeup->requests );
	}

	/** @return array<string, array{DatabaseCompatibilityFailure|DatabaseLifecycleFailure}> */
	public static function database_failure_provider(): array {
		return array(
			'unsupported server' => array( new DatabaseCompatibilityFailure( 'unsupported_version' ) ),
			'blocked lifecycle'  => array( new DatabaseLifecycleFailure( 'schema_operation_failed' ) ),
		);
	}

	#[DataProvider( 'database_failure_provider' )]
	public function test_database_failure_stops_fresh_activation_through_wp_die_before_wakeup(
		DatabaseCompatibilityFailure|DatabaseLifecycleFailure $failure
	): void {
		$database  = new FailingActivationDatabase( $failure );
		$wakeup    = new ActivationRequirementsWakeup();
		$container = new CoreContainer();
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		$booster = new ActivationRequirementsBooster( $container, true, false );
		$container->bind( Database::class, $database );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );

		try {
			$booster->activate();
			self::fail( 'Database activation failure must terminate through wp_die().' );
		} catch ( \RuntimeException $wp_die ) {
			self::assertSame( $failure->getMessage(), $wp_die->getMessage() );
		}

		self::assertSame( 1, $database->installs );
		self::assertSame( 0, $wakeup->requests );
	}

	public function test_active_wp_pusher_stops_activation_before_database_or_wakeup_side_effects(): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		$database                                        = new ActivationRequirementsDatabase();
		$wakeup    = new ActivationRequirementsWakeup();
		$container = new CoreContainer();
		$container->bind( \RAN\Activity\ActivityStore::class, new \RAN\Activity\ActivityStore( new \stdClass() ) );
		$booster = new ActivationRequirementsBooster( $container, true, false );
		$container->bind( 'RAN\Storage\Database', $database );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );

		try {
			$booster->activate();
			self::fail( 'Concurrent package authority must stop activation through wp_die().' );
		} catch ( \RuntimeException $failure ) {
			self::assertStringContainsString( 'Deactivate WP Pusher', $failure->getMessage() );
		}

		self::assertSame( 0, $database->installs );
		self::assertSame( 0, $wakeup->requests );
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
final class ActivationRequirementsBooster extends Booster {
	public function __construct(
		CoreContainer $container,
		private readonly bool $sodium,
		private readonly bool $multisite
	) {
		parent::__construct( $container );
	}

	protected function sodium_available(): bool {
		return $this->sodium;
	}

	protected function is_multisite_installation(): bool {
		return $this->multisite;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
final class ActivationRequirementsDatabase {
	public int $installs = 0;

	public function install(): void {
		++$this->installs;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
final class FailingActivationDatabase extends Database {
	public int $installs = 0;

	public function __construct( private \Throwable $failure ) {
	}

	public function install(): void {
		++$this->installs;
		throw $this->failure;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- This exact fixture spy remains beside the contract it exercises; its existing class identity and load order are intentional.
final class ActivationRequirementsWakeup {
	public int $requests = 0;

	public function request(): string {
		++$this->requests;

		return 'scheduled';
	}
}
