<?php
/**
 * Off-page global notice stylesheet, design-token fallback, and dismissal-script nonce contracts.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\CredentialExpiryNotice;
use RAN\Admin\CredentialExpiryNoticeController;
use RAN\Admin\DatabaseCompatibilityNotice;
use RAN\Admin\DeploymentAdminController;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\SecretsRuntimeAvailabilityNotice;
use RAN\Booster;
use RAN\Internal\CoreContainer;
use RAN\RepositoryProvider\ProviderRegistry;

require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once __DIR__ . '/BoosterAssetsWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';

/** Contracts for off-page global notice CSS/JS enqueuing, wp-theme fallback, and nonces. */
final class BoosterNoticeAssetsTest extends TestCase {

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$_GET = array();
		$GLOBALS['ran_booster_asset_test_theme_registered']    = true;
		$GLOBALS['ran_booster_asset_test_registered_styles']   = array();
		$GLOBALS['ran_booster_asset_test_enqueued_styles']     = array();
		$GLOBALS['ran_booster_asset_test_registered_scripts']  = array();
		$GLOBALS['ran_booster_asset_test_enqueued_scripts']    = array();
		$GLOBALS['ran_booster_asset_test_enqueued_modules']    = array();
		$GLOBALS['ran_booster_asset_test_localized_scripts']   = array();
		$GLOBALS['ran_booster_asset_test_script_events']       = array();
		$GLOBALS['ran_booster_asset_test_script_translations'] = array();
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function tearDown(): void {
		$_GET = array();
		unset( $GLOBALS['ran_booster_asset_test_theme_registered'], $GLOBALS['ran_booster_asset_test_registered_styles'], $GLOBALS['ran_booster_asset_test_enqueued_styles'], $GLOBALS['ran_booster_asset_test_registered_scripts'], $GLOBALS['ran_booster_asset_test_enqueued_scripts'], $GLOBALS['ran_booster_asset_test_enqueued_modules'], $GLOBALS['ran_booster_asset_test_localized_scripts'], $GLOBALS['ran_booster_asset_test_script_events'], $GLOBALS['ran_booster_asset_test_script_translations'], $GLOBALS['ran_booster_notice_scope_screen'], $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_storage_test_options'] );
	}

	/** @return list<array{class-string}> */
	public static function global_notice_provider(): array {
		return array_map(
			static fn ( string $notice ): array => array( $notice ),
			array(
				CredentialExpiryNotice::class,
				DeploymentAdminPresenter::class,
				SecretsRuntimeAvailabilityNotice::class,
				DatabaseCompatibilityNotice::class,
				CoreSelfUpdateDevelopmentNotice::class,
				GitHubSupplierNotice::class,
			)
		);
	}

	/** @param class-string $notice */
	#[DataProvider( 'global_notice_provider' )]
	public function test_visible_owned_off_page_notices_load_only_static_notice_stylesheets( string $notice ): void {
		$this->booster( CredentialExpiryNotice::class === $notice, DeploymentAdminPresenter::class === $notice, true, array( $notice ) )->load_scripts( 'plugins.php' );

		self::assertSame( array( 'ran-booster-menu', 'wp-theme', 'ran-booster-25-admin-primitives' ), $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
		self::assertSame( array( 'wp-theme', 'ran-booster-wp-ui-static', 'ran-booster-00-foundations' ), $GLOBALS['ran_booster_asset_test_registered_styles']['ran-booster-25-admin-primitives']['dependencies'] );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_modules'] );
		self::assertArrayNotHasKey( 'ran-booster-admin-shell', $GLOBALS['ran_booster_asset_test_registered_styles'] );
	}

	public function test_github_supplier_notice_enqueues_notice_css_without_consuming_one_shot_option(): void {
		$GLOBALS['ran_booster_asset_test_theme_registered'] = false;
		$GLOBALS['ran_booster_notice_scope_screen']         = (object) array( 'id' => 'plugins' );
		$GLOBALS['ran_booster_test_capabilities']           = array_fill_keys( array( 'manage_options', 'activate_plugins' ), true );
		$GLOBALS['ran_booster_storage_test_options']        = array();
		$registry = new ProviderRegistry();
		( new \ReflectionProperty( ProviderRegistry::class, 'github_supplier' ) )->setValue( $registry, 'alpha' );
		( new \ReflectionProperty( ProviderRegistry::class, 'github_claims' ) )->setValue( $registry, array( array_combine( array( 'plugin', 'factory' ), array( 'alpha', null ) ) ) );
		$notice  = new GitHubSupplierNotice( $registry );
		$booster = $this->booster( github_supplier_notice: $notice );

		$booster->load_scripts( 'plugins.php' );
		self::assertContains( 'ran-booster-wpds-tokens', $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
		self::assertContains( 'ran-booster-25-admin-primitives', $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
		self::assertArrayNotHasKey( GitHubSupplierNotice::OPTION, $GLOBALS['ran_booster_storage_test_options'] );

		ob_start();
		$notice->render();
		self::assertStringContainsString( 'ran-wp-ui-notice', (string) ob_get_clean() );
		self::assertSame( 'alpha', $GLOBALS['ran_booster_storage_test_options'][ GitHubSupplierNotice::OPTION ] );
	}

	/** @return list<array{bool, string}> */
	public static function theme_availability_provider(): array {
		return array(
			array( true, 'toplevel_page_ran-booster' ),
			array( false, 'toplevel_page_ran-booster' ),
			array( true, 'plugins.php' ),
			array( false, 'plugins.php' ),
		);
	}

	#[DataProvider( 'theme_availability_provider' )]
	public function test_notice_styles_rely_on_design_tokens_without_legacy_compat_sheet( bool $theme_registered, string $hook ): void {
		$GLOBALS['ran_booster_asset_test_theme_registered'] = $theme_registered;
		$this->booster( true )->load_scripts( $hook );
		$reg    = $GLOBALS['ran_booster_asset_test_registered_styles'];
		$tokens = $theme_registered ? 'wp-theme' : 'ran-booster-wpds-tokens';

		self::assertSame( ! $theme_registered, isset( $reg['ran-booster-wpds-tokens'] ) );
		self::assertArrayNotHasKey( 'ran-booster-notice-compat', $reg );
		self::assertSame( array( $tokens ), $reg['ran-booster-wp-ui-static']['dependencies'] );
		if ( 'plugins.php' === $hook ) {
			self::assertSame( array( $tokens, 'ran-booster-wp-ui-static', 'ran-booster-00-foundations' ), $reg['ran-booster-25-admin-primitives']['dependencies'] );
			self::assertContains( $tokens, $GLOBALS['ran_booster_asset_test_enqueued_styles'] );
		}
	}

	public function test_notice_dismissal_scripts_enqueue_with_nonces_only_when_applicable(): void {
		// Expiry notice: visible+dismissible enqueues with nonce; hidden or non-dismissible stays absent.
		$this->booster( true )->load_credential_expiry_notice_script( 'plugins.php' );
		self::assertSame( array( 'ran-booster-notice-preference' ), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
		self::assertSame( 'nonce-for-' . hash( 'sha256', CredentialExpiryNoticeController::NONCE_ACTION ), $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-notice-preference']['ranBoosterCredentialExpiryNotice']['nonce'] );
		$this->setUp();
		$this->booster()->load_credential_expiry_notice_script( 'plugins.php' );
		$this->booster( true, false, false )->load_credential_expiry_notice_script( 'plugins.php' );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );

		// Background failure notice: enqueues nonce; adds rate-limit script only for live retry times; absent when hidden.
		$this->booster( false, true )->load_background_deployment_failure_notice_script( 'plugins.php' );
		self::assertSame( array( 'ran-booster-notice-preference' ), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
		self::assertSame( 'nonce-for-' . hash( 'sha256', DeploymentAdminController::NONCE_ACTION ), $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-notice-preference']['ranBoosterBackgroundFailureNotice']['nonce'] );
		$this->setUp();
		$this->booster( false, true, true, array(), null, true )->load_background_deployment_failure_notice_script( 'plugins.php' );
		self::assertSame( array( 'ran-booster-notice-preference', 'ran-booster-rate-limit' ), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
		$this->setUp();
		$this->booster()->load_background_deployment_failure_notice_script( 'plugins.php' );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );

		// Source-checkout notice: enqueues when shown or on Settings screen; absent when hidden off-page.
		$this->booster( false, false, true, array( CoreSelfUpdateDevelopmentNotice::class ) )->load_core_development_notice_script( 'plugins.php' );
		self::assertSame( DevelopmentSafetyNoticeController::AJAX_ACTION, $GLOBALS['ran_booster_asset_test_localized_scripts']['ran-booster-notice-preference']['ranBoosterCoreDevelopmentNotice']['action'] );
		$this->setUp();
		$this->booster()->load_core_development_notice_script( 'plugins.php' );
		self::assertSame( array(), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
		$this->booster()->load_core_development_notice_script( 'booster_page_ran-booster-settings' );
		self::assertSame( array( 'ran-booster-notice-preference' ), $GLOBALS['ran_booster_asset_test_enqueued_scripts'] );
	}

	/** @param list<class-string> $visible_global_notices */
	private function booster(
		bool $expiry_visible = false,
		bool $failure_visible = false,
		bool $expiry_dismissible = true,
		array $visible_global_notices = array(),
		?GitHubSupplierNotice $github_supplier_notice = null,
		bool $rate_limited = false
	): Booster {
		$container = new CoreContainer();
		$container->bind(
			CredentialExpiryNotice::class,
			static fn (): object => new class( $expiry_visible, $expiry_dismissible ) {
				public function __construct( private bool $v, private bool $d ) {}
				public function should_render(): bool {
					return $this->v;
				}
				public function should_load_dismissal_script(): bool {
					return $this->v && $this->d;
				}
			}
		);
		$container->bind(
			DeploymentAdminPresenter::class,
			static fn (): object => new class( $failure_visible, $rate_limited ) {
				public function __construct( private bool $v, private bool $r ) {}
				public function should_render(): bool {
					return $this->v;
				}
				public function shows_rate_limit_retry_time(): bool {
					return $this->v && $this->r;
				}
			}
		);
		foreach ( array( SecretsRuntimeAvailabilityNotice::class, DatabaseCompatibilityNotice::class, CoreSelfUpdateDevelopmentNotice::class, GitHubSupplierNotice::class ) as $cls ) {
			$container->bind(
				$cls,
				new class( in_array( $cls, $visible_global_notices, true ) ) {
					public function __construct( private bool $v ) {}
					public function should_render(): bool {
						return $this->v;
					}
					public function should_show(): bool {
						return $this->v;
					}
				}
			);
		}
		if ( null !== $github_supplier_notice ) {
			$container->bind( GitHubSupplierNotice::class, $github_supplier_notice );
		}
		$booster               = new Booster( $container );
		$booster->booster_path = dirname( __DIR__, 2 );
		$booster->booster_url  = 'https://example.test/wp-content/plugins/ran-booster';
		return $booster;
	}
}
