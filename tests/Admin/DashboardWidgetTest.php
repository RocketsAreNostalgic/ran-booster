<?php
/**
 * Behavioral tests for the read-only WordPress Dashboard status widget (#2104).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\AdminTabRegistry;
use RAN\Admin\Component\AdminIcon;
use RAN\Admin\Component\NoticeIcon;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\DatabaseCompatibilityNotice;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\ProviderTabLinks;
use RAN\Admin\SecretsRuntimeAvailabilityNotice;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\Plugin;
use RAN\RepositoryProvider\Admin\ProviderAdminMetadata;
use RAN\RepositoryProvider\ProviderCode;
use RAN\RepositoryProvider\ProviderMetadata;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\RepositoryProvider\RepositoryProvider;
use RAN\Secrets\SecretsStorageProvisioner;
use RAN\Secrets\SecretsStorageProvisioningResult;
use RAN\Storage\PackageStorageFailure;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Support\AssertsMarkupStrings;
use RAN\Theme;
use RAN\Webhook\WebhookStateStore;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once __DIR__ . '/../Activity/ActivityWordPressFunctions.php';
require_once __DIR__ . '/../Activity/ActivityConnection.php';

/** Contracts for WP Dashboard status widget registration, asset budget, projection, and rendering. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class DashboardWidgetTest extends TestCase {
	use AssertsMarkupStrings;

	#[Before]
	public function set_up_widget_globals(): void {
		$GLOBALS['ran_booster_repository_admin_inline_styles'] = array();
		$GLOBALS['ran_booster_runtime_actions']                = array();
		$GLOBALS['ran_booster_test_capabilities']              = array( 'manage_options' => true );
		$GLOBALS['ran_booster_admin_test_translations']        = array();
		$GLOBALS['ran_booster_activity_options']               = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_asset_test_enqueued_styles']     = array();
		$GLOBALS['ran_booster_asset_test_enqueued_scripts']    = array();
	}

	#[After]
	public function tear_down_widget_globals(): void {
		unset( $GLOBALS['ran_booster_repository_admin_inline_styles'], $GLOBALS['ran_booster_runtime_actions'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_admin_test_translations'], $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_asset_test_enqueued_styles'], $GLOBALS['ran_booster_asset_test_enqueued_scripts'], $GLOBALS['ran_booster_package_view_multisite'] );
	}

	public function test_init_hooks_dashboard_setup_and_non_admin_cannot_register_or_render(): void {
		$booster = $this->widget_booster( new CoreContainer() );
		$booster->init();
		self::assertContains( 'wp_dashboard_setup', array_column( $GLOBALS['ran_booster_runtime_actions'], 'hook' ) );

		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => false );
		$booster->register_dashboard_widget();
		self::assertSame( array(), $booster->registered );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_inline_styles'] );

		ob_start();
		$booster->render_dashboard_widget();
		self::assertSame( '', (string) ob_get_clean() );
	}

	public function test_admin_registration_uses_plain_text_title_and_scoped_inline_css_budget(): void {
		require_once __DIR__ . '/BoosterAssetsWordPressFunctions.php';

		$container     = new CoreContainer();
		$hidden_notice = new class() {
			public function should_render(): bool {
				return false;
			}
		};
		foreach ( array( CredentialExpiryNotice::class, DeploymentAdminPresenter::class, SecretsRuntimeAvailabilityNotice::class, DatabaseCompatibilityNotice::class, CoreSelfUpdateDevelopmentNotice::class, GitHubSupplierNotice::class ) as $notice_class ) {
			$container->bind( $notice_class, $hidden_notice );
		}
		$booster               = $this->widget_booster( $container );
		$booster->booster_path = dirname( __DIR__, 2 ) . '/';
		$booster->booster_url  = 'https://example.test/wp-content/plugins/ran-booster/';
		$booster->register_dashboard_widget();
		$booster->load_scripts( 'index.php' );

		self::assertCount( 1, $booster->registered );
		self::assertSame( 'ran_booster_dashboard_widget', $booster->registered[0]['widget_id'] );
		self::assertSame( 'RAN Booster', $booster->registered[0]['widget_name'] );
		self::assertStringNotContainsString( '<', $booster->registered[0]['widget_name'] );
		self::assertIsCallable( $booster->registered[0]['callback'] );

		$inline = $GLOBALS['ran_booster_repository_admin_inline_styles']['dashboard'] ?? array();
		self::assertCount( 1, $inline );
		self::assertStringStartsWith( '#ran_booster_dashboard_widget{', $inline[0] );
		self::assert_omits_all( $inline[0], array( '--ran-dash-mark', '.postbox-header>h2', '.postbox-header>h2::before', 'mask:', 'forced-color-adjust:none', '.ran-booster-dash__alert.is-error' ) );
		self::assert_contains_all( $inline[0], array( '#10364e', '.ran-booster-dash__alerts ul{display:grid;gap:6px}', '.ran-booster-dash__alert--warning', '.ran-booster-dash__alert--error', '.ran-booster-dash__alert--info', 'grid-template-columns:minmax(0,1fr) auto', '@container (max-width:260px)', 'flex-wrap:wrap', 'max-inline-size:100%', '@container (max-width:240px)', '.inside,.ran-booster-dash,.ran-booster-dash__footer{border-end-start-radius:inherit;border-end-end-radius:inherit}', '@media (forced-colors:active)', '.ran-booster-dash__tiles .rbd-th svg{color:LinkText}', '.ran-booster-dash h3 svg,.ran-booster-dash__alert svg,.ran-booster-dash__activity .rbd-ao svg{color:CanvasText}', '.ran-booster-dash__alert{border-color:CanvasText;border-inline-start-color:Highlight;background:Canvas;color:CanvasText}', 'Canvas', 'CanvasText', 'LinkText', 'Highlight' ) );
		self::assertSame( 2, substr_count( $inline[0], '#10364e' ) );
		self::assertStringNotContainsString( '#12395b', $inline[0] );
		self::assertDoesNotMatchRegularExpression( '/overflow(?:-[xy]|-inline|-block)?\s*:\s*(?:hidden|clip)\b/i', $inline[0] );
		self::assertLessThan( 6000, strlen( $inline[0] ) );
		self::assertSame( array( 'ran-booster-menu' ), $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
	}

	public function test_healthy_widget_omits_alerts_and_renders_counts_last_three_activity_and_footer(): void {
		$activity  = $this->activity_store(
			array(
				$this->activity_row( 'succeeded', 'package.update', 'plugin', 'acme/acme.php', '2026-12-18 09:30:00' ),
				$this->activity_row( 'failed', 'deploy', 'plugin', 'beta/beta.php', '2026-12-18 09:20:00' ),
				$this->activity_row( 'needs_attention', 'package.install', 'theme', 'starter-theme', '2026-12-18 09:10:00' ),
				$this->activity_row( 'queued', 'branch.check', 'plugin', 'older/older.php', '2026-12-18 09:00:00' ),
			)
		);
		$presenter = new OnboardingPresenter();
		$payload   = $presenter->build_dashboard_widget(
			$this->plugins_repo( array( Plugin::from_wp_array( 'acme/acme.php', array( 'Name' => 'Acme Plugin' ) ), Plugin::from_wp_array( 'beta/beta.php', array( 'Name' => 'Beta Plugin' ) ) ) ),
			$this->themes_repo( array() ),
			$activity,
			array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY ),
			array(
				'status' => 'captured',
				'total'  => 0,
				'items'  => array(),
			),
			$this->webhook_store( array() ),
			'1.0.0-beta.60'
		);
		$html      = $this->render( $presenter, $payload );

		self::assertSame( array(), $payload['alerts'] );
		self::assertNull( $payload['alert_tone'] );
		self::assertCount( 3, $payload['activity']['records'] );
		self::assert_omits_all( $html, array( 'ran-booster-dash__alert', '<form', '<input', '<h1', '<h2', 'older/older.php' ) );
		self::assert_contains_all( $html, array( '<h3>' . AdminIcon::markup( 'history', '', 15 ) . '<span>Recent activity</span></h3>', AdminIcon::markup( 'blocks', '', 18 ), AdminIcon::markup( 'site-frame', '', 18 ), AdminIcon::markup( 'sync', '', 13 ), AdminIcon::markup( 'tag', '', 13 ), 'page=ran-booster-plugins', 'page=ran-booster-themes', '<span class="rbd-c">2</span>', '<span class="rbd-c is-muted">0</span>', 'data-ran-booster-activity-tone="ok"', 'data-ran-booster-activity-tone="error"', 'is-stable-intent', 'is-high-intent', '>Succeeded<', '>Failed<', '>Needs attention<', 'Acme Plugin', '<time class="rbd-at" datetime="2026-12-18T09:30:00Z">', '<nav aria-label="RAN Booster quick links">', '>Open Overview<', '>View activity<', '<span class="rbd-ver">v1.0.0-beta.60</span>' ) );
		self::assertSame( 3, substr_count( $html, 'data-ran-booster-activity-tone=' ) );
		$footer_pos = strpos( $html, 'class="ran-booster-dash__footer"' );
		self::assertIsInt( $footer_pos );
		self::assertStringNotContainsString( '<svg', substr( $html, $footer_pos ) );
	}

	public function test_unknown_counts_and_empty_activity_render_fallbacks(): void {
		$presenter = new OnboardingPresenter();
		$payload   = $presenter->build_dashboard_widget( $this->plugins_repo( null ), $this->themes_repo( null ), $this->activity_store( array() ), array( 'status' => SecretsStorageProvisioningResult::SETUP_AVAILABLE ) );
		$html      = $this->render( $presenter, $payload );

		self::assertNull( $payload['inventory']['plugins'] );
		self::assertNull( $payload['inventory']['themes'] );
		self::assertSame( array(), $payload['alerts'] );
		self::assertSame( 2, substr_count( $html, 'rbd-c is-unknown">Unknown<' ) );
		self::assert_contains_all( $html, array( 'class="ran-booster-dash__empty"', 'No recent activity yet.', 'page=ran-booster&amp;tab=overview' ) );
	}

	public function test_degraded_alerts_and_superseded_webhook_rejection_prevent_secret_or_path_leakage(): void {
		$presenter = new OnboardingPresenter();
		$expiry    = array(
			'status' => 'captured',
			'total'  => 2,
			'items'  => array(
				array(
					'provider'       => 'gh',
					'provider_label' => 'GitHub',
					'label'          => 'Deploy PAT',
					'badge_label'    => 'Expired',
					'stage'          => 'expired',
					'url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_1',
				),
				array(
					'provider'       => 'gh',
					'provider_label' => 'GitHub',
					'label'          => 'Backup PAT',
					'badge_label'    => 'Expires in 3 days',
					'stage'          => 'urgent',
					'url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh&view=credentials&replace_credential=cred_2',
				),
			),
		);
		$rejection = $this->rejected_webhook( 'gh', 'signature_mismatch' );
		$payload   = $this->empty_widget( $presenter, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION, $expiry, $this->webhook_store( $rejection ) );
		$html      = $this->render( $presenter, $payload );

		self::assertSame( 'error', $payload['alert_tone'] );
		self::assertSame( array( 'storage_unavailable', 'credential_expired', 'credential_expiring', 'webhook_rejected' ), array_column( $payload['alerts'], 'id' ) );
		self::assert_contains_all( $html, array( '<div class="ran-booster-dash__alerts" role="region" aria-label="Booster alerts">', 'class="ran-booster-dash__alert ran-booster-dash__alert--error"', 'class="ran-booster-dash__alert ran-booster-dash__alert--warning"', 'Secure credential storage is unavailable.', '1 credential expired.', '1 credential expiring soon.', 'Webhook rejected (signature_mismatch).', 'Review', 'page=ran-booster&amp;tab=gh&amp;panel=push-to-deploy' ) );
		self::assertSame( 1, substr_count( $html, 'role="region" aria-label="Booster alerts"' ) );
		self::assertSame( 2, substr_count( $html, 'class="ran-booster-dash__alert ran-booster-dash__alert--error"' ) );
		self::assertSame( 2, substr_count( $html, 'class="ran-booster-dash__alert ran-booster-dash__alert--warning"' ) );
		self::assertSame( 2, substr_count( $html, NoticeIcon::status_markup( 'error', 'rbd-ai', 18 ) ) );
		self::assertSame( 2, substr_count( $html, NoticeIcon::status_markup( 'warning', 'rbd-ai', 18 ) ) );
		self::assert_omits_all( $html, array( 'Troubleshoot', 'ran-booster-dash__alert is-error' ) );

		$superseded = $rejection + array(
			'gh:1319710' => array(
				'schema_version'          => 6,
				'last_verified_at'        => '2026-12-18T08:31:00Z',
				'last_verified_secret_id' => 'wh_abcdef0123456789abcdef01',
				'created_secret_id'       => null,
				'created_secret_revision' => null,
			),
		);
		$recovered  = $this->empty_widget( $presenter, webhooks: $this->webhook_store( $superseded ) );
		self::assertSame( array(), $recovered['alerts'] );
		self::assertStringNotContainsString( 'ran-booster-dash__alert', $this->render( $presenter, $recovered ) );
	}

	public function test_booster_render_dashboard_widget_reads_bound_services_without_path_leakage(): void {
		$container = new CoreContainer();
		$container->bind( PluginRepository::class, $this->plugins_repo( array( Plugin::from_wp_array( 'acme/acme.php', array( 'Name' => 'Acme' ) ) ) ) );
		$container->bind( ThemeRepository::class, $this->themes_repo( array( 'starter' => new Theme() ) ) );
		$container->bind(
			SecretsStorageProvisioner::class,
			new class() extends SecretsStorageProvisioner {
				public function status(): SecretsStorageProvisioningResult {
					return SecretsStorageProvisioningResult::storage_needs_attention( '/srv/private/leaked-path/secrets.enc', SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
				}
			}
		);
		$container->bind( WebhookStateStore::class, $this->webhook_store( $this->rejected_webhook( 'gh', 'signature_missing', '2026-12-18T09:00:00Z' ) ) );

		$html = $this->render_booster_widget( $container );
		self::assert_contains_all( $html, array( 'Secure credential storage is unavailable.', 'Webhook rejected (signature_missing).', '<span class="rbd-c">1</span>' ) );
		self::assertStringNotContainsString( '/srv/private/leaked-path', $html );
	}

	public function test_webhook_rejection_alert_never_links_to_an_unavailable_provider_tab(): void {
		$github = $this->createStub( RepositoryProvider::class );
		$github->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', new ProviderAdminMetadata( array(), array() ) ) );
		$providers = new ProviderRegistry( array( $github ) );
		$links     = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( $providers ) );
		$presenter = new OnboardingPresenter( provider_tab_links: $links );

		$available = $this->empty_widget( $presenter, webhooks: $this->webhook_store( $this->rejected_webhook( 'gh', 'signature_mismatch' ) ) );
		self::assertStringContainsString( 'page=ran-booster&tab=gh&panel=push-to-deploy', $available['alerts'][0]['url'] );

		$deactivated_store = $this->webhook_store( $this->rejected_webhook( 'bb', 'signature_mismatch' ) );
		$deactivated       = $this->empty_widget( $presenter, webhooks: $deactivated_store );
		self::assertStringEndsWith( 'admin.php?page=ran-booster-extensions', $deactivated['alerts'][0]['url'] );
		self::assertStringNotContainsString( 'tab=bb', $deactivated['alerts'][0]['url'] );

		$third_party_cases = array(
			'single-site plugins'   => array( 'signature_mismatch', 'activate_plugins', true, false, 'https://example.test/wp-admin/plugins.php', 'Open Plugins', '' ),
			'network plugins'       => array( 'signature_mismatch', 'manage_network_plugins', true, true, 'https://example.test/wp-admin/network/plugins.php', 'Open Plugins', null ),
			'installation fallback' => array( 'signature_mismatch', 'manage_network_plugins', false, true, 'page=ran-booster&tab=troubleshooting&panel=installation', 'Review', null ),
			'activity fallback'     => array( 'secret_invalid', 'manage_network_plugins', false, true, 'page=ran-booster&tab=troubleshooting&panel=activity', 'Review', null ),
		);
		foreach ( $third_party_cases as $label => [$reason, $plugin_cap, $can_plugins, $multisite, $expected_url, $expected_label, $expected_context] ) {
			$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
			$GLOBALS['ran_booster_test_capabilities']      = array(
				'manage_options' => true,
				$plugin_cap      => $can_plugins,
			);
			$alert = $this->empty_widget( $presenter, webhooks: $this->webhook_store( $this->rejected_webhook( 'zz', $reason ) ) )['alerts'][0];
			if ( str_starts_with( $expected_url, 'https://' ) ) {
				self::assertSame( $expected_url, $alert['url'], $label );
			} else {
				self::assertStringEndsWith( $expected_url, $alert['url'], $label );
			}
			self::assertSame( $expected_label, $alert['action_label'], $label );
			if ( null !== $expected_context ) {
				self::assertSame( $expected_context, $alert['action_context'], $label );
			}
		}
		unset( $GLOBALS['ran_booster_package_view_multisite'] );
		$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );

		$container = new CoreContainer();
		$container->bind( PluginRepository::class, $this->plugins_repo( array() ) );
		$container->bind( ThemeRepository::class, $this->themes_repo( array() ) );
		$container->bind( ProviderTabLinks::class, $links );
		$container->bind( WebhookStateStore::class, $deactivated_store );

		$html = $this->render_booster_widget( $container );
		self::assertStringContainsString( 'admin.php?page=ran-booster-extensions"', $html );
		self::assertStringNotContainsString( 'tab=bb', $html );
	}

	public function test_unavailable_managed_packages_surface_exception_only_widget_alerts_with_capability_gating_and_storage_resilience(): void {
		$presenter = new OnboardingPresenter();
		$record    = static fn ( string $id ): array => array(
			'identifier' => $id,
			'repository' => 'org/broken',
			'provider'   => 'gh',
			'source'     => 'release_asset',
		);

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
		$payload                                  = $presenter->build_dashboard_widget(
			$this->plugins_repo( array(), array( $record( 'broken/plugin.php' ) ) ),
			$this->themes_repo( array(), array( $record( 'theme-a' ), $record( 'theme-b' ) ) ),
			null,
			array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY )
		);
		$html                                     = $this->render( $presenter, $payload );

		self::assertSame( 'warning', $payload['alert_tone'] );
		self::assertSame( array( 'unavailable_plugins', 'unavailable_themes' ), array_column( $payload['alerts'], 'id' ) );
		self::assertSame( '1 managed plugin is missing or unreadable.', $payload['alerts'][0]['message'] );
		self::assertStringEndsWith( 'page=ran-booster-plugins&package=broken%2Fplugin.php', $payload['alerts'][0]['url'] );
		self::assertSame( '2 managed themes are missing or unreadable.', $payload['alerts'][1]['message'] );
		self::assertStringEndsWith( 'page=ran-booster-themes', $payload['alerts'][1]['url'] );
		self::assert_contains_all( $html, array( '<div class="ran-booster-dash__alerts" role="region" aria-label="Booster alerts">', 'class="ran-booster-dash__alert ran-booster-dash__alert--warning"', '1 managed plugin is missing or unreadable.', '2 managed themes are missing or unreadable.', 'unavailable managed plugins', 'unavailable managed themes', 'page=ran-booster-plugins&amp;package=broken%2Fplugin.php', 'page=ran-booster-themes' ) );
		self::assertSame( 2, substr_count( $html, 'class="ran-booster-dash__alert ran-booster-dash__alert--warning"' ) );

		$single_theme = $presenter->build_dashboard_widget(
			$this->plugins_repo( array() ),
			$this->themes_repo( array(), array( $record( 'broken-theme' ) ) ),
			null,
			array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY )
		);
		self::assertStringEndsWith( 'page=ran-booster-themes&package=broken-theme', $single_theme['alerts'][0]['url'] );

		$GLOBALS['ran_booster_test_capabilities'] = array(
			'manage_options' => true,
			'update_plugins' => false,
			'update_themes'  => false,
		);
		$gated                                    = $presenter->build_dashboard_widget(
			$this->plugins_repo( array(), array( $record( 'broken/plugin.php' ) ) ),
			$this->themes_repo( array(), array( $record( 'broken-theme' ) ) ),
			null,
			array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY )
		);
		self::assertStringEndsWith( 'page=ran-booster-plugins', $gated['alerts'][0]['url'] );
		self::assertStringEndsWith( 'page=ran-booster-themes', $gated['alerts'][1]['url'] );

		// Storage failures on unavailable_managed_records() never fatal the widget and omit unavailable alerts.
		$resilient = $presenter->build_dashboard_widget(
			$this->plugins_repo( array(), PackageStorageFailure::query_failed() ),
			$this->themes_repo( array(), new InvalidArgumentException( 'Malformed record' ) ),
			null,
			array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY )
		);
		self::assertSame( array(), $resilient['alerts'] );
		self::assertNull( $resilient['alert_tone'] );
		self::assertSame( 0, $resilient['inventory']['plugins'] );
		self::assertSame( 0, $resilient['inventory']['themes'] );
	}

	public function test_mixed_severity_alerts_render_individual_banners_with_distinct_tones_and_icons(): void {
		$presenter           = new OnboardingPresenter();
		$payload             = $this->empty_widget( $presenter, SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION );
		$payload['alerts'][] = array(
			'id'             => 'advisory_warning_RAN-WARN-1',
			'severity'       => 'warning',
			'message'        => 'Compatibility warning for PHP 8.5.',
			'action_label'   => 'Review',
			'action_context' => 'security advisory in Booster Overview',
			'url'            => $payload['overview_url'],
		);
		$payload['alerts'][] = array(
			'id'             => 'advisory_notice_RAN-NOTE-1',
			'severity'       => 'warning',
			'message'        => 'Upcoming WordPress 7.2 support note.',
			'action_label'   => 'Read advisory',
			'action_context' => '',
			'url'            => 'https://github.com/RocketsAreNostalgic/ran-booster/security/advisories/GHSA-1111-2222-3333',
		);

		$html = $this->render( $presenter, $payload );
		self::assertSame( 1, substr_count( $html, '<div class="ran-booster-dash__alerts" role="region" aria-label="Booster alerts">' ) );
		self::assertSame( 1, substr_count( $html, '<li class="ran-booster-dash__alert ran-booster-dash__alert--error">' ) );
		self::assertSame( 1, substr_count( $html, '<li class="ran-booster-dash__alert ran-booster-dash__alert--warning">' ) );
		self::assertSame( 1, substr_count( $html, '<li class="ran-booster-dash__alert ran-booster-dash__alert--info">' ) );
		self::assertSame( 1, substr_count( $html, NoticeIcon::status_markup( 'error', 'rbd-ai', 18 ) ) );
		self::assertSame( 1, substr_count( $html, NoticeIcon::status_markup( 'warning', 'rbd-ai', 18 ) ) );
		self::assertSame( 1, substr_count( $html, NoticeIcon::status_markup( 'info', 'rbd-ai', 18 ) ) );
		self::assert_contains_all( $html, array( 'Secure credential storage is unavailable.', 'Compatibility warning for PHP 8.5.', 'Upcoming WordPress 7.2 support note.', 'Read advisory', '(opens in a new tab)' ) );
	}

	/**
	 * @param array{status: string, total: int|null, items: list<array{provider?: string, provider_label: string, label: string, badge_label: string, stage: string, url: string, effective_expires_at?: string|null}>}|null $expiry
	 * @return array<string, mixed>
	 */
	private function empty_widget( OnboardingPresenter $presenter, string $storage_status = SecretsStorageProvisioningResult::STORAGE_HEALTHY, ?array $expiry = null, ?WebhookStateStore $webhooks = null ): array {
		return $presenter->build_dashboard_widget( $this->plugins_repo( array() ), $this->themes_repo( array() ), null, array( 'status' => $storage_status ), $expiry, $webhooks );
	}

	private function render_booster_widget( CoreContainer $container ): string {
		$booster               = new Booster( $container );
		$booster->booster_path = dirname( __DIR__, 2 ) . '/';
		ob_start();
		$booster->render_dashboard_widget();

		return (string) ob_get_clean();
	}

	/** @return array<string, array{schema_version: int, reason: string, rejected_at: string}> */
	private function rejected_webhook( string $provider, string $reason, string $rejected_at = '2026-12-18T08:30:00Z' ): array {
		return array(
			'@rejected:' . $provider => array(
				'schema_version' => 6,
				'reason'         => $reason,
				'rejected_at'    => $rejected_at,
			),
		);
	}

	/** @return Booster&object{registered: list<array{widget_id: string, widget_name: string, callback: callable}>} */
	private function widget_booster( CoreContainer $container ): Booster {
		return new class( $container ) extends Booster {
			/** @var list<array{widget_id: string, widget_name: string, callback: callable}> */
			public array $registered = array();
			protected function add_dashboard_widget( string $widget_id, string $widget_name, callable $callback ): bool {
				$this->registered[] = array(
					'widget_id'   => $widget_id,
					'widget_name' => $widget_name,
					'callback'    => $callback,
				);
				return true;
			}
		};
	}

	/** @param array<string, mixed> $payload */
	private function render( OnboardingPresenter $presenter, array $payload ): string {
		ob_start();
		// @phpstan-ignore argument.type (Test fixture constructs the exact presenter payload shape.)
		$presenter->render_dashboard_widget( $payload );
		return (string) ob_get_clean();
	}

	/**
	 * @param list<Plugin>|null                                                                       $items
	 * @param list<array{identifier:string,repository:string,provider:string,source:string}>|\Throwable $unavailable
	 */
	private function plugins_repo( ?array $items, array|\Throwable $unavailable = array() ): PluginRepository {
		$repo = $this->createStub( PluginRepository::class );
		if ( $unavailable instanceof \Throwable ) {
			$repo->method( 'unavailable_managed_records' )->willThrowException( $unavailable );
		} else {
			$repo->method( 'unavailable_managed_records' )->willReturn( $unavailable );
		}
		foreach ( array( 'unavailable_managed_adoption_records', 'all_deployment_plugins', 'support_snapshot', 'recovery_record', 'native_recovery_record', 'has_management_record', 'has_managed_folder' ) as $unused_method ) {
			$repo->method( $unused_method )->willThrowException( new LogicException( 'The dashboard widget must not call ' . $unused_method . '().' ) );
		}
		if ( null === $items ) {
			$repo->method( 'all_booster_plugins' )->willThrowException( new RuntimeException( 'Plugin store unavailable.' ) );
		} else {
			$repo->method( 'all_booster_plugins' )->willReturn( $items );
		}
		return $repo;
	}

	/**
	 * @param array<string, Theme>|null                                                               $items
	 * @param list<array{identifier:string,repository:string,provider:string,source:string}>|\Throwable $unavailable
	 */
	private function themes_repo( ?array $items, array|\Throwable $unavailable = array() ): ThemeRepository {
		$repo = $this->createStub( ThemeRepository::class );
		if ( $unavailable instanceof \Throwable ) {
			$repo->method( 'unavailable_managed_records' )->willThrowException( $unavailable );
		} else {
			$repo->method( 'unavailable_managed_records' )->willReturn( $unavailable );
		}
		foreach ( array( 'unavailable_managed_adoption_records', 'all_deployment_themes', 'support_snapshot', 'recovery_record', 'native_recovery_record', 'has_management_record', 'has_managed_folder' ) as $unused_method ) {
			$repo->method( $unused_method )->willThrowException( new LogicException( 'The dashboard widget must not call ' . $unused_method . '().' ) );
		}
		if ( null === $items ) {
			$repo->method( 'all_booster_themes' )->willThrowException( new RuntimeException( 'Theme store unavailable.' ) );
		} else {
			$repo->method( 'all_booster_themes' )->willReturn( $items );
		}
		return $repo;
	}

	/** @param list<object> $rows */
	private function activity_store( array $rows ): ActivityStore {
		$db               = new ActivityConnection();
		$db->read_results = array( $rows );
		return new ActivityStore( $db );
	}

	private function activity_row( string $status, string $operation, string $subject_type, string $subject_identity, string $sort_at ): object {
		return (object) array(
			'operation'        => $operation,
			'subject_type'     => $subject_type,
			'subject_identity' => $subject_identity,
			'status'           => $status,
			'sort_at'          => $sort_at,
		);
	}

	/** @param array<string, mixed> $stored */
	private function webhook_store( array $stored ): WebhookStateStore {
		return new WebhookStateStore(
			static fn (): bool => true,
			static fn (): array => array(
				'exists' => array() !== $stored,
				'value'  => $stored,
			)
		);
	}
}
