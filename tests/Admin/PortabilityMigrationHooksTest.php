<?php
/**
 * Contract tests for Transporter's two migration hooks: per-callback containment, pairing, and chooser state.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Tests\Support\AssertsMarkupStrings;

/**
 * Transporter's two migration hooks: per-callback containment, tile and flow pairing, and the chooser state they choose.
 */
final class PortabilityMigrationHooksTest extends TestCase {
	use AssertsMarkupStrings;

	private const MODES = 'ran_booster_portability_render_migration_modes';

	private const FLOWS = 'ran_booster_portability_render_migration_flows';

	private ?string $log_directory = null;

	private ?TemporaryDebugCapture $capture = null;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		BoosterLogger::configure_capture( null );
		if ( null !== $this->log_directory ) {
			foreach ( array( '/ran-booster-debug.php', '/ran-booster-debug.php.lock' ) as $file ) {
				if ( is_file( $this->log_directory . $file ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
					unlink( $this->log_directory . $file );
				}
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $this->log_directory );
			$this->log_directory = null;
			$this->capture       = null;
		}
		parent::tearDown();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_chooser_states_pairing_and_wordpress_dispatch_semantics(): void {
		$this->init_migration_hooks_env();

		// Without a migrator (none registered or empty listener), chooser links to extensions in one row of three.
		foreach ( array(
			'no listeners'    => array(),
			'silent listener' => array( self::MODES => array( static function (): void {} ) ),
		) as $label => $listeners ) {
			[ $html ] = $this->render( $listeners );
			$xpath    = $this->xpath( $html );

			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(concat(" ", @class, " "), " ran-booster-portability__mode-options--native ")])' ), $label );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")])' ), $label );
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")])' ), $label );
			self::assertSame( 2.0, $xpath->evaluate( 'count(//*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode])' ), $label );
			$link = $xpath->query( '//*[contains(@class, "ran-booster-portability__mode-options--native")]/a[contains(concat(" ", @class, " "), " ran-booster-portability__mode--extensions ")]' );
			self::assertInstanceOf( \DOMNodeList::class, $link, $label );
			self::assertCount( 1, $link, $label );
			$link = $link->item( 0 );
			self::assertInstanceOf( \DOMElement::class, $link, $label );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-extensions', $link->getAttribute( 'href' ), $label );
			foreach ( array( 'aria-pressed', 'aria-controls', 'aria-expanded', 'data-portability-mode' ) as $attribute ) {
				self::assertFalse( $link->hasAttribute( $attribute ), $label . ': ' . $attribute );
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM exposes this platform-owned property in camelCase.
			self::assertSame( 'Browse extensions Extensions add migration from other tools.', trim( (string) preg_replace( '/\s+/', ' ', $link->textContent ) ), $label );
			self::assertSame( 2, substr_count( $html, 'data-portability-mode=' ), $label );
		}

		// Extensions link uses the network admin on multisite.
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		[ $multisite_html ]                            = $this->render( array() );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/network/admin.php?page=ran-booster-extensions"', $multisite_html );
		unset( $GLOBALS['ran_booster_package_view_multisite'] );

		// A paired migrator replaces the extensions link in the two-column state.
		$arguments      = null;
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					function () use ( &$arguments ): void {
						$arguments = func_get_args();
						$this->tile_printer( 'fixture' )();
					},
				),
				self::FLOWS => array( $this->flow_printer( 'fixture' ) ),
			)
		);
		$xpath          = $this->xpath( $html );

		// Core passes no data; WordPress supplies its usual empty placeholder to a one-argument listener.
		self::assertSame( array( '' ), $arguments );
		self::assertSame( array(), $log );
		self::assert_omits_all( $html, array( 'ran-booster-portability__mode--extensions', 'ran-booster-portability__mode-options--native' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")]/*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode="export" or @data-portability-mode="import"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options--migration")]/*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="fixture" and @aria-controls="ran-booster-portability-fixture"])' ) );
		$positions = array_map( static fn ( string $needle ): int => (int) strpos( $html, $needle ), array( 'data-portability-mode="export"', 'data-portability-mode="import"', 'data-portability-mode="fixture"', 'id="ran-booster-portability-fixture"' ) );
		$sorted    = $positions;
		sort( $sorted );
		self::assertSame( $sorted, $positions );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability ")]/*[@id="ran-booster-portability-fixture" and @hidden and contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability__flow ")])' ) );

		// Each well-formed migrator renders its pair in registration order.
		[ $multi_html, $multi_log ] = $this->render(
			array(
				self::MODES => array( $this->tile_printer( 'alpha' ), $this->tile_printer( 'beta' ) ),
				self::FLOWS => array( $this->flow_printer( 'beta' ), $this->flow_printer( 'alpha' ) ),
			)
		);
		self::assertSame( array(), $multi_log );
		self::assertSame( 2.0, $this->xpath( $multi_html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode])' ) );
		self::assertLessThan( (int) strpos( $multi_html, 'data-portability-mode="beta"' ), (int) strpos( $multi_html, 'data-portability-mode="alpha"' ) );
		foreach ( array( 'alpha', 'beta' ) as $mode ) {
			self::assertSame( 1, substr_count( $multi_html, 'id="ran-booster-portability-' . $mode . '"' ), $mode );
		}

		// Migration hooks keep WordPress dispatch semantics (doing_action, did_action, current_filter, all hook, dynamic add/remove, restoration).
		$seen     = array();
		$all      = array();
		$restored = null;
		$removed  = $this->tile_printer( 'removed' );
		$late     = $this->tile_printer( 'late' );
		$before   = did_action( self::MODES );
		add_action(
			'all',
			static function ( string $hook ) use ( &$all ): void {
				$all[] = $hook;
			}
		);
		[ $dispatch_html, $dispatch_log ] = $this->render(
			array(
				self::MODES => array(
					function () use ( &$seen, $removed, $late ): void {
						$seen = array( doing_action( self::MODES ), did_action( self::MODES ), current_filter() );
						// The same WP_Hook method remove_action() calls; the development analysis also sees zero-argument remove_action() doubles.
						$GLOBALS['wp_filter'][ self::MODES ]->remove_filter( self::MODES, $removed, 12 );
						add_action( self::MODES, $late, 11 );
						$this->tile_printer( 'alpha' )();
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
						$this->flow_printer( 'alpha' )();
					},
					$this->flow_printer( 'late' ),
				),
			)
		);
		unset( $GLOBALS['wp_filter']['all'] );
		self::assertSame( array( true, $before + 1, self::MODES ), $seen );
		self::assertContains( self::MODES, $all );
		self::assertContains( self::FLOWS, $all );
		self::assertTrue( $restored );
		self::assertSame( array(), $dispatch_log );
		// The late listener ran in the same pass and was contained like the others; the removed one never ran.
		self::assertSame( 1.0, $this->xpath( $dispatch_html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="late"])' ) );
		self::assertStringNotContainsString( 'data-portability-mode="removed"', $dispatch_html );

		// A flow keeps its own nested field and heading IDs.
		$flow                         = '<section class="ran-booster-portability__flow ran-booster-wp-pusher-migrator" id="ran-booster-portability-wp-pusher" aria-labelledby="ran-booster-portability-wp-pusher-heading" hidden>'
			. '<h3 id="ran-booster-portability-wp-pusher-heading" tabindex="-1">Migrate from WP Pusher</h3>'
			. '<label for="ran-booster-wp-pusher-token">Token</label><input id="ran-booster-wp-pusher-token" type="password">'
			. '</section>';
		[ $nested_html, $nested_log ] = $this->render(
			array(
				self::MODES => array( $this->tile_printer( 'wp-pusher', 'Migrate from WP Pusher' ) ),
				self::FLOWS => array( $this->printer( $flow ) ),
			)
		);
		self::assertSame( array(), $nested_log );
		self::assertStringContainsString( $flow, $nested_html );
		self::assertSame( 1, substr_count( $nested_html, 'data-portability-mode="wp-pusher"' ) );

		// Pairs that print the same core-namespace ID both drop while unrelated pairs survive.
		[ $dup_html, $dup_log ] = $this->render(
			array(
				self::MODES => array( $this->tile_printer( 'alpha' ), $this->tile_printer( 'alpha-heading' ), $this->tile_printer( 'beta' ) ),
				// The alpha flow nests ran-booster-portability-alpha-heading, which is the alpha-heading flow's root.
				self::FLOWS => array( $this->flow_printer( 'alpha' ), $this->flow_printer( 'alpha-heading' ), $this->flow_printer( 'beta' ) ),
			)
		);
		self::assert_omits_all( $dup_html, array( 'data-portability-mode="alpha', 'id="ran-booster-portability-alpha' ) );
		// The beta pair keeps its own nested heading ID.
		self::assertSame( 1, substr_count( $dup_html, 'data-portability-mode="beta"' ) );
		self::assertSame( 1, substr_count( $dup_html, 'id="ran-booster-portability-beta-heading"' ) );
		self::assertSame( array( $this->dropped( 'modes', 'duplicate' ), $this->dropped( 'flows', 'duplicate' ), $this->dropped( 'modes', 'duplicate' ), $this->dropped( 'flows', 'duplicate' ) ), $dup_log );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_all_hook_added_listeners_and_callback_containment(): void {
		$this->init_migration_hooks_env();

		foreach ( array(
			'ordinary priority'            => 5,
			'the lowest possible priority' => PHP_INT_MIN,
		) as $label => $priority ) {
			// Listener added from the all hook to an empty migration hook renders.
			add_action(
				'all',
				function ( string $hook ) use ( $priority ): void {
					if ( self::MODES === $hook ) {
						add_action( self::MODES, $this->tile_printer( 'alpha' ), $priority );
					} elseif ( self::FLOWS === $hook ) {
						add_action( self::FLOWS, $this->flow_printer( 'alpha' ), $priority );
					}
				}
			);
			[ $html, $log ] = $this->render( array() );
			unset( $GLOBALS['wp_filter']['all'], $GLOBALS['wp_filter'][ self::MODES ], $GLOBALS['wp_filter'][ self::FLOWS ] );
			self::assertSame( array(), $log, 'all-hook add: ' . $label );
			self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="alpha"])' ), 'all-hook add: ' . $label );
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-alpha"' ), 'all-hook add: ' . $label );

			// Failing listener added from the all hook is contained.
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
					self::MODES => array( $this->tile_printer( 'alpha' ) ),
					self::FLOWS => array( $this->flow_printer( 'alpha' ) ),
				)
			);
			unset( $GLOBALS['wp_filter']['all'], $GLOBALS['wp_filter'][ self::MODES ], $GLOBALS['wp_filter'][ self::FLOWS ] );
			// The failure never escaped WordPress's dispatch, so the hook finished and left the filter stack.
			self::assertFalse( doing_action( self::MODES ), 'all-hook fail: ' . $label );
			self::assertFalse( current_filter(), 'all-hook fail: ' . $label );
			self::assertStringNotContainsString( 'all-canary', $html, 'all-hook fail: ' . $label );
			self::assertSame( 1, substr_count( $html, 'data-portability-mode="alpha"' ), 'all-hook fail: ' . $label );
			self::assertSame( array( $this->failure( 'modes' ) ), $log, 'all-hook fail: ' . $label );
		}

		// Failing migrator loses only its own output (including nested buffers) and is logged once.
		$level          = ob_get_level();
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					$this->tile_printer( 'alpha' ),
					static function (): void {
						echo 'failure-canary-outer';
						ob_start();
						echo 'failure-canary-nested';
						throw new \RuntimeException( 'fixture failure' );
					},
					$this->tile_printer( 'gamma' ),
				),
				self::FLOWS => array( $this->flow_printer( 'alpha' ), $this->flow_printer( 'gamma' ) ),
			)
		);
		self::assertSame( $level, ob_get_level() );
		self::assert_omits_all( $html, array( 'failure-canary', 'fixture failure' ) );
		foreach ( array( 'alpha', 'gamma' ) as $mode ) {
			self::assertSame( 1, substr_count( $html, 'data-portability-mode="' . $mode . '"' ), $mode );
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-' . $mode . '"' ), $mode );
		}
		self::assertSame( array( $this->failure( 'modes' ) ), $log );

		// Failing lone migrator leaves the extensions link.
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
		self::assert_contains_all( $html, array( 'ran-booster-portability__mode-options--native', 'ran-booster-portability__mode--extensions' ) );
		self::assertSame( array( $this->failure( 'modes' ) ), $log );

		// Open buffers left by a migrator are collected with its output.
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					function (): void {
						ob_start();
						$this->tile_printer( 'alpha' )();
					},
				),
				self::FLOWS => array( $this->flow_printer( 'alpha' ) ),
			)
		);
		self::assertSame( $level, ob_get_level() );
		self::assertSame( array(), $log );
		self::assertSame( 1.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="alpha"])' ) );

		// Buffer with a throwing handler is contained to its callback.
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					function (): void {
						$this->tile_printer( 'broken' )();
						ob_start(
							static function (): string {
								throw new \RuntimeException( 'handler failure' );
							}
						);
						echo 'handler-canary';
					},
					$this->tile_printer( 'alpha' ),
				),
				self::FLOWS => array( $this->flow_printer( 'broken' ), $this->flow_printer( 'alpha' ) ),
			)
		);
		self::assertSame( $level, ob_get_level() );
		self::assert_omits_all( $html, array( 'handler-canary', 'data-portability-mode="broken"' ) );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="alpha"' ) );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="export"' ) );
		self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-import"' ) );
		self::assertSame( array( $this->failure( 'modes' ), $this->dropped( 'flows', 'unpaired' ) ), $log );

		// Output printed after closing core's buffer never reaches the page.
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array(
					static function (): void {
						ob_end_clean();
						echo 'escaped-canary';
						throw new \RuntimeException( 'fixture failure' );
					},
					$this->tile_printer( 'alpha' ),
				),
				self::FLOWS => array( $this->flow_printer( 'alpha' ) ),
			)
		);
		self::assertSame( $level, ob_get_level() );
		self::assertStringNotContainsString( 'escaped-canary', $html );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="alpha"' ) );
		self::assertSame( array( $this->failure( 'modes' ) ), $log );

		// Unpaired tiles and flows are dropped and logged.
		[ $html, $log ] = $this->render(
			array(
				self::MODES => array( $this->tile_printer( 'tile-only' ) ),
				self::FLOWS => array( $this->flow_printer( 'flow-only' ), $this->printer( '<p>Guidance without a flow root</p>' ) ),
			)
		);
		self::assert_omits_all( $html, array( 'tile-only', 'flow-only', 'Guidance without a flow root' ) );
		self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html );
		self::assertSame( array( $this->dropped( 'flows', 'invalid' ), $this->dropped( 'modes', 'unpaired' ), $this->dropped( 'flows', 'unpaired' ) ), $log );
	}

	public function test_a_buffer_that_may_not_be_removed_drops_its_callback_without_diagnostics(): void {
		$cases = array(
			'cleanable buffer'              => array( 'cleanable', array(), false ),
			'text printed before it opened' => array( 'printed-first', array( 'printed-first-canary' ), false ),
			'buffer that cannot be cleaned' => array( 'uncleanable', array( 'stuck-canary' ), false ),
			// The callback's one failure line records the exception; cleanup still stops at the stuck buffer quietly.
			'callback that throws'          => array( 'throwing', array(), true ),
		);

		$running = array();
		$results = array();
		try {
			foreach ( $cases as $label => list( $variant, $escaped, $throws ) ) {
				$pipes = array();
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- A non-removable buffer would stall PHPUnit's own buffer cleanup, so each probe runs in a PHP process of its own.
				$process = proc_open(
					array( PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', __DIR__ . '/portability-unremovable-buffer.php', $variant ),
					array(
						1 => array( 'pipe', 'w' ),
						2 => array( 'pipe', 'w' ),
					),
					$pipes
				);
				self::assertIsResource( $process, $label );
				$running[ $label ] = array( $process, $pipes, $escaped, $throws );
			}

			foreach ( $running as $label => list( $process, $pipes, $escaped, $throws ) ) {
				$output = (string) stream_get_contents( $pipes[1] );
				$errors = (string) stream_get_contents( $pipes[2] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the probe's own pipes.
				fclose( $pipes[1] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the probe's own pipes.
				fclose( $pipes[2] );
				$exit_code         = proc_close( $process );
				$results[ $label ] = array( $exit_code, $output, $errors, $escaped, $throws );
				unset( $running[ $label ] );
			}
		} finally {
			foreach ( $running as list( $process, $pipes ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Ensure probe pipes close even if an earlier spawn failed.
				fclose( $pipes[1] );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Ensure probe pipes close even if an earlier spawn failed.
				fclose( $pipes[2] );
				proc_close( $process );
			}
		}

		foreach ( $results as $label => list( $exit_code, $output, $errors, $escaped, $throws ) ) {
			[ $report, $html ] = explode( "\n", $output, 2 ) + array( '', '' );

			self::assertSame( 0, $exit_code, $label );
			self::assertSame( '', $errors, $label );
			self::assertSame(
				array(
					'diagnostics' => array(),
					'log'         => array( $throws ? $this->failure( 'modes' ) : $this->dropped( 'modes', 'unremovable_buffer' ) ),
				),
				json_decode( $report, true ),
				$label
			);
			$xpath = $this->xpath( $html );
			$page  = (int) strpos( $html, '<section class="ran-booster-page-shell' );
			// The rejected tile never joins the chooser; Create, Open and the healthy pair still render.
			self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-options")]//*[@data-portability-mode="stuck"])' ), $label );
			self::assertSame( 1.0, $xpath->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button[@data-portability-mode="alpha"])' ), $label );
			foreach ( array( 'export', 'import' ) as $mode ) {
				self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode="' . $mode . '"])' ), $label . ': ' . $mode );
			}
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-alpha"' ), $label );
			// PHP cannot unwind past a non-removable buffer, so the bytes below it, or in it when it is not cleanable, reach the response at exit, ahead of the page.
			foreach ( array( 'printed-first-canary', 'stuck-canary' ) as $canary ) {
				if ( in_array( $canary, $escaped, true ) ) {
					self::assertSame( 1, substr_count( $html, $canary ), $label . ': ' . $canary );
					self::assertLessThan( $page, (int) strpos( $html, $canary ), $label . ': ' . $canary );
				} else {
					self::assertStringNotContainsString( $canary, $html, $label . ': ' . $canary );
				}
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_contested_modes_drop_all_halves_without_hiding_uncontested_pairs(): void {
		$this->init_migration_hooks_env();

		$tile_a = '<button data-portability-mode="foo">Tile A</button>';
		$tile_b = '<button data-portability-mode="foo">Tile B</button>';
		$flow_a = '<section class="ran-booster-portability__flow" id="ran-booster-portability-foo" hidden>Flow A</section>';
		$flow_b = '<section class="ran-booster-portability__flow" id="ran-booster-portability-foo" hidden>Flow B</section>';

		$cases = array(
			'same order'          => array( array( $tile_a, $tile_b ), array( $flow_a, $flow_b ) ),
			'reversed flow order' => array( array( $tile_a, $tile_b ), array( $flow_b, $flow_a ) ),
			'one half from A'     => array( array( $tile_a, $tile_b ), array( $flow_b ) ),
			'A flow throws'       => array( array( $tile_a, $tile_b ), array( null, $flow_b ) ),
		);

		foreach ( $cases as $label => list( $mode_chunks, $flow_chunks ) ) {
			$to_listener    = fn ( ?string $chunk ): \Closure => null === $chunk
				? static function (): void {
					throw new \RuntimeException( 'fixture failure' );
				}
				: $this->printer( $chunk );
			[ $html, $log ] = $this->render(
				array(
					self::MODES => array_map( $to_listener, $mode_chunks ),
					self::FLOWS => array_map( $to_listener, $flow_chunks ),
				)
			);

			self::assert_omits_all( $html, array( 'data-portability-mode="foo"', 'ran-booster-portability-foo' ), $label );
			self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html, $label );
			$expected_drops = array_merge(
				array_fill( 0, count( $mode_chunks ), $this->dropped( 'modes', 'duplicate' ) ),
				array_fill( 0, count( array_filter( $flow_chunks, 'is_string' ) ), $this->dropped( 'flows', 'duplicate' ) )
			);
			self::assertSame( $expected_drops, array_values( array_filter( $log, static fn ( string $line ): bool => str_contains( $line, 'markup dropped' ) ) ), $label );
		}

		// A contested mode does not hide an uncontested pair.
		[ $html ] = $this->render(
			array(
				self::MODES => array( $this->tile_printer( 'foo' ), $this->tile_printer( 'foo' ), $this->tile_printer( 'wp-pusher' ) ),
				self::FLOWS => array( $this->flow_printer( 'foo' ), $this->flow_printer( 'wp-pusher' ) ),
			)
		);
		self::assert_omits_all( $html, array( 'data-portability-mode="foo"', 'ran-booster-portability__mode--extensions' ) );
		self::assertSame( 1, substr_count( $html, 'data-portability-mode="wp-pusher"' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_mode_names_and_malformed_chooser_markup_follow_strict_grammar(): void {
		$this->init_migration_hooks_env();

		$mode_names = array(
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

		foreach ( $mode_names as $label => list( $mode, $renders ) ) {
			[ $html, $log ] = $this->render_pair( $mode );
			self::assertSame( $renders ? 1.0 : 0.0, $this->xpath( $html )->evaluate( 'count(//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button)' ), $label );
			self::assertSame( $renders ? array() : array( $this->dropped( 'modes', 'invalid' ), $this->dropped( 'flows', 'invalid' ) ), $log, $label );
		}

		$tile      = '<button data-portability-mode="alpha">Alpha</button>';
		$flow      = '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><h3 id="ran-booster-portability-alpha-heading">Alpha</h3></section>';
		$malformed = array(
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

		foreach ( $malformed as $label => list( $bad_tile, $bad_flow, $invalid ) ) {
			[ $html, $log ] = $this->render(
				array(
					self::MODES => array( $this->printer( $bad_tile ) ),
					self::FLOWS => array( $this->printer( $bad_flow ) ),
				)
			);
			foreach ( array( 'data-portability-mode="export"', 'id="ran-booster-portability-import"', 'id="ran-booster-portability-mode-heading"', 'id="ran-booster-portability-export-heading"' ) as $core_marker ) {
				self::assertSame( 1, substr_count( $html, $core_marker ), $label . ': ' . $core_marker );
			}
			self::assertStringNotContainsString( 'data-portability-mode="alpha"', $html, $label );
			self::assertStringContainsString( 'ran-booster-portability__mode--extensions', $html, $label );
			$valid = 'modes' === $invalid ? 'flows' : 'modes';
			self::assertSame( array( $this->dropped( $invalid, 'invalid' ), $this->dropped( $valid, 'unpaired' ) ), $log, $label );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_modes_beginning_with_a_segment_of_cores_own_ids_are_reserved(): void {
		$this->init_migration_hooks_env();

		$ids      = array();
		$segments = array();
		$id_nodes = $this->xpath( $this->render_portability_id_fixture() )->query( '//*[@id]' );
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
			[ $html, $log ] = $this->render_pair( $mode, 'Reserved tile', 'Reserved flow' );
			self::assertStringNotContainsString( 'Reserved', $html, $mode );
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-mode-heading"' ), $mode );
			self::assertSame( array( $this->dropped( 'modes', 'reserved' ), $this->dropped( 'flows', 'reserved' ) ), $log, $mode );
		}
	}

	private function init_migration_hooks_env(): void {
		// Only this test's own process loads the doubles: the plugin API first, so the view dispatches through a WP_Hook as WordPress does.
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WPHTMLTagProcessor.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

		$this->log_directory = sys_get_temp_dir() . '/ran-booster-portability-log-' . bin2hex( random_bytes( 4 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $this->log_directory, 0700 ) );
		$this->capture = new TemporaryDebugCapture( $this->log_directory . '/secrets.json' );
		BoosterLogger::configure_capture( $this->capture );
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

	private function printer( string $markup ): \Closure {
		return static function () use ( $markup ): void {
			echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prints fixed add-on fixture markup to exercise Core's capture.
		};
	}

	private function tile_printer( string $mode, string $label = 'Fixture migration' ): \Closure {
		return $this->printer( '<button type="button" class="ran-booster-portability__mode" data-portability-mode="' . $mode . '" aria-controls="ran-booster-portability-' . $mode . '" aria-expanded="false" aria-pressed="false">' . $label . '</button>' );
	}

	private function flow_printer( string $mode, string $label = 'Fixture flow' ): \Closure {
		return $this->printer( '<section class="ran-booster-portability__flow fixture-migration" id="ran-booster-portability-' . $mode . '" hidden><h3 id="ran-booster-portability-' . $mode . '-heading">' . $label . '</h3></section>' );
	}

	/** @return array{0: string, 1: list<string>} */
	private function render_pair( string $mode, string $tile_label = 'Fixture migration', string $flow_label = 'Fixture flow' ): array {
		return $this->render(
			array(
				self::MODES => array( $this->tile_printer( $mode, $tile_label ) ),
				self::FLOWS => array( $this->flow_printer( $mode, $flow_label ) ),
			)
		);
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
		self::assertNotNull( $this->capture );
		$this->capture->start();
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
			$log  = array_values( array_map( 'strval', array_column( $this->capture->snapshot()['entries'], 'line' ) ) );
		} finally {
			foreach ( array_keys( $listeners ) as $hook ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
			}
		}

		return array( $html, $log );
	}
}
