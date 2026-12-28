<?php
/**
 * Unit tests for site-wide GeneralPreferenceStore persistence, locks, and projection invariants.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Settings;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\Admin\GeneralSettingsAdminService;
use RAN\Admin\GitHubVisibility;
use RAN\Admin\PackageStatusProjection;
use RAN\Deployment\DeploymentPolicy;
use RAN\PackageArtifactLimit;
use RAN\PackageSource;
use RAN\Settings\GeneralPreferenceStore;
use RAN\Storage\PluginRepository;
use RAN\Storage\ThemeRepository;
use RAN\Tests\Support\CapturesBoosterLog;
use RAN\WordPress\CoreSelfUpdatePolicy;

/**
 * Verifies GeneralPreferenceStore persistence, validation, scoped tokens, revisions, and constant overrides.
 *
 * Every test runs in a clean-slate subprocess and loads GeneralPreferenceStoreWordPressFunctions inside #[Before]
 * so namespace-local RAN\Settings doubles never leak into the parent PHPUnit process.
 */
final class GeneralPreferenceStoreTest extends TestCase {
	use CapturesBoosterLog;

	private const PREFERENCE_CONSTANTS = array(
		'RAN_BOOSTER_HIDE_GITHUB_UI',
		'RAN_BOOSTER_SELF_UPDATE_MODE',
		'RAN_BOOSTER_HISTORY_ROWS',
		'RAN_BOOSTER_HISTORY_DAYS',
		'RAN_BOOSTER_MAX_DOWNLOAD_BYTES',
		'RAN_BOOSTER_ALLOW_BRANCH_SOURCES',
		'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS',
		'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES',
		'RAN_BOOSTER_ADVISORIES',
	);

	private GeneralPreferenceDatabase $database;
	private GeneralPreferenceStore $store;

	#[Before]
	protected function reset_case(): void {
		require_once __DIR__ . '/GeneralPreferenceStoreWordPressFunctions.php';

		$GLOBALS['ran_booster_general_preference_raw']   = null;
		$GLOBALS['ran_booster_general_preference_cache'] = array();
		$GLOBALS['ran_booster_general_preference_reads'] = 0;
		unset(
			$GLOBALS['ran_booster_general_preference_swap_after_first_read'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_general_preference_gadget_woken'],
			$GLOBALS['ran_booster_test_home_url'],
			$GLOBALS['ran_booster_test_capabilities'],
			$GLOBALS['ran_booster_uninstall_deleted_transients'],
			$GLOBALS['ran_booster_uninstall_transients']
		);
		$this->database = new GeneralPreferenceDatabase();
		$this->store    = new GeneralPreferenceStore();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled test-only database boundary.
		$GLOBALS['wpdb'] = $this->database;
		// The stubs' default home is localhost; source overrides are only editable off a development site.
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
	}

	#[After]
	protected function clean_up_case(): void {
		$this->stop_log_capture();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_persistence_projection_validation_tokens_revisions_and_scopes(): void {
		self::assert_constants_undefined( ...self::PREFERENCE_CONSTANTS );

		$this->assert_projection_fallbacks_malformed_documents_and_fresh_reads();
		$this->assert_save_validation_mib_rounding_and_eligibility_contracts();
		$this->assert_scoped_tokens_revisions_and_rollback_contracts();
		$this->assert_later_scopes_address_binding_and_serialized_object_safety();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_general_settings_admin_service_clears_update_transients_when_mutable_release_auto_updates_changes(): void {
		self::assert_constants_undefined( 'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES' );
		require_once dirname( __DIR__ ) . '/Support/WordPressTestStubs.php';
		require_once dirname( __DIR__ ) . '/Uninstall/UninstallWordPressFunctions.php';

		$GLOBALS['ran_booster_uninstall_deleted_transients'] = array();
		$GLOBALS['ran_booster_uninstall_transients']         = array();
		$GLOBALS['ran_booster_test_home_url']                = 'https://example.test';
		$GLOBALS['ran_booster_test_capabilities']            = array(
			'manage_options' => true,
			'update_plugins' => true,
			'update_themes'  => true,
		);
		$this->seed( array() );

		$service = new GeneralSettingsAdminService(
			$this->createStub( PluginRepository::class ),
			$this->createStub( ThemeRepository::class ),
			$this->store,
			new GitHubVisibility( $this->store, null, $this->database )
		);
		$outcome = $service->save(
			array(
				'scope'       => 'mutable_release_auto_updates',
				'token'       => $this->tokens()['mutable_release_auto_updates'],
				'preferences' => array( 'mutable_release_auto_updates' => '1' ),
			),
			dirname( __DIR__, 2 ) . '/ran-booster.php',
			'1.0.0'
		);

		self::assertTrue( $outcome['saved'], (string) ( $outcome['feedback'] ?? '' ) );
		self::assertSame( array( 'update_plugins', 'update_themes' ), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_code_locks_and_mutable_release_constant_overrides(): void {
		self::assert_constants_undefined(
			'RAN_BOOSTER_SELF_UPDATE_MODE',
			'RAN_BOOSTER_HISTORY_ROWS',
			'RAN_BOOSTER_HISTORY_DAYS',
			'RAN_BOOSTER_MAX_DOWNLOAD_BYTES',
			'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES'
		);

		// Locked toggle scope is rejected when governed by a constant.
		define( 'RAN_BOOSTER_SELF_UPDATE_MODE', 'disabled' );
		self::assertSame( 'invalid', $this->save_preferences( array( 'self_update_discovery' => '1' ), scope: 'self_update_discovery' ) );
		$this->reset_case();

		// Code locks preserve dormant saved values and surface invalid code constants.
		define( 'RAN_BOOSTER_HISTORY_ROWS', null );
		define( 'RAN_BOOSTER_HISTORY_DAYS', 1 );
		define( 'RAN_BOOSTER_MAX_DOWNLOAD_BYTES', false );
		$this->seed(
			array(
				'self_update_discovery' => true,
				'history_rows'          => 300,
				'history_days'          => 7,
				'max_download_bytes'    => 1048576,
			)
		);
		$projection = $this->store->projection();
		self::assertTrue( $projection['self_update_discovery']['locked'] );
		self::assertFalse( $projection['self_update_discovery']['value'] );
		self::assertSame( 'invalid_code', $projection['history_rows']['error'] );
		self::assertSame( 'invalid_code', $projection['max_download_bytes']['error'] );
		self::assertSame( 'saved', $this->save_preferences( array( 'hide_github' => '1' ) ) );
		$stored = $this->stored_document();
		self::assertTrue( $stored['self_update_discovery'] );
		self::assertSame( 300, $stored['history_rows'] );
		$this->reset_case();

		// Mutable release auto-updates constant locks the preference to true where no other constant is true.
		define( 'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES', true );
		self::assertSame( self::expected_field( true, 'code', true ), $this->store->projection()['mutable_release_auto_updates'] );
		self::assertTrue( $this->store->allows_mutable_release_auto_updates() );
		self::assertNull( PackageStatusProjection::release_not_immutable_warning( PackageSource::RELEASE_ASSET, DeploymentPolicy::AUTOMATIC, false, false, '1.2.3', 'bb' ) );
	}

	/** @return array<string,array{mixed,bool,string,bool,?string,bool}> */
	public static function constant_override_cases(): array {
		return array(
			'boolean false'        => array( false, true, '1', false, null, true ),
			'boolean true'         => array( true, false, '0', true, null, false ),
			'invalid string yes'   => array( 'yes', false, '0', true, 'invalid_code', true ),
			'invalid null'         => array( null, false, '0', true, 'invalid_code', false ),
			'invalid string false' => array( 'false', false, '0', true, 'invalid_code', false ),
			'invalid empty string' => array( '', false, '0', true, 'invalid_code', false ),
			'invalid integer zero' => array( 0, false, '0', true, 'invalid_code', false ),
			'invalid integer one'  => array( 1, false, '0', true, 'invalid_code', false ),
		);
	}

	#[DataProvider( 'constant_override_cases' )]
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_boolean_and_invalid_constant_overrides(
		mixed $constant_value,
		bool $saved_value,
		string $submitted_value,
		bool $expected_value,
		?string $expected_error,
		bool $check_malformed_option
	): void {
		self::assert_constants_undefined(
			'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS',
			'RAN_BOOSTER_ALLOW_BRANCH_SOURCES',
			'RAN_BOOSTER_HIDE_GITHUB_UI',
			'RAN_BOOSTER_ADVISORIES'
		);

		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		$this->seed( array( 'deployment_failure_emails' => $saved_value ) );
		$before = $GLOBALS['ran_booster_general_preference_raw'];
		self::assertSame( self::expected_field( $expected_value, 'code', true, $expected_error ), $this->store->projection()['deployment_failure_emails'] );
		self::assertSame( $expected_value, $this->store->deployment_failure_emails() );
		self::assertSame( $expected_value, $this->store->deployment_failure_emails( true ) );
		self::assertSame( 'invalid', $this->save_preferences( array( 'deployment_failure_emails' => $submitted_value ), scope: 'deployment_failure_emails' ) );
		self::assertSame( $before, $GLOBALS['ran_booster_general_preference_raw'] );
		self::assertSame( $saved_value, $this->stored_document()['deployment_failure_emails'] );
		$this->reset_case();

		if ( $check_malformed_option ) {
			// Verify malformed option reporting while RAN_BOOSTER_HIDE_GITHUB_UI is still undefined.
			$GLOBALS['ran_booster_general_preference_raw'] = 'not-an-array';
			$snapshot                                      = $this->store->view_snapshot();
			self::assertTrue( $snapshot['malformed'] );
			self::assertSame( 'invalid_saved', $snapshot['fields']['hide_github']['error'] );
			self::assertFalse( $snapshot['fields']['branch_sources']['locked'] );
			self::assertSame( self::expected_field( $expected_value, 'code', true, $expected_error ), $snapshot['fields']['deployment_failure_emails'] );
			$this->reset_case();
		}

		if ( false === $constant_value ) {
			define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', false );
			$GLOBALS['ran_booster_test_environment_type'] = 'development';
			$GLOBALS['ran_booster_test_home_url']         = 'https://example.com';
			$this->seed(
				array(
					'branch_sources'         => true,
					'branch_sources_address' => 'old.example.com',
				)
			);
			$saved = $GLOBALS['ran_booster_general_preference_raw'];
			self::assertSame( self::expected_field( true, 'default', true ), $this->store->projection()['branch_sources'], 'A development site wins over the saved value and over a false constant, as PackageSourceGate does.' );
			self::assertSame( 'invalid', $this->save_preferences( array( 'branch_sources' => '0' ), scope: 'branch_sources' ) );
			self::assertSame( $saved, $GLOBALS['ran_booster_general_preference_raw'], 'A posted save leaves the stored value untouched.' );
			$GLOBALS['ran_booster_test_environment_type'] = 'production';
			self::assertSame( array( false, 'code' ), array( $this->store->projection()['branch_sources']['value'], $this->store->projection()['branch_sources']['source'] ), 'The constant applies once it is no longer a development site.' );
			$this->reset_case();

			define( 'RAN_BOOSTER_HIDE_GITHUB_UI', false );
			$this->seed( array( 'hide_github' => true ) );
			self::assertSame( 'saved', $this->save_preferences( $this->submission( array( 'history_rows' => '300' ), array( 'hide_github' ) ) ) );
			self::assertTrue( $this->stored_document()['hide_github'] );
			$GLOBALS['ran_booster_general_preference_cache'] = array();
			self::assertTrue( $this->store->clear_confirmed_github_hide_request() );
			self::assertFalse( $this->stored_document()['hide_github'] );
			self::assertSame( array(), $GLOBALS['ran_booster_general_preference_cache'], 'The outer management transaction owns cache invalidation after COMMIT.' );
		} elseif ( true === $constant_value ) {
			define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
			$GLOBALS['ran_booster_test_home_url'] = 'https://example.com';
			$this->seed( array( 'branch_sources' => false ) );
			self::assertSame( self::expected_field( true, 'code', true ), $this->store->projection()['branch_sources'] );
			self::assertSame( 'invalid', $this->save_preferences( array( 'branch_sources' => '0' ), scope: 'branch_sources' ) );
			$this->reset_case();

			$this->assert_github_hide_constant_projection( true, false, true, null );

			// Invalid security-advisories constant fails closed where every other constant in this process is true.
			define( 'RAN_BOOSTER_ADVISORIES', 'off' );
			self::assertFalse( $this->store->security_advisories( true ) );
			self::assertSame( self::expected_field( false, 'code', true, 'invalid_code' ), $this->store->view_snapshot()['fields']['security_advisories'] );
		} elseif ( 'yes' === $constant_value ) {
			define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', 'yes' );
			$projection = $this->store->projection();
			self::assertSame( array( false, 'invalid_code' ), array( $projection['branch_sources']['value'], $projection['branch_sources']['error'] ) );
			$this->reset_case();

			$this->assert_github_hide_constant_projection( 'yes', true, false, 'invalid_code' );
		} elseif ( null === $constant_value ) {
			$this->assert_github_hide_constant_projection( null, true, false, 'invalid_code' );
		}
	}

	private function assert_projection_fallbacks_malformed_documents_and_fresh_reads(): void {
		// Saved GitHub hide fallback applies without a code override and rejects malformed saved values.
		$this->seed(
			array(
				'hide_github'  => false,
				'history_rows' => '300',
				'unknown'      => 'retained',
			)
		);
		$projection = $this->store->projection();
		self::assertSame( 'saved', $projection['hide_github']['source'] );
		self::assertFalse( $projection['hide_github']['value'] );
		self::assertSame( 2000, $projection['history_rows']['value'] );
		self::assertSame( 'invalid_saved', $projection['history_rows']['error'] );
		$this->reset_case();

		// Old archive preference key is inert after the beta rename.
		$this->seed( array( 'max_archive_bytes' => 1048576 ) );
		$projection = $this->store->projection();
		self::assertSame( 52428800, $projection['max_download_bytes']['value'] );
		self::assertSame( 'default', $projection['max_download_bytes']['source'] );
		self::assertSame( 52428800, PackageArtifactLimit::resolve() );
		$this->reset_case();

		// Malformed option document is visible and cannot be saved.
		$GLOBALS['ran_booster_general_preference_raw'] = 'not-an-option-document';
		self::assertTrue( $this->store->snapshot()['malformed'] );
		self::assertSame( 'invalid_saved', $this->store->projection()['hide_github']['error'] );
		self::assertSame( 'failed', $this->save_preferences( array() ) );
		$this->reset_case();

		// View snapshot never pairs fields with a token from a later read.
		$this->seed( array( 'history_rows' => 300 ) );
		$GLOBALS['ran_booster_general_preference_cached_option'] = array( 'history_rows' => 400 );
		$view = $this->store->view_snapshot();
		self::assertSame( 1, $this->database->fresh_reads );
		self::assertSame( 300, $view['fields']['history_rows']['value'] );
		self::assertSame( hash( 'sha256', \RAN\Settings\maybe_serialize( array( 'history_rows' => 300 ) ) ), $view['token'] );
		$this->reset_case();

		// Self-update policy refreshes preferences only for explicit admission.
		$this->seed( array( 'self_update_discovery' => true ) );
		$first = CoreSelfUpdatePolicy::detect( '/missing/ran-booster.php', '1.2.3' );
		self::assertSame( 'auto', $first->diagnostics()['requested_mode'] );
		self::assertSame( array(), $GLOBALS['ran_booster_general_preference_cache'], 'Ordinary bootstrap policy reads preserve the option cache.' );
		self::assertSame( 0, $this->database->fresh_reads, 'Ordinary bootstrap policy reads preserve the cached option path.' );

		$this->seed( array( 'self_update_discovery' => false ) );
		self::assertTrue( $this->store->projection()['self_update_discovery']['value'] );

		$second = CoreSelfUpdatePolicy::detect( '/missing/ran-booster.php', '1.2.3', true );
		self::assertSame( 'disabled', $second->diagnostics()['requested_mode'] );
		self::assertSame( 1, $this->database->fresh_reads, 'Explicit admission reads the persisted option directly.' );
		self::assertSame( array(), $GLOBALS['ran_booster_general_preference_cache'], 'Fresh admission does not evict alloptions.' );
		$this->reset_case();

		// Actual policy consumers read valid saved fallbacks.
		$this->seed(
			array(
				'history_rows'          => 300,
				'history_days'          => 7,
				'max_download_bytes'    => 1048576,
				'self_update_discovery' => false,
			)
		);
		self::assertSame(
			array(
				'valid'        => true,
				'maximum_rows' => 300,
				'maximum_days' => 7,
				'source'       => 'configured',
			),
			ActivityStore::retention_policy()
		);
		self::assertSame( 1048576, PackageArtifactLimit::resolve() );
		self::assertSame( 'disabled', CoreSelfUpdatePolicy::detect( '/missing/ran-booster.php', '1.2.3' )->diagnostics()['requested_mode'] );
		$this->reset_case();
	}

	private function assert_save_validation_mib_rounding_and_eligibility_contracts(): void {
		// Save uses the posted snapshot, preserves unknown values, and rejects stale/invalid submissions.
		$this->seed( array( 'unknown' => 'retained' ) );
		$result = $this->save_preferences(
			array(
				'history_days'          => '7',
				'hide_github'           => '1',
				'history_rows'          => '300',
				'max_download_bytes'    => '1048576',
				'self_update_discovery' => '0',
			)
		);
		self::assertSame( 'saved', $result );
		self::assertSame(
			array(
				'unknown'               => 'retained',
				'hide_github'           => true,
				'self_update_discovery' => false,
				'history_rows'          => 300,
				'history_days'          => 7,
				'max_download_bytes'    => 1048576,
				'_revisions'            => self::revisions_map( 1, 1, 1 ),
			),
			$this->stored_document()
		);
		self::assertSame( 'stale', $this->save_preferences( array(), 'not-the-token' ) );
		self::assertSame( 'invalid', $this->save_preferences( array( 'hide_github' => '1.0' ) ) );
		$this->reset_case();

		// Confirmed management clears true but never seeds an absent value.
		self::assertTrue( $this->store->clear_confirmed_github_hide_request() );
		self::assertNull( $GLOBALS['ran_booster_general_preference_raw'] );
		$this->seed(
			array(
				'hide_github'  => true,
				'history_rows' => 300,
			)
		);
		self::assertTrue( $this->store->clear_confirmed_github_hide_request() );
		self::assertFalse( $this->stored_document()['hide_github'] );
		$this->reset_case();

		// Parser rejects unknown keys, arrays, exponents, overflow, and out-of-range values while accepting bounds.
		$editable = array_keys( $this->submission() );
		foreach (
			array(
				array( 'unknown' => '1' ),
				array( 'history_rows' => array( '300' ) ),
				array( 'history_rows' => '3e2' ),
				array( 'history_rows' => '999999999999999999999999' ),
				array( 'history_days' => '0' ),
				array( 'max_download_bytes' => '536870912' ),
			) as $change
		) {
			self::assertNull( $this->store->parse_submission( $this->submission( $change ), $editable ) );
		}
		$boundary = $this->submission(
			array(
				'history_rows'       => '200',
				'history_days'       => '365',
				'max_download_bytes' => '536870911',
			)
		);
		self::assertSame(
			array(
				'hide_github'           => false,
				'self_update_discovery' => true,
				'history_rows'          => 200,
				'history_days'          => 365,
				'max_download_bytes'    => 536870911,
			),
			$this->store->parse_submission( $boundary, $editable )
		);
		$this->reset_case();

		// MiB submission rounds new values, preserves exact existing bytes, and rejects invalid MiB inputs.
		$editable = array_keys( $this->submission() );
		$values   = $this->submission( array(), array( 'max_download_bytes' ) );
		foreach (
			array(
				array( '50.5', 52953088, '' ),
				array( '50.1', 52533658, '' ),
				array( '50.00000095367431640625', 52428801, 'An existing exact byte limit must round trip through its finite MiB representation.' ),
			) as [$mib, $expected_bytes, $message]
		) {
			$values['max_download_mib'] = $mib;
			$parsed                     = $this->store->parse_submission( $values, $editable );
			self::assertIsArray( $parsed );
			self::assertSame( $expected_bytes, $parsed['max_download_bytes'], $message );
		}
		$this->seed( array( 'max_download_bytes' => 52428801 ) );
		self::assertSame( 'saved', $this->save_preferences( $values ) );
		self::assertSame( 52428801, $this->stored_document()['max_download_bytes'] );
		foreach ( array( '0', '-1', '512', '5e1', '999999999999999999999999' ) as $mib ) {
			$values['max_download_mib'] = $mib;
			self::assertNull( $this->store->parse_submission( $values, $editable ), $mib );
		}
		$this->reset_case();

		// Unchanged and failed writes are reported honestly.
		self::assertSame( 'saved', $this->save_preferences( $this->submission() ) );
		$this->database->fail_writes = true;
		self::assertSame( 'failed', $this->save_preferences( $this->submission( array( 'history_rows' => '300' ) ) ) );
		$this->reset_case();

		// Ineligible save preserves dormant hide and rejects a stale hide field.
		$this->seed( array( 'hide_github' => true ) );
		$without_hide = $this->submission( array( 'history_rows' => '300' ), array( 'hide_github' ) );
		self::assertSame( 'saved', $this->save_preferences( $without_hide, hide_eligible: false ) );
		self::assertTrue( $this->stored_document()['hide_github'] );
		self::assertSame( 'stale', $this->save_preferences( $this->submission(), hide_eligible: false ) );
		$this->reset_case();
	}

	private function assert_scoped_tokens_revisions_and_rollback_contracts(): void {
		// Scoped tokens isolate changes and reject unchanged retries and ABA replays.
		$initial = $this->tokens();
		self::assertSame( 'saved', $this->save_preferences( array( 'hide_github' => '1' ), $initial['hide_github'], 'hide_github' ) );
		$after = $this->tokens();
		self::assertSame( $initial['numeric'], $after['numeric'] );
		self::assertSame( 'saved', $this->save_preferences( array( 'hide_github' => '0' ), $after['hide_github'], 'hide_github' ) );
		self::assertSame( 'stale', $this->save_preferences( array( 'hide_github' => '1' ), $initial['hide_github'], 'hide_github' ) );

		$token = $this->tokens()['hide_github'];
		self::assertSame( 'saved', $this->save_preferences( array( 'hide_github' => '0' ), $token, 'hide_github' ) );
		self::assertSame( 'stale', $this->save_preferences( array( 'hide_github' => '0' ), $token, 'hide_github' ) );
		self::assertSame(
			'invalid',
			$this->save_preferences(
				array(
					'hide_github'  => '1',
					'history_rows' => '300',
				),
				scope: 'hide_github'
			)
		);
		self::assertSame( 'stale', $this->save_preferences( array( 'hide_github' => '1' ), scope: 'hide_github', hide_eligible: false ) );
		$this->reset_case();

		// Numeric scope saves only numeric values and keeps toggle tokens intact.
		$before = $this->tokens();
		$values = array(
			'history_rows'     => '300',
			'history_days'     => '7',
			'max_download_mib' => '50',
		);
		self::assertSame( 'saved', $this->save_preferences( $values, $before['numeric'], 'numeric' ) );
		$after = $this->tokens();
		self::assertSame( $before['hide_github'], $after['hide_github'] );
		self::assertSame( $before['self_update_discovery'], $after['self_update_discovery'] );
		self::assertSame( 300, $this->store->projection()['history_rows']['value'] );
		$this->reset_case();

		// Corrupt revisions fail closed and management clear advances only hide_github.
		foreach (
			array(
				null,
				array(),
				array( 'hide_github' => 0 ),
				self::revisions_map( extra: array( 'extra' => -1 ) ),
				self::revisions_map( extra: array( 'extra' => '0' ) ),
				self::revisions_map( extra: array( 7 => 0 ) ),
				self::revisions_map( -1 ),
				self::revisions_map( PHP_INT_MAX ),
				self::revisions_map( 0, 0, '0' ),
			) as $bad
		) {
			$this->seed_hide_with_revisions( $bad );
			self::assertSame( 'failed', $this->save_preferences( $this->submission() ) );
			self::assertFalse( $this->store->clear_confirmed_github_hide_request() );
		}
		$this->seed( array( '_revisions' => self::revisions_map( 0, 0, PHP_INT_MAX ) ) );
		self::assertSame( 'failed', $this->save_preferences( $this->submission( array(), array( 'hide_github', 'self_update_discovery' ) ), scope: 'numeric' ) );
		$this->seed( array( 'hide_github' => true ) );
		$before = $this->tokens();
		self::assertTrue( $this->store->clear_confirmed_github_hide_request() );
		$after = $this->tokens();
		self::assertNotSame( $before['hide_github'], $after['hide_github'] );
		self::assertSame( $before['numeric'], $after['numeric'] );
		self::assertSame( self::revisions_map( 1 ), $this->stored_document()['_revisions'] );
		$this->reset_case();

		// Unknown revision scopes pass through and round-trip opaquely.
		$unknown = array( 'notify_releases' => 7 ) + self::revisions_map( 3, 1, 2, array( 'zz_future' => PHP_INT_MAX ) );
		$this->seed_hide_with_revisions( $unknown );
		self::assertFalse( $this->store->snapshot()['malformed'] );
		$tokens = $this->tokens();

		$this->seed_hide_with_revisions( self::revisions_map( 3, 1, 2 ) );
		self::assertSame( $tokens, $this->tokens(), 'Known-scope tokens must not depend on unknown counters.' );

		$this->seed_hide_with_revisions( $unknown );
		self::assertSame( 'saved', $this->save_preferences( $this->submission( array( 'history_rows' => '300' ), array( 'hide_github', 'self_update_discovery' ) ), scope: 'numeric' ) );
		self::assertSame( array_merge( $unknown, array( 'numeric' => 3 ) ), $this->stored_document()['_revisions'] );
		self::assertSame( 'saved', $this->save_preferences( $this->submission( array( 'history_rows' => '400' ) ) ) );
		self::assertSame( array_merge( $unknown, self::revisions_map( 4, 2, 4 ) ), $this->stored_document()['_revisions'] );

		$this->seed_hide_with_revisions( self::revisions_map( extra: array( 'notify_releases' => 7 ) ) );
		self::assertTrue( $this->store->clear_confirmed_github_hide_request() );
		$revisions = $this->stored_document()['_revisions'];
		self::assertSame( 1, $revisions['hide_github'] );
		self::assertSame( 7, $revisions['notify_releases'] );
		$this->reset_case();

		// Tokens are bound to the fixed scope even with matching absent values.
		$tokens = $this->tokens();
		self::assertNotSame( $tokens['hide_github'], $tokens['self_update_discovery'] );
		$this->reset_case();

		// Full no-op initializes and advances all revisions without mutating on read.
		self::assertNull( $GLOBALS['ran_booster_general_preference_raw'] );
		$this->store->view_snapshot();
		self::assertNull( $GLOBALS['ran_booster_general_preference_raw'] );
		foreach ( array( 1, 2 ) as $revision ) {
			self::assertSame( 'saved', $this->save_preferences( $this->submission() ) );
			self::assertSame( self::revisions_map( $revision, $revision, $revision ), $this->stored_document()['_revisions'] );
		}
		$this->reset_case();

		// Scope tokens track raw presence and type but not document key order.
		$this->seed(
			array(
				'history_rows' => 300,
				'history_days' => 7,
			)
		);
		$first = $this->tokens();
		$this->seed(
			array(
				'history_days' => 7,
				'history_rows' => 300,
			)
		);
		self::assertSame( $first, $this->tokens() );
		$this->seed( array() );
		$absent = $this->tokens()['hide_github'];
		$this->seed( array( 'hide_github' => false ) );
		$explicit = $this->tokens()['hide_github'];
		self::assertNotSame( $absent, $explicit );
		$this->seed( array( 'hide_github' => 0 ) );
		self::assertNotSame( $explicit, $this->tokens()['hide_github'] );
		$this->reset_case();

		// Management clear fences late scoped hide and documents the older-writer ABA boundary.
		$this->seed( array( 'hide_github' => true ) );
		$before = $this->tokens()['hide_github'];
		self::assertTrue( $this->store->clear_confirmed_github_hide_request() );
		self::assertSame( 'stale', $this->save_preferences( array( 'hide_github' => '1' ), $before, 'hide_github' ) );

		$after = $this->tokens()['hide_github'];
		// An old writer can preserve the unknown revision map while changing and restoring the value.
		$document                = $this->stored_document();
		$document['hide_github'] = true;
		$this->seed( $document );
		$document['hide_github'] = false;
		$this->seed( $document );
		self::assertSame( $after, $this->tokens()['hide_github'], 'Older writers do not advance the counter; ABA protection does not extend across them.' );
		$this->reset_case();

		// Failed write or commit does not advance metadata in rollback fixture.
		$this->seed( array( 'history_rows' => 300 ) );
		$original                    = $GLOBALS['ran_booster_general_preference_raw'];
		$this->database->fail_writes = true;
		self::assertSame( 'failed', $this->save_preferences( $this->submission() ) );
		self::assertSame( $original, $GLOBALS['ran_booster_general_preference_raw'] );
		$this->database->fail_writes = false;
		$this->database->fail_commit = true;
		self::assertSame( 'failed', $this->save_preferences( $this->submission() ) );
		self::assertSame( $original, $GLOBALS['ran_booster_general_preference_raw'] );
		$this->reset_case();

		// Failed commit issues ROLLBACK and leaves the connection ready for the next save.
		$this->seed( array( 'history_rows' => 300 ) );
		$original                    = $GLOBALS['ran_booster_general_preference_raw'];
		$this->database->queries     = array();
		$this->database->fail_commit = true;
		self::assertSame( 'failed', $this->save_preferences( $this->submission() ) );
		self::assertSame( $original, $GLOBALS['ran_booster_general_preference_raw'] );
		self::assertFalse( $this->database->in_transaction );

		$commit_index   = array_search( 'COMMIT', $this->database->queries, true );
		$rollback_index = array_search( 'ROLLBACK', $this->database->queries, true );
		self::assertIsInt( $commit_index );
		self::assertIsInt( $rollback_index );
		self::assertGreaterThan( $commit_index, $rollback_index );

		$this->database->fail_commit = false;
		self::assertSame( 'saved', $this->save_preferences( $this->submission( array( 'history_days' => '14' ) ) ) );
		self::assertFalse( $this->database->in_transaction );
		self::assertSame( 14, $this->store->history_days() );
		$this->reset_case();
	}

	private function assert_later_scopes_address_binding_and_serialized_object_safety(): void {
		// Branch source override saves alone, binds its address, normalizes www., and lapses when changed.
		$GLOBALS['ran_booster_test_home_url'] = 'http://WWW.Example.com/site/';
		self::assertFalse( $this->store->projection()['branch_sources']['value'], 'Off by default.' );
		self::assertSame( 'example.com/site', GeneralPreferenceStore::site_address() );
		self::assertSame( 'invalid', $this->save_preferences( $this->submission( array( 'branch_sources' => '1' ) ) ), 'An all-fields save never carries it.' );
		self::assertSame( 'saved', $this->save_preferences( array( 'branch_sources' => '1' ), scope: 'branch_sources' ) );
		$stored = $this->stored_document();
		self::assertSame( array( true, 'example.com/site' ), array( $stored['branch_sources'], $stored['branch_sources_address'] ) );
		self::assertSame( self::revisions_map( extra: array( 'branch_sources' => 1 ) ), $stored['_revisions'] );

		$GLOBALS['ran_booster_test_home_url'] = 'https://example.com/site';
		self::assertTrue( $this->store->projection()['branch_sources']['value'], 'A move to HTTPS without www. keeps it.' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://www.example.com/site/';
		self::assertTrue( $this->store->projection()['branch_sources']['value'], 'A move back to www. keeps it.' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://www.com';
		self::assertSame( 'www.com', GeneralPreferenceStore::site_address(), 'Two-label www.com must not be stripped to a bare TLD.' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://www.localhost:8080/app';
		self::assertSame( 'www.localhost:8080/app', GeneralPreferenceStore::site_address(), 'Two-label www.localhost must not be stripped.' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://copy.example.com/site';
		self::assertSame( self::expected_field( false, 'saved', false, 'address_changed' ), $this->store->projection()['branch_sources'] );

		self::assertSame( 'saved', $this->save_preferences( $this->submission() ) );
		self::assertSame( 1, $this->stored_document()['_revisions']['branch_sources'], 'An all-fields save leaves it alone.' );
		self::assertSame( 'saved', $this->save_preferences( array( 'branch_sources' => '0' ), scope: 'branch_sources' ) );
		$cleared = $this->stored_document();
		self::assertArrayNotHasKey( 'branch_sources', $cleared );
		self::assertArrayNotHasKey( 'branch_sources_address', $cleared );
		$this->reset_case();

		// Saved branch address with leading www. matches the normalized site address.
		$this->seed(
			array(
				'branch_sources'         => true,
				'branch_sources_address' => 'www.example.com/site',
				'_revisions'             => self::revisions_map( extra: array( 'branch_sources' => 1 ) ),
			)
		);
		$GLOBALS['ran_booster_test_home_url'] = 'https://example.com/site/';
		self::assertSame( self::expected_field( true, 'saved', false ), $this->store->projection()['branch_sources'] );
		$this->reset_case();

		// Retired source-override keys in a saved option remain inert and valid.
		$retired_revisions = array(
			'package_sources'    => 3,
			'prerelease_sources' => 2,
			'downgrades'         => 1,
		);
		$this->seed(
			array(
				'history_rows'               => 300,
				'package_sources'            => true,
				'package_sources_address'    => 'localhost',
				'prerelease_sources'         => true,
				'prerelease_sources_address' => 'example.com',
				'downgrades'                 => true,
				'downgrades_address'         => 'example.com',
				'_revisions'                 => self::revisions_map( 2, 1, 4, $retired_revisions ),
			)
		);
		self::assertFalse( $this->store->snapshot()['malformed'] );
		$projection = $this->store->projection();
		foreach ( array_keys( $retired_revisions ) as $retired_key ) {
			self::assertArrayNotHasKey( $retired_key, $projection );
		}
		foreach ( $projection as $field_key => $field ) {
			self::assertNull( $field['error'], 'Retired keys must not produce invalid_saved on ' . $field_key );
		}
		self::assertFalse( $projection['branch_sources']['value'] );

		$token = $this->store->snapshot()['token'];
		self::assertSame( 'invalid', $this->save_preferences( array( 'prerelease_sources' => '1' ), $token, 'prerelease_sources' ) );
		self::assertSame( 'invalid', $this->save_preferences( array( 'downgrades' => '1' ), $token, 'downgrades' ) );
		self::assertSame( 'saved', $this->save_preferences( $this->submission( array(), array( 'hide_github', 'self_update_discovery' ) ), scope: 'numeric' ) );
		self::assertSame( 'saved', $this->save_preferences( array( 'branch_sources' => '1' ), scope: 'branch_sources' ) );
		self::assertSame( self::revisions_map( 2, 1, 5, $retired_revisions + array( 'branch_sources' => 1 ) ), $this->stored_document()['_revisions'] );
		$this->reset_case();

		// Serialized PHP objects are rejected without instantiation, and truncated payloads emit no warnings.
		self::assertSame( 'plain', GeneralPreferenceStore::safe_unserialize( 'plain' ) );
		self::assertNull( GeneralPreferenceStore::safe_unserialize( 'N;' ) );
		self::assertSame( array( 'events' => array() ), GeneralPreferenceStore::safe_unserialize( 'a:1:{s:6:"events";a:0:{}}' ) );
		self::assertSame( 42, GeneralPreferenceStore::safe_unserialize( 42 ) );

		$GLOBALS['ran_booster_general_preference_gadget_woken'] = 0;
		$GLOBALS['ran_booster_general_preference_raw']          = \RAN\Settings\maybe_serialize( new GeneralPreferenceObjectGadget() );
		self::assertTrue( $this->store->snapshot()['malformed'] );
		self::assertSame( 0, self::gadget_wake_count() );

		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( array( 'nested' => new GeneralPreferenceObjectGadget() ) );
		$this->store->view_snapshot();
		self::assertSame( 0, self::gadget_wake_count() );

		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Assert truncated serialized bytes fail closed without leaking E_NOTICE/E_WARNING.
		set_error_handler(
			static function ( int $severity, string $message ) use ( &$warnings ): bool {
				$warnings[] = array( $severity, $message );
				return true;
			}
		);
		try {
			$GLOBALS['ran_booster_general_preference_raw'] = 'a:2:{s:4:"hide";b:1;';
			self::assertTrue( $this->store->snapshot()['malformed'] );
		} finally {
			restore_error_handler();
		}
		self::assertSame( array(), $warnings );
		$this->reset_case();

		// Deployment failure emails default On and save without site-address binding.
		self::assertSame( self::expected_field( true, 'default', false ), $this->store->projection()['deployment_failure_emails'] );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		self::assertTrue( $this->store->deployment_failure_emails() );
		self::assertSame( 'saved', $this->save_preferences( array( 'deployment_failure_emails' => '0' ), scope: 'deployment_failure_emails' ) );
		self::assertFalse( ( new GeneralPreferenceStore() )->deployment_failure_emails() );
		self::assertFalse( ( new GeneralPreferenceStore() )->projection()['deployment_failure_emails']['value'] );
		$stored = $this->stored_document();
		self::assertFalse( $stored['deployment_failure_emails'] ?? null );
		self::assertArrayNotHasKey( 'deployment_failure_emails_address', $stored );
		self::assertSame( 'saved', $this->save_preferences( array( 'deployment_failure_emails' => '1' ), scope: 'deployment_failure_emails' ) );
		self::assertTrue( $this->store->deployment_failure_emails() );
		self::assertArrayNotHasKey( 'deployment_failure_emails', $this->stored_document() );
		$this->reset_case();

		// Mutable release auto-updates default Off even on development and are address-bound.
		$GLOBALS['ran_booster_test_environment_type'] = 'development';
		$GLOBALS['ran_booster_test_home_url']         = 'https://dev.example.test';
		self::assertSame( self::expected_field( false, 'default', false ), $this->store->projection()['mutable_release_auto_updates'] );
		self::assertFalse( $this->store->allows_mutable_release_auto_updates() );
		self::assertSame( 'saved', $this->save_preferences( array( 'mutable_release_auto_updates' => '1' ), scope: 'mutable_release_auto_updates' ) );
		self::assertTrue( $this->store->allows_mutable_release_auto_updates( true ) );

		$GLOBALS['ran_booster_test_home_url'] = 'https://prod.example.test';
		$moved                                = $this->store->projection( true )['mutable_release_auto_updates'];
		self::assertFalse( $moved['value'] );
		self::assertSame( 'address_changed', $moved['error'] );
		self::assertFalse( $this->store->allows_mutable_release_auto_updates( true ) );
		$this->reset_case();

		// Security advisories default On and save in their own scope.
		self::assertTrue( $this->store->security_advisories() );
		self::assertSame( self::expected_field( true, 'default', false ), $this->store->view_snapshot()['fields']['security_advisories'] );
		self::assertSame( 'saved', $this->save_preferences( array( 'security_advisories' => '0' ), scope: 'security_advisories' ) );
		self::assertFalse( $this->store->security_advisories( true ) );
		self::assertSame( self::expected_field( false, 'saved', false ), $this->store->view_snapshot()['fields']['security_advisories'] );
		$this->reset_case();

		// Run last because start_log_capture() loads WordPressTestStubs.php into this subprocess.
		$this->start_log_capture();
		try {
			$result = $this->store->save(
				$this->store->snapshot()['token'],
				$this->submission(),
				static function (): never {
					throw new \RuntimeException( 'marker-private-text', 7 );
				},
				static fn (): bool => true,
				'numeric'
			);
			$lines  = $this->captured_log_lines();
		} finally {
			$this->stop_log_capture();
		}
		self::assertSame( 'failed', $result );
		self::assertSame( array( '[ran-booster] General Settings could not be saved. {"operation":"save_numeric","step":"settings_save","exception_class":"RuntimeException","exception_code":"7"}' ), $lines );
		$this->reset_case();
	}

	private function assert_github_hide_constant_projection( mixed $constant_value, bool $saved_value, bool $expected_value, ?string $expected_error ): void {
		define( 'RAN_BOOSTER_HIDE_GITHUB_UI', $constant_value );
		$this->seed( array( 'hide_github' => $saved_value ) );
		self::assertSame( self::expected_field( $expected_value, 'code', true, $expected_error ), $this->store->projection()['hide_github'] );
		$this->reset_case();
	}

	private static function assert_constants_undefined( string ...$constants ): void {
		foreach ( $constants as $constant ) {
			self::assertFalse( defined( $constant ), $constant . ' must start undefined in its isolated subprocess.' );
		}
	}

	/** @return array<string,string> */
	private function tokens(): array {
		return $this->store->view_snapshot()['tokens'];
	}

	/** @param array<string,mixed> $value */
	private function seed( array $value ): void {
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( $value );
	}

	private function seed_hide_with_revisions( mixed $revisions ): void {
		$this->seed(
			array(
				'hide_github' => true,
				'_revisions'  => $revisions,
			)
		);
	}

	/** @return array<string,mixed> */
	private function stored_document(): array {
		$decoded = \RAN\Settings\maybe_unserialize( $GLOBALS['ran_booster_general_preference_raw'] );
		self::assertIsArray( $decoded );
		return $decoded;
	}

	/**
	 * @param array<string,mixed> $submitted
	 * @return 'saved'|'unchanged'|'stale'|'invalid'|'failed'
	 */
	private function save_preferences( array $submitted, ?string $token = null, string $scope = 'all', bool $hide_eligible = true ): string {
		$resolved_token = $token ?? ( 'all' === $scope ? $this->store->snapshot()['token'] : $this->tokens()[ $scope ] );
		return $this->store->save(
			$resolved_token,
			$submitted,
			static fn ( callable $operation ): string => $operation(),
			static fn (): bool => $hide_eligible,
			$scope
		);
	}

	/**
	 * @param 'default'|'saved'|'code' $source
	 * @return array{value:bool|int,source:'default'|'saved'|'code',locked:bool,error:?string}
	 */
	private static function expected_field( bool|int $value, string $source, bool $locked, ?string $error = null ): array {
		return array(
			'value'  => $value,
			'source' => $source,
			'locked' => $locked,
			'error'  => $error,
		);
	}

	/**
	 * @param array<int|string,mixed> $extra
	 * @return array<int|string,mixed>
	 */
	private static function revisions_map( mixed $hide_github = 0, mixed $self_update_discovery = 0, mixed $numeric_revision = 0, array $extra = array() ): array {
		return array(
			'hide_github'           => $hide_github,
			'self_update_discovery' => $self_update_discovery,
			'numeric'               => $numeric_revision,
		) + $extra;
	}

	/**
	 * @param array<string,mixed> $overrides
	 * @param list<string>        $omit
	 * @return array<string,mixed>
	 */
	private function submission( array $overrides = array(), array $omit = array() ): array {
		$values = array(
			'hide_github'           => '0',
			'self_update_discovery' => '1',
			'history_rows'          => '2000',
			'history_days'          => '30',
			'max_download_bytes'    => '52428800',
		);
		foreach ( $omit as $key ) {
			unset( $values[ $key ] );
		}
		return array_merge( $values, $overrides );
	}

	/**
	 * Read the wake counter again; unserializing the gadget raises it.
	 *
	 * @phpstan-impure
	 */
	private static function gadget_wake_count(): mixed {
		return $GLOBALS['ran_booster_general_preference_gadget_woken'] ?? null;
	}
}

/** Narrow transactional database double modeling wp_options compare-and-set and rollback semantics. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Narrow database double kept with its sole consumer.
final class GeneralPreferenceDatabase {
	public string $options      = 'wp_options';
	public string $last_error   = '';
	public bool $fail_writes    = false;
	public bool $fail_commit    = false;
	public bool $in_transaction = false;
	/** @var list<string> */
	public array $queries                 = array();
	private ?string $transaction_original = null;
	public int $fresh_reads               = 0;
	/** @var array<string, list<mixed>> */
	private array $prepared = array();

	public function prepare( string $query, mixed ...$arguments ): string {
		$token                    = $query . "\n#" . count( $this->prepared );
		$this->prepared[ $token ] = array_values( $arguments );
		return $token;
	}

	public function get_var( string $query ): ?string {
		if ( str_starts_with( $query, 'SELECT option_value FROM' ) ) {
			++$this->fresh_reads;
		}
		return $GLOBALS['ran_booster_general_preference_raw'];
	}

	/** @return list<object> */
	public function get_results(): array {
		return array();
	}

	public function query( string $query ): int|false {
		$sql             = explode( "\n", $query, 2 )[0];
		$arguments       = $this->prepared[ $query ] ?? array();
		$this->queries[] = $sql;
		if ( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' === $sql && $this->in_transaction ) {
			return false;
		}
		if ( 'START TRANSACTION' === $sql ) {
			$this->in_transaction       = true;
			$this->transaction_original = $GLOBALS['ran_booster_general_preference_raw'];
		} elseif ( 'COMMIT' === $sql ) {
			if ( $this->fail_commit ) {
				return false;
			}
			$this->in_transaction = false;
		} elseif ( 'ROLLBACK' === $sql ) {
			if ( $this->in_transaction ) {
				$GLOBALS['ran_booster_general_preference_raw'] = $this->transaction_original;
			}
			$this->in_transaction = false;
		} elseif ( $this->fail_writes && ( str_contains( $sql, 'INSERT INTO' ) || str_contains( $sql, 'UPDATE' ) ) ) {
			return false;
		} elseif ( str_contains( $sql, 'INSERT INTO' ) ) {
			$GLOBALS['ran_booster_general_preference_raw'] = $arguments[2];
		} elseif ( str_contains( $sql, 'UPDATE' ) && ( $GLOBALS['ran_booster_general_preference_raw'] ?? null ) === $arguments[3] ) {
			$GLOBALS['ran_booster_general_preference_raw'] = $arguments[1];
		}
		return 1;
	}
}

/** Serialization probe asserting GeneralPreferenceStore::safe_unserialize() never wakes stored classes. */
// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Gadget fixture verifies GeneralPreferenceStore never instantiates serialized classes.
final class GeneralPreferenceObjectGadget {
	public function __wakeup(): void {
		$current = $GLOBALS['ran_booster_general_preference_gadget_woken'] ?? 0;
		$GLOBALS['ran_booster_general_preference_gadget_woken'] = ( is_int( $current ) ? $current : 0 ) + 1;
	}
}
