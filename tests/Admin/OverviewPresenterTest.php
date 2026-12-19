<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use RAN\Admin\OnboardingPresenter;
use RAN\Activity\ActivityStore;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Deployment\DeploymentPolicy;
use RAN\Plugin;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Theme;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';

/** Contracts for OnboardingPresenter Overview inventory, Recent Activity, and attention payloads. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OverviewPresenterTest extends TestCase {
	public function test_inventory_counts_managed_packages_including_disabled(): void {
		$plugin = new Plugin();
		$plugin->set_deployment_policy( DeploymentPolicy::DISABLED );
		$theme   = new Theme();
		$plugins = $this->plugins( array( $plugin ) );
		$themes  = $this->themes( array( $theme ) );
		$result  = $this->present( $plugins, $themes );
		self::assertSame(
			array(
				'plugins'    => 1,
				'themes'     => 1,
				'complete'   => true,
				'indicators' => array(
					array(
						'key'      => 'source',
						'label'    => 'Update source',
						'segments' => array(
							array(
								'key'   => 'branch',
								'label' => 'Branch',
								'tone'  => 'source-branch',
								'count' => 2,
							),
						),
					),
					array(
						'key'      => 'updates',
						'label'    => 'Updates',
						'segments' => array(
							array(
								'key'   => 'manual',
								'label' => 'Manual',
								'tone'  => 'pending',
								'count' => 1,
							),
							array(
								'key'   => 'disabled',
								'label' => 'Disabled',
								'tone'  => 'muted',
								'count' => 1,
							),
						),
					),
					array(
						'key'      => 'wordpress',
						'label'    => 'WordPress',
						'segments' => array(
							array(
								'key'   => 'inactive',
								'label' => 'Inactive',
								'tone'  => 'muted',
								'count' => 2,
							),
						),
					),
				),
			),
			$result['inventory']
		);
		self::assertSame( 1, $GLOBALS['ran_booster_overview_plugin_calls'] );
		self::assertSame( 1, $GLOBALS['ran_booster_overview_theme_calls'] );
		self::assertSame(
			array(
				'available' => false,
				'records'   => array(),
			),
			$result['activity']
		);
		self::assertSame( array( 'ready' => true ), $result['storage_summary'] );
	}

	public function test_partial_failure_does_not_claim_zero_or_complete(): void {
		$plugins = $this->plugins( null );
		$themes  = $this->themes( array( new Theme() ) );
		$result  = $this->present( $plugins, $themes );
		self::assertSame(
			array(
				'plugins'    => null,
				'themes'     => 1,
				'complete'   => false,
				'indicators' => null,
			),
			$result['inventory']
		);
		self::assertSame( 1, $GLOBALS['ran_booster_overview_plugin_calls'] );
		self::assertSame( 1, $GLOBALS['ran_booster_overview_theme_calls'] );
	}

	public function test_empty_and_explicit_choices_are_read_on_each_request(): void {
		$plugins = $this->plugins( array() );
		$themes  = $this->themes( array() );
		unset( $GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] );
		self::assertSame( 'dashboard', $this->present( $plugins, $themes )['view'] );
		foreach ( array( '', 'invalid', array(), 'dashboard', 'onboarding', 'dashboard' ) as $choice ) {
			$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = $choice;
			self::assertSame( 'onboarding' === $choice ? 'onboarding' : 'dashboard', $this->present( $plugins, $themes )['view'] );
		}
		unset( $GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] );
	}

	public function test_automatic_presentation_tracks_managed_inventory_and_explicit_choices_win(): void {
		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'automatic';
		self::assertSame( 'onboarding', $this->present( $this->plugins( array() ), $this->themes( array() ) )['view'] );
		self::assertSame( 'dashboard', $this->present( $this->plugins( array( new Plugin() ) ), $this->themes( array() ) )['view'] );
		self::assertSame( 'dashboard', $this->present( $this->plugins( array() ), $this->themes( array( new Theme() ) ) )['view'] );
		self::assertSame( 'dashboard', $this->present( $this->plugins( null ), $this->themes( array() ) )['view'] );
		self::assertSame( 'dashboard', $this->present( $this->plugins( null ), $this->themes( array( new Theme() ) ) )['view'] );

		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'onboarding';
		self::assertSame( 'onboarding', $this->present( $this->plugins( array( new Plugin() ) ), $this->themes( array() ) )['view'] );
		$GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ] = 'dashboard';
		self::assertSame( 'dashboard', $this->present( $this->plugins( array() ), $this->themes( array() ) )['view'] );
	}

	public function test_provider_facts_are_scoped_to_provider_tabs_without_inventing_admission(): void {
		$tabs = array();
		foreach ( array( 'portability', 'documentation', 'troubleshooting', 'gh', 'bb', 'unknown' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => strtoupper( $key ),
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => in_array( $key, array( 'gh', 'bb', 'unknown' ), true ),
			);
		}
		foreach ( array( 'GitHub is unavailable because Alpha could not load.', null ) as $message ) {
			$result = ( new OnboardingPresenter() )->build_overview(
				$tabs,
				'/install',
				'/theme',
				$this->plugins( array() ),
				$this->themes( array() ),
				null,
				null,
				array(
					'gh'     => array(
						'admitted' => false,
						'message'  => $message,
					),
					'bb'     => array(
						'admitted' => true,
						'message'  => null,
					),
					'hidden' => array(
						'admitted' => true,
						'message'  => null,
					),
				)
			);
			self::assertSame(
				array(
					array(
						'code'        => 'gh',
						'label'       => 'GH',
						'url'         => '/gh',
						'admitted'    => false,
						'message'     => $message,
						'source_kind' => null,
						'source_name' => null,
					),
					array(
						'code'        => 'bb',
						'label'       => 'BB',
						'url'         => '/bb',
						'admitted'    => true,
						'message'     => null,
						'source_kind' => null,
						'source_name' => null,
					),
					array(
						'code'        => 'unknown',
						'label'       => 'UNKNOWN',
						'url'         => '/unknown',
						'admitted'    => null,
						'message'     => null,
						'source_kind' => null,
						'source_name' => null,
					),
				),
				$result['provider_summaries']
			);
			self::assertCount( 3, $result['provider_links'] );
		}
	}

	public function test_activity_projects_only_safe_fields_and_distinguishes_empty_from_unavailable(): void {
		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$connection->read_results                = array(
			array(
				(object) array(
					'operation' => 'release.check',
					'status'    => 'succeeded',
					'sort_at'   => '2026-10-30 12:00:00',
					'facts'     => 'secret',
					'message'   => 'secret',
				),
			),
		);
		$result                                  = $this->present( $this->plugins( array() ), $this->themes( array() ), $activity );
		self::assertSame(
			array(
				'available' => true,
				'records'   => array(
					array(
						'operation'       => 'release.check',
						'operation_label' => 'Check releases',
						'package_name'    => null,
						'package_url'     => null,
						'status'          => 'succeeded',
						'sort_at'         => '2026-10-30 12:00:00',
						'time'            => 'October 30, 2026 12:00 pm',
						'time_datetime'   => '2026-10-30T12:00:00Z',
					),
				),
			),
			$result['activity']
		);
		self::assertCount( 1, $connection->queries );
		self::assertStringContainsString( 'LIMIT 5', $connection->queries[0] );
		self::assertSame(
			array(
				'available' => true,
				'records'   => array(),
			),
			$this->present( $this->plugins( array() ), $this->themes( array() ), $activity )['activity']
		);
		$GLOBALS['ran_booster_activity_options'] = array();
		self::assertSame(
			array(
				'available' => false,
				'records'   => array(),
			),
			$this->present( $this->plugins( array() ), $this->themes( array() ), $activity )['activity']
		);
	}

	public function test_recent_activity_resolves_package_names_links_operation_labels_and_site_timezone(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_storage_test_options']['date_format'] = 'M j, Y';
		$GLOBALS['ran_booster_storage_test_options']['time_format'] = 'H:i';
		$GLOBALS['ran_booster_test_timezone']                       = new \DateTimeZone( 'America/New_York' );
		$GLOBALS['ran_booster_package_view_multisite']              = true;
		$fields                   = array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' ) + array(
			'Name'    => 'Booster Demo',
			'Network' => false,
		);
		$plugin                   = Plugin::from_wp_array( 'booster-demo/booster-demo.php', $fields );
		$connection->read_results = array(
			array(
				(object) array(
					'operation'        => 'update',
					'subject_type'     => 'plugin',
					'subject_identity' => 'booster-demo/booster-demo.php',
					'status'           => 'succeeded',
					'sort_at'          => '2026-12-07 00:15:36',
				),
				(object) array(
					'operation'        => 'credential.validate',
					'subject_type'     => 'provider',
					'subject_identity' => 'gh',
					'status'           => 'failed',
					'sort_at'          => '2026-12-06 18:00:00',
				),
				(object) array(
					'operation'        => 'branch.check',
					'subject_type'     => 'theme',
					'subject_identity' => 'removed-theme',
					'status'           => 'succeeded',
					'sort_at'          => '2026-12-06 15:30:00',
				),
			),
		);
		try {
			$records = $this->present( $this->plugins( array( $plugin ) ), $this->themes( array() ), new ActivityStore( $connection ) )['activity']['records'];

			self::assertCount( 3, $records );
			self::assertSame( 'Update', $records[0]['operation_label'] );
			self::assertSame( 'Booster Demo', $records[0]['package_name'] );
			self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&package=booster-demo/booster-demo.php', $records[0]['package_url'] );
			self::assertSame( 'Dec 6, 2026 19:15', $records[0]['time'] );
			self::assertSame( '2026-12-07T00:15:36Z', $records[0]['time_datetime'] );

			self::assertSame( 'Validate credential', $records[1]['operation_label'] );
			self::assertNull( $records[1]['package_name'] );
			self::assertNull( $records[1]['package_url'] );
			self::assertSame( 'Dec 6, 2026 13:00', $records[1]['time'] );
			self::assertSame( '2026-12-06T18:00:00Z', $records[1]['time_datetime'] );

			self::assertSame( 'Check branch', $records[2]['operation_label'] );
			self::assertSame( 'removed-theme', $records[2]['package_name'] );
			self::assertNull( $records[2]['package_url'] );

			self::assertSame( 'Deploy', OnboardingPresenter::operation_label( 'branch.deploy' ) );
			self::assertSame( 'Deploy', OnboardingPresenter::operation_label( 'webhook.deploy' ) );
			self::assertSame( 'Update', OnboardingPresenter::operation_label( 'package.update' ) );
			self::assertSame( 'Configure webhook', OnboardingPresenter::operation_label( 'webhook.upsert' ) );
			self::assertSame( 'Check webhook', OnboardingPresenter::operation_label( 'webhook.check' ) );
			self::assertSame( 'Ping webhook', OnboardingPresenter::operation_label( 'webhook.ping' ) );
			self::assertSame( 'Remove webhook', OnboardingPresenter::operation_label( 'webhook.remove' ) );
			self::assertSame( 'Custom sync step', OnboardingPresenter::operation_label( 'custom.sync_step' ) );
		} finally {
			unset(
				$GLOBALS['ran_booster_storage_test_options']['date_format'],
				$GLOBALS['ran_booster_storage_test_options']['time_format'],
				$GLOBALS['ran_booster_test_timezone'],
				$GLOBALS['ran_booster_package_view_multisite']
			);
		}
	}

	public function test_recent_activity_distinguishes_addon_failure_reports_and_fails_closed_on_invalid_fields(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$connection->read_results                = array(
			array(
				(object) array(
					'operation'        => 'addon.report',
					'subject_type'     => 'site',
					'subject_identity' => 'site',
					'status'           => 'failed',
					'reason'           => 'addon.source_tables_missing',
					'facts'            => '{"addon_slug":"wp-pusher-migrator","reason":"addon.source_tables_missing"}',
					'sort_at'          => '2026-12-07 10:15:10',
				),
				(object) array(
					'operation'        => 'addon.report',
					'subject_type'     => 'site',
					'subject_identity' => 'site',
					'status'           => 'failed',
					'reason'           => 'addon.source_read_failed',
					'facts'            => '{"addon_slug":"wp-pusher-migrator","error_code":1146,"reason":"addon.source_read_failed"}',
					'sort_at'          => '2026-12-07 10:15:42',
				),
				(object) array(
					'operation'        => 'addon.report',
					'subject_type'     => 'site',
					'subject_identity' => 'site',
					'status'           => 'failed',
					'reason'           => 'addon.source_tables_missing',
					'facts'            => '{"addon_slug":"other-first-party-addon","reason":"addon.source_tables_missing"}',
					'sort_at'          => '2026-12-07 10:15:50',
				),
				(object) array(
					'operation'        => 'addon.report',
					'subject_type'     => 'site',
					'subject_identity' => 'site',
					'status'           => 'failed',
					'reason'           => 'unrecognized_raw_reason',
					'facts'            => '{"addon_slug":"Bad <Slug>"}',
					'sort_at'          => '2026-12-07 10:15:55',
				),
			),
		);

		$records = $this->present( $this->plugins( array() ), $this->themes( array() ), new ActivityStore( $connection ) )['activity']['records'];

		self::assertCount( 4, $records );
		self::assertSame( 'wp-pusher-migrator', $records[0]['package_name'] );
		self::assertNull( $records[0]['package_url'] );
		self::assertSame( 'Add-on report: The add-on could not find the expected source plugin database tables.', $records[0]['operation_label'] );

		self::assertSame( 'wp-pusher-migrator', $records[1]['package_name'] );
		self::assertSame( 'Add-on report: The add-on encountered a database error while reading source plugin records.', $records[1]['operation_label'] );

		self::assertSame( 'other-first-party-addon', $records[2]['package_name'] );
		self::assertSame( 'Add-on report: The add-on could not find the expected source plugin database tables.', $records[2]['operation_label'] );

		self::assertNotSame( $records[0]['operation_label'], $records[1]['operation_label'] );
		self::assertNotSame( $records[0]['package_name'], $records[2]['package_name'] );

		self::assertNull( $records[3]['package_name'] );
		self::assertSame( 'Add-on report', $records[3]['operation_label'] );
	}

	public function test_recent_activity_shows_a_run_the_pause_refused_as_skipped(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$connection->read_results                = array(
			array(
				(object) array(
					'operation' => 'update',
					'status'    => 'failed',
					'reason'    => 'source_paused',
					'sort_at'   => '2026-10-30 12:00:00',
				),
				(object) array(
					'operation' => 'update',
					'status'    => 'failed',
					'reason'    => 'policy_blocked',
					'sort_at'   => '2026-10-30 11:00:00',
				),
			),
		);
		$result                                  = $this->present( $this->plugins( array() ), $this->themes( array() ), new ActivityStore( $connection ) );

		self::assertSame( array( 'skipped', 'failed' ), array_column( $result['activity']['records'], 'status' ) );
	}

	public function test_attention_lists_failed_and_uncertain_updates_critical_first_within_one_cap(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$token                                   = 'gh:repository-1:11111111-1111-4111-8111-111111111111';
		$plugins                                 = array();
		foreach ( array( 'failed', 'review', 'clear', 'untracked' ) as $slug ) {
			$plugin = Plugin::from_wp_array(
				"$slug/$slug.php",
				array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' ) + array(
					'Name'    => ucfirst( $slug ),
					'Network' => false,
				)
			);
			if ( 'untracked' !== $slug ) {
				$plugin->set_adoption_token( $token );
			}
			$plugins[] = $plugin;
		}
		$row                      = static fn ( string $slug, string $status, string $facts, string $sort_at = '2026-12-05 10:00:00' ): object => (object) array(
			'context_key'      => hash( 'sha256', "plugin\0$slug/$slug.php\0$token\0" ),
			'provider'         => 'gh',
			'subject_type'     => 'plugin',
			'subject_identity' => "$slug/$slug.php",
			'adoption_token'   => $token,
			'correlation'      => "corr-$slug",
			'status'           => $status,
			'reason'           => 'download_timed_out',
			'sort_at'          => $sort_at,
			'facts'            => $facts,
		);
		$connection->read_results = array(
			array(),
			array(
				$row( 'review', 'incomplete', '{"deployment_attempt_id":41,"deployment_resolved_at":null}', '2026-12-05 11:30:00' ),
				$row( 'failed', 'failed', '{"deployment_attempt_id":40}', '2026-12-05 12:15:00' ),
				$row( 'clear', 'succeeded', '{"deployment_attempt_id":39}', '2026-12-05 13:00:00' ),
			),
		);
		$credential               = static fn ( string $provider_label, string $stage, string $expires_at ): array => array(
			'provider_label'       => $provider_label,
			'label'                => $stage . '-token',
			'badge_label'          => "badge-$stage",
			'stage'                => $stage,
			'effective_expires_at' => $expires_at,
			'url'                  => '/credentials?view=credentials&replace_credential=' . $stage,
		);
		$credentials              = array(
			'status' => 'captured',
			'total'  => 6,
			'items'  => array(
				$credential( 'GitHub', 'warning', '2026-12-20T00:00:00Z' ),
				$credential( 'GitHub', 'expired', '2026-11-10T00:00:00Z' ),
				$credential( 'GitHub', 'expired', '2026-11-01T00:00:00Z' ),
				$credential( 'GitHub', 'urgent', '2026-12-08T00:00:00Z' ),
				$credential( 'Bitbucket', 'expired', '2026-11-05T00:00:00Z' ),
				$credential( 'Bitbucket', 'urgent', '2026-12-09T00:00:00Z' ),
			),
		);
		$result                   = $this->present( $this->plugins( $plugins ), $this->themes( array() ), new ActivityStore( $connection ), $credentials );
		$attention                = $result['attention'];
		self::assertTrue( $attention['updates_available'] );
		// 2 update tiles (Failed, Review) + 4 credential buckets (GitHub expired grouped, GitHub urgent, Bitbucket expired, Bitbucket urgent) + 1 warning = 7 tiles; all returned critical first.
		self::assertSame( 7, $attention['total'] );
		self::assertCount( 7, $attention['items'] );
		self::assertArrayNotHasKey( 'hidden_critical', $attention );
		self::assertArrayNotHasKey( 'more_url', $attention );
		self::assertSame(
			array( 'Failed', 'Review', 'GitHub: 2 credentials', 'GitHub: urgent-token', 'Bitbucket: expired-token', 'Bitbucket: urgent-token', 'GitHub: warning-token' ),
			array_column( $attention['items'], 'label' )
		);
		// Update failure reads "Update failed" alone with no cause suffix; single non-expired credential rows include their countdown detail.
		self::assertSame(
			array( 'Update failed', 'Needs review', 'Credential expired', 'Credential expiring · badge-urgent', 'Credential expired', 'Credential expiring · badge-urgent', 'Credential expiring · badge-warning' ),
			array_column( $attention['items'], 'badge' )
		);
		self::assertSame(
			array( 'December 5, 2026 12:15 pm', 'December 5, 2026 11:30 am', 'November 1, 2026', 'December 8, 2026', 'November 5, 2026', 'December 9, 2026', 'December 20, 2026' ),
			array_column( $attention['items'], 'time' )
		);
		self::assertSame(
			array( '2026-12-05T12:15:00Z', '2026-12-05T11:30:00Z', '2026-11-01', '2026-12-08', '2026-11-05', '2026-12-09', '2026-12-20' ),
			array_column( $attention['items'], 'time_datetime' )
		);
		self::assertSame( array( true, true, true, true, true, true, false ), array_column( $attention['items'], 'critical' ) );
		self::assertSame( $result['activity_url'] . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'failed/failed.php' ) ) ), $attention['items'][0]['url'] );
		self::assertSame( $result['activity_url'] . '&attempt=41&reference=corr-review', $attention['items'][1]['url'] );
		self::assertSame( '/credentials?view=credentials', $attention['items'][2]['url'], 'Grouped credential tile opens the provider credentials list without replace_credential.' );
		self::assertSame( $credentials, $result['credential_expiry'] );
		$keys = array_map( static fn ( string $slug ): string => hash( 'sha256', "plugin\0$slug/$slug.php\0$token\0" ), array( 'failed', 'review', 'clear' ) );
		self::assertSame( $keys, $connection->prepared[ count( $connection->prepared ) - 1 ]['args'] ?? null );

		$result = $this->present( $this->plugins( $plugins ), $this->themes( array() ), null, $credentials );
		self::assertFalse( $result['attention']['updates_available'] );
		self::assertSame(
			array( 'Credential expired', 'Credential expiring · badge-urgent', 'Credential expired', 'Credential expiring · badge-urgent', 'Credential expiring · badge-warning' ),
			array_column( $result['attention']['items'], 'badge' )
		);
	}

	public function test_grouped_failed_updates_show_count_newest_failure_time_and_filtered_list_url(): void {
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$token                                   = 'gh:repository-1:11111111-1111-4111-8111-111111111111';
		$fields                                  = array_fill_keys( array( 'Name', 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' ) + array( 'Network' => false );
		$failed                                  = static function ( string $type, string $identity, string $sort_at ) use ( $token ): object {
			return (object) array(
				'context_key'      => hash( 'sha256', "$type\0$identity\0$token\0" ),
				'subject_type'     => $type,
				'subject_identity' => $identity,
				'adoption_token'   => $token,
				'provider'         => 'gh',
				'correlation'      => $identity,
				'status'           => 'failed',
				'sort_at'          => $sort_at,
				'facts'            => '{"deployment_attempt_id":1}',
			);
		};
		$themes                                  = array();
		foreach ( array( 'theme-a', 'theme-b' ) as $theme_slug ) {
			$theme = new class( $theme_slug ) extends Theme {
				public function __construct( private string $slug = '' ) {}
				public function get_identifier(): string {
					return $this->slug;
				}
			};
			$theme->set_adoption_token( $token );
			$themes[] = $theme;
		}
		$plugins = array();
		for ( $index = 0; $index < 3; ++$index ) {
			$plugins[] = Plugin::from_wp_array( "p$index/p$index.php", $fields );
			$plugins[ $index ]->set_adoption_token( $token );
		}
		$connection               = new ActivityConnection();
		$connection->read_results = array(
			array(),
			array(
				$failed( 'plugin', 'p0/p0.php', '2026-12-05 09:00:00' ),
				$failed( 'plugin', 'p1/p1.php', '2026-12-05 14:45:00' ),
				$failed( 'plugin', 'p2/p2.php', '2026-12-05 11:20:00' ),
				$failed( 'theme', 'theme-a', '2026-12-04 08:15:00' ),
				$failed( 'theme', 'theme-b', '2026-12-05 16:00:00' ),
			),
		);
		$GLOBALS['ran_booster_storage_test_options']['date_format'] = 'M j, Y';
		$GLOBALS['ran_booster_storage_test_options']['time_format'] = 'H:i';
		$GLOBALS['ran_booster_test_timezone']                       = new \DateTimeZone( 'America/New_York' );
		$GLOBALS['ran_booster_package_view_multisite']              = true;
		try {
			$attention = $this->present( $this->plugins( $plugins ), $this->themes( $themes ), new ActivityStore( $connection ) )['attention'];

			self::assertSame( 2, $attention['total'] );
			self::assertSame( '3 plugins', $attention['items'][0]['label'] );
			self::assertSame( 'Update failed', $attention['items'][0]['badge'] );
			self::assertSame( 'Dec 5, 2026 09:45', $attention['items'][0]['time'] );
			self::assertSame( '2026-12-05T14:45:00Z', $attention['items'][0]['time_datetime'] );
			self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&attention=failed', $attention['items'][0]['url'] );

			self::assertSame( '2 themes', $attention['items'][1]['label'] );
			self::assertSame( 'Update failed', $attention['items'][1]['badge'] );
			self::assertSame( 'Dec 5, 2026 11:00', $attention['items'][1]['time'] );
			self::assertSame( '2026-12-05T16:00:00Z', $attention['items'][1]['time_datetime'] );
			self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&attention=failed', $attention['items'][1]['url'] );
		} finally {
			unset(
				$GLOBALS['ran_booster_storage_test_options']['date_format'],
				$GLOBALS['ran_booster_storage_test_options']['time_format'],
				$GLOBALS['ran_booster_test_timezone'],
				$GLOBALS['ran_booster_package_view_multisite']
			);
		}
	}

	public function test_credential_buckets_key_by_provider_code_and_preserve_calendar_date_in_negative_timezone(): void {
		$GLOBALS['ran_booster_storage_test_options']['date_format'] = 'M j, Y';
		$GLOBALS['ran_booster_test_timezone']                       = new \DateTimeZone( 'America/New_York' );
		$credentials = array(
			'status' => 'captured',
			'total'  => 2,
			'items'  => array(
				array(
					'provider'             => 'gh',
					'provider_label'       => 'GitHub',
					'label'                => 'Primary token',
					'badge_label'          => 'Expires soon',
					'stage'                => 'warning',
					'effective_expires_at' => '2026-12-29T00:00:00Z',
					'url'                  => '/gh?view=credentials&replace_credential=a',
				),
				array(
					'provider'             => 'gh-enterprise',
					'provider_label'       => 'GitHub',
					'label'                => 'Enterprise token',
					'badge_label'          => 'Expires soon',
					'stage'                => 'warning',
					'effective_expires_at' => '2026-12-30',
					'url'                  => '/ghe?view=credentials&replace_credential=b',
				),
			),
		);
		try {
			$attention = $this->present( $this->plugins( array() ), $this->themes( array() ), null, $credentials )['attention'];
			self::assertSame( 2, $attention['total'], 'Two providers with identical labels but distinct provider codes never merge.' );
			self::assertSame( array( 'GitHub: Primary token', 'GitHub: Enterprise token' ), array_column( $attention['items'], 'label' ) );
			self::assertSame( array( 'Dec 29, 2026', 'Dec 30, 2026' ), array_column( $attention['items'], 'time' ) );
			self::assertSame( array( '2026-12-29', '2026-12-30' ), array_column( $attention['items'], 'time_datetime' ) );
		} finally {
			unset(
				$GLOBALS['ran_booster_storage_test_options']['date_format'],
				$GLOBALS['ran_booster_test_timezone']
			);
		}
	}

	public function test_automatic_unavailable_applies_only_to_branch_automatic_and_fails_closed_on_missing_site_readiness(): void {
		$release_auto = $this->createStub( Plugin::class );
		$release_auto->method( 'get_provider_code' )->willReturn( 'gh' );
		$release_auto->method( 'get_provider_repository_id' )->willReturn( '1' );
		$release_auto->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( 'gh', 'owner/rel', '1', 'main', false, null ) );
		$release_auto->method( 'get_identifier' )->willReturn( 'rel-plugin/rel-plugin.php' );
		$release_auto->method( 'get_source' )->willReturn( \RAN\PackageSource::RELEASE_ASSET );
		$release_auto->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$release_auto->method( 'get_display_name' )->willReturn( 'Release Plugin' );

		$branch_auto = $this->createStub( Plugin::class );
		$branch_auto->method( 'get_provider_code' )->willReturn( 'gh' );
		$branch_auto->method( 'get_provider_repository_id' )->willReturn( '2' );
		$branch_auto->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( 'gh', 'owner/branch', '2', 'main', false, null ) );
		$branch_auto->method( 'get_identifier' )->willReturn( 'branch-plugin/branch-plugin.php' );
		$branch_auto->method( 'get_source' )->willReturn( \RAN\PackageSource::BRANCH );
		$branch_auto->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
		$branch_auto->method( 'get_display_name' )->willReturn( 'Branch Plugin' );

		$tabs = array(
			array(
				'key'      => 'gh',
				'label'    => 'GitHub',
				'url'      => '/gh',
				'active'   => false,
				'provider' => true,
			),
		);
		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			);
		}

		// Case 1: Provider unadmitted AND readiness null -> Releases + Automatic stays Automatic; Branch + Automatic is Automatic, unavailable.
		$overview_unadmitted = ( new OnboardingPresenter() )->build_overview(
			$tabs,
			'/install-plugin',
			'/install-theme',
			$this->plugins( array( $release_auto, $branch_auto ) ),
			$this->themes( array() ),
			null,
			null,
			array(
				'gh' => array(
					'admitted' => false,
					'message'  => 'Unavailable',
				),
			)
		);
		$updates_unadmitted  = array_column( $overview_unadmitted['inventory']['indicators'][1]['segments'], 'count', 'key' );
		self::assertSame(
			array(
				'automatic'             => 1,
				'automatic_unavailable' => 1,
			),
			$updates_unadmitted
		);

		// Case 2: Readiness evaluator throws -> fail-closed marks Branch + Automatic as Automatic, unavailable while Releases + Automatic stays Automatic.
		$throwing_readiness = new \RAN\Admin\WebhookManagement\WebhookReadiness(
			$this->plugins( array( $release_auto, $branch_auto ) ),
			$this->themes( array() ),
			$this->createStub( \RAN\Secrets\SecretsFile::class ),
			$this->createStub( \RAN\Storage\Database::class ),
			static function (): bool {
				throw new RuntimeException( 'Readiness check exploded' );
			}
		);
		$overview_throwing  = ( new OnboardingPresenter( $throwing_readiness ) )->build_overview(
			$tabs,
			'/install-plugin',
			'/install-theme',
			$this->plugins( array( $release_auto, $branch_auto ) ),
			$this->themes( array() ),
			null
		);
		$updates_throwing   = array_column( $overview_throwing['inventory']['indicators'][1]['segments'], 'count', 'key' );
		self::assertSame(
			array(
				'automatic'             => 1,
				'automatic_unavailable' => 1,
			),
			$updates_throwing
		);

		// Case 3: Admitted provider with ready public HTTPS site -> both Releases + Automatic and Branch + Automatic count as Automatic.
		$secrets = $this->createStub( \RAN\Secrets\SecretsFile::class );
		$secrets->method( 'webhook_profiles' )->willReturn( array() );
		$ready_readiness = new \RAN\Admin\WebhookManagement\WebhookReadiness(
			$this->plugins( array( $release_auto, $branch_auto ) ),
			$this->themes( array() ),
			$secrets,
			$this->createStub( \RAN\Storage\Database::class ),
			static fn (): bool => true,
			static fn (): string => 'https://example.com/wp-json/ran-booster/v1/webhooks/gh'
		);
		$overview_ready  = ( new OnboardingPresenter( $ready_readiness ) )->build_overview(
			$tabs,
			'/install-plugin',
			'/install-theme',
			$this->plugins( array( $release_auto, $branch_auto ) ),
			$this->themes( array() ),
			null
		);
		$updates_ready   = array_column( $overview_ready['inventory']['indicators'][1]['segments'], 'count', 'key' );
		self::assertSame(
			array(
				'automatic' => 2,
			),
			$updates_ready
		);
	}

	public function test_package_indicators_classify_working_copies_automatic_unavailable_and_wordpress_state(): void {
		$root = sys_get_temp_dir() . '/ran-booster-overview-wc-' . bin2hex( random_bytes( 6 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated working-copy fixture.
		mkdir( $root . '/wc-plugin/.git', 0700, true );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Isolated process defines WP_PLUGIN_DIR for working-copy probe test.
		define( 'WP_PLUGIN_DIR', $root );
		$GLOBALS['ran_booster_bulk_active_plugins'] = array( 'rel-plugin/rel-plugin.php' );
		try {
			$release_auto = $this->createStub( Plugin::class );
			$release_auto->method( 'get_provider_code' )->willReturn( 'gh' );
			$release_auto->method( 'get_provider_repository_id' )->willReturn( '1' );
			$release_auto->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( 'gh', 'owner/rel', '1', 'main', false, null ) );
			$release_auto->method( 'get_identifier' )->willReturn( 'rel-plugin/rel-plugin.php' );
			$release_auto->method( 'get_source' )->willReturn( \RAN\PackageSource::RELEASE_ASSET );
			$release_auto->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
			$release_auto->method( 'get_display_name' )->willReturn( 'Release Plugin' );

			$branch_auto = $this->createStub( Plugin::class );
			$branch_auto->method( 'get_provider_code' )->willReturn( 'gh' );
			$branch_auto->method( 'get_provider_repository_id' )->willReturn( '2' );
			$branch_auto->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( 'gh', 'owner/branch', '2', 'main', false, null ) );
			$branch_auto->method( 'get_identifier' )->willReturn( 'branch-plugin/branch-plugin.php' );
			$branch_auto->method( 'get_source' )->willReturn( \RAN\PackageSource::BRANCH );
			$branch_auto->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::AUTOMATIC );
			$branch_auto->method( 'get_display_name' )->willReturn( 'Branch Plugin' );

			$working_copy = $this->createStub( Plugin::class );
			$working_copy->method( 'get_provider_code' )->willReturn( 'gh' );
			$working_copy->method( 'get_provider_repository_id' )->willReturn( '3' );
			$working_copy->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( 'gh', 'owner/wc', '3', 'main', false, null ) );
			$working_copy->method( 'get_identifier' )->willReturn( 'wc-plugin/wc-plugin.php' );
			$working_copy->method( 'get_source' )->willReturn( \RAN\PackageSource::BRANCH );
			$working_copy->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::MANUAL );
			$working_copy->method( 'get_display_name' )->willReturn( 'Working Copy' );

			$disabled_theme = $this->createStub( Theme::class );
			$disabled_theme->method( 'get_provider_code' )->willReturn( 'gh' );
			$disabled_theme->method( 'get_provider_repository_id' )->willReturn( '4' );
			$disabled_theme->method( 'get_repository' )->willReturn( new \RAN\ManagedRepository( 'gh', 'owner/disabled', '4', 'main', false, null ) );
			$disabled_theme->method( 'get_identifier' )->willReturn( 'disabled-theme' );
			$disabled_theme->method( 'get_source' )->willReturn( \RAN\PackageSource::BRANCH );
			$disabled_theme->method( 'get_deployment_policy' )->willReturn( DeploymentPolicy::DISABLED );
			$disabled_theme->method( 'get_display_name' )->willReturn( 'Disabled Theme' );

			$plugins = $this->plugins( array( $release_auto, $branch_auto, $working_copy ) );
			$themes  = $this->themes( array( $disabled_theme ) );
			$secrets = $this->createStub( \RAN\Secrets\SecretsFile::class );
			$secrets->method( 'webhook_profiles' )->willReturn( array() );
			$readiness = new \RAN\Admin\WebhookManagement\WebhookReadiness(
				$plugins,
				$themes,
				$secrets,
				$this->createStub( \RAN\Storage\Database::class ),
				static fn (): bool => true,
				static fn (): string => 'http://site.local/wp-json/ran-booster/v1/webhooks/gh'
			);
			$tabs      = array(
				array(
					'key'      => 'gh',
					'label'    => 'GitHub',
					'url'      => '/gh',
					'active'   => false,
					'provider' => true,
				),
			);
			foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
				$tabs[] = array(
					'key'      => $key,
					'label'    => $key,
					'url'      => '/' . $key,
					'active'   => false,
					'provider' => false,
				);
			}
			$overview = ( new OnboardingPresenter( $readiness ) )->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins, $themes, null );

			self::assertSame(
				array(
					array(
						'key'      => 'source',
						'label'    => 'Update source',
						'segments' => array(
							array(
								'key'   => 'releases',
								'label' => 'Releases',
								'tone'  => 'source-releases',
								'count' => 1,
							),
							array(
								'key'   => 'branch',
								'label' => 'Branch',
								'tone'  => 'source-branch',
								'count' => 2,
							),
							array(
								'key'   => 'working_copy',
								'label' => 'Working copy',
								'tone'  => 'warning',
								'count' => 1,
							),
						),
					),
					array(
						'key'      => 'updates',
						'label'    => 'Updates',
						'segments' => array(
							array(
								'key'   => 'automatic',
								'label' => 'Automatic',
								'tone'  => 'ok',
								'count' => 1,
							),
							array(
								'key'   => 'automatic_unavailable',
								'label' => 'Automatic, unavailable',
								'tone'  => 'neutral',
								'count' => 1,
							),
							array(
								'key'   => 'manual',
								'label' => 'Manual',
								'tone'  => 'pending',
								'count' => 1,
							),
							array(
								'key'   => 'disabled',
								'label' => 'Disabled',
								'tone'  => 'muted',
								'count' => 1,
							),
						),
					),
					array(
						'key'      => 'wordpress',
						'label'    => 'WordPress',
						'segments' => array(
							array(
								'key'   => 'active',
								'label' => 'Active',
								'tone'  => 'ok',
								'count' => 1,
							),
							array(
								'key'   => 'inactive',
								'label' => 'Inactive',
								'tone'  => 'muted',
								'count' => 3,
							),
						),
					),
				),
				$overview['inventory']['indicators']
			);
		} finally {
			unset( $GLOBALS['ran_booster_bulk_active_plugins'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated working-copy fixture cleanup.
			rmdir( $root . '/wc-plugin/.git' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated working-copy fixture cleanup.
			rmdir( $root . '/wc-plugin' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated working-copy fixture cleanup.
			rmdir( $root );
		}
	}

	public function test_paused_counts_give_one_line_per_switch_and_only_a_moved_address_needs_attention(): void {
		require_once __DIR__ . '/../Support/PackageSourceGateWordPressFunctions.php';
		require_once __DIR__ . '/../Settings/GeneralPreferenceStoreWordPressFunctions.php';
		$GLOBALS['ran_booster_test_environment_type']  = 'production';
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array() );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		$counts = array(
			'branch_sources' => array(
				'plugin' => 3,
				'theme'  => 1,
			),
		);
		try {
			$overview = $this->present( $this->plugins( array() ), $this->themes( array() ), paused_counts: $counts );
			self::assertCount( 1, $overview['paused'], 'A switch that pauses nothing has no line.' );
			self::assertSame( 'Branch sources', $overview['paused'][0]['title'] );
			self::assertStringEndsWith( 'page=ran-booster-settings#ran-booster-general-branch_sources', $overview['paused'][0]['url'] );
			self::assertSame( array( '3 plugins', '1 theme' ), array_column( $overview['paused'][0]['parts'], 'label' ) );
			self::assertStringEndsWith( 'page=ran-booster-themes&attention=paused', $overview['paused'][0]['parts'][1]['url'] );
			self::assertFalse( $overview['paused'][0]['lapsed'] );
			self::assertSame( array(), $overview['attention']['items'], 'A switch left off is not an attention row.' );

			// A saved "on" for another site address is the one paused case that needs attention.
			$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize(
				array(
					'branch_sources'         => true,
					'branch_sources_address' => 'elsewhere.test',
				)
			);
			unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
			$attention = $this->present( $this->plugins( array() ), $this->themes( array() ), paused_counts: $counts )['attention'];
			self::assertSame( array( 'Branch sources were allowed for another site address' ), array_column( $attention['items'], 'label' ), 'The count lives only in the card.' );
			self::assertSame( array( 'Paused' ), array_column( $attention['items'], 'badge' ) );
			self::assertSame( array( 'paused' ), array_column( $attention['items'], 'type' ) );
			self::assertSame( array( false ), array_column( $attention['items'], 'critical' ) );
			self::assertSame( array( null ), array_column( $attention['items'], 'time' ), 'Paused rows are settings, not events, and show no time.' );
			self::assertStringEndsWith( 'page=ran-booster-settings#ran-booster-general-branch_sources', $attention['items'][0]['url'] );

			self::assertSame( array(), $this->present( $this->plugins( array() ), $this->themes( array() ) )['paused'], 'No counts, no lines.' );
		} finally {
			unset( $GLOBALS['ran_booster_test_environment_type'], $GLOBALS['ran_booster_general_preference_raw'], $GLOBALS['ran_booster_general_preference_cached_option'] );
		}
	}

	/** @param list<Plugin>|null $packages */
	private function plugins( ?array $packages ): PluginRepository {
		$GLOBALS['ran_booster_overview_plugin_calls'] = 0;
		return new class( $packages ) extends PluginRepository {

			/** @param list<Plugin>|null $packages */
			public function __construct( private ?array $packages ) {}
			public function all_booster_plugins(): array {
				++$GLOBALS['ran_booster_overview_plugin_calls'];
				if ( null === $this->packages ) {
					throw new RuntimeException( 'Unavailable' );
				}
				return $this->packages;
			}
			public function all_deployment_plugins( ?\RAN\PackageSource $source = null ): array {
				if ( null === $this->packages ) {
					throw new RuntimeException( 'Unavailable' );
				}
				$result = array();
				foreach ( $this->packages as $index => $package ) {
					if ( null === $source || $package->get_source() === $source ) {
						$result[ 'plugin-' . $index ] = $package;
					}
				}
				return $result;
			}
		};
	}

	/** @param list<Theme>|null $packages */
	private function themes( ?array $packages ): ThemeRepository {
		$GLOBALS['ran_booster_overview_theme_calls'] = 0;
		return new class( $packages ) extends ThemeRepository {

			/** @param list<Theme>|null $packages */
			public function __construct( private ?array $packages ) {}
			public function all_booster_themes(): array {
				++$GLOBALS['ran_booster_overview_theme_calls'];
				if ( null === $this->packages ) {
					throw new RuntimeException( 'Unavailable' );
				}
				$result = array();
				foreach ( $this->packages as $index => $package ) {
					$result[ 'theme-' . $index ] = $package;
				}
				return $result;
			}
			public function all_deployment_themes( ?\RAN\PackageSource $source = null ): array {
				if ( null === $this->packages ) {
					throw new RuntimeException( 'Unavailable' );
				}
				$result = array();
				foreach ( $this->packages as $index => $package ) {
					if ( null === $source || $package->get_source() === $source ) {
						$result[ 'theme-' . $index ] = $package;
					}
				}
				return $result;
			}
		};
	}

	/**
	 * @param array{status:string,total:?int,items:list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}>}|null $credentials
	 * @param array<string,array{plugin:int,theme:int}> $paused_counts
	 * @return array<string, mixed>
	 */
	private function present( PluginRepository $plugins, ThemeRepository $themes, ?ActivityStore $activity = null, ?array $credentials = null, array $paused_counts = array() ): array {
		$tabs = array();
		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			);
		}
		return ( new OnboardingPresenter() )->build_overview( $tabs, '/install-plugin', '/install-theme', $plugins, $themes, $activity, array( 'ready' => true ), array(), $credentials, $paused_counts );
	}

	public function test_recent_activity_labels_adoption_release_install_and_blueprint_apply_with_package_context(): void {
		self::assertSame( 'Connect package', OnboardingPresenter::operation_label( 'package.adopt' ) );
		self::assertSame( 'Install release', OnboardingPresenter::operation_label( 'package.install' ) );
		self::assertSame( 'Blueprint apply', OnboardingPresenter::operation_label( 'blueprint.apply' ) );

		$plugin                                  = Plugin::from_wp_array(
			'alpha/alpha.php',
			array(
				'Name'        => 'Alpha Plugin',
				'PluginURI'   => '',
				'Version'     => '1.0.0',
				'Description' => '',
				'Author'      => '',
				'AuthorURI'   => '',
				'TextDomain'  => '',
				'DomainPath'  => '',
				'Network'     => false,
				'Title'       => 'Alpha Plugin',
				'AuthorName'  => '',
			)
		);
		$connection                              = new ActivityConnection();
		$connection->read_results                = array(
			array(
				(object) array(
					'id'               => 3,
					'operation'        => 'package.adopt',
					'status'           => 'succeeded',
					'reason'           => 'package_adopted',
					'subject_type'     => 'plugin',
					'subject_identity' => 'alpha/alpha.php',
					'sort_at'          => '2026-12-11 14:00:00',
					'facts'            => '{}',
				),
				(object) array(
					'id'               => 2,
					'operation'        => 'package.install',
					'status'           => 'succeeded',
					'reason'           => 'package_installed',
					'subject_type'     => 'plugin',
					'subject_identity' => 'alpha/alpha.php',
					'sort_at'          => '2026-12-11 13:55:00',
					'facts'            => '{}',
				),
				(object) array(
					'id'               => 1,
					'operation'        => 'blueprint.apply',
					'status'           => 'incomplete',
					'reason'           => '',
					'subject_type'     => 'theme',
					'subject_identity' => 'missing-theme',
					'sort_at'          => '2026-12-11 13:50:00',
					'facts'            => '{}',
				),
			),
		);
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		try {
			$overview = $this->present( $this->plugins( array( $plugin ) ), $this->themes( array() ), new ActivityStore( $connection ) );
			self::assertTrue( $overview['activity']['available'] );
			$records = $overview['activity']['records'];
			self::assertCount( 3, $records );
			self::assertSame( 'Connect package', $records[0]['operation_label'] );
			self::assertSame( 'Alpha Plugin', $records[0]['package_name'] );
			self::assertNotNull( $records[0]['package_url'] );
			self::assertSame( 'succeeded', $records[0]['status'] );
			self::assertSame( '2026-12-11T14:00:00Z', $records[0]['time_datetime'] );
			self::assertSame( 'Install release', $records[1]['operation_label'] );
			self::assertSame( 'Alpha Plugin', $records[1]['package_name'] );
			self::assertSame( 'Blueprint apply', $records[2]['operation_label'] );
			self::assertSame( 'missing-theme', $records[2]['package_name'] );
			self::assertNull( $records[2]['package_url'] );
			self::assertSame( 'incomplete', $records[2]['status'] );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}

	public function test_unadmitted_non_tabbed_providers_surface_in_overview_needs_attention_without_writing_activity(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$tabs                                    = array();
		foreach ( array( 'portability', 'documentation', 'troubleshooting' ) as $key ) {
			$tabs[] = array(
				'key'      => $key,
				'label'    => strtoupper( $key ),
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			);
		}
		try {
			$overview = ( new OnboardingPresenter() )->build_overview(
				$tabs,
				'/install',
				'/theme',
				$this->plugins( array() ),
				$this->themes( array() ),
				new ActivityStore( $connection ),
				null,
				array(
					'gl' => array(
						'admitted' => false,
						'message'  => 'Provider "gl" is unavailable because more than one plugin provides it: Alpha, Beta.',
					),
				)
			);
			self::assertSame( array(), $connection->inserted, 'Bootstrap provider failures must never write Activity rows.' );
			self::assertSame( 1, $overview['attention']['total'] );
			self::assertSame( 'provider', $overview['attention']['items'][0]['type'] );
			self::assertSame( 'Provider "gl"', $overview['attention']['items'][0]['label'] );
			self::assertSame( 'Provider "gl" is unavailable because more than one plugin provides it: Alpha, Beta.', $overview['attention']['items'][0]['badge'] );
			self::assertTrue( $overview['attention']['items'][0]['critical'] );
			self::assertStringContainsString( 'panel=installation', $overview['attention']['items'][0]['url'] );
		} finally {
			unset( $GLOBALS['ran_booster_activity_options'] );
		}
	}
}
