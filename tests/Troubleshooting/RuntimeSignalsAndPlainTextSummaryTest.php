<?php
/**
 * Isolated unit and privacy-canary tests for zero-leak environment facts,
 * managed-package runtime flags, and the plain-text support summary.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Troubleshooting;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Troubleshooting\InstallationFacts;
use RAN\Troubleshooting\SupportReport;

/** Privacy-canary and runtime-signal contract tests in clean-slate subprocesses. */
final class RuntimeSignalsAndPlainTextSummaryTest extends TestCase {
	private ?string $previous_error_log = null;

	/** @var array<mixed>|null */
	private ?array $previous_server = null;

	/** @var list<string> */
	private array $created_temp_dirs = array();

	#[Before]
	protected function load_isolated_runtime_stubs(): void {
		$this->previous_server = $_SERVER;
		require_once __DIR__ . '/RuntimeSignalsWordPressFunctions.php';
	}

	#[After]
	protected function restore_isolated_runtime_state(): void {
		$removed_all = true;
		try {
			foreach ( array_reverse( $this->created_temp_dirs ) as $path ) {
				if ( is_dir( $path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove isolated temporary fixture directory.
					$removed_all = rmdir( $path ) && $removed_all;
				}
			}
			$this->created_temp_dirs = array();
		} finally {
			clearstatcache();
			if ( null !== $this->previous_server ) {
				$_SERVER               = $this->previous_server;
				$this->previous_server = null;
			}
			unset( $GLOBALS['wp_version'], $GLOBALS['wpdb'] );
			foreach ( array( 'ran_booster_test_temp_dir', 'ran_booster_test_plugins', 'ran_booster_test_active_plugins', 'ran_booster_test_mu_plugins', 'ran_booster_test_themes', 'ran_booster_test_is_block_theme', 'ran_booster_test_is_child_theme', 'ran_booster_test_active_stylesheet', 'ran_booster_support_version', 'ran_booster_activity_options' ) as $key ) {
				unset( $GLOBALS[ $key ] );
			}
			if ( null !== $this->previous_error_log ) {
				$this->set_error_log( $this->previous_error_log );
				$this->previous_error_log = null;
			}
		}
		self::assertTrue( $removed_all );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_environment_defaults_then_emits_zero_leak_runtime_signals_and_withholds_all_canaries(): void {
		self::assertFalse( defined( 'WP_ACCESSIBLE_HOSTS' ) || defined( 'PANTHEON_ENVIRONMENT' ) || defined( 'WPINC' ) );

		$suffix           = bin2hex( random_bytes( 6 ) );
		$error_log_canary = sys_get_temp_dir() . '/private-error-log-canary-' . $suffix . '.log';
		$content_canary   = sys_get_temp_dir() . '/private-content-dir-canary-' . $suffix;
		$temp_canary      = sys_get_temp_dir() . '/private-temp-dir-canary-' . $suffix;

		// Phase 1: nonexistent disk paths, default error_log, proxy headers, and undefined platform constants.
		$this->set_error_log( '' );
		define( 'WP_CONTENT_DIR', $content_canary );
		$GLOBALS['ran_booster_test_temp_dir']       = $temp_canary;
		$GLOBALS['ran_booster_test_is_block_theme'] = false;
		$GLOBALS['ran_booster_test_is_child_theme'] = false;
		$_SERVER['HTTP_X_FORWARDED_PROTO']          = 'https';
		unset( $_SERVER['HTTP_CF_RAY'], $_SERVER['KUBERNETES_SERVICE_HOST'] );

		$defaults        = ( new InstallationFacts( new ProviderRegistry() ) )->environment();
		$joined_defaults = implode( "\n", $defaults );
		self::assertSame( 'Default', $defaults['PHP INI error_log'] );
		self::assertSame( 'Unknown', $defaults['Content free space'] );
		self::assertSame( 'Unknown', $defaults['Temp free space'] );
		self::assertSame( 'Undefined', $defaults['WP_ACCESSIBLE_HOSTS'] );
		self::assertSame( 'Self-hosted / unrecognized', $defaults['Hosting platform'] );
		self::assertSame( 'Proxy headers detected', $defaults['Reverse proxy / CDN'] );
		self::assertSame( 'Classic', $defaults['Active theme type'] );
		self::assertSame( 'Standalone', $defaults['Active theme hierarchy'] );
		self::assertStringNotContainsString( 'private-content-dir-canary', $joined_defaults );
		self::assertStringNotContainsString( 'private-temp-dir-canary', $joined_defaults );

		// Phase 2: materialize both directories and define platform/host constants monotonically.
		$this->create_temp_dir( $content_canary );
		$this->create_temp_dir( $temp_canary );
		$this->set_error_log( $error_log_canary );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated fixture simulating WordPress constant.
		define( 'WP_ACCESSIBLE_HOSTS', 'secret-host-canary.internal,*.private-corp.example' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated fixture simulating hosting platform constant.
		define( 'PANTHEON_ENVIRONMENT', 'live-account-canary-42' );
		unset( $_SERVER['HTTP_X_FORWARDED_PROTO'] );
		$_SERVER['KUBERNETES_SERVICE_HOST']         = '10.96.0.1';
		$_SERVER['HTTP_CF_RAY']                     = '89abcdef01234567-SJC';
		$GLOBALS['ran_booster_test_plugins']        = array(
			'alpha-secret-plugin/alpha.php' => array( 'Name' => 'Secret Alpha Plugin' ),
			'beta-secret-plugin/beta.php'   => array( 'Name' => 'Secret Beta Plugin' ),
			'gamma-secret-plugin/gamma.php' => array( 'Name' => 'Secret Gamma Plugin' ),
		);
		$GLOBALS['ran_booster_test_active_plugins'] = array( 'alpha-secret-plugin/alpha.php', 'gamma-secret-plugin/gamma.php' );
		$GLOBALS['ran_booster_test_mu_plugins']     = array( 'mu-secret-loader.php' => array( 'Name' => 'Secret MU Loader' ) );
		$GLOBALS['ran_booster_test_themes']         = array(
			'secret-parent-theme' => self::theme_stub( 'secret-parent-theme', 'secret-parent-theme', true ),
			'secret-child-theme'  => self::theme_stub( 'secret-child-theme', 'secret-parent-theme', true, true ),
		);
		$GLOBALS['ran_booster_test_is_block_theme'] = true;
		$GLOBALS['ran_booster_test_is_child_theme'] = true;

		$rows = ( new InstallationFacts( new ProviderRegistry() ) )->environment();
		self::assertSame( 'Configured; value withheld', $rows['PHP INI error_log'] );
		self::assertMatchesRegularExpression( '/\A[0-9]+ MB\z/', $rows['PHP peak memory'] );
		self::assertMatchesRegularExpression( '/\A[0-9]+ MB\z/', $rows['Content free space'] );
		self::assertMatchesRegularExpression( '/\A[0-9]+ MB\z/', $rows['Temp free space'] );
		self::assertSame( 'Managed (Pantheon)', $rows['Hosting platform'] );
		self::assertSame( 'Yes', $rows['Containerized'] );
		self::assertSame( 'Cloudflare', $rows['Reverse proxy / CDN'] );
		self::assertSame( 'Configured; value withheld', $rows['WP_ACCESSIBLE_HOSTS'] );
		self::assertSame( '2 active / 3 total', $rows['Installed plugins'] );
		self::assertSame( '1', $rows['Must-use plugins'] );
		self::assertSame( '2', $rows['Installed themes'] );
		self::assertSame( 'Block', $rows['Active theme type'] );
		self::assertSame( 'Child', $rows['Active theme hierarchy'] );

		$joined = implode( "\n", $rows );
		foreach ( array( $error_log_canary, $content_canary, $temp_canary, 'secret-host-canary', 'private-corp.example', 'live-account-canary', '10.96.0.1', '89abcdef01234567', 'alpha-secret-plugin', 'Secret Alpha Plugin', 'mu-secret-loader', 'secret-parent-theme', 'secret-child-theme' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $joined );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_support_report_package_flags_plain_text_summary_view_and_privacy_canaries(): void {
		self::assertFalse( defined( 'WP_CONTENT_DIR' ) || defined( 'WP_ACCESSIBLE_HOSTS' ) || defined( 'PANTHEON_ENVIRONMENT' ) || defined( 'WPINC' ) );

		require_once __DIR__ . '/SupportReportWordPressFunctions.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated runtime version fixture.
		$GLOBALS['wp_version'] = '7.0.2';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolated database version fixture.
		$GLOBALS['wpdb']                        = new class() {
			public function db_version(): string {
				return '8.4.6';
			}
		};
		$GLOBALS['ran_booster_support_version'] = '1.0.0-beta.60';
		$this->set_error_log( '/var/private/secret-php-error-canary.log' );
		$GLOBALS['ran_booster_test_active_plugins']    = array( 'secret-plugin/secret-plugin.php' );
		$GLOBALS['ran_booster_test_active_stylesheet'] = 'secret-child-theme';
		$GLOBALS['ran_booster_test_themes']            = array(
			'secret-parent-theme'     => self::theme_stub( 'secret-parent-theme', 'secret-parent-theme', false ),
			'secret-child-theme'      => self::theme_stub( 'secret-child-theme', 'secret-parent-theme', true, true ),
			'secret-standalone-theme' => self::theme_stub( 'secret-standalone-theme', 'secret-standalone-theme', true ),
		);

		$plugins       = self::plugin_repo_stub(
			array(
				self::pkg_row( 'secret-plugin/secret-plugin.php', 'private-org/monorepo-secret', 'automatic', 'branch', '1', 'packages/secret-subdir-canary' ),
				self::pkg_row( 'inactive-plugin/inactive.php', 'private-org/plain-plugin', 'manual', 'release_asset', '0' ),
			)
		);
		$themes        = self::theme_repo_stub(
			array(
				self::pkg_row( 'secret-parent-theme', 'private-org/parent-repo', 'manual', 'branch', '0' ),
				self::pkg_row( 'secret-child-theme', 'private-org/child-repo', 'automatic', 'branch', '1', 'themes/secret-child-subdir-canary' ),
				self::pkg_row( 'secret-standalone-theme', 'private-org/standalone-repo', 'disabled', 'release_asset', '0' ),
				self::pkg_row( 'missing-theme-slug', 'private-org/missing-repo', 'disabled', 'branch', '0' ),
			)
		);
		$activity_rows = array();
		for ( $i = 1; $i <= 7; ++$i ) {
			$activity_rows[] = (object) array(
				'id'               => (string) ( 100 - $i ),
				'correlation'      => str_repeat( dechex( $i ), 32 ),
				'started_at'       => sprintf( '2026-10-31 00:0%d:00', $i ),
				'completed_at'     => sprintf( '2026-10-31 00:0%d:05', $i ),
				'provider'         => 'gh',
				'subject_identity' => 'secret-plugin/secret-plugin.php',
				'subject_type'     => 'plugin',
				'operation'        => 'deployment.manual',
				'status'           => 1 === $i ? 'failed' : 'succeeded',
				'reason'           => 1 === $i ? 'diagnostics.partial' : 'diagnostics.passed',
				'message'          => 'ghp_secretTokenCanary12345678901234567890 admin@private-canary.test whsec_signingKeyCanary',
				'actor'            => 'private-admin@canary.test',
			);
		}
		$connection                              = new ActivityConnection();
		$connection->read_results                = array( $activity_rows );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );

		$report   = new SupportReport( new InstallationFacts( new ProviderRegistry() ), activity: new ActivityStore( $connection ), plugins: $plugins, themes: $themes, clock: static fn(): float => 1761868800.0 );
		$captured = $report->generate(
			array(
				'state'  => 'healthy',
				'secret' => 'whsec_signingKeyCanary',
			),
			array(
				'state' => 'completed',
				'local' => array(
					array(
						'status'      => 'warning',
						'code'        => 'local.deployment_worker.cron_disabled',
						'message'     => 'private-worker-prose-canary',
						'remediation' => 'private-remediation-canary',
					),
				),
			)
		);

		$records = json_decode( $captured['text'], true, 512, JSON_THROW_ON_ERROR )['sections']['managed_packages']['data']['records'];
		self::assertCount( 6, $records );
		self::assertSame( array( true, true ), array( $records[0]['active'], $records[0]['subdirectory'] ) );
		self::assertArrayNotHasKey( 'theme_kind', $records[0] );
		self::assertArrayNotHasKey( 'theme_hierarchy', $records[0] );
		self::assertSame( array( false, false ), array( $records[1]['active'], $records[1]['subdirectory'] ) );
		self::assertSame( array( false, 'classic', 'parent' ), array( $records[2]['active'], $records[2]['theme_kind'], $records[2]['theme_hierarchy'] ) );
		self::assertSame( array( true, true, 'block', 'child' ), array( $records[3]['active'], $records[3]['subdirectory'], $records[3]['theme_kind'], $records[3]['theme_hierarchy'] ) );
		self::assertSame( array( false, 'block', 'standalone' ), array( $records[4]['active'], $records[4]['theme_kind'], $records[4]['theme_hierarchy'] ) );
		self::assertSame( array( false, 'unknown', 'unknown' ), array( $records[5]['active'], $records[5]['theme_kind'], $records[5]['theme_hierarchy'] ) );

		$summary = SupportReport::plain_text_summary( $captured['text'] );
		foreach ( array( 'Booster: 1.0.0-beta.60', 'WordPress: 7.0.2', 'PHP INI error_log: Configured; value withheld', 'Storage: healthy (source=none, location=unconfigured)', 'Worker health: warning (local.deployment_worker.cron_disabled)', 'ref:' . str_repeat( '1', 32 ), 'ref:' . str_repeat( '5', 32 ) ) as $expected ) {
			self::assertStringContainsString( $expected, $summary );
		}
		self::assertStringNotContainsString( 'ref:' . str_repeat( '6', 32 ), $summary );
		foreach ( array( '/var/private/secret-php-error-canary.log', 'secret-subdir-canary', 'secret-child-subdir-canary', 'secret-plugin', 'secret-parent-theme', 'secret-child-theme', 'secret-standalone-theme', 'missing-theme-slug', 'ghp_secretTokenCanary', 'whsec_signingKeyCanary', 'admin@private-canary.test', 'private-worker-prose-canary' ) as $canary ) {
			self::assertStringNotContainsString( $canary, $captured['text'] );
			self::assertStringNotContainsString( $canary, $summary );
		}

		// phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Lowercase JSON key matching SupportReport::environment_keys().
		$safe = SupportReport::plain_text_summary( '{"capture_started_at":"/etc/passwd","coverage":"ghp_leakedToken","sections":{"environment":{"data":{"wordpress":"7.0.2+secret","php_ini_error_log":"/var/log/secret.log"}},"installation":{"data":{"version":"evil-version"}},"storage":{"state":"Included","data":{"state":"/var/secrets/vault.json","location_kind":"/srv/private/location-canary"}},"activity":{"state":"Included","data":{"records":[{"started_at":"bad","operation":"evil.op","status":"evil","reason":"evil","subject":"secret-plugin-slug","correlation":"not-hex-token"}]}}}}' );
		foreach ( array( '/etc/passwd', 'ghp_leakedToken', '/var/log/secret.log', 'evil-version', '/var/secrets/vault.json', '/srv/private/location-canary', 'location=', 'secret-plugin-slug', 'not-hex-token' ) as $injected ) {
			self::assertStringNotContainsString( $injected, $safe );
		}
		self::assertSame( '', SupportReport::plain_text_summary( 'not json' ) );

		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$troubleshooting      = array( 'report_generated' => false );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting-support-report.php';
		$initial_html = (string) ob_get_clean();
		self::assertSame( 1, substr_count( $initial_html, 'data-copy-value-button' ) );
		self::assertMatchesRegularExpression( '/<button[^>]*hide-if-no-js[^>]*data-support-report-summary-copy[^>]*disabled/', $initial_html );

		$troubleshooting = array(
			'report_generated' => true,
			'report'           => $captured['text'],
			'report_filename'  => $captured['filename'],
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting-support-report.php';
		$generated_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Copy plain-text summary', $generated_html );
		self::assertStringContainsString( 'RAN Booster Support Summary', $generated_html );
		self::assertStringNotContainsString( 'whsec_signingKeyCanary', $generated_html );
	}

	private function create_temp_dir( string $path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated temporary fixture directory.
		self::assertTrue( mkdir( $path, 0777, true ) );
		$this->created_temp_dirs[] = $path;
		clearstatcache();
	}

	private function set_error_log( string $path ): void {
		// phpcs:ignore WordPress.PHP.IniSet.Risky -- Isolated process fixture testing PHP INI error_log posture and withholding.
		$previous = ini_set( 'error_log', $path );
		self::assertIsString( $previous );
		if ( null === $this->previous_error_log ) {
			$this->previous_error_log = $previous;
		}
	}

	/** @return array<string, string> */
	private static function pkg_row( string $package, string $repo, string $policy, string $source, string $has_sub, ?string $raw_sub = null ): array {
		$row = array(
			'package'           => $package,
			'repository'        => $repo,
			'branch'            => 'main',
			'provider'          => 'gh',
			'deployment_policy' => $policy,
			'source'            => $source,
			'has_subdirectory'  => $has_sub,
		);
		if ( null !== $raw_sub ) {
			$row['subdirectory'] = $raw_sub;
		}
		return $row;
	}

	/** @param list<array<string, string>> $records */
	private static function plugin_repo_stub( array $records ): PluginRepository {
		return new class( $records ) extends PluginRepository {
			/** @param list<array<string, string>> $records */
			public function __construct( private readonly array $records ) {}
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => false,
					'records'   => array_slice( $this->records, 0, $limit ),
				);
			}
		};
	}

	/** @param list<array<string, string>> $records */
	private static function theme_repo_stub( array $records ): ThemeRepository {
		return new class( $records ) extends ThemeRepository {
			/** @param list<array<string, string>> $records */
			public function __construct( private readonly array $records ) {}
			public function support_snapshot( int $limit = 100 ): array {
				return array(
					'available' => true,
					'truncated' => false,
					'records'   => array_slice( $this->records, 0, $limit ),
				);
			}
		};
	}

	private static function theme_stub( string $stylesheet, string $template, bool $block, bool $has_parent = false ): object {
		return new class( $stylesheet, $template, $block, $has_parent ) {
			public function __construct( private readonly string $stylesheet, private readonly string $template, private readonly bool $block, private readonly bool $has_parent ) {}
			public function exists(): bool {
				return true;
			}
			public function is_block_theme(): bool {
				return $this->block;
			}
			public function get_stylesheet(): string {
				return $this->stylesheet;
			}
			public function get_template(): string {
				return $this->template;
			}
			public function parent(): object|false {
				return $this->has_parent ? new \stdClass() : false;
			}
		};
	}
}
