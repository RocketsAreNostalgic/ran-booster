<?php
/**
 * Behavioral tests for AdvisoryService admission gates, caching, quiet expiry, and anti-rollback races.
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
use RAN\Settings\GeneralPreferenceStore;
use RAN\Tests\Support\CapturesBoosterLog;

/** Proves #2139 admission coupling, WP_HTTP blocking, quiet expiry, backup recovery, and concurrent floor safety. */
final class AdvisoryServiceTest extends TestCase {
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
		$GLOBALS['ran_booster_advisories_test_filters'] = array();
		self::clear_general_preference_globals();
		self::set_wpdb( new \wpdb() );
	}

	#[After]
	protected function tear_down_advisory_state(): void {
		$this->stop_log_capture();
		AdvisoryTestHelper::cleanup_temp_dirs( $this->temp_dirs );
		unset( $GLOBALS['ran_booster_storage_test_options'], $GLOBALS['ran_booster_advisories_test_filters'], $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::clear_general_preference_globals();
		if ( $this->had_wpdb ) {
			self::set_wpdb( $this->previous_wpdb );
		} else {
			unset( $GLOBALS['wpdb'] );
		}
	}

	public function test_feed_url_targets_dedicated_advisories_repo_with_zero_query_parameters(): void {
		self::assertSame( 'https://github.com/RocketsAreNostalgic/ran-booster-advisories/releases/latest/download/advisories.json', AdvisoryService::FEED_URL );
		$parts = wp_parse_url( AdvisoryService::FEED_URL );
		self::assertIsArray( $parts );
		self::assertArrayNotHasKey( 'query', $parts );
		self::assertArrayNotHasKey( 'fragment', $parts );
	}

	public function test_admission_gates_couple_to_self_update_policy_and_settings_toggle(): void {
		$calls     = 0;
		$transport = static function () use ( &$calls ): array {
			++$calls;
			return self::ok_response();
		};

		foreach ( array( $this->plugin_fixture( with_composer: true ), $this->plugin_fixture( with_marker: false ) ) as $blocked_plugin ) {
			$service = new AdvisoryService( $blocked_plugin, self::VERSION, transport: $transport );
			self::assertFalse( $service->is_enabled() );
			self::assertSame( 'disabled', $service->refresh_if_due( true ) );
		}

		$release_service = new AdvisoryService( $this->plugin_fixture(), self::VERSION, transport: $transport );
		self::assertTrue( $release_service->is_enabled() );

		// A fresh settings read that fails must block the check, not admit it.
		self::set_wpdb( null );
		self::assertFalse( $release_service->is_enabled( true ) );
		self::assertSame( 'disabled', $release_service->refresh_if_due( true ) );
		self::set_wpdb( new \wpdb() );
		self::assertTrue( $release_service->is_enabled( true ) );

		self::set_general_preferences( array( 'security_advisories' => false ) );
		self::assertFalse( $release_service->is_enabled() );
		self::assertSame( 0, $calls );

		self::set_general_preferences(
			array(
				'security_advisories'   => true,
				'self_update_discovery' => false,
			)
		);
		self::assertFalse( $release_service->is_enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_constant_kill_switch_disables_advisories_even_when_self_update_admitted(): void {
		self::assertFalse( defined( 'RAN_BOOSTER_ADVISORIES' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's documented advisory kill-switch constant.
		define( 'RAN_BOOSTER_ADVISORIES', false );
		$calls   = 0;
		$service = new AdvisoryService(
			$this->plugin_fixture(),
			self::VERSION,
			transport: static function () use ( &$calls ): array {
				++$calls;
				return self::ok_response();
			}
		);

		self::assertFalse( $service->is_enabled() );
		self::assertSame( 'disabled', $service->refresh_if_due( true ) );
		self::assertSame( 0, $calls );
		self::assertFalse( ( new GeneralPreferenceStore() )->security_advisories() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_self_update_disabled_constant_silences_default_advisories_until_override_enables_them(): void {
		self::assertFalse( defined( 'RAN_BOOSTER_ADVISORIES' ) );
		self::assertFalse( defined( 'RAN_BOOSTER_SELF_UPDATE_MODE' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's documented self-update mode constant.
		define( 'RAN_BOOSTER_SELF_UPDATE_MODE', 'disabled' );
		self::assertFalse( ( new AdvisoryService( $this->plugin_fixture(), self::VERSION ) )->is_enabled() );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's documented advisory override constant.
		define( 'RAN_BOOSTER_ADVISORIES', true );
		$source_service = new AdvisoryService( $this->plugin_fixture( with_marker: false, with_composer: true ), self::VERSION );
		self::assertTrue( $source_service->is_enabled() );
		self::assertTrue( ( new GeneralPreferenceStore() )->security_advisories() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_wp_http_block_external_and_accessible_hosts_are_honored_on_every_hop(): void {
		self::assertFalse( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) );
		self::assertFalse( defined( 'WP_ACCESSIBLE_HOSTS' ) );
		self::assertFalse( defined( 'RAN_BOOSTER_ADVISORIES' ) );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress Core outbound HTTP constants.
		define( 'WP_HTTP_BLOCK_EXTERNAL', true );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress Core outbound HTTP allowlist constant.
		define( 'WP_ACCESSIBLE_HOSTS', 'github.com' );

		self::assertFalse( AdvisoryService::is_host_blocked_by_wp_http( 'github.com' ) );
		self::assertTrue( AdvisoryService::is_host_blocked_by_wp_http( 'objects.githubusercontent.com' ) );

		$hops    = array();
		$service = new AdvisoryService(
			$this->plugin_fixture(),
			self::VERSION,
			transport: static function ( string $url ) use ( &$hops ): array {
				$hops[] = $url;
				return array(
					'response' => array( 'code' => 302 ),
					'headers'  => array( 'Location' => 'https://objects.githubusercontent.com/github-production-release-asset-2e65be/advisories.json?sig=abc' ),
					'body'     => '',
				);
			},
			clock: static fn (): int => self::BASE_NOW
		);

		self::assertSame( 'blocked_by_site', $service->refresh_if_due( true ) );
		self::assertSame( array( AdvisoryService::FEED_URL ), $hops );
	}

	public function test_quiet_expiry_anti_rollback_and_primary_lockout_cannot_block_backup_key(): void {
		$this->start_log_capture();
		$primary = sodium_crypto_sign_keypair();
		$backup  = sodium_crypto_sign_keypair();
		$item    = array(
			array(
				'id'       => 'RAN-2026-0005',
				'severity' => 'warning',
				'title'    => 'Active warning',
				'summary'  => 'Details.',
			),
		);

		$now          = self::BASE_NOW;
		$current_body = AdvisoryTestHelper::sign_document( $primary, $item, self::BASE_NOW, 'advisory-primary-2026', 60 );
		$service      = new AdvisoryService(
			$this->plugin_fixture(),
			self::VERSION,
			verifier: new AdvisoryVerifier(
				AdvisoryTestHelper::public_key_map(
					array(
						'advisory-primary-2026' => $primary,
						'advisory-backup-2026'  => $backup,
					)
				)
			),
			transport: static function () use ( &$current_body ): array {
				return self::ok_response( $current_body );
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

		// Replaying an older epoch sequence fails and keeps floor at BASE_NOW.
		$current_body = AdvisoryTestHelper::sign_document( $primary, $item, self::BASE_NOW - 100, 'advisory-primary-2026', 60 );
		$now         += AdvisoryService::MIN_CACHE_TTL_SECONDS + 1;
		self::assertSame( 'sequence_rollback', $service->refresh_if_due() );
		self::assertSame( self::BASE_NOW, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );

		// Compromised primary attempting PHP_INT_MAX sequence is rejected without poisoning min_sequence; backup key succeeds.
		$current_body = AdvisoryTestHelper::sign_document( $primary, $item, self::BASE_NOW + 60, 'advisory-primary-2026', 60, PHP_INT_MAX );
		self::assertSame( 'invalid_sequence', $service->refresh_if_due( true ) );
		self::assertSame( self::BASE_NOW, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );

		$current_body = AdvisoryTestHelper::sign_document( $backup, $item, self::BASE_NOW + 120, 'advisory-backup-2026', 60 );
		self::assertSame( 'updated', $service->refresh_if_due( true ) );
		self::assertSame( self::BASE_NOW + 120, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );

		// Past expires_at (60d): active_advisories degrades silently to empty and refresh logs closed code.
		$now = self::BASE_NOW + 120 + ( 60 * 86400 ) + 1;
		foreach ( array( 'overview', 'booster_wide', 'dashboard_widget' ) as $surface ) {
			self::assertSame( array(), $service->active_advisories( $surface ) );
		}
		self::assertSame( 'expired', $service->refresh_if_due( true ) );
		self::assertSame( self::BASE_NOW + 120, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );
		self::assertStringContainsString( '"outcome_code":"expired"', implode( "\n", $this->captured_log_lines() ) );
	}

	public function test_concurrent_refresh_cannot_lower_min_sequence_floor(): void {
		$pair      = sodium_crypto_sign_keypair();
		$older_doc = AdvisoryTestHelper::sign_document( $pair, array(), self::BASE_NOW, 'advisory-primary-2026', 60 );
		$newer_seq = self::BASE_NOW + 500;

		$service = new AdvisoryService(
			$this->plugin_fixture(),
			self::VERSION,
			verifier: new AdvisoryVerifier( AdvisoryTestHelper::public_key_map( array( 'advisory-primary-2026' => $pair ) ) ),
			transport: static function () use ( $older_doc, $newer_seq ): array {
				// Simulate a concurrent process committing a newer document while this request was in flight.
				$GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ] = array(
					'schema_version' => 1,
					'min_sequence'   => $newer_seq,
					'fetched_at'     => $newer_seq,
					'next_fetch_at'  => $newer_seq + 43200,
					'document'       => array(
						'sequence'   => $newer_seq,
						'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $newer_seq ),
						'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $newer_seq + ( 60 * 86400 ) ),
						'advisories' => array(),
					),
				);
				return self::ok_response( $older_doc );
			},
			clock: static fn (): int => self::BASE_NOW + 500,
			ttl_jitter: static fn (): int => 0
		);

		self::assertSame( 'sequence_rollback', $service->refresh_if_due( true ) );
		self::assertSame( $newer_seq, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );
		self::assertSame( $newer_seq, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['document']['sequence'] );
	}

	private static function clear_general_preference_globals(): void {
		unset( $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'], $GLOBALS['ran_booster_general_preference_reads'], $GLOBALS['ran_booster_general_preference_swap_after_first_read'] );
	}

	/** @param array<string, bool> $preferences */
	private static function set_general_preferences( array $preferences ): void {
		$GLOBALS['ran_booster_storage_test_options'][ GeneralPreferenceStore::OPTION_NAME ] = $preferences;
		$GLOBALS['ran_booster_general_preference_raw']                                      = $preferences;
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
	}

	private static function set_wpdb( mixed $wpdb ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace and restore the wpdb double so fresh preference reads succeed in-process.
		$GLOBALS['wpdb'] = $wpdb;
	}

	private function plugin_fixture( bool $with_marker = true, bool $with_composer = false ): string {
		return AdvisoryTestHelper::create_plugin_fixture( self::VERSION, $with_marker, $with_composer, $this->temp_dirs ) . '/ran-booster.php';
	}

	/** @return array{response: array{code: int}, headers: array<string, string>, body: string} */
	private static function ok_response( string $body = '' ): array {
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => $body,
		);
	}
}
