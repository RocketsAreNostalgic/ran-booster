<?php
/**
 * Behavioral contracts for OnboardingPresenter recent activity, attention ordering/grouping, and unadmitted providers.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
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

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class OverviewActivityAndAttentionPresenterTest extends TestCase {
	public function test_recent_activity_projects_safe_fields_timezones_operation_labels_and_addon_allowlists(): void {
		$connection                              = new ActivityConnection();
		$activity                                = new ActivityStore( $connection );
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$connection->read_results                = array(
			array(
				$this->obj( array( 'operation', 'status', 'sort_at', 'facts', 'message' ), array( 'release.check', 'succeeded', '2026-10-30 12:00:00', 'secret', 'secret' ) ),
				$this->obj( array( 'operation', 'status', 'reason', 'sort_at' ), array( 'update', 'failed', 'source_paused', '2026-10-30 11:30:00' ) ),
				$this->obj( array( 'operation', 'status', 'reason', 'sort_at' ), array( 'update', 'failed', 'policy_blocked', '2026-10-30 11:00:00' ) ),
			),
		);
		$result                                  = $this->present( array(), array(), $activity );
		self::assertTrue( $result['activity']['available'] );
		self::assertSame( array( 'succeeded', 'skipped', 'failed' ), array_column( $result['activity']['records'], 'status' ) );
		self::assertSame( array( 'operation', 'operation_label', 'package_name', 'package_url', 'status', 'sort_at', 'time', 'time_datetime' ), array_keys( $result['activity']['records'][0] ) );
		self::assertStringContainsString( 'LIMIT 5', $connection->queries[0] );

		( new OnboardingPresenter() )->build_dashboard_widget( null, null, $activity );
		self::assertStringContainsString( 'LIMIT 3', (string) end( $connection->queries ) );

		self::assertSame(
			array(
				'available' => true,
				'records'   => array(),
			),
			$this->present( array(), array(), $activity )['activity']
		);
		$GLOBALS['ran_booster_activity_options'] = array();
		self::assertSame(
			array(
				'available' => false,
				'records'   => array(),
			),
			$this->present( array(), array(), $activity )['activity']
		);

		$GLOBALS['ran_booster_activity_options']                    = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_storage_test_options']['date_format'] = 'M j, Y';
		$GLOBALS['ran_booster_storage_test_options']['time_format'] = 'H:i';
		$GLOBALS['ran_booster_test_timezone']                       = new \DateTimeZone( 'America/New_York' );
		$GLOBALS['ran_booster_package_view_multisite']              = true;
		$plugin                   = $this->wp_plugin( 'booster-demo/booster-demo.php', 'Booster Demo' );
		$connection->read_results = array(
			array(
				$this->obj( array( 'operation', 'subject_type', 'subject_identity', 'status', 'sort_at' ), array( 'package.adopt', 'plugin', 'booster-demo/booster-demo.php', 'succeeded', '2026-12-07 00:15:36' ) ),
				$this->obj( array( 'operation', 'subject_type', 'subject_identity', 'status', 'sort_at' ), array( 'blueprint.apply', 'theme', 'removed-theme', 'incomplete', '2026-12-06 15:30:00' ) ),
				$this->obj( array( 'operation', 'subject_type', 'subject_identity', 'status', 'reason', 'facts', 'sort_at' ), array( 'addon.report', 'site', 'site', 'failed', 'addon.source_tables_missing', '{"addon_slug":"wp-pusher-migrator"}', '2026-12-07 10:15:10' ) ),
				$this->obj( array( 'operation', 'subject_type', 'subject_identity', 'status', 'reason', 'facts', 'sort_at' ), array( 'addon.report', 'site', 'site', 'failed', 'unrecognized_raw_reason', '{"addon_slug":"Bad <Slug>"}', '2026-12-07 10:15:55' ) ),
				$this->obj( array( 'operation', 'subject_type', 'subject_identity', 'status', 'sort_at' ), array( 'webhook.check', 'repository', 'owner/repo', 'succeeded', '2026-12-07 10:14:00' ) ),
			),
		);
		$records                  = $this->present( array( $plugin ), array(), $activity )['activity']['records'];
		self::assertSame( 'Connect package', $records[0]['operation_label'] );
		self::assertSame( 'Booster Demo', $records[0]['package_name'] );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&package=booster-demo/booster-demo.php', $records[0]['package_url'] );
		self::assertSame( 'Dec 6, 2026 19:15', $records[0]['time'] );
		self::assertSame( 'Blueprint apply', $records[1]['operation_label'] );
		self::assertNull( $records[1]['package_url'] );
		self::assertSame( 'wp-pusher-migrator', $records[2]['package_name'] );
		self::assertStringContainsString( 'source plugin database tables', $records[2]['operation_label'] );
		self::assertNull( $records[3]['package_name'] );
		self::assertSame( 'Add-on report', $records[3]['operation_label'] );
		self::assertNull( $records[4]['package_name'] );
		self::assertNull( $records[4]['package_url'] );

		foreach ( array(
			array( 'branch.deploy', 'Deploy' ),
			array( 'package.install', 'Install release' ),
			array( 'webhook.upsert', 'Configure webhook' ),
			array( 'webhook.remove', 'Remove webhook' ),
			array( 'custom.sync_step', 'Custom sync step' ),
		) as list( $op, $label ) ) {
			self::assertSame( $label, OnboardingPresenter::operation_label( $op ) );
		}
	}

	public function test_attention_sorts_critical_first_groups_failures_preserves_provider_code_buckets_and_unadmitted_providers(): void {
		$connection                              = new ActivityConnection();
		$GLOBALS['ran_booster_activity_options'] = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$token                                   = 'gh:repository-1:11111111-1111-4111-8111-111111111111';
		$plugins                                 = array();
		foreach ( array( 'failed', 'review', 'clear', 'untracked' ) as $slug ) {
			$plugin = $this->wp_plugin( "$slug/$slug.php", ucfirst( $slug ) );
			if ( 'untracked' !== $slug ) {
				$plugin->set_adoption_token( $token );
			}
			$plugins[] = $plugin;
		}
		$row                      = fn ( string $type, string $identity, string $status, string $facts, string $sort_at ): object => $this->obj(
			array( 'context_key', 'provider', 'subject_type', 'subject_identity', 'adoption_token', 'correlation', 'status', 'reason', 'sort_at', 'facts' ),
			array( hash( 'sha256', "$type\0$identity\0$token\0" ), 'gh', $type, $identity, $token, 'corr-' . basename( $identity, '.php' ), $status, 'download_timed_out', $sort_at, $facts )
		);
		$connection->read_results = array(
			array(),
			array(
				$row( 'plugin', 'review/review.php', 'incomplete', '{"deployment_attempt_id":41,"deployment_resolved_at":null}', '2026-12-05 11:30:00' ),
				$row( 'plugin', 'failed/failed.php', 'failed', '{"deployment_attempt_id":40}', '2026-12-05 12:15:00' ),
				$row( 'plugin', 'clear/clear.php', 'succeeded', '{"deployment_attempt_id":39}', '2026-12-05 13:00:00' ),
			),
		);
		$cred                     = static fn ( string $provider, string $label, string $stage, string $expires ): array => array(
			'provider'             => $provider,
			'provider_label'       => 'GitHub',
			'label'                => $label,
			'badge_label'          => "badge-$stage",
			'stage'                => $stage,
			'effective_expires_at' => $expires,
			'url'                  => '/credentials?view=credentials&replace_credential=' . $label,
		);
		$credentials              = array(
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
		$result    = $this->present( $plugins, array(), new ActivityStore( $connection ), $credentials );
		$attention = $result['attention'];

		self::assertTrue( $attention['updates_available'] );
		self::assertSame( 5, $attention['total'] );
		self::assertSame( array( true, true, true, false, false ), array_column( $attention['items'], 'critical' ) );
		self::assertSame( array( 'Failed', 'Review', 'GitHub: 2 credentials', 'GitHub: warn', 'GitHub: ent-warn' ), array_column( $attention['items'], 'label' ) );
		self::assertSame( '/credentials?view=credentials', $attention['items'][2]['url'] );
		self::assertSame( 'Dec 29, 2026', $attention['items'][4]['time'] );
		self::assertSame( $result['activity_url'] . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'failed/failed.php' ) ) ), $attention['items'][0]['url'] );
		self::assertSame( $result['activity_url'] . '&attempt=41&reference=corr-review', $attention['items'][1]['url'] );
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
		$connection->read_results = array(
			array(),
			array(
				$row( 'plugin', 'p0/p0.php', 'failed', '{"deployment_attempt_id":1}', '2026-12-05 09:00:00' ),
				$row( 'plugin', 'p1/p1.php', 'failed', '{"deployment_attempt_id":2}', '2026-12-05 14:45:00' ),
				$row( 'theme', 't-a', 'failed', '{"deployment_attempt_id":3}', '2026-12-04 08:15:00' ),
				$row( 'theme', 't-b', 'failed', '{"deployment_attempt_id":4}', '2026-12-05 16:00:00' ),
			),
		);
		$grouped                  = $this->present( $multi_plugins, $theme_rows, new ActivityStore( $connection ) )['attention'];
		self::assertSame( array( '2 plugins', '2 themes' ), array_column( $grouped['items'], 'label' ) );
		self::assertSame( array( '2026-12-05T14:45:00Z', '2026-12-05T16:00:00Z' ), array_column( $grouped['items'], 'time_datetime' ) );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-plugins&attention=failed', $grouped['items'][0]['url'] );
		self::assertSame( 'https://example.test/wp-admin/network/admin.php?page=ran-booster-themes&attention=failed', $grouped['items'][1]['url'] );

		// Unadmitted non-tabbed provider surfaces as critical attention without writing Activity rows.
		$unadmitted = ( new OnboardingPresenter() )->build_overview(
			$this->tabs(),
			'/install',
			'/theme',
			$this->plugins( array() ),
			$this->themes( array() ),
			new ActivityStore( $connection ),
			null,
			array(
				'gl' => array(
					'admitted' => false,
					'message'  => 'Provider "gl" conflict.',
				),
			)
		);
		self::assertSame( array(), $connection->inserted );
		self::assertSame( 'provider', $unadmitted['attention']['items'][0]['type'] );
		self::assertTrue( $unadmitted['attention']['items'][0]['critical'] );
		self::assertStringContainsString( 'panel=installation', $unadmitted['attention']['items'][0]['url'] );
	}

	/**
	 * @param list<string> $keys
	 * @param list<mixed>  $values
	 */
	private function obj( array $keys, array $values ): object {
		return (object) array_combine( $keys, $values );
	}

	private function wp_plugin( string $id, string $name ): Plugin {
		$fields         = array_fill_keys( array( 'PluginURI', 'Version', 'Description', 'Author', 'AuthorURI', 'TextDomain', 'DomainPath', 'Title', 'AuthorName' ), '' );
		$fields['Name'] = $name;
		return Plugin::from_wp_array( $id, $fields + array( 'Network' => false ) );
	}

	/** @return list<array{key: string, label: string, url: string, active: bool, provider: bool}> */
	private function tabs(): array {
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
		return $tabs;
	}

	/** @param list<Plugin> $packages */
	private function plugins( array $packages ): PluginRepository {
		return new class( $packages ) extends PluginRepository {
			/** @param list<Plugin> $packages */
			public function __construct( private array $packages ) {}
			public function all_booster_plugins(): array {
				return $this->packages;
			}
		};
	}

	/** @param list<Theme> $packages */
	private function themes( array $packages ): ThemeRepository {
		return new class( $packages ) extends ThemeRepository {
			/** @param list<Theme> $packages */
			public function __construct( private array $packages ) {}
			public function all_booster_themes(): array {
				$result = array();
				foreach ( $this->packages as $i => $pkg ) {
					$result[ 'theme-' . $i ] = $pkg;
				}
				return $result;
			}
		};
	}

	/**
	 * @param list<Plugin>                                                                                                                                      $plugins
	 * @param list<Theme>                                                                                                                                       $themes
	 * @param array{status:string,total:?int,items:list<array{provider?:string,provider_label:string,label:string,badge_label:string,stage:string,url:string,effective_expires_at?:?string}>}|null $credentials
	 * @return array<string, mixed>
	 */
	private function present( array $plugins, array $themes, ?ActivityStore $activity = null, ?array $credentials = null ): array {
		return ( new OnboardingPresenter() )->build_overview( $this->tabs(), '/install-plugin', '/install-theme', $this->plugins( $plugins ), $this->themes( $themes ), $activity, array( 'ready' => true ), array(), $credentials );
	}
}
