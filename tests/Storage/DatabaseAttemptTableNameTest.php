<?php

declare(strict_types=1);

namespace RAN\Tests\Storage;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Storage\Database;

final class DatabaseAttemptTableNameTest extends TestCase {

	private mixed $previous_wpdb = null;
	private bool $had_wpdb       = false;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$this->had_wpdb      = array_key_exists( 'wpdb', $GLOBALS );
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		if ( $this->had_wpdb ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the prior test global after isolating attempt_table_name().
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
	}

	/** @return array<string, array{bool, mixed, string}> */
	public static function wpdb_cases(): array {
		return array(
			'object with string prefix'     => array( true, (object) array( 'prefix' => 'wp_custom_' ), 'wp_custom_ran_booster_deployment_attempts' ),
			'null global'                   => array( true, null, 'ran_booster_deployment_attempts' ),
			'unset global'                  => array( false, null, 'ran_booster_deployment_attempts' ),
			'object with non-string prefix' => array( true, (object) array( 'prefix' => 42 ), 'ran_booster_deployment_attempts' ),
		);
	}

	#[DataProvider( 'wpdb_cases' )]
	public function test_attempt_table_name_uses_wpdb_prefix_when_available_and_falls_back_without_warnings(
		bool $define_global,
		mixed $wpdb_value,
		string $expected
	): void {
		if ( $define_global ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise Database::attempt_table_name() across global $wpdb states.
			$GLOBALS['wpdb'] = $wpdb_value;
		} else {
			unset( $GLOBALS['wpdb'] );
		}

		self::assertSame( $expected, Database::attempt_table_name() );
	}

	/** @return array<string, array{bool, mixed, string}> */
	public static function packages_wpdb_cases(): array {
		return array(
			'object with string prefix'     => array( true, (object) array( 'prefix' => 'wp_custom_' ), 'wp_custom_ran_booster_packages' ),
			'null global'                   => array( true, null, 'ran_booster_packages' ),
			'unset global'                  => array( false, null, 'ran_booster_packages' ),
			'object with non-string prefix' => array( true, (object) array( 'prefix' => 42 ), 'ran_booster_packages' ),
		);
	}

	#[DataProvider( 'packages_wpdb_cases' )]
	public function test_packages_table_name_uses_wpdb_prefix_when_available_and_falls_back_without_warnings(
		bool $define_global,
		mixed $wpdb_value,
		string $expected
	): void {
		if ( $define_global ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Exercise Database::packages_table_name() across global $wpdb states.
			$GLOBALS['wpdb'] = $wpdb_value;
		} else {
			unset( $GLOBALS['wpdb'] );
		}

		self::assertSame( $expected, Database::packages_table_name() );
	}
}
