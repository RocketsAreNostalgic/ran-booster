<?php
/**
 * Shared signing and fixture helpers for security advisory tests.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Advisories;

use PHPUnit\Framework\Assert;
use RAN\Advisories\AdvisoryVerifier;

/** Builds signed Ed25519 advisory fixtures and temporary plugin directories for tests. */
final class AdvisoryTestHelper {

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
	 * @param list<string> $temp_dirs
	 */
	public static function create_plugin_fixture( string $version, bool $with_marker, bool $with_composer, array &$temp_dirs ): string {
		$dir = sys_get_temp_dir() . '/ran-booster-advisory-fixture-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated unit test fixture.
		Assert::assertTrue( mkdir( $dir, 0700, true ) );
		$temp_dirs[] = $dir;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Isolated unit test fixture.
		file_put_contents( $dir . '/ran-booster.php', "<?php\n" );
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

		return $dir;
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
