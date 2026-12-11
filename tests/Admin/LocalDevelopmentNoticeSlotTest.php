<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\PackagePagePresenter;
use RAN\Uninstall\LocalDataRemover;
use RAN\WordPress\CoreSelfUpdatePolicy;
use ReflectionClassConstant;

require_once dirname( __DIR__ ) . '/Support/PackageViewWordPressFunctions.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once __DIR__ . '/CredentialExpiryGlobalWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/FeedbackWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class LocalDevelopmentNoticeSlotTest extends TestCase {

	private mixed $previous_wpdb = null;
	private LocalNoticeLeaseDatabase $lock_database;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->lock_database = new LocalNoticeLeaseDatabase();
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

	public function test_onboarding_renders_local_dev_slot_below_heading_and_above_step_1_only_on_onboarding(): void {
		$onboarding_html = $this->render_onboarding( 'onboarding', true );
		self::assertSame( 1, substr_count( $onboarding_html, 'data-ran-booster-development-safety' ) );
		self::assertStringContainsString( 'data-ran-booster-notice-state="local-development-onboarding-v1"', $onboarding_html );
		self::assertStringNotContainsString( 'Local development detected', $onboarding_html );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Nice, looks like you’re building the next big thing.</div>', $onboarding_html );
		self::assertStringContainsString( '<p>This is a local site, so Push-to-Deploy from your Git provider can’t reach it. Manual installs and release updates still work. Be sure to turn updates off for anything you’re editing, so Booster doesn’t overwrite your changes.</p>', $onboarding_html );
		self::assertMatchesRegularExpression( '~<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="https://example\.test/wp-admin/admin\.php\?page=ran-booster&amp;tab=documentation#ran-booster-file-protection">Learn about local development</a>\s*</div>~', $onboarding_html );
		self::assertStringNotContainsString( '<p><strong>Nice, looks like you’re building the next big thing.</strong>', $onboarding_html );
		self::assertStringContainsString( 'class="notice-dismiss" hidden style="display:none"', $onboarding_html );

		$welcome = strpos( $onboarding_html, 'class="ran-booster-onboarding__welcome"' );
		$heading = strpos( $onboarding_html, 'id="ran-booster-onboarding-heading"' );
		$notice  = strpos( $onboarding_html, 'data-ran-booster-development-safety' );
		$step_1  = strpos( $onboarding_html, 'id="ran-booster-onboarding-get-started-heading"' );
		self::assertIsInt( $welcome );
		self::assertIsInt( $heading );
		self::assertIsInt( $notice );
		self::assertIsInt( $step_1 );
		self::assertLessThan( $heading, $welcome );
		self::assertLessThan( $notice, $heading );
		self::assertLessThan( $step_1, $notice );

		$document = new \DOMDocument();
		$document->loadHTML( $onboarding_html, LIBXML_NOERROR | LIBXML_NOWARNING );
		$xpath = new \DOMXPath( $document );
		self::assertSame( 1.0, $xpath->evaluate( 'count(//section[contains(@class,"ran-booster-onboarding")]/div[@data-ran-booster-development-safety])' ) );
		self::assertSame( 0.0, $xpath->evaluate( 'count(//*[contains(@class,"ran-booster-overview-grid")]//*[@data-ran-booster-development-safety])' ) );

		$dashboard_html = $this->render_onboarding( 'dashboard', true );
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $dashboard_html );

		$non_dev_html = $this->render_onboarding( 'onboarding', false );
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $non_dev_html );
	}

	/** @return array<string, array{PackagePagePresenter}> */
	public static function install_page_presenters(): array {
		return array(
			'plugin' => array( PackagePagePresenter::plugin() ),
			'theme'  => array( PackagePagePresenter::theme() ),
		);
	}

	#[DataProvider( 'install_page_presenters' )]
	public function test_install_screens_render_compact_inline_reminder_and_keep_field_warning( PackagePagePresenter $package_view ): void {
		$html = $this->render_create( $package_view, true, true );
		self::assertSame( 1, substr_count( $html, 'data-ran-booster-development-safety' ) );
		self::assertStringContainsString( 'data-ran-booster-notice-state="local-development-install-v1"', $html );
		self::assertStringContainsString( '<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Local development detected</div>', $html );
		self::assertStringContainsString( '<p>Booster can still download and replace managed plugins and themes on this site. Disable updates for packages you’re editing.</p>', $html );
		self::assertMatchesRegularExpression( '~<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="https://example\.test/wp-admin/admin\.php\?page=ran-booster&amp;tab=documentation#ran-booster-file-protection">Learn about local development</a>\s*</div>~', $html );
		self::assertStringNotContainsString( '<p><strong>Local development detected</strong></p>', $html );
		self::assertStringNotContainsString( 'ran-booster-standalone-link-row', $html );
		self::assertMatchesRegularExpression( '~<div class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Local development detected</div>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>[^<]+</p>\s*</div>\s*<div class="ran-wp-ui-notice__actions" data-ran-booster-ui-notice-actions>\s*<a class="ran-wp-ui-text is-body-md ran-wp-ui-notice__action-link" href="[^"]+">Learn about local development</a>\s*</div>\s*<button type="button" class="notice-dismiss" hidden style="display:none"><span class="screen-reader-text">[^<]+</span></button>\s*<svg class="ran-wp-ui-notice__icon"~', $html );
		// Field-level warning remains intact.
		self::assertStringContainsString( 'Making local edits? Choose Disabled.', $html );

		$heading = strpos( $html, 'id="ran-booster-package-create-heading"' );
		$notice  = strpos( $html, 'data-ran-booster-development-safety' );
		$form    = strpos( $html, 'id="ran-booster-package-create-form"' );
		self::assertIsInt( $heading );
		self::assertIsInt( $notice );
		self::assertIsInt( $form );
		self::assertLessThan( $notice, $heading );
		self::assertLessThan( $form, $notice );

		$non_dev_html = $this->render_create( $package_view, false, false );
		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $non_dev_html );
	}

	public function test_base_shell_never_renders_local_development_notice_directly(): void {
		$view                                = 'index';
		$tab                                 = 'documentation';
		$tab_view                            = 'documentation.php';
		$tabs                                = array();
		$messages                            = array();
		$development_safety_notice           = true;
		$onboarding_local_development_notice = true;
		$install_local_development_notice    = true;

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		$html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $html );
	}

	public function test_dismissed_onboarding_card_does_not_suppress_source_checkout_notice_in_shell(): void {
		$policy                              = CoreSelfUpdatePolicy::detect( dirname( __DIR__, 2 ) . '/ran-booster.php', '0.1.0-alpha.23' );
		$view                                = 'index';
		$tab                                 = 'overview';
		$tab_view                            = 'onboarding.php';
		$tabs                                = array();
		$messages                            = array();
		$onboarding                          = array(
			'view'                => 'onboarding',
			'provider_links'      => array(),
			'install_plugin_url'  => '/plugins',
			'install_theme_url'   => '/themes',
			'portability_url'     => '/portability',
			'documentation_url'   => '/documentation',
			'troubleshooting_url' => '/troubleshooting',
		);
		$onboarding_local_development_notice = true;
		$core_self_update_development_notice = new CoreSelfUpdateDevelopmentNotice( $policy, 'toplevel_page_ran-booster' );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		$visible_card_html = (string) ob_get_clean();

		self::assertSame( 1, substr_count( $visible_card_html, 'data-ran-booster-development-safety' ) );
		self::assertStringNotContainsString( 'data-ran-booster-core-development-notice', $visible_card_html );
		self::assertStringContainsString( 'Core updates are disabled to protect this source checkout.', $visible_card_html );

		$onboarding_local_development_notice = false;
		$core_self_update_development_notice = new CoreSelfUpdateDevelopmentNotice( $policy, 'toplevel_page_ran-booster' );

		ob_start();
		require dirname( __DIR__, 2 ) . '/views/base.php';
		$dismissed_card_html = (string) ob_get_clean();

		self::assertStringNotContainsString( 'data-ran-booster-development-safety', $dismissed_card_html );
		self::assertSame( 1, substr_count( $dismissed_card_html, 'data-ran-booster-core-development-notice' ) );
		self::assertStringContainsString( 'Core updates are disabled to protect this source checkout.', $dismissed_card_html );
	}

	public function test_onboarding_install_and_core_self_update_dismissals_are_independent_and_uninstall_removes_all(): void {
		$policy = CoreSelfUpdatePolicy::detect( dirname( __DIR__, 2 ) . '/ran-booster.php', '0.1.0-alpha.23' );
		$core   = new CoreSelfUpdateDevelopmentNotice( $policy, 'toplevel_page_ran-booster' );

		// Dismissing Onboarding leaves Install and Core self-update visible.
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
		$controller                       = new DevelopmentSafetyNoticeController();
		$this->lock_database->before_lock = static function () use ( $controller ): void {
			$_POST = array( 'state' => DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE );
			$inner = $controller->handle();
			self::assertIsArray( $inner );
			self::assertTrue( $inner['success'] );
		};
		$_POST                            = array( 'state' => DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE );
		$outer                            = $controller->handle();
		self::assertIsArray( $outer );
		self::assertTrue( $outer['success'] );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		self::assertTrue( $core->should_show() );
		self::assertSame( array(), $this->lock_database->rows );

		// Dismissing Core self-update uses its own key and leaves a fresh user's local-dev surfaces visible.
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

	private function dismiss( string $state ): void {
		$_POST  = array( 'state' => $state );
		$result = ( new DevelopmentSafetyNoticeController() )->handle();
		self::assertIsArray( $result );
		self::assertTrue( $result['success'] );
	}

	private function render_onboarding( string $view, bool $show_local_dev_notice ): string {
		$onboarding                          = array(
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
		$onboarding_local_development_notice = $show_local_dev_notice;
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/onboarding.php';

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
		$view_locals                      = array(
			'package_view'                     => $package_view,
			'development_environment_detected' => $development_environment_detected,
		);
		// phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- Fixed test view locals mirror Dashboard::render() for the included create template.
		extract( $view_locals );
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/packages/create.php';

		return (string) ob_get_clean();
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Bounded wp_options CAS lease test double beside LocalDevelopmentNoticeSlotTest.
final class LocalNoticeLeaseDatabase {
	public string $options        = 'wp_options';
	public string $usermeta       = 'wp_usermeta';
	public string $last_error     = '';
	public ?\Closure $before_lock = null;
	/** @var array<string, string> */
	public array $rows = array();

	/** @return array{string, list<mixed>} */
	public function prepare( string $query, mixed ...$args ): array {
		return array( $query, array_values( $args ) );
	}

	/**
	 * @param array{string, list<mixed>} $prepared
	 * @return array{option_value: string}|null
	 */
	public function get_row( array $prepared, string $output = 'OBJECT' ): ?array {
		unset( $output );
		$option = is_string( $prepared[1][1] ?? null ) ? $prepared[1][1] : '';

		return array_key_exists( $option, $this->rows ) ? array( 'option_value' => $this->rows[ $option ] ) : null;
	}

	/** @param array{string, list<mixed>} $prepared */
	public function query( array $prepared ): int {
		[$sql, $args] = $prepared;
		if ( str_starts_with( $sql, 'INSERT IGNORE' ) ) {
			if ( null !== $this->before_lock ) {
				$callback          = $this->before_lock;
				$this->before_lock = null;
				$callback();
			}
			$option = is_string( $args[1] ?? null ) ? $args[1] : '';
			if ( isset( $this->rows[ $option ] ) ) {
				return 0;
			}
			$this->rows[ $option ] = (string) ( $args[2] ?? '' );
			return 1;
		}
		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			$option = is_string( $args[2] ?? null ) ? $args[2] : '';
			if ( ( $this->rows[ $option ] ?? null ) !== (string) ( $args[3] ?? '' ) ) {
				return 0;
			}
			$this->rows[ $option ] = (string) ( $args[1] ?? '' );
			return 1;
		}
		if ( str_starts_with( $sql, 'DELETE' ) ) {
			$option = is_string( $args[1] ?? null ) ? $args[1] : '';
			if ( ( $this->rows[ $option ] ?? null ) !== (string) ( $args[2] ?? '' ) ) {
				return 0;
			}
			unset( $this->rows[ $option ] );
			return 1;
		}
		return 0;
	}
}
