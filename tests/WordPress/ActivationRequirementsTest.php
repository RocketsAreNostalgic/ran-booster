<?php
/**
 * Unit tests for Booster activation requirements and activity-retention pruning boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

require_once dirname( __DIR__ ) . '/Portability/WpPusherCoexistenceWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';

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
use RAN\Tests\Support\AssertsExceptions;

/** Verifies activation environment, coexistence, database failure boundaries, and activity-pruning safety. */
final class ActivationRequirementsTest extends TestCase {
	use AssertsExceptions;

	#[After]
	protected function tear_down(): void {
		unset( $GLOBALS['ran_booster_wp_pusher_active_plugins'], $GLOBALS['ran_booster_test_wp_die_returns'], $GLOBALS['ran_booster_test_wp_die_messages'] );
	}

	/** @return array<string, array{bool, bool, bool, ?\Throwable, int, ?string, bool}> */
	public static function blocked_activation_provider(): array {
		return array(
			'missing sodium'     => array( false, false, false, null, 0, 'requires the PHP Sodium extension', false ),
			'multisite'          => array( true, true, false, null, 0, 'not available on multisite', false ),
			'active wp pusher'   => array( true, false, true, null, 0, 'Deactivate WP Pusher', false ),
			'unsupported server' => array( true, false, false, new DatabaseCompatibilityFailure( 'unsupported_version' ), 1, null, true ),
			'blocked lifecycle'  => array( true, false, false, new DatabaseLifecycleFailure( 'schema_operation_failed' ), 1, null, true ),
		);
	}

	/** @return array<string, array{bool, bool, bool, ?\Throwable, int}> */
	public static function returning_handler_provider(): array {
		$cases = array();
		foreach ( self::blocked_activation_provider() as $label => $row ) {
			$cases[ $label ] = array_slice( $row, 0, 5 );
		}
		$cases['unexpected'] = array( true, false, false, new \RuntimeException( 'private database detail' ), 1 );

		return $cases;
	}

	#[DataProvider( 'returning_handler_provider' )]
	public function test_returning_die_handler_still_stops_activation( bool $sodium, bool $multisite, bool $wp_pusher, ?\Throwable $failure, int $installs ): void {
		$GLOBALS['ran_booster_test_wp_die_returns']      = true;
		$GLOBALS['ran_booster_test_wp_die_messages']     = array();
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = $wp_pusher ? array( 'wppusher/wppusher.php' ) : array();
		[ $booster, $database, $wakeup ]                 = $this->activation_fixture( $sodium, $multisite, $failure );

		self::assertNull( $booster->activate() );
		self::assertSame( $installs, $database->installs );
		self::assertSame( 0, $wakeup->requests );
		self::assertCount( 1, $GLOBALS['ran_booster_test_wp_die_messages'] );
		self::assertStringNotContainsString( 'private database detail', $GLOBALS['ran_booster_test_wp_die_messages'][0] );
	}

	#[DataProvider( 'blocked_activation_provider' )]
	public function test_blocked_fresh_activation_stops_through_wp_die_before_wakeup(
		bool $sodium,
		bool $multisite,
		bool $wp_pusher,
		?\Throwable $failure,
		int $expected_installs,
		?string $expected_substring,
		bool $exact_failure_message
	): void {
		$GLOBALS['ran_booster_wp_pusher_active_plugins'] = $wp_pusher ? array( 'wppusher/wppusher.php' ) : array();
		[ $booster, $database, $wakeup ]                 = $this->activation_fixture( $sodium, $multisite, $failure );

		$wp_die = self::assert_throws( \RuntimeException::class, $booster->activate( ... ), 'Blocked activation must terminate through wp_die().' );
		if ( $exact_failure_message && null !== $failure ) {
			self::assertSame( $failure->getMessage(), $wp_die->getMessage() );
		} elseif ( null !== $expected_substring ) {
			self::assertStringContainsString( $expected_substring, $wp_die->getMessage() );
		}
		self::assertSame( $expected_installs, $database->installs );
		self::assertSame( 0, $wakeup->requests );
	}

	public function test_supported_activation_and_activity_schema_install_behavior(): void {
		[ $booster, $database, $wakeup ] = $this->activation_fixture();
		self::assertNull( $booster->activate() );
		self::assertSame( 1, $database->installs );
		self::assertSame( 1, $wakeup->requests );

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

		[ $booster, , $wakeup ] = $this->activation_fixture( activity: $activity );
		$booster->activate();
		$activity->ready = true;
		$booster->activate();
		self::assertSame( 1, $activity->installs );
		self::assertSame( 2, $wakeup->requests );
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
		$plugins  = $this->createStub( PluginRepository::class );
		$plugins->method( 'all_deployment_plugins' )->willReturnOnConsecutiveCalls(
			self::throwException( new \RuntimeException( 'Inventory read failed.' ) ),
			array(),
			array(),
			array(),
			array()
		);
		$plugins->method( 'unavailable_managed_adoption_records' )->willReturn( array() );
		$themes = $this->createMock( ThemeRepository::class );
		$themes->expects( self::exactly( 4 ) )->method( 'all_deployment_themes' )->willReturn( array() );
		$booster = $this->booster_for_prune( $activity, $plugins, $themes );

		self::assert_throws( \RuntimeException::class, $booster->prune_activity( ... ), 'Unexpected inventory exceptions must propagate.', 'Inventory read failed.' );
		self::assertSame( 0, $activity->prunes );

		foreach ( array(
			array( 0, 1 ),
			array( 100, 21 ),
			array( 7, 22 ),
			array( false, 23 ),
		) as [ $removed, $expected_prunes ] ) {
			$activity->removed = $removed;
			$booster->prune_activity();
			self::assertSame( $expected_prunes, $activity->prunes );
		}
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
		$plugins      = $this->unavailable_repo_stub( PluginRepository::class, 'all_deployment_plugins', 'missing-plugin/missing-plugin.php', 'missing-plugin', 'gh', 'profile_missing', $plugin_token );
		$themes       = $this->unavailable_repo_stub( ThemeRepository::class, 'all_deployment_themes', 'missing-theme', 'missing-theme', 'bb', null, $theme_token );

		$this->booster_for_prune( $activity, $plugins, $themes )->prune_activity();

		self::assertSame(
			array(
				self::retention_context( 'plugin', 'missing-plugin/missing-plugin.php', $plugin_token ),
				self::retention_context( 'theme', 'missing-theme', $theme_token ),
			),
			$activity->captured
		);
	}

	/** @return array{0: Booster, 1: Database&object{installs: int}, 2: object{requests: int}} */
	private function activation_fixture( bool $sodium = true, bool $multisite = false, ?\Throwable $failure = null, ?object $activity = null ): array {
		$database = new class( $failure ) extends Database {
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
		$wakeup   = new class() {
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
			public function __construct( CoreContainer $container, private readonly bool $sodium, private readonly bool $multisite ) {
				parent::__construct( $container );
			}
			protected function sodium_available(): bool {
				return $this->sodium;
			}
			protected function is_multisite_installation(): bool {
				return $this->multisite;
			}
		};

		return array( $booster, $database, $wakeup );
	}

	/**
	 * @template T of PluginRepository|ThemeRepository
	 * @param class-string<T> $class_name
	 * @return T
	 */
	private function unavailable_repo_stub( string $class_name, string $list_method, string $identifier, string $slug, string $provider, ?string $credential_id, string $token ): object {
		$repo = $this->createStub( $class_name );
		$repo->method( $list_method )->willReturn( array() );
		$repo->method( 'unavailable_managed_adoption_records' )->willReturn(
			array(
				array(
					'identifier'     => $identifier,
					'slug'           => $slug,
					'provider'       => $provider,
					'credential_id'  => $credential_id,
					'adoption_token' => $token,
				),
			)
		);
		return $repo;
	}

	private function booster_for_prune( object $activity, PluginRepository $plugins, ThemeRepository $themes ): Booster {
		$container = new CoreContainer();
		$container->bind( ActivityStore::class, $activity );
		$container->bind( PluginRepository::class, $plugins );
		$container->bind( ThemeRepository::class, $themes );
		return new Booster( $container );
	}

	/** @return array<string, mixed> */
	private static function retention_context( string $type, string $identity, string $token ): array {
		return array(
			'subject_type'     => $type,
			'subject_identity' => $identity,
			'adoption_token'   => $token,
			'context'          => '',
			'purpose'          => null,
			'provenance'       => 'core',
			'actor'            => 0,
		);
	}
}
