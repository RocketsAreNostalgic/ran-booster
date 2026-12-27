<?php
/**
 * Process-isolated tests for local-development notice slot placement, shell suppression, and independent dismissals.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\{CoreSelfUpdateDevelopmentNotice, DevelopmentSafetyNoticeController, PackagePagePresenter};
use RAN\Tests\Support\{AssertsMarkupStrings, OptionsLeaseDatabase};
use RAN\Uninstall\LocalDataRemover;
use RAN\WordPress\CoreSelfUpdatePolicy;
use ReflectionClassConstant;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

/** Verifies local-development notice slots across onboarding, install screens, base shell, and dismissal storage. */
final class LocalDevelopmentNoticeSlotTest extends TestCase {
	use AssertsMarkupStrings;

	private const string LEARN_ACTION_PATTERN = '~<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="https://example\.test/wp-admin/admin\.php\?page=ran-booster&amp;tab=documentation#ran-booster-file-protection">Learn about local development</a>\s*</div>~';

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
	public function test_local_development_slots_render_in_expected_positions_and_respect_shell_suppression(): void {
		// Onboarding renders the local-dev slot below heading and above step 1 only on onboarding.
		$onboarding_html = $this->render_onboarding( 'onboarding', true );
		self::assertSame( 1, substr_count( $onboarding_html, 'data-ran-booster-development-safety' ), 'onboarding slot count' );
		self::assert_contains_all(
			$onboarding_html,
			array(
				'data-ran-booster-notice-state="local-development-onboarding-v1"',
				'<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Nice, looks like you’re building the next big thing.</div>',
				'<p>This is a local site, so Push-to-Deploy from your Git provider can’t reach it. Manual installs and release updates still work. Booster never overwrites a folder under version control. Set Updates to Disabled for other packages you edit.</p>',
				'class="notice-dismiss" hidden style="display:none"',
			),
			'onboarding slot markup'
		);
		self::assert_omits_all(
			$onboarding_html,
			array( 'Local development detected', '<p><strong>Nice, looks like you’re building the next big thing.</strong>' ),
			'onboarding slot omissions'
		);
		self::assertMatchesRegularExpression( self::LEARN_ACTION_PATTERN, $onboarding_html, 'onboarding action link' );
		self::assert_order(
			$onboarding_html,
			array(
				'class="ran-booster-onboarding__welcome"',
				'id="ran-booster-onboarding-heading"',
				'data-ran-booster-development-safety',
				'id="ran-booster-onboarding-get-started-heading"',
			),
			'onboarding slot order'
		);

		$document = new \DOMDocument();
		$document->loadHTML( $onboarding_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[contains(@class,"ran-booster-onboarding")]/div[@data-ran-booster-development-safety])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-overview-grid")]//*[@data-ran-booster-development-safety])' ) );
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $this->render_onboarding( 'dashboard', true ), 'dashboard omits slot' );
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $this->render_onboarding( 'onboarding', false ), 'non-dev onboarding omits slot' );

		// Plugin and theme install screens render compact inline reminder and keep field-level warning.
		foreach ( array(
			'plugin' => PackagePagePresenter::plugin(),
			'theme'  => PackagePagePresenter::theme(),
		) as $label => $package_view ) {
			$html = $this->render_create( $package_view, true, true );
			self::assertSame( 1, substr_count( $html, 'data-ran-booster-development-safety' ), $label );
			self::assert_contains_all(
				$html,
				array(
					'data-ran-booster-notice-state="local-development-install-v1"',
					'<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Local development detected</div>',
					'<p>Booster never overwrites a folder under version control. Set Updates to Disabled for other packages you edit.</p>',
					'Making local edits? Choose Disabled.',
				),
				$label
			);
			self::assert_omits_all( $html, array( '<p><strong>Local development detected</strong></p>', 'ran-booster-standalone-link-row' ), $label );
			self::assertMatchesRegularExpression( self::LEARN_ACTION_PATTERN, $html, $label );
			self::assertMatchesRegularExpression( '~<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Local development detected</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>[^<]+</p>\s*</div>\s*<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]+">Learn about local development</a>\s*</div>\s*<button type="button" class="notice-dismiss" hidden style="display:none"><span class="screen-reader-text">[^<]+</span></button>\s*<svg class="ran-wp-ui-notice__icon"~', $html, $label );
			self::assert_order( $html, array( 'id="ran-booster-package-create-heading"', 'data-ran-booster-development-safety', 'id="ran-booster-package-create-form"' ), $label );
			self::assertStringNotContainsString( 'data-ran-booster-development-safety', $this->render_create( $package_view, false, false ), $label . ' non-dev' );
		}

		// Base shell never renders local-development notice directly.
		self::assertStringNotContainsString(
			'data-ran-booster-development-safety',
			$this->render_base( 'documentation', 'documentation.php', true, true, true ),
			'base shell never renders directly'
		);

		// Dismissed onboarding card does not suppress source checkout notice in shell.
		$policy            = CoreSelfUpdatePolicy::detect( dirname( __DIR__, 2 ) . '/ran-booster.php', '0.1.0-alpha.23' );
		$visible_card_html = $this->render_base(
			'overview',
			'onboarding.php',
			false,
			true,
			false,
			$this->onboarding_context( 'onboarding' ),
			new CoreSelfUpdateDevelopmentNotice( $policy, 'toplevel_page_ran-booster' )
		);
		self::assertSame( 1, substr_count( $visible_card_html, 'data-ran-booster-development-safety' ), 'visible card suppresses duplicate shell notice' );
		self::assertStringNotContainsString( 'data-ran-booster-core-development-notice', $visible_card_html );
		self::assertStringContainsString( 'Core updates are disabled to protect this source checkout.', $visible_card_html );

		$dismissed_card_html = $this->render_base(
			'overview',
			'onboarding.php',
			false,
			false,
			false,
			$this->onboarding_context( 'onboarding' ),
			new CoreSelfUpdateDevelopmentNotice( $policy, 'toplevel_page_ran-booster' )
		);
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $dismissed_card_html );
		self::assertSame( 1, substr_count( $dismissed_card_html, 'data-ran-booster-core-development-notice' ), 'dismissed card restores shell notice' );
		self::assertStringContainsString( 'Core updates are disabled to protect this source checkout.', $dismissed_card_html );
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

		// Reset and dismiss Install only: Onboarding and Core self-update remain visible.
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$this->dismiss( DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		self::assertTrue( $core->should_show() );

		// Concurrent dismissal of Onboarding while Install is already saved preserves both under CAS lease.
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

		// Dismissing Core self-update uses its own key and leaves local-dev surfaces visible.
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$this->dismiss( CoreSelfUpdateDevelopmentNotice::NOTICE_STATE );
		self::assertFalse( $core->should_show() );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );

		// Every key written by both local-development dismissals is cleaned up on uninstall.
		$GLOBALS['ran_booster_repository_admin_user_meta'] = array();
		$this->dismiss( DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE );
		$this->dismiss( DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE );
		$written = array_keys( $GLOBALS['ran_booster_repository_admin_user_meta'][17] );
		$removed = ( new ReflectionClassConstant( LocalDataRemover::class, 'USER_META_KEYS' ) )->getValue();
		self::assertIsArray( $removed );
		foreach ( $written as $meta_key ) {
			self::assertContains( $meta_key, $removed );
		}
	}

	/** @param list<string> $needles */
	private static function assert_order( string $html, array $needles, string $label ): void {
		$previous = -1;
		foreach ( $needles as $needle ) {
			$position = strpos( $html, $needle );
			self::assertIsInt( $position, $label . ': missing ' . $needle );
			self::assertGreaterThan( $previous, $position, $label . ': out of order ' . $needle );
			$previous = $position;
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
