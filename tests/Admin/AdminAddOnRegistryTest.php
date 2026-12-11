<?php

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
	public function test_throwing_registration_listener_is_isolated_from_healthy_sibling_tab(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		$this->start_log_capture();

		$healthy         = new AdminAddOnTab( 'ran-booster-healthy', 'healthy', 'Healthy', static function (): void {}, 17, 17, 17, 17 );
		$partial         = new AdminAddOnTab( 'ran-booster-partial', 'partial', 'Partial', static function (): void {}, 17, 17, 17, 17 );
		$removed_ran     = false;
		$observed_hook   = null;
		$observed_doing  = false;
		$removable       = static function ( AdminAddOnRegistry $registry ) use ( &$removed_ran ): void {
			$removed_ran = true;
			$registry->register( new AdminAddOnTab( 'ran-booster-removed', 'removed', 'Removed', static function (): void {}, 17, 17, 17, 17 ) );
		};
		$autoload_throws = static function ( string $class_name ): void {
			if ( 'RAN_Test_Exploding_Addon_Autoloader' === $class_name ) {
				throw new \RuntimeException( 'autoloader-exploded' );
			}
		};
		spl_autoload_register( $autoload_throws );

		try {
			// Inject a throwing-autoloader entry and a missing callback directly into WP_Hook without rewriting callbacks.
			add_action(
				'ran_booster_register_admin_tabs',
				static function ( AdminAddOnRegistry $registry ) use ( $removable ): void {
					unset( $registry );
					// The same WP_Hook method remove_action() calls; development analysis also sees zero-argument remove_action() doubles.
					self::assertTrue( $GLOBALS['wp_filter']['ran_booster_register_admin_tabs']->remove_filter( 'ran_booster_register_admin_tabs', $removable, 20 ) );
				},
				5
			);
			$GLOBALS['wp_filter']['ran_booster_register_admin_tabs']->callbacks[8] = array(
				'exploding_autoloader' => array(
					'function'      => array( 'RAN_Test_Exploding_Addon_Autoloader', 'register' ),
					'accepted_args' => 1,
				),
				'missing_callback'     => array(
					'function'      => 'ran_booster_nonexistent_addon_callback',
					'accepted_args' => 1,
				),
			);
			add_action(
				'ran_booster_register_admin_tabs',
				static function ( AdminAddOnRegistry $registry ) use ( $partial ): void {
					// Registers a tab and then throws; its partial registration must be rolled back.
					self::assertTrue( $registry->register( $partial ) );
					throw new \RuntimeException( 'third-party-addon-failure' );
				},
				10
			);
			add_action(
				'ran_booster_register_admin_tabs',
				static function ( AdminAddOnRegistry $registry ) use ( $healthy, &$observed_hook, &$observed_doing ): void {
					$observed_hook  = current_filter();
					$observed_doing = doing_action( 'ran_booster_register_admin_tabs' );
					$registry->register( $healthy );
				},
				15
			);
			add_action( 'ran_booster_register_admin_tabs', $removable, 20 );

			$registry = new AdminAddOnRegistry( 17 );
			try {
				$registry->dispatch_registration_hook();
			} finally {
				$registry->seal();
			}

			self::assertSame( 1, did_action( 'ran_booster_register_admin_tabs' ) );
			self::assertSame( 'ran_booster_register_admin_tabs', $observed_hook );
			self::assertTrue( $observed_doing );
			self::assertFalse( doing_action( 'ran_booster_register_admin_tabs' ) );
			self::assertFalse( $removed_ran );
			self::assertNull( $registry->get( 'partial' ) );
			self::assertNull( $registry->get( 'removed' ) );
			self::assertSame( array( $healthy ), $registry->all() );
			self::assertSame( $healthy, $registry->get( 'healthy' ) );
			self::assertSame(
				array(
					'[ran-booster] add-on tab registration listener failed {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","exception_class":"RuntimeException","exception_code":"0"}',
					'[ran-booster] add-on tab registration listener failed {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","exception_class":"LogicException","exception_code":"0"}',
					'[ran-booster] add-on tab registration listener failed {"source":"admin","step":"add_on_tab_registration","event":"ran_booster_register_admin_tabs","exception_class":"RuntimeException","exception_code":"0"}',
				),
				$this->captured_log_lines()
			);
		} finally {
			spl_autoload_unregister( $autoload_throws );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_all_observer_attaching_or_replacing_registration_hook_still_dispatches_isolated(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		$this->start_log_capture();

		$healthy_a = new AdminAddOnTab( 'ran-booster-all-a', 'all-a', 'All A', static function (): void {}, 17, 17, 17, 17 );
		$healthy_b = new AdminAddOnTab( 'ran-booster-all-b', 'all-b', 'All B', static function (): void {}, 17, 17, 17, 17 );

		// Case 1: Hook is initially empty; 'all' observer attaches a throwing listener and a healthy sibling.
		add_action(
			'all',
			static function ( string $hook ) use ( $healthy_a ): void {
				if ( 'ran_booster_register_admin_tabs' !== $hook ) {
					return;
				}
				add_action(
					'ran_booster_register_admin_tabs',
					static function (): never {
						throw new \RuntimeException( 'attached-during-all' );
					},
					10
				);
				add_action(
					'ran_booster_register_admin_tabs',
					static function ( AdminAddOnRegistry $registry ) use ( $healthy_a ): void {
						$registry->register( $healthy_a );
					},
					10
				);
			}
		);

		$first = new AdminAddOnRegistry( 17 );
		$first->dispatch_registration_hook();
		$first->seal();

		self::assertFalse( doing_action( 'ran_booster_register_admin_tabs' ) );
		self::assertSame( array( $healthy_a ), $first->all() );

		// Case 2: 'all' observer replaces $wp_filter['ran_booster_register_admin_tabs'] with a fresh WP_Hook.
		unset( $GLOBALS['wp_filter']['all'] );
		add_action(
			'all',
			static function ( string $hook ) use ( $healthy_b ): void {
				if ( 'ran_booster_register_admin_tabs' !== $hook ) {
					return;
				}
				$replacement = new \WP_Hook();
				$replacement->add_filter(
					'ran_booster_register_admin_tabs',
					static function (): never {
						throw new \RuntimeException( 'replaced-hook-throws' );
					},
					10,
					1
				);
				$replacement->add_filter(
					'ran_booster_register_admin_tabs',
					static function ( AdminAddOnRegistry $registry ) use ( $healthy_b ): void {
						$registry->register( $healthy_b );
					},
					10,
					1
				);
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated test exercises an 'all' observer replacing the named WP_Hook object.
				$GLOBALS['wp_filter']['ran_booster_register_admin_tabs'] = $replacement;
			}
		);

		$second = new AdminAddOnRegistry( 17 );
		$second->dispatch_registration_hook();
		$second->seal();

		self::assertFalse( doing_action( 'ran_booster_register_admin_tabs' ) );
		self::assertSame( array( $healthy_b ), $second->all() );
		self::assertCount( 2, $this->captured_log_lines() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_dispatch_matches_wp_hook_current_priority_bucket_snapshot_semantics(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';

		$order         = array();
		$same_removed  = static function () use ( &$order ): void {
			$order[] = 'same_removed';
		};
		$same_added    = static function () use ( &$order ): void {
			$order[] = 'same_added';
		};
		$later_removed = static function () use ( &$order ): void {
			$order[] = 'later_removed';
		};
		$later_added   = static function () use ( &$order ): void {
			$order[] = 'later_added';
		};

		add_action(
			'ran_booster_register_admin_tabs',
			static function () use ( &$order, $same_removed, $same_added, $later_removed, $later_added ): void {
				$order[] = 'first';
				// Remove and add at the same priority (10) plus remove and add at a later priority (20).
				$GLOBALS['wp_filter']['ran_booster_register_admin_tabs']->remove_filter( 'ran_booster_register_admin_tabs', $same_removed, 10 );
				add_action( 'ran_booster_register_admin_tabs', $same_added, 10 );
				$GLOBALS['wp_filter']['ran_booster_register_admin_tabs']->remove_filter( 'ran_booster_register_admin_tabs', $later_removed, 20 );
				add_action( 'ran_booster_register_admin_tabs', $later_added, 20 );
			},
			10
		);
		add_action( 'ran_booster_register_admin_tabs', $same_removed, 10 );
		add_action( 'ran_booster_register_admin_tabs', $later_removed, 20 );

		$registry = new AdminAddOnRegistry( 17 );
		$registry->dispatch_registration_hook();
		$registry->seal();

		// Same-priority removed sibling still runs from the bucket snapshot; same-priority addition does not;
		// later-priority removal is skipped and later-priority addition runs.
		self::assertSame( array( 'first', 'same_removed', 'later_added' ), $order );
		self::assertFalse( doing_action( 'ran_booster_register_admin_tabs' ) );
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
