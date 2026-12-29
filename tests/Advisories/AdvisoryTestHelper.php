<?php
/**
 * Shared signing, fixture, and lifecycle helpers for security advisory tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Advisories;

use PHPUnit\Framework\Assert;
use RAN\Advisories\AdvisoryVerifier;
use RAN\Tests\Support\InMemoryWpdb;

/** Builds signed Ed25519 advisory fixtures, temporary plugin directories, and shared test lifecycle state. */
final class AdvisoryTestHelper {

	public const string PLUGIN_VERSION = '1.0.0-beta.60';

	/**
	 * Load WordPress/advisory test stubs, reset common advisory globals, and swap in a fresh wpdb double.
	 *
	 * @return array{had_wpdb: bool, previous_wpdb: mixed}
	 */
	public static function set_up_state(): array {
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once __DIR__ . '/AdvisoryWordPressFunctions.php';

		$snapshot = array(
			'had_wpdb'      => array_key_exists( 'wpdb', $GLOBALS ),
			'previous_wpdb' => $GLOBALS['wpdb'] ?? null,
		);

		$GLOBALS['ran_booster_storage_test_options']    = array();
		$GLOBALS['ran_booster_advisories_test_filters'] = array();
		self::clear_general_preference_globals();
		self::set_wpdb( new InMemoryWpdb() );

		return $snapshot;
	}

	/**
	 * Remove temporary fixture directories, clear common advisory globals, and restore the saved wpdb double.
	 *
	 * @param array{had_wpdb: bool, previous_wpdb: mixed}|null $wpdb_snapshot
	 * @param list<string>                                     $temp_dirs
	 */
	public static function tear_down_state( ?array $wpdb_snapshot, array &$temp_dirs ): void {
		self::cleanup_temp_dirs( $temp_dirs );
		unset( $GLOBALS['ran_booster_storage_test_options'], $GLOBALS['ran_booster_test_capability_checks'], $GLOBALS['ran_booster_advisories_test_filters'], $GLOBALS['ran_booster_attempt_cache_deletes'] );
		self::clear_general_preference_globals();
		if ( null !== $wpdb_snapshot && $wpdb_snapshot['had_wpdb'] ) {
			self::set_wpdb( $wpdb_snapshot['previous_wpdb'] );
		} elseif ( null !== $wpdb_snapshot ) {
			unset( $GLOBALS['wpdb'] );
		}
	}

	/** Clear GeneralPreferenceStore test globals between runs. */
	public static function clear_general_preference_globals(): void {
		unset( $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'], $GLOBALS['ran_booster_general_preference_reads'], $GLOBALS['ran_booster_general_preference_swap_after_first_read'] );
	}

	/** Replace the global wpdb test double in-process. */
	public static function set_wpdb( mixed $wpdb ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Replace and restore the wpdb double so fresh preference reads succeed in-process.
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * Sign an advisory document directly with an ephemeral Ed25519 keypair.
	 *
	 * @param non-empty-string           $keypair
	 * @param list<array<string, mixed>> $advisories
	 */
	public static function sign_document(
		string $keypair,
		array $advisories,
		int $issued_at,
		string $key_id = 'advisory-primary-2026',
		int $validity_days = 75,
		?int $sequence = null
	): string {
		$effective_sequence = $sequence ?? $issued_at;
		$issued_iso         = gmdate( 'Y-m-d\TH:i:s\Z', $issued_at );
		$expires_iso        = gmdate( 'Y-m-d\TH:i:s\Z', $issued_at + ( $validity_days * 86400 ) );
		$payload            = array(
			'sequence'   => $effective_sequence,
			'issued_at'  => $issued_iso,
			'expires_at' => $expires_iso,
			'advisories' => $advisories,
		);

		$canonical_advisories = array();
		foreach ( $advisories as $advisory ) {
			$item = array(
				'id'       => $advisory['id'],
				'severity' => $advisory['severity'],
				'title'    => $advisory['title'],
				'summary'  => $advisory['summary'],
			);
			if ( isset( $advisory['action_label'] ) ) {
				$item['action_label'] = $advisory['action_label'];
			}
			if ( isset( $advisory['action_url'] ) ) {
				$item['action_url'] = $advisory['action_url'];
			}
			if ( is_array( $advisory['targets'] ?? null ) && array() !== $advisory['targets'] ) {
				$item['targets'] = $advisory['targets'];
			}
			$canonical_advisories[] = $item;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP signing helper matching AdvisoryVerifier.
		$canonical = AdvisoryVerifier::SIGNING_DOMAIN . json_encode(
			array(
				'sequence'   => $effective_sequence,
				'issued_at'  => $issued_iso,
				'expires_at' => $expires_iso,
				'advisories' => $canonical_advisories,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);
		$signature = sodium_crypto_sign_detached( $canonical, sodium_crypto_sign_secretkey( $keypair ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure PHP signing helper for isolated unit tests.
		return json_encode(
			array(
				'schema'         => AdvisoryVerifier::SCHEMA,
				'schema_version' => AdvisoryVerifier::SCHEMA_VERSION,
				'key_id'         => $key_id,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 signature.
				'signature'      => base64_encode( $signature ),
				'payload'        => $payload,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		);
	}

	/**
	 * @param array<string, non-empty-string> $keypairs
	 * @return array<string, string>
	 */
	public static function public_key_map( array $keypairs ): array {
		$map = array();
		foreach ( $keypairs as $key_id => $pair ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ephemeral test Ed25519 public key.
			$map[ $key_id ] = base64_encode( sodium_crypto_sign_publickey( $pair ) );
		}

		return $map;
	}

	/**
	 * Create a temporary plugin fixture directory and return its main plugin file path.
	 *
	 * @param list<string> $temp_dirs
	 */
	public static function plugin_fixture( array &$temp_dirs, string $version = self::PLUGIN_VERSION, bool $with_marker = true, bool $with_composer = false ): string {
		$dir = sys_get_temp_dir() . '/ran-booster-advisory-fixture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated unit test fixture.
		Assert::assertTrue( mkdir( $dir, 0700, true ) );
		$temp_dirs[] = $dir;
		$plugin_file = $dir . '/ran-booster.php';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated unit test fixture.
		file_put_contents( $plugin_file, "<?php\n" );
		if ( $with_marker ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated release marker fixture.
			$marker_json = json_encode(
				array(
					'schema'         => 'ran-booster-core-release',
					'schema_version' => 1,
					'version'        => $version,
					'commit'         => str_repeat( 'a', 40 ),
				),
				JSON_THROW_ON_ERROR
			);
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated release marker fixture.
			file_put_contents( $dir . '/ran-booster-release.json', $marker_json );
		}
		if ( $with_composer ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated working-tree indicator fixture.
			file_put_contents( $dir . '/composer.json', '{}' );
		}

		return $plugin_file;
	}

	/**
	 * @param list<string> $temp_dirs
	 */
	public static function cleanup_temp_dirs( array &$temp_dirs ): void {
		foreach ( $temp_dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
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
		$temp_dirs = array();
	}

	/**
	 * Minimal valid Overview dashboard payload for view rendering assertions.
	 *
	 * @return array<string, mixed>
	 */
	public static function overview_payload(): array {
		return array(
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
	}

	/**
	 * Minimal default General Settings view state for rendering assertions.
	 *
	 * @return array<string, array{value: mixed, source: string, locked: bool, error: ?string}>
	 */
	public static function default_general_settings(): array {
		$field = static fn ( mixed $value ): array => array(
			'value'  => $value,
			'source' => 'default',
			'locked' => false,
			'error'  => null,
		);

		return array(
			'hide_github'                  => $field( false ),
			'self_update_discovery'        => $field( true ),
			'security_advisories'          => $field( true ),
			'branch_sources'               => $field( false ),
			'mutable_release_auto_updates' => $field( false ),
			'deployment_failure_emails'    => $field( true ),
			'history_rows'                 => $field( 2000 ),
			'history_days'                 => $field( 30 ),
			'max_download_bytes'           => $field( 52428800 ),
		);
	}
}
