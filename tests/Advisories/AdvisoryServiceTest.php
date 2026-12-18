<?php
/**
 * Behavioral tests for AdvisoryService admission gates, caching, quiet expiry, and anti-rollback races.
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
use RAN\Settings\GeneralPreferenceStore;
use RAN\Tests\Support\CapturesBoosterLog;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once __DIR__ . '/AdvisoryWordPressFunctions.php';

/** Proves #2139 admission coupling, WP_HTTP blocking, quiet expiry, backup recovery, and concurrent floor safety. */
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
		$GLOBALS['ran_booster_advisories_test_filters'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$this->stop_log_capture();
		AdvisoryTestHelper::cleanup_temp_dirs( $this->temp_dirs );
		unset( $GLOBALS['ran_booster_storage_test_options'], $GLOBALS['ran_booster_advisories_test_filters'] );
	}

	public function test_feed_url_targets_dedicated_advisories_repo_with_zero_query_parameters(): void {
		self::assertSame(
			'https://github.com/RocketsAreNostalgic/ran-booster-advisories/releases/latest/download/advisories.json',
			AdvisoryService::FEED_URL
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Static feed URL contract check.
		$parts = parse_url( AdvisoryService::FEED_URL );
		self::assertIsArray( $parts );
		self::assertArrayNotHasKey( 'query', $parts );
		self::assertArrayNotHasKey( 'fragment', $parts );
	}

	public function test_admission_gates_couple_to_self_update_policy_and_settings_toggle(): void {
		$release_dir = AdvisoryTestHelper::create_plugin_fixture( '1.0.0-beta.60', true, false, $this->temp_dirs );
		$source_dir  = AdvisoryTestHelper::create_plugin_fixture( '1.0.0-beta.60', true, true, $this->temp_dirs );
		$missing_dir = AdvisoryTestHelper::create_plugin_fixture( '1.0.0-beta.60', false, false, $this->temp_dirs );
		$calls       = 0;
		$transport   = static function () use ( &$calls ): array {
			++$calls;
			return array(
				'response' => array( 'code' => 200 ),
				'body'     => '',
			);
		};

		foreach ( array( $source_dir, $missing_dir ) as $blocked_dir ) {
			$service = new AdvisoryService( $blocked_dir . '/ran-booster.php', '1.0.0-beta.60', transport: $transport );
			self::assertFalse( $service->is_enabled() );
			self::assertSame( 'disabled', $service->refresh_if_due( true ) );
		}

		$release_service = new AdvisoryService( $release_dir . '/ran-booster.php', '1.0.0-beta.60', transport: $transport );
		self::assertTrue( $release_service->is_enabled() );

		$GLOBALS['ran_booster_storage_test_options'][ GeneralPreferenceStore::OPTION_NAME ] = array( 'security_advisories' => false );
		self::assertFalse( $release_service->is_enabled() );
		self::assertSame( 0, $calls );

		$GLOBALS['ran_booster_storage_test_options'][ GeneralPreferenceStore::OPTION_NAME ] = array(
			'security_advisories'   => true,
			'self_update_discovery' => false,
		);
		self::assertFalse( $release_service->is_enabled() );
	}

	public function test_constant_kill_switch_disables_advisories_even_when_self_update_admitted(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's documented advisory kill-switch constant.
		define( 'RAN_BOOSTER_ADVISORIES', false );
		$release_dir = AdvisoryTestHelper::create_plugin_fixture( '1.0.0-beta.60', true, false, $this->temp_dirs );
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
		$source_dir = AdvisoryTestHelper::create_plugin_fixture( '1.0.0-beta.60', false, true, $this->temp_dirs );
		$service    = new AdvisoryService( $source_dir . '/ran-booster.php', '1.0.0-beta.60' );

		self::assertTrue( $service->is_enabled() );
		self::assertTrue( ( new GeneralPreferenceStore() )->security_advisories() );
	}

	public function test_self_update_disabled_constant_silences_default_advisories(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Core's documented self-update mode constant.
		define( 'RAN_BOOSTER_SELF_UPDATE_MODE', 'disabled' );
		$release_dir = AdvisoryTestHelper::create_plugin_fixture( '1.0.0-beta.60', true, false, $this->temp_dirs );
		$service     = new AdvisoryService( $release_dir . '/ran-booster.php', '1.0.0-beta.60' );

		self::assertFalse( $service->is_enabled() );
	}

	public function test_wp_http_block_external_and_accessible_hosts_are_honored_on_every_hop(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress Core outbound HTTP constants.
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
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Force admission for expiry/rollback test.
		define( 'RAN_BOOSTER_ADVISORIES', true );

		$this->start_log_capture();
		$primary = sodium_crypto_sign_keypair();
		$backup  = sodium_crypto_sign_keypair();
		$keys    = AdvisoryTestHelper::public_key_map(
			array(
				'advisory-primary-2026' => $primary,
				'advisory-backup-2026'  => $backup,
			)
		);
		$item    = array(
			array(
				'id'       => 'RAN-2026-0005',
				'severity' => 'warning',
				'title'    => 'Active warning',
				'summary'  => 'Details.',
			),
		);

		$doc_initial   = AdvisoryTestHelper::sign_document( $primary, $item, self::BASE_NOW, 'advisory-primary-2026', 60 );
		$doc_older     = AdvisoryTestHelper::sign_document( $primary, $item, self::BASE_NOW - 100, 'advisory-primary-2026', 60 );
		$doc_poisoned  = AdvisoryTestHelper::sign_document( $primary, $item, self::BASE_NOW + 60, 'advisory-primary-2026', 60, PHP_INT_MAX );
		$doc_backup_ok = AdvisoryTestHelper::sign_document( $backup, $item, self::BASE_NOW + 120, 'advisory-backup-2026', 60 );

		$now          = self::BASE_NOW;
		$current_body = $doc_initial;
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

		// Replaying an older epoch sequence fails and keeps floor at BASE_NOW.
		$current_body = $doc_older;
		$now         += AdvisoryService::MIN_CACHE_TTL_SECONDS + 1;
		self::assertSame( 'sequence_rollback', $service->refresh_if_due() );
		self::assertSame( self::BASE_NOW, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );

		// Compromised primary attempting PHP_INT_MAX sequence is rejected without poisoning min_sequence; backup key succeeds.
		$current_body = $doc_poisoned;
		self::assertSame( 'invalid_sequence', $service->refresh_if_due( true ) );
		self::assertSame( self::BASE_NOW, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );

		$current_body = $doc_backup_ok;
		self::assertSame( 'updated', $service->refresh_if_due( true ) );
		self::assertSame( self::BASE_NOW + 120, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );

		// Past expires_at (60d): active_advisories degrades silently to empty and refresh logs closed code.
		$now = self::BASE_NOW + 120 + ( 60 * 86400 ) + 1;
		self::assertSame( array(), $service->active_advisories( 'overview' ) );
		self::assertSame( array(), $service->active_advisories( 'booster_wide' ) );
		self::assertSame( array(), $service->active_advisories( 'dashboard_widget' ) );
		self::assertSame( 'expired', $service->refresh_if_due( true ) );
		self::assertSame( self::BASE_NOW + 120, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );
		self::assertStringContainsString( '"outcome_code":"expired"', implode( "\n", $this->captured_log_lines() ) );
	}

	public function test_concurrent_refresh_cannot_lower_min_sequence_floor(): void {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Force admission for concurrent race test.
		define( 'RAN_BOOSTER_ADVISORIES', true );

		$pair      = sodium_crypto_sign_keypair();
		$keys      = AdvisoryTestHelper::public_key_map( array( 'advisory-primary-2026' => $pair ) );
		$older_doc = AdvisoryTestHelper::sign_document( $pair, array(), self::BASE_NOW, 'advisory-primary-2026', 60 );
		$newer_seq = self::BASE_NOW + 500;

		$service = new AdvisoryService(
			'/tmp/ran-booster.php',
			'1.0.0-beta.60',
			verifier: new AdvisoryVerifier( $keys ),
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
				return array(
					'response' => array( 'code' => 200 ),
					'headers'  => array(),
					'body'     => $older_doc,
				);
			},
			clock: static fn (): int => self::BASE_NOW + 500,
			ttl_jitter: static fn (): int => 0
		);

		self::assertSame( 'sequence_rollback', $service->refresh_if_due( true ) );
		self::assertSame( $newer_seq, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['min_sequence'] );
		self::assertSame( $newer_seq, $GLOBALS['ran_booster_storage_test_options'][ AdvisoryService::OPTION_NAME ]['document']['sequence'] );
	}
}
