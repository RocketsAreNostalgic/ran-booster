<?php

declare(strict_types=1);

namespace RAN\Tests\Admin;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\DeploymentAdminController;
use RAN\Admin\DeploymentAdminPresenter;
use RAN\Dashboard;
use RAN\Deployment\DeploymentAttemptRepository;
use RAN\Logging\BoosterLogger;
use RAN\Logging\TemporaryDebugCapture;
use RAN\Storage\Database;
use RAN\Tests\Activity\ActivityConnection;
use RAN\Tests\Deployment\AttemptRepositoryDatabase;
use RAN\WordPress\WordPressUpdaterLock;

require_once dirname( __DIR__ ) . '/Support/ProviderCredentialDispatcherWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/ProviderProfileAdminControllerWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/WPError.php';
require_once __DIR__ . '/AdminViewWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Deployment/AttemptRepositoryDatabase.php';
require_once __DIR__ . '/DashboardRoutingWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityConnection.php';
require_once dirname( __DIR__ ) . '/Activity/ActivityWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Logging/LoggingWordPressFunctions.php';

/** An attempt's Activity page offers Release only for a lock whose owner record names that attempt (#1333). */
final class AttemptLockReleaseTest extends TestCase {
	private const ATTEMPT   = 17;
	private const REFERENCE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	private AttemptRepositoryDatabase $database;
	private mixed $previous_database;

	#[Before]
	protected function prepare_database(): void {
		$this->previous_database = $GLOBALS['wpdb'] ?? null;
		$this->database          = new AttemptRepositoryDatabase();
		$this->database->rows    = array( self::attempt_row() );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The updater lock and attempt journal read through this isolated fake.
		$GLOBALS['wpdb']                               = $this->database;
		$GLOBALS['ran_booster_activity_options']       = array( ActivityStore::VERSION_OPTION => ActivityStore::SCHEMA_VERSION );
		$GLOBALS['ran_booster_test_capabilities']      = array();
		$GLOBALS['ran_booster_test_nonce_valid']       = true;
		$GLOBALS['ran_booster_test_nonce_checks']      = array();
		$GLOBALS['ran_booster_admin_view_filters']     = array();
		$GLOBALS['ran_booster_admin_view_actions']     = array();
		$GLOBALS['ran_booster_test_capability_checks'] = array();
		WordPressUpdaterLock::take_refusal();
	}

	#[After]
	protected function restore_database(): void {
		$_GET = array();
		WordPressUpdaterLock::take_refusal();
		unset( $GLOBALS['ran_booster_test_capabilities'], $GLOBALS['ran_booster_test_nonce_valid'], $GLOBALS['ran_booster_admin_view_filters'], $GLOBALS['ran_booster_admin_view_actions'] );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the database boundary replaced above.
		$GLOBALS['wpdb'] = $this->previous_database;
	}

	public function test_the_attempt_holding_the_lock_offers_a_release_bound_to_its_token(): void {
		$lock  = new WordPressUpdaterLock();
		$token = $lock->acquire( WordPressUpdaterLock::attempt_operation( self::ATTEMPT ) );
		$page  = $this->render();

		self::assertStringContainsString( 'This deployment still holds the package lock', $page );
		self::assertStringContainsString( 'name="ran_booster[action]" value="release-updater-lock"', $page );
		self::assertStringContainsString( 'name="ran_booster[lock_token]" value="' . $token . '"', $page );
		self::assertSame( 'ran-booster-release-updater-lock|' . $token, self::minted_nonce( $page ) );
		self::assertStringContainsString( 'name="ran_booster[confirm_stopped]" value="1" required', $page );

		$logged = $this->logged_lines( fn () => $this->submit( $page, $lock ) );
		self::assertSame( array( 'ran-booster-release-updater-lock|' . $token ), $GLOBALS['ran_booster_test_nonce_checks'] );
		self::assertArrayNotHasKey( 'auto_updater.lock', $this->database->option_rows );
		self::assertArrayNotHasKey( WordPressUpdaterLock::OWNER_OPTION, $this->database->option_rows );
		self::assertStringNotContainsString( 'release-updater-lock', $this->render() );
		self::assertSame( array( '[ran-booster] updater lock owner release {"step":"updater_lock_owner_release","operation":"deployment_attempt_17","event":"released"}' ), $logged );
		self::assertStringNotContainsString( $token, implode( "\n", $logged ) );
	}

	/** @return iterable<string, array{array<string, string>}> */
	public static function other_holders(): iterable {
		$token = '1700000000.' . str_repeat( '1', 27 );
		yield 'no lock is held' => array( array() );
		yield 'only this attempt\'s record is left behind' => array( array( WordPressUpdaterLock::OWNER_OPTION => $token . '|deployment_attempt_17|1700000000' ) );
		yield 'a later attempt holds it' => array(
			array(
				'auto_updater.lock'                => $token,
				WordPressUpdaterLock::OWNER_OPTION => $token . '|deployment_attempt_18|1700000000',
			),
		);
		yield 'an attempt whose id extends this one holds it' => array(
			array(
				'auto_updater.lock'                => $token,
				WordPressUpdaterLock::OWNER_OPTION => $token . '|deployment_attempt_170|1700000000',
			),
		);
		yield 'another Booster operation holds it' => array(
			array(
				'auto_updater.lock'                => $token,
				WordPressUpdaterLock::OWNER_OPTION => $token . '|package_operation|1700000000',
			),
		);
		yield 'a foreign WordPress lock holds it' => array( array( 'auto_updater.lock' => '1700000001' ) );
		yield 'a foreign lock replaced this attempt\'s row' => array(
			array(
				'auto_updater.lock'                => '1700000001',
				WordPressUpdaterLock::OWNER_OPTION => $token . '|deployment_attempt_17|1700000000',
			),
		);
		yield 'a new Booster token replaced this attempt\'s row' => array(
			array(
				'auto_updater.lock'                => '1700000002.' . str_repeat( '2', 27 ),
				WordPressUpdaterLock::OWNER_OPTION => $token . '|deployment_attempt_17|1700000000',
			),
		);
	}

	/** @param array<string, string> $options */
	#[DataProvider( 'other_holders' )]
	public function test_no_release_is_offered_unless_the_record_names_this_attempt_and_the_current_lock( array $options ): void {
		$this->database->option_rows = $options;
		$page                        = $this->render();

		self::assertStringContainsString( 'Deployment activity details', $page );
		self::assertStringNotContainsString( 'release-updater-lock', $page );
		self::assertStringNotContainsString( 'still holds the package lock', $page );
		self::assertSame( $options, $this->database->option_rows );
	}

	/** @return iterable<string, array{string}> */
	public static function release_capabilities(): iterable {
		foreach ( array( 'manage_options', 'update_plugins', 'update_themes' ) as $capability ) {
			yield "without {$capability}" => array( $capability );
		}
	}

	#[DataProvider( 'release_capabilities' )]
	public function test_an_operator_the_release_route_would_refuse_is_offered_no_release( string $capability ): void {
		( new WordPressUpdaterLock() )->acquire( WordPressUpdaterLock::attempt_operation( self::ATTEMPT ) );
		$GLOBALS['ran_booster_test_capabilities'][ $capability ] = false;

		self::assertStringNotContainsString( 'release-updater-lock', $this->render() );
	}

	public function test_a_release_form_left_open_after_the_lock_changed_hands_releases_nothing(): void {
		$lock  = new WordPressUpdaterLock();
		$token = $lock->acquire( WordPressUpdaterLock::attempt_operation( self::ATTEMPT ) );
		$stale = $this->render();
		// The attempt's lock is released elsewhere and a later attempt takes the lock before the stale form is sent.
		self::assertTrue( $lock->release( $token ) );
		$later  = $lock->acquire( WordPressUpdaterLock::attempt_operation( self::ATTEMPT + 1 ) );
		$record = $this->database->option_rows[ WordPressUpdaterLock::OWNER_OPTION ] ?? null;
		self::assertNotSame( $token, $later );

		$logged = $this->logged_lines( fn () => $this->submit( $stale, $lock, released: false ) );
		self::assertSame( $later, $this->database->option_rows['auto_updater.lock'] ?? null );
		self::assertSame( $record, $this->database->option_rows[ WordPressUpdaterLock::OWNER_OPTION ] ?? null );
		self::assertStringNotContainsString( 'release-updater-lock', $this->render() );
		self::assertSame( array( '[ran-booster] updater lock owner release {"step":"updater_lock_owner_release","operation":"deployment_attempt_18","event":"not_released"}' ), $logged );
		self::assertStringNotContainsString( $token, implode( "\n", $logged ) );
		self::assertStringNotContainsString( $later, implode( "\n", $logged ) );
	}

	public function test_restoration_uncertain_notice_renders_heading_in_title_part_preserving_aria_labelledby(): void {
		$this->database->rows = array(
			array_replace(
				self::attempt_row(),
				array(
					'state'        => 'needs_attention',
					'outcome_code' => 'restoration_uncertain',
				)
			),
		);

		$html = $this->render();

		self::assertMatchesRegularExpression(
			'~<section aria-labelledby="ran-booster-historical-uncertainty-heading">\s*<div class="notice notice-warning inline ran-wp-ui-notice ran-wp-ui-box-sizing is-warning" data-ran-booster-ui-notice data-ran-booster-ui-notice-intent="warning">\s*<h4 id="ran-booster-historical-uncertainty-heading" class="ran-wp-ui-text is-heading-md ran-wp-ui-notice__title">Before you retry</h4>\s*<div class="ran-wp-ui-text is-body-md ran-wp-ui-notice__description" data-ran-booster-ui-notice-content>\s*<p>Check that the package is present,~',
			$html
		);
		self::assertStringNotContainsString( '<h4 id="ran-booster-historical-uncertainty-heading">Before you retry</h4>', $html );
	}

	private function render(): string {
		$_GET                   = array(
			'attempt'   => (string) self::ATTEMPT,
			'reference' => self::REFERENCE,
		);
		$activity               = new ActivityConnection();
		$activity->read_results = array( array() );
		$attempts               = new DeploymentAttemptRepository( $this->database, 'wp_ran_booster_deployment_attempts', database_lifecycle: $this->createStub( Database::class ) );
		$deployment_activity    = ( new DeploymentAdminPresenter( attempts: $attempts, activity_store: new ActivityStore( $activity ) ) )->activity();
		$troubleshooting_base   = 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=troubleshooting';
		ob_start();
		require dirname( __DIR__, 2 ) . '/views/attempts/detail.php';
		return (string) ob_get_clean();
	}

	/** Post the rendered form's own fields, with the nonce WordPress would verify against the posted token's action. */
	private function submit( string $page, WordPressUpdaterLock $lock, bool $released = true ): void {
		$posted                                  = self::field( '/name="ran_booster\[lock_token\]" value="([^"]+)"/', $page );
		$GLOBALS['ran_booster_test_nonce_valid'] = self::minted_nonce( $page ) === 'ran-booster-release-updater-lock|' . $posted;
		$dashboard                               = $this->createMock( Dashboard::class );
		$dashboard->expects( $released ? self::once() : self::never() )->method( 'add_message' )->with( 'The package lock was released.' );
		$dashboard->expects( $released ? self::never() : self::once() )->method( 'add_failure_message' );
		( new DeploymentAdminController( $dashboard, updater_lock: $lock ) )->manage_deployment_attempt(
			'release-updater-lock',
			array(
				'lock_token'      => $posted,
				'confirm_stopped' => '1',
			),
			true
		);
	}

	private static function minted_nonce( string $page ): string {
		return self::field( '/name="_wpnonce" value="(?:nonce-for-)?([^"]+)"/', $page );
	}

	private static function field( string $pattern, string $page ): string {
		if ( 1 !== preg_match( $pattern, $page, $field ) ) {
			self::fail( 'The Release form is missing a field.' );
		}
		return html_entity_decode( $field[1], ENT_QUOTES );
	}

	/**
	 * @param callable(): void $action
	 * @return list<string>
	 */
	private function logged_lines( callable $action ): array {
		$directory = sys_get_temp_dir() . '/ran-attempt-lock-log-' . bin2hex( random_bytes( 8 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Isolated capture fixture.
		self::assertTrue( mkdir( $directory, 0700 ) );
		$capture = new TemporaryDebugCapture( $directory . '/secrets.json' );
		BoosterLogger::configure_capture( $capture );
		try {
			$capture->start();
			$action();
			return array_values( array_map( 'strval', array_column( $capture->snapshot()['entries'], 'line' ) ) );
		} finally {
			BoosterLogger::configure_capture( null );
			foreach ( (array) glob( $directory . '/*' ) as $file ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Isolated capture fixture.
				unlink( (string) $file );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Isolated capture fixture.
			rmdir( $directory );
		}
	}

	/** @return array<string, mixed> */
	private static function attempt_row(): array {
		return array(
			'id'                      => self::ATTEMPT,
			'correlation_id'          => self::REFERENCE,
			'source'                  => 'manual',
			'operation'               => 'update',
			'package_type'            => 'plugin',
			'package_slug'            => 'example',
			'package_source'          => 'branch',
			'package_source_revision' => 1,
			'release_identity'        => null,
			'provider'                => 'gh',
			'provider_repository_id'  => 'R_example',
			'requested_ref'           => 'main',
			'resolved_ref'            => null,
			'delivery_id'             => null,
			'delivery_digest'         => null,
			'state'                   => 'failed',
			'mutation_started_at'     => '2026-11-17 00:00:01',
			'outcome_code'            => 'worker_stopped',
			'request_json'            => '{"repository":"org/example","credential_id":null,"private":false,"configured_branch":"main","package_slug":"example","subdirectory":null,"deployment_policy":"manual","initiating_user_id":1,"maximum_artifact_bytes":52428800}',
			'created_at'              => '2026-11-17 00:00:00',
			'finished_at'             => '2026-11-17 00:00:02',
		);
	}
}
