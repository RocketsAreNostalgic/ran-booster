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

require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';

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
				'disabled'   => 1,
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
				'disabled'   => null,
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
						'operation' => 'release.check',
						'status'    => 'succeeded',
						'sort_at'   => '2026-10-30 12:00:00',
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
		// 2 update tiles (Failed, Review) + 4 credential buckets (GitHub expired grouped, GitHub urgent, Bitbucket expired, Bitbucket urgent) + 1 warning = 7 tiles; capped at 5.
		self::assertSame( 7, $attention['total'] );
		self::assertSame( 1, $attention['hidden_critical'] );
		self::assertSame(
			array( 'Failed', 'Review', 'GitHub: 2 credentials', 'GitHub: urgent-token', 'Bitbucket: expired-token' ),
			array_column( $attention['items'], 'label' )
		);
		// Update failure reads "Update failed" alone with no cause suffix; credential rows use "Credential expired" / "Credential expiring".
		self::assertSame(
			array( 'Update failed', 'Needs review', 'Credential expired', 'Credential expiring', 'Credential expired' ),
			array_column( $attention['items'], 'badge' )
		);
		self::assertSame(
			array( '2026-12-05 12:15:00', '2026-12-05 11:30:00', '2026-11-01', '2026-12-08', '2026-11-05' ),
			array_column( $attention['items'], 'time' )
		);
		self::assertSame( array( true, true, true, true, true ), array_column( $attention['items'], 'critical' ) );
		self::assertSame( $result['activity_url'] . '&activity_package=' . rawurlencode( (string) wp_json_encode( array( 'gh', 'plugin', 'failed/failed.php' ) ) ), $attention['items'][0]['url'] );
		self::assertSame( $result['activity_url'] . '&attempt=41&reference=corr-review', $attention['items'][1]['url'] );
		self::assertSame( '/credentials?view=credentials', $attention['items'][2]['url'], 'Grouped credential tile opens the provider credentials list without replace_credential.' );
		self::assertSame( $credentials, $result['credential_expiry'] );
		self::assertSame( $result['activity_url'], $attention['more_url'], 'Hidden credential rows alone keep Activity.' );
		$keys = array_map( static fn ( string $slug ): string => hash( 'sha256', "plugin\0$slug/$slug.php\0$token\0" ), array( 'failed', 'review', 'clear' ) );
		self::assertSame( $keys, $connection->prepared[ count( $connection->prepared ) - 1 ]['args'] ?? null );

		$result = $this->present( $this->plugins( $plugins ), $this->themes( array() ), null, $credentials );
		self::assertFalse( $result['attention']['updates_available'] );
		self::assertSame(
			array( 'Credential expired', 'Credential expiring', 'Credential expired', 'Credential expiring', 'Credential expiring' ),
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
				public function get_identifier(): mixed {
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
		$attention                = $this->present( $this->plugins( $plugins ), $this->themes( $themes ), new ActivityStore( $connection ) )['attention'];

		self::assertSame( 2, $attention['total'] );
		self::assertSame( '3 plugins', $attention['items'][0]['label'] );
		self::assertSame( 'Update failed', $attention['items'][0]['badge'] );
		self::assertSame( '2026-12-05 14:45:00', $attention['items'][0]['time'] );
		self::assertStringEndsWith( 'admin.php?page=ran-booster-plugins&attention=failed', $attention['items'][0]['url'] );

		self::assertSame( '2 themes', $attention['items'][1]['label'] );
		self::assertSame( 'Update failed', $attention['items'][1]['badge'] );
		self::assertSame( '2026-12-05 16:00:00', $attention['items'][1]['time'] );
		self::assertStringEndsWith( 'admin.php?page=ran-booster-themes&attention=failed', $attention['items'][1]['url'] );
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
			'branch_sources'     => array(
				'plugin' => 3,
				'theme'  => 1,
			),
			'prerelease_sources' => array(
				'plugin' => 0,
				'theme'  => 0,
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
	 * @param array{status:string,total:?int,items:list<array{provider_label:string,label:string,badge_label:string,stage:string,url:string}>}|null $credentials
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
}
