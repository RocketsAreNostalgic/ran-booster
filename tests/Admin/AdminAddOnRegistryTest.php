<?php
/**
 * Contract tests for AdminAddOnRegistry and AdminAddOnTab registration boundaries.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RAN\Admin\AdminAddOnContext;
use RAN\Admin\AdminAddOnRegistry;
use RAN\Admin\AdminAddOnTab;
use RAN\Extension\ExtensionMetadata;
use RAN\Tests\Support\CapturesBoosterLog;

final class AdminAddOnRegistryTest extends TestCase {
	use CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_repository_admin_allowed'] = true;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$this->stop_log_capture();
		unset( $GLOBALS['ran_booster_repository_admin_allowed'] );
	}

	public function test_add_on_api_seven_construction_boundaries_do_not_expose_generic_logging(): void {
		$registry_parameters = array_map(
			static fn ( \ReflectionParameter $parameter ): string => $parameter->getName(),
			( new ReflectionMethod( AdminAddOnRegistry::class, '__construct' ) )->getParameters()
		);
		$context_parameters  = array_map(
			static fn ( \ReflectionParameter $parameter ): string => $parameter->getName(),
			( new ReflectionMethod( AdminAddOnContext::class, 'for_current_administrator' ) )->getParameters()
		);

		self::assertSame( array( 'add_on_api_version' ), $registry_parameters );
		self::assertNotContains( 'logging', $registry_parameters );
		self::assertNotContains( 'logger', $context_parameters );
		self::assertNotContains( 'facades', $context_parameters );
	}

	public function test_sealed_registry_provides_one_trusted_callable_tab(): void {
		$registry = new AdminAddOnRegistry( 17 );
		$rendered = array();
		$tab      = new AdminAddOnTab(
			'ran-booster-example',
			'example',
			'Example',
			static function ( AdminAddOnContext $context ) use ( &$rendered ): void {
				$rendered[] = $context->tab_key();
			},
			17,
			17,
			17,
			17
		);

		self::assertTrue( $registry->register( $tab ) );
		$registry->seal();
		$context = $registry->context_for(
			$tab,
			'https://example.test/wp-admin/admin.php?page=ran-booster&tab=example',
			'site'
		);
		$tab->render( $context );

		self::assertSame( array( $tab ), $registry->all() );
		self::assertSame( $tab, $registry->get( 'example' ) );
		self::assertSame( array( 'example' ), $rendered );
		self::assertSame( 'site', $context->scope() );
		self::assertSame( 17, $context->add_on_api_version() );
		self::assertSame( 17, $context->core_api_version() );
	}

	/** @return list<array{string, string}> */
	public static function invalid_tab_definitions(): array {
		return array(
			array( 'Uppercase', 'Valid label' ),
			array( '../path', 'Valid label' ),
			array( 'valid', '' ),
			array( 'valid', "Unsafe\nlabel" ),
			array( 'valid', str_repeat( 'x', 65 ) ),
		);
	}

	#[DataProvider( 'invalid_tab_definitions' )]
	public function test_tab_rejects_unsafe_keys_and_labels( string $key, string $label ): void {
		$this->expectException( InvalidArgumentException::class );

		new AdminAddOnTab( 'ran-booster-test', $key, $label, static function (): void {} );
	}

	public function test_registry_rejects_non_positive_api_version(): void {
		$this->expectException( LogicException::class );
		new AdminAddOnRegistry( 0 );
	}

	public function test_tab_rejects_a_facade_name_with_a_trailing_newline(): void {
		$this->expectException( InvalidArgumentException::class );
		new AdminAddOnTab( 'ran-booster-example', 'example', 'Example', static function (): void {}, facade_name: "example_service\n" );
	}

	public function test_registry_rejects_duplicate_and_late_registration(): void {
		$this->start_log_capture();
		$registry  = new AdminAddOnRegistry();
		$first     = $this->tab( 'first' );
		$duplicate = new AdminAddOnTab( 'ran-booster-other', 'first', 'Other First', static function (): void {} );

		self::assertTrue( $registry->register( $first ) );
		self::assertFalse( $registry->register( $duplicate ) );
		self::assertSame( array( $first ), $registry->all() );
		self::assertSame( $first, $registry->get( 'first' ) );
		self::assertSame(
			array( '[ran-booster] add-on tab registration refused {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","outcome_code":"duplicate_tab_key"}' ),
			$this->captured_log_lines()
		);

		$registry->seal();
		$this->expectException( LogicException::class );
		$registry->register( $this->tab( 'late' ) );
	}

	public function test_registry_allows_only_one_tab_per_add_on(): void {
		$this->start_log_capture();
		$registry = new AdminAddOnRegistry();
		$first    = $this->tab( 'first' );

		self::assertTrue( $registry->register( $first ) );
		self::assertFalse( $registry->register( new AdminAddOnTab( 'ran-booster-test', 'second', 'Second', static function (): void {} ) ) );
		self::assertSame( array( $first ), $registry->all() );
		self::assertSame(
			array( '[ran-booster] add-on tab registration refused {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","outcome_code":"duplicate_add_on_slug"}' ),
			$this->captured_log_lines()
		);
	}

	public function test_registry_rejects_undeclared_facade_and_incompatible_generation(): void {
		$this->start_log_capture();
		$registry = new AdminAddOnRegistry( 17 );
		$healthy  = new AdminAddOnTab( 'ran-booster-healthy', 'healthy', 'Healthy', static function (): void {}, 17, 17, 17, 17 );

		self::assertFalse(
			$registry->register(
				new AdminAddOnTab(
					'ran-booster-test',
					'needs-facade',
					'Needs facade',
					static function (): void {},
					17,
					17,
					17,
					17,
					'unknown_service'
				)
			)
		);
		self::assertFalse(
			$registry->register(
				new AdminAddOnTab( 'ran-booster-future', 'future', 'Future', static function (): void {}, 18, null, 18, null )
			)
		);
		self::assertTrue( $registry->register( $healthy ) );
		self::assertSame( array( $healthy ), $registry->all() );
		self::assertSame(
			array(
				'[ran-booster] add-on tab registration refused {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","outcome_code":"unapproved_facade"}',
				'[ran-booster] add-on tab registration refused {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","outcome_code":"incompatible_api_version"}',
			),
			$this->captured_log_lines()
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_throwing_registration_listener_is_caught_logged_and_still_seals_registry(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		$this->start_log_capture();

		$healthy_first = new AdminAddOnTab( 'ran-booster-healthy', 'healthy', 'Healthy', static function (): void {}, 17, 17, 17, 17 );
		$healthy_after = new AdminAddOnTab( 'ran-booster-later', 'later', 'Later', static function (): void {}, 17, 17, 17, 17 );
		add_action(
			'ran_booster_register_admin_tabs',
			static function ( AdminAddOnRegistry $registry ) use ( $healthy_first ): void {
				$registry->register( $healthy_first );
			},
			10
		);
		add_action(
			'ran_booster_register_admin_tabs',
			static function (): never {
				throw new \RuntimeException( 'third-party-addon-failure' );
			},
			20
		);
		add_action(
			'ran_booster_register_admin_tabs',
			static function ( AdminAddOnRegistry $registry ) use ( $healthy_after ): void {
				$registry->register( $healthy_after );
			},
			30
		);

		$registry = new AdminAddOnRegistry( 17 );
		$registry->dispatch_registration();

		self::assertSame( array( $healthy_first, $healthy_after ), $registry->all() );
		self::assertSame( $healthy_first, $registry->get( 'healthy' ) );
		self::assertSame( $healthy_after, $registry->get( 'later' ) );
		self::assertSame( 1, did_action( 'ran_booster_register_admin_tabs' ) );
		self::assertSame(
			array( '[ran-booster] add-on tab registration listener failed {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","exception_class":"RuntimeException","exception_code":"0"}' ),
			$this->captured_log_lines()
		);

		$this->expectException( LogicException::class );
		$registry->register( $this->tab( 'late' ) );
	}

	/** @return iterable<string, array{string}> */
	public static function isolated_service_ready_hooks(): iterable {
		yield 'admin interaction ready' => array( 'ran_booster_admin_interaction_ready' );
		yield 'portability ready' => array( 'ran_booster_portability_ready' );
	}

	#[DataProvider( 'isolated_service_ready_hooks' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_throwing_ready_hook_listener_is_logged_and_does_not_starve_same_or_later_priority_listeners( string $hook_name ): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		$this->start_log_capture();

		$received       = array();
		$facade         = new \stdClass();
		$throwing       = static function () use ( &$received ): never {
			$received[] = 'throwing-10';
			throw new \RuntimeException( 'broken-addon-listener' );
		};
		$same_priority  = static function ( object $arg ) use ( &$received, $facade ): void {
			self::assertSame( $facade, $arg );
			$received[] = 'healthy-same-10';
		};
		$later_priority = static function ( object $arg ) use ( &$received, $facade ): void {
			self::assertSame( $facade, $arg );
			$received[] = 'healthy-later-20';
		};

		add_action( $hook_name, $throwing, 10 );
		add_action( $hook_name, $same_priority, 10 );
		add_action( $hook_name, $later_priority, 20 );

		AdminAddOnRegistry::dispatch_isolated_action(
			$hook_name,
			static function () use ( $hook_name, $facade ): void {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Exercises the closed ran_booster_* ready hook pair selected by the data provider.
				do_action( $hook_name, $facade );
			},
			'add-on service listener failed',
			array(
				'source' => 'admin',
				'step'   => 'add_on_service_ready',
				'event'  => $hook_name,
			)
		);

		self::assertSame( array( 'throwing-10', 'healthy-same-10', 'healthy-later-20' ), $received );
		self::assertSame( 1, did_action( $hook_name ) );
		self::assertSame(
			array( '[ran-booster] add-on service listener failed {"source":"admin","step":"add_on_service_ready","event":"' . $hook_name . '","exception_class":"RuntimeException","exception_code":"0"}' ),
			$this->captured_log_lines()
		);
		self::assertSame(
			array( $throwing, $same_priority ),
			array_values( array_column( $GLOBALS['wp_filter'][ $hook_name ]->callbacks[10], 'function' ) )
		);
		self::assertSame(
			array( $later_priority ),
			array_values( array_column( $GLOBALS['wp_filter'][ $hook_name ]->callbacks[20], 'function' ) )
		);
	}

	public function test_context_cannot_be_created_for_an_unauthorized_user(): void {
		$GLOBALS['ran_booster_repository_admin_allowed'] = false;

		$this->expectException( LogicException::class );
		$this->context( 'example' );
	}

	public function test_renderer_rejects_another_tabs_context(): void {
		$this->expectException( LogicException::class );
		$this->tab( 'first' )->render( $this->context( 'other' ) );
	}

	public function test_tab_renders_only_inside_its_declared_api_bounds(): void {
		$tab = new AdminAddOnTab( 'ran-booster-test', 'compatible', 'Compatible', static function (): void {}, 7, 7, 7, 7 );

		self::assertFalse( $tab->supports( $this->context( 'compatible', 6, 7 ) ) );
		self::assertFalse( $tab->supports( $this->context( 'compatible', 7, 6 ) ) );
		self::assertTrue( $tab->supports( $this->context( 'compatible', 7, 7 ) ) );
	}

	public function test_tab_supports_optional_extension_metadata_with_null_default(): void {
		$legacy = new AdminAddOnTab( 'ran-booster-legacy', 'legacy', 'Legacy', static function (): void {} );
		self::assertNull( $legacy->extension() );

		$extension = new ExtensionMetadata(
			version: '2.0.0-beta.1',
			homepage_url: 'https://example.test/addon',
			short_label: 'Addon'
		);
		$tab       = new AdminAddOnTab(
			'ran-booster-example',
			'example',
			'Example',
			static function (): void {},
			17,
			17,
			17,
			17,
			null,
			$extension
		);

		self::assertSame( $extension, $tab->extension() );
	}

	private function tab( string $key ): AdminAddOnTab {
		return new AdminAddOnTab( 'ran-booster-test', $key, 'Label', static function (): void {} );
	}

	private function context( string $tab_key, int $core_api_version = 7, int $add_on_api_version = 7 ): AdminAddOnContext {
		return AdminAddOnContext::for_current_administrator(
			$tab_key,
			'https://example.test/wp-admin/admin.php?page=ran-booster',
			'site',
			$add_on_api_version,
			$core_api_version
		);
	}
}
