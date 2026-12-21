<?php
/**
 * Plugin Name: RAN Booster Fixture Documentation Add-on
 * Description: Test-only WordPress-native Booster documentation fixture.
 * Version: 0.0.0
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! defined( 'RAN_BOOSTER_ADDON_API_VERSION' )
			|| 18 !== RAN_BOOSTER_ADDON_API_VERSION ) {
			return;
		}

		add_filter(
			'ran_booster_documentation_sections_after_provider_gh',
			static function ( array $sections, string $documentation_url, string $scope ): array {
				$sections[] = array(
					'id'      => 'ran-booster-fixture-documentation',
					'summary' => 'Fixture documentation',
					'content' => sprintf(
						'<p data-ran-booster-fixture-documentation-url="%s" data-ran-booster-fixture-documentation-scope="%s">Fixture documentation</p>',
						esc_attr( $documentation_url ),
						esc_attr( $scope )
					),
				);

				return $sections;
			},
			10,
			3
		);
		add_filter(
			'ran_booster_documentation_chapters',
			static function ( array $chapters ): array {
				$chapters[] = array(
					'id'    => 'fixture-guidance',
					'title' => 'Fixture guidance',
				);
				return $chapters;
			}
		);
		add_filter(
			'ran_booster_documentation_sections_before_about',
			static function ( array $sections ): array {
				$sections[] = array(
					'id'      => 'fixture-overview',
					'summary' => 'Fixture overview',
					'content' => '<p>Overview.</p>',
					'chapter' => 'fixture-guidance',
				);
				$sections[] = array(
					'id'      => 'fixture-details',
					'summary' => 'Fixture details',
					'content' => '<p>Details.</p>',
					'chapter' => 'fixture-guidance',
				);
				return $sections;
			}
		);
	}
);
