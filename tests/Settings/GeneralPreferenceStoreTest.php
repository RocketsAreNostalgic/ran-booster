<?php
/**
 * Unit tests for site-wide GeneralPreferenceStore persistence, locks, and projection invariants.
 *
 * @package RAN\Booster\Tests
 */

declare(strict_types=1);

namespace RAN\Tests\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RAN\Activity\ActivityStore;
use RAN\PackageArtifactLimit;
use RAN\Settings\GeneralPreferenceStore;
use RAN\WordPress\CoreSelfUpdatePolicy;

require_once __DIR__ . '/GeneralPreferenceStoreWordPressFunctions.php';
require_once dirname( __DIR__ ) . '/Support/PackageSourceGateWordPressFunctions.php';

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class GeneralPreferenceStoreTest extends TestCase {
	use \RAN\Tests\Support\CapturesBoosterLog;

	// phpcs:ignore RANOwnedMethods.NamingConventions.ValidMethodName.NotSnakeCase -- PHPUnit lifecycle override.
	protected function setUp(): void {
		$GLOBALS['ran_booster_general_preference_raw']   = null;
		$GLOBALS['ran_booster_general_preference_cache'] = array();
		$GLOBALS['ran_booster_general_preference_reads'] = 0;
		unset(
			$GLOBALS['ran_booster_general_preference_swap_after_first_read'],
			$GLOBALS['ran_booster_general_preference_cached_option'],
			$GLOBALS['ran_booster_test_home_url']
		);
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Controlled test-only database boundary.
		$GLOBALS['wpdb'] = new GeneralPreferenceDatabase();
		// The stubs' default home is localhost; the source overrides are only editable off a development site.
		$GLOBALS['ran_booster_test_environment_type'] = 'production';
	}

	public function test_saved_github_hide_fallback_applies_without_a_code_override_and_rejects_malformed_saved_values(): void {
		$this->seed(
			array(
				'hide_github'  => false,
				'history_rows' => '300',
				'unknown'      => 'retained',
			)
		);
		$projection = ( new GeneralPreferenceStore() )->projection();

		self::assertSame( 'saved', $projection['hide_github']['source'] );
		self::assertFalse( $projection['hide_github']['value'] );
		self::assertSame( 2000, $projection['history_rows']['value'] );
		self::assertSame( 'invalid_saved', $projection['history_rows']['error'] );
	}

	public function test_old_archive_preference_is_inert_after_the_beta_rename(): void {
		$this->seed( array( 'max_archive_bytes' => 1048576 ) );
		$projection = ( new GeneralPreferenceStore() )->projection();

		self::assertSame( 52428800, $projection['max_download_bytes']['value'] );
		self::assertSame( 'default', $projection['max_download_bytes']['source'] );
		self::assertSame( 52428800, PackageArtifactLimit::resolve() );
	}

	public function test_malformed_option_document_is_visible_and_cannot_be_saved(): void {
		$GLOBALS['ran_booster_general_preference_raw'] = 'not-an-option-document';
		$store = new GeneralPreferenceStore();

		self::assertTrue( $store->snapshot()['malformed'] );
		self::assertSame( 'invalid_saved', $store->projection()['hide_github']['error'] );
		self::assertSame( 'failed', $this->save_preferences( $store, array() ) );
	}

	public function test_view_snapshot_never_pairs_fields_with_a_token_from_a_later_read(): void {
		$this->seed( array( 'history_rows' => 300 ) );
		$GLOBALS['ran_booster_general_preference_cached_option'] = array( 'history_rows' => 400 );

		$view = ( new GeneralPreferenceStore() )->view_snapshot();

		self::assertSame( 1, $GLOBALS['wpdb']->fresh_reads );
		self::assertSame( 300, $view['fields']['history_rows']['value'] );
		self::assertSame( hash( 'sha256', \RAN\Settings\maybe_serialize( array( 'history_rows' => 300 ) ) ), $view['token'] );
	}

	public function test_self_update_policy_refreshes_preferences_only_for_explicit_admission(): void {
		$this->seed( array( 'self_update_discovery' => true ) );
		$first = CoreSelfUpdatePolicy::detect( '/missing/ran-booster.php', '1.2.3' );
		self::assertSame( 'auto', $first->diagnostics()['requested_mode'] );
		self::assertSame( array(), $GLOBALS['ran_booster_general_preference_cache'], 'Ordinary bootstrap policy reads preserve the option cache.' );
		self::assertSame( 0, $GLOBALS['wpdb']->fresh_reads, 'Ordinary bootstrap policy reads preserve the cached option path.' );

		$this->seed( array( 'self_update_discovery' => false ) );
		self::assertTrue( ( new GeneralPreferenceStore() )->projection()['self_update_discovery']['value'] );

		$second = CoreSelfUpdatePolicy::detect( '/missing/ran-booster.php', '1.2.3', true );
		self::assertSame( 'disabled', $second->diagnostics()['requested_mode'] );
		self::assertSame( 1, $GLOBALS['wpdb']->fresh_reads, 'Explicit admission reads the persisted option directly.' );
		self::assertSame( array(), $GLOBALS['ran_booster_general_preference_cache'], 'Fresh admission does not evict alloptions.' );
	}

	public function test_save_uses_the_posted_snapshot_preserves_unknown_values_and_rejects_stale_hide(): void {
		$this->seed( array( 'unknown' => 'retained' ) );
		$store  = new GeneralPreferenceStore();
		$result = $this->save_preferences(
			$store,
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
		self::assertSame( 'stale', $this->save_preferences( $store, array(), 'not-the-token' ) );
		self::assertSame( 'invalid', $this->save_preferences( $store, array( 'hide_github' => '1.0' ) ) );
	}

	public function test_confirmed_management_clears_true_but_never_seeds_an_absent_value(): void {
		$store = new GeneralPreferenceStore();
		self::assertTrue( $store->clear_confirmed_github_hide_request() );
		self::assertNull( $GLOBALS['ran_booster_general_preference_raw'] );

		$this->seed(
			array(
				'hide_github'  => true,
				'history_rows' => 300,
			)
		);
		self::assertTrue( $store->clear_confirmed_github_hide_request() );
		self::assertFalse( $this->stored_document()['hide_github'] );
	}

	public function test_parser_rejects_unknown_arrays_exponents_overflow_and_out_of_range_values(): void {
		$store    = new GeneralPreferenceStore();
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
			self::assertNull( $store->parse_submission( $this->submission( $change ), $editable ) );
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
			$store->parse_submission( $boundary, $editable )
		);
	}

	public function test_archive_mib_submission_rounds_new_values_and_preserves_existing_exact_bytes(): void {
		$store    = new GeneralPreferenceStore();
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
			$parsed                     = $store->parse_submission( $values, $editable );
			self::assertIsArray( $parsed );
			self::assertSame( $expected_bytes, $parsed['max_download_bytes'], $message );
		}

		$this->seed( array( 'max_download_bytes' => 52428801 ) );
		self::assertSame( 'saved', $this->save_preferences( $store, $values ) );
		self::assertSame( 52428801, $this->stored_document()['max_download_bytes'] );

		foreach ( array( '0', '-1', '512', '5e1', '999999999999999999999999' ) as $mib ) {
			$values['max_download_mib'] = $mib;
			self::assertNull( $store->parse_submission( $values, $editable ), $mib );
		}
	}

	public function test_unchanged_and_failed_writes_are_reported_honestly(): void {
		$store = new GeneralPreferenceStore();
		self::assertSame( 'saved', $this->save_preferences( $store, $this->submission() ) );
		$GLOBALS['wpdb']->fail_writes = true;
		self::assertSame( 'failed', $this->save_preferences( $store, $this->submission( array( 'history_rows' => '300' ) ) ) );
	}

	public function test_ineligible_save_preserves_dormant_hide_and_rejects_a_stale_hide_field(): void {
		$this->seed( array( 'hide_github' => true ) );
		$store        = new GeneralPreferenceStore();
		$without_hide = $this->submission( array( 'history_rows' => '300' ), array( 'hide_github' ) );

		self::assertSame( 'saved', $this->save_preferences( $store, $without_hide, hide_eligible: false ) );
		self::assertTrue( $this->stored_document()['hide_github'] );
		self::assertSame( 'stale', $this->save_preferences( $store, $this->submission(), hide_eligible: false ) );
	}

	/** @return array<string,array{mixed,bool,bool,?string}> */
	public static function github_hide_override_cases(): array {
		return array(
			'true constant locks code value'      => array( true, false, true, null ),
			'null constant is locked and invalid' => array( null, true, false, 'invalid_code' ),
			'non-boolean constant is invalid'     => array( 'yes', true, false, 'invalid_code' ),
		);
	}

	#[DataProvider( 'github_hide_override_cases' )]
	public function test_github_hide_constant_override_locks_and_validates( mixed $constant_value, bool $saved_value, bool $expected_value, ?string $expected_error ): void {
		define( 'RAN_BOOSTER_HIDE_GITHUB_UI', $constant_value );
		$this->seed( array( 'hide_github' => $saved_value ) );

		self::assertSame(
			self::expected_field( $expected_value, 'code', true, $expected_error ),
			( new GeneralPreferenceStore() )->projection()['hide_github']
		);
	}

	public function test_false_github_hide_override_preserves_the_dormant_saved_value_on_save(): void {
		define( 'RAN_BOOSTER_HIDE_GITHUB_UI', false );
		$this->seed( array( 'hide_github' => true ) );
		$store = new GeneralPreferenceStore();

		self::assertSame( 'saved', $this->save_preferences( $store, $this->submission( array( 'history_rows' => '300' ), array( 'hide_github' ) ) ) );
		self::assertTrue( $this->stored_document()['hide_github'] );
		$GLOBALS['ran_booster_general_preference_cache'] = array();
		self::assertTrue( $store->clear_confirmed_github_hide_request() );
		self::assertFalse( $this->stored_document()['hide_github'] );
		self::assertSame( array(), $GLOBALS['ran_booster_general_preference_cache'], 'The outer management transaction owns cache invalidation after COMMIT.' );
	}

	public function test_code_locks_preserve_dormant_saved_values_and_invalid_code_is_visible(): void {
		define( 'RAN_BOOSTER_SELF_UPDATE_MODE', 'disabled' );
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
		$store      = new GeneralPreferenceStore();
		$projection = $store->projection();

		self::assertTrue( $projection['self_update_discovery']['locked'] );
		self::assertFalse( $projection['self_update_discovery']['value'] );
		self::assertSame( 'invalid_code', $projection['history_rows']['error'] );
		self::assertSame( 'invalid_code', $projection['max_download_bytes']['error'] );
		self::assertSame( 'saved', $this->save_preferences( $store, array( 'hide_github' => '1' ) ) );
		$stored = $this->stored_document();
		self::assertTrue( $stored['self_update_discovery'] );
		self::assertSame( 300, $stored['history_rows'] );
	}

	public function test_actual_policy_consumers_use_valid_saved_fallbacks(): void {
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
	}

	public function test_scoped_tokens_isolate_changes_and_reject_unchanged_retries_and_aba(): void {
		$store   = new GeneralPreferenceStore();
		$initial = $store->view_snapshot()['tokens'];

		self::assertSame( 'saved', $this->save_preferences( $store, array( 'hide_github' => '1' ), $initial['hide_github'], 'hide_github' ) );
		$after = $store->view_snapshot()['tokens'];
		self::assertSame( $initial['numeric'], $after['numeric'] );
		self::assertSame( 'saved', $this->save_preferences( $store, array( 'hide_github' => '0' ), $after['hide_github'], 'hide_github' ) );
		self::assertSame( 'stale', $this->save_preferences( $store, array( 'hide_github' => '1' ), $initial['hide_github'], 'hide_github' ) );

		$token = $store->view_snapshot()['tokens']['hide_github'];
		self::assertSame( 'saved', $this->save_preferences( $store, array( 'hide_github' => '0' ), $token, 'hide_github' ) );
		self::assertSame( 'stale', $this->save_preferences( $store, array( 'hide_github' => '0' ), $token, 'hide_github' ) );
		self::assertSame(
			'invalid',
			$this->save_preferences(
				$store,
				array(
					'hide_github'  => '1',
					'history_rows' => '300',
				),
				scope: 'hide_github'
			)
		);
		self::assertSame( 'stale', $this->save_preferences( $store, array( 'hide_github' => '1' ), scope: 'hide_github', hide_eligible: false ) );
	}

	public function test_numeric_scope_saves_only_numeric_values_and_keeps_toggle_token(): void {
		$store  = new GeneralPreferenceStore();
		$before = $store->view_snapshot()['tokens'];
		$values = array(
			'history_rows'     => '300',
			'history_days'     => '7',
			'max_download_mib' => '50',
		);

		self::assertSame( 'saved', $this->save_preferences( $store, $values, $before['numeric'], 'numeric' ) );
		$after = $store->view_snapshot()['tokens'];
		self::assertSame( $before['hide_github'], $after['hide_github'] );
		self::assertSame( $before['self_update_discovery'], $after['self_update_discovery'] );
		self::assertSame( 300, $store->projection()['history_rows']['value'] );
	}

	public function test_locked_toggle_scope_is_rejected(): void {
		define( 'RAN_BOOSTER_SELF_UPDATE_MODE', 'disabled' );
		self::assertSame(
			'invalid',
			$this->save_preferences( new GeneralPreferenceStore(), array( 'self_update_discovery' => '1' ), scope: 'self_update_discovery' )
		);
	}

	public function test_corrupt_revisions_fail_closed_and_management_clear_advances_hide(): void {
		$store = new GeneralPreferenceStore();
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
			$this->seed(
				array(
					'hide_github' => true,
					'_revisions'  => $bad,
				)
			);
			self::assertSame( 'failed', $this->save_preferences( $store, $this->submission() ) );
			self::assertFalse( $store->clear_confirmed_github_hide_request() );
		}

		$this->seed( array( '_revisions' => self::revisions_map( 0, 0, PHP_INT_MAX ) ) );
		self::assertSame(
			'failed',
			$this->save_preferences( $store, $this->submission( array(), array( 'hide_github', 'self_update_discovery' ) ), scope: 'numeric' )
		);

		$this->seed( array( 'hide_github' => true ) );
		$before = $store->view_snapshot()['tokens'];
		self::assertTrue( $store->clear_confirmed_github_hide_request() );
		$after = $store->view_snapshot()['tokens'];
		self::assertNotSame( $before['hide_github'], $after['hide_github'] );
		self::assertSame( $before['numeric'], $after['numeric'] );
		self::assertSame( self::revisions_map( 1 ), $this->stored_document()['_revisions'] );
	}

	public function test_unknown_revision_scopes_pass_through_and_round_trip_opaquely(): void {
		$store   = new GeneralPreferenceStore();
		$unknown = array( 'notify_releases' => 7 ) + self::revisions_map( 3, 1, 2, array( 'zz_future' => PHP_INT_MAX ) );

		$this->seed(
			array(
				'hide_github' => true,
				'_revisions'  => $unknown,
			)
		);
		self::assertFalse( $store->snapshot()['malformed'] );
		$tokens = $store->view_snapshot()['tokens'];

		$this->seed(
			array(
				'hide_github' => true,
				'_revisions'  => self::revisions_map( 3, 1, 2 ),
			)
		);
		self::assertSame( $tokens, $store->view_snapshot()['tokens'], 'Known-scope tokens must not depend on unknown counters.' );

		$this->seed(
			array(
				'hide_github' => true,
				'_revisions'  => $unknown,
			)
		);
		self::assertSame(
			'saved',
			$this->save_preferences( $store, $this->submission( array( 'history_rows' => '300' ), array( 'hide_github', 'self_update_discovery' ) ), scope: 'numeric' )
		);
		self::assertSame( array_merge( $unknown, array( 'numeric' => 3 ) ), $this->stored_document()['_revisions'] );

		self::assertSame( 'saved', $this->save_preferences( $store, $this->submission( array( 'history_rows' => '400' ) ) ) );
		self::assertSame( array_merge( $unknown, self::revisions_map( 4, 2, 4 ) ), $this->stored_document()['_revisions'] );

		$this->seed(
			array(
				'hide_github' => true,
				'_revisions'  => self::revisions_map( extra: array( 'notify_releases' => 7 ) ),
			)
		);
		self::assertTrue( $store->clear_confirmed_github_hide_request() );
		$revisions = $this->stored_document()['_revisions'];
		self::assertSame( 1, $revisions['hide_github'] );
		self::assertSame( 7, $revisions['notify_releases'] );
	}

	public function test_tokens_are_bound_to_the_fixed_scope_even_with_matching_absent_values(): void {
		$tokens = ( new GeneralPreferenceStore() )->view_snapshot()['tokens'];
		self::assertNotSame( $tokens['hide_github'], $tokens['self_update_discovery'] );
	}

	public function test_full_noop_initializes_and_advances_all_revisions(): void {
		$store = new GeneralPreferenceStore();
		self::assertNull( $GLOBALS['ran_booster_general_preference_raw'] );
		$store->view_snapshot();
		self::assertNull( $GLOBALS['ran_booster_general_preference_raw'] );
		foreach ( array( 1, 2 ) as $revision ) {
			self::assertSame( 'saved', $this->save_preferences( $store, $this->submission() ) );
			self::assertSame( self::revisions_map( $revision, $revision, $revision ), $this->stored_document()['_revisions'] );
		}
	}

	public function test_scope_token_tracks_raw_presence_and_type_but_not_document_order(): void {
		$store = new GeneralPreferenceStore();
		$this->seed(
			array(
				'history_rows' => 300,
				'history_days' => 7,
			)
		);
		$first = $store->view_snapshot()['tokens'];
		$this->seed(
			array(
				'history_days' => 7,
				'history_rows' => 300,
			)
		);
		self::assertSame( $first, $store->view_snapshot()['tokens'] );

		$this->seed( array() );
		$absent = $store->view_snapshot()['tokens']['hide_github'];
		$this->seed( array( 'hide_github' => false ) );
		$explicit = $store->view_snapshot()['tokens']['hide_github'];
		self::assertNotSame( $absent, $explicit );
		$this->seed( array( 'hide_github' => 0 ) );
		self::assertNotSame( $explicit, $store->view_snapshot()['tokens']['hide_github'] );
	}

	public function test_management_clear_fences_late_scoped_hide_and_old_writer_boundary(): void {
		$store = new GeneralPreferenceStore();
		$this->seed( array( 'hide_github' => true ) );
		$before = $store->view_snapshot()['tokens']['hide_github'];
		self::assertTrue( $store->clear_confirmed_github_hide_request() );
		self::assertSame( 'stale', $this->save_preferences( $store, array( 'hide_github' => '1' ), $before, 'hide_github' ) );

		$after = $store->view_snapshot()['tokens']['hide_github'];
		// An old writer can preserve the unknown revision map while changing and restoring the value.
		$document                = $this->stored_document();
		$document['hide_github'] = true;
		$this->seed( $document );
		$document['hide_github'] = false;
		$this->seed( $document );
		self::assertSame( $after, $store->view_snapshot()['tokens']['hide_github'], 'Older writers do not advance the counter; ABA protection does not extend across them.' );
	}

	public function test_a_throwing_save_logs_only_its_class_and_code(): void {
		$store = new GeneralPreferenceStore();
		$this->start_log_capture();
		try {
			$result = $store->save(
				$store->snapshot()['token'],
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
	}

	public function test_failed_write_or_commit_does_not_advance_metadata_in_rollback_fixture(): void {
		$store = new GeneralPreferenceStore();
		$this->seed( array( 'history_rows' => 300 ) );
		$original = $GLOBALS['ran_booster_general_preference_raw'];

		$GLOBALS['wpdb']->fail_writes = true;
		self::assertSame( 'failed', $this->save_preferences( $store, $this->submission() ) );
		self::assertSame( $original, $GLOBALS['ran_booster_general_preference_raw'] );

		$GLOBALS['wpdb']->fail_writes = false;
		$GLOBALS['wpdb']->fail_commit = true;
		self::assertSame( 'failed', $this->save_preferences( $store, $this->submission() ) );
		self::assertSame( $original, $GLOBALS['ran_booster_general_preference_raw'] );
	}

	public function test_failed_commit_issues_rollback_and_allows_the_next_save_on_the_connection(): void {
		$store = new GeneralPreferenceStore();
		$this->seed( array( 'history_rows' => 300 ) );
		$original = $GLOBALS['ran_booster_general_preference_raw'];

		$GLOBALS['wpdb']->queries     = array();
		$GLOBALS['wpdb']->fail_commit = true;
		self::assertSame( 'failed', $this->save_preferences( $store, $this->submission() ) );
		self::assertSame( $original, $GLOBALS['ran_booster_general_preference_raw'] );
		self::assertFalse( $GLOBALS['wpdb']->in_transaction );

		$commit_index   = array_search( 'COMMIT', $GLOBALS['wpdb']->queries, true );
		$rollback_index = array_search( 'ROLLBACK', $GLOBALS['wpdb']->queries, true );
		self::assertIsInt( $commit_index );
		self::assertIsInt( $rollback_index );
		self::assertGreaterThan( $commit_index, $rollback_index );

		$GLOBALS['wpdb']->fail_commit = false;
		self::assertSame( 'saved', $this->save_preferences( $store, $this->submission( array( 'history_days' => '14' ) ) ) );
		self::assertFalse( $GLOBALS['wpdb']->in_transaction );
		self::assertSame( 14, $store->history_days() );
	}

	public function test_branch_source_override_saves_alone_binds_its_address_normalizes_www_and_lapses_when_changed(): void {
		$store                                = new GeneralPreferenceStore();
		$GLOBALS['ran_booster_test_home_url'] = 'http://WWW.Example.com/site/';
		self::assertFalse( $store->projection()['branch_sources']['value'], 'Off by default.' );
		self::assertSame( 'example.com/site', GeneralPreferenceStore::site_address() );
		self::assertSame( 'invalid', $this->save_preferences( $store, $this->submission( array( 'branch_sources' => '1' ) ) ), 'An all-fields save never carries it.' );
		self::assertSame( 'saved', $this->save_preferences( $store, array( 'branch_sources' => '1' ), scope: 'branch_sources' ) );
		$stored = $this->stored_document();
		self::assertSame( array( true, 'example.com/site' ), array( $stored['branch_sources'], $stored['branch_sources_address'] ) );
		self::assertSame( self::revisions_map( extra: array( 'branch_sources' => 1 ) ), $stored['_revisions'] );

		$GLOBALS['ran_booster_test_home_url'] = 'https://example.com/site';
		self::assertTrue( $store->projection()['branch_sources']['value'], 'A move to HTTPS without www. keeps it.' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://www.example.com/site/';
		self::assertTrue( $store->projection()['branch_sources']['value'], 'A move back to www. keeps it.' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://www.com';
		self::assertSame( 'www.com', GeneralPreferenceStore::site_address(), 'Two-label www.com must not be stripped to a bare TLD.' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://www.localhost:8080/app';
		self::assertSame( 'www.localhost:8080/app', GeneralPreferenceStore::site_address(), 'Two-label www.localhost must not be stripped.' );
		$GLOBALS['ran_booster_test_home_url'] = 'https://copy.example.com/site';
		self::assertSame( self::expected_field( false, 'saved', false, 'address_changed' ), $store->projection()['branch_sources'] );

		self::assertSame( 'saved', $this->save_preferences( $store, $this->submission() ) );
		self::assertSame( 1, $this->stored_document()['_revisions']['branch_sources'], 'An all-fields save leaves it alone.' );
		self::assertSame( 'saved', $this->save_preferences( $store, array( 'branch_sources' => '0' ), scope: 'branch_sources' ) );
		$cleared = $this->stored_document();
		self::assertArrayNotHasKey( 'branch_sources', $cleared );
		self::assertArrayNotHasKey( 'branch_sources_address', $cleared );
	}

	public function test_saved_branch_address_with_leading_www_still_matches_normalized_site_address(): void {
		$this->seed(
			array(
				'branch_sources'         => true,
				'branch_sources_address' => 'www.example.com/site',
				'_revisions'             => self::revisions_map( extra: array( 'branch_sources' => 1 ) ),
			)
		);
		$GLOBALS['ran_booster_test_home_url'] = 'https://example.com/site/';
		self::assertSame( self::expected_field( true, 'saved', false ), ( new GeneralPreferenceStore() )->projection()['branch_sources'] );
	}

	public function test_retired_source_override_keys_in_saved_option_remain_inert_and_valid(): void {
		$store             = new GeneralPreferenceStore();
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
		self::assertFalse( $store->snapshot()['malformed'] );
		$projection = $store->projection();
		foreach ( array_keys( $retired_revisions ) as $retired_key ) {
			self::assertArrayNotHasKey( $retired_key, $projection );
		}
		foreach ( $projection as $field_key => $field ) {
			self::assertNull( $field['error'], 'Retired keys must not produce invalid_saved on ' . $field_key );
		}
		self::assertFalse( $projection['branch_sources']['value'] );

		$token = $store->snapshot()['token'];
		self::assertSame( 'invalid', $this->save_preferences( $store, array( 'prerelease_sources' => '1' ), $token, 'prerelease_sources' ) );
		self::assertSame( 'invalid', $this->save_preferences( $store, array( 'downgrades' => '1' ), $token, 'downgrades' ) );
		self::assertSame( 'saved', $this->save_preferences( $store, $this->submission( array(), array( 'hide_github', 'self_update_discovery' ) ), scope: 'numeric' ) );
		self::assertSame( 'saved', $this->save_preferences( $store, array( 'branch_sources' => '1' ), scope: 'branch_sources' ) );
		self::assertSame(
			self::revisions_map( 2, 1, 5, $retired_revisions + array( 'branch_sources' => 1 ) ),
			$this->stored_document()['_revisions']
		);
	}

	public function test_a_development_site_forces_branch_sources_on_locked_and_keeps_the_saved_value_for_later(): void {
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
		$store = new GeneralPreferenceStore();

		self::assertSame( self::expected_field( true, 'default', true ), $store->projection()['branch_sources'], 'A development site wins over the saved value and over a false constant, as PackageSourceGate does.' );
		self::assertSame( 'invalid', $this->save_preferences( $store, array( 'branch_sources' => '0' ), scope: 'branch_sources' ) );
		self::assertSame( $saved, $GLOBALS['ran_booster_general_preference_raw'], 'A posted save leaves the stored value untouched.' );

		$GLOBALS['ran_booster_test_environment_type'] = 'production';
		self::assertSame( array( false, 'code' ), array( $store->projection()['branch_sources']['value'], $store->projection()['branch_sources']['source'] ), 'The constant applies once it is no longer a development site.' );
	}

	public function test_branch_source_constant_wins_and_locks_branch_sources(): void {
		define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', true );
		$GLOBALS['ran_booster_test_home_url'] = 'https://example.com';
		$this->seed( array( 'branch_sources' => false ) );
		$store = new GeneralPreferenceStore();

		self::assertSame( self::expected_field( true, 'code', true ), $store->projection()['branch_sources'] );
		self::assertSame( 'invalid', $this->save_preferences( $store, array( 'branch_sources' => '0' ), scope: 'branch_sources' ) );
	}

	public function test_an_invalid_branch_source_constant_counts_as_off(): void {
		define( 'RAN_BOOSTER_ALLOW_BRANCH_SOURCES', 'yes' );
		$projection = ( new GeneralPreferenceStore() )->projection();
		self::assertSame( array( false, 'invalid_code' ), array( $projection['branch_sources']['value'], $projection['branch_sources']['error'] ) );
	}

	public function test_serialized_php_objects_are_rejected_without_instantiation(): void {
		self::assertSame( 'plain', GeneralPreferenceStore::safe_unserialize( 'plain' ) );
		self::assertNull( GeneralPreferenceStore::safe_unserialize( 'N;' ) );
		self::assertSame( array( 'events' => array() ), GeneralPreferenceStore::safe_unserialize( 'a:1:{s:6:"events";a:0:{}}' ) );
		self::assertSame( 42, GeneralPreferenceStore::safe_unserialize( 42 ) );

		$GLOBALS['ran_booster_general_preference_gadget_woken'] = 0;
		try {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled security test payload proving allowed_classes=false prevents object wakeup.
			$GLOBALS['ran_booster_general_preference_raw'] = serialize( new GeneralPreferenceObjectGadget() );
			$store = new GeneralPreferenceStore();

			self::assertTrue( $store->snapshot()['malformed'] );
			self::assertSame( 0, self::gadget_wake_count() );

			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled security test payload proving nested objects in an array do not wake up.
			$GLOBALS['ran_booster_general_preference_raw'] = serialize( array( 'nested' => new GeneralPreferenceObjectGadget() ) );
			$store->view_snapshot();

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
				self::assertTrue( $store->snapshot()['malformed'] );
			} finally {
				restore_error_handler();
			}
			self::assertSame( array(), $warnings );
		} finally {
			unset( $GLOBALS['ran_booster_general_preference_gadget_woken'] );
		}
	}

	public function test_deployment_failure_emails_defaults_on_and_saves_without_site_address_binding(): void {
		$store = new GeneralPreferenceStore();

		self::assertSame( self::expected_field( true, 'default', false ), $store->projection()['deployment_failure_emails'] );
		unset( $GLOBALS['ran_booster_general_preference_cached_option'] );
		self::assertTrue( $store->deployment_failure_emails() );

		self::assertSame( 'saved', $this->save_preferences( $store, array( 'deployment_failure_emails' => '0' ), scope: 'deployment_failure_emails' ) );
		self::assertFalse( ( new GeneralPreferenceStore() )->deployment_failure_emails() );
		self::assertFalse( ( new GeneralPreferenceStore() )->projection()['deployment_failure_emails']['value'] );
		$stored = $this->stored_document();
		self::assertFalse( $stored['deployment_failure_emails'] ?? null );
		self::assertArrayNotHasKey( 'deployment_failure_emails_address', $stored );

		// Turning it back On removes the non-default key cleanly.
		self::assertSame( 'saved', $this->save_preferences( $store, array( 'deployment_failure_emails' => '1' ), scope: 'deployment_failure_emails' ) );
		self::assertTrue( $store->deployment_failure_emails() );
		self::assertArrayNotHasKey( 'deployment_failure_emails', $this->stored_document() );
	}

	/** @return array<string,array{mixed,bool,string,bool,?string}> */
	public static function deployment_failure_emails_constant_cases(): array {
		return array(
			'false constant overrides saved true' => array( false, true, '1', false, null ),
			'true constant overrides saved false' => array( true, false, '0', true, null ),
			'string yes'                          => array( 'yes', false, '0', true, 'invalid_code' ),
			'string false'                        => array( 'false', false, '0', true, 'invalid_code' ),
			'empty string'                        => array( '', false, '0', true, 'invalid_code' ),
			'integer zero'                        => array( 0, false, '0', true, 'invalid_code' ),
			'integer one'                         => array( 1, false, '0', true, 'invalid_code' ),
			'null'                                => array( null, false, '0', true, 'invalid_code' ),
		);
	}

	#[DataProvider( 'deployment_failure_emails_constant_cases' )]
	public function test_deployment_failure_emails_constant_overrides_and_locks_save(
		mixed $constant_value,
		bool $saved_value,
		string $submitted_value,
		bool $expected_value,
		?string $expected_error
	): void {
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		$this->seed( array( 'deployment_failure_emails' => $saved_value ) );
		$before = $GLOBALS['ran_booster_general_preference_raw'];
		$store  = new GeneralPreferenceStore();

		self::assertSame(
			self::expected_field( $expected_value, 'code', true, $expected_error ),
			$store->projection()['deployment_failure_emails']
		);
		self::assertSame( $expected_value, $store->deployment_failure_emails() );
		self::assertSame( $expected_value, $store->deployment_failure_emails( true ) );
		self::assertSame(
			'invalid',
			$this->save_preferences( $store, array( 'deployment_failure_emails' => $submitted_value ), scope: 'deployment_failure_emails' )
		);
		self::assertSame( $before, $GLOBALS['ran_booster_general_preference_raw'] );
		self::assertSame( $saved_value, $this->stored_document()['deployment_failure_emails'] );
	}

	/** @return array<string,array{mixed,bool,?string}> */
	public static function malformed_option_code_constant_cases(): array {
		return array(
			'valid false constant'    => array( false, false, null ),
			'invalid string constant' => array( 'yes', true, 'invalid_code' ),
		);
	}

	#[DataProvider( 'malformed_option_code_constant_cases' )]
	public function test_malformed_saved_option_preserves_code_constant_projection( mixed $constant_value, bool $expected_value, ?string $expected_error ): void {
		define( 'RAN_BOOSTER_DEPLOYMENT_FAILURE_EMAILS', $constant_value );
		$GLOBALS['ran_booster_general_preference_raw'] = 'not-an-array';
		$snapshot                                      = ( new GeneralPreferenceStore() )->view_snapshot();

		self::assertTrue( $snapshot['malformed'] );
		self::assertSame( 'invalid_saved', $snapshot['fields']['hide_github']['error'] );
		self::assertSame(
			self::expected_field( $expected_value, 'code', true, $expected_error ),
			$snapshot['fields']['deployment_failure_emails']
		);
	}

	public function test_mutable_release_auto_updates_defaults_off_even_on_development_and_is_address_bound(): void {
		$GLOBALS['ran_booster_test_environment_type'] = 'development';
		$GLOBALS['ran_booster_test_home_url']         = 'https://dev.example.test';
		$store                                        = new GeneralPreferenceStore();

		self::assertSame( self::expected_field( false, 'default', false ), $store->projection()['mutable_release_auto_updates'] );
		self::assertFalse( $store->allows_mutable_release_auto_updates() );
		self::assertSame( 'saved', $this->save_preferences( $store, array( 'mutable_release_auto_updates' => '1' ), scope: 'mutable_release_auto_updates' ) );
		self::assertTrue( $store->allows_mutable_release_auto_updates( true ) );

		$GLOBALS['ran_booster_test_home_url'] = 'https://prod.example.test';
		$moved                                = $store->projection( true )['mutable_release_auto_updates'];
		self::assertFalse( $moved['value'] );
		self::assertSame( 'address_changed', $moved['error'] );
		self::assertFalse( $store->allows_mutable_release_auto_updates( true ) );
	}

	public function test_mutable_release_auto_updates_constant_locks_preference(): void {
		define( 'RAN_BOOSTER_ALLOW_MUTABLE_RELEASE_AUTO_UPDATES', true );
		$store = new GeneralPreferenceStore();
		self::assertSame( self::expected_field( true, 'code', true ), $store->projection()['mutable_release_auto_updates'] );
		self::assertTrue( $store->allows_mutable_release_auto_updates() );
		self::assertNull(
			\RAN\Admin\PackageStatusProjection::release_not_immutable_warning(
				\RAN\PackageSource::RELEASE_ASSET,
				\RAN\Deployment\DeploymentPolicy::AUTOMATIC,
				false,
				false,
				'1.2.3',
				'bb'
			)
		);
	}

	public function test_general_settings_admin_service_clears_update_transients_when_mutable_release_auto_updates_changes(): void {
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

		$store   = new GeneralPreferenceStore();
		$service = new \RAN\Admin\GeneralSettingsAdminService(
			$this->createStub( \RAN\Storage\PluginRepository::class ),
			$this->createStub( \RAN\Storage\ThemeRepository::class ),
			$store,
			new \RAN\Admin\GitHubVisibility( $store, null, $GLOBALS['wpdb'] )
		);
		$outcome = $service->save(
			array(
				'scope'       => 'mutable_release_auto_updates',
				'token'       => $store->view_snapshot()['tokens']['mutable_release_auto_updates'],
				'preferences' => array( 'mutable_release_auto_updates' => '1' ),
			),
			dirname( __DIR__, 2 ) . '/ran-booster.php',
			'1.0.0'
		);

		self::assertTrue( $outcome['saved'], (string) ( $outcome['feedback'] ?? '' ) );
		self::assertSame( array( 'update_plugins', 'update_themes' ), $GLOBALS['ran_booster_uninstall_deleted_transients'] );
	}

	public function test_security_advisories_defaults_on_saves_in_own_scope_and_invalid_constant_fails_closed(): void {
		$store = new GeneralPreferenceStore();

		self::assertTrue( $store->security_advisories() );
		self::assertSame( self::expected_field( true, 'default', false ), $store->view_snapshot()['fields']['security_advisories'] );

		self::assertSame( 'saved', $this->save_preferences( $store, array( 'security_advisories' => '0' ), scope: 'security_advisories' ) );
		self::assertFalse( $store->security_advisories( true ) );
		self::assertSame( self::expected_field( false, 'saved', false ), $store->view_snapshot()['fields']['security_advisories'] );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Exercise invalid constant fail-closed behavior.
		define( 'RAN_BOOSTER_ADVISORIES', 'off' );
		self::assertFalse( $store->security_advisories( true ) );
		self::assertSame( self::expected_field( false, 'code', true, 'invalid_code' ), $store->view_snapshot()['fields']['security_advisories'] );
	}

	/** @param array<string,mixed> $value */
	private function seed( array $value ): void {
		$GLOBALS['ran_booster_general_preference_raw'] = \RAN\Settings\maybe_serialize( $value );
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
	private function save_preferences(
		GeneralPreferenceStore $store,
		array $submitted,
		?string $token = null,
		string $scope = 'all',
		bool $hide_eligible = true
	): string {
		$resolved_token = $token ?? ( 'all' === $scope ? $store->snapshot()['token'] : $store->view_snapshot()['tokens'][ $scope ] );
		return $store->save(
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

	public function prepare( string $query, mixed ...$arguments ): string {
		return $query . "\n" . serialize( $arguments ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled test transport.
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
		[$sql, $arguments] = explode( "\n", $query, 2 ) + array( 1 => serialize( array() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Controlled test transport.
		$arguments         = unserialize( $arguments ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Controlled test transport.
		$this->queries[]   = $sql;
		if ( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' === $sql && $this->in_transaction ) {
			return false;
		}
		if ( 'START TRANSACTION' === $sql ) {
			$this->in_transaction       = true;
			$this->transaction_original = $GLOBALS['ran_booster_general_preference_raw'];
		}
		if ( 'COMMIT' === $sql ) {
			if ( $this->fail_commit ) {
				return false;
			}
			$this->in_transaction = false;
			return 1;
		}
		if ( 'ROLLBACK' === $sql ) {
			if ( $this->in_transaction ) {
				$GLOBALS['ran_booster_general_preference_raw'] = $this->transaction_original;
			}
			$this->in_transaction = false;
			return 1;
		}
		if ( $this->fail_writes && ( str_contains( $sql, 'INSERT INTO' ) || str_contains( $sql, 'UPDATE' ) ) ) {
			return false;
		}
		if ( str_contains( $sql, 'INSERT INTO' ) ) {
			$GLOBALS['ran_booster_general_preference_raw'] = $arguments[2];
		} elseif ( str_contains( $sql, 'UPDATE' ) && ( $GLOBALS['ran_booster_general_preference_raw'] ?? null ) === $arguments[3] ) {
			$GLOBALS['ran_booster_general_preference_raw'] = $arguments[1];
		}
		return 1;
	}
}

// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound -- Gadget fixture verifies GeneralPreferenceStore never instantiates serialized classes.
final class GeneralPreferenceObjectGadget {
	public function __wakeup(): void {
		$current = $GLOBALS['ran_booster_general_preference_gadget_woken'] ?? 0;
		$GLOBALS['ran_booster_general_preference_gadget_woken'] = ( is_int( $current ) ? $current : 0 ) + 1;
	}
}
