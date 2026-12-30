<?php
/**
 * Behavioral contracts for OnboardingPresenter recent activity, attention ordering/grouping, and unadmitted providers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\OnboardingPresenter;
use RAN\Plugin;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Theme;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';

/** Verifies OnboardingPresenter recent-activity projection, attention ordering, grouping, and unadmitted providers. */
final class OverviewActivityAndAttentionPresenterTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_recent_activity_and_attention_ordering_grouping_and_unadmitted_providers(): void {
		// Recent activity projects safe fields without leaking raw facts/message, maps paused to skipped, and enforces LIMIT 5 / LIMIT 3.
		$this->reset_activity_globals();
		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$connection->read_results                = array(
			array(
				$this->activity_row( 'release.check', 'succeeded', '2026-10-30 12:00:00', facts: 'secret', message: 'secret' ),
				$this->activity_row( 'update', 'failed', '2026-10-30 11:30:00', reason: 'source_paused' ),
				$this->activity_row( 'update', 'failed', '2026-10-30 11:00:00', reason: 'policy_blocked' ),
			),
		);
		$result                                  = $this->present( array(), array(), $activity );
		self::assertTrue( $result['activity']['available'], 'recent activity available' );
		self::assertSame( array( 'succeeded', 'skipped', 'failed' ), array_column( $result['activity']['records'], 'status' ), 'activity statuses' );
		self::assertSame( array( 'operation', 'operation_label', 'package_name', 'package_url', 'status', 'sort_at', 'time', 'time_datetime' ), array_keys( $result['activity']['records'][0] ), 'safe projected keys' );
		self::assertStringContainsString( 'LIMIT 5', $connection->queries[0], 'overview limit' );

		( new OnboardingPresenter() )->build_dashboard_widget( null, null, $activity );
		self::assertStringContainsString( 'LIMIT 3', (string) end( $connection->queries ), 'widget limit' );
		self::assertSame( array(), $this->present( array(), array(), $activity )['activity']['records'], 'empty activity' );

		$GLOBALS['ran_booster_activity_options'] = array();
		self::assertFalse( $this->present( array(), array(), $activity )['activity']['available'], 'unavailable activity' );

		// Package names, multisite links, site timezone formatting, and add-on slug allowlist (rejects unsafe slugs).
		$this->reset_activity_globals();
		$GLOBALS['ran_booster_activity_options']                    = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_storage_test_options']['date_format'] = 'M j, Y';
		$GLOBALS['ran_booster_storage_test_options']['time_format'] = 'H:i';
		$GLOBALS['ran_booster_test_timezone']                       = new \DateTimeZone( 'America/New_York' );
		$GLOBALS['ran_booster_package_view_multisite']              = true;
		$plugin                   = $this->wp_plugin( 'booster-demo/booster-demo.php', 'Booster Demo' );
		$connection->read_results = array(
			array(
				$this->activity_row( 'package.adopt', 'succeeded', '2026-12-07 00:15:36', 'plugin', 'booster-demo/booster-demo.php' ),
				$this->activity_row( 'blueprint.apply', 'incomplete', '2026-12-06 15:30:00', 'theme', 'removed-theme' ),
				$this->activity_row( 'addon.report', 'failed', '2026-12-07 10:15:10', 'site', 'site', 'addon.source_tables_missing', '{"addon_slug":"wp-pusher-migrator"}' ),
				$this->activity_row( 'addon.report', 'failed', '2026-12-07 10:15:55', 'site', 'site', 'unrecognized_raw_reason', '{"addon_slug":"Bad <Slug>"}' ),
				$this->activity_row( 'webhook.check', 'succeeded', '2026-12-07 10:14:00', 'repository', 'owner/repo' ),
			),
		);
		$records                  = $this->present( array( $plugin ), array(), $activity )['activity']['records'];
		foreach ( array(
			array( 0, 'package_name', 'Booster Demo' ),
			array( 0, 'package_url', 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&package=booster-demo/booster-demo.php' ),
			array( 0, 'time', 'Dec 6, 2026 19:15' ),
			array( 1, 'package_url', null ),
			array( 2, 'package_name', 'wp-pusher-migrator' ),
			array( 3, 'package_name', null ),
			array( 3, 'operation_label', 'Add-on report' ),
			array( 4, 'package_name', null ),
			array( 4, 'package_url', null ),
		) as list( $idx, $field, $expected ) ) {
			self::assertSame( $expected, $records[ $idx ][ $field ], "record $idx $field" );
		}
		self::assertStringContainsString( 'source plugin database tables', $records[2]['operation_label'] );

		// Attention sorts critical first, preserves provider-code credential buckets, and respects negative timezones.
		$this->reset_activity_globals();
		$attention_conn                          = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$token                                   = 'gh:repository-1:11111111-1111-4111-8111-111111111111';
		$plugins                                 = array();
		foreach ( array( 'failed', 'review', 'clear', 'untracked' ) as $slug ) {
			$item = $this->wp_plugin( "$slug/$slug.php", ucfirst( $slug ) );
			if ( 'untracked' !== $slug ) {
				$item->set_adoption_token( $token );
			}
			$plugins[] = $item;
		}
		$attention_conn->read_results = array(
			array(),
			array(
				$this->deployment_row( $token, 'plugin', 'review/review.php', 'incomplete', '{"deployment_attempt_id":41,"deployment_resolved_at":null}', '2026-12-05 11:30:00' ),
				$this->deployment_row( $token, 'plugin', 'failed/failed.php', 'failed', '{"deployment_attempt_id":40}', '2026-12-05 12:15:00' ),
				$this->deployment_row( $token, 'plugin', 'clear/clear.php', 'succeeded', '{"deployment_attempt_id":39}', '2026-12-05 13:00:00' ),
			),
		);
		$cred                         = static fn ( string $provider, string $label, string $stage, string $expires ): array => array(
			'provider'             => $provider,
			'provider_label'       => 'GitHub',
			'label'                => $label,
			'badge_label'          => "badge-$stage",
			'stage'                => $stage,
			'effective_expires_at' => $expires,
			'url'                  => '/credentials?view=credentials&replace_credential=' . $label,
		);
		$credentials                  = array(
			'status' => 'captured',
			'total'  => 4,
			'items'  => array(
				$cred( 'gh', 'warn', 'warning', '2026-12-20T00:00:00Z' ),
				$cred( 'gh', 'exp1', 'expired', '2026-11-10T00:00:00Z' ),
				$cred( 'gh', 'exp2', 'expired', '2026-11-01T00:00:00Z' ),
				$cred( 'gh-enterprise', 'ent-warn', 'warning', '2026-12-29T00:00:00Z' ),
			),
		);

		$GLOBALS['ran_booster_storage_test_options']['date_format'] = 'M j, Y';
		$GLOBALS['ran_booster_test_timezone']                       = new \DateTimeZone( 'America/New_York' );
		$attention_result = $this->present( $plugins, array(), new ActivityStore( $attention_conn ), $credentials );
		$attention        = $attention_result['attention'];

		self::assertTrue( $attention['updates_available'] );
		self::assertSame( 5, $attention['total'] );
		self::assertSame( array( true, true, true, false, false ), array_column( $attention['items'], 'critical' ) );
		self::assertSame( array( 'Failed', 'Review', 'GitHub: 2 credentials', 'GitHub: warn', 'GitHub: ent-warn' ), array_column( $attention['items'], 'label' ) );
		self::assertSame( '/credentials?view=credentials', $attention['items'][2]['url'] );
		self::assertSame( 'Dec 29, 2026', $attention['items'][4]['time'] );
		self::assertSame( $attention_result['activity_url'] . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'failed/failed.php' ) ) ), $attention['items'][0]['url'] );
		self::assertSame( $attention_result['activity_url'] . '&attempt=41&reference=corr-review', $attention['items'][1]['url'] );
		self::assertFalse( $this->present( $plugins, array(), null, $credentials )['attention']['updates_available'] );

		// Multiple failed plugins and themes group by type with newest failure time and filtered list URL.
		$GLOBALS['ran_booster_package_view_multisite'] = true;
		$multi_plugins                                 = array();
		for ( $i = 0; $i < 2; ++$i ) {
			$p = $this->wp_plugin( "p$i/p$i.php", "P$i" );
			$p->set_adoption_token( $token );
			$multi_plugins[] = $p;
		}
		$theme_rows = array();
		foreach ( array( 't-a', 't-b' ) as $slug ) {
			$t = new class( $slug ) extends Theme {
				public function __construct( private string $slug = '' ) {}
				public function get_identifier(): string {
					return $this->slug;
				}
			};
			$t->set_adoption_token( $token );
			$theme_rows[] = $t;
		}
		$attention_conn->read_results = array(
			array(),
			array(
				$this->deployment_row( $token, 'plugin', 'p0/p0.php', 'failed', '{"deployment_attempt_id":1}', '2026-12-05 09:00:00' ),
				$this->deployment_row( $token, 'plugin', 'p1/p1.php', 'failed', '{"deployment_attempt_id":2}', '2026-12-05 14:45:00' ),
				$this->deployment_row( $token, 'theme', 't-a', 'failed', '{"deployment_attempt_id":3}', '2026-12-04 08:15:00' ),
				$this->deployment_row( $token, 'theme', 't-b', 'failed', '{"deployment_attempt_id":4}', '2026-12-05 16:00:00' ),
			),
		);
		$grouped                      = $this->present( $multi_plugins, $theme_rows, new ActivityStore( $attention_conn ) )['attention'];
		self::assertSame( array( '2 plugins', '2 themes' ), array_column( $grouped['items'], 'label' ) );
		self::assertSame( array( '2026-12-05T14:45:00Z', '2026-12-05T16:00:00Z' ), array_column( $grouped['items'], 'time_datetime' ) );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&attention=failed', $grouped['items'][0]['url'] );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&attention=failed', $grouped['items'][1]['url'] );

		// Unadmitted non-tabbed provider surfaces as critical attention without writing Activity rows.
		$unadmitted = $this->present(
			array(),
			array(),
			new ActivityStore( $attention_conn ),
			null,
			array(
				'gl' => array(
					'admitted' => false,
					'message'  => 'Provider "gl" conflict.',
				),
			)
		);
		self::assertSame( array(), $attention_conn->inserted );
		self::assertSame( 'provider', $unadmitted['attention']['items'][0]['type'] );
		self::assertTrue( $unadmitted['attention']['items'][0]['critical'] );
		self::assertStringContainsString( 'panel=installation', $unadmitted['attention']['items'][0]['url'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_native_release_update_attention_links_grouping_and_clearing(): void {
		$this->reset_activity_globals();
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_storage_test_options']['date_format'] = 'M j, Y';
		$GLOBALS['ran_booster_storage_test_options']['time_format'] = 'H:i';
		$GLOBALS['ran_booster_test_timezone']                       = new \DateTimeZone( 'UTC' );

		$token      = 'gh:repository-2:22222222-2222-4222-8222-222222222222';
		$old_token  = 'gh:repository-2:33333333-3333-4333-8333-333333333333';
		$failed_plg = $this->wp_plugin( 'release-failed/release-failed.php', 'Release Failed' );
		$review_plg = $this->wp_plugin( 'release-review/release-review.php', 'Release Review' );
		$clear_plg  = $this->wp_plugin( 'release-clear/release-clear.php', 'Release Clear' );
		$readopt    = $this->wp_plugin( 'release-readopt/release-readopt.php', 'Release Readopt' );
		foreach ( array( $failed_plg, $review_plg, $clear_plg, $readopt ) as $plugin ) {
			$plugin->set_adoption_token( $token );
		}
		$failed_thm = $this->wp_theme( 'release-theme', 'Release Theme', $token );

		$connection->read_results = array(
			array(),
			array(
				$this->release_update_row( $token, 'plugin', 'release-failed/release-failed.php', 'failed', 'upgrader_failed', '', '2026-12-05 12:15:00' ),
				$this->release_update_row( $token, 'plugin', 'release-review/release-review.php', 'incomplete', '', 'release_update.unconfirmed', '2026-12-05 12:30:00' ),
				$this->release_update_row( $token, 'plugin', 'release-clear/release-clear.php', 'succeeded', 'release_updated', '', '2026-12-05 12:45:00' ),
				$this->release_update_row( $old_token, 'plugin', 'release-readopt/release-readopt.php', 'failed', 'upgrader_failed', '', '2026-12-05 12:00:00' ),
				$this->release_update_row( $token, 'theme', 'release-theme', 'failed', 'install_failed', '', '2026-12-05 11:00:00' ),
			),
		);
		$attention                = $this->present( array( $failed_plg, $review_plg, $clear_plg, $readopt ), array( $failed_thm ), new ActivityStore( $connection ) )['attention'];

		self::assertTrue( $attention['updates_available'] );
		self::assertSame( 3, $attention['total'] );
		self::assertSame( array( 'Release Failed', 'Release Review', 'Release Theme' ), array_column( $attention['items'], 'label' ) );
		self::assertSame( array( 'Update failed', 'Needs review', 'Update failed' ), array_column( $attention['items'], 'badge' ) );
		self::assertSame( array( true, true, true ), array_column( $attention['items'], 'critical' ) );
		self::assertSame( array( '2026-12-05T12:15:00Z', '2026-12-05T12:30:00Z', '2026-12-05T11:00:00Z' ), array_column( $attention['items'], 'time_datetime' ) );
		self::assertSame(
			array(
				'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=release-failed/release-failed.php',
				'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&package=release-review/release-review.php',
				'https://example.test/wp-admin/admin.php?page=ran-booster-themes&package=release-theme',
			),
			array_column( $attention['items'], 'url' )
		);

		// Mixed branch + release failed plugins collapse into one grouped critical tile with the newest failure time.
		$branch_plg = $this->wp_plugin( 'branch-failed/branch-failed.php', 'Branch Failed' );
		$branch_plg->set_adoption_token( $token );
		$connection->read_results = array(
			array(),
			array(
				$this->deployment_row( $token, 'plugin', 'branch-failed/branch-failed.php', 'failed', '{"deployment_attempt_id":77}', '2026-12-05 10:00:00' ),
				$this->release_update_row( $token, 'plugin', 'release-failed/release-failed.php', 'failed', 'upgrader_failed', '', '2026-12-05 15:20:00' ),
			),
		);
		$grouped                  = $this->present( array( $branch_plg, $failed_plg ), array(), new ActivityStore( $connection ) )['attention'];
		self::assertSame( 1, $grouped['total'] );
		self::assertSame( '2 plugins', $grouped['items'][0]['label'] );
		self::assertSame( 'Update failed', $grouped['items'][0]['badge'] );
		self::assertSame( '2026-12-05T15:20:00Z', $grouped['items'][0]['time_datetime'] );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=ran-booster-plugins&attention=failed', $grouped['items'][0]['url'] );
	}

	private function reset_activity_globals(): void {
		unset(
			$GLOBALS['ran_booster_activity_options'],
			$GLOBALS['ran_booster_storage_test_options']['date_format'],
			$GLOBALS['ran_booster_storage_test_options']['time_format'],
			$GLOBALS['ran_booster_test_timezone'],
			$GLOBALS['ran_booster_package_view_multisite']
		);
	}

	private function activity_row(
		string $operation,
		string $status,
		string $sort_at,
		?string $subject_type = null,
		?string $subject_identity = null,
		?string $reason = null,
		?string $facts = null,
		?string $message = null
	): object {
		return (object) array_filter(
			array(
				'operation'        => $operation,
				'status'           => $status,
				'sort_at'          => $sort_at,
				'subject_type'     => $subject_type,
				'subject_identity' => $subject_identity,
				'reason'           => $reason,
				'facts'            => $facts,
				'message'          => $message,
			),
			static fn ( mixed $value ): bool => null !== $value
		);
	}

	private function deployment_row( string $token, string $type, string $identity, string $status, string $facts, string $sort_at ): object {
		return (object) array(
			'context_key'      => hash( 'sha256', "$type\0$identity\0$token\0" ),
			'provider'         => 'gh',
			'subject_type'     => $type,
			'subject_identity' => $identity,
			'adoption_token'   => $token,
			'correlation'      => 'corr-' . basename( $identity, '.php' ),
			'status'           => $status,
			'reason'           => 'download_timed_out',
			'sort_at'          => $sort_at,
			'facts'            => $facts,
		);
	}

	private function release_update_row( string $token, string $type, string $identity, string $status, string $reason, string $stage, string $sort_at ): object {
		return (object) array(
			'context_key'           => hash( 'sha256', "$type\0$identity\0$token\0" ),
			'provider'              => 'gh',
			'subject_type'          => $type,
			'subject_identity'      => $identity,
			'adoption_token'        => $token,
			'operation'             => 'package.update',
			'deployment_attempt_id' => null,
			'correlation'           => 'corr-rel-' . basename( $identity, '.php' ),
			'status'                => $status,
			'stage'                 => $stage,
			'reason'                => $reason,
			'sort_at'               => $sort_at,
			'completed_at'          => $sort_at,
			'facts'                 => '{}',
		);
	}

	private function wp_theme( string $slug, string $name, string $token ): Theme {
		$theme = new class( $slug, $name ) extends Theme {
			public function __construct(
				private string $slug = '',
				private string $display_name = ''
			) {}
			public function get_identifier(): string {
				return $this->slug;
			}
			public function get_display_name(): string {
				return $this->display_name;
			}
		};
		$theme->set_adoption_token( $token );
		return $theme;
	}

	private function wp_plugin( string $id, string $name ): Plugin {
		$fields         = array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' );
		$fields['Name'] = $name;
		return Plugin::from_wp_array( $id, $fields + array( 'Network' => false ) );
	}

	/**
	 * @param list<Plugin>                                                                                                                                      $plugins
	 * @param list<Theme>                                                                                                                                       $themes
	 * @param array{status:string,total:?int,items:list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}>}|null $credentials
	 * @param array<string, array{admitted:bool,message?:?string,source_kind?:?string,source_name?:?string}>                                                    $provider_facts
	 * @return array<string, mixed>
	 */
	private function present( array $plugins, array $themes, ?ActivityStore $activity = null, ?array $credentials = null, array $provider_facts = array() ): array {
		$plugin_repo = $this->createStub( PluginRepository::class );
		$plugin_repo->method( 'all_booster_plugins' )->willReturn( $plugins );
		$theme_repo = $this->createStub( ThemeRepository::class );
		$theme_repo->method( 'all_booster_themes' )->willReturn( array_combine( array_map( static fn ( int $i ): string => 'theme-' . $i, array_keys( $themes ) ), $themes ) );
		$tabs = array_map(
			static fn ( string $key ): array => array(
				'key'      => $key,
				'label'    => $key,
				'url'      => '/' . $key,
				'active'   => false,
				'provider' => false,
			),
			array( 'portability', 'documentation', 'troubleshooting' )
		);
		return ( new OnboardingPresenter() )->build_overview( $tabs, '/install-plugin', '/install-theme', $plugin_repo, $theme_repo, $activity, array( 'ready' => true ), $provider_facts, $credentials );
	}
}
