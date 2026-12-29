<?php
/**
 * Process-isolated tests for local-development notice slot gating, shell suppression, and independent dismissals.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\{CoreSelfUpdateDevelopmentNotice, DevelopmentSafetyNoticeController, PackagePagePresenter};
use RAN\Tests\Support\{DomXPathTrait, OptionsLeaseDatabase};
use RAN\Uninstall\LocalDataRemover;
use RAN\WordPress\CoreSelfUpdatePolicy;
use ReflectionClassConstant;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

/** Verifies local-development notice slot gating, shell suppression, CAS dismissal storage, and uninstall cleanup. */
final class LocalDevelopmentNoticeSlotTest extends TestCase {
	use DomXPathTrait;

	private mixed $previous_wpdb = null;
	private OptionsLeaseDatabase $lock_database;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->lock_database = new OptionsLeaseDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb'] = $this->lock_database;

		$_POST = array();
		$GLOBALS['ran_booster_repository_admin_allowed']               = true;
		$GLOBALS['ran_booster_repository_admin_nonce_valid']           = true;
		$GLOBALS['ran_booster_repository_admin_user_id']               = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']             = array();
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = false;
	}

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function tearDown(): void {
		$_POST = array();
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the prior global database handle after this isolated test.
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		unset(
			$GLOBALS['ran_booster_repository_admin_allowed'],
			$GLOBALS['ran_booster_repository_admin_nonce_valid'],
			$GLOBALS['ran_booster_repository_admin_user_id'],
			$GLOBALS['ran_booster_repository_admin_user_meta'],
			$GLOBALS['ran_booster_repository_admin_user_meta_write_fails']
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_local_development_slots_gate_by_surface_and_respect_shell_suppression(): void {
		// Onboarding renders the local-dev slot outside the overview grid; dashboard and non-dev omit it.
		$onboarding_html = $this->render_onboarding( 'onboarding', true );
		self::assertSame( 1, substr_count( $onboarding_html, 'data-ran-booster-development-safety' ), 'onboarding slot count' );
		self::assertStringContainsString( 'data-ran-booster-notice-state="local-development-onboarding-v1"', $onboarding_html );
		$xpath = self::dom_xpath( $onboarding_html );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[contains(@class,"ran-booster-onboarding")]/div[@data-ran-booster-development-safety])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-overview-grid")]//*[@data-ran-booster-development-safety])' ) );
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $this->render_onboarding( 'dashboard', true ), 'dashboard omits slot' );
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $this->render_onboarding( 'onboarding', false ), 'non-dev onboarding omits slot' );

		// Plugin and theme install screens render the install notice only when development is detected.
		foreach ( array(
			'plugin' => PackagePagePresenter::plugin(),
			'theme'  => PackagePagePresenter::theme(),
		) as $label => $package_view ) {
			$html = $this->render_create( $package_view, true, true );
			self::assertSame( 1, substr_count( $html, 'data-ran-booster-development-safety' ), $label );
			self::assertStringContainsString( 'data-ran-booster-notice-state="local-development-install-v1"', $html, $label );
			self::assertStringNotContainsString( 'data-ran-booster-development-safety', $this->render_create( $package_view, false, false ), $label . ' non-dev' );
		}

		// Base shell never renders the local-development notice directly.
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $this->render_base( 'documentation', 'documentation.php', true, true, true ) );

		// Visible onboarding card suppresses duplicate shell notice; dismissed card restores it.
		$policy            = CoreSelfUpdatePolicy::detect( dirname( __DIR__, 2 ) . '/ran-booster.php', '0.1.0-alpha.23' );
		$visible_card_html = $this->render_base( 'overview', 'onboarding.php', false, true, false, $this->onboarding_context( 'onboarding' ), new CoreSelfUpdateDevelopmentNotice( $policy, 'toplevel_page_ran-booster' ) );
		self::assertSame( 1, substr_count( $visible_card_html, 'data-ran-booster-development-safety' ) );
		self::assertStringNotContainsString( 'data-ran-booster-core-development-notice', $visible_card_html );

		$dismissed_card_html = $this->render_base( 'overview', 'onboarding.php', false, false, false, $this->onboarding_context( 'onboarding' ), new CoreSelfUpdateDevelopmentNotice( $policy, 'toplevel_page_ran-booster' ) );
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $dismissed_card_html );
		self::assertSame( 1, substr_count( $dismissed_card_html, 'data-ran-booster-core-development-notice' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_onboarding_install_and_core_self_update_dismissals_are_independent_and_uninstall_removes_all(): void {
		$policy = CoreSelfUpdatePolicy::detect( dirname( __DIR__, 2 ) . '/ran-booster.php', '0.1.0-alpha.23' );
		$core   = new CoreSelfUpdateDevelopmentNotice( $policy, 'toplevel_page_ran-booster' );

		// Dismissing Onboarding leaves Install, Core self-update, and other users unaffected.
		$this->dismiss( DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		self::assertTrue( $core->should_show() );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 18, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );

		// Dismissing Install leaves Onboarding and Core self-update visible.
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$this->dismiss( DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		self::assertTrue( $core->should_show() );

		// Concurrent dismissal preserves both surfaces under CAS lease and releases the lease row.
		$controller                         = new DevelopmentSafetyNoticeController();
		$this->lock_database->before_insert = static function () use ( $controller ): void {
			$_POST = array( 'state' => DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE );
			$inner = $controller->handle();
			self::assertIsArray( $inner );
			self::assertTrue( $inner['success'] );
		};
		$_POST                              = array( 'state' => DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE );
		$outer                              = $controller->handle();
		self::assertIsArray( $outer );
		self::assertTrue( $outer['success'] );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		self::assertTrue( $core->should_show() );
		self::assertSame( array(), $this->lock_database->rows );

		// Core self-update uses its own key and uninstall removes every written dismissal key.
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$this->dismiss( CoreSelfUpdateDevelopmentNotice::NOTICE_STATE );
		self::assertFalse( $core->should_show() );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );

		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$this->dismiss( DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE );
		$this->dismiss( DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE );
		$removed = ( new ReflectionClassConstant( LocalDataRemover::class, 'USER_META_KEYS' ) )->getValue();
		self::assertIsArray( $removed );
		foreach ( array_keys( $GLOBALS['ran_booster_repository_admin_user_meta'][17] ) as $meta_key ) {
			self::assertContains( $meta_key, $removed );
		}
	}

	private function dismiss( string $state ): void {
		$_POST  = array( 'state' => $state );
		$result = ( new DevelopmentSafetyNoticeController() )->handle();
		self::assertIsArray( $result );
		self::assertTrue( $result['success'] );
	}

	/** @return array<string, mixed> */
	private function onboarding_context( string $view ): array {
		return array(
			'view'                => $view,
			'provider_links'      => array(),
			'install_plugin_url'  => '/plugins',
			'install_theme_url'   => '/themes',
			'portability_url'     => '/portability',
			'documentation_url'   => '/documentation',
			'troubleshooting_url' => '/troubleshooting',
			'plugins_url'         => '/plugins',
			'themes_url'          => '/themes',
			'activity_url'        => '/activity',
		);
	}

	private function render_onboarding( string $view, bool $show_local_dev_notice ): string {
		$onboarding                          = $this->onboarding_context( $view );
		$onboarding_local_development_notice = $show_local_dev_notice;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';
		unset( $onboarding, $onboarding_local_development_notice );
		return (string) ob_get_clean();
	}

	/** @param array<string, mixed>|null $onboarding */
	private function render_base(
		string $tab,
		string $tab_view,
		bool $development_safety_notice,
		bool $onboarding_local_development_notice,
		bool $install_local_development_notice,
		?array $onboarding = null,
		?CoreSelfUpdateDevelopmentNotice $core_self_update_development_notice = null
	): string {
		$view     = 'index';
		$tabs     = array();
		$messages = array();
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		unset( $view, $tab, $tab_view, $tabs, $messages, $development_safety_notice, $onboarding_local_development_notice, $install_local_development_notice, $onboarding, $core_self_update_development_notice );
		return (string) ob_get_clean();
	}

	private function render_create( PackagePagePresenter $package_view, bool $show_install_notice, bool $development_environment_detected ): string {
		$install_local_development_notice = $show_install_notice;
		$explicit_provider                = false;
		$open_repository_picker           = false;
		$package_provider_settings        = array(
			'default_provider' => 'gh',
			'providers'        => array(
				array(
					'code'                       => 'gh',
					'label'                      => 'GitHub',
					'owner_label'                => 'owner/repository',
					'repository_url_base'        => 'https://github.com/',
					'credentials_url'            => 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh',
					'available'                  => true,
					'browse'                     => false,
					'credentialed_public_browse' => false,
					'provider_default_public_lookup_profile' => false,
					'deploy'                     => true,
					'webhooks'                   => true,
					'default_credential_id'      => '',
					'public_lookup'              => null,
					'credential_profiles'        => array(),
				),
			),
		);
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';
		unset( $package_view, $install_local_development_notice, $development_environment_detected, $explicit_provider, $open_repository_picker, $package_provider_settings );
		return (string) ob_get_clean();
	}
}
