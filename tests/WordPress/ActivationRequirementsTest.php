<?php

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\AdoptionIdentity;
use RAN\Booster;
use RAN\Deployment\WordPressWorkerWakeup;
use RAN\Internal\CoreContainer;
use RAN\Storage\Database;
use RAN\Storage\DatabaseCompatibilityFailure;
use RAN\Storage\DatabaseLifecycleFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;

require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

final class ActivationRequirementsTest extends TestCase {

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'], $GLOBALS['ran_booster_test_wp_die_returns'], $GLOBALS['ran_booster_test_wp_die_messages'] );
	}

	/**
	 * @return array{
	 *     booster: Booster,
	 *     database: Database&object{installs: int},
	 *     wakeup: object{requests: int}
	 * }
	 */
	private function activation_fixture(
		bool $sodium = true,
		bool $multisite = false,
		?\Throwable $failure = null,
		?object $activity = null
	): array {
		$database  = new class( $failure ) extends Database {
			public int $installs = 0;

			public function __construct( private readonly ?\Throwable $failure ) {
				parent::__construct();
			}

			public function install(): void {
				++$this->installs;
				if ( null !== $this->failure ) {
					throw $this->failure;
				}
			}
		};
		$wakeup    = new class() {
			public int $requests = 0;

			public function request(): string {
				++$this->requests;

				return 'scheduled';
			}
		};
		$container = new CoreContainer();
		$container->bind( ActivityStore::class, $activity ?? new ActivityStore( new \stdClass() ) );
		$container->bind( Database::class, $database );
		$container->bind( WordPressWorkerWakeup::class, $wakeup );
		$booster = new class( $container, $sodium, $multisite ) extends Booster {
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
		};

		return array(
			'booster'  => $booster,
			'database' => $database,
			'wakeup'   => $wakeup,
		);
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
		$fixture = $this->activation_fixture( $sodium, $multisite, $failure );

		self::assertNull( $fixture['booster']->activate() );
		self::assertSame( $installs, $fixture['database']->installs );
		self::assertSame( 0, $fixture['wakeup']->requests );
		self::assertCount( 1, $GLOBALS['ran_booster_test_wp_die_messages'] );
		self::assertStringNotContainsString( 'private database detail', $GLOBALS['ran_booster_test_wp_die_messages'][0] );
	}

	public function test_supported_activation_installs_and_requests_wakeup(): void {
		$fixture = $this->activation_fixture();

		self::assertNull( $fixture['booster']->activate() );
		self::assertSame( 1, $fixture['database']->installs );
		self::assertSame( 1, $fixture['wakeup']->requests );
	}

	public function test_activity_schema_failure_does_not_block_activation_and_ready_schema_is_not_reinstalled(): void {
		$activity = new class() {
			public int $installs = 0;
			public bool $ready   = false;
			public function available(): bool {
				return $this->ready;
			}
			public function install(): bool {
				++$this->installs;
				return false;
			}
		};
		$fixture  = $this->activation_fixture( activity: $activity );

		$fixture['booster']->activate();
		$activity->ready = true;
		$fixture['booster']->activate();

		self::assertSame( 1, $activity->installs );
		self::assertSame( 2, $fixture['wakeup']->requests );
	}

	public function test_retention_never_treats_an_inventory_failure_as_an_empty_site(): void {
		$activity = new class() {
			public int $prunes        = 0;
			public int|false $removed = 0;
			public function available(): bool {
				return true;
			}
			/** @param array<array-key, mixed> $contexts */
			public function prune( array $contexts ): int|false {
				TestCase::assertSame( array(), $contexts );
				++$this->prunes;
				return $this->removed;
			}
		};
		$plugins  = new class() {
			public bool $fail = true;
			/** @return array<string, \RAN\Package> */
			public function all_deployment_plugins(): array {
				if ( $this->fail ) {
					throw new \RuntimeException( 'Inventory read failed.' );
				}
				return array();
			}

			/** @return list<array{identifier:string,slug:string,provider:string,credential_id:?string,adoption_token:string}> */
			public function unavailable_managed_adoption_records(): array {
				return array();
			}
		};
		$themes   = $this->createMock( ThemeRepository::class );
		$themes->expects( self::exactly( 4 ) )->method( 'all_deployment_themes' )->willReturn( array() );
		$container = new CoreContainer();
		$container->bind( ActivityStore::class, $activity );
		$container->bind( PluginRepository::class, $plugins );
		$container->bind( ThemeRepository::class, $themes );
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
		$plugin_token = AdoptionIdentity::create( 'gh', 'R_missing_plugin' );
		$theme_token  = AdoptionIdentity::create( 'bb', 'R_missing_theme' );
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
		$plugins      = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturn( array() );
		$plugins->method( 'unavailable_managed_adoption_records' )->willReturn(
			array(
				array(
					'identifier'     => 'missing-plugin/missing-plugin.php',
					'slug'           => 'missing-plugin',
					'provider'       => 'gh',
					'credential_id'  => 'profile_missing',
					'adoption_token' => $plugin_token,
				),
			)
		);
		$themes = $this->createStub( ThemeRepository::class );
		$themes->method( 'all_deployment_themes' )->willReturn( array() );
		$themes->method( 'unavailable_managed_adoption_records' )->willReturn(
			array(
				array(
					'identifier'     => 'missing-theme',
					'slug'           => 'missing-theme',
					'provider'       => 'bb',
					'credential_id'  => null,
					'adoption_token' => $theme_token,
				),
			)
		);
		$container = new CoreContainer();
		$container->bind( ActivityStore::class, $activity );
		$container->bind( PluginRepository::class, $plugins );
		$container->bind( ThemeRepository::class, $themes );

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
		$fixture = $this->activation_fixture( $sodium, $multisite );

		try {
			$fixture['booster']->activate();
			self::fail( 'Unsupported activation must terminate through wp_die().' );
		} catch ( \RuntimeException $failure ) {
			self::assertStringContainsString( $message, $failure->getMessage() );
		}

		self::assertSame( 0, $fixture['database']->installs );
		self::assertSame( 0, $fixture['wakeup']->requests );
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
		$fixture = $this->activation_fixture( failure: $failure );

		try {
			$fixture['booster']->activate();
			self::fail( 'Database activation failure must terminate through wp_die().' );
		} catch ( \RuntimeException $wp_die ) {
			self::assertSame( $failure->getMessage(), $wp_die->getMessage() );
		}

		self::assertSame( 1, $fixture['database']->installs );
		self::assertSame( 0, $fixture['wakeup']->requests );
	}

	public function test_active_wp_pusher_stops_activation_before_database_or_wakeup_side_effects(): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = array( 'wppusher/wppusher.php' );
		$fixture = $this->activation_fixture();

		try {
			$fixture['booster']->activate();
			self::fail( 'Concurrent package authority must stop activation through wp_die().' );
		} catch ( \RuntimeException $failure ) {
			self::assertStringContainsString( 'Deactivate WP Pusher', $failure->getMessage() );
		}

		self::assertSame( 0, $fixture['database']->installs );
		self::assertSame( 0, $fixture['wakeup']->requests );
	}
}
