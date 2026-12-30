<?php
/**
 * Unit tests for CoreSelfUpdatePolicy release marker, source-checkout, constant-override, and bootstrap contracts.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RAN\Tests\Support\TempDirectoryTrait;
use RAN\WordPress\CoreSelfUpdatePolicy;

/** Verifies fail-closed Core self-update admission across release markers, VCS indicators, constants, and bootstrap hooks. */
#[CoversClass( CoreSelfUpdatePolicy::class )]
final class CoreSelfUpdatePolicyTest extends TestCase {
	use TempDirectoryTrait;

	private string $directory   = '';
	private string $plugin_file = '';
	private string $marker_file = '';

	#[Before]
	protected function set_up(): void {
		self::assertFalse( defined( CoreSelfUpdatePolicy::CONFIGURATION ) );
		$this->directory   = $this->make_temp_dir( 'ran-booster-self-update-' );
		$this->plugin_file = $this->directory . '/ran-booster.php';
		$this->marker_file = $this->directory . '/ran-booster-release.json';
	}

	public function test_auto_mode_requires_a_valid_official_release_marker(): void {
		self::assertSame( 'auto', $this->assert_rejected( 'release_marker_missing_or_invalid' )->diagnostics()['requested_mode'] );

		$commit = str_repeat( 'a', 40 );
		$this->write_marker( '1.2.3', $commit );
		$policy = CoreSelfUpdatePolicy::detect( $this->plugin_file, '1.2.3' );
		self::assertTrue( $policy->allows_native_discovery() );
		self::assertSame(
			array(
				'requested_mode' => 'auto',
				'effective_mode' => 'enabled',
				'reason'         => 'verified_release',
				'marker_version' => '1.2.3',
				'marker_commit'  => $commit,
			),
			$policy->diagnostics()
		);
	}

	public function test_source_checkout_indicators_disable_auto_mode_over_a_valid_marker(): void {
		$this->write_marker( '1.2.3', str_repeat( 'b', 40 ) );
		foreach ( array( '.git', '.svn', '.hg', '.bzr' ) as $indicator ) {
			$path = $this->directory . '/' . $indicator;
			self::make_dir( $path );
			$this->assert_rejected( 'source_checkout', $indicator );
			self::remove_tree( $path );
		}

		self::write_bytes( $this->directory . '/composer.json', "{}\n" );
		$this->assert_rejected( 'source_checkout', 'composer.json with valid marker' );
		self::remove_tree( $this->marker_file );
		$this->assert_rejected( 'source_checkout', 'composer.json without marker' );
	}

	public function test_rejects_mismatched_malformed_oversized_and_symlinked_markers(): void {
		$commit = str_repeat( 'a', 40 );
		foreach ( array(
			'version mismatch' => array( '9.9.9', $commit, array() ),
			'malformed commit' => array( '1.2.3', 'not-a-commit', array() ),
			'unexpected field' => array( '1.2.3', $commit, array( 'extra' => true ) ),
		) as $label => [ $version, $marker_commit, $extra ] ) {
			$this->write_marker( $version, $marker_commit, $extra );
			$this->assert_rejected( 'release_marker_missing_or_invalid', $label );
		}

		self::write_bytes( $this->marker_file, str_repeat( 'x', 4097 ) );
		$this->assert_rejected( 'release_marker_missing_or_invalid', 'oversized marker' );

		self::remove_tree( $this->marker_file );
		$target = $this->directory . '/marker-target.json';
		$this->write_marker( '1.2.3', $commit, path: $target );
		self::assertTrue( symlink( $target, $this->marker_file ) );
		$this->assert_rejected( 'release_marker_missing_or_invalid', 'symlinked marker' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	#[TestWith( array( 'enabled', false, true, 'enabled', 'configuration_enabled', null ), 'enabled without marker' )]
	#[TestWith( array( 'disabled', true, false, 'disabled', 'configuration_disabled', null ), 'disabled overrides valid marker' )]
	#[TestWith( array( 'development', false, false, 'invalid', 'configuration_invalid', null ), 'invalid fails closed' )]
	#[TestWith( array( 'auto', false, false, 'auto', 'release_marker_missing_or_invalid', 'release_marker_missing_or_invalid' ), 'auto still enforces provenance' )]
	public function test_configuration_constant_overrides( string $mode, bool $seed_marker, bool $allows, string $requested, string $reason, ?string $provenance_lock ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Exercise the exact runtime configuration constant selected by this dataset.
		define( CoreSelfUpdatePolicy::CONFIGURATION, $mode );
		if ( $seed_marker ) {
			$this->write_marker( '1.2.3', str_repeat( 'c', 40 ) );
		}

		$policy      = CoreSelfUpdatePolicy::detect( $this->plugin_file, '1.2.3' );
		$diagnostics = $policy->diagnostics();
		self::assertSame( array( $allows, $requested, $allows ? 'enabled' : 'disabled', $reason ), array( $policy->allows_native_discovery(), $diagnostics['requested_mode'], $diagnostics['effective_mode'], $diagnostics['reason'] ) );
		self::assertSame( $provenance_lock, CoreSelfUpdatePolicy::provenance_lock_reason( $this->plugin_file, '1.2.3' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provenance_takes_precedence_over_dormant_saved_false_preference(): void {
		require_once dirname( __DIR__ ) . '/Settings/GeneralPreferenceStoreWordPressFunctions.php';

		$GLOBALS['ran_booster_general_preference_raw'] = 'a:1:{s:21:"self_update_discovery";b:0;}';
		self::set_wpdb(
			new class() {
				public string $options    = 'wp_options';
				public string $last_error = '';
				public function prepare( string $query, mixed ...$arguments ): string {
					unset( $arguments );
					return $query;
				}
				public function get_var( string $query ): mixed {
					unset( $query );
					return $GLOBALS['ran_booster_general_preference_raw'];
				}
			}
		);

		// Missing marker takes precedence over dormant saved false.
		$missing = CoreSelfUpdatePolicy::detect( $this->plugin_file, '1.2.3', true );
		self::assertFalse( $missing->allows_native_discovery() );
		self::assertSame( 'release_marker_missing_or_invalid', $missing->diagnostics()['reason'] );
		self::assertSame( 'release_marker_missing_or_invalid', CoreSelfUpdatePolicy::provenance_lock_reason( $this->plugin_file, '1.2.3' ) );

		// Source checkout takes precedence over dormant saved false even alongside a valid marker.
		$commit = str_repeat( 'd', 40 );
		$this->write_marker( '1.2.3', $commit );
		self::make_dir( $this->directory . '/.git' );
		$source = CoreSelfUpdatePolicy::detect( $this->plugin_file, '1.2.3', true );
		self::assertFalse( $source->allows_native_discovery() );
		self::assertSame( 'source_checkout', $source->diagnostics()['reason'] );
		self::assertSame( 'source_checkout', CoreSelfUpdatePolicy::provenance_lock_reason( $this->plugin_file, '1.2.3' ) );

		// Once on a verified release (no source indicators, valid marker), saved false reports preference_disabled and unlocks the toggle.
		self::remove_tree( $this->directory . '/.git' );
		$pref_disabled = CoreSelfUpdatePolicy::detect( $this->plugin_file, '1.2.3', true );
		self::assertFalse( $pref_disabled->allows_native_discovery() );
		self::assertSame(
			array(
				'requested_mode' => 'disabled',
				'effective_mode' => 'disabled',
				'reason'         => 'preference_disabled',
				'marker_version' => '1.2.3',
				'marker_commit'  => $commit,
			),
			$pref_disabled->diagnostics()
		);
		self::assertNull( CoreSelfUpdatePolicy::provenance_lock_reason( $this->plugin_file, '1.2.3' ) );
	}

	public function test_bootstrap_policy_follows_the_installed_version_through_a_native_self_update(): void {
		$had_wpdb      = array_key_exists( 'wpdb', $GLOBALS );
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		self::set_wpdb(
			new class() {
				public string $options    = 'wp_options';
				public string $last_error = '';
				public function prepare( string $query, mixed ...$arguments ): string {
					unset( $arguments );
					return $query;
				}
				public function get_var( string $query ): null {
					unset( $query );
					return null;
				}
			}
		);

		try {
			self::write_bytes( $this->plugin_file, "<?php\n/*\nPlugin Name: RAN Booster\nVersion: 1.2.3\n*/\n" );
			$this->write_marker( '1.2.3', str_repeat( 'a', 40 ) );
			$core_policy = $this->bootstrap_policy();
			self::assertTrue( $core_policy()->allows_native_discovery() );

			// WordPress copies the new release into place while the updating request is still running.
			self::write_bytes( $this->plugin_file, "<?php\n/*\nPlugin Name: RAN Booster\nVersion: 1.2.4\n*/\n" );
			$this->write_marker( '1.2.4', str_repeat( 'b', 40 ) );
			self::assertSame( array( true, '1.2.4' ), array( $core_policy()->allows_native_discovery(), $core_policy()->diagnostics()['marker_version'] ) );

			// The installed header and marker must still name the same release; a source checkout is always refused.
			$this->write_marker( '1.2.3', str_repeat( 'a', 40 ) );
			self::assertSame( 'release_marker_missing_or_invalid', $core_policy()->diagnostics()['reason'] );
			$this->write_marker( '1.2.4', str_repeat( 'b', 40 ) );
			self::make_dir( $this->directory . '/.git' );
			self::assertSame( 'source_checkout', $core_policy()->diagnostics()['reason'] );
		} finally {
			if ( $had_wpdb ) {
				self::set_wpdb( $previous_wpdb );
			} elseif ( array_key_exists( 'wpdb', $GLOBALS ) ) {
				unset( $GLOBALS['wpdb'] );
			}
		}
	}

	public function test_bootstrap_reads_plugin_headers_and_detects_policy_once_after_multisite_gate(): void {
		$bootstrap       = self::bootstrap_source();
		$multisite_abort = $this->match_offset( '/\(\s*new\s+UnsupportedMultisiteBootstrap\(\s*__FILE__\s*\)\s*\)->register\(\);/', $bootstrap );
		$header_read     = $this->match_offset( '/\$ran_booster_headers\s*=\s*get_file_data\(/', $bootstrap );
		$policy_detect   = $this->match_offset( '/\$ran_booster_self_update_policy\s*=\s*CoreSelfUpdatePolicy::detect\(/', $bootstrap );
		$plugins_loaded  = $this->match_offset( "/'plugins_loaded',/", $bootstrap );

		self::assertLessThan( $header_read, $multisite_abort );
		self::assertLessThan( $policy_detect, $header_read );
		self::assertLessThan( $plugins_loaded, $policy_detect );

		$body = substr( $bootstrap, $plugins_loaded );
		self::assertMatchesRegularExpression( '/\$core_channel\s*=\s*str_contains\(\s*\$ran_booster_version,\s*\'-\'\s*\)/', $body );
		self::assertMatchesRegularExpression( '/\$update_policy\s*=\s*\$ran_booster_self_update_policy->allows_native_discovery\(\)/', $body );
		self::assertDoesNotMatchRegularExpression( '/\$current_policy\s*=\s*\$core_policy\(\);/', $body );
		self::assertDoesNotMatchRegularExpression( '/str_contains\(\s*\$core_version\(\)/', $body );
	}

	private function assert_rejected( string $reason, string $message = '' ): CoreSelfUpdatePolicy {
		$policy = CoreSelfUpdatePolicy::detect( $this->plugin_file, '1.2.3' );
		self::assertFalse( $policy->allows_native_discovery(), $message );
		self::assertSame( $reason, $policy->diagnostics()['reason'], $message );
		return $policy;
	}

	private function match_offset( string $pattern, string $subject ): int {
		if ( 1 !== preg_match( $pattern, $subject, $matches, PREG_OFFSET_CAPTURE ) ) {
			self::fail( 'Expected bootstrap pattern did not match: ' . $pattern );
		}
		return $matches[0][1];
	}

	/** @return callable():CoreSelfUpdatePolicy */
	private function bootstrap_policy(): callable {
		$bootstrap = self::bootstrap_source();
		$start     = strpos( $bootstrap, '$core_version        = ' );
		self::assertIsInt( $start );
		$policy = strpos( $bootstrap, '$core_policy         = static fn', $start );
		self::assertIsInt( $policy );
		$end = strpos( $bootstrap, "\n", $policy );
		self::assertIsInt( $end );
		$statements = substr( $bootstrap, $start, $end - $start );
		self::assertSame( array( 2, 2 ), array( substr_count( $statements, '__FILE__' ), substr_count( $statements, ";\n" ) + 1 ) );

		$plugin_file = $this->plugin_file;
		self::assertStringEndsWith( '/ran-booster.php', $plugin_file );
		$header_reader = 'if ( ! function_exists( __NAMESPACE__ . "\\\\get_file_data" ) ) { function get_file_data( string $file, array $headers ): array { unset( $headers ); return array( "version" => 1 === preg_match( "/^[ \\t\\/*#@]*Version:(.*)$/mi", (string) file_get_contents( $file ), $match ) ? trim( $match[1] ) : "" ); } }';
		// phpcs:ignore Squiz.PHP.Eval.Discouraged -- Test executes the exact bounded production statements rather than reimplementing them.
		$core_policy = eval( 'namespace RAN\\Tests\\WordPress\\CoreSelfUpdateBootstrapFixture; use RAN\\WordPress\\CoreSelfUpdatePolicy; ' . $header_reader . ' ' . str_replace( '__FILE__', '$plugin_file', $statements ) . ' return $core_policy;' );
		self::assertIsCallable( $core_policy );
		return $core_policy;
	}

	/** @param array<string, mixed> $extra */
	private function write_marker( string $version, string $commit, array $extra = array(), ?string $path = null ): void {
		$payload = array(
			'schema'         => 'ran-booster-core-release',
			'schema_version' => 1,
			'version'        => $version,
			'commit'         => $commit,
		) + $extra;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone policy fixtures write deterministic JSON independent of WordPress APIs.
		self::write_bytes( $path ?? $this->marker_file, json_encode( $payload, JSON_THROW_ON_ERROR ) );
	}

	private static function bootstrap_source(): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Native I/O reads local production bootstrap bytes directly.
		$bytes = file_get_contents( dirname( __DIR__, 2 ) . '/ran-booster.php' );
		self::assertIsString( $bytes );
		return $bytes;
	}

	private static function set_wpdb( mixed $wpdb ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Supplies and restores the bounded fresh-option database boundary around bootstrap policy tests.
		$GLOBALS['wpdb'] = $wpdb;
	}

	private static function write_bytes( string $path, string $bytes ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Native I/O writes isolated policy fixtures without WordPress filesystem bootstrap.
		self::assertIsInt( file_put_contents( $path, $bytes ) );
	}
}
