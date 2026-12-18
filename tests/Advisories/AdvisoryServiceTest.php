<?php
/**
 * Behavioral tests for AdvisoryService admission, redirect header non-leakage, quiet expiry, and admin surfaces.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Advisories;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Advisories\AdvisoryService;
use RAN\Advisories\AdvisoryVerifier;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\Tooling\AdvisorySigner;
use RAN\WordPress\CoreSelfUpdatePolicy;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once __DIR__ . '/AdvisoryWordPressFunctions.php';
require_once dirname( __DIR__, 2 ) . '/scripts/sign-advisories.php';

/** Proves all five #2139 policy guardrails end-to-end across transport, caching, and admin views. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class AdvisoryServiceTest extends TestCase {
	use CapturesBoosterLog;

	private const int BASE_NOW = 1797638400; // 2026-12-19T00:00:00Z.

	/** @var list<string> */
	private array $temp_dirs = array();

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$GLOBALS['ran_booster_storage_test_options']    = array();
		$GLOBALS['ran_booster_test_capabilities']       = array( 'manage_options' => true );
		$GLOBALS['ran_booster_test_home_url']           = 'https://private-site.example.test';
		$GLOBALS['ran_booster_test_site_url']           = 'https://private-site.example.test/wp';
		$GLOBALS['ran_booster_admin_test_translations'] = array();
		$GLOBALS['ran_booster_advisories_test_filters'] = array();
		$_GET = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->stop_log_capture();
		foreach ( $this->temp_dirs as $dir ) {
			$this->remove_directory( $dir );
		}
		$this->temp_dirs = array();
		unset(
			$GLOBALS['ran_booster_storage_test_options'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_test_home_url'],
			$GLOBALS['ran_booster_test_site_url'],
			$GLOBALS['ran_booster_admin_test_translations'],
			$GLOBALS['ran_booster_advisories_test_filters']
		);
		$_GET = array();
	}

	public function test_feed_url_is_static_github_release_asset_with_zero_query_parameters(): void {
		self::assertSame(
			'https://github.com/RocketsAreNostalgic/ran-booster/releases/download/advisories/advisories.json',
			AdvisoryService::FEED_URL
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test assertion on static feed URL contract.
		$parts = parse_url( AdvisoryService::FEED_URL );
		self::assertIsArray( $parts );
		self::assertArrayNotHasKey( 'query', $parts );
		self::assertArrayNotHasKey( 'fragment', $parts );
	}

	public function test_admission_gates_couple_to_self_update_policy_settings_toggle_and_constant_overrides(): void {
		$release_dir = $this->create_plugin_fixture( '1.0.0-beta.60', true, false );
		$source_dir  = $this->create_plugin_fixture( '1.0.0-beta.60', true, true );
		$missing_dir = $this->create_plugin_fixture( '1.0.0-beta.60', false, false );
		$calls       = 0;
		$transport   = static function () use ( &$calls ): array {
			++$calls;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};

		// Source tree with composer.json refuses fetching.
		$source_service = new AdvisoryService( $source_dir . '/ran-booster.php', '1.0.0-beta.60', transport: $transport );
		self::assertFalse( $source_service->is_enabled() );
		self::assertSame( 'disabled', $source_service->refresh_if_due( true ) );

		// Missing release marker refuses fetching.
		$missing_service = new AdvisoryService( $missing_dir . '/ran-booster.php', '1.0.0-beta.60', transport: $transport );
		self::assertFalse( $missing_service->is_enabled() );
		self::assertSame( 'disabled', $missing_service->refresh_if_due( true ) );

		// Valid release marker without source indicators is admitted by default.
		$release_service = new AdvisoryService( $release_dir . '/ran-booster.php', '1.0.0-beta.60', transport: $transport );
		self::assertTrue( $release_service->is_enabled() );

		// Independent Settings toggle turns advisories off even when release marker is valid.
		$GLOBALS['ran_booster_storage_test_options'][ GeneralPreferenceStore::OPTION_NAME ] = array( 'security_advisories' => false );
		self::assertFalse( $release_service->is_enabled() );
		self::assertSame( 0, $calls );

		// Turning self-update discovery off in Settings also gates advisories off.
		$GLOBALS['ran_booster_storage_test_options'][ GeneralPreferenceStore::OPTION_NAME ] = array(
			'security_advisories'   => true,
			'self_update_discovery' => false,
		);
		self::assertFalse( $release_service->is_enabled() );
	}

	public function test_constant_kill_switch_disables_advisories_even_when_self_update_admitted(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's documented advisory kill-switch constant.
		define( 'RAN_BOOSTER_ADVISORIES', false );
		$release_dir = $this->create_plugin_fixture( '1.0.0-beta.60', true, false );
		$calls       = 0;
		$service     = new AdvisoryService(
			$release_dir . '/ran-booster.php',
			'1.0.0-beta.60',
			transport: static function () use ( &$calls ): array {
				++$calls;
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
				);
			}
		);

		self::assertFalse( $service->is_enabled() );
		self::assertSame( 'disabled', $service->refresh_if_due( true ) );
		self::assertSame( 0, $calls );
		self::assertFalse( ( new GeneralPreferenceStore() )->security_advisories() );
	}

	public function test_constant_true_override_enables_advisories_on_source_checkout(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's documented advisory override constant.
		define( 'RAN_BOOSTER_ADVISORIES', true );
		$source_dir = $this->create_plugin_fixture( '1.0.0-beta.60', false, true );
		$service    = new AdvisoryService( $source_dir . '/ran-booster.php', '1.0.0-beta.60' );

		self::assertTrue( $service->is_enabled() );
		self::assertTrue( ( new GeneralPreferenceStore() )->security_advisories() );
	}

	public function test_self_update_disabled_constant_silences_default_advisories(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's documented self-update mode constant.
		define( 'RAN_BOOSTER_SELF_UPDATE_MODE', 'disabled' );
		$release_dir = $this->create_plugin_fixture( '1.0.0-beta.60', true, false );
		$service     = new AdvisoryService( $release_dir . '/ran-booster.php', '1.0.0-beta.60' );

		self::assertFalse( $service->is_enabled() );
	}

	public function test_wp_http_block_external_and_accessible_hosts_are_honored_on_every_hop(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress Core outbound HTTP gate constant.
		define( 'WP_HTTP_BLOCK_EXTERNAL', true );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress Core outbound HTTP allowlist constant.
		define( 'WP_ACCESSIBLE_HOSTS', 'github.com' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolate outbound HTTP gate from release marker.
		define( 'RAN_BOOSTER_ADVISORIES', true );

		self::assertFalse( AdvisoryService::is_host_blocked_by_wp_http( 'github.com' ) );
		self::assertTrue( AdvisoryService::is_host_blocked_by_wp_http( 'objects.githubusercontent.com' ) );

		$hops    = array();
		$service = new AdvisoryService(
			'/tmp/ran-booster.php',
			'1.0.0-beta.60',
			transport: static function ( string $url ) use ( &$hops ): array {
				$hops[] = $url;
				return array(
					'response' => array( 'code' => 302 ),
					'headers'  => array(
						'Location' => 'https://objects.githubusercontent.com/github-production-release-asset-2e65be/advisories.json?sig=abc',
					),
					'body'     => '',
				);
			},
			clock: static fn (): int => self::BASE_NOW
		);

		self::assertSame( 'blocked_by_site', $service->refresh_if_due( true ) );
		self::assertSame( array( AdvisoryService::FEED_URL ), $hops, 'Second hop to objects.githubusercontent.com must be blocked before calling transport.' );
	}

	public function test_zero_credentials_and_header_non_leakage_across_github_to_objects_redirect(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Force admission for isolated transport verification.
		define( 'RAN_BOOSTER_ADVISORIES', true );

		$pair        = sodium_crypto_sign_keypair();
		$keys        = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test public key.
			'advisory-primary-2026' => base64_encode( sodium_crypto_sign_publickey( $pair ) ),
		);
		$signed_json = $this->signed_document(
			$pair,
			$keys,
			1,
			array(
				array(
					'id'           => 'RAN-2026-0001',
					'severity'     => 'critical',
					'title'        => 'Critical patch available',
					'summary'      => 'Update to beta.61.',
					'action_label' => 'Read GHSA',
					'action_url'   => 'https://github.com/RocketsAreNostalgic/ran-booster/security/advisories/GHSA-1111-2222-3333',
				),
			)
		);

		$captured_hops = array();
		$redirect_url  = 'https://objects.githubusercontent.com/github-production-release-asset-2e65be/advisories.json?X-Amz-Signature=deadbeef';
		$service       = new AdvisoryService(
			'/tmp/ran-booster.php',
			'1.0.0-beta.60',
			verifier: new AdvisoryVerifier( $keys ),
			transport: static function ( string $url, array $args ) use ( &$captured_hops, $redirect_url, $signed_json ): array {
				// First assert AdvisoryService's own raw args carry zero credentials/site identity.
				$raw_headers = array_change_key_case( is_array( $args['headers'] ?? null ) ? $args['headers'] : array(), CASE_LOWER );
				self::assertArrayNotHasKey( 'authorization', $raw_headers );
				self::assertArrayNotHasKey( 'referer', $raw_headers );
				self::assertArrayNotHasKey( 'cookie', $raw_headers );
				self::assertSame( array(), $args['cookies'] );

				// Then simulate a hostile third-party http_request_args filter attempting to inject identity/credentials,
				// and run our PHP_INT_MAX registered sanitizer hook just as WP_Http does.
				$args['user-agent']               = 'WordPress/7.0; https://private-site.example.test';
				$args['headers']['Authorization'] = 'Bearer ghp_leaked_pat_value_1234567890';
				$args['headers']['Referer']       = 'https://private-site.example.test/wp-admin/';
				$args['headers']['Cookie']        = 'wordpress_logged_in=secret';
				$args['cookies']                  = array( 'wordpress_logged_in' => 'secret' );
				foreach ( $GLOBALS['ran_booster_advisories_test_filters']['http_request_args'] ?? array() as $priority_callbacks ) {
					foreach ( $priority_callbacks as $callback ) {
						$args = $callback( $args, $url );
					}
				}
				$captured_hops[] = array(
					'url'  => $url,
					'args' => $args,
				);

				if ( AdvisoryService::FEED_URL === $url ) {
					return array(
						'response' => array( 'code' => 302 ),
						'headers'  => array( 'Location' => $redirect_url ),
						'body'     => '',
					);
				}

				return array(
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

		foreach ( $captured_hops as $hop_index => $hop ) {
			$args    = $hop['args'];
			$headers = is_array( $args['headers'] ?? null ) ? $args['headers'] : array();
			$lower   = array_change_key_case( $headers, CASE_LOWER );

			self::assertSame( 0, $args['redirection'], 'Hop ' . $hop_index . ' must disable automatic redirects.' );
			self::assertSame( array(), $args['cookies'], 'Hop ' . $hop_index . ' must send zero cookies.' );
			self::assertSame( 'RAN-Booster/1.0.0-beta.60', $args['user-agent'], 'Hop ' . $hop_index . ' user-agent must be fixed.' );
			self::assertSame( 'RAN-Booster/1.0.0-beta.60', $lower['user-agent'] ?? null );
			self::assertArrayNotHasKey( 'authorization', $lower, 'Hop ' . $hop_index . ' must never send Authorization.' );
			self::assertArrayNotHasKey( 'referer', $lower, 'Hop ' . $hop_index . ' must never send Referer.' );
			self::assertArrayNotHasKey( 'cookie', $lower, 'Hop ' . $hop_index . ' must never send Cookie.' );

			$serialized = wp_json_encode( $args );
			self::assertIsString( $serialized );
			self::assertStringNotContainsString( 'private-site.example.test', $serialized );
			self::assertStringNotContainsString( 'ghp_leaked_pat', $serialized );
			self::assertStringNotContainsString( 'WordPress/', $serialized );
		}

		// Subsequent refresh within the 12-24h window uses cache without making another HTTP request.
		self::assertSame( 'cached', $service->refresh_if_due() );
		self::assertCount( 2, $captured_hops );
		self::assertSame( array(), $GLOBALS['ran_booster_advisories_test_filters']['http_request_args'][ PHP_INT_MAX ] ?? array(), 'Sanitizer filter must be removed in finally.' );
	}

	public function test_untrusted_redirect_host_is_blocked_silently(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Force admission for redirect safety test.
		define( 'RAN_BOOSTER_ADVISORIES', true );

		$this->start_log_capture();
		$hops    = array();
		$service = new AdvisoryService(
			'/tmp/ran-booster.php',
			'1.0.0-beta.60',
			transport: static function ( string $url ) use ( &$hops ): array {
				$hops[] = $url;
				return array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'Location' => 'https://attacker.example/advisories.json' ),
					'body'     => '',
				);
			},
			clock: static fn (): int => self::BASE_NOW
		);

		self::assertSame( 'redirect_blocked', $service->refresh_if_due( true ) );
		self::assertSame( array( AdvisoryService::FEED_URL ), $hops );
		self::assertSame( array(), $service->active_advisories( 'overview' ) );
		$logs = implode( "\n", $this->captured_log_lines() );
		self::assertStringContainsString( '"outcome_code":"redirect_blocked"', $logs );
		self::assertStringNotContainsString( 'attacker.example', $logs );
	}

	public function test_quiet_expiry_degradation_and_monotonic_sequence_floor_survive_failures(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Force admission for expiry/rollback test.
		define( 'RAN_BOOSTER_ADVISORIES', true );

		$this->start_log_capture();
		$pair     = sodium_crypto_sign_keypair();
		$keys     = array(
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test public key.
			'advisory-primary-2026' => base64_encode( sodium_crypto_sign_publickey( $pair ) ),
		);
		$doc_seq5 = $this->signed_document(
			$pair,
			$keys,
			5,
			array(
				array(
					'id'       => 'RAN-2026-0005',
					'severity' => 'warning',
					'title'    => 'Active warning',
					'summary'  => 'Details.',
				),
			),
			60
		);
		$doc_seq4 = $this->signed_document(
			$pair,
			$keys,
			4,
			array(
				array(
					'id'       => 'RAN-2026-0004',
					'severity' => 'critical',
					'title'    => 'Replayed older advisory',
					'summary'  => 'Must be rejected.',
				),
			),
			60
		);

		$now          = self::BASE_NOW;
		$current_body = $doc_seq5;
		$service      = new AdvisoryService(
			'/tmp/ran-booster.php',
			'1.0.0-beta.60',
			verifier: new AdvisoryVerifier( $keys ),
			transport: static function () use ( &$current_body ): array {
				return array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => $current_body,
				);
			},
			clock: static function () use ( &$now ): int {
				return $now;
			},
			php_version: '8.3.0',
			wp_version: '7.0',
			ttl_jitter: static fn (): int => 0
		);

		self::assertSame( 'updated', $service->refresh_if_due( true ) );
		self::assertCount( 1, $service->active_advisories( 'overview' ) );

		// Replaying older sequence 4 fails with sequence_rollback and preserves min_sequence = 5.
		$current_body = $doc_seq4;
		$now         += AdvisoryService::MIN_CACHE_TTL_SECONDS + 1;
		self::assertSame( 'sequence_rollback', $service->refresh_if_due() );
		self::assertSame( 5, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );

		// Once clock advances past expires_at (60d), active_advisories() silently degrades to empty.
		$now = self::BASE_NOW + ( 60 * 86400 ) + 1;
		self::assertSame( array(), $service->active_advisories( 'overview' ) );
		self::assertSame( array(), $service->active_advisories( 'booster_wide' ) );
		self::assertSame( array(), $service->active_advisories( 'dashboard_widget' ) );

		// Refreshing an expired feed logs closed code quietly and keeps min_sequence = 5.
		$current_body = $doc_seq5;
		self::assertSame( 'expired', $service->refresh_if_due( true ) );
		self::assertSame( 5, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );
		self::assertStringContainsString( '"outcome_code":"expired"', implode( "\n", $this->captured_log_lines() ) );
	}

	public function test_surface_placement_across_booster_wide_overview_and_dashboard_widget(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Force admission for surface rendering test.
		define( 'RAN_BOOSTER_ADVISORIES', true );

		$GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ] = array(
			'schema_version' => 1,
			'min_sequence'   => 1,
			'fetched_at'     => self::BASE_NOW,
			'next_fetch_at'  => self::BASE_NOW + 43200,
			'document'       => array(
				'sequence'   => 1,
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

		$service   = new AdvisoryService(
			'/tmp/ran-booster.php',
			'1.0.0-beta.60',
			clock: static fn (): int => self::BASE_NOW,
			php_version: '8.3.0',
			wp_version: '7.0'
		);
		$container = new CoreContainer();
		$container->bind( AdvisoryService::class, $service );
		$booster               = new Booster( $container );
		$booster->booster_path = dirname( __DIR__, 2 ) . '/';

		// 1. Booster-wide non-Overview screen: critical + warning ONLY (no notice).
		ob_start();
		$booster->render_advisory_notices( 'booster_page_ran-booster-settings' );
		$settings_notices = (string) ob_get_clean();
		self::assertStringContainsString( 'Critical Security Fix', $settings_notices );
		self::assertStringContainsString( 'role="alert"', $settings_notices );
		self::assertStringContainsString( 'Compatibility Warning', $settings_notices );
		self::assertStringContainsString( '(opens in a new tab)', $settings_notices );
		self::assertStringNotContainsString( 'Maintenance Notice', $settings_notices );

		// Overview screen suppresses duplicate Booster-wide banner (rendered by views/onboarding.php instead).
		$booster_overview = new Booster( $container );
		ob_start();
		$booster_overview->render_advisory_notices( 'toplevel_page_ran-booster' );
		self::assertSame( '', (string) ob_get_clean() );

		// 2. Overview view renders critical + warning + notice.
		$security_advisories = $service->active_advisories( 'overview' );
		$onboarding          = array(
			'view'               => 'dashboard',
			'overview_url'       => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview',
			'plugins_url'        => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins',
			'themes_url'         => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes',
			'install_plugin_url' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins-create',
			'install_theme_url'  => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes-create',
			'activity_url'       => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting&panel=activity',
			'portability_url'    => 'https://example.test/wp-admin/admin.php?page=ran-booster-transporter',
			'provider_links'     => array(),
			'provider_summaries' => array(),
			'inventory'          => array(
				'plugins'    => 0,
				'themes'     => 0,
				'complete'   => true,
				'indicators' => array(),
			),
			'activity'           => array(
				'available' => true,
				'records'   => array(),
			),
			'storage_summary'    => array(
				'status'  => 'storage_healthy',
				'message' => 'Healthy',
				'url'     => 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
			),
			'credential_expiry'  => array(
				'status' => 'captured',
				'total'  => 0,
				'items'  => array(),
			),
			'attention'          => array(
				'updates_available' => true,
				'items'             => array(),
				'total'             => 0,
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		$overview_html = (string) ob_get_clean();
		self::assertStringContainsString( 'Critical Security Fix', $overview_html );
		self::assertStringContainsString( 'Compatibility Warning', $overview_html );
		self::assertStringContainsString( 'Maintenance Notice', $overview_html );

		// 3. WordPress Dashboard status widget renders critical + warning + notice with zero network calls.
		ob_start();
		$booster->render_dashboard_widget();
		$widget_html = (string) ob_get_clean();
		self::assertStringContainsString( 'ran-booster-dash__alert is-error', $widget_html );
		self::assertStringContainsString( 'Critical Security Fix', $widget_html );
		self::assertStringContainsString( 'Compatibility Warning', $widget_html );
		self::assertStringContainsString( 'Maintenance Notice', $widget_html );
		self::assertStringContainsString( 'target="_blank" rel="noopener noreferrer"', $widget_html );
		self::assertStringContainsString( '(opens in a new tab)', $widget_html );
	}

	public function test_settings_view_includes_verbatim_disclosure_and_transparency_commitment(): void {
		$general_settings   = array(
			'hide_github'                  => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'self_update_discovery'        => array(
				'value'  => true,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'security_advisories'          => array(
				'value'  => true,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'branch_sources'               => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'mutable_release_auto_updates' => array(
				'value'  => false,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'deployment_failure_emails'    => array(
				'value'  => true,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'history_rows'                 => array(
				'value'  => 2000,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'history_days'                 => array(
				'value'  => 30,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
			'max_download_bytes'           => array(
				'value'  => 52428800,
				'source' => 'default',
				'locked' => false,
				'error'  => null,
			),
		);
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
		self::assertStringContainsString( 'RAN_BOOSTER_ADVISORIES', $html );
		self::assertStringContainsString(
			'When Core update checks are active, Booster fetches a static, Ed25519-signed advisories.json file from RocketsAreNostalgic/ran-booster on GitHub every 12–24 hours (sending only User-Agent: RAN-Booster/&lt;version&gt;, with no site URL, installation ID, credentials, or usage statistics; GitHub processes the HTTPS request under GitHub&#039;s privacy policy and provides no IP or access logs to Rockets Are Nostalgic). Advisory checks carry security and compatibility notices only, are a best-effort informational convenience provided AS-IS under GPL-2.0 rather than a real-time monitoring service or SLA, and do not replace testing updates or subscribing to GitHub Security Advisories. Disable anytime in Booster → Settings or with define( &#039;RAN_BOOSTER_ADVISORIES&#039;, false ); in wp-config.php.',
			$html
		);
		self::assertStringContainsString(
			'Booster sends no usage statistics today. If optional usage statistics are offered in a future release, they will always be off by default and require explicit opt-in.',
			$html
		);
	}

	/**
	 * @param non-empty-string           $pair
	 * @param array<string, string>      $keys
	 * @param list<array<string, mixed>> $advisories
	 */
	private function signed_document( string $pair, array $keys, int $sequence, array $advisories, int $validity_days = 75 ): string {
		$source = wp_json_encode(
			array(
				'schema'         => AdvisorySigner::SOURCE_SCHEMA,
				'schema_version' => AdvisorySigner::SOURCE_SCHEMA_VERSION,
				'advisories'     => $advisories,
			)
		);
		self::assertIsString( $source );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test secret key.
		return AdvisorySigner::sign_source_json( $source, base64_encode( sodium_crypto_sign_secretkey( $pair ) ), $sequence, 'advisory-primary-2026', $validity_days, self::BASE_NOW, $keys );
	}

	private function create_plugin_fixture( string $version, bool $with_marker, bool $with_composer ): string {
		$dir = sys_get_temp_dir() . '/ran-booster-advisory-fixture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated unit test fixture.
		self::assertTrue( mkdir( $dir, 0700, true ) );
		$this->temp_dirs[] = $dir;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated unit test fixture.
		file_put_contents( $dir . '/ran-booster.php', "<?php\n" );
		if ( $with_marker ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated release marker fixture.
			file_put_contents(
				$dir . '/ran-booster-release.json',
				(string) wp_json_encode(
					array(
						'schema'         => 'ran-booster-core-release',
						'schema_version' => 1,
						'version'        => $version,
						'commit'         => str_repeat( 'a', 40 ),
					)
				)
			);
		}
		if ( $with_composer ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated working-tree indicator fixture.
			file_put_contents( $dir . '/composer.json', '{}' );
		}

		return $dir;
	}

	private function remove_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item instanceof \SplFileInfo ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.WP.AlternativeFunctions.unlink_unlink -- Cleanup isolated test fixture.
				$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Cleanup isolated test fixture root.
		rmdir( $dir );
	}
}
