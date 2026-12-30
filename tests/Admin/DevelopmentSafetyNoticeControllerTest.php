<?php
/**
 * Isolated tests for per-surface and source-checkout development safety notice dismissals.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Admin\GitHubSupplierNotice;
use RAN\Admin\NoticePreference;
use RAN\Admin\ProviderSettingsPresenter;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\CredentialUsageReader;
use RAN\Tests\Admin\Support\GitHubSupplierState;
use RAN\Tests\RepositoryProvider\Support\ExternalFixtureProvider;
use RAN\Tests\Support\OptionsLeaseDatabase;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

final class DevelopmentSafetyNoticeControllerTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_dismissals_persist_independently_by_surface_and_source_checkout(): void {
		$this->reset_request();
		$controller = new DevelopmentSafetyNoticeController();

		foreach ( array(
			'onboarding' => array( DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE, true, false ),
			'install'    => array( DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE, true, true ),
		) as $surface => [ $state, $expect_onboarding, $expect_install ] ) {
			$_POST['state'] = $state;
			$result         = $controller->handle();
			self::assertTrue( $result['success'], $surface );
			self::assertTrue( $result['data']['dismissed'], $surface );
			self::assertSame( $expect_onboarding, DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ), $surface );
			self::assertSame( $expect_install, DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ), $surface );
			self::assertArrayNotHasKey( CoreSelfUpdateDevelopmentNotice::USER_META_KEY, $GLOBALS['ran_booster_repository_admin_user_meta'][17], $surface );
		}

		$this->reset_request( CoreSelfUpdateDevelopmentNotice::NOTICE_STATE );
		$source_checkout = $controller->handle();
		self::assertTrue( $source_checkout['success'], 'source-checkout' );
		self::assertSame(
			array( CoreSelfUpdateDevelopmentNotice::USER_META_KEY => 'source-checkout-v1' ),
			$GLOBALS['ran_booster_repository_admin_user_meta'][17],
			'source-checkout'
		);
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ), 'source-checkout' );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ), 'source-checkout' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_rejected_requests_and_persistence_failures_report_errors(): void {
		$controller = new DevelopmentSafetyNoticeController();

		foreach ( array(
			'unauthorized'   => array( false, true, DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE ),
			'invalid nonce'  => array( true, false, DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE ),
			'empty state'    => array( true, true, '' ),
			'boolean string' => array( true, true, '1' ),
			'stale v1'       => array( true, true, 'local-development-v1' ),
			'stale v2'       => array( true, true, 'local-development-v2' ),
			'stale checkout' => array( true, true, 'source-checkout-v0' ),
		) as $case => [ $allowed, $nonce_valid, $state ] ) {
			$this->reset_request( $state, $allowed, $nonce_valid );
			$result = $controller->handle();
			self::assertFalse( $result['success'], $case );
			self::assertSame( 403, $result['status'], $case );
			self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'], $case );
		}

		$this->reset_request( write_fails: true );
		$failed = $controller->handle();
		self::assertFalse( $failed['success'], 'persistence failure' );
		self::assertSame( 500, $failed['status'], 'persistence failure' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_provider_trust_dismissals_validate_auth_mode_state_and_persist_independently(): void {
		$registry  = GitHubSupplierState::apply(
			new ProviderRegistry( array( new ExternalFixtureProvider( 'gh' ), new ExternalFixtureProvider( 'bb' ), new ExternalFixtureProvider( 'gl' ) ) ),
			ProviderRegistry::GITHUB_BUNDLED
		);
		$presenter = new ProviderSettingsPresenter( $registry, $this->createStub( SecretsFile::class ), new CredentialUsageReader(), github_supplier: new GitHubSupplierNotice( $registry ) );
		$bb_state  = $presenter->provider_trust_notice_state( 'bb' );
		$gl_state  = $presenter->provider_trust_notice_state( 'gl' );
		self::assertIsString( $bb_state );
		self::assertIsString( $gl_state );

		$controller = new DevelopmentSafetyNoticeController( provider_settings: $presenter );

		foreach ( array(
			'unauthorized'  => array( false, true, NoticePreference::MODE_DISMISS, $bb_state, 403 ),
			'invalid nonce' => array( true, false, NoticePreference::MODE_DISMISS, $bb_state, 403 ),
			'wrong mode'    => array( true, true, NoticePreference::MODE_ACKNOWLEDGE, $bb_state, 400 ),
			'snooze mode'   => array( true, true, NoticePreference::MODE_SNOOZE, $bb_state, 400 ),
			'malformed hex' => array( true, true, NoticePreference::MODE_DISMISS, 'provider-trust-v1:not-hex', 403 ),
			'uppercase hex' => array( true, true, NoticePreference::MODE_DISMISS, 'provider-trust-v1:' . str_repeat( 'A', 64 ), 403 ),
			'forged hash'   => array( true, true, NoticePreference::MODE_DISMISS, 'provider-trust-v1:' . str_repeat( '0', 64 ), 403 ),
		) as $case => [ $allowed, $nonce_valid, $mode, $state, $status ] ) {
			$this->reset_request( $state, $allowed, $nonce_valid );
			$_POST['mode'] = $mode;
			$result        = $controller->handle();
			self::assertFalse( $result['success'], $case );
			self::assertSame( $status, $result['status'], $case );
			self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'], $case );
		}

		// Without a presenter injected, provider trust tokens fail closed.
		$this->reset_request( $bb_state );
		$_POST['mode'] = NoticePreference::MODE_DISMISS;
		self::assertSame( 403, ( new DevelopmentSafetyNoticeController() )->handle()['status'] );

		// Persisting bb then gl keeps both independent entries under TRUST_NOTICE_USER_META_KEY.
		$this->reset_request( $bb_state );
		$_POST['mode'] = NoticePreference::MODE_DISMISS;
		self::assertTrue( $controller->handle()['success'] );
		self::assertTrue( $presenter->is_provider_trust_banner_dismissed( 'bb', 17 ) );
		self::assertFalse( $presenter->is_provider_trust_banner_dismissed( 'gl', 17 ) );
		self::assertArrayNotHasKey( DevelopmentSafetyNoticeController::USER_META_KEY, $GLOBALS['ran_booster_repository_admin_user_meta'][17] );

		$_POST['state'] = $gl_state;
		self::assertTrue( $controller->handle()['success'] );
		self::assertTrue( $presenter->is_provider_trust_banner_dismissed( 'bb', 17 ) );
		self::assertTrue( $presenter->is_provider_trust_banner_dismissed( 'gl', 17 ) );

		// Write failure surfaces 500.
		$this->reset_request( $bb_state, write_fails: true );
		$_POST['mode'] = NoticePreference::MODE_DISMISS;
		$failed        = $controller->handle();
		self::assertFalse( $failed['success'] );
		self::assertSame( 500, $failed['status'] );
	}

	private function reset_request(
		string $state = DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE,
		bool $allowed = true,
		bool $nonce_valid = true,
		bool $write_fails = false
	): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated wp_options CAS lease database double for this test.
		$GLOBALS['wpdb'] = new OptionsLeaseDatabase();
		$_POST           = array( 'state' => $state );
		$GLOBALS['ran_booster_repository_admin_allowed']               = $allowed;
		$GLOBALS['ran_booster_repository_admin_nonce_valid']           = $nonce_valid;
		$GLOBALS['ran_booster_repository_admin_user_id']               = 17;
		$GLOBALS['ran_booster_repository_admin_user_meta']             = array();
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = $write_fails;
	}
}
