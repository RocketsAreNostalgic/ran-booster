<?php
/**
 * Contract tests for Transporter's two migration hooks: per-callback containment, pairing, and chooser state.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\{PreserveGlobalState, RunInSeparateProcess};
use PHPUnit\Framework\TestCase;
use RAN\Tests\Support\{AssertsMarkupStrings, CapturesBoosterLog, DomXPathTrait};

/**
 * Transporter's two migration hooks: per-callback containment, tile and flow pairing, and the chooser state they choose.
 */
final class PortabilityMigrationHooksTest extends TestCase {
	use AssertsMarkupStrings;
	use CapturesBoosterLog;
	use DomXPathTrait;

	private const MODES          = 'ran_booster_portability_render_migration_modes';
	private const FLOWS          = 'ran_booster_portability_render_migration_flows';
	private const MIGRATION_TILE = '//*[contains(@class, "ran-booster-portability__mode-group--migration")]/button';

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_chooser_states_pairing_and_wordpress_dispatch_semantics(): void {
		$this->init_migration_hooks_env();

		// Absent or silent migrator keeps native mode and links to Extensions without mode attributes.
		$ext_xpath = '//*[contains(@class, "ran-booster-portability__mode-options--native")]/a[contains(concat(" ", @class, " "), " ran-booster-portability__mode--extensions ")]';
		foreach ( array(
			'no listeners'    => array(),
			'silent listener' => array( self::MODES => array( static function (): void {} ) ),
		) as $label => $listeners ) {
			[ $html ] = $this->render( $listeners );
			$xpath    = self::dom_xpath( $html );
			self::assert_xpath_count( 0, $xpath, '//*[contains(@class, "ran-booster-portability__mode-options--migration") or contains(@class, "ran-booster-portability__mode-group--migration")]', $label );
			$link = self::xpath_element( $xpath, $ext_xpath );
			self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-extensions', $link->getAttribute( 'href' ), $label );
			foreach ( array( 'aria-pressed', 'aria-controls', 'aria-expanded', 'data-portability-mode' ) as $attribute ) {
				self::assertFalse( $link->hasAttribute( $attribute ), $label . ': ' . $attribute );
			}
			self::assertSame( 2, substr_count( $html, 'data-portability-mode=' ), $label );
		}

		// Extensions link uses the network admin on multisite.
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		self::assertStringContainsString( 'href="https://example.test/wp-admin/network/admin.php?page=ran-booster-extensions"', $this->render( array() )[0] );
		unset( $GLOBALS['ran_booster_package_view_multisite'] );

		// Paired migrator receives WordPress's empty arg, replaces the extensions link, and preserves registration order.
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
		$xpath          = self::dom_xpath( $html );
		self::assertSame( array( array( '' ), array() ), array( $arguments, $log ) );
		self::assert_omits_all( $html, array( 'ran-booster-portability__mode--extensions', 'ran-booster-portability__mode-options--native' ) );
		self::assert_xpath_count( 1, $xpath, self::MIGRATION_TILE . '[@data-portability-mode="fixture" and @aria-controls="ran-booster-portability-fixture"]' );
		self::assert_xpath_count( 1, $xpath, '//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability ")]/*[@id="ran-booster-portability-fixture" and @hidden and contains(concat(" ", normalize-space(@class), " "), " ran-booster-portability__flow ")]' );
		$positions = array_map( static fn ( string $needle ): int => (int) strpos( $html, $needle ), array( 'data-portability-mode="export"', 'data-portability-mode="import"', 'data-portability-mode="fixture"', 'id="ran-booster-portability-fixture"' ) );
		$sorted    = $positions;
		sort( $sorted );
		self::assertSame( $sorted, $positions );

		[ $multi_html, $multi_log ] = $this->render(
			array(
				self::MODES => array( $this->tile_printer( 'alpha' ), $this->tile_printer( 'beta' ) ),
				self::FLOWS => array( $this->flow_printer( 'beta' ), $this->flow_printer( 'alpha' ) ),
			)
		);
		self::assertSame( array(), $multi_log );
		self::assert_xpath_count( 2, self::dom_xpath( $multi_html ), self::MIGRATION_TILE . '[@data-portability-mode]' );
		self::assertLessThan( (int) strpos( $multi_html, 'data-portability-mode="beta"' ), (int) strpos( $multi_html, 'data-portability-mode="alpha"' ) );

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
						$GLOBALS['wp_filter'][ self::MODES ]->remove_filter( self::MODES, $removed, 12 );
						add_action( self::MODES, $late, 11 );
						$this->tile_printer( 'alpha' )();
					},
					static function (): void {},
					$removed,
				),
				self::FLOWS => array(
					function () use ( &$restored, $late ): void {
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
		self::assertSame( array( array( true, $before + 1, self::MODES ), true, array() ), array( $seen, $restored, $dispatch_log ) );
		self::assertContains( self::MODES, $all );
		self::assertContains( self::FLOWS, $all );
		self::assert_xpath_count( 1, self::dom_xpath( $dispatch_html ), self::MIGRATION_TILE . '[@data-portability-mode="late"]' );
		self::assertStringNotContainsString( 'data-portability-mode="removed"', $dispatch_html );

		// Flows keep nested field/heading IDs, while colliding core-namespace IDs drop both colliding pairs only.
		$flow                         = '<section class="ran-booster-portability__flow ran-booster-wp-pusher-migrator" id="ran-booster-portability-wp-pusher" aria-labelledby="ran-booster-portability-wp-pusher-heading" hidden><h3 id="ran-booster-portability-wp-pusher-heading" tabindex="-1">Migrate from WP Pusher</h3><label for="ran-booster-wp-pusher-token">Token</label><input id="ran-booster-wp-pusher-token" type="password"></section>';
		[ $nested_html, $nested_log ] = $this->render(
			array(
				self::MODES => array( $this->tile_printer( 'wp-pusher', 'Migrate from WP Pusher' ) ),
				self::FLOWS => array( $this->printer( $flow ) ),
			)
		);
		self::assertSame( array(), $nested_log );
		self::assertStringContainsString( $flow, $nested_html );

		[ $dup_html, $dup_log ] = $this->render(
			array(
				self::MODES => array( $this->tile_printer( 'alpha' ), $this->tile_printer( 'alpha-heading' ), $this->tile_printer( 'beta' ) ),
				self::FLOWS => array( $this->flow_printer( 'alpha' ), $this->flow_printer( 'alpha-heading' ), $this->flow_printer( 'beta' ) ),
			)
		);
		self::assert_omits_all( $dup_html, array( 'data-portability-mode="alpha', 'id="ran-booster-portability-alpha' ) );
		self::assertSame( array( 1, 1 ), array( substr_count( $dup_html, 'data-portability-mode="beta"' ), substr_count( $dup_html, 'id="ran-booster-portability-beta-heading"' ) ) );
		self::assertSame( array( $this->dropped( 'modes', 'duplicate' ), $this->dropped( 'flows', 'duplicate' ), $this->dropped( 'modes', 'duplicate' ), $this->dropped( 'flows', 'duplicate' ) ), $dup_log );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_all_hook_added_listeners_and_callback_containment(): void {
		$this->init_migration_hooks_env();

		foreach ( array(
			'ordinary priority' => 5,
			'lowest priority'   => PHP_INT_MIN,
		) as $label => $priority ) {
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
			self::assert_xpath_count( 1, self::dom_xpath( $html ), self::MIGRATION_TILE . '[@data-portability-mode="alpha"]', 'all-hook add: ' . $label );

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
			[ $html, $log ] = $this->render_pair( 'alpha' );
			unset( $GLOBALS['wp_filter']['all'], $GLOBALS['wp_filter'][ self::MODES ], $GLOBALS['wp_filter'][ self::FLOWS ] );
			self::assertSame( array( false, false, 1, array( $this->failure( 'modes' ) ) ), array( doing_action( self::MODES ), current_filter(), substr_count( $html, 'data-portability-mode="alpha"' ), $log ), 'all-hook fail: ' . $label );
			self::assertStringNotContainsString( 'all-canary', $html, 'all-hook fail: ' . $label );
		}

		$level = ob_get_level();
		$cases = array(
			'nested throwing callback'  => array(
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
				),
				array( 'data-portability-mode="alpha"', 'data-portability-mode="gamma"', 'id="ran-booster-portability-gamma"' ),
				array( 'failure-canary', 'fixture failure' ),
				array( $this->failure( 'modes' ) ),
			),
			'lone throwing callback'    => array(
				array(
					self::MODES => array(
						static function (): void {
							echo 'failure-canary';
							throw new \RuntimeException( 'fixture failure' );
						},
					),
				),
				array( 'ran-booster-portability__mode-options--native', 'ran-booster-portability__mode--extensions' ),
				array( 'failure-canary' ),
				array( $this->failure( 'modes' ) ),
			),
			'unclosed buffer collected' => array(
				array(
					self::MODES => array(
						function (): void {
							ob_start();
							$this->tile_printer( 'alpha' )();
						},
					),
					self::FLOWS => array( $this->flow_printer( 'alpha' ) ),
				),
				array( 'data-portability-mode="alpha"' ),
				array(),
				array(),
			),
			'throwing buffer handler'   => array(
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
				),
				array( 'data-portability-mode="alpha"', 'data-portability-mode="export"', 'id="ran-booster-portability-import"' ),
				array( 'handler-canary', 'data-portability-mode="broken"' ),
				array( $this->failure( 'modes' ), $this->dropped( 'flows', 'unpaired' ) ),
			),
			'closed core buffer'        => array(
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
				),
				array( 'data-portability-mode="alpha"' ),
				array( 'escaped-canary' ),
				array( $this->failure( 'modes' ) ),
			),
			'unpaired tiles and flows'  => array(
				array(
					self::MODES => array( $this->tile_printer( 'tile-only' ) ),
					self::FLOWS => array( $this->flow_printer( 'flow-only' ), $this->printer( '<p>Guidance without a flow root</p>' ) ),
				),
				array( 'ran-booster-portability__mode--extensions' ),
				array( 'tile-only', 'flow-only', 'Guidance without a flow root' ),
				array( $this->dropped( 'flows', 'invalid' ), $this->dropped( 'modes', 'unpaired' ), $this->dropped( 'flows', 'unpaired' ) ),
			),
		);
		foreach ( $cases as $label => list( $listeners, $expected, $omitted, $expected_log ) ) {
			[ $html, $log ] = $this->render( $listeners );
			self::assertSame( array( $level, $expected_log ), array( ob_get_level(), $log ), $label );
			self::assert_contains_all( $html, $expected, $label );
			self::assert_omits_all( $html, $omitted, $label );
		}
	}

	public function test_a_buffer_that_may_not_be_removed_drops_its_callback_without_diagnostics(): void {
		$cases       = array(
			'cleanable buffer'              => array( 'cleanable', array(), false ),
			'text printed before it opened' => array( 'printed-first', array( 'printed-first-canary' ), false ),
			'buffer that cannot be cleaned' => array( 'uncleanable', array( 'stuck-canary' ), false ),
			'callback that throws'          => array( 'throwing', array(), true ),
		);
		$close_pipes = static function ( array $pipes ): void {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the probe's own pipes.
			array_map( 'fclose', $pipes );
		};
		$running     = array();
		$results     = array();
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
				$close_pipes( $pipes );
				$results[ $label ] = array( proc_close( $process ), $output, $errors, $escaped, $throws );
				unset( $running[ $label ] );
			}
		} finally {
			foreach ( $running as list( $process, $pipes ) ) {
				$close_pipes( $pipes );
				proc_close( $process );
			}
		}

		foreach ( $results as $label => list( $exit_code, $output, $errors, $escaped, $throws ) ) {
			[ $report, $html ] = explode( "\n", $output, 2 ) + array( '', '' );
			self::assertSame( array( 0, '' ), array( $exit_code, $errors ), $label );
			self::assertSame(
				array(
					'diagnostics' => array(),
					'log'         => array( $throws ? $this->failure( 'modes' ) : $this->dropped( 'modes', 'unremovable_buffer' ) ),
				),
				json_decode( $report, true ),
				$label
			);
			$xpath = self::dom_xpath( $html );
			$page  = (int) strpos( $html, '<section class="ran-booster-page-shell' );
			self::assert_xpath_count( 0, $xpath, '//*[contains(@class, "ran-booster-portability__mode-options")]//*[@data-portability-mode="stuck"]', $label );
			self::assert_xpath_count( 1, $xpath, self::MIGRATION_TILE . '[@data-portability-mode="alpha"]', $label );
			self::assert_xpath_count( 2, $xpath, '//*[@class="ran-booster-portability__mode-group"]/button[@data-portability-mode="export" or @data-portability-mode="import"]', $label );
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
		foreach ( array(
			'same order'          => array( array( $tile_a, $tile_b ), array( $flow_a, $flow_b ) ),
			'reversed flow order' => array( array( $tile_a, $tile_b ), array( $flow_b, $flow_a ) ),
			'one half from A'     => array( array( $tile_a, $tile_b ), array( $flow_b ) ),
			'A flow throws'       => array( array( $tile_a, $tile_b ), array( null, $flow_b ) ),
		) as $label => list( $mode_chunks, $flow_chunks ) ) {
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
			$expected_drops = array_merge( array_fill( 0, count( $mode_chunks ), $this->dropped( 'modes', 'duplicate' ) ), array_fill( 0, count( array_filter( $flow_chunks, 'is_string' ) ), $this->dropped( 'flows', 'duplicate' ) ) );
			self::assertSame( $expected_drops, array_values( array_filter( $log, static fn ( string $line ): bool => str_contains( $line, 'markup dropped' ) ) ), $label );
		}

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

		foreach ( array(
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
		) as $label => list( $mode, $renders ) ) {
			[ $html, $log ] = $this->render_pair( $mode );
			self::assert_xpath_count( $renders ? 1 : 0, self::dom_xpath( $html ), self::MIGRATION_TILE, $label );
			self::assertSame( $renders ? array() : array( $this->dropped( 'modes', 'invalid' ), $this->dropped( 'flows', 'invalid' ) ), $log, $label );
		}

		$tile = '<button data-portability-mode="alpha">Alpha</button>';
		$flow = '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><h3 id="ran-booster-portability-alpha-heading">Alpha</h3></section>';
		foreach ( array(
			'flow with a mode control'         => array( $tile, '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><button data-portability-mode="export">Again</button></section>', 'flows' ),
			'tile with a flow root'            => array( $tile . '<section class="ran-booster-portability__flow" id="ran-booster-portability-import" hidden></section>', $flow, 'modes' ),
			'flow repeating its root id'       => array( $tile, '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><div id="ran-booster-portability-alpha"></div></section>', 'flows' ),
			'flow with two flow roots'         => array( $tile, $flow . '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha-more" hidden></section>', 'flows' ),
			'tile with two mode controls'      => array( $tile . '<button data-portability-mode="alpha-more">More</button>', $flow, 'modes' ),
			'tile with a core id'              => array( '<button data-portability-mode="alpha"><span id="ran-booster-portability-export-heading"></span></button>', $flow, 'modes' ),
			'tile taking the flow root id'     => array( '<button data-portability-mode="alpha" id="ran-booster-portability-alpha">Alpha</button>', $flow, 'modes' ),
			'flow with a core id'              => array( $tile, '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden><h3 id="ran-booster-portability-mode-heading">Alpha</h3></section>', 'flows' ),
			'flow root outside core namespace' => array( $tile, '<section class="ran-booster-portability__flow" id="alpha" hidden></section>', 'flows' ),
		) as $label => list( $bad_tile, $bad_flow, $invalid ) ) {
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
		$id_nodes = self::dom_xpath( $this->render_portability_id_fixture() )->query( '//*[@id]' );
		self::assertInstanceOf( \DOMNodeList::class, $id_nodes );
		foreach ( $id_nodes as $node ) {
			self::assertInstanceOf( \DOMElement::class, $node );
			$id = $node->getAttribute( 'id' );
			if ( str_starts_with( $id, 'ran-booster-portability-' ) ) {
				$ids[]      = $id;
				$segments[] = explode( '-', substr( $id, strlen( 'ran-booster-portability-' ) ) )[0];
			}
		}
		foreach ( array( 'ran-booster-portability-export-credential-0-0', 'ran-booster-portability-export-package-0', 'ran-booster-portability-import-apply-file', 'ran-booster-portability-import-apply-password', 'ran-booster-portability-credential-lookup-storage-1' ) as $conditional_id ) {
			self::assertContains( $conditional_id, $ids );
		}
		$segments = array_values( array_unique( $segments ) );
		sort( $segments );
		self::assertSame( array( 'credential', 'credentials', 'export', 'file', 'heading', 'import', 'mode', 'package', 'password', 'review', 'target' ), $segments );

		foreach ( array_merge( $segments, array( 'mode-heading', 'export-later', '&#105;mport' ) ) as $mode ) {
			[ $html, $log ] = $this->render_pair( $mode, 'Reserved tile', 'Reserved flow' );
			self::assertStringNotContainsString( 'Reserved', $html, $mode );
			self::assertSame( 1, substr_count( $html, 'id="ran-booster-portability-mode-heading"' ), $mode );
			self::assertSame( array( $this->dropped( 'modes', 'reserved' ), $this->dropped( 'flows', 'reserved' ) ), $log, $mode );
		}
	}

	private function init_migration_hooks_env(): void {
		// Load the plugin API first so the view dispatches through a WP_Hook just as WordPress does.
		require_once dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
		require_once dirname( __DIR__ ) . '/Support/WPHTMLTagProcessor.php';
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
	}

	private function render_portability_id_fixture(): string {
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
		$portability_native_review_html       = (string) ob_get_clean();
		$portability_export_rows              = array(
			array(
				'type'       => 'plugin',
				'identifier' => 'example/example.php',
				'name'       => 'Example Plugin',
			),
		);
		$portability_export_credential_groups = array(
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
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/portability.php';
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

	/**
	 * Registers each listener with add_action() at ascending priorities, renders the page and returns its Booster log lines.
	 *
	 * @param array<string, list<callable>> $listeners Callbacks per migration hook, in priority order.
	 * @return array{0: string, 1: list<string>}
	 */
	private function render( array $listeners ): array {
		$this->start_log_capture();
		foreach ( $listeners as $hook => $callbacks ) {
			foreach ( $callbacks as $index => $callback ) {
				add_action( $hook, $callback, 10 + $index );
			}
		}

		try {
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/portability.php';
			return array( (string) ob_get_clean(), $this->captured_log_lines() );
		} finally {
			$this->stop_log_capture();
			foreach ( array_keys( $listeners ) as $hook ) {
				unset( $GLOBALS['wp_filter'][ $hook ] );
			}
		}
	}
}
