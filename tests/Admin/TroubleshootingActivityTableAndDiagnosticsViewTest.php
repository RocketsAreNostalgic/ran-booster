<?php
/**
 * Security, escaping, nonce, URL-encoding, capability, and retained-record view tests for Activity and Diagnostics.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RAN\Deployment\DeploymentAttempt;

/** Security and contract proofs for Activity forms, retained-detail lookup, pagination encoding, and Diagnostics escaping. */
final class TroubleshootingActivityTableAndDiagnosticsViewTest extends TroubleshootingViewTestCase {
	private const BASE_URL = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';

	public function test_addon_screening_unconfirmed_timestamp_and_pagination_url_encoding(): void {
		$pkg_json = '["gh","plugin","example/\\"quoted\\".php"]';
		$html     = self::render_attempts(
			'index',
			array(
				'filter_options' => array( 'packages' => array( array_combine( array( 'value', 'label' ), array( $pkg_json, 'Quoted <Pkg>' ) ) ) ),
				'items'          => array(
					self::json_row( '{"record_source":"activity","activity_record_id":"21","created_at":"2026-11-10 22:51:10","completed_at":"2026-11-10 22:52:00","state":"succeeded","package_type":"site","subject_identity":"site","operation":"addon.report","reason":"addon.source_tables_missing","facts":"{\"addon_slug\":\"wp-pusher-migrator\",\"reason\":\"addon.source_tables_missing\"}"}' ),
					self::json_row( '{"record_source":"activity","activity_record_id":"24","created_at":"2026-11-10 22:51:55","completed_at":"2026-11-11 09:30:00","state":"incomplete","package_type":"site","subject_identity":"site","operation":"addon.report","reason":"unlisted_raw_reason","facts":"{\"addon_slug\":\"Bad <Slug>\"}"}' ),
					self::json_row( '{"record_source":"deployment","state":"failed","package_type":"plugin","package_slug":"hostile-<slug>","subject_identity":"hostile/plugin.php","correlation_id":"corr-1","source":"manual","outcome_code":"interrupted"}' ),
				),
			)
		);
		self::assert_contains_all( $html, array( '<option value="[&quot;gh&quot;,&quot;plugin&quot;,&quot;example/\\&quot;quoted\\&quot;.php&quot;]"', 'Add-on: wp-pusher-migrator', '<dt>Package</dt><dd>hostile-&lt;slug&gt; (plugin)</dd>', '2026-11-10 22:52:00' ) );
		self::assert_omits_all( $html, array( 'Bad &lt;Slug&gt;', 'Bad <Slug>', 'hostile-<slug>', '2026-11-11 09:30:00' ) );

		$filters = array(
			'filter_state' => array_combine( array( 'provider', 'package' ), array( 'gh', '["gh","plugin","example/a&b=1?x#quote\\".php"]' ) ),
			'unavailable'  => false,
		);
		$next    = self::render_attempts(
			'index',
			$filters + array(
				'items'       => array( array_combine( array( 'record_source', 'state' ), array( 'activity', 'succeeded' ) ) ),
				'has_cursor'  => true,
				'next_cursor' => 'v1|fingerprint|2026-10-12 17:00:00|activity|7',
			)
		);
		$latest  = self::render_attempts(
			'index',
			$filters + array(
				'items'      => array(),
				'has_cursor' => true,
			)
		);
		$url     = 'page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;activity_provider=gh&amp;activity_package=%5B%22gh%22%2C%22plugin%22%2C%22example%2Fa%26b%3D1%3Fx%23quote%5C%22.php%22%5D';
		self::assertStringContainsString( $url . '&amp;before=v1%7Cfingerprint%7C2026-10-12%2017%3A00%3A00%7Cactivity%7C7', $next );
		self::assert_contains_all(
			$next,
			array(
				'id="ran-booster-activity-list"',
				'id="ran-booster-activity-load-older-wrap"',
				'<div id="ran-booster-activity-runner-slot" hidden></div>',
				'hx-get="admin.php?' . $url . '&amp;before=v1%7Cfingerprint%7C2026-10-12%2017%3A00%3A00%7Cactivity%7C7"',
				'hx-target="#ran-booster-activity-load-older-wrap"',
				'hx-swap="outerHTML show:none"',
				'hx-sync="this:drop"',
				'href="https://example.test/wp-admin/admin.php?' . $url . '&amp;before=v1%7Cfingerprint%7C2026-10-12%2017%3A00%3A00%7Cactivity%7C7">View older activity</a>',
			)
		);
		self::assertStringContainsString( $url . '">View latest activity</a>', $latest );
		self::assertStringNotContainsString( '&amp;before=', $latest );
	}

	public function test_activity_older_fragment_emits_oob_rows_exhausted_state_and_fails_closed(): void {
		$render_fragment = static fn ( array $deployment_activity ): string => trim( self::render_attempts( 'index', $deployment_activity, true ) );

		$next_cursor = 'v1|fingerprint|2026-10-12 16:00:00|activity|50';
		$page_html   = $render_fragment(
			array(
				'has_cursor'  => true,
				'next_cursor' => $next_cursor,
				'unavailable' => false,
				'items'       => array(
					self::json_row( '{"record_source":"activity","activity_record_id":"26","created_at":"2026-11-10 22:00:00","state":"queued","package_type":"site","subject_identity":"site","operation":"diagnostics.<xss>"}' ),
				),
			)
		);
		self::assert_contains_all(
			$page_html,
			array(
				'<table hx-swap-oob="beforeend:#ran-booster-activity-list">',
				'data-ran-booster-activity-row="26"',
				'Diagnostics &lt;xss&gt;',
				'<div id="ran-booster-activity-runner-slot" hx-swap-oob="true">',
				'data-ran-booster-activity-runner',
				'id="ran-booster-activity-load-older-wrap"',
				'hx-get="admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=activity&amp;before=v1%7Cfingerprint%7C2026-10-12%2016%3A00%3A00%7Cactivity%7C50"',
			)
		);
		self::assertStringNotContainsString( '<xss>', $page_html );

		$final_html = $render_fragment(
			array(
				'has_cursor'  => true,
				'next_cursor' => null,
				'unavailable' => false,
				'items'       => array(
					self::json_row( '{"record_source":"activity","activity_record_id":"51","created_at":"2026-11-10 21:00:00","state":"succeeded","package_type":"site","subject_identity":"site","operation":"diagnostics.run"}' ),
				),
			)
		);
		self::assert_contains_all( $final_html, array( '<table hx-swap-oob="beforeend:#ran-booster-activity-list">', 'data-ran-booster-activity-row="51"', 'id="ran-booster-activity-load-older-wrap"' ) );
		self::assert_omits_all( $final_html, array( 'data-ran-booster-activity-load-older=', 'data-ran-booster-activity-exhausted' ) );

		$exhausted_html = $render_fragment(
			array(
				'has_cursor'  => true,
				'next_cursor' => null,
				'unavailable' => false,
				'items'       => array(),
			)
		);
		self::assert_contains_all( $exhausted_html, array( 'id="ran-booster-activity-load-older-wrap"', 'data-ran-booster-activity-exhausted', 'tabindex="-1"', 'No older activity is available.' ) );
		self::assertStringNotContainsString( 'hx-swap-oob', $exhausted_html );

		// Dashboard::render_activity_older_fragment() fails closed on unavailable storage (503) and invalid/missing cursor (422).
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve isolated request fixture.
		$prev_get       = $_GET;
		$prev_opts      = $GLOBALS['ran_booster_activity_options'] ?? null;
		$make_dashboard = function ( ?\RAN\Admin\DeploymentAdminPresenter $presenter ): \RAN\Dashboard {
			$secrets = $this->createStub( \RAN\Secrets\SecretsFile::class );
			return new \RAN\Dashboard(
				$this->createStub( \RAN\Storage\Database::class ),
				$this->createStub( \RAN\Storage\PluginRepository::class ),
				$this->createStub( \RAN\Booster::class ),
				$this->createStub( \RAN\Storage\ThemeRepository::class ),
				new \RAN\Admin\ProviderSettingsPresenter( new \RAN\RepositoryProvider\ProviderRegistry(), $secrets, new \RAN\Storage\CredentialUsageReader() ),
				new \RAN\Troubleshooting\TroubleshootingService( new \RAN\Troubleshooting\LocalTroubleshootingService( $secrets ), new \RAN\RepositoryProvider\ProviderRegistry() ),
				deployment_admin: $presenter
			);
		};

		try {
			// Unavailable storage (no attempts repository) fails closed with 503.
			$_GET = array();
			self::assertSame(
				array(
					'status' => 503,
					'html'   => '',
				),
				$make_dashboard( new \RAN\Admin\DeploymentAdminPresenter() )->render_activity_older_fragment()
			);

			$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$attempts                                = new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts' );

			// Missing cursor fails closed with 422.
			$db_missing               = new \RAN\Tests\Activity\ActivityConnection();
			$db_missing->read_results = array( array(), array(), array() );
			$_GET                     = array();
			self::assertSame(
				array(
					'status' => 422,
					'html'   => '',
				),
				$make_dashboard( new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db_missing ) ) )->render_activity_older_fragment()
			);

			// Valid cursor with empty older page returns 200 and exhausted marker.
			$empty_filter_key       = hash( 'sha256', '' );
			$db_empty               = new \RAN\Tests\Activity\ActivityConnection();
			$db_empty->read_results = array( array(), array(), array() );
			$_GET                   = array( 'before' => 'v1|' . $empty_filter_key . '|2026-10-12 17:00:00|activity|25' );
			$ok                     = $make_dashboard( new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db_empty ) ) )->render_activity_older_fragment();
			self::assertSame( 200, $ok['status'] );
			self::assertStringContainsString( 'data-ran-booster-activity-exhausted', $ok['html'] );
		} finally {
			$_GET = $prev_get;
			unset( $GLOBALS['ran_booster_activity_options'] );
			if ( null !== $prev_opts ) {
				$GLOBALS['ran_booster_activity_options'] = $prev_opts;
			}
		}
	}

	public function test_troubleshooting_sub_tabs_swap_panel_region_without_replacing_page_header(): void {
		$html = self::render_troubleshooting( 'installation', array( 'providers' => array() ) );
		self::assert_contains_all(
			$html,
			array(
				'id="ran-booster-troubleshooting-diagnostics-region"',
				'id="ran-booster-troubleshooting-panel-region"',
				'aria-label="Troubleshooting views"',
				'aria-current="page"',
				'hx-boost="true"',
				'hx-target="#ran-booster-troubleshooting-panel-region"',
				'hx-select="#ran-booster-troubleshooting-panel-region"',
				'hx-swap="outerHTML transition:false show:none"',
				'hx-push-url="true"',
				'hx-history="false"',
				'hx-sync="#ran-booster-troubleshooting-panel-region:replace"',
				'hx-get="admin.php?page=ran-booster&amp;tab=troubleshooting&amp;panel=diagnostics"',
				'data-ran-booster-provider-task-progress',
				'data-ran-booster-provider-task-error',
			)
		);
		$header_pos = strpos( $html, 'class="ran-booster-identity-header"' );
		$panel_pos  = strpos( $html, 'id="ran-booster-troubleshooting-panel-region"' );
		self::assertIsInt( $header_pos );
		self::assertIsInt( $panel_pos );
		self::assertLessThan( $panel_pos, $header_pos, 'PageHeader must remain outside the HTMX sub-tab swap target.' );
	}

	public function test_activity_id_filter_renders_accessible_input_auto_expands_single_match_and_shows_pruned_empty_state(): void {
		$activity_id = str_repeat( 'd', 32 );
		$matched     = self::render_attempts(
			'index',
			array(
				'filter_state' => array(
					'provider'    => '',
					'package'     => '',
					'activity_id' => $activity_id,
				),
				'items'        => array(
					self::json_row( '{"record_source":"activity","activity_record_id":"77","created_at":"2026-12-20 11:00:00","completed_at":"2026-12-20 11:00:02","state":"failed","provider":"gh","provider_label":"GitHub","package_type":"plugin","package_slug":"demo/demo.php","subject_identity":"demo/demo.php","operation":"release.check","reason":"provider_failed","correlation":"' . $activity_id . '"}' ),
				),
				'unavailable'  => false,
			)
		);
		self::assert_contains_all(
			$matched,
			array(
				'<label class="screen-reader-text" for="ran-booster-activity-id">Activity ID</label>',
				'id="ran-booster-activity-id"',
				'name="activity_id"',
				'value="' . $activity_id . '"',
				'data-ran-booster-activity-id="' . $activity_id . '"',
				'ran-booster-package-list-filters__clear',
				'ran-booster-attempt-row--matched',
				'data-ran-booster-activity-matched="1"',
				'<details data-ran-booster-ui-disclosure-fallback class="ran-booster-disclosure" open>',
			)
		);

		$missing = self::render_attempts(
			'index',
			array(
				'filter_state' => array(
					'provider'    => '',
					'package'     => '',
					'activity_id' => $activity_id,
				),
				'items'        => array(),
				'unavailable'  => false,
			)
		);
		self::assert_contains_all(
			$missing,
			array(
				'No retained activity matches that Activity ID.',
				'ran-booster-package-list-filters__clear',
			)
		);
	}

	public function test_activity_runner_and_resolution_forms_require_nonces_and_explicit_confirmation(): void {
		$index = self::render_attempts(
			'index',
			array(
				'items'       => array( array( 'state' => 'queued' ) ),
				'unavailable' => false,
			)
		);
		self::assert_contains_all( $index, array( '<div id="ran-booster-activity-runner-slot">', 'name="_wpnonce"', 'name="ran_booster[action]" value="request-deployment-runner"' ) );

		$attempt = DeploymentAttempt::from_database(
			array_replace(
				self::json_row( '{"id":7,"source":"webhook","operation":"update","package_type":"theme","package_slug":"example-theme","package_source":"branch","package_source_revision":2,"provider":"gh","provider_repository_id":"repository-7","requested_ref":"main","resolved_ref":null,"delivery_id":"delivery-7","state":"needs_attention","mutation_started_at":"2026-07-23 06:00:00","outcome_code":"interrupted","request_json":"{\"repository\":\"org/example-theme\",\"credential_id\":null,\"private\":false,\"configured_branch\":\"main\",\"package_slug\":\"example-theme\",\"subdirectory\":null,\"deployment_policy\":\"automatic\",\"initiating_user_id\":null,\"maximum_artifact_bytes\":52428800}","created_at":"2026-07-23 06:00:00","finished_at":"2026-07-23 06:00:01","resolved_at":null,"resolved_by":null}' ),
				array(
					'correlation_id'  => str_repeat( 'b', 32 ),
					'delivery_digest' => str_repeat( 'c', 64 ),
				)
			)
		);
		$detail  = self::render_attempts(
			'detail',
			array(
				'detail'      => $attempt,
				'unavailable' => false,
			)
		);
		self::assert_contains_all(
			$detail,
			array(
				'name="_wpnonce" value="ran-booster-resolve-needs-attention"',
				'name="ran_booster[action]" value="resolve-needs-attention"',
				'name="ran_booster[attempt_id]" value="7"',
				'name="ran_booster[correlation_id]" value="' . str_repeat( 'b', 32 ) . '"',
				'name="ran_booster[confirm_reviewed]" value="1" required',
				'tab=documentation#ran-booster-deployment-recovery',
			)
		);

		$prev_caps                                = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		try {
			$denied_detail = self::render_attempts(
				'detail',
				array(
					'detail'      => $attempt,
					'unavailable' => false,
				)
			);
			self::assertStringNotContainsString( 'tab=documentation#ran-booster-deployment-recovery', $denied_detail );
		} finally {
			unset( $GLOBALS['ran_booster_test_capabilities'] );
			if ( null !== $prev_caps ) {
				$GLOBALS['ran_booster_test_capabilities'] = $prev_caps;
			}
		}
	}

	/** @return iterable<string, array{string, array<string, array<string, string>>, bool, ?array<string, bool>, bool, list<string>, list<string>}> */
	public static function incident_guidance_provider(): iterable {
		yield 'plugin with caps' => array(
			'releases_plugin',
			array( 'plugin' => array( 'release-plugin/release-plugin.php' => 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=release-plugin%2Frelease-plugin.php' ) ),
			false,
			null,
			true,
			array( 'href="https://example.test/wp-admin/plugins.php"', 'page=ran-booster-plugins&amp;package=release-plugin%2Frelease-plugin.php' ),
			array( 'resolve-needs-attention' ),
		);
		yield 'multisite theme' => array( 'multisite_theme', array(), true, null, true, array( 'href="https://example.test/wp-admin/network/themes.php"' ), array( 'Open theme settings', 'resolve-needs-attention' ) );
		yield 'lacking activate_plugins' => array( 'releases_plugin', array(), false, array( 'activate_plugins' => false ), true, array( 'No Booster retry hold' ), array( 'plugins.php', 'ran-wp-ui-notice__actions' ) );
		yield 'non-incident rows' => array( 'non_incidents', array(), false, null, false, array(), array( 'No Booster retry hold' ) );
	}

	/**
	 * @param array<string, array<string, string>> $settings_urls
	 * @param ?array<string, bool>                 $capabilities
	 * @param list<string>                         $expected
	 * @param list<string>                         $forbidden
	 */
	#[DataProvider( 'incident_guidance_provider' )]
	public function test_activity_inline_disclosure_gates_incident_guidance_by_capability_and_multisite( string $scenario, array $settings_urls, bool $multisite, ?array $capabilities, bool $expect_guidance, array $expected, array $forbidden ): void {
		require_once dirname( __DIR__ ) . '/Activity/InMemoryActivityConnection.php';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve isolated request fixture.
		$prev_get  = $_GET;
		$prev_opts = $GLOBALS['ran_booster_activity_options'] ?? null;
		$prev_ms   = $GLOBALS['ran_booster_package_view_multisite'] ?? null;
		$prev_caps = $GLOBALS['ran_booster_test_capabilities'] ?? null;
		try {
			$_GET                                    = array();
			$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
			if ( null !== $capabilities ) {
				$GLOBALS['ran_booster_test_capabilities'] = $capabilities;
			}
			$writer = new \RAN\Tests\Activity\InMemoryActivityConnection();
			$store  = new \RAN\Activity\ActivityStore( $writer );
			$write  = static fn ( string $op, string $type, string $id ): ?int => $store->begin(
				'gh',
				new \RAN\Activity\ActivityRequest( $op, null, $type, $id ),
				array_combine( array( 'subject_type', 'subject_identity', 'adoption_token', 'context', 'purpose', 'provenance', 'actor' ), array( $type, $id, null, '', null, 'core', 1 ) )
			);
			if ( 'non_incidents' === $scenario ) {
				$store->complete( $write( 'package.update', 'plugin', 'ok/ok.php' ), 'succeeded', 'release_updated', 'Installed.' );
				$rows   = $writer->rows;
				$rows[] = array_replace( $rows[0], array_combine( array( 'id', 'operation', 'status', 'facts' ), array( 99, 'update', 'incomplete', '{"deployment_attempt_id":7,"deployment_state":"needs_attention","deployment_outcome":"interrupted"}' ) ) );
			} else {
				$type = 'multisite_theme' === $scenario ? 'theme' : 'plugin';
				$id   = $write( 'package.update', $type, 'theme' === $type ? 'release-theme' : 'release-plugin/release-plugin.php' );
				$store->needs_attention( $id, 'release_update.unconfirmed', 'Published release update could not be confirmed.' );
				$rows = $writer->rows;
				if ( 'multisite_theme' === $scenario ) {
					$rows[0]['status'] = 'needs_attention';
				}
			}
			$db                                = new \RAN\Tests\Activity\ActivityConnection();
			$db->read_results                  = array( array(), array(), array_map( static fn ( array $r ): object => (object) $r, $rows ) );
			$attempts                          = new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts' );
			$activity                          = ( new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) ) )->activity();
			$activity['package_settings_urls'] = $settings_urls;
			$html                              = self::render_attempts( 'index', $activity );

			self::assertSame( $expect_guidance, str_contains( $html, 'data-ran-booster-activity-incident-guidance' ) );
			self::assert_contains_all( $html, $expected );
			self::assert_omits_all( $html, $forbidden );
		} finally {
			$_GET = $prev_get;
			unset( $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_package_view_multisite'], $GLOBALS['ran_booster_test_capabilities'] );
			if ( null !== $prev_opts ) {
				$GLOBALS['ran_booster_activity_options'] = $prev_opts;
			}
			if ( null !== $prev_ms ) {
				$GLOBALS['ran_booster_package_view_multisite'] = $prev_ms;
			}
			if ( null !== $prev_caps ) {
				$GLOBALS['ran_booster_test_capabilities'] = $prev_caps;
			}
		}
	}

	public function test_activity_detail_renders_retained_activity_and_refuses_mismatch(): void {
		require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
		require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Preserve isolated request fixture.
		$prev_get  = $_GET;
		$prev_opts = $GLOBALS['ran_booster_activity_options'] ?? null;
		$reference = str_repeat( 'c', 32 );
		$attempts  = new \RAN\Deployment\DeploymentAttemptRepository( new \RAN\Tests\Deployment\AttemptRepositoryDatabase(), 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( \RAN\Storage\Database::class ) );
		$db        = new \RAN\Tests\Activity\ActivityConnection();
		$presenter = new \RAN\Admin\DeploymentAdminPresenter( attempts: $attempts, activity_store: new \RAN\Activity\ActivityStore( $db ) );
		$retained  = (object) array_replace(
			self::json_row( '{"id":51,"sort_at":"2026-09-01 10:00:05","started_at":"2026-09-01 10:00:00","completed_at":"2026-09-01 10:00:05","provider":"gh","subject_type":"plugin","subject_identity":"pruned-plugin/pruned-plugin.php","adoption_token":"gh:R_pruned:00000000-0000-4000-8000-000000000001","context":"","operation":"update","purpose":null,"provenance":"core","actor":0,"status":"failed","stage":"completed","reason":"provider_credential_rejected","message":"","remediation":"","effect":"none","facts":"{\"deployment_attempt_id\":88,\"deployment_package_slug\":\"pruned-plugin\",\"deployment_source\":\"webhook\",\"deployment_state\":\"failed\",\"deployment_outcome\":\"provider_credential_rejected\"}"}' ),
			array(
				'correlation' => $reference,
				'context_key' => hash( 'sha256', "plugin\0pruned-plugin/pruned-plugin.php\0gh:R_pruned:00000000-0000-4000-8000-000000000001\0" ),
			)
		);

		try {
			$GLOBALS['ran_booster_activity_options'] = array( \RAN\Activity\ActivityStore::VERSION_OPTION => \RAN\Activity\ActivityStore::SCHEMA_VERSION );
			$_GET                                    = array_combine( array( 'attempt', 'reference' ), array( '88', $reference ) );
			$db->read_results                        = array( array( $retained ) );
			$ok                                      = self::render_attempts( 'detail', $presenter->activity() );
			self::assertStringContainsString( $reference, $ok );
			self::assert_omits_all( $ok, array( 'ran-booster-resolve-needs-attention', 'ran-booster-reconcile-deployment-worker' ) );

			$_GET['attempt']  = '89';
			$db->read_results = array( array( $retained ) );
			$mismatch         = $presenter->activity();
			self::assertArrayNotHasKey( 'detail_record', $mismatch );
			self::assertStringContainsString( 'That deployment record was not found.', self::render_attempts( 'detail', $mismatch ) );

			$_GET['attempt']  = '88';
			$db->read_results = array( false );
			$unavail          = $presenter->activity();
			self::assertTrue( $unavail['unavailable'] );
			self::assertStringContainsString( 'Deployment activity is temporarily unavailable.', self::render_attempts( 'detail', $unavail ) );
		} finally {
			$_GET = $prev_get;
			unset( $GLOBALS['ran_booster_activity_options'] );
			if ( null !== $prev_opts ) {
				$GLOBALS['ran_booster_activity_options'] = $prev_opts;
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_diagnostics_enforces_nonce_escaping_json_round_trip_zero_providers_and_htmx_autofocus(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Deterministic frozen JSON fixture.
		$report_json = json_encode(
			array(
				'schema_version' => 2,
				'sections'       => array( 'environment' => array( 'data' => array( 'example' => '<tag> & \"quoted\"' ) ) ),
			),
			JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR
		);
		$canary      = '<img src=x onerror=alert(1)>';
		$bad_key     = 'gh" onclick="alert(1)';
		$diag_html   = self::render_troubleshooting(
			'diagnostics',
			array(
				'providers'         => array_combine( array( $bad_key, 'bb' ), array( $canary, 'Bitbucket' ) ),
				'credentials'       => array_combine(
					array( $bad_key, 'bb' ),
					array(
						array( array_combine( array( 'id', 'label' ), array( $canary, $canary ) ) ),
						array( array_combine( array( 'id', 'label' ), array( 'bb-cred', 'Bitbucket private' ) ) ),
					)
				),
				'selected_provider' => $bad_key,
				'credential_id'     => $canary,
				'repository'        => $canary,
				'ran'               => true,
				'report'            => $canary,
				'results'           => array( array_combine( array( 'status', 'code', 'message', 'remediation' ), array( 'pass', $canary, $canary, $canary ) ) ),
			)
		);
		self::assert_contains_all(
			$diag_html,
			array(
				'name="_wpnonce" value="ran-booster-run-troubleshooting"',
				'<option value="&lt;img src=x onerror=alert(1)&gt;" data-provider="gh&quot; onclick=&quot;alert(1)"',
			)
		);
		self::assert_omits_all( $diag_html, array( $canary, '<img' ) );

		$report_html = self::render_troubleshooting(
			'support-report',
			array_combine( array( 'report', 'report_generated', 'report_filename' ), array( $report_json, true, 'ran-booster-support-20261031-120000.json' ) )
		);
		self::assertSame( 1, preg_match( '/<textarea[^>]*readonly[^>]*>(.*?)<\/textarea>/s', $report_html, $matches ) );
		self::assertSame( $report_json, html_entity_decode( (string) ( $matches[1] ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		$zero = self::render_troubleshooting( 'diagnostics', self::json_row( '{"providers":[],"credentials":[],"ran":false,"results":[]}' ) );
		self::assertStringContainsString( 'data-ran-booster-diagnostics-no-providers', $zero );
		self::assertStringNotContainsString( '<form', $zero );

		$val_data = self::json_row( '{"providers":{"gh":"GitHub","bb":"Bitbucket"},"credentials":[],"selected_provider":"","validation_error":"Choose a Git provider."}' );
		unset( $_SERVER['HTTP_HX_REQUEST'] );
		self::assertMatchesRegularExpression( '/<select[^>]*id="ran-booster-troubleshooting-provider"[^>]*aria-invalid="true"[^>]*autofocus/', self::render_troubleshooting( 'diagnostics', $val_data ) );
		$_SERVER['HTTP_HX_REQUEST'] = 'true';
		try {
			$htmx = self::render_troubleshooting( 'diagnostics', $val_data );
			self::assertStringContainsString( 'aria-invalid="true"', $htmx );
			self::assertStringNotContainsString( 'autofocus', $htmx );
		} finally {
			unset( $_SERVER['HTTP_HX_REQUEST'] );
		}
	}

	/** @return array<string, mixed> */
	private static function json_row( string $json ): array {
		$decoded = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/** @param array<string, mixed> $deployment_activity */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Consumed by required view template.
	private static function render_attempts( string $view, array $deployment_activity, bool $activity_fragment = false ): string {
		$troubleshooting_base = self::BASE_URL;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/' . $view . '.php';
		return (string) ob_get_clean();
	}

	/** @param array<string, mixed> $troubleshooting */
	// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassAfterLastUsed -- Consumed by required view template.
	private static function render_troubleshooting( string $troubleshooting_panel, array $troubleshooting ): string {
		self::assertNotSame( '', $troubleshooting_panel );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/troubleshooting.php';
		return (string) ob_get_clean();
	}
}
