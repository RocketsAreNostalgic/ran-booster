<?php
/**
 * Behavioral tests for the read-only WordPress Dashboard status widget (#2104).
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\AdminTabRegistry;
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
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Activity\ActivityConnection;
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

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$GLOBALS['ran_booster_repository_admin_inline_styles'] = array();
		$GLOBALS['ran_booster_runtime_actions']                = array();
		$GLOBALS['ran_booster_test_capabilities']              = array( 'manage_options' => true );
		$GLOBALS['ran_booster_admin_test_translations']        = array();
		$GLOBALS['ran_booster_activity_options']               = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_asset_test_enqueued_styles']     = array();
		$GLOBALS['ran_booster_asset_test_enqueued_scripts']    = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		unset( $GLOBALS['ran_booster_repository_admin_inline_styles'], $GLOBALS['ran_booster_runtime_actions'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_admin_test_translations'], $GLOBALS['ran_booster_activity_options'], $GLOBALS['ran_booster_asset_test_enqueued_styles'], $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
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
		foreach ( array( '.postbox-header>h2{display:inline-flex;align-items:center;justify-content:flex-start;gap:7px}', '.postbox-header>h2::before', 'mask:', '18px', '#12395b', 'grid-template-columns:minmax(0,1fr) auto', '@container (max-width:260px)', 'flex-wrap:wrap', 'max-inline-size:100%', '@container (max-width:240px)', '@media (forced-colors:active)', '.ran-booster-dash__tiles .rbd-th svg{color:LinkText}', '.ran-booster-dash h3 svg,.ran-booster-dash__activity .rbd-ao svg{color:CanvasText}', '.ran-booster-dash__alert.is-error', 'CanvasText', 'LinkText', 'Highlight' ) as $needle ) {
			self::assertStringContainsString( $needle, $inline[0] );
		}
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
			$this->plugins_repo( array( $this->plugin( 'acme/acme.php', 'Acme Plugin' ), $this->plugin( 'beta/beta.php', 'Beta Plugin' ) ) ),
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
		foreach ( array( 'ran-booster-dash__alert', '<form', '<input', '<h1', '<h2', 'older/older.php' ) as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $html );
		}
		foreach ( array( '<h3>' . \RAN\Admin\Component\AdminIcon::markup( 'history', '', 15 ) . '<span>Recent activity</span></h3>', \RAN\Admin\Component\AdminIcon::markup( 'blocks', '', 18 ), \RAN\Admin\Component\AdminIcon::markup( 'site-frame', '', 18 ), \RAN\Admin\Component\AdminIcon::markup( 'sync', '', 13 ), \RAN\Admin\Component\AdminIcon::markup( 'tag', '', 13 ), 'page=ran-booster-plugins', 'page=ran-booster-themes', '<span class="rbd-c">2</span>', '<span class="rbd-c is-muted">0</span>', 'data-ran-booster-activity-tone="ok"', 'data-ran-booster-activity-tone="error"', 'is-stable-intent', 'is-high-intent', '>Succeeded<', '>Failed<', '>Needs attention<', 'Acme Plugin', '<time class="rbd-at" datetime="2026-12-18T09:30:00Z">', '<nav aria-label="RAN Booster quick links">', '>Open Overview<', '>View activity<', '<span class="rbd-ver">v1.0.0-beta.60</span>' ) as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}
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
		self::assertStringContainsString( 'class="ran-booster-dash__empty"', $html );
		self::assertStringContainsString( 'No recent activity yet.', $html );
		self::assertStringContainsString( 'page=ran-booster&amp;tab=overview', $html );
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
		$rejection = array(
			'@rejected:gh' => array(
				'schema_version' => 6,
				'reason'         => 'signature_mismatch',
				'rejected_at'    => '2026-12-18T08:30:00Z',
			),
		);
		$payload   = $presenter->build_dashboard_widget( $this->plugins_repo( array() ), $this->themes_repo( array() ), null, array( 'status' => SecretsStorageProvisioningResult::STORAGE_NEEDS_ATTENTION ), $expiry, $this->webhook_store( $rejection ) );
		$html      = $this->render( $presenter, $payload );

		self::assertSame( 'error', $payload['alert_tone'] );
		self::assertSame( array( 'storage_unavailable', 'credential_expired', 'credential_expiring', 'webhook_rejected' ), array_column( $payload['alerts'], 'id' ) );
		foreach ( array( 'ran-booster-dash__alert is-error', 'Secure credential storage is unavailable.', '1 credential expired.', '1 credential expiring soon.', 'Webhook rejected (signature_mismatch).', 'Review', 'page=ran-booster&amp;tab=gh&amp;panel=push-to-deploy' ) as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}
		self::assertStringNotContainsString( 'Troubleshoot', $html );

		$superseded = $rejection + array(
			'gh:1319710' => array(
				'schema_version'          => 6,
				'last_verified_at'        => '2026-12-18T08:31:00Z',
				'last_verified_secret_id' => 'wh_abcdef0123456789abcdef01',
				'created_secret_id'       => null,
				'created_secret_revision' => null,
			),
		);
		$recovered  = $presenter->build_dashboard_widget( $this->plugins_repo( array() ), $this->themes_repo( array() ), null, array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY ), null, $this->webhook_store( $superseded ) );
		self::assertSame( array(), $recovered['alerts'] );
		self::assertStringNotContainsString( 'ran-booster-dash__alert', $this->render( $presenter, $recovered ) );
	}

	public function test_booster_render_dashboard_widget_reads_bound_services_without_path_leakage(): void {
		$container = new CoreContainer();
		$container->bind( PluginRepository::class, $this->plugins_repo( array( $this->plugin( 'acme/acme.php', 'Acme' ) ) ) );
		$container->bind( ThemeRepository::class, $this->themes_repo( array( 'starter' => new Theme() ) ) );
		$container->bind(
			SecretsStorageProvisioner::class,
			new class() extends SecretsStorageProvisioner {
				public function status(): SecretsStorageProvisioningResult {
					return SecretsStorageProvisioningResult::storage_needs_attention( '/srv/private/leaked-path/secrets.enc', SecretsStorageProvisioningResult::PATH_SOURCE_MANUAL );
				}
			}
		);
		$container->bind(
			WebhookStateStore::class,
			$this->webhook_store(
				array(
					'@rejected:gh' => array(
						'schema_version' => 6,
						'reason'         => 'signature_missing',
						'rejected_at'    => '2026-12-18T09:00:00Z',
					),
				)
			)
		);
		$booster               = new Booster( $container );
		$booster->booster_path = dirname( __DIR__, 2 ) . '/';

		ob_start();
		$booster->render_dashboard_widget();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'Secure credential storage is unavailable.', $html );
		self::assertStringContainsString( 'Webhook rejected (signature_missing).', $html );
		self::assertStringNotContainsString( '/srv/private/leaked-path', $html );
		self::assertStringContainsString( '<span class="rbd-c">1</span>', $html );
	}

	public function test_webhook_rejection_alert_never_links_to_an_unavailable_provider_tab(): void {
		$github = $this->createStub( RepositoryProvider::class );
		$github->method( 'get_metadata' )->willReturn( new ProviderMetadata( ProviderCode::parse( 'gh' ), 'GitHub', 'https://github.com/', 'Owner', new ProviderAdminMetadata( array(), array() ) ) );
		$providers = new ProviderRegistry( array( $github ) );
		$links     = new ProviderTabLinks( static fn (): AdminTabRegistry => new AdminTabRegistry( $providers ) );
		$presenter = new OnboardingPresenter( provider_tab_links: $links );

		$available = $presenter->build_dashboard_widget(
			$this->plugins_repo( array() ),
			$this->themes_repo( array() ),
			null,
			array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY ),
			null,
			$this->webhook_store(
				array(
					'@rejected:gh' => array(
						'schema_version' => 6,
						'reason'         => 'signature_mismatch',
						'rejected_at'    => '2026-12-18T08:30:00Z',
					),
				)
			)
		);
		self::assertStringContainsString( 'page=ran-booster&tab=gh&panel=push-to-deploy', $available['alerts'][0]['url'] );

		$deactivated_store = $this->webhook_store(
			array(
				'@rejected:bb' => array(
					'schema_version' => 6,
					'reason'         => 'signature_mismatch',
					'rejected_at'    => '2026-12-18T08:30:00Z',
				),
			)
		);
		$deactivated       = $presenter->build_dashboard_widget(
			$this->plugins_repo( array() ),
			$this->themes_repo( array() ),
			null,
			array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY ),
			null,
			$deactivated_store
		);
		self::assertStringEndsWith( 'admin.php?page=ran-booster-extensions', $deactivated['alerts'][0]['url'] );
		self::assertStringNotContainsString( 'tab=bb', $deactivated['alerts'][0]['url'] );

		$third_party_alert = function ( string $reason, string $plugin_cap, bool $can_plugins, bool $multisite = false ) use ( $presenter ): array {
			$GLOBALS['ran_booster_package_view_multisite'] = $multisite;
			$GLOBALS['ran_booster_test_capabilities']      = array(
				'manage_options' => true,
				$plugin_cap      => $can_plugins,
			);
			$store = $this->webhook_store(
				array(
					'@rejected:zz' => array(
						'schema_version' => 6,
						'reason'         => $reason,
						'rejected_at'    => '2026-12-18T08:30:00Z',
					),
				)
			);
			return $presenter->build_dashboard_widget( $this->plugins_repo( array() ), $this->themes_repo( array() ), null, array( 'status' => SecretsStorageProvisioningResult::STORAGE_HEALTHY ), null, $store )['alerts'][0];
		};
		try {
			$single_plugins = $third_party_alert( 'signature_mismatch', 'activate_plugins', true );
			self::assertSame( 'https://example.test/wp-admin/plugins.php', $single_plugins['url'] );
			self::assertSame( 'Open Plugins', $single_plugins['action_label'] );
			self::assertSame( '', $single_plugins['action_context'] );

			$network_plugins = $third_party_alert( 'signature_mismatch', 'manage_network_plugins', true, true );
			self::assertSame( 'https://example.test/wp-admin/network/plugins.php', $network_plugins['url'] );
			self::assertSame( 'Open Plugins', $network_plugins['action_label'] );

			$installation_fallback = $third_party_alert( 'signature_mismatch', 'manage_network_plugins', false, true );
			self::assertStringEndsWith( 'page=ran-booster&tab=troubleshooting&panel=installation', $installation_fallback['url'] );
			self::assertSame( 'Review', $installation_fallback['action_label'] );

			$activity_fallback = $third_party_alert( 'secret_invalid', 'manage_network_plugins', false, true );
			self::assertStringEndsWith( 'page=ran-booster&tab=troubleshooting&panel=activity', $activity_fallback['url'] );
			self::assertSame( 'Review', $activity_fallback['action_label'] );
		} finally {
			unset( $GLOBALS['ran_booster_package_view_multisite'] );
			$GLOBALS['ran_booster_test_capabilities'] = array( 'manage_options' => true );
		}

		$container = new CoreContainer();
		$container->bind( PluginRepository::class, $this->plugins_repo( array() ) );
		$container->bind( ThemeRepository::class, $this->themes_repo( array() ) );
		$container->bind( ProviderTabLinks::class, $links );
		$container->bind( WebhookStateStore::class, $deactivated_store );
		$booster               = new Booster( $container );
		$booster->booster_path = dirname( __DIR__, 2 ) . '/';

		ob_start();
		$booster->render_dashboard_widget();
		$html = (string) ob_get_clean();

		self::assertStringContainsString( 'admin.php?page=ran-booster-extensions"', $html );
		self::assertStringNotContainsString( 'tab=bb', $html );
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

	private function plugin( string $file, string $name ): Plugin {
		return new class( $file, $name ) extends Plugin {
			public function __construct( string $file = '', string $name = '' ) {
				$this->file = $file;
				$this->name = $name;
			}
		};
	}

	/** @param list<Plugin>|null $items */
	private function plugins_repo( ?array $items ): PluginRepository {
		return new class( $items ) extends PluginRepository {
			/** @param list<Plugin>|null $items */
			public function __construct( private ?array $items ) {}
			/** @return list<Plugin> */
			public function all_booster_plugins(): array {
				if ( null === $this->items ) {
					throw new RuntimeException( 'Plugin store unavailable.' );
				}
				return $this->items;
			}
		};
	}

	/** @param array<string, Theme>|null $items */
	private function themes_repo( ?array $items ): ThemeRepository {
		return new class( $items ) extends ThemeRepository {
			/** @param array<string, Theme>|null $items */
			public function __construct( private ?array $items ) {}
			/** @return array<string, Theme> */
			public function all_booster_themes(): array {
				if ( null === $this->items ) {
					throw new RuntimeException( 'Theme store unavailable.' );
				}
				return $this->items;
			}
		};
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
			static function () use ( $stored ): array {
				return array(
					'exists' => array() !== $stored,
					'value'  => $stored,
				);
			}
		);
	}
}
