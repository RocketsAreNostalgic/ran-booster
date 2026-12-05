<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Admin\CoreSelfUpdateDevelopmentNotice;
use RAN\Admin\DevelopmentSafetyNoticeController;
use RAN\Tests\Support\NoticePreferenceLockDatabase;

require_once __DIR__ . '/CredentialExpiryGlobalWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/RepositoryAdminWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class DevelopmentSafetyNoticeControllerTest extends TestCase {

	private mixed $previous_wpdb = null;
	private NoticePreferenceLockDatabase $lock_database;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit requires this exact lifecycle override name.
	protected function setUp(): void {
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$this->lock_database = new NoticePreferenceLockDatabase();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Install the isolated advisory-lock database double for this test.
		$GLOBALS['wpdb'] = $this->lock_database;

		$_POST = array( 'state' => DevelopmentSafetyNoticeController::ONBOARDING_NOTICE_STATE );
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

	public function test_dismissal_is_persisted_independently_for_onboarding_and_install_surfaces(): void {
		$controller = new DevelopmentSafetyNoticeController();

		$onboarding = $controller->handle();
		self::assertTrue( $onboarding['success'] );
		self::assertTrue( $onboarding['data']['dismissed'] );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		self::assertArrayNotHasKey( CoreSelfUpdateDevelopmentNotice::USER_META_KEY, $GLOBALS['ran_booster_repository_admin_user_meta'][17] );

		$_POST['state'] = DevelopmentSafetyNoticeController::INSTALL_NOTICE_STATE;
		$install        = $controller->handle();
		self::assertTrue( $install['success'] );
		self::assertTrue( $install['data']['dismissed'] );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertTrue( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
		self::assertArrayNotHasKey( CoreSelfUpdateDevelopmentNotice::USER_META_KEY, $GLOBALS['ran_booster_repository_admin_user_meta'][17] );
	}

	public function test_source_checkout_dismissal_uses_its_own_user_meta_and_leaves_the_other_notice(): void {
		$_POST['state'] = CoreSelfUpdateDevelopmentNotice::NOTICE_STATE;

		$result = ( new DevelopmentSafetyNoticeController() )->handle();

		self::assertTrue( $result['success'] );
		self::assertSame(
			array( CoreSelfUpdateDevelopmentNotice::USER_META_KEY => 'source-checkout-v1' ),
			$GLOBALS['ran_booster_repository_admin_user_meta'][17]
		);
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_ONBOARDING ) );
		self::assertFalse( DevelopmentSafetyNoticeController::is_surface_dismissed( 17, DevelopmentSafetyNoticeController::SURFACE_INSTALL ) );
	}

	public function test_unauthorized_request_cannot_persist_dismissal(): void {
		$GLOBALS['ran_booster_repository_admin_allowed'] = false;

		$result = ( new DevelopmentSafetyNoticeController() )->handle();

		self::assertFalse( $result['success'] );
		self::assertSame( 403, $result['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
	}

	public function test_invalid_nonce_cannot_persist_dismissal(): void {
		$GLOBALS['ran_booster_repository_admin_nonce_valid'] = false;

		$result = ( new DevelopmentSafetyNoticeController() )->handle();

		self::assertFalse( $result['success'] );
		self::assertSame( 403, $result['status'] );
		self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
	}

	public function test_missing_or_stale_state_cannot_acknowledge_current_notice(): void {
		foreach ( array( '', '1', 'local-development-v1', 'local-development-v2', 'source-checkout-v0' ) as $state ) {
			$_POST['state'] = $state;
			$result         = ( new DevelopmentSafetyNoticeController() )->handle();
			self::assertFalse( $result['success'] );
			self::assertSame( 403, $result['status'] );
			self::assertSame( array(), $GLOBALS['ran_booster_repository_admin_user_meta'] );
		}
	}

	public function test_persistence_failure_is_reported(): void {
		$GLOBALS['ran_booster_repository_admin_user_meta_write_fails'] = true;

		$result = ( new DevelopmentSafetyNoticeController() )->handle();

		self::assertFalse( $result['success'] );
		self::assertSame( 500, $result['status'] );
	}
}
