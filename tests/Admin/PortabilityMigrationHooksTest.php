<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Transporter's two migration hooks: per-callback containment, tile and flow pairing, and the chooser state they choose.
 */
#[RunTestsInSeparateProcesses]
final class PortabilityMigrationHooksTest extends TestCase {

	private const MODES = 'ran_booster_portability_render_migration_modes';

	private const FLOWS = 'ran_booster_portability_render_migration_flows';

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		parent::setUp();
		// Only this test's own process loads the doubles: the plugin API first, so the view dispatches through a WP_Hook as WordPress does.
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WPHTMLTagProcessor.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	}

	public function test_without_a_migrator_the_chooser_links_to_extensions_in_one_row_of_three(): void {
		foreach ( array( array(), array( self::MODES => array( static function (): void {} ) ) ) as $listeners ) {
			[ $html ] = $this->render( $listeners );
			$xpath    = $this->xpath( $html );

			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(concat(" ", @class, " "), " ran-booster-portability__mode-options--native ")])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")])' ) );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")])' ) );
			self::assertSame( 2.0, $xpath->evaluate( 'count(//*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode])' ) );
			$link = $xpath->query( '//*[contains(@class, "ran-booster-portability__mode-options--native")]/a[contains(concat(" ", @class, " "), " ran-booster-portability__mode--extensions ")]' );
			self::assertInstanceOf( \DOMNodeList::class, $link );
			self::assertCount( 1, $link );
			$link = $link->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $link );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-extensions', $link->getAttribute( 'href' ) );
			foreach ( array( 'aria-pressed', 'aria-controls', 'aria-expanded', 'data-portability-mode' ) as $attribute ) {
				self::assertFalse( $link->hasAttribute( $attribute ) );
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property in camelCase.
			self::assertSame( 'Browse extensions Extensions add migration from other tools.', trim( (string) preg_replace( '/\s+/', ' ', $link->textContent ) ) );
			self::assertSame( 2, substr_count( $html, 'data-portability-mode=' ) );
		}
	}

	public function test_extensions_link_uses_the_network_admin_on_multisite(): void {
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		[ $html ]                                      = $this->render( array() );

		self::assertStringContainsString( 'href="https://example.test/wp-admin/network/admin.php?page=ran-booster-extensions"', $html );
	}

	public function test_a_paired_migrator_replaces_the_extensions_link_in_the_two_column_state(): void {
		$arguments      = null;
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					function () use ( &$arguments ): void {
						$arguments = func_get_args();
						$this->printer( $this->tile( 'fixture' ) )();
					},
				),
				self::FLOWS => array( $this->printer( $this->flow( 'fixture' ) ) ),
			)
		);
		$xpath          = $this->xpath( $html );

		// Core passes no data; WordPress supplies its usual empty placeholder to a one-argument listener.
		self::assertSame( array( '' ), $arguments );
		self::assertSame( array(), $log );
		self::assertStringNotContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertStringNotContainsString( 'ran-booster-portability__mode-options--native', $html );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")]/*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode="export" or @data-portability-mode="import"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")]/*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="fixture" and @aria-controls="ran-booster-portability-fixture"])' ) );
		$positions = array_map( static fn ( string $needle ): int => (int) strpos( $html, $needle ), array( 'data-portability-mode="export"', 'data-portability-mode="import"', 'data-portability-mode="fixture"', 'id="ran-booster-portability-fixture"' ) );
		$sorted    = $positions;
		sort( $sorted );
		self::assertSame( $sorted, $positions );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability ")]/*[@id="ran-booster-portability-fixture" and @hidden and contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability__flow ")])' ) );
	}

	public function test_each_well_formed_migrator_renders_its_pair(): void {
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array( $this->printer( $this->tile( 'alpha' ) ), $this->printer( $this->tile( 'beta' ) ) ),
				self::FLOWS => array( $this->printer( $this->flow( 'beta' ) ), $this->printer( $this->flow( 'alpha' ) ) ),
			)
		);

		self::assertSame( array(), $log );
		self::assertSame( 2.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode])' ) );
		self::assertLessThan( (int) strpos( $html, 'data-portability-mode="beta"' ), (int) strpos( $html, 'data-portability-mode="alpha"' ) );
		foreach ( array( 'alpha', 'beta' ) as $mode ) {
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-' . $mode . '"' ) );
		}
	}

	public function test_migration_hooks_keep_wordpress_dispatch_semantics(): void {
		$seen     = array();
		$all      = array();
		$restored = null;
		$removed  = $this->printer( $this->tile( 'removed' ) );
		$late     = $this->printer( $this->tile( 'late' ) );
		$before   = did_action( self::MODES );
		add_action(
			'all',
			static function ( string $hook ) use ( &$all ): void {
				$all[] = $hook;
			}
		);
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					function () use ( &$seen, $removed, $late ): void {
						$seen = array( doing_action( self::MODES ), did_action( self::MODES ), current_filter() );
						// The same WP_Hook method remove_action() calls; the development analysis also sees zero-argument remove_action() doubles.
						$GLOBALS['wp_filter'][ self::MODES ]->remove_filter( self::MODES, $removed, 12 );
						add_action( self::MODES, $late, 11 );
						$this->printer( $this->tile( 'alpha' ) )();
					},
					static function (): void {},
					$removed,
				),
				self::FLOWS => array(
					function () use ( &$restored, $late ): void {
						// By the time the flows hook runs, WordPress holds the add-on's own callables again.
						$functions = array();
						foreach ( $GLOBALS['wp_filter'][ self::MODES ]->callbacks as $entries ) {
							foreach ( $entries as $entry ) {
								$functions[] = array_key_exists( 'ran_booster_listener', $entry ) ? null : $entry['function'];
							}
						}
						$restored = ! in_array( null, $functions, true ) && in_array( $late, $functions, true );
						$this->printer( $this->flow( 'alpha' ) )();
					},
					$this->printer( $this->flow( 'late' ) ),
				),
			)
		);

		self::assertSame( array( true, $before + 1, self::MODES ), $seen );
		self::assertContains( self::MODES, $all );
		self::assertContains( self::FLOWS, $all );
		self::assertTrue( $restored );
		self::assertSame( array(), $log );
		// The late listener ran in the same pass and was contained like the others; the removed one never ran.
		self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="late"])' ) );
		self::assertStringNotContainsString( 'data-portability-mode="removed"', $html );
	}

	/**
	 * @return array<string, array{0: int}>
	 */
	public static function all_hook_priorities(): array {
		return array(
			'ordinary priority'            => array( 5 ),
			'the lowest possible priority' => array( PHP_INT_MIN ),
		);
	}

	#[DataProvider( 'all_hook_priorities' )]
	public function test_a_listener_added_from_the_all_hook_to_an_empty_migration_hook_renders( int $priority ): void {
		add_action(
			'all',
			function ( string $hook ) use ( $priority ): void {
				if ( self::MODES === $hook ) {
					add_action( self::MODES, $this->printer( $this->tile( 'alpha' ) ), $priority );
				} elseif ( self::FLOWS === $hook ) {
					add_action( self::FLOWS, $this->printer( $this->flow( 'alpha' ) ), $priority );
				}
			}
		);
		[ $html, $log ] = $this->render( array() );

		self::assertSame( array(), $log );
		self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="alpha"])' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-alpha"' ) );
	}

	#[DataProvider( 'all_hook_priorities' )]
	public function test_a_failing_listener_added_from_the_all_hook_is_contained( int $priority ): void {
		add_action(
			'all',
			static function ( string $hook ) use ( $priority ): void {
				if ( self::MODES === $hook ) {
					add_action(
						self::MODES,
						static function (): void {
							echo 'all-canary';
							throw new \RuntimeException( 'fixture failure' );
						},
						$priority
					);
				}
			}
		);
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array( $this->printer( $this->tile( 'alpha' ) ) ),
				self::FLOWS => array( $this->printer( $this->flow( 'alpha' ) ) ),
			)
		);

		// The failure never escaped WordPress's dispatch, so the hook finished and left the filter stack.
		self::assertFalse( doing_action( self::MODES ) );
		self::assertFalse( current_filter() );
		self::assertStringNotContainsString( 'all-canary', $html );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="alpha"' ) );
		self::assertSame( array( $this->failure( 'modes' ) ), $log );
	}

	public function test_a_failing_migrator_loses_only_its_own_output_and_is_logged_once(): void {
		$level          = ob_get_level();
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					$this->printer( $this->tile( 'alpha' ) ),
					static function (): void {
						echo 'failure-canary-outer';
						ob_start();
						echo 'failure-canary-nested';
						throw new \RuntimeException( 'fixture failure' );
					},
					$this->printer( $this->tile( 'gamma' ) ),
				),
				self::FLOWS => array( $this->printer( $this->flow( 'alpha' ) ), $this->printer( $this->flow( 'gamma' ) ) ),
			)
		);

		self::assertSame( $level, ob_get_level() );
		self::assertStringNotContainsString( 'failure-canary', $html );
		self::assertStringNotContainsString( 'fixture failure', $html );
		foreach ( array( 'alpha', 'gamma' ) as $mode ) {
			self::assertSame( 1, substr_count( $html, 'data-portability-mode="' . $mode . '"' ) );
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-' . $mode . '"' ) );
		}
		self::assertSame( array( $this->failure( 'modes' ) ), $log );
	}

	public function test_a_failing_lone_migrator_leaves_the_extensions_link(): void {
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					static function (): void {
						echo 'failure-canary';
						throw new \RuntimeException( 'fixture failure' );
					},
				),
			)
		);

		self::assertStringNotContainsString( 'failure-canary', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode-options--native', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertSame( array( $this->failure( 'modes' ) ), $log );
	}

	public function test_open_buffers_left_by_a_migrator_are_collected_with_its_output(): void {
		$level          = ob_get_level();
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					function (): void {
						ob_start();
						$this->printer( $this->tile( 'alpha' ) )();
					},
				),
				self::FLOWS => array( $this->printer( $this->flow( 'alpha' ) ) ),
			)
		);

		self::assertSame( $level, ob_get_level() );
		self::assertSame( array(), $log );
		self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="alpha"])' ) );
	}

	public function test_a_buffer_with_a_throwing_handler_is_contained_to_its_callback(): void {
		$level          = ob_get_level();
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					function (): void {
						$this->printer( $this->tile( 'broken' ) )();
						ob_start(
							static function (): string {
								throw new \RuntimeException( 'handler failure' );
							}
						);
						echo 'handler-canary';
					},
					$this->printer( $this->tile( 'alpha' ) ),
				),
				self::FLOWS => array( $this->printer( $this->flow( 'broken' ) ), $this->printer( $this->flow( 'alpha' ) ) ),
			)
		);

		self::assertSame( $level, ob_get_level() );
		self::assertStringNotContainsString( 'handler-canary', $html );
		self::assertStringNotContainsString( 'data-portability-mode="broken"', $html );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="alpha"' ) );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="export"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-import"' ) );
		self::assertSame( array( $this->failure( 'modes' ), $this->dropped( 'flows', 'unpaired' ) ), $log );
	}

	public function test_output_printed_after_closing_cores_buffer_never_reaches_the_page(): void {
		$level          = ob_get_level();
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					static function (): void {
						ob_end_clean();
						echo 'escaped-canary';
						throw new \RuntimeException( 'fixture failure' );
					},
					$this->printer( $this->tile( 'alpha' ) ),
				),
				self::FLOWS => array( $this->printer( $this->flow( 'alpha' ) ) ),
			)
		);

		self::assertSame( $level, ob_get_level() );
		self::assertStringNotContainsString( 'escaped-canary', $html );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="alpha"' ) );
		self::assertSame( array( $this->failure( 'modes' ) ), $log );
	}

	/**
	 * @return array<string, array{0: string, 1: list<string>, 2: bool}>
	 */
	public static function unremovable_buffers(): array {
		return array(
			'cleanable buffer'              => array( 'cleanable', array(), false ),
			'text printed before it opened' => array( 'printed-first', array( 'printed-first-canary' ), false ),
			'buffer that cannot be cleaned' => array( 'uncleanable', array( 'stuck-canary' ), false ),
			// The callback's one failure line records the exception; cleanup still stops at the stuck buffer quietly.
			'callback that throws'          => array( 'throwing', array(), true ),
		);
	}

	/**
	 * @param list<string> $escaped Bytes PHP cannot suppress: they sit below or inside the stuck buffer until exit.
	 * @param bool         $throws  Whether the callback throws after opening the buffer.
	 */
	#[DataProvider( 'unremovable_buffers' )]
	public function test_a_buffer_that_may_not_be_removed_drops_its_callback_without_diagnostics( string $variant, array $escaped, bool $throws ): void {
		$pipes = array();
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- A non-removable buffer would stall PHPUnit's own buffer cleanup, so the probe runs in a PHP process of its own.
		$process = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', __DIR__ . '/portability-unremovable-buffer.php', $variant ),
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		$errors = (string) stream_get_contents( $pipes[2] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the probe's own pipes.
		fclose( $pipes[1] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the probe's own pipes.
		fclose( $pipes[2] );
		[ $report, $html ] = explode( "\n", $output, 2 ) + array( '', '' );

		self::assertSame( 0, proc_close( $process ) );
		self::assertSame( '', $errors );
		self::assertSame(
			array(
				'diagnostics' => array(),
				'log'         => array( $throws ? $this->failure( 'modes' ) : $this->dropped( 'modes', 'unremovable_buffer' ) ),
			),
			json_decode( $report, true )
		);
		$xpath = $this->xpath( $html );
		$page  = (int) strpos( $html, '<section class="ran-booster-page-shell' );
		// The rejected tile never joins the chooser; Create, Open and the healthy pair still render.
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options")]//*[@data-portability-mode="stuck"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="alpha"])' ) );
		foreach ( array( 'export', 'import' ) as $mode ) {
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode="' . $mode . '"])' ) );
		}
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-alpha"' ) );
		// PHP cannot unwind past a non-removable buffer, so the bytes below it, or in it when it is not cleanable, reach the response at exit, ahead of the page.
		foreach ( array( 'printed-first-canary', 'stuck-canary' ) as $canary ) {
			if ( in_array( $canary, $escaped, true ) ) {
				self::assertSame( 1, substr_count( $html, $canary ) );
				self::assertLessThan( $page, (int) strpos( $html, $canary ) );
			} else {
				self::assertStringNotContainsString( $canary, $html );
			}
		}
	}

	public function test_unpaired_tiles_and_flows_are_dropped_and_logged(): void {
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array( $this->printer( $this->tile( 'tile-only' ) ) ),
				self::FLOWS => array( $this->printer( $this->flow( 'flow-only' ) ), $this->printer( '<p>Guidance without a flow root</p>' ) ),
			)
		);

		self::assertStringNotContainsString( 'tile-only', $html );
		self::assertStringNotContainsString( 'flow-only', $html );
		self::assertStringNotContainsString( 'Guidance without a flow root', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertSame( array( $this->dropped( 'flows', 'invalid' ), $this->dropped( 'modes', 'unpaired' ), $this->dropped( 'flows', 'unpaired' ) ), $log );
	}

	/**
	 * @return array<string, array{0: array<string, list<string|null>>, 1: list<string>}>
	 */
	public static function contested_modes(): array {
		$tile_a = '<button data-portability-mode="foo">Tile A</button>';
		$tile_b = '<button data-portability-mode="foo">Tile B</button>';
		$flow_a = '<section class="ran-booster-portability__flow" id="ran-booster-portability-foo" hidden>Flow A</section>';
		$flow_b = '<section class="ran-booster-portability__flow" id="ran-booster-portability-foo" hidden>Flow B</section>';

		return array(
			'same order'          => array(
				array(
					'modes' => array( $tile_a, $tile_b ),
					'flows' => array( $flow_a, $flow_b ),
				),
				array( 'duplicate', 'duplicate', 'duplicate', 'duplicate' ),
			),
			'reversed flow order' => array(
				array(
					'modes' => array( $tile_a, $tile_b ),
					'flows' => array( $flow_b, $flow_a ),
				),
				array( 'duplicate', 'duplicate', 'duplicate', 'duplicate' ),
			),
			'one half from A'     => array(
				array(
					'modes' => array( $tile_a, $tile_b ),
					'flows' => array( $flow_b ),
				),
				array( 'duplicate', 'duplicate', 'duplicate' ),
			),
			'A flow throws'       => array(
				array(
					'modes' => array( $tile_a, $tile_b ),
					'flows' => array( null, $flow_b ),
				),
				array( 'duplicate', 'duplicate', 'duplicate' ),
			),
		);
	}

	/**
	 * @param array<string, list<string|null>> $markup Each hook's callback output in priority order; null throws.
	 * @param list<string> $codes Expected drop codes, tiles first.
	 */
	#[DataProvider( 'contested_modes' )]
	public function test_a_mode_claimed_twice_on_either_hook_renders_no_half( array $markup, array $codes ): void {
		$listeners = array();
		foreach ( array(
			'modes' => self::MODES,
			'flows' => self::FLOWS,
		) as $kind => $hook ) {
			$listeners[ $hook ] = array_map(
				fn ( ?string $chunk ): \Closure => null === $chunk ? static function (): void {
					throw new \RuntimeException( 'fixture failure' );
				} : $this->printer( $chunk ),
				$markup[ $kind ]
			);
		}
		[ $html, $log ] = $this->render( $listeners );

		self::assertStringNotContainsString( 'data-portability-mode="foo"', $html );
		self::assertStringNotContainsString( 'ran-booster-portability-foo', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html );
		$kinds = array_merge( array_fill( 0, count( $markup['modes'] ), 'modes' ), array_fill( 0, count( $codes ) - count( $markup['modes'] ), 'flows' ) );
		$drops = array_map( fn ( string $kind, string $code ): string => $this->dropped( $kind, $code ), $kinds, $codes );
		self::assertSame( $drops, array_values( array_filter( $log, static fn ( string $line ): bool => str_contains( $line, 'markup dropped' ) ) ) );
	}

	public function test_a_contested_mode_does_not_hide_an_uncontested_pair(): void {
		[ $html ] = $this->render(
			array(
				self::MODES => array( $this->printer( $this->tile( 'foo' ) ), $this->printer( $this->tile( 'foo' ) ), $this->printer( $this->tile( 'wp-pusher' ) ) ),
				self::FLOWS => array( $this->printer( $this->flow( 'foo' ) ), $this->printer( $this->flow( 'wp-pusher' ) ) ),
			)
		);

		self::assertStringNotContainsString( 'data-portability-mode="foo"', $html );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="wp-pusher"' ) );
		self::assertStringNotContainsString( 'ran-booster-portability__mode--extensions', $html );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function mode_names(): array {
		return array(
			'one letter'         => array( 'a', true ),
			'one digit'          => array( '7', true ),
			'hyphenated'         => array( 'wp-pusher', true ),
			'letters and digits' => array( 'a1-b2-c3', true ),
			'64 characters'      => array( str_repeat( 'a', 64 ), true ),
			'leading hyphen'     => array( '-a', false ),
			'underscore'         => array( 'another_mode', false ),
			'uppercase'          => array( 'Alpha', false ),
			'65 characters'      => array( str_repeat( 'a', 65 ), false ),
			'decoded newline'    => array( 'foo&#10;', false ),
			'space'              => array( 'a b', false ),
			'empty'              => array( '', false ),
		);
	}

	#[DataProvider( 'mode_names' )]
	public function test_mode_names_follow_one_grammar( string $mode, bool $renders ): void {
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array( $this->printer( $this->tile( $mode ) ) ),
				self::FLOWS => array( $this->printer( $this->flow( $mode ) ) ),
			)
		);

		self::assertSame( $renders ? 1.0 : 0.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button)' ) );
		self::assertSame( $renders ? array() : array( $this->dropped( 'modes', 'invalid' ), $this->dropped( 'flows', 'invalid' ) ), $log );
	}

	public function test_modes_beginning_with_a_segment_of_cores_own_ids_are_reserved(): void {
		$portability_html = $this->render_portability_id_fixture();

		$ids      = array();
		$segments = array();
		$id_nodes = $this->xpath( $portability_html )->query( '//*[@id]' );
		self::assertInstanceOf( \DOMNodeList::class, $id_nodes );
		foreach ( $id_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			$id = $node->getAttribute( 'id' );
			if ( str_starts_with( $id, 'ran-booster-portability-' ) ) {
				$ids[]      = $id;
				$segments[] = explode( '-', substr( $id, strlen( 'ran-booster-portability-' ) ) )[0];
			}
		}
		foreach ( array(
			'ran-booster-portability-export-credential-0-0',
			'ran-booster-portability-export-package-0',
			'ran-booster-portability-import-apply-file',
			'ran-booster-portability-import-apply-password',
			'ran-booster-portability-credential-lookup-storage-1',
		) as $conditional_id ) {
			self::assertContains( $conditional_id, $ids );
		}
		$segments = array_values( array_unique( $segments ) );
		sort( $segments );
		self::assertSame(
			array( 'credential', 'credentials', 'export', 'file', 'heading', 'import', 'mode', 'package', 'password', 'review', 'target' ),
			$segments
		);

		foreach ( array_merge( $segments, array( 'mode-heading', 'export-later', '&#105;mport' ) ) as $mode ) {
			[ $html, $log ] = $this->render(
				array(
					self::MODES => array( $this->printer( $this->tile( $mode, 'Reserved tile' ) ) ),
					self::FLOWS => array( $this->printer( $this->flow( $mode, 'Reserved flow' ) ) ),
				)
			);

			self::assertStringNotContainsString( 'Reserved', $html, $mode );
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-mode-heading"' ), $mode );
			self::assertSame( array( $this->dropped( 'modes', 'reserved' ), $this->dropped( 'flows', 'reserved' ) ), $log, $mode );
		}
	}

	private function render_portability_id_fixture(): string {
		$portability_native_review_html             = $this->render_review_fixture();
		$portability_export_rows                    = array(
			array(
				'type'       => 'plugin',
				'identifier' => 'example/example.php',
				'name'       => 'Example Plugin',
			),
		);
		$portability_export_unavailable             = false;
		$portability_export_credential_groups       = array(
			array(
				'code'        => 'gh',
				'label'       => 'GitHub',
				'credentials' => array(
					array(
						'id'        => 'cred-1',
						'label'     => 'Deployment token',
						'available' => true,
					),
					array(
						'id'        => 'cred-2',
						'label'     => 'Config token',
						'available' => false,
						'reason'    => 'configuration',
					),
				),
			),
		);
		$portability_export_credentials_unavailable = false;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability.php';

		return (string) ob_get_clean();
	}

	private function render_review_fixture(): string {
		$choice                      = array(
			array(
				'id'    => 'saved-gh',
				'label' => 'Saved GitHub token',
			),
		);
		$portability_credential_rows = array(
			array(
				'ordinal'           => 0,
				'provider'          => 'gh',
				'provider_label'    => 'GitHub',
				'label'             => 'Deployment token',
				'action'            => 'import',
				'decision_required' => true,
				'proposed_count'    => 1,
				'target_choices'    => $choice,
			),
			array(
				'ordinal'            => 1,
				'role'               => 'lookup',
				'provider'           => 'gh',
				'provider_label'     => 'GitHub',
				'label'              => 'Public lookup token',
				'decision_required'  => true,
				'import_unavailable' => true,
				'target_choices'     => $choice,
			),
		);
		$portability_review_rows     = array(
			array(
				'name'                => 'Example Plugin',
				'identifier'          => 'example/example.php',
				'type'                => 'Plugin',
				'action'              => 'install',
				'repository_conflict' => true,
				'update_uri_warning'  => 'Update URI differs.',
				'credential'          => array( 'choices' => $choice ),
			),
			array(
				'name'                     => 'Adopted Theme',
				'identifier'               => 'adopted-theme',
				'type'                     => 'Theme',
				'action'                   => 'adopt',
				'adopt_unavailable_reason' => 'Cannot connect.',
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability-review.php';

		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public static function malformed_markup(): array {
		$tile = '<button data-portability-mode="alpha">Alpha</button>';
		$flow = '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><h3 id="ran-booster-portability-alpha-heading">Alpha</h3></section>';

		return array(
			'flow with a mode control'         => array( $tile, '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><button data-portability-mode="export">Again</button></section>', 'flows' ),
			'tile with a flow root'            => array( $tile . '<section class="ran-booster-portability__flow" id="ran-booster-portability-import" hidden></section>', $flow, 'modes' ),
			'flow repeating its root id'       => array( $tile, '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><div id="ran-booster-portability-alpha"></div></section>', 'flows' ),
			'flow with two flow roots'         => array( $tile, $flow . '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha-more" hidden></section>', 'flows' ),
			'tile with two mode controls'      => array( $tile . '<button data-portability-mode="alpha-more">More</button>', $flow, 'modes' ),
			'tile with a core id'              => array( '<button data-portability-mode="alpha"><span id="ran-booster-portability-export-heading"></span></button>', $flow, 'modes' ),
			'tile taking the flow root id'     => array( '<button data-portability-mode="alpha" id="ran-booster-portability-alpha">Alpha</button>', $flow, 'modes' ),
			'flow with a core id'              => array( $tile, '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><h3 id="ran-booster-portability-mode-heading">Alpha</h3></section>', 'flows' ),
			'flow root outside core namespace' => array( $tile, '<section class="ran-booster-portability__flow" id="alpha" hidden></section>', 'flows' ),
		);
	}

	#[DataProvider( 'malformed_markup' )]
	public function test_malformed_chooser_markup_is_dropped( string $tile, string $flow, string $invalid ): void {
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array( $this->printer( $tile ) ),
				self::FLOWS => array( $this->printer( $flow ) ),
			)
		);

		self::assertSame( 1, substr_count( $html, 'data-portability-mode="export"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-import"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-mode-heading"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-export-heading"' ) );
		self::assertStringNotContainsString( 'data-portability-mode="alpha"', $html );
		self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html );
		$valid = 'modes' === $invalid ? 'flows' : 'modes';
		self::assertSame( array( $this->dropped( $invalid, 'invalid' ), $this->dropped( $valid, 'unpaired' ) ), $log );
	}

	public function test_a_flow_keeps_its_own_nested_field_and_heading_ids(): void {
		$flow           = '<section class="ran-booster-portability__flow ran-booster-wp-pusher-migrator" id="ran-booster-portability-wp-pusher" aria-labelledby="ran-booster-portability-wp-pusher-heading" hidden>'
			. '<h3 id="ran-booster-portability-wp-pusher-heading" tabindex="-1">Migrate from WP Pusher</h3>'
			. '<label for="ran-booster-wp-pusher-token">Token</label><input id="ran-booster-wp-pusher-token" type="password">'
			. '</section>';
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array( $this->printer( '<button type="button" class="ran-booster-portability__mode" data-portability-mode="wp-pusher" aria-controls="ran-booster-portability-wp-pusher" aria-expanded="false" aria-pressed="false">Migrate from WP Pusher</button>' ) ),
				self::FLOWS => array( $this->printer( $flow ) ),
			)
		);

		self::assertSame( array(), $log );
		self::assertStringContainsString( $flow, $html );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="wp-pusher"' ) );
	}

	public function test_pairs_that_print_the_same_core_namespace_id_both_drop(): void {
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array( $this->printer( $this->tile( 'alpha' ) ), $this->printer( $this->tile( 'alpha-heading' ) ), $this->printer( $this->tile( 'beta' ) ) ),
				// The alpha flow nests ran-booster-portability-alpha-heading, which is the alpha-heading flow's root.
				self::FLOWS => array( $this->printer( $this->flow( 'alpha' ) ), $this->printer( $this->flow( 'alpha-heading' ) ), $this->printer( $this->flow( 'beta' ) ) ),
			)
		);

		self::assertStringNotContainsString( 'data-portability-mode="alpha', $html );
		self::assertStringNotContainsString( 'id="ran-booster-portability-alpha', $html );
		// The beta pair keeps its own nested heading ID.
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="beta"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-beta-heading"' ) );
		self::assertSame( array( $this->dropped( 'modes', 'duplicate' ), $this->dropped( 'flows', 'duplicate' ), $this->dropped( 'modes', 'duplicate' ), $this->dropped( 'flows', 'duplicate' ) ), $log );
	}

	private function printer( string $markup ): \Closure {
		return static function () use ( $markup ): void {
			echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prints fixed add-on fixture markup to exercise Core's capture.
		};
	}

	private function tile( string $mode, string $label = 'Fixture migration' ): string {
		return '<button type="button" class="ran-booster-portability__mode" data-portability-mode="' . $mode . '" aria-controls="ran-booster-portability-' . $mode . '" aria-expanded="false" aria-pressed="false">' . $label . '</button>';
	}

	private function flow( string $mode, string $label = 'Fixture flow' ): string {
		return '<section class="ran-booster-portability__flow fixture-migration" id="ran-booster-portability-' . $mode . '" hidden><h3 id="ran-booster-portability-' . $mode . '-heading">' . $label . '</h3></section>';
	}

	private function failure( string $kind ): string {
		return '[ran-booster] portability extension rendering failed {"step":"portability_migration_' . $kind . '_render","exception_class":"RuntimeException","exception_code":"0"}';
	}

	private function dropped( string $kind, string $code ): string {
		return '[ran-booster] portability extension markup dropped {"step":"portability_migration_' . $kind . '_render","outcome_code":"' . $code . '"}';
	}

	private function xpath( string $html ): \DOMXPath {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );

		return new \DOMXPath( $document );
	}

	/**
	 * Registers each listener with add_action() at ascending priorities, renders the page and returns its Booster log lines.
	 *
	 * @param array<string, list<callable>> $listeners Callbacks per migration hook, in priority order.
	 * @return array{0: string, 1: list<string>}
	 */
	private function render( array $listeners ): array {
		$directory = sys_get_temp_dir() . '/ran-booster-portability-log-' . bin2hex( random_bytes( 4 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new \RAN\Logging\TemporaryDebugCapture( $directory . '/secrets.json' );
		$capture->start();
		\RAN\Logging\BoosterLogger::configure_capture( $capture );
		foreach ( $listeners as $hook => $callbacks ) {
			foreach ( $callbacks as $index => $callback ) {
				add_action( $hook, $callback, 10 + $index );
			}
		}

		try {
			$portability_review_rows                    = array();
			$portability_credential_rows                = array();
			$portability_export_rows                    = array();
			$portability_export_unavailable             = false;
			$portability_export_credential_groups       = array();
			$portability_export_credentials_unavailable = false;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/portability.php';
			$html = (string) ob_get_clean();
			$log  = array_values( array_map( 'strval', array_column( $capture->snapshot()['entries'], 'line' ) ) );
		} finally {
			\RAN\Logging\BoosterLogger::configure_capture( null );
			foreach ( array_keys( $listeners ) as $hook ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
			}
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}

		return array( $html, $log );
	}
}
