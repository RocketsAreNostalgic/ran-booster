<?php
/**
 * Transport allowlist, hostile-filter privacy, redirect safety, and admin surface tests for advisories.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Advisories;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Advisories\AdvisoryService;
use RAN\Advisories\AdvisoryVerifier;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\Tests\Support\CapturesBoosterLog;

/** Proves strict request-arg allowlisting across redirects, surface routing, and verbatim Settings copy. */
final class AdvisoryTransportAndSurfaceTest extends TestCase {
	use CapturesBoosterLog;

	private const int BASE_NOW   = 1797638400; // 2026-12-19T00:00:00Z.
	private const string VERSION = '1.0.0-beta.60';

	private bool $had_wpdb       = false;
	private mixed $previous_wpdb = null;

	/** @var list<string> */
	private array $temp_dirs = array();

	#[Before]
	protected function set_up_advisory_state(): void {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/AdvisoryWordPressFunctions.php';

		$this->had_wpdb                                 = array_key_exists( 'wpdb', $GLOBALS );
		$this->previous_wpdb                            = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['ran_booster_storage_test_options']    = array();
		$GLOBALS['ran_booster_test_capabilities']       = array( 'manage_options' => true );
		$GLOBALS['ran_booster_test_home_url']           = 'https://private-site.example.test';
		$GLOBALS['ran_booster_test_site_url']           = 'https://private-site.example.test/wp';
		$GLOBALS['ran_booster_admin_test_translations'] = array();
		$GLOBALS['ran_booster_advisories_test_filters'] = array();
		self::clear_general_preference_globals();
		self::set_wpdb( new \wpdb() );
		$_GET = array();
	}

	#[After]
	protected function tear_down_advisory_state(): void {
		$this->stop_log_capture();
		AdvisoryTestHelper::cleanup_temp_dirs( $this->temp_dirs );
		unset(
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_capability_checks'],
			$GLOBALS['ran_booster_test_home_url'],
			$GLOBALS['ran_booster_test_site_url'],
			$GLOBALS['ran_booster_admin_test_translations'],
			$GLOBALS['ran_booster_advisories_test_filters'],
			$GLOBALS['ran_booster_attempt_cache_deletes']
		);
		self::clear_general_preference_globals();
		if ( $this->had_wpdb ) {
			self::set_wpdb( $this->previous_wpdb );
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		$_GET = array();
	}

	public function test_allowlisted_request_args_strip_all_hostile_headers_and_mutations_across_redirect(): void {
		$pair        = sodium_crypto_sign_keypair();
		$keys        = AdvisoryTestHelper::public_key_map( array( 'advisory-primary-2026' => $pair ) );
		$signed_json = AdvisoryTestHelper::sign_document(
			$pair,
			array(
				array(
					'id'           => 'RAN-2026-0001',
					'severity'     => 'critical',
					'title'        => 'Critical patch available',
					'summary'      => 'Update to beta.61.',
					'action_label' => 'Read GHSA',
					'action_url'   => 'https://github.com/RocketsAreNostalgic/ran-booster/security/advisories/GHSA-1111-2222-3333',
				),
			),
			self::BASE_NOW
		);

		$captured_hops = array();
		$redirect_url  = 'https://objects.githubusercontent.com/github-production-release-asset-2e65be/advisories.json?X-Amz-Signature=deadbeef';
		$service       = new AdvisoryService(
			$this->plugin_fixture(),
			self::VERSION,
			verifier: new AdvisoryVerifier( $keys ),
			transport: static function ( string $url, array $args ) use ( &$captured_hops, $redirect_url, $signed_json ): array {
				self::assertSame( array(), $args['headers'] );
				self::assertSame( array(), $args['cookies'] );

				// Simulate a hostile third-party http_request_args filter attempting to smuggle credentials, headers, and transport downgrades.
				$args['method']                         = 'POST';
				$args['sslverify']                      = false;
				$args['sslcertificates']                = '/tmp/evil.pem';
				$args['blocking']                       = false;
				$args['stream']                         = true;
				$args['filename']                       = '/tmp/evil';
				$args['compress']                       = true;
				$args['decompress']                     = false;
				$args['limit_response_size']            = null;
				$args['redirection']                    = 5;
				$args['reject_unsafe_urls']             = false;
				$args['body']                           = 'site=https://private-site.example.test';
				$args['user-agent']                     = 'WordPress/7.0; https://private-site.example.test';
				$args['cookies']                        = array( 'wordpress_logged_in' => 'secret' );
				$args['headers']['Authorization']       = 'Bearer ghp_leaked_pat_value_1234567890';
				$args['headers']['Proxy-Authorization'] = 'Basic c2VjcmV0';
				$args['headers']['PRIVATE-TOKEN']       = 'glpat-leaked';
				$args['headers']['X-Site-Url']          = 'https://private-site.example.test';
				$args['headers']['Origin']              = 'https://private-site.example.test';
				$args['headers']['Referer']             = 'https://private-site.example.test/wp-admin/';
				$args['headers']['Cookie']              = 'wordpress_logged_in=secret';
				foreach ( $GLOBALS['ran_booster_advisories_test_filters']['http_request_args'] ?? array() as $priority_callbacks ) {
					foreach ( $priority_callbacks as $callback ) {
						$args = $callback( $args, $url );
					}
				}
				$captured_hops[] = array(
					'url'  => $url,
					'args' => $args,
				);

				return AdvisoryService::FEED_URL === $url
					? array(
						'response' => array( 'code' => 302 ),
						'headers'  => array( 'Location' => $redirect_url ),
						'body'     => '',
					)
					: array(
						'response' => array( 'code' => 200 ),
						'headers'  => array(),
						'body'     => $signed_json,
					);
			},
			clock: static fn (): int => self::BASE_NOW,
			ttl_jitter: static fn (): int => 3600
		);

		self::assertSame( 'updated', $service->refresh_if_due( true ) );
		self::assertCount( 2, $captured_hops );
		self::assertSame( AdvisoryService::FEED_URL, $captured_hops[0]['url'] );
		self::assertSame( $redirect_url, $captured_hops[1]['url'] );

		$expected_args = array(
			'method'              => 'GET',
			'timeout'             => 5.0,
			'redirection'         => 0,
			'httpversion'         => '1.1',
			'user-agent'          => 'RAN-Booster/1.0.0-beta.60',
			'reject_unsafe_urls'  => true,
			'blocking'            => true,
			'headers'             => array(),
			'cookies'             => array(),
			'body'                => null,
			'compress'            => false,
			'decompress'          => true,
			'sslverify'           => true,
			'sslcertificates'     => defined( 'ABSPATH' ) && defined( 'WPINC' ) ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : '',
			'stream'              => false,
			'filename'            => null,
			'limit_response_size' => AdvisoryVerifier::MAX_DOCUMENT_BYTES + 1,
		);
		foreach ( $captured_hops as $hop ) {
			self::assertSame( $expected_args, $hop['args'] );
			$serialized = (string) wp_json_encode( $hop['args'] );
			foreach ( array( 'private-site.example.test', 'ghp_leaked_pat', 'glpat-leaked', 'Proxy-Authorization', 'PRIVATE-TOKEN', 'X-Site-Url', 'Origin', 'WordPress/', '/tmp/evil' ) as $forbidden ) {
				self::assertStringNotContainsString( $forbidden, $serialized );
			}
		}

		self::assertSame( 'cached', $service->refresh_if_due() );
		self::assertCount( 2, $captured_hops );
		self::assertSame( array(), $GLOBALS['ran_booster_advisories_test_filters']['http_request_args'][ PHP_INT_MAX ] ?? array() );
	}

	public function test_untrusted_and_empty_port_redirects_are_blocked_silently(): void {
		$this->start_log_capture();
		$plugin_file = $this->plugin_fixture();
		foreach ( array( 'https://attacker.example/advisories.json', 'https://objects.githubusercontent.com:/advisories.json' ) as $bad_location ) {
			$hops    = array();
			$service = new AdvisoryService(
				$plugin_file,
				self::VERSION,
				transport: static function ( string $url ) use ( &$hops, $bad_location ): array {
					$hops[] = $url;
					return array(
						'response' => array( 'code' => 302 ),
						'headers'  => array( 'Location' => $bad_location ),
						'body'     => '',
					);
				},
				clock: static fn (): int => self::BASE_NOW
			);

			self::assertSame( 'redirect_blocked', $service->refresh_if_due( true ) );
			self::assertSame( array( AdvisoryService::FEED_URL ), $hops );
			self::assertSame( array(), $service->active_advisories( 'overview' ) );
		}

		$logs = implode( "\n", $this->captured_log_lines() );
		self::assertStringContainsString( '"outcome_code":"redirect_blocked"', $logs );
		self::assertStringNotContainsString( 'attacker.example', $logs );
	}

	// Isolated so dashboard-widget rendering does not cache global get_option() in RAN\Activity for later tests.
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_surface_placement_across_booster_wide_overview_and_dashboard_widget(): void {
		$GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ] = array(
			'schema_version' => 1,
			'min_sequence'   => self::BASE_NOW,
			'fetched_at'     => self::BASE_NOW,
			'next_fetch_at'  => self::BASE_NOW + 43200,
			'document'       => array(
				'sequence'   => self::BASE_NOW,
				'issued_at'  => '2026-12-19T00:00:00Z',
				'expires_at' => '2027-03-04T00:00:00Z',
				'advisories' => array(
					array(
						'id'           => 'RAN-CRIT',
						'severity'     => 'critical',
						'title'        => 'Critical Security Fix',
						'summary'      => 'Upgrade immediately.',
						'action_label' => 'View GHSA',
						'action_url'   => 'https://github.com/RocketsAreNostalgic/ran-booster/security/advisories/GHSA-1111-2222-3333',
						'targets'      => array(),
					),
					array(
						'id'           => 'RAN-WARN',
						'severity'     => 'warning',
						'title'        => 'Compatibility Warning',
						'summary'      => 'Check PHP settings.',
						'action_label' => null,
						'action_url'   => null,
						'targets'      => array(),
					),
					array(
						'id'           => 'RAN-NOTE',
						'severity'     => 'notice',
						'title'        => 'Maintenance Notice',
						'summary'      => 'Upcoming WP 7.2 support note.',
						'action_label' => null,
						'action_url'   => null,
						'targets'      => array(),
					),
				),
			),
		);

		$service   = new AdvisoryService( $this->plugin_fixture(), self::VERSION, clock: static fn (): int => self::BASE_NOW, php_version: '8.3.0', wp_version: '7.0' );
		$container = new CoreContainer();
		$container->bind( AdvisoryService::class, $service );
		$booster               = new Booster( $container );
		$booster->booster_path = dirname( __DIR__, 2 ) . '/';

		ob_start();
		$booster->render_advisory_notices( 'booster_page_ran-booster-settings' );
		$settings_notices = (string) ob_get_clean();
		self::assertStringContainsString( 'Critical Security Fix', $settings_notices );
		self::assertStringContainsString( 'role="alert"', $settings_notices );
		self::assertStringContainsString( 'Compatibility Warning', $settings_notices );
		self::assertStringContainsString( '(opens in a new tab)', $settings_notices );
		self::assertStringNotContainsString( 'Maintenance Notice', $settings_notices );

		ob_start();
		( new Booster( $container ) )->render_advisory_notices( 'toplevel_page_ran-booster' );
		self::assertSame( '', (string) ob_get_clean() );

		$security_advisories = $service->active_advisories( 'overview' );
		$onboarding          = AdvisoryTestHelper::overview_payload();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		$overview_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Critical Security Fix', $overview_html );
		self::assertStringContainsString( 'Compatibility Warning', $overview_html );
		self::assertStringContainsString( 'Maintenance Notice', $overview_html );

		ob_start();
		$booster->render_dashboard_widget();
		$widget_html = (string) ob_get_clean();
		self::assertStringContainsString( 'ran-booster-dash__alert is-error', $widget_html );
		self::assertStringContainsString( 'Critical Security Fix', $widget_html );
		self::assertStringContainsString( 'Compatibility Warning', $widget_html );
		self::assertStringContainsString( 'Maintenance Notice', $widget_html );
		self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $widget_html );
	}

	public function test_settings_view_renders_concise_describedby_verbatim_disclosure_and_transparency_copy(): void {
		$general_settings   = AdvisoryTestHelper::default_general_settings();
		$general_token      = 'tok';
		$general_tokens     = array( 'security_advisories' => 'adv-tok' );
		$general_feedback   = null;
		$general_errors     = array();
		$general_attempted  = array();
		$github_visibility  = array(
			'hidden'   => false,
			'eligible' => false,
			'reason'   => 'no_other_provider',
		);
		$core_update_status = array(
			'effective_mode' => 'enabled',
			'reason'         => 'verified_release',
		);
		$check_available    = false;
		$native_update_url  = null;
		$general_scope      = 'security_advisories';
		$development_site   = false;
		$site_address       = 'example.test';
		$paused_counts      = array();

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/settings-general.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Check for RAN Booster security advisories', $html );
		self::assertStringContainsString( 'aria-describedby="ran-booster-security-advisories-help"', $html );
		self::assertStringContainsString( 'id="ran-booster-security-advisories-help"', $html );
		self::assertStringContainsString( 'RAN_BOOSTER_ADVISORIES', $html );
		self::assertStringContainsString(
			'Checks GitHub every 12–24 hours for signed security and compatibility notices about Booster.',
			$html
		);
		self::assertStringContainsString(
			'href="https://github.com/RocketsAreNostalgic/ran-booster/blob/main/SECURITY.md#security-advisories"',
			$html
		);
		self::assertStringContainsString( 'What this check sends', $html );
		self::assertStringNotContainsString( 'id="ran-booster-security-advisories-disclosure"', $html );
		self::assertStringNotContainsString( 'id="ran-booster-security-advisories-transparency"', $html );
	}

	private static function clear_general_preference_globals(): void {
		unset(
			$GLOBALS['ran_booster_general_preference_raw'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_general_preference_reads'],
			$GLOBALS['ran_booster_general_preference_swap_after_first_read']
		);
	}

	private static function set_wpdb( mixed $wpdb ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace and restore the wpdb double so fresh preference reads succeed in-process.
		$GLOBALS['wpdb'] = $wpdb;
	}

	private function plugin_fixture(): string {
		return AdvisoryTestHelper::create_plugin_fixture( self::VERSION, true, false, $this->temp_dirs ) . '/ran-booster.php';
	}
}
