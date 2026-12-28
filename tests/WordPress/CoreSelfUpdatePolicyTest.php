<?php
/**
 * Unit tests for CoreSelfUpdatePolicy release marker, source-checkout, constant-override, and bootstrap contracts.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\WordPress;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\WordPress\CoreSelfUpdatePolicy;

/** Verifies fail-closed Core self-update admission across release markers, VCS indicators, constants, and bootstrap hooks. */
#[CoversClass( CoreSelfUpdatePolicy::class )]
final class CoreSelfUpdatePolicyTest extends TestCase {

	private string $directory   = '';
	private string $plugin_file = '';
	private string $marker_file = '';

	#[Before]
	protected function set_up(): void {
		self::assertFalse( defined( CoreSelfUpdatePolicy::CONFIGURATION ) );
		$this->directory   = sys_get_temp_dir() . '/ran-booster-self-update-' . bin2hex( random_bytes( 6 ) );
		$this->plugin_file = $this->directory . '/ran-booster.php';
		$this->marker_file = $this->directory . '/ran-booster-release.json';
		self::make_directory( $this->directory );
	}

	#[After]
	protected function tear_down(): void {
		if ( '' === $this->directory || ! is_dir( $this->directory ) ) {
			return;
		}
		$entries = scandir( $this->directory );
		self::assertIsArray( $entries );
		foreach ( array_diff( $entries, array( '.', '..' ) ) as $entry ) {
			self::remove_path( $this->directory . '/' . $entry );
		}
		self::remove_path( $this->directory );
	}

	public function test_auto_mode_requires_a_valid_official_release_marker(): void {
		$missing = $this->assert_rejected( 'release_marker_missing_or_invalid' );
		self::assertSame( 'auto', $missing->diagnostics()['requested_mode'] );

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
			self::make_directory( $path );
			$this->assert_rejected( 'source_checkout', $indicator );
			self::remove_path( $path );
		}

		self::write_bytes( $this->directory . '/composer.json', "{}\n" );
		$this->assert_rejected( 'source_checkout', 'composer.json with valid marker' );
		self::remove_path( $this->marker_file );
		$this->assert_rejected( 'source_checkout', 'composer.json without marker' );
	}

	public function test_rejects_mismatched_malformed_oversized_and_symlinked_markers(): void {
		$commit = str_repeat( 'a', 40 );
		$cases  = array(
			'version mismatch' => array( '9.9.9', $commit, array() ),
			'malformed commit' => array( '1.2.3', 'not-a-commit', array() ),
			'unexpected field' => array( '1.2.3', $commit, array( 'extra' => true ) ),
		);
		foreach ( $cases as $label => list( $version, $marker_commit, $extra ) ) {
			$this->write_marker( $version, $marker_commit, $extra );
			$this->assert_rejected( 'release_marker_missing_or_invalid', $label );
		}

		self::write_bytes( $this->marker_file, str_repeat( 'x', 4097 ) );
		$this->assert_rejected( 'release_marker_missing_or_invalid', 'oversized marker' );

		self::remove_path( $this->marker_file );
		$target = $this->directory . '/marker-target.json';
		$this->write_marker( '1.2.3', $commit, path: $target );
		self::assertTrue( symlink( $target, $this->marker_file ) );
		$this->assert_rejected( 'release_marker_missing_or_invalid', 'symlinked marker' );
	}

	/** @return iterable<string, array{0: string, 1: bool, 2: bool, 3: string, 4: string}> */
	public static function configuration_overrides(): iterable {
		yield 'enabled without marker' => array( 'enabled', false, true, 'enabled', 'configuration_enabled' );
		yield 'disabled overrides valid marker' => array( 'disabled', true, false, 'disabled', 'configuration_disabled' );
		yield 'invalid fails closed' => array( 'development', false, false, 'invalid', 'configuration_invalid' );
	}

	#[DataProvider( 'configuration_overrides' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_configuration_constant_overrides( string $mode, bool $seed_marker, bool $allows, string $requested, string $reason ): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.VariableConstantNameFound -- Exercise the exact runtime configuration constant selected by this dataset.
		define( CoreSelfUpdatePolicy::CONFIGURATION, $mode );
		if ( $seed_marker ) {
			$this->write_marker( '1.2.3', str_repeat( 'c', 40 ) );
		}

		$policy      = CoreSelfUpdatePolicy::detect( $this->plugin_file, '1.2.3' );
		$diagnostics = $policy->diagnostics();
		self::assertSame( $allows, $policy->allows_native_discovery() );
		self::assertSame( $requested, $diagnostics['requested_mode'] );
		self::assertSame( $allows ? 'enabled' : 'disabled', $diagnostics['effective_mode'] );
		self::assertSame( $reason, $diagnostics['reason'] );
	}

	public function test_bootstrap_policy_follows_the_installed_version_through_a_native_self_update(): void {
		$snapshot      = $GLOBALS;
		$had_wpdb      = array_key_exists( 'wpdb', $snapshot );
		$previous_wpdb = $snapshot['wpdb'] ?? null;
		// The fresh preference read sees no saved General Settings row.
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
			self::assertTrue( $core_policy()->allows_native_discovery() );
			self::assertSame( '1.2.4', $core_policy()->diagnostics()['marker_version'] );

			// The installed header and marker must still name the same release.
			$this->write_marker( '1.2.3', str_repeat( 'a', 40 ) );
			self::assertSame( 'release_marker_missing_or_invalid', $core_policy()->diagnostics()['reason'] );

			// A source checkout is still refused whatever its header and marker say.
			$this->write_marker( '1.2.4', str_repeat( 'b', 40 ) );
			self::make_directory( $this->directory . '/.git' );
			self::assertSame( 'source_checkout', $core_policy()->diagnostics()['reason'] );
		} finally {
			if ( $had_wpdb ) {
				self::set_wpdb( $previous_wpdb );
			} else {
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

		$plugins_loaded_body = substr( $bootstrap, $plugins_loaded );
		self::assertMatchesRegularExpression( '/\$core_channel\s*=\s*str_contains\(\s*\$ran_booster_version,\s*\'-\'\s*\)/', $plugins_loaded_body );
		self::assertMatchesRegularExpression( '/\$update_policy\s*=\s*\$ran_booster_self_update_policy->allows_native_discovery\(\)/', $plugins_loaded_body );
		self::assertDoesNotMatchRegularExpression( '/\$current_policy\s*=\s*\$core_policy\(\);/', $plugins_loaded_body );
		self::assertDoesNotMatchRegularExpression( '/str_contains\(\s*\$core_version\(\)/', $plugins_loaded_body );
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

	/**
	 * Builds the policy callback from the exact production bootstrap statements.
	 *
	 * @return callable():CoreSelfUpdatePolicy
	 */
	private function bootstrap_policy(): callable {
		$bootstrap = self::bootstrap_source();
		$start     = strpos( $bootstrap, '$core_version        = ' );
		self::assertIsInt( $start );
		$policy = strpos( $bootstrap, '$core_policy         = static fn', $start );
		self::assertIsInt( $policy );
		$end = strpos( $bootstrap, "\n", $policy );
		self::assertIsInt( $end );
		$statements = substr( $bootstrap, $start, $end - $start );
		self::assertSame( 2, substr_count( $statements, '__FILE__' ) );
		self::assertSame( 2, substr_count( $statements, ";\n" ) + 1 );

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

	private static function make_directory( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native I/O creates isolated policy fixture directories without WordPress filesystem bootstrap.
		self::assertTrue( mkdir( $path, 0700 ) );
	}

	private static function remove_path( string $path ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native I/O removes isolated policy fixture directories during cleanup.
			self::assertTrue( rmdir( $path ) );
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native I/O removes isolated policy fixture files and symlinks during cleanup.
		self::assertTrue( unlink( $path ) );
	}
}
