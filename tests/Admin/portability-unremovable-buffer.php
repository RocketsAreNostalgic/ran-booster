<?php
/**
 * Run by PortabilityMigrationHooksTest in a PHP process of its own: a migration callback leaves open a buffer that may
 * not be removed, which PHPUnit's own buffer cleanup could never close. The first argument picks the variant: a
 * cleanable buffer, text printed before the buffer opens, a buffer that cannot be cleaned either, or a callback that
 * throws after opening a cleanable one. Prints one JSON
 * line of diagnostics and Booster log lines; the page follows when PHP flushes the remaining buffers at exit.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/bootstrap.php';
require dirname( __DIR__ ) . '/Support/WordPressPluginApi.php';
require dirname( __DIR__ ) . '/Support/WPHTMLTagProcessor.php';
require __DIR__ . '/AdminViewWordPressFunctions.php';

( static function ( string $variant ): void {
	$diagnostics = array();
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- The probe records every diagnostic the view raises.
	set_error_handler(
		static function ( int $level, string $message ) use ( &$diagnostics ): bool {
			$diagnostics[] = $level . ': ' . $message;

			return true;
		}
	);
	$capture = new \RAN\Logging\TemporaryDebugCapture( sys_get_temp_dir() . '/secrets.json' );
	$capture->start();
	\RAN\Logging\BoosterLogger::configure_capture( $capture );
	$printer = static function ( string $markup ): \Closure {
		return static function () use ( $markup ): void {
			echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Prints fixed add-on fixture markup to exercise Core's capture.
		};
	};
	add_action(
		'ran_booster_portability_render_migration_modes',
		static function () use ( $variant ): void {
			if ( 'printed-first' === $variant ) {
				echo 'printed-first-canary';
			}
			ob_start( null, 0, 'uncleanable' === $variant ? PHP_OUTPUT_HANDLER_FLUSHABLE : PHP_OUTPUT_HANDLER_STDFLAGS & ~PHP_OUTPUT_HANDLER_REMOVABLE );
			echo '<button type="button" class="ran-booster-portability__mode" data-portability-mode="stuck">stuck-canary</button>';
			if ( 'throwing' === $variant ) {
				throw new \RuntimeException( 'fixture failure' );
			}
		}
	);
	add_action( 'ran_booster_portability_render_migration_modes', $printer( '<button type="button" class="ran-booster-portability__mode" data-portability-mode="alpha" aria-controls="ran-booster-portability-alpha">Alpha</button>' ), 11 );
	add_action( 'ran_booster_portability_render_migration_flows', $printer( '<section class="ran-booster-portability__flow" id="ran-booster-portability-alpha" hidden>Alpha flow</section>' ) );

	$portability_review_rows                    = array();
	$portability_credential_rows                = array();
	$portability_export_rows                    = array();
	$portability_export_unavailable             = false;
	$portability_export_credential_groups       = array();
	$portability_export_credentials_unavailable = false;
	require dirname( __DIR__, 2 ) . '/views/portability.php';

	$report = array(
		'diagnostics' => $diagnostics,
		'log'         => array_values( array_map( 'strval', array_column( $capture->snapshot()['entries'], 'line' ) ) ),
	);
	\RAN\Logging\BoosterLogger::configure_capture( null );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The report bypasses the open buffers that hold the page.
	fwrite( STDOUT, json_encode( $report ) . "\n" );
} )( (string) ( $GLOBALS['argv'][1] ?? 'cleanable' ) );
