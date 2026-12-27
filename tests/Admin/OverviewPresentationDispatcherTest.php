<?php
/**
 * Dispatcher security, validation, persistence, and redirect tests for the Overview presentation toggle.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Admin;

use DomainException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Admin\ManagedPackageWebhookAuthorityResolver;
use RAN\Admin\OnboardingPresenter;
use RAN\Admin\PackageAdminController;
use RAN\Dashboard;
use RAN\Dispatcher;
use RAN\PackageRepositoryRequestResolver;
use RAN\RepositoryProvider\ProviderRegistry;
use RAN\Secrets\SecretsFile;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\AssertsExceptions;
use RAN\WordPress\WordPressUpdaterLock;
use RuntimeException;

require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
require_once dirname( __DIR__ ) . '/Storage/StorageTestEnvironment.php';

final class OverviewPresentationDispatcherTest extends TestCase {
	use AssertsExceptions;

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_rejected_and_non_post_requests_do_not_mutate(): void {
		$this->reset_request();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET['ran_booster']       = array(
			'action'       => 'overview-presentation',
			'presentation' => 'onboarding',
		);
		$this->dispatch();
		self::assertSame( array( 'unrelated' => array( 'keep' => 'unchanged' ) ), $GLOBALS['ran_booster_storage_test_options'], 'GET' );
		self::assertSame( array(), $GLOBALS['ran_booster_test_nonce_checks'], 'GET' );

		foreach ( array(
			'denied capability' => array( false, true ),
			'invalid nonce'     => array( true, false ),
		) as $case => [ $capable, $nonce_valid ] ) {
			$this->reset_request();
			$GLOBALS['ran_booster_test_capabilities']['manage_options'] = $capable;
			$GLOBALS['ran_booster_test_nonce_valid']                    = $nonce_valid;
			self::assert_throws_exact( RuntimeException::class, fn () => $this->dispatch(), $case );
			self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $GLOBALS['ran_booster_storage_test_options'], $case );
		}

		foreach ( array(
			'array value'    => array( 'dashboard' ),
			'unknown string' => 'invalid',
			'empty string'   => '',
		) as $case => $value ) {
			$this->reset_request();
			$_POST['ran_booster']['presentation'] = $value;
			$exception                            = self::assert_throws_exact( RuntimeException::class, fn () => $this->dispatch(), $case );
			self::assertNotSame( '', $exception->getMessage(), $case );
			self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $GLOBALS['ran_booster_storage_test_options'], $case );
		}

		foreach ( array(
			'wrong-route' => array( 'other', null ),
			'array-route' => array( array( 'ran-booster' ), null ),
			'extra-field' => array( 'ran-booster', 'unexpected' ),
		) as $case => [ $page, $extra ] ) {
			$this->reset_request();
			$_GET['page'] = $page;
			if ( null !== $extra ) {
				$_POST['ran_booster']['extra'] = $extra;
			}
			self::assert_throws_exact( RuntimeException::class, fn () => $this->dispatch(), $case, 'Invalid Overview preference. Reload Overview and try again.' );
			self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $GLOBALS['ran_booster_storage_test_options'], $case );
		}

		$this->reset_request();
		$GLOBALS['ran_booster_storage_test_option_apply_write']  = false;
		$GLOBALS['ran_booster_storage_test_option_write_result'] = false;
		$dashboard = $this->createMock( Dashboard::class );
		$dashboard->expects( self::never() )->method( 'add_message' );
		self::assert_throws_exact( RuntimeException::class, fn () => $this->dispatch( $dashboard ), 'failed write', 'The Overview preference could not be saved. Try again.' );
		self::assertArrayNotHasKey( OnboardingPresenter::PRESENTATION_OPTION, $GLOBALS['ran_booster_storage_test_options'], 'failed write' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_valid_requests_persist_and_redirect_by_site_scope(): void {
		$this->reset_request();
		foreach ( array(
			'skip onboarding' => array( 'dashboard', 101, true ),
			'return'          => array( 'onboarding', 202, true ),
			'repeated choice' => array( 'onboarding', 202, false ),
		) as $case => [ $value, $user_id, $write_result ] ) {
			$GLOBALS['ran_booster_package_operation_user_id']        = $user_id;
			$GLOBALS['ran_booster_storage_test_option_write_result'] = $write_result;
			$_POST['ran_booster']['presentation']                    = $value;
			self::assertSame( $user_id, get_current_user_id(), $case );
			$redirect = self::assert_throws_exact( DomainException::class, fn () => $this->dispatch(), $case );
			self::assertStringContainsString( 'tab=overview', $redirect->getMessage(), $case );
			self::assertArrayHasKey( OnboardingPresenter::PRESENTATION_OPTION, $GLOBALS['ran_booster_storage_test_options'], $case );
			self::assertSame( $value, $GLOBALS['ran_booster_storage_test_options'][ OnboardingPresenter::PRESENTATION_OPTION ], $case );
			self::assertSame( array( 'keep' => 'unchanged' ), $GLOBALS['ran_booster_storage_test_options']['unrelated'], $case );
		}
		self::assertContains( 'manage_options', $GLOBALS['ran_booster_test_capability_checks'] );
		self::assertSame( array_fill( 0, 3, 'ran-booster-overview-presentation' ), $GLOBALS['ran_booster_test_nonce_checks'] );

		foreach ( array(
			'single-site' => array( false, 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=overview' ),
			'multisite'   => array( true, 'https://example.test/wp-admin/network/admin.php?page=ran-booster&tab=overview' ),
		) as $case => [ $is_multisite, $expected_url ] ) {
			$this->reset_request();
			$GLOBALS['ran_booster_package_view_multisite'] = $is_multisite;
			self::assert_throws_exact( DomainException::class, fn () => $this->dispatch(), $case, $expected_url );
		}
	}

	private function reset_request(): void {
		$_SERVER['REQUEST_METHOD']                   = 'POST';
		$_GET                                        = array( 'page' => 'ran-booster' );
		$_POST                                       = array(
			'ran_booster' => array(
				'action'       => 'overview-presentation',
				'presentation' => 'dashboard',
			),
		);
		$GLOBALS['ran_booster_storage_test_options'] = array( 'unrelated' => array( 'keep' => 'unchanged' ) );
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_nonce_checks']      = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = true;
		unset(
			$GLOBALS['ran_booster_storage_test_option_apply_write'],
			$GLOBALS['ran_booster_storage_test_option_write_result'],
			$GLOBALS['ran_booster_package_view_multisite'],
			$GLOBALS['ran_booster_package_operation_user_id']
		);
	}

	private function dispatch( ?Dashboard $dashboard = null ): void {
		$providers  = new ProviderRegistry();
		$plugins    = new PluginRepository();
		$themes     = new ThemeRepository();
		$dispatcher = new class(
			$dashboard ?? $this->createStub( Dashboard::class ),
			$providers,
			new SecretsFile( null, array() ),
			new ManagedPackageWebhookAuthorityResolver( $plugins, $themes ),
			new PackageAdminController( repositories: new PackageRepositoryRequestResolver( $providers ), plugins: $plugins, themes: $themes, providers: $providers ),
			$this->createStub( WordPressUpdaterLock::class )
		) extends Dispatcher {
			protected function redirect_to( string $url ): never {
				throw new DomainException( $url );
			}
		};
		$dispatcher->dispatch_post_requests();
	}
}
