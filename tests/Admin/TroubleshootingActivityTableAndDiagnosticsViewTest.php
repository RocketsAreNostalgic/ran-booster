<?php
/**
 * View contract tests for Activity tables, disclosures, pagination, history, and Diagnostics panels.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use RAN\Deployment\DeploymentAttempt;

/** Contracts for Activity table/disclosure semantics and Diagnostics form/results rendering. */
final class TroubleshootingActivityTableAndDiagnosticsViewTest extends TroubleshootingViewTestCase {
	public function test_a_blueprint_export_site_row_names_this_site_booster_and_its_counts(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '8',
					'state'              => 'succeeded',
					'provider_label'     => '',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'provenance'         => 'core',
					'operation'          => 'blueprint.export',
					'reason'             => 'blueprint.exported',
					'facts'              => '{"credential_count":0,"plugin_count":2,"theme_count":1}',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<td data-label="Activity">Blueprint export</td>', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*This site</td>#', $html );
		self::assertStringContainsString( '<td class="ran-booster-attempt-row__source" data-label="Source">Booster Core</td>', $html );
		self::assertStringContainsString( 'Blueprint exported.', $html );
		foreach ( array(
			'Plugins'     => '2',
			'Themes'      => '1',
			'Credentials' => '0',
		) as $label => $count ) {
			self::assertMatchesRegularExpression( '#<dt>' . $label . '</dt>\s*<dd>' . $count . '</dd>#', $html );
		}
	}

	public function test_activity_view_renders_adoption_release_install_and_blueprint_apply_labels_with_accessible_disclosures(): void {
		$deployment_activity  = array(
			'package_display_names' => array(
				'plugin' => array(
					'alpha/alpha.php' => 'Alpha Plugin',
				),
			),
			'items'                 => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '11',
					'created_at'         => '2026-12-11 14:00:00',
					'state'              => 'succeeded',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'subject_identity'   => 'alpha/alpha.php',
					'provenance'         => 'core',
					'operation'          => 'package.adopt',
					'reason'             => 'package_adopted',
					'message'            => 'Installed package adopted by Booster.',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '12',
					'created_at'         => '2026-12-11 14:01:00',
					'state'              => 'succeeded',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'subject_identity'   => 'alpha/alpha.php',
					'provenance'         => 'core',
					'operation'          => 'package.install',
					'reason'             => 'package_installed',
					'message'            => 'Published release installed and managed by Booster.',
					'completed_at'       => '2026-12-11 14:01:05',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '13',
					'created_at'         => '2026-12-11 14:02:00',
					'state'              => 'incomplete',
					'provider_label'     => 'GitHub',
					'package_type'       => 'theme',
					'subject_identity'   => 'beta-theme',
					'provenance'         => 'core',
					'operation'          => 'blueprint.apply',
					'stage'              => 'blueprint.verification_unconfirmed',
					'reason'             => '',
					'message'            => 'Booster could not confirm that the applied package matches the Blueprint.',
					'completed_at'       => '2026-12-11 14:02:05',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<td data-label="Activity">Adopt package</td>', $html );
		self::assertStringContainsString( '<td data-label="Activity">Install release</td>', $html );
		self::assertStringContainsString( '<td data-label="Activity">Blueprint apply</td>', $html );
		self::assertStringContainsString( 'Plugin: Alpha Plugin', $html );
		self::assertStringContainsString( 'Theme: beta-theme', $html );
		self::assertStringContainsString( '<dd>Recorded by Core</dd>', $html );
		self::assertStringContainsString( '<dd>blueprint.verification_unconfirmed</dd>', $html );
		self::assertStringContainsString( '<div><dt>Completed (UTC)</dt><dd>2026-12-11 14:01:05</dd></div>', $html );
		if ( 1 !== preg_match( '/data-ran-booster-activity-row="13".*?<\/tbody>/s', $html, $incomplete_row ) ) {
			self::fail( 'Expected incomplete Activity row markup.' );
		}
		self::assertStringNotContainsString( 'Completed (UTC)', $incomplete_row[0] );
		self::assertStringNotContainsString( '2026-12-11 14:02:05', $incomplete_row[0] );
		self::assertStringContainsString( 'aria-label="View details: Plugin: Alpha Plugin, Adopt package,', $html );
		self::assertStringContainsString( 'aria-label="View details: Plugin: Alpha Plugin, Install release,', $html );
		self::assertStringContainsString( 'aria-label="View details: Theme: beta-theme, Blueprint apply,', $html );
	}

	/**
	 * Activity is a native table: one row group per record holds its summary
	 * row and a full-width details row, so no ARIA table roles are needed and
	 * the load-older append can move whole records.
	 */
	public function test_activity_renders_a_semantic_table_without_table_roles(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '7',
					'state'              => 'skipped',
					'provider_label'     => 'GitHub',
					'package_type'       => 'provider',
					'subject_identity'   => 'github',
					'provenance'         => 'core',
					'operation'          => 'diagnostics.run',
					'message'            => 'Diagnostics found missing configuration.',
				),
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => '6',
					'id'                 => 6,
					'state'              => 'failed',
					'outcome_code'       => 'provider_unavailable',
					'package_slug'       => 'example',
					'package_type'       => 'plugin',
					'operation'          => 'install',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		if ( 1 !== preg_match( '/<table class="ran-booster-data-table ran-booster-attempt-list" data-ran-booster-activity-list>(.*?)<\/table>/s', $html, $table ) ) {
			self::fail( 'Activity must render its records in a native table.' );
		}
		$markup = $table[1];

		self::assertStringContainsString( '<div class="ran-booster-data-table-wrap ran-booster-attempt-table">', $html );
		if ( 1 !== preg_match( '/<div class="ran-booster-collection">\s*<div class="ran-booster-package-list-controls ran-booster-collection__toolbar">[\s\S]*?<\/form>\s*<\/div>\s*<div class="ran-booster-data-table-wrap ran-booster-attempt-table">/', $html ) ) {
			self::fail( 'The Activity filters must sit in the toolbar of the same frame as the Activity table.' );
		}
		self::assertStringContainsString( '<caption class="screen-reader-text">Recorded checks and deployments</caption>', $markup );
		self::assertSame( 1, substr_count( $markup, '<thead>' ) );
		self::assertSame( 5, substr_count( $markup, '<th scope="col"' ) );
		self::assertSame( 2, substr_count( $markup, '<tbody class="ran-booster-attempt-row" data-ran-booster-activity-row="' ) );
		self::assertSame( 2, substr_count( $markup, '<tr class="ran-booster-attempt-row__summary">' ) );
		self::assertSame( 2, substr_count( $markup, '<td colspan="5" class="ran-booster-attempt-row__details-cell">' ) );
		self::assertSame( 2, substr_count( $markup, '<td class="ran-booster-attempt-row__time" data-label="Time">' ) );
		self::assertSame( 10, preg_match_all( '/<td[^>]* data-label="/', $markup ) );
		self::assertSame( 0, preg_match( '/role="(?:table|grid|row|rowgroup|cell|gridcell|columnheader|rowheader|region)"/', $html ) );
		self::assertStringNotContainsString( 'tabindex="0"', $html );
		self::assertStringNotContainsString( '<li', $markup );
		self::assertStringNotContainsString( '<ul', $html );

		// Each record's disclosure stays in its own row group, after the summary row.
		if ( 1 !== preg_match( '/data-ran-booster-activity-row="7">(.*?)<\/tbody>/s', $markup, $record ) ) {
			self::fail( 'The first record must render as its own row group.' );
		}
		$summary_at = strpos( $record[1], 'ran-booster-attempt-row__summary' );
		$details_at = strpos( $record[1], 'data-ran-booster-ui-disclosure="activity-details"' );
		self::assertIsInt( $summary_at );
		self::assertIsInt( $details_at );
		self::assertLessThan( $details_at, $summary_at );
		self::assertStringContainsString( '<details data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure">', $record[1] );
	}

	/**
	 * Every row's disclosure is a separate control, so each needs its own
	 * accessible name carrying the row's subject, activity and time while the
	 * visible label stays "View details".
	 */
	public function test_activity_disclosures_have_distinct_accessible_names_with_row_context(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '7',
					'created_at'         => '2026-11-10 22:51:20',
					'state'              => 'skipped',
					'provider_label'     => 'GitHub',
					'package_type'       => 'provider',
					'subject_identity'   => 'github',
					'operation'          => 'diagnostics.run',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '8',
					'created_at'         => '2026-11-10 22:49:02',
					'state'              => 'succeeded',
					'provider_label'     => 'GitHub',
					'package_type'       => 'provider',
					'subject_identity'   => 'github',
					'operation'          => 'diagnostics.run',
				),
				array(
					'record_source'      => 'deployment',
					'activity_record_id' => '6',
					'id'                 => 6,
					'created_at'         => '2026-11-09 08:00:00',
					'state'              => 'failed',
					'outcome_code'       => 'provider_unavailable',
					'package_slug'       => 'example',
					'package_type'       => 'plugin',
					'subject_identity'   => 'example/example.php',
					'operation'          => 'install',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		$count = preg_match_all( '/<summary aria-label="([^"]*)">View details<\/summary>/', $html, $matches );
		self::assertSame( 3, $count );
		$names = $matches[1];
		self::assertCount( 3, array_unique( $names ) );
		self::assertSame( 'View details: GitHub, Diagnostics run, November 10, 2026 10:51 pm', $names[0] );
		self::assertSame( 'View details: GitHub, Diagnostics run, November 10, 2026 10:49 pm', $names[1] );
		self::assertSame( 'View details: Plugin: example/example.php, Install, November 9, 2026 8:00 am', $names[2] );
		self::assertSame( 3, substr_count( $html, '>View details</summary>' ) );
	}

	/**
	 * Two different add-on failure reports recorded in the same minute must carry
	 * their validated add-on identifier and translated failure reason in row
	 * context and disclosure accessible names so screen-reader controls stay distinct.
	 */
	public function test_addon_failure_reports_in_same_minute_have_distinct_disclosure_accessible_names(): void {
		$deployment_activity  = array(
			'items' => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '21',
					'created_at'         => '2026-11-10 22:51:10',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'addon.source_tables_missing',
					'facts'              => '{"addon_slug":"wp-pusher-migrator","reason":"addon.source_tables_missing"}',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '22',
					'created_at'         => '2026-11-10 22:51:42',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'addon.source_read_failed',
					'facts'              => '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '23',
					'created_at'         => '2026-11-10 22:51:50',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'addon.source_tables_missing',
					'facts'              => '{"addon_slug":"other-first-party-addon","reason":"addon.source_tables_missing"}',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '24',
					'created_at'         => '2026-11-10 22:51:55',
					'state'              => 'failed',
					'package_type'       => 'site',
					'subject_identity'   => 'site',
					'operation'          => 'addon.report',
					'reason'             => 'unlisted_raw_reason',
					'facts'              => '{"addon_slug":"Bad <Slug>"}',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		$count = preg_match_all( '/<summary aria-label="([^"]*)">View details<\/summary>/', $html, $matches );
		self::assertSame( 4, $count );
		$names = $matches[1];
		self::assertCount( 4, array_unique( $names ) );
		self::assertSame(
			'View details: Add-on: wp-pusher-migrator, Add-on report: The add-on could not find the expected source plugin database tables., November 10, 2026 10:51 pm',
			$names[0]
		);
		self::assertSame(
			'View details: Add-on: wp-pusher-migrator, Add-on report: The add-on encountered a database error while reading source plugin records., November 10, 2026 10:51 pm',
			$names[1]
		);
		self::assertSame(
			'View details: Add-on: other-first-party-addon, Add-on report: The add-on could not find the expected source plugin database tables., November 10, 2026 10:51 pm',
			$names[2]
		);
		self::assertSame(
			'View details: This site, Add-on report, November 10, 2026 10:51 pm',
			$names[3]
		);
		self::assertStringContainsString( 'Add-on: wp-pusher-migrator', $html );
		self::assertStringContainsString( 'Add-on: other-first-party-addon', $html );
		self::assertStringNotContainsString( 'Bad &lt;Slug&gt;', $html );
		self::assertStringNotContainsString( 'Bad <Slug>', $html );
	}

	public function test_activity_subjects_keep_provider_and_repository_records_distinct(): void {
		$deployment_activity  = array(
			'items'       => array(
				array(
					'record_source'    => 'activity',
					'state'            => 'succeeded',
					'operation'        => 'provider.check',
					'provider'         => 'gh',
					'provider_label'   => 'GitHub',
					'package_type'     => 'provider',
					'subject_identity' => 'gh',
				),
				array(
					'record_source'    => 'activity',
					'state'            => 'succeeded',
					'operation'        => 'repository.check',
					'provider'         => 'gh',
					'provider_label'   => 'GitHub',
					'package_type'     => 'repository',
					'subject_identity' => 'rockets/booster',
				),
			),
			'unavailable' => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '>GitHub</td>', $html );
		self::assertStringContainsString( 'GitHub · Repository: rockets/booster', $html );
		self::assertStringNotContainsString( 'GitHub · Repository: gh', $html );
	}

	public function test_activity_subjects_use_resolved_package_display_name_and_link_for_release_checks(): void {
		$deployment_activity  = array(
			'items'                 => array(
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '11',
					'created_at'         => '2026-11-11 08:00:00',
					'state'              => 'succeeded',
					'operation'          => 'release.check',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'ran-booster-github-example/ran-booster-github-example.php',
					'subject_identity'   => 'ran-booster-github-example/ran-booster-github-example.php',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '12',
					'created_at'         => '2026-11-11 07:59:00',
					'state'              => 'succeeded',
					'operation'          => 'release.check',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'theme',
					'package_slug'       => 'example-theme',
					'subject_identity'   => 'example-theme',
				),
				array(
					'record_source'      => 'activity',
					'activity_record_id' => '13',
					'created_at'         => '2026-11-11 07:58:00',
					'state'              => 'succeeded',
					'operation'          => 'release.check',
					'provider'           => 'gh',
					'provider_label'     => 'GitHub',
					'package_type'       => 'plugin',
					'package_slug'       => 'deleted-plugin/deleted-plugin.php',
					'subject_identity'   => 'deleted-plugin/deleted-plugin.php',
				),
			),
			'package_settings_urls' => array(
				'plugin' => array(
					'ran-booster-github-example/ran-booster-github-example.php' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=ran-booster-github-example%2Fran-booster-github-example.php',
				),
				'theme'  => array(
					'example-theme' => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
				),
			),
			'package_display_names' => array(
				'plugin' => array(
					'ran-booster-github-example/ran-booster-github-example.php' => 'RAN Booster GitHub Example',
				),
				'theme'  => array(
					'example-theme' => 'Example Theme',
				),
			),
			'unavailable'           => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-plugins&amp;package=ran-booster-github-example%2Fran-booster-github-example.php">Plugin: RAN Booster GitHub Example</a>', $html );
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster-themes&amp;package=example-theme">Theme: Example Theme</a>', $html );
		self::assertMatchesRegularExpression( '#<td class="ran-booster-attempt-row__package" data-label="Subject">\s*Plugin: deleted-plugin/deleted-plugin\.php\s*</td>#', $html );
		self::assertStringContainsString( 'aria-label="View details: Plugin: RAN Booster GitHub Example, Release check, November 11, 2026 8:00 am"', $html );
	}

	public function test_activity_pagination_encodes_selected_package_json_before_escaping_urls(): void {
		$package              = '["gh","plugin","example/a&b=1?x#quote\\".php"]';
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		$render               = static function ( array $activity ) use ( $troubleshooting_base ): string {
			$deployment_activity = $activity;
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
			return (string) ob_get_clean();
		};
		$filters              = array(
			'filter_state' => array(
				'provider' => 'gh',
				'package'  => $package,
			),
			'unavailable'  => false,
		);
		$next                 = $render(
			array_merge(
				$filters,
				array(
					'items'       => array(
						array(
							'record_source' => 'activity',
							'state'         => 'succeeded',
						),
					),
					'has_cursor'  => true,
					'next_cursor' => 'v1|fingerprint|2026-10-12 17:00:00|activity|7',
				)
			)
		);
		$latest               = $render(
			array_merge(
				$filters,
				array(
					'items'      => array(),
					'has_cursor' => true,
				)
			)
		);
		$encoded_package      = '%5B%22gh%22%2C%22plugin%22%2C%22example%2Fa%26b%3D1%3Fx%23quote%5C%22.php%22%5D';
		$selected_url         = 'page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_provider=gh&amp;activity_package=' . $encoded_package;

		self::assertStringContainsString( $selected_url . '&amp;before=v1%7Cfingerprint%7C2026-10-12%2017%3A00%3A00%7Cactivity%7C7', $next );
		self::assertStringContainsString( ' is-neutral is-outline">Filter</button>', $next );
		self::assertStringContainsString( '>View older activity</a>', $next );
		self::assertSame( 1, substr_count( $next, '>View latest activity</a>' ) );
		self::assertStringContainsString( 'href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity">Clear filters</a>', $next );
		self::assertStringContainsString( $selected_url . '">View latest activity</a>', $latest );
		self::assertStringNotContainsString( '&amp;before=', $latest );
	}

	public function test_activity_runner_form_retains_its_native_post_contract(): void {
		$deployment_activity  = array(
			'items'       => array( array( 'state' => 'queued' ) ),
			'unavailable' => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<form method="post" data-ran-booster-activity-runner data-ran-booster-submit-busy>', $html );
		self::assertStringContainsString( 'name="_wpnonce"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="request-deployment-runner"', $html );
		self::assertStringContainsString( '<button type="submit" name="submit" class="' . \RAN\Admin\Component\ButtonClasses::secondary() . '" data-ran-booster-busy-label="Requesting…" data-ran-booster-busy-message="Requesting the deployment runner. This can take a few seconds.">Request deployment runner</button>', $html );
		self::assertStringContainsString( 'data-ran-booster-submit-busy-status', $html );
		self::assertDoesNotMatchRegularExpression( '/class="(?:[^"]*\s)?button(?:\s[^"]*)?"/', $html );

		// Inline failure renders coded beside the runner control.
		$deployment_action_error = array(
			'target'     => 'runner',
			'attempt_id' => null,
			'feedback'   => 'deployment_runner_failed',
			'message'    => 'Booster could not safely accept this deployment action.',
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$error_html = (string) ob_get_clean();
		self::assertStringContainsString( 'id="ran-booster-deployment-runner-error"', $error_html );
		self::assertStringContainsString( 'data-feedback-key="deployment_runner_failed"', $error_html );
		self::assertStringContainsString( 'role="alert"', $error_html );
	}

	public function test_deployment_activity_renders_known_package_version_failure_in_index_and_detail(): void {
		$row                  = array(
			'id'                      => 2,
			'correlation_id'          => str_repeat( 'd', 32 ),
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'repository-1',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'failed',
			'mutation_started_at'     => null,
			'outcome_code'            => 'package_version_missing',
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-07-23 06:00:00',
			'finished_at'             => '2026-07-23 06:00:01',
		);
		$attempt              = DeploymentAttempt::from_database( $row );
		$deployment_activity  = array(
			'items'                 => array( $attempt->safe_data() ),
			'unavailable'           => false,
			'has_cursor'            => false,
			'next_cursor'           => null,
			'package_settings_urls' => array(
				'plugin' => array(
					'example' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=plugin%2Fexample.php',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$index = (string) ob_get_clean();

		$deployment_activity['detail'] = $attempt;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		$detail = (string) ob_get_clean();

		foreach ( array( $index, $detail ) as $html ) {
			self::assertStringContainsString( 'Version: 0.1.0', $html );
			self::assertStringContainsString( 'rebuild the archive', $html );
			self::assertStringNotContainsString( 'unavailable deployment outcome', $html );
			self::assertStringNotContainsString( 'Authorization', $html );
			self::assertStringNotContainsString( 'secret-canary', $html );
			self::assertStringContainsString( 'page=ran-booster-plugins&amp;package=plugin%2Fexample.php', $html );
		}
		self::assertStringNotContainsString( 'Recovery steps', $detail );

		$deployment_activity['detail'] = DeploymentAttempt::from_database( array( 'outcome_code' => 'deployment_maintenance_active' ) + $row );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		self::assertStringContainsString( '<a href="https://example.test/wp-admin/admin.php?page=ran-booster&amp;tab=documentation#ran-booster-deployment-recovery">Recovery steps</a>', (string) ob_get_clean() );
	}

	public function test_needs_attention_detail_shows_origin_and_protected_resolution_confirmation(): void {
		$attempt              = DeploymentAttempt::from_database(
			array(
				'id'                      => 7,
				'correlation_id'          => str_repeat( 'b', 32 ),
				'source'                  => 'webhook',
				'operation'               => 'update',
				'package_type'            => 'theme',
				'package_slug'            => 'example-theme',
				'package_source'          => 'branch',
				'package_source_revision' => 2,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-7',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => 'delivery-7',
				'delivery_digest'         => str_repeat( 'c', 64 ),
				'state'                   => 'needs_attention',
				'mutation_started_at'     => '2026-07-23 06:00:00',
				'outcome_code'            => 'interrupted',
				'request_json'            => '{"repository":"org/example-theme","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example-theme","subdirectory":null,"deployment_policy":"automatic","initiating_user_id":null,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:00:00',
				'finished_at'             => '2026-07-23 06:00:01',
				'resolved_at'             => null,
				'resolved_by'             => null,
			)
		);
		$deployment_activity  = array(
			'detail'                => $attempt,
			'unavailable'           => false,
			'package_settings_urls' => array(
				'theme' => array(
					'example-theme' => 'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=example-theme',
				),
			),
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<dt>Origin</dt><dd>Repository webhook</dd>', $html );
		self::assertStringContainsString( '<code data-copy-value>delivery-7</code>', $html );
		self::assertStringContainsString( 'aria-label="Copy Git provider request ID"', $html );
		self::assertStringContainsString( 'aria-label="Copy reference"', $html );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-resolve-needs-attention"', $html );
		self::assertStringContainsString( 'name="ran_booster[action]" value="resolve-needs-attention"', $html );
		self::assertStringContainsString( 'name="ran_booster[attempt_id]" value="7"', $html );
		self::assertStringContainsString( 'name="ran_booster[correlation_id]" value="' . str_repeat( 'b', 32 ) . '"', $html );
		self::assertStringContainsString( 'name="ran_booster[confirm_reviewed]" value="1" required', $html );
		self::assertStringContainsString( 'I have checked the package&#039;s current state and want to allow another deployment.', $html );
		self::assertStringContainsString( 'Allow retry and return to theme settings', $html );
		self::assertStringContainsString( '<form method="post" action="https://example.test/wp-admin/admin.php?page=ran-booster-themes&amp;package=example-theme" data-ran-booster-submit-busy>', $html );
		self::assertStringContainsString( 'data-ran-booster-busy-label="Allowing retry…"', $html );
		self::assertStringContainsString( 'data-ran-booster-submit-busy-status', $html );
		self::assertStringNotContainsString( 'Blocked retry requests', $html );
		self::assertStringContainsString( 'Back to Activity</a>', $html );
		self::assertStringNotContainsString( 'class="button" href="' . $troubleshooting_base . '&amp;panel=activity"', $html );
		self::assertStringContainsString( 'panel=activity', $html );
		self::assertStringContainsString( 'page=ran-booster-themes&amp;package=example-theme', $html );
		self::assertStringContainsString( 'Open theme settings', $html );
		self::assertStringContainsString( 'tab=documentation#ran-booster-deployment-recovery">Recovery steps</a>', $html );
		self::assertStringNotContainsString( 'class="button button-primary" href="https://example.test/wp-admin/admin.php?page=ran-booster-themes', $html );
	}

	public function test_empty_deployment_history_uses_the_first_use_message(): void {
		$deployment_activity = array(
			'items'       => array(),
			'unavailable' => false,
			'has_cursor'  => false,
			'next_cursor' => null,
		);

		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'No activity has been recorded yet.', $html );
		self::assertStringNotContainsString( 'No older activity is available.', $html );
	}

	public function test_historical_restoration_uncertainty_explains_later_verified_recovery(): void {
		$uncertain            = DeploymentAttempt::from_database(
			array(
				'id'                      => 7,
				'correlation_id'          => str_repeat( 'b', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 2,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-7',
				'requested_ref'           => 'main',
				'resolved_ref'            => 'abc123',
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'needs_attention',
				'mutation_started_at'     => '2026-07-23 06:00:00',
				'outcome_code'            => 'restoration_uncertain',
				'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:00:00',
				'finished_at'             => '2026-07-23 06:00:01',
				'resolved_at'             => null,
				'resolved_by'             => null,
			)
		);
		$later_success        = DeploymentAttempt::from_database(
			array(
				'id'                      => 8,
				'correlation_id'          => str_repeat( 'c', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 2,
				'provider'                => 'gh',
				'provider_repository_id'  => 'repository-7',
				'requested_ref'           => 'main',
				'resolved_ref'            => 'abc123',
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'succeeded',
				'mutation_started_at'     => '2026-07-23 06:05:00',
				'outcome_code'            => 'deployed',
				'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-23 06:05:00',
				'finished_at'             => '2026-07-23 06:05:01',
			)
		);
		$deployment_activity  = array(
			'detail'                 => $uncertain,
			'later_verified_attempt' => $later_success,
			'unavailable'            => false,
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'WordPress reported that it changed this package', $html );
		self::assertStringContainsString( 'Checking the box only clears the retry block. It does not change the package or prove what happened before.', $html );
		self::assertStringContainsString( 'activity #8', $html );
		self::assertStringContainsString( 'Allow retry', $html );
		self::assertStringNotContainsString( 'Git provider request ID', $html );
	}

	public function test_exhausted_deployment_history_offers_the_latest_page(): void {
		$deployment_activity = array(
			'items'       => array(),
			'unavailable' => false,
			'has_cursor'  => true,
			'next_cursor' => null,
		);

		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/index.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( '<p class="ran-booster-collection__empty" data-ran-booster-activity-exhausted>No older activity is available.</p>', $html );
		self::assertSame( 1, substr_count( $html, '>View latest activity</a>' ) );
		self::assertStringContainsString( '>View latest activity</a>', $html );
		self::assertStringContainsString( 'panel=activity', $html );
		self::assertStringNotContainsString( 'No activity has been recorded yet.', $html );
	}

	public function test_activity_detail_renders_retained_activity_after_attempt_journal_pruning(): void {
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve the isolated request fixture.
		$previous_get         = $_GET;
		$previous_options     = $GLOBALS['ran_booster_activity_options'] ?? null;
		$reference            = str_repeat( 'c', 32 );
		$journal              = new \RAN\Tests\Deployment\AttemptRepositoryDatabase();
		$attempts             = new \RAN\Deployment\DeploymentAttemptRepository( $journal, 'wp_ran_booster_deployment_attempts' );
		$db                   = new \RAN\Tests\Activity\ActivityConnection();
		$presenter            = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$retained_record      = (object) array(
			'id'               => 51,
			'correlation'      => $reference,
			'sort_at'          => '2026-09-01 10:00:05',
			'started_at'       => '2026-09-01 10:00:00',
			'completed_at'     => '2026-09-01 10:00:05',
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => 'pruned-plugin/pruned-plugin.php',
			'adoption_token'   => 'gh:R_pruned:00000000-0000-4000-8000-000000000001',
			'context'          => '',
			'context_key'      => hash( 'sha256', "plugin\0pruned-plugin/pruned-plugin.php\0gh:R_pruned:00000000-0000-4000-8000-000000000001\0" ),
			'operation'        => 'update',
			'purpose'          => null,
			'provenance'       => 'core',
			'actor'            => 0,
			'status'           => 'failed',
			'stage'            => 'completed',
			'reason'           => 'provider_credential_rejected',
			'message'          => '',
			'remediation'      => '',
			'facts'            => (string) wp_json_encode(
				array(
					'deployment_attempt_id'          => 88,
					'deployment_package_slug'        => 'pruned-plugin',
					'deployment_source'              => 'webhook',
					'deployment_state'               => 'failed',
					'deployment_requested_ref'       => 'main',
					'deployment_resolved_ref'        => 'deadbeef',
					'deployment_mutation_started_at' => null,
					'deployment_finished_at'         => '2026-09-01 10:00:05',
					'deployment_outcome'             => 'provider_credential_rejected',
					'deployment_resolved_at'         => null,
					'deployment_resolved_by'         => null,
				)
			),
			'effect'           => 'none',
		);
		$troubleshooting_base = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

		try {
			$GLOBALS['ran_booster_activity_options'] = array(
				\RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION,
			);
			$_GET                                    = array(
				'attempt'   => '88',
				'reference' => $reference,
			);
			$db->read_results                        = array( array( $retained_record ) );
			$deployment_activity                     = $presenter->activity();

			self::assertSame( 'detail', $deployment_activity['mode'] );
			self::assertNull( $deployment_activity['detail'] ?? null );
			self::assertIsArray( $deployment_activity['detail_record'] ?? null );
			self::assertSame( 'pruned-plugin', $deployment_activity['detail_record']['package_slug'] );

			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			$html = (string) ob_get_clean();

			self::assertStringNotContainsString( 'That deployment record was not found.', $html );
			self::assertStringContainsString( 'The Git provider rejected the selected credential. Replace or update it.', $html );
			self::assertStringContainsString( 'pruned-plugin', $html );
			self::assertStringContainsString( $reference, $html );
			self::assertStringContainsString( 'Repository webhook', $html );
			self::assertStringContainsString( '<code>deadbeef</code>', $html );
			self::assertStringNotContainsString( 'ran-booster-resolve-needs-attention', $html );
			self::assertStringNotContainsString( 'ran-booster-reconcile-deployment-worker', $html );

			// A mismatched attempt ID must not disclose the retained Activity record.
			$_GET                = array(
				'attempt'   => '89',
				'reference' => $reference,
			);
			$db->read_results    = array( array( $retained_record ) );
			$deployment_activity = $presenter->activity();
			self::assertArrayNotHasKey( 'detail_record', $deployment_activity );
			self::assertFalse( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'That deployment record was not found.', (string) ob_get_clean() );

			// When the journal row is absent and Activity is unavailable, report unavailability rather than not found.
			$_GET                = array(
				'attempt'   => '88',
				'reference' => $reference,
			);
			$db->read_results    = array( false );
			$deployment_activity = $presenter->activity();
			self::assertTrue( $deployment_activity['unavailable'] );
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
			self::assertStringContainsString( 'Deployment activity is temporarily unavailable.', (string) ob_get_clean() );
		} finally {
			$_GET = $previous_get;
			if ( null === $previous_options ) {
				unset( $GLOBALS['ran_booster_activity_options'] );
			} else {
				$GLOBALS['ran_booster_activity_options'] = $previous_options;
			}
		}
	}

	public function test_diagnostics_without_results_render_only_the_form_card_with_a_footer_band(): void {
		$troubleshooting_panel = 'diagnostics';
		$troubleshooting       = array(
			'providers'         => array( 'gh' => 'GitHub' ),
			'credentials'       => array(),
			'selected_provider' => 'gh',
			'credential_id'     => '',
			'repository'        => '',
			'ran'               => false,
			'results'           => array(),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Why published releases may be skipped', $html );
		self::assertStringNotContainsString( 'troubleshooting-skipped-releases', $html );
		self::assertStringNotContainsString( 'data-ran-booster-release-observations', $html );
		self::assertStringNotContainsString( 'ran_booster_release_list_candidates', $html );
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@id="ran-booster-troubleshooting-diagnostics-region"]//*[@data-ran-booster-card="troubleshooting"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[@id="ran-booster-troubleshooting-results"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__results-card ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content--footed ")]/form/div[last()][contains(concat(" ", normalize-space(@class), " "), " ran-booster-card-footer ")]/button[@type="submit"])' ) );
	}

	public function test_renders_protected_provider_form_accessible_results_and_whitelist_report(): void {
		$troubleshooting_panel = 'diagnostics';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Exercise a deterministic frozen JSON fixture with strict encoding errors.
		$report_json     = json_encode(
			array(
				'schema_version' => 2,
				'sections'       => array(
					'environment' => array(
						'state' => 'Included',
						'data'  => array( 'example' => '<tag> & \"quoted\"' ),
					),
				),
			),
			JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
		);
		$troubleshooting = array(
			'providers'              => array(
				'gh' => 'GitHub',
				'bb' => 'Bitbucket',
			),
			'provider_locator_hints' => array(
				'gh' => 'owner/repository',
				'bb' => 'workspace/repository',
			),
			'credentials'            => array(
				'gh' => array(
					array(
						'id'    => 'github-private',
						'label' => 'GitHub private access',
					),
				),
				'bb' => array(
					array(
						'id'    => 'bitbucket-private',
						'label' => 'Bitbucket private access',
					),
				),
			),
			'selected_provider'      => 'bb',
			'credential_id'          => 'bitbucket-private',
			'repository'             => 'workspace/repository',
			'ran'                    => true,
			'partial'                => true,
			'partial_reason'         => 'remote_calls_exhausted',
			'report'                 => $report_json,
			'results'                => array(
				array(
					'status'      => 'pass',
					'code'        => 'local.runtime.ready',
					'message'     => 'The runtime is ready.',
					'remediation' => 'No action is required.',
				),
				array(
					'status'      => 'pass',
					'code'        => 'bb.credential.valid',
					'message'     => 'Bitbucket accepted the selected credential.',
					'remediation' => 'No action is needed.',
				),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'name="ran_booster[action]" value="run-troubleshooting"', $html );
		self::assertStringContainsString( 'name="_wpnonce" value="ran-booster-run-troubleshooting"', $html );
		self::assertStringContainsString( '>Run diagnostics</button>', $html );
		self::assertStringContainsString( 'value="bb" selected="selected"', $html );
		self::assertStringContainsString( 'class="ran-booster-troubleshooting__credential"', $html );
		self::assertStringNotContainsString( 'type="text" name="ran_booster[credential_id]"', $html );
		self::assertStringContainsString( '>No saved credential (check public access)</option>', $html );
		self::assertStringContainsString( '>Bitbucket private access</option>', $html );
		self::assertStringContainsString( 'data-provider="gh" disabled="disabled" hidden', $html );
		self::assertStringContainsString( 'maxlength="512"', $html );
		self::assertStringContainsString( '>Choose a Git provider and run a health check.</p>', $html );
		self::assertStringContainsString( '<span class="ran-booster-troubleshooting__entry-title">Check credential or repository access (optional)</span>', $html );
		self::assertMatchesRegularExpression( '/<summary><span class="ran-booster-troubleshooting__entry-heading" data-ran-booster-ui-disclosure-heading><span class="ran-booster-troubleshooting__entry-title">[^<]+<\/span>\s*<span class="ran-booster-troubleshooting__entry-description">Checks credential and repository access only\.<\/span><\/span><\/summary>/', $html );
		self::assertMatchesRegularExpression( '/<div class="ran-booster-troubleshooting__specific" data-ran-booster-ui-disclosure="troubleshooting-credential-check" data-ran-booster-ui-disclosure-density="compact">\s*<details data-ran-booster-ui-disclosure-fallback class="ran-booster-troubleshooting__disclosure ran-booster-disclosure" open>/', $html );
		self::assertStringContainsString( '>Required for private repositories.</span>', $html );
		self::assertStringContainsString( '>Without a credential, Booster only checks public repos.</span>', $html );
		foreach ( array(
			'Run full diagnostics',
			'Results below describe only this diagnostic run',
			'Start with a Git provider to run a general health check.',
			'they do not scope Push-to-Deploy delivery results',
			'This is a credential reference, not the credential secret',
			'Enter a repository only when diagnosing',
			'The active Git provider can read every credential',
			'Only install Git provider integrations you trust',
			'does not authenticate a third-party publisher',
			'Only use Git provider plugins you trust',
			'provider-notice',
			'The full check makes temporary local marker files',
		) as $removed ) {
			self::assertStringNotContainsString( $removed, $html );
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$xpath  = new \DOMXPath( $document );
		$fields = $xpath->query( '//div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__specific ")][@data-ran-booster-ui-disclosure]/details[@data-ran-booster-ui-disclosure-fallback]/div[@data-ran-booster-ui-disclosure-content][contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__fields ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $fields );
		self::assertCount( 1, $fields );
		$fields_body = $fields->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $fields_body );
		self::assertSame( 2.0, $xpath->evaluate( 'count(./p)', $fields_body ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(./p/label/span[contains(concat(" ", normalize-space(@class), " "), " description ")][normalize-space(.)="(optional)"])', $fields_body ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(./div)', $fields_body ) );
		$subline = $xpath->query( '//div[@data-ran-booster-ui-disclosure="troubleshooting-credential-check"]/details/summary/span[@data-ran-booster-ui-disclosure-heading]/span[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__entry-description ")]' );
		self::assertInstanceOf( \DOMNodeList::class, $subline );
		self::assertCount( 1, $subline );
		$subline_node = $subline->item( 0 );
		self::assertInstanceOf( \DOMElement::class, $subline_node );
		self::assertSame( 'Checks credential and repository access only.', trim( (string) $xpath->evaluate( 'string(.)', $subline_node ) ) );
		self::assertStringContainsString( 'placeholder="owner/repository (GitHub) or workspace/repository (Bitbucket)"', $html );
		self::assertStringContainsString( 'class="ran-booster-data-table-wrap"', $html );
		self::assertStringContainsString( '<table class="ran-booster-data-table ran-booster-data-table--rows ran-booster-troubleshooting__table">', $html );
		self::assertStringContainsString( 'class="ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent ran-booster-diagnostic-status ran-booster-diagnostic-status--pass"', $html );
		self::assertStringContainsString( 'data-label="Status"', $html );
		self::assertStringContainsString( 'data-label="Action"', $html );
		self::assertStringContainsString( 'aria-live="polite"', $html );
		self::assertStringContainsString( '<tbody class="ran-booster-troubleshooting__local-results">', $html );
		self::assertStringContainsString( '<tbody class="ran-booster-troubleshooting__provider-results">', $html );
		self::assertLessThan(
			strpos( $html, '<tbody class="ran-booster-troubleshooting__provider-results">' ),
			strpos( $html, '<tbody class="ran-booster-troubleshooting__local-results">' )
		);
		self::assertStringContainsString( 'for="ran-booster-troubleshooting-provider"', $html );
		self::assertStringContainsString( 'for="ran-booster-troubleshooting-credential"', $html );
		self::assertStringContainsString( 'for="ran-booster-troubleshooting-repository"', $html );
		self::assertStringContainsString( '<caption class="screen-reader-text">', $html );
		self::assertStringContainsString( 'The five-request Git provider budget was reached.', $html );
		self::assertStringContainsString( '>local.runtime.ready</code>', $html );
		self::assertStringNotContainsString( '<textarea', $html );
		self::assertStringNotContainsString( 'id="ran-booster-installation-details"', $html );

		// The form Card ends in the footer band and the results sit in their own sibling Card inside the same region.
		$region_cards = '//*[@id="ran-booster-troubleshooting-diagnostics-region"]/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-page-shell__body ")]/div[@data-ran-booster-card="troubleshooting"]';
		self::assertSame( 2.0, $xpath->evaluate( 'count(' . $region_cards . ')' ) );
		$form_content = '(' . $region_cards . ')[1]/div/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content--footed ")]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form_content . '/form[contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__form ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $form_content . '/form/div[last()][contains(concat(" ", normalize-space(@class), " "), " ran-booster-card-footer ")]/button[@type="submit"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $form_content . '/form//p[button])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $form_content . '//*[@id="ran-booster-troubleshooting-results"])' ) );
		$results_content = '(' . $region_cards . ')[2][contains(concat(" ", normalize-space(@class), " "), " ran-booster-troubleshooting__results-card ")]/div/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content ")]';
		self::assertSame( 0.0, $xpath->evaluate( 'count(' . $results_content . '[contains(concat(" ", normalize-space(@class), " "), " ran-booster-card__content--footed ")])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $results_content . '/div[@id="ran-booster-troubleshooting-results"][@aria-live="polite"]/h3[normalize-space(.)="Diagnostic results"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $results_content . '//div[@class="ran-booster-collection"]/div[contains(concat(" ", normalize-space(@class), " "), " ran-booster-data-table-wrap ")]/table)' ) );
		self::assertStringContainsString( '2 checks run for Bitbucket.', $html );

		// Before a report exists the single Card still renders the empty preview, with Copy and Download unavailable.
		$troubleshooting_panel               = 'support-report';
		$troubleshooting['report_generated'] = false;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$empty_html = (string) ob_get_clean();
		$empty_doc  = new \DOMDocument();
		$empty_doc->loadHTML( $empty_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$empty_xpath = new \DOMXPath( $empty_doc );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//*[@data-ran-booster-card="troubleshooting"])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//textarea[@id="ran-booster-troubleshooting-report"][@readonly][@placeholder="No report generated yet."][normalize-space(.)=""])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//button[@data-copy-value-button][@disabled])' ) );
		self::assertSame( 1.0, $empty_xpath->evaluate( 'count(//button[@data-support-report-download][@disabled])' ) );

		$troubleshooting['report_generated'] = true;
		$troubleshooting['report_filename']  = 'ran-booster-support-20261031-120000.json';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html     = (string) ob_get_clean();
		$document = new \DOMDocument();
		$document->loadHTML( $html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertStringContainsString( '<textarea', $html );
		self::assertStringContainsString( 'Sanitized JSON preview', $html );
		self::assertStringContainsString( 'class="ran-booster-troubleshooting__report-field"', $html );
		self::assertStringContainsString( 'data-copy-value-button aria-label="Copy JSON report"', $html );
		self::assertStringContainsString( '<svg class="ran-booster-copy-value__icon"', $html );
		self::assertStringContainsString( 'data-copy-value-status role="status" aria-live="polite" aria-atomic="true"', $html );
		self::assertStringContainsString( 'Download JSON report', $html );
		self::assertStringContainsString( 'data-support-report-filename="ran-booster-support-20261031-120000.json"', $html );

		// One footed Card: the preview box (label, textarea, Copy icon inside the box, status) precedes the disclosure, which precedes the footer band that ends the Card with Generate then Download.
		$cls     = static fn( string $name ): string => 'contains(concat(" ", normalize-space(@class), " "), " ' . $name . ' ")';
		self::assertSame( 1.0, $xpath->evaluate( 'count(//*[@data-ran-booster-card="troubleshooting"])' ) );
		$content = '//*[@data-ran-booster-card="troubleshooting"]/div/div[' . $cls( 'ran-booster-card__content--footed' ) . ']';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $content . '/form[@data-copy-value-tools and @data-ran-booster-submit-busy])' ) );
		$tools = $content . '/form[@data-copy-value-tools]';
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[last()][' . $cls( 'ran-booster-card-footer' ) . '])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[last()]/button[1][@type="submit" and @data-ran-booster-busy-label and @data-ran-booster-busy-message][normalize-space(.)="Generate diagnostic report"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[last()]/span[@data-ran-booster-submit-busy-status and @role="status"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[last()]/button[2][@data-support-report-download][not(@disabled)])' ) );
		self::assertSame( 2.0, $xpath->evaluate( 'count(' . $tools . '/div[last()]/button)' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/p/label[@for="ran-booster-troubleshooting-report"]/strong[normalize-space(.)="Sanitized JSON preview"])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[' . $cls( 'ran-booster-troubleshooting__report-field' ) . ']/textarea[@id="ran-booster-troubleshooting-report"][@readonly]/following-sibling::button[@data-copy-value-button][not(@disabled)])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/p[@data-copy-value-status][@role="status"]/following-sibling::div[' . $cls( 'ran-booster-troubleshooting__support-disclosure' ) . ']/following-sibling::div[' . $cls( 'ran-booster-card-footer' ) . '])' ) );
		self::assertSame( 1.0, $xpath->evaluate( 'count(' . $tools . '/div[' . $cls( 'ran-booster-troubleshooting__support-disclosure' ) . ']//summary[normalize-space(.)="Evidence and recovery guidance"])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[' . $cls( 'ran-booster-troubleshooting__results-card' ) . '])' ) );
		self::assertSame( 1, preg_match( '/<textarea[^>]*readonly[^>]*>(.*?)<\/textarea>/s', $html, $matches ) );
		self::assertArrayHasKey( 1, $matches );
		if ( ! isset( $matches[1] ) ) {
			self::fail( 'Report textarea capture is missing.' );
		}
		$preview = html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		self::assertSame( $report_json, $preview );
		self::assertSame( 2, json_decode( $preview, true, 512, JSON_THROW_ON_ERROR )['schema_version'] );
		self::assertSame( '<tag> & \"quoted\"', json_decode( $preview, true, 512, JSON_THROW_ON_ERROR )['sections']['environment']['data']['example'] );
		self::assertStringContainsString( '<summary>Evidence and recovery guidance</summary>', $html );
		self::assertStringContainsString( 'Diagnostic runs from the last hour are included automatically.', $html );
		self::assertStringContainsString( 'Logging captures Booster events only. If evidence is missing, start Logging, reproduce the problem, then generate another report. Earlier events cannot be recovered.', $html );
		self::assertStringContainsString( 'If administration cannot load, use WordPress recovery mode or your host’s support. External server logs are not collected.', $html );
		self::assertStringNotContainsString( 'Available diagnostic runs from the last hour', $html );
		self::assertStringNotContainsString( 'hosting support route', $html );
	}

	public function test_escapes_every_submitted_and_result_field(): void {
		$troubleshooting_panel = 'diagnostics';
		$canary                = '<img src=x onerror=alert(1)>';
		$troubleshooting       = array(
			'providers'         => array( 'gh" onclick="alert(1)' => $canary ),
			'credentials'       => array(
				'gh" onclick="alert(1)' => array(
					array(
						'id'    => $canary,
						'label' => $canary,
					),
				),
			),
			'selected_provider' => 'gh" onclick="alert(1)',
			'credential_id'     => $canary,
			'repository'        => $canary,
			'ran'               => true,
			'partial'           => false,
			'partial_reason'    => null,
			'report'            => $canary,
			'results'           => array(
				array(
					'status'      => 'pass',
					'code'        => $canary,
					'message'     => $canary,
					'remediation' => $canary,
				),
			),
		);

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( $canary, $html );
		self::assertStringNotContainsString( '<img', $html );
		self::assertStringContainsString( '&lt;img src=x onerror=alert(1)&gt;', $html );
		self::assertStringContainsString( 'gh&quot; onclick=&quot;alert(1)', $html );
	}

	public function test_base_routes_logging_and_activity_failures_inline_beside_matching_controls(): void {
		$render_base = static function ( string $panel, array $messages, array $extra ): string {
			$view                  = 'index';
			$tab_view              = 'troubleshooting.php';
			$troubleshooting_panel = $panel;
			$troubleshooting       = array();
			$tabs                  = array();
			$plugin_headers        = array(
				'author'     => 'RAN',
				'author_uri' => '',
				'version'    => '1.0.0',
			);
			// Included view reads $messages from this local scope.
			$messages = array_values( $messages );
			foreach ( $extra as $name => $value ) {
				${$name} = $value;
			}
			ob_start();
			require dirname( __DIR__, 2 ) . '/views/base.php';
			return (string) ob_get_clean();
		};

		// 1. Logging failure moves from top notices into #ran-booster-debug-capture-error.
		$logging_html = $render_base(
			'logging',
			array(
				array(
					'type'     => 'error',
					'code'     => 'ran_booster_debug_capture_unavailable',
					'feedback' => 'debug_capture_failed',
					'message'  => 'Capture delete failed.',
				),
			),
			array( 'debug_capture' => array( 'state' => 'retained' ) )
		);
		self::assertSame( 1, substr_count( $logging_html, 'Capture delete failed.' ) );
		self::assertStringContainsString( 'id="ran-booster-debug-capture-error"', $logging_html );
		self::assertStringContainsString( 'data-feedback-key="debug_capture_failed"', $logging_html );

		// 2. Activity reconcile failure opens the matching running row's disclosure and renders inline.
		$activity_html = $render_base(
			'activity',
			array(
				array(
					'type'     => 'error',
					'code'     => 'ran_booster_deployment_action_unavailable',
					'feedback' => 'deployment_reconcile_failed',
					'data'     => array(
						'action'     => 'reconcile-deployment-worker',
						'attempt_id' => 12,
					),
					'message'  => 'Reconcile failed.',
				),
			),
			array(
				'deployment_activity' => array(
					'mode'        => 'list',
					'unavailable' => false,
					'items'       => array(
						array(
							'id'             => 12,
							'state'          => 'running',
							'correlation_id' => str_repeat( 'b', 32 ),
							'package_type'   => 'plugin',
							'package_slug'   => 'example',
							'source'         => 'manual',
							'requested_ref'  => 'main',
							'created_at'     => '2026-07-26 09:00:00',
						),
					),
				),
			)
		);
		self::assertSame( 1, substr_count( $activity_html, 'Reconcile failed.' ) );
		self::assertStringContainsString( '<details data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure" open>', $activity_html );
		self::assertStringContainsString( 'id="ran-booster-reconcile-worker-error-12"', $activity_html );
		self::assertStringContainsString( 'data-feedback-key="deployment_reconcile_failed"', $activity_html );

		// 3. When the matching control is absent (e.g. attempt no longer running), fallback renders a coded error notice.
		$fallback_html = $render_base(
			'activity',
			array(
				array(
					'type'     => 'error',
					'code'     => 'ran_booster_deployment_action_unavailable',
					'feedback' => 'deployment_reconcile_failed',
					'data'     => array(
						'action'     => 'reconcile-deployment-worker',
						'attempt_id' => 99,
					),
					'message'  => 'Reconcile stale.',
				),
			),
			array(
				'deployment_activity' => array(
					'mode'        => 'list',
					'unavailable' => false,
					'items'       => array(),
				),
			)
		);
		self::assertSame( 1, substr_count( $fallback_html, 'Reconcile stale.' ) );
		self::assertStringContainsString( 'data-feedback-key="deployment_reconcile_failed"', $fallback_html );

		// 4. Activity detail resolve failure routes inline beside Allow retry via the same presenter matcher.
		$detail_attempt = DeploymentAttempt::from_database(
			array(
				'id'                      => 9,
				'correlation_id'          => str_repeat( 'e', 32 ),
				'source'                  => 'manual',
				'operation'               => 'update',
				'package_type'            => 'plugin',
				'package_slug'            => 'example',
				'package_source'          => 'branch',
				'package_source_revision' => 1,
				'release_identity'        => null,
				'provider'                => 'gh',
				'provider_repository_id'  => 'R_example',
				'requested_ref'           => 'main',
				'resolved_ref'            => null,
				'delivery_id'             => null,
				'delivery_digest'         => null,
				'state'                   => 'needs_attention',
				'mutation_started_at'     => '2026-07-26 09:00:00',
				'outcome_code'            => \RAN\Deployment\DeploymentOutcome::CODE_INTERRUPTED,
				'request_json'            => '{"repository":"owner/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
				'created_at'              => '2026-07-26 09:00:00',
				'finished_at'             => '2026-07-26 09:01:00',
				'resolved_at'             => null,
				'resolved_by'             => null,
			)
		);
		$detail_html    = $render_base(
			'activity',
			array(
				array(
					'type'     => 'error',
					'code'     => 'ran_booster_deployment_action_unavailable',
					'feedback' => 'deployment_retry_failed',
					'data'     => array(
						'action'     => 'resolve-needs-attention',
						'attempt_id' => 9,
					),
					'message'  => 'Retry failed.',
				),
			),
			array(
				'deployment_activity' => array(
					'mode'        => 'detail',
					'unavailable' => false,
					'detail'      => $detail_attempt,
				),
			)
		);
		self::assertSame( 1, substr_count( $detail_html, 'Retry failed.' ) );
		self::assertStringContainsString( 'id="ran-booster-resolve-attention-error"', $detail_html );
		self::assertStringContainsString( 'data-feedback-key="deployment_retry_failed"', $detail_html );
	}
}
